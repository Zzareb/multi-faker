<?php

declare(strict_types=1);

namespace App\Tests\Unit\Handler;

use App\Handler\Rest\Auth\OidcAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class OidcAuthenticatorTest extends TestCase
{
    private const array CONFIG = [
        'token_endpoint' => 'https://sso.test/token', 'client_id' => 'app', 'client_secret' => 'secret',
        'username' => 'svc', 'password' => 'pw', 'scope' => 'openid', 'client_auth' => 'post',
    ];

    private const string EXCHANGE = 'urn:ietf:params:oauth:grant-type:token-exchange';

    private int $tokens = 0;

    public function testATokenIsSharedThroughTheCacheUntilA401(): void
    {
        $cache = new ArrayAdapter();

        $first = $this->authenticator($cache);
        self::assertSame(['Authorization' => 'Bearer token-1'], $first->headers());
        self::assertSame(['Authorization' => 'Bearer token-1'], $this->authenticator($cache)->headers(), 'another run reuses the token');

        $first->invalidate();
        self::assertSame(['Authorization' => 'Bearer token-2'], $this->authenticator($cache)->headers(), 'a rejected token is removed from the cache');
        self::assertSame(2, $this->tokens);
    }

    public function testTokensOfOtherCredentialsAreNotShared(): void
    {
        $cache = new ArrayAdapter();

        $this->authenticator($cache)->headers();
        $this->authenticator($cache, ['username' => 'other'])->headers();
        $this->authenticator($cache, ['client_secret' => 'rotated'])->headers();
        $this->authenticator($cache)->headers('impersonated.user');

        self::assertSame(4, $this->tokens);
        foreach ($cache->getValues() as $key => $value) {
            self::assertStringNotContainsString('secret', $key.serialize($value), 'secrets are not stored');
        }
    }

    public function testTokenExchangeGetsItsOwnTokenOnce(): void
    {
        $grants = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$grants): JsonMockResponse {
            parse_str(\is_string($options['body'] ?? null) ? $options['body'] : '', $body);
            $grants[] = \is_string($body['grant_type'] ?? null) ? $body['grant_type'] : '';

            return new JsonMockResponse(['access_token' => 'token-'.\count($grants), 'expires_in' => 300]);
        });
        $authenticator = new OidcAuthenticator($client, 'token_exchange', self::CONFIG);

        foreach (['u1', 'u2', 'u3'] as $user) {
            $authenticator->headers($user);
        }

        self::assertSame(['client_credentials', self::EXCHANGE, self::EXCHANGE, self::EXCHANGE], $grants);
    }

    public function testCacheKeysDependOnTheApplicationSecret(): void
    {
        $cache = new ArrayAdapter();
        $client = new MockHttpClient(fn (): JsonMockResponse => new JsonMockResponse(['access_token' => 'token-'.++$this->tokens, 'expires_in' => 300]));

        new OidcAuthenticator($client, 'password', self::CONFIG, $cache, 'app-secret-1')->headers();
        new OidcAuthenticator($client, 'password', self::CONFIG, $cache, 'app-secret-2')->headers();

        self::assertSame(2, $this->tokens, 'the key is an HMAC: a copy of the cache does not allow guessing the credentials offline');
    }

    /**
     * @param array<string, string> $config
     */
    private function authenticator(ArrayAdapter $cache, array $config = []): OidcAuthenticator
    {
        $client = new MockHttpClient(fn (): JsonMockResponse => new JsonMockResponse(['access_token' => 'token-'.++$this->tokens, 'expires_in' => 300]));

        return new OidcAuthenticator($client, 'password', $config + self::CONFIG, $cache);
    }
}
