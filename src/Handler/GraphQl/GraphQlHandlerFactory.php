<?php

declare(strict_types=1);

namespace App\Handler\GraphQl;

use App\Core\Config\ConnectionDefinition;
use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\HandlerFactoryInterface;
use App\Core\Util\Arrays;
use App\Handler\Rest\Auth\AuthenticatorFactory;
use App\Handler\Rest\CaptureMap;
use Symfony\Component\OptionsResolver\Exception\ExceptionInterface as OptionsExceptionInterface;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Writes fixtures through GraphQL mutations, authenticated like REST connections.
 *
 * Connection options (environment file):
 *   endpoint:    https://shop.internal/graphql
 *   auth:        {type: client_credentials, ...}     same as REST
 *   headers, concurrency, timeout, verify_peer       same as REST
 *
 * Step options (app file):
 *   mutation: 'mutation($input: ProductInput!) { createProduct(input: $input) { product { id sku } } }'
 *   input:    input                     variable receiving the payload; null: payload fields are the variables
 *   result_path: '$.data.createProduct.product'   the created object; default: first field of "data"
 *   identifier_path: '$.id'            relative to the result; default "$.<identifier>"
 *   capture:  {sku: '$.sku'}           other fields, relative to the result
 *   lookup:   {query: 'query($sku: String!) { product(sku: $sku) { id } }', result_path: '$.data.product'}
 *             variables are the natural key fields (or lookup criteria)
 *   update:   {mutation: 'mutation($id: ID!, $input: ProductInput!) { updateProduct(id: $id, input: $input) { id } }'}
 *             upsert and deferred fields; variables: the identifier and the input
 *   delete:   {mutation: 'mutation($id: ID!) { deleteProduct(id: $id) { id } }'}   teardown
 */
final readonly class GraphQlHandlerFactory implements HandlerFactoryInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private AuthenticatorFactory $authenticators = new AuthenticatorFactory(),
    ) {
    }

    public static function type(): string
    {
        return 'graphql';
    }

    public function configureConnection(OptionsResolver $resolver): void
    {
        $resolver
            ->define('endpoint')->required()->allowedTypes('string')
            ->define('auth')->default(['type' => 'none'])->allowedTypes('array')
            ->define('headers')->default([])->allowedTypes('string[]')
            ->define('concurrency')->default(8)->allowedTypes('int')
            ->define('timeout')->default(30.0)->allowedTypes('int', 'float')
            ->define('connect_timeout')->default(null)->allowedTypes('null', 'int', 'float')
                ->info('Seconds allowed for DNS, TCP and TLS.')
            ->define('verify_peer')->default(true)->allowedTypes('bool')
        ;
    }

    public function configureStep(OptionsResolver $resolver): void
    {
        $resolver
            ->define('mutation')->required()->allowedTypes('string')
            ->define('input')->default('input')->allowedTypes('null', 'string')
            ->define('result_path')->default('$.data.*')->allowedTypes('string')
            ->define('identifier_path')->default(null)->allowedTypes('null', 'string')
            ->define('capture')->default(null)->allowedTypes('null', 'string[]')
            ->define('lookup')->default(null)->allowedTypes('null', 'array')
                ->normalize(static fn (Options $o, ?array $v): ?array => null === $v ? null : self::nested($v, 'lookup', static function (OptionsResolver $r): void {
                    $r->define('query')->required()->allowedTypes('string')
                        ->define('result_path')->default('$.data.*')->allowedTypes('string')
                        ->define('identifier_path')->default(null)->allowedTypes('null', 'string')
                        ->define('capture')->default(null)->allowedTypes('null', 'string[]');
                }))
            ->define('update')->default(null)->allowedTypes('null', 'array')
                ->normalize(static fn (Options $o, ?array $v): ?array => null === $v ? null : self::nested($v, 'update', static function (OptionsResolver $r): void {
                    $r->define('mutation')->required()->allowedTypes('string')
                        ->define('input')->default('input')->allowedTypes('null', 'string');
                }))
            ->define('delete')->default(null)->allowedTypes('null', 'array')
                ->normalize(static fn (Options $o, ?array $v): ?array => null === $v ? null : self::nested($v, 'delete', static function (OptionsResolver $r): void {
                    $r->define('mutation')->required()->allowedTypes('string');
                }))
        ;
    }

    public function capturedFields(EntityMapping $entity, StepMapping $step): array
    {
        return array_keys(CaptureMap::forCreate($entity, $step->options, true));
    }

    public function connect(ConnectionDefinition $connection, array $options): ConnectionHandlerInterface
    {
        \assert(\is_string($options['endpoint']) && \is_int($options['concurrency']));
        $timeout = \is_float($options['timeout']) || \is_int($options['timeout']) ? (float) $options['timeout'] : 30.0;

        $client = $this->httpClient->withOptions([
            'headers' => ['Accept' => 'application/json'] + (Arrays::stringMap($options['headers']) ?? []),
            'timeout' => $timeout,
            'max_connect_duration' => \is_float($options['connect_timeout']) || \is_int($options['connect_timeout']) ? (float) $options['connect_timeout'] : 0,
            // A redirect could lead to a host that allowed_hosts does not list.
            'max_redirects' => 0,
            'verify_peer' => (bool) $options['verify_peer'],
            'verify_host' => (bool) $options['verify_peer'],
        ]);

        return new GraphQlConnectionHandler(
            $client,
            $this->authenticators->create(Arrays::nullableStringKeyed($options['auth']) ?? [], $client, $connection->id()),
            $options['endpoint'],
            max(1, $options['concurrency']),
        );
    }

    /**
     * @param array<mixed> $value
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
}
