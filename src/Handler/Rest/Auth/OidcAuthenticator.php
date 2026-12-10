<?php

declare(strict_types=1);

namespace App\Handler\Rest\Auth;

use App\Core\Exception\HandlerException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OAuth2 / OpenID Connect bearer tokens, cached until shortly before they expire: in memory, and in the
 * shared cache when one is given, so that other runs and workers reuse them.
 *
 *  - client_credentials: the client's service account;
 *  - password: a given user (resource owner password grant);
 *  - token_exchange (RFC 8693): act as another user, e.g. Keycloak impersonation with
 *    "requested_subject". The subject comes from the fixture "_as" field or "requested_subject".
 */
final class OidcAuthenticator implements Authenticator
{
    private const string TOKEN_EXCHANGE = 'urn:ietf:params:oauth:grant-type:token-exchange';
    private const string ACCESS_TOKEN_TYPE = 'urn:ietf:params:oauth:token-type:access_token';

    /** @var array<string, array{token: string, expires: float}> subject => token */
    private array $tokens = [];

    /** @var array<string, true> keys of the shared cache this authenticator used */
    private array $cacheKeys = [];

    private ?string $tokenEndpoint = null;

    /** @var array{token: string, expires: float}|null the client's own token, exchanged for each subject */
    private ?array $actorToken = null;

