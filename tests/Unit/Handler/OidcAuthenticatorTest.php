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

    /**
     * @param array<string, string> $config
     */
    private function authenticator(ArrayAdapter $cache, array $config = []): OidcAuthenticator
    {
        $client = new MockHttpClient(fn (): JsonMockResponse => new JsonMockResponse(['access_token' => 'token-'.++$this->tokens, 'expires_in' => 300]));

        return new OidcAuthenticator($client, 'password', $config + self::CONFIG, $cache);
    }
}
