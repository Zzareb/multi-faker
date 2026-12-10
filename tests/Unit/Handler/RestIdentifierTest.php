<?php

declare(strict_types=1);

namespace App\Tests\Unit\Handler;

use App\Core\Config\ConnectionDefinition;
use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\HandlerRegistry;
use App\Core\Handler\WriteItem;
use App\Handler\Rest\CaptureMap;
use App\Handler\Rest\RestHandlerFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The entity identifier is configured per entity: its name ("identifier: uuid") and, for REST, where the
 * API returns it ("identifier_path").
 */
final class RestIdentifierTest extends TestCase
{
    /** @var list<string> */
    private array $requests = [];

    public function testIdentifierNameIsReadFromTheResponseByDefault(): void
    {
        $entity = $this->entity('uuid', []);

        $captured = $this->connect()->write($entity, $entity->steps[0], WriteMode::Insert, [$this->item(['name' => 'Ann'])]);

        self::assertSame([['uuid' => 'uuid-Ann']], $captured);
    }

    public function testIdentifierPathPointsInsideTheResponse(): void
    {
        $entity = $this->entity('uuid', ['identifier_path' => '$.data.attributes.uuid', 'capture' => ['number' => '$.data.attributes.number']]);

        $captured = $this->connect()->write($entity, $entity->steps[0], WriteMode::Insert, [$this->item(['name' => 'Ann'])]);

        self::assertSame([['number' => 'N-Ann', 'uuid' => 'nested-Ann']], $captured);
    }

    public function testAssignedIdentifierIsNotCapturedAndFeedsEndpoints(): void
    {
        $entity = $this->entity('label', [
            'lookup' => ['endpoint' => '/things?label={label}'],
            'update' => ['endpoint' => '/things/{label}'],
        ], ['label']);

        $captured = $this->connect()->write($entity, $entity->steps[0], WriteMode::Upsert, [$this->item(['label' => 'known', 'name' => 'Ann'])]);

        self::assertSame([['@existed' => true]], $captured);
        self::assertContains('PUT https://api.test/things/known', $this->requests);
    }

    public function testLookupReadsTheIdentifierFromFoundItems(): void
    {
        $entity = $this->entity('uuid', ['lookup' => ['endpoint' => '/things?label={label}']], ['label']);

        $captured = $this->connect()->write($entity, $entity->steps[0], WriteMode::SkipExisting, [$this->item(['label' => 'known', 'name' => 'Ann'])]);

        self::assertSame([['uuid' => 'uuid-of-known', '@existed' => true]], $captured);
    }

    public function testExplicitCaptureWithoutIdentifierPathDoesNotCaptureTheIdentifier(): void
    {
        $entity = $this->entity('id', ['capture' => ['sso_id' => '$.uuid']]);

        self::assertSame(['sso_id' => '$.uuid'], CaptureMap::forCreate($entity, $entity->steps[0]->options, true));
        self::assertSame("\$['my-id']", CaptureMap::property('my-id'));
    }

    private function connect(): ConnectionHandlerInterface
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = $method.' '.$url;
            if ('GET' === $method) {
                return new JsonMockResponse([['label' => 'known', 'uuid' => 'uuid-of-known']]);
            }
            $data = json_decode(\is_string($options['body'] ?? null) ? $options['body'] : '{}', true);
            $name = \is_array($data) && \is_string($data['name'] ?? null) ? $data['name'] : '';

            return new JsonMockResponse(['uuid' => 'uuid-'.$name, 'data' => ['attributes' => ['uuid' => 'nested-'.$name, 'number' => 'N-'.$name]]], ['http_code' => 201]);
        });

        return new HandlerRegistry([new RestHandlerFactory($client)])
            ->connect(new ConnectionDefinition('app', 'api', 'rest', ['base_uri' => 'https://api.test']));
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $naturalKey
     */
    private function entity(string $identifier, array $options, array $naturalKey = []): EntityMapping
    {
        $options = new HandlerRegistry([new RestHandlerFactory(new MockHttpClient())])
            ->resolveStepOptions('rest', ['endpoint' => '/things'] + $options, 'test');

        return new EntityMapping('app', 'thing', $identifier, $naturalKey, null, [new StepMapping('app.api', null, $options)]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function item(array $payload): WriteItem
    {
        return new WriteItem('app.thing.x', $payload, $payload);
    }
}