    /**
     * @param array<string, mixed> $config resolved by RestHandlerFactory
     */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly string $grant,
        private readonly array $config,
        private readonly ?CacheInterface $cache = null,
        private readonly string $secret = '',
    ) {
    }

    public function headers(?string $subject = null): array
    {
        $subject ??= $this->optional($this->config, 'requested_subject');
        $cacheKey = $subject ?? '';

        $cached = $this->tokens[$cacheKey] ?? null;
        if (null === $cached || $cached['expires'] <= microtime(true)) {
            $cached = $this->tokens[$cacheKey] = $this->shared($subject);
        }

        return ['Authorization' => 'Bearer '.$cached['token']];
    }

    public function invalidate(): void
    {
        $this->tokens = [];
        $this->actorToken = null;
        foreach (array_keys($this->cacheKeys) as $key) {
            $this->cache?->delete($key);
        }
        $this->cacheKeys = [];
    }

    public function hosts(): array
    {
        $url = $this->optional($this->config, 'token_endpoint') ?? $this->optional($this->config, 'issuer');
        $host = null === $url ? null : parse_url($url, \PHP_URL_HOST);

        return \is_string($host) ? [$host] : [];
    }

    /**
     * @return array{token: string, expires: float}
     */
    private function shared(?string $subject): array
    {
        if (!$this->cache instanceof CacheInterface) {
            return $this->fetch($subject);
        }

        // The key depends on every value that changes the token. It is an HMAC keyed by the application
        // secret, so the credentials can neither be read from it nor guessed offline from a copy of the cache.
        $key = 'oidc_token.'.hash_hmac('sha256', serialize([$this->grant, $subject, array_intersect_key($this->config, array_flip([
            'token_endpoint', 'issuer', 'client_id', 'client_secret', 'client_auth', 'scope', 'audience',
            'username', 'password', 'subject_token', 'requested_token_type',
        ]))]), $this->secret);
        $this->cacheKeys[$key] = true;

        $cached = $this->cache->get($key, function (ItemInterface $item) use ($subject): array {
            $token = $this->fetch($subject);
            $item->expiresAfter(max(1, (int) floor($token['expires'] - microtime(true))));

            return $token;
        });

        if ($cached['expires'] > microtime(true)) {
            return $cached;
        }
        $this->cache->delete($key);

        return $this->fetch($subject);
    }

    /**
     * @return array{token: string, expires: float}
     */
    private function fetch(?string $subject): array
    {
        $body = match ($this->grant) {
            'client_credentials' => ['grant_type' => 'client_credentials'],
            'password' => [
                'grant_type' => 'password',
                'username' => $this->required($this->config, 'username'),
                'password' => $this->required($this->config, 'password'),
            ],
            'token_exchange' => array_filter([
                'grant_type' => self::TOKEN_EXCHANGE,
                'subject_token' => $this->optional($this->config, 'subject_token') ?? $this->actorToken()['token'],
                'subject_token_type' => self::ACCESS_TOKEN_TYPE,
                'requested_token_type' => $this->optional($this->config, 'requested_token_type') ?? self::ACCESS_TOKEN_TYPE,
                'requested_subject' => $subject,
            ], static fn (?string $v): bool => null !== $v),
            default => throw new HandlerException(\sprintf('Unsupported OIDC grant "%s".', $this->grant)),
        };

        return $this->request($body);
    }

    /**
     * @return array{token: string, expires: float}
     */
    private function actorToken(): array
    {
        if (null === $this->actorToken || $this->actorToken['expires'] <= microtime(true)) {
            $this->actorToken = $this->request(['grant_type' => 'client_credentials']);
        }

        return $this->actorToken;
    }

    /**
     * @param array<string, string> $body
     *
     * @return array{token: string, expires: float}
     */
    private function request(array $body): array
    {
        $body += array_filter([
            'scope' => $this->optional($this->config, 'scope'),
            'audience' => $this->optional($this->config, 'audience'),
        ], static fn (?string $v): bool => null !== $v);

        $clientId = $this->required($this->config, 'client_id');
        $secret = $this->optional($this->config, 'client_secret');
        $headers = [];
        if ('basic' === ($this->config['client_auth'] ?? 'post')) {
            $headers['Authorization'] = 'Basic '.base64_encode(rawurlencode($clientId).':'.rawurlencode($secret ?? ''));
        } else {
            $body += array_filter(['client_id' => $clientId, 'client_secret' => $secret], static fn (?string $v): bool => null !== $v);
        }

        $response = $this->client->request('POST', $this->tokenEndpoint(), ['body' => $body, 'headers' => $headers]);
        $status = $response->getStatusCode();
        $content = $response->getContent(false);
        $data = json_decode($content, true);

        if ($status >= 300 || !\is_array($data) || !\is_string($data['access_token'] ?? null)) {
            throw new HandlerException(\sprintf('OIDC %s token request to %s failed (HTTP %d): %s', $body['grant_type'] ?? '?', $this->tokenEndpoint(), $status, mb_substr($content, 0, 500)));
        }

        $expiresIn = is_numeric($data['expires_in'] ?? null) ? (float) $data['expires_in'] : 300.0;

        return ['token' => $data['access_token'], 'expires' => microtime(true) + max(1.0, $expiresIn - 30.0)];
    }

    private function tokenEndpoint(): string
    {
        if (null !== $this->tokenEndpoint) {
            return $this->tokenEndpoint;
        }

        $endpoint = $this->optional($this->config, 'token_endpoint');
        if (null === $endpoint) {
            $issuer = $this->optional($this->config, 'issuer') ?? throw new HandlerException('OIDC authentication needs "issuer" or "token_endpoint".');
            $discovery = $this->client->request('GET', rtrim($issuer, '/').'/.well-known/openid-configuration')->toArray();
            $endpoint = \is_string($discovery['token_endpoint'] ?? null) ? $discovery['token_endpoint'] : throw new HandlerException(\sprintf('No token_endpoint in the discovery document of %s.', $issuer));
            // allowed_hosts is checked against the issuer host before the discovery document is read.
            $host = parse_url($endpoint, \PHP_URL_HOST);
            if ($host !== parse_url($issuer, \PHP_URL_HOST)) {
                throw new HandlerException(\sprintf('The discovery document of %s names a token endpoint on another host (%s): set "token_endpoint" instead of "issuer".', $issuer, \is_string($host) ? $host : $endpoint));
            }
        }

        return $this->tokenEndpoint = $endpoint;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function optional(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;

        return \is_scalar($value) && '' !== (string) $value ? (string) $value : null;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function required(array $config, string $key): string
    {
        return $this->optional($config, $key) ?? throw new HandlerException(\sprintf('OIDC authentication needs "%s".', $key));
    }
}
