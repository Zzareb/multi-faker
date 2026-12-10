<?php

declare(strict_types=1);

namespace App\Handler\Rest\Auth;

use App\Core\Exception\HandlerException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OAuth2 / OpenID Connect bearer tokens, cached until shortly before they expire.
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

    private ?string $tokenEndpoint = null;

    /**
     * @param array<string, mixed> $config resolved by RestHandlerFactory
     */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly string $grant,
        private readonly array $config,
    ) {
    }

    public function headers(?string $subject = null): array
    {
        $subject ??= $this->optional($this->config, 'requested_subject');
        $cacheKey = $subject ?? '';

        $cached = $this->tokens[$cacheKey] ?? null;
        if (null === $cached || $cached['expires'] <= microtime(true)) {
            $cached = $this->tokens[$cacheKey] = $this->fetch($subject);
        }

        return ['Authorization' => 'Bearer '.$cached['token']];
    }

    public function invalidate(): void
    {
        $this->tokens = [];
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
                'subject_token' => $this->optional($this->config, 'subject_token') ?? $this->request(['grant_type' => 'client_credentials'])['token'],
                'subject_token_type' => self::ACCESS_TOKEN_TYPE,
                'requested_token_type' => $this->optional($this->config, 'requested_token_type') ?? self::ACCESS_TOKEN_TYPE,
                'requested_subject' => $subject,
            ], static fn (?string $v): bool => null !== $v),
            default => throw new HandlerException(\sprintf('Unsupported OIDC grant "%s".', $this->grant)),
        };

        return $this->request($body);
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
