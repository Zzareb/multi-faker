<?php

declare(strict_types=1);

namespace App\Handler\Rest;

use App\Core\Config\ConnectionDefinition;
use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\HandlerFactoryInterface;
use App\Core\Util\Arrays;
use App\Handler\Rest\Auth\AuthenticatorFactory;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\OptionsResolver\Exception\ExceptionInterface as OptionsExceptionInterface;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Writes fixtures through HTTP APIs (JSON), authenticated with OIDC or static credentials.
 *
 * Connection options (environment file):
 *   base_uri:    https://crm.internal/api
 *   auth:        {type: client_credentials, issuer: https://sso/realms/x, client_id: ..., client_secret: ...}
 *   headers:     {Accept-Language: en}
 *   concurrency: 8          parallel requests per batch
 *   verify_peer: true
 *
 * Step options (app file):
 *   endpoint: /customers               "{field}" placeholders are replaced by record values
 *   method:   POST
 *   envelope: data                     sends {"data": payload}
 *   identifier_path: '$.data.uuid'    where the entity identifier is; default "$.<identifier>"
 *   capture:  {number: '$.number'}     other fields to capture
 *   lookup:   {endpoint: '/customers?email={email}', items_path: '$.items[*]', identifier_path: '$.uuid'}
 *   update:   {endpoint: '/customers/{id}', method: PUT}     upsert
 *   patch:    {endpoint: '/customers/{id}', method: PATCH}   deferred fields (default: update)
 *   delete:   {endpoint: '/customers/{id}'}                  teardown
 */
final readonly class RestHandlerFactory implements HandlerFactoryInterface
{
    /** Retries apply only to these methods, so that a creation is never sent twice. */
    private const array RETRIED_METHODS = ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'];

    public function __construct(
        private HttpClientInterface $httpClient,
        private AuthenticatorFactory $authenticators = new AuthenticatorFactory(),
        private int $retryDelayMs = 500,
    ) {
    }

    public static function type(): string
    {
        return 'rest';
    }

    public function configureConnection(OptionsResolver $resolver): void
    {
        $resolver
            ->define('base_uri')->required()->allowedTypes('string')
            ->define('auth')->default(['type' => 'none'])->allowedTypes('array')
            ->define('headers')->default([])->allowedTypes('string[]')
            ->define('concurrency')->default(8)->allowedTypes('int')
            ->define('timeout')->default(30.0)->allowedTypes('int', 'float')
            ->define('connect_timeout')->default(null)->allowedTypes('null', 'int', 'float')
                ->info('Seconds allowed for DNS, TCP and TLS.')
            ->define('retries')->default(0)->allowedTypes('int')
                ->info('Retries of GET, HEAD, OPTIONS, PUT and DELETE requests after a network error or HTTP 502, 503 or 504.')
            ->define('verify_peer')->default(true)->allowedTypes('bool')
        ;
    }

    public function configureStep(OptionsResolver $resolver): void
    {
        $resolver
            ->define('endpoint')->required()->allowedTypes('string')
            ->define('method')->default('POST')->allowedValues('POST', 'PUT', 'PATCH')
            ->define('envelope')->default(null)->allowedTypes('null', 'string')
            ->define('headers')->default([])->allowedTypes('string[]')
            ->define('capture')->default(null)->allowedTypes('null', 'string[]')
            ->define('identifier_path')->default(null)->allowedTypes('null', 'string')
                ->info('Where the entity identifier is in the create response; default "$.<identifier>".')
            ->define('expected_status')->default(null)->allowedTypes('null', 'int[]')
            ->define('lookup')->default(null)->allowedTypes('null', 'array')
                ->normalize(static fn (Options $o, ?array $v): ?array => null === $v ? null : self::nested($v, 'lookup', static function (OptionsResolver $r): void {
                    $r->define('endpoint')->required()->allowedTypes('string')
                        ->define('items_path')->default('$[*]')->allowedTypes('string')
                        ->define('capture')->default(null)->allowedTypes('null', 'string[]')
                        ->define('identifier_path')->default(null)->allowedTypes('null', 'string');
                }))
            ->define('patch')->default(null)->allowedTypes('null', 'array')
                ->info('Partial update used for deferred fields; default: "update".')
                ->normalize(static fn (Options $o, ?array $v): ?array => null === $v ? null : self::nested($v, 'patch', static function (OptionsResolver $r): void {
                    $r->define('endpoint')->required()->allowedTypes('string')
                        ->define('method')->default('PATCH')->allowedValues('POST', 'PUT', 'PATCH');
                }))
            ->define('delete')->default(null)->allowedTypes('null', 'array')
                ->info('Used by teardown: {endpoint: /customers/{id}}.')
                ->normalize(static fn (Options $o, ?array $v): ?array => null === $v ? null : self::nested($v, 'delete', static function (OptionsResolver $r): void {
                    $r->define('endpoint')->required()->allowedTypes('string')
                        ->define('method')->default('DELETE')->allowedValues('DELETE', 'POST', 'PUT', 'PATCH');
                }))
            ->define('update')->default(null)->allowedTypes('null', 'array')
                ->normalize(static fn (Options $o, ?array $v): ?array => null === $v ? null : self::nested($v, 'update', static function (OptionsResolver $r): void {
                    $r->define('endpoint')->required()->allowedTypes('string')
                        ->define('method')->default('PUT')->allowedValues('POST', 'PUT', 'PATCH');
                }))
        ;
    }

    public function capturedFields(EntityMapping $entity, StepMapping $step): array
    {
        return array_keys(CaptureMap::forCreate($entity, $step->options, true));
    }

    /**
     * @param array<mixed>                    $value
     * @param \Closure(OptionsResolver): void $configure
     *
     * @return array<string, mixed>
     */
    private static function nested(array $value, string $name, \Closure $configure): array
    {
        $resolver = new OptionsResolver();
        $configure($resolver);

        try {
            return Arrays::stringKeyed($resolver->resolve($value));
        } catch (OptionsExceptionInterface $e) {
            throw new InvalidOptionsException(\sprintf('Option "%s": %s', $name, $e->getMessage()), previous: $e);
        }
    }

    public function connect(ConnectionDefinition $connection, array $options): ConnectionHandlerInterface
    {
        \assert(\is_string($options['base_uri']) && \is_int($options['concurrency']));
        $timeout = \is_float($options['timeout']) || \is_int($options['timeout']) ? (float) $options['timeout'] : 30.0;

        $headers = Arrays::stringMap($options['headers']) ?? [];
        $client = $this->httpClient->withOptions([
            'base_uri' => rtrim($options['base_uri'], '/').'/',
            'headers' => ['Accept' => 'application/json'] + $headers,
            'timeout' => $timeout,
            'max_connect_duration' => \is_float($options['connect_timeout']) || \is_int($options['connect_timeout']) ? (float) $options['connect_timeout'] : 0,
            // A redirect could lead to a host that allowed_hosts does not list.
            'max_redirects' => 0,
            'verify_peer' => (bool) $options['verify_peer'],
            'verify_host' => (bool) $options['verify_peer'],
        ]);
        if (\is_int($options['retries']) && $options['retries'] > 0) {
            $client = new RetryableHttpClient($client, new GenericRetryStrategy(
                array_fill_keys([0, 502, 503, 504], self::RETRIED_METHODS),
                $this->retryDelayMs,
            ), $options['retries']);
        }

        $auth = Arrays::nullableStringKeyed($options['auth']) ?? [];

        return new RestConnectionHandler(
            $client,
            $this->authenticators->create($auth, $client, $connection->id()),
            $options['base_uri'],
            max(1, $options['concurrency']),
        );
    }
}
