<?php

declare(strict_types=1);

namespace App\Tests\Unit\Handler;

use App\Core\Config\ConnectionDefinition;
use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;
use App\Core\Exception\HandlerException;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\HandlerRegistry;
use App\Core\Handler\WriteItem;
use App\Handler\Rest\RestHandlerFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RestConnectionHandlerTest extends TestCase
{
    /** @var list<string> */
    private array $requests = [];

    private int $tokenRequests = 0;

    /** @var array<string, array{id: string, username: string}> */
    private array $users = [];

    public function testCreatesWithClientCredentialsAndCapturesFromLocation(): void
    {
        $handler = $this->connect();

        $captured = $handler->write($this->entity(), $this->step(), WriteMode::Insert, [
            $this->item('alice', ['username' => 'alice']),
            $this->item('bob', ['username' => 'bob']),
        ]);

        self::assertSame([['id' => 'u-alice'], ['id' => 'u-bob']], $captured);
        self::assertSame(1, $this->tokenRequests, 'the token is cached');
        self::assertContains('POST https://iam.test/admin/users {"username":"alice"}', $this->requests);
        self::assertSame(['iam.test', 'sso.test'], $handler->targetHosts());
    }

    public function testSkipExistingLooksUpByNaturalKey(): void
    {
        $this->users['alice'] = ['id' => 'existing-alice', 'username' => 'alice'];
        $handler = $this->connect();

        $captured = $handler->write($this->entity(), $this->step(), WriteMode::SkipExisting, [
            $this->item('alice', ['username' => 'alice']),
            $this->item('bob', ['username' => 'bob']),
        ]);

        self::assertSame([['id' => 'existing-alice', '@existed' => true], ['id' => 'u-bob']], $captured);
        self::assertNotContains('POST https://iam.test/admin/users {"username":"alice"}', $this->requests);
    }

    public function testUpsertUpdatesExistingResources(): void
    {
        $this->users['alice'] = ['id' => 'existing-alice', 'username' => 'alice'];
        $handler = $this->connect();

        $handler->write($this->entity(), $this->step(), WriteMode::Upsert, [$this->item('alice', ['username' => 'alice', 'email' => 'new@x.test'])]);

        self::assertContains('PUT https://iam.test/admin/users/existing-alice {"username":"alice","email":"new@x.test"}', $this->requests);
    }

    public function testErrorsCarryTheFixtureAndResponse(): void
    {
        $handler = $this->connect();

        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageIsOrContains('iam.user.conflict: POST /admin/users returned HTTP 409: {"error":"exists"}');

        $handler->write($this->entity(), $this->step(), WriteMode::Insert, [$this->item('conflict', ['username' => 'conflict'])]);
    }

    public function testAFailedBatchReportsItsOwnErrorNotTheHttpClientOne(): void
    {
        $handler = $this->connect();

        // Two failing requests in one concurrent batch: the second response must not be left unread,
        // or its destructor throws the HTTP client's generic "409 Conflict returned for ..." instead.
        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageIsOrContains('iam.user.conflict: POST /admin/users returned HTTP 409');

        $handler->write($this->entity(), $this->step(), WriteMode::Insert, [
            $this->item('conflict', ['username' => 'conflict']),
            $this->item('conflict_too', ['username' => 'conflict']),
        ]);
    }

    public function testAPasswordGrantClientWithCustomHeaders(): void
    {
        // As an Okta "password" client behind a gateway that needs its own headers.
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[$url] = $options;
            if ('https://okta.test/oauth2/default/.well-known/openid-configuration' === $url) {
                return new JsonMockResponse(['token_endpoint' => 'https://okta.test/oauth2/default/v1/token']);
            }
            if ('https://okta.test/oauth2/default/v1/token' === $url) {
                return new JsonMockResponse(['access_token' => 'okta-token', 'expires_in' => 3600]);
            }

            return new MockResponse('', ['http_code' => 201, 'response_headers' => ['Location' => '/admin/users/u-1']]);
        });

        $handler = new HandlerRegistry([new RestHandlerFactory($client)])->connect(new ConnectionDefinition('iam', 'api', 'rest', [
            'base_uri' => 'https://gateway.test',
            'headers' => ['x-custom-header' => 'custom-value', 'user-agent' => 'multi-faker'],
            'connect_timeout' => 3,
            'auth' => [
                'type' => 'password', 'issuer' => 'https://okta.test/oauth2/default', 'client_id' => 'app', 'client_secret' => 'secret',
                'username' => 'svc', 'password' => 'pw', 'scope' => 'openid', 'client_auth' => 'basic',
            ],
        ]));
        $handler->write($this->entity(), $this->step(), WriteMode::Insert, [$this->item('alice', ['username' => 'alice'])]);

        $token = $requests['https://okta.test/oauth2/default/v1/token'];
        self::assertSame('grant_type=password&username=svc&password=pw&scope=openid', $token['body']);
        self::assertIsArray($token['headers']);
        self::assertContains('Authorization: Basic '.base64_encode('app:secret'), $token['headers']);

        $create = $requests['https://gateway.test/admin/users'];
        self::assertIsArray($create['headers']);
        foreach (['x-custom-header: custom-value', 'user-agent: multi-faker', 'Authorization: Bearer okta-token'] as $header) {
            self::assertContains($header, $create['headers']);
        }
        self::assertSame(3.0, $create['max_connect_duration']);
        self::assertSame(0, $create['max_redirects'], 'a redirect could lead to a host that allowed_hosts does not list');
        self::assertSame(0, $token['max_redirects']);
    }

    public function testAbsoluteEndpointsAreRefused(): void
    {
        $handler = $this->connect();
        $registry = new HandlerRegistry([new RestHandlerFactory(new MockHttpClient())]);
        $step = new StepMapping('iam.api', null, $registry->resolveStepOptions('rest', ['endpoint' => 'https://elsewhere.test/users'], 'test'));

        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageIsOrContains('iam.user.alice: endpoint "https://elsewhere.test/users" must be a path under base_uri');

        $handler->write($this->entity(), $step, WriteMode::Insert, [$this->item('alice', ['username' => 'alice'])]);
    }

    public function testADiscoveredTokenEndpointMustBeOnTheIssuerHost(): void
    {
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_ends_with($url, '/.well-known/openid-configuration')
            ? new JsonMockResponse(['token_endpoint' => 'https://login.elsewhere.test/token'])
            : new MockResponse('', ['http_code' => 500]));
        $handler = new HandlerRegistry([new RestHandlerFactory($client)])->connect(new ConnectionDefinition('iam', 'api', 'rest', [
            'base_uri' => 'https://iam.test',
            'auth' => ['type' => 'client_credentials', 'issuer' => 'https://sso.test/realms/x', 'client_id' => 'app', 'client_secret' => 'secret'],
        ]));

        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageIsOrContains('token endpoint on another host (login.elsewhere.test)');

        $handler->write($this->entity(), $this->step(), WriteMode::Insert, [$this->item('alice', ['username' => 'alice'])]);
    }

    public function testATransportErrorInABatchKeepsItsFixture(): void
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => str_contains(\is_string($options['body'] ?? null) ? $options['body'] : '', 'alice')
            ? new MockResponse('', ['error' => 'Connection reset'])
            : new MockResponse('{"error":"exists"}', ['http_code' => 409]));
        $handler = new HandlerRegistry([new RestHandlerFactory($client)])->connect(new ConnectionDefinition('iam', 'api', 'rest', ['base_uri' => 'https://iam.test']));

        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageIsOrContains('iam.user.alice: POST /admin/users failed: Connection reset');

        $handler->write($this->entity(), $this->step(), WriteMode::Insert, [
            $this->item('alice', ['username' => 'alice']),
            $this->item('bob', ['username' => 'bob']),
        ]);
    }

    public function testRetriesIdempotentRequestsButNeverACreation(): void
    {
        $calls = [];
        $client = new MockHttpClient(static function (string $method) use (&$calls): MockResponse {
            $calls[] = $method;
            if ('GET' === $method) {
                return 1 === \count($calls) ? new MockResponse('', ['http_code' => 503]) : new JsonMockResponse([]);
            }

            return new MockResponse('{"error":"busy"}', ['http_code' => 503]);
        });
        $handler = new HandlerRegistry([new RestHandlerFactory($client, retryDelayMs: 0)])->connect(new ConnectionDefinition('iam', 'api', 'rest', [
            'base_uri' => 'https://iam.test',
            'retries' => 2,
        ]));

        try {
            $handler->write($this->entity(), $this->step(), WriteMode::SkipExisting, [$this->item('bob', ['username' => 'bob'])]);
            self::fail('the creation failed');
        } catch (HandlerException $e) {
            self::assertStringContainsString('POST /admin/users returned HTTP 503', $e->getMessage());
        }

        self::assertSame(['GET', 'GET', 'POST'], $calls, 'the lookup is retried once, the creation is sent once');
    }

    private function connect(): ConnectionHandlerInterface
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $body = \is_string($options['body'] ?? null) ? $options['body'] : '';
            $this->requests[] = trim($method.' '.$url.' '.$body);

            if ('https://sso.test/token' === $url) {
                ++$this->tokenRequests;
                self::assertStringContainsString('grant_type=client_credentials', $body);
                self::assertStringContainsString('client_id=multi-faker', $body);

                return new JsonMockResponse(['access_token' => 'token-'.$this->tokenRequests, 'expires_in' => 300]);
            }

            self::assertIsArray($options['headers']);
            self::assertContains('Authorization: Bearer token-1', $options['headers']);

            if ('GET' === $method && preg_match('/username=(\w+)/', $url, $m)) {
                return new JsonMockResponse(isset($this->users[$m[1]]) ? [$this->users[$m[1]]] : []);
            }
            if ('POST' === $method) {
                $data = json_decode($body, true);
                $username = \is_array($data) && \is_string($data['username'] ?? null) ? $data['username'] : '';
                if ('conflict' === $username) {
                    return new MockResponse('{"error":"exists"}', ['http_code' => 409]);
                }

                return new MockResponse('', ['http_code' => 201, 'response_headers' => ['Location' => 'https://iam.test/admin/users/u-'.$username]]);
            }

            return new MockResponse('', ['http_code' => 204]);
        });

        $registry = new HandlerRegistry([new RestHandlerFactory($client)]);

        return $registry->connect(new ConnectionDefinition('iam', 'api', 'rest', [
            'base_uri' => 'https://iam.test',
            'auth' => ['type' => 'client_credentials', 'token_endpoint' => 'https://sso.test/token', 'client_id' => 'multi-faker', 'client_secret' => 's3cr3t'],
        ]));
    }

    private function entity(): EntityMapping
    {
        return new EntityMapping('iam', 'user', 'id', ['username'], null, [$this->step()]);
    }

    private function step(): StepMapping
    {
        $registry = new HandlerRegistry([new RestHandlerFactory(new MockHttpClient())]);

        return new StepMapping('iam.api', null, $registry->resolveStepOptions('rest', [
            'endpoint' => '/admin/users',
            'capture' => ['id' => 'header:Location | basename'],
            'lookup' => ['endpoint' => '/admin/users?username={username}&exact=true', 'capture' => ['id' => '$.id']],
            'update' => ['endpoint' => '/admin/users/{id}'],
        ], 'test'));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function item(string $key, array $payload): WriteItem
    {
        return new WriteItem('iam.user.'.$key, $payload, $payload);
    }
}
