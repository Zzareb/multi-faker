<?php

declare(strict_types=1);

namespace App\Handler\Rest\Auth;

use App\Core\Exception\ConfigurationException;
use App\Core\Util\Arrays;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\OptionsResolver\Exception\ExceptionInterface as OptionsException;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the authenticator of a REST connection from its "auth" option.
 */
final readonly class AuthenticatorFactory
{
    public function __construct(
        #[Autowire(service: 'multi_faker.token_cache')]
        private ?CacheInterface $tokenCache = null,
        #[Autowire(param: 'kernel.secret')]
        private string $secret = '',
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public function create(array $config, HttpClientInterface $client, string $connectionId): Authenticator
    {
        $resolver = new OptionsResolver();
        $resolver
            ->define('type')->default(AuthType::None->value)->allowedValues(...array_column(AuthType::cases(), 'value'))
            // bearer / api_key
            ->define('token')->default(null)->allowedTypes('null', 'string')
            ->define('header')->default('X-Api-Key')->allowedTypes('string')
            ->define('key')->default(null)->allowedTypes('null', 'string')
            // OIDC
            ->define('issuer')->default(null)->allowedTypes('null', 'string')
            ->define('token_endpoint')->default(null)->allowedTypes('null', 'string')
            ->define('client_id')->default(null)->allowedTypes('null', 'string')
            ->define('client_secret')->default(null)->allowedTypes('null', 'string')
            ->define('client_auth')->default('post')->allowedValues('post', 'basic')
            ->define('scope')->default(null)->allowedTypes('null', 'string')
            ->define('audience')->default(null)->allowedTypes('null', 'string')
            ->define('username')->default(null)->allowedTypes('null', 'string')
            ->define('password')->default(null)->allowedTypes('null', 'string')
            ->define('subject_token')->default(null)->allowedTypes('null', 'string')
            ->define('requested_subject')->default(null)->allowedTypes('null', 'string')
            ->define('requested_token_type')->default(null)->allowedTypes('null', 'string')
        ;

        try {
            $options = Arrays::stringKeyed($resolver->resolve($config));
        } catch (OptionsException $e) {
            throw new ConfigurationException(\sprintf('Connection "%s", auth: %s', $connectionId, $e->getMessage()), previous: $e);
        }

        $type = \is_string($options['type']) ? $options['type'] : 'none';

        return match ($type) {
            'none' => new StaticHeaderAuthenticator(),
            'bearer' => new StaticHeaderAuthenticator(['Authorization' => 'Bearer '.$this->required($options, 'token', $connectionId)]),
            'api_key' => new StaticHeaderAuthenticator([$this->required($options, 'header', $connectionId) => $this->required($options, 'key', $connectionId)]),
            default => $this->oidc($type, $options, $client, $connectionId),
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private function oidc(string $grant, array $options, HttpClientInterface $client, string $connectionId): OidcAuthenticator
    {
        $this->required($options, 'client_id', $connectionId);
        if (null === $options['issuer'] && null === $options['token_endpoint']) {
            throw new ConfigurationException(\sprintf('Connection "%s", auth: "%s" needs "issuer" (discovery) or "token_endpoint".', $connectionId, $grant));
        }
        if ('password' === $grant) {
            $this->required($options, 'username', $connectionId);
            $this->required($options, 'password', $connectionId);
        }

        return new OidcAuthenticator($client, $grant, $options, $this->tokenCache, $this->secret);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function required(array $options, string $key, string $connectionId): string
    {
        $value = $options[$key] ?? null;

        return \is_string($value) && '' !== $value ? $value : throw new ConfigurationException(\sprintf('Connection "%s", auth: "%s" is required for type "%s".', $connectionId, $key, \is_string($options['type'] ?? null) ? $options['type'] : '?'));
    }
}
