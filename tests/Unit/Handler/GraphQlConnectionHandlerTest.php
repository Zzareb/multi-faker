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
use App\Core\Util\Arrays;
use App\Handler\GraphQl\GraphQlHandlerFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A fake product API: createProduct, product(sku), updateProduct, deleteProduct.
 */
final class GraphQlConnectionHandlerTest extends TestCase
{
    private const string CREATE = 'mutation($input: ProductInput!) { createProduct(input: $input) { product { id sku } } }';
    private const string LOOKUP = 'query($sku: String!) { product(sku: $sku) { id sku name } }';
    private const string UPDATE = 'mutation($id: ID!, $input: ProductInput!) { updateProduct(id: $id, input: $input) { id } }';
    private const string DELETE = 'mutation($id: ID!) { deleteProduct(id: $id) { id } }';

    /** @var array<string, array{id: string, sku: string, name: string}> sku => product */
    private array $products = ['KNOWN' => ['id' => 'p-known', 'sku' => 'KNOWN', 'name' => 'Known']];

    /** @var list<array{query: string, variables: array<string, mixed>}> */
    private array $operations = [];

    public function testCreatesWithAMutationAndCapturesFromTheResult(): void
    {
        $entity = $this->entity(['result_path' => '$.data.createProduct.product', 'capture' => ['code' => '$.sku'], 'identifier_path' => '$.id']);

        $captured = $this->connect()->write($entity, $entity->steps[0], WriteMode::Insert, [$this->item(['sku' => 'A', 'name' => 'Apple'])]);

        self::assertSame([['code' => 'A', 'id' => 'p-A']], $captured);
        self::assertSame(['input' => ['sku' => 'A', 'name' => 'Apple']], $this->operations[0]['variables']);
    }

    public function testDefaultResultIsTheFirstFieldOfData(): void
    {
        $entity = $this->entity(['identifier_path' => '$.product.id']);

        self::assertSame([['id' => 'p-B']], $this->connect()->write($entity, $entity->steps[0], WriteMode::Insert, [$this->item(['sku' => 'B', 'name' => 'Banana'])]));
    }

    public function testGraphQlErrorsFailTheWrite(): void
    {
        $entity = $this->entity([]);

        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageIsOrContains('GraphQL errors: sku is required');

        $this->connect()->write($entity, $entity->steps[0], WriteMode::Insert, [$this->item(['name' => 'No sku'])]);
    }

    public function testAnHtmlAnswerInABatchKeepsItsFixture(): void
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => str_contains(\is_string($options['body'] ?? null) ? $options['body'] : '', 'FIRST')
            ? new MockResponse('<html>Bad gateway</html>')
            : new MockResponse('{"errors":[{"message":"boom"}]}', ['http_code' => 500]));
        $handler = new HandlerRegistry([new GraphQlHandlerFactory($client)])
            ->connect(new ConnectionDefinition('shop', 'api', 'graphql', ['endpoint' => 'https://shop.test/graphql']));
        $entity = $this->entity([]);

        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageIsOrContains('shop.product.first: GraphQL endpoint returned an invalid answer: <html>Bad gateway</html>');

        $handler->write($entity, $entity->steps[0], WriteMode::Insert, [
            new WriteItem('shop.product.first', ['sku' => 'FIRST'], ['sku' => 'FIRST']),
            new WriteItem('shop.product.second', ['sku' => 'SECOND'], ['sku' => 'SECOND']),
        ]);
    }

    public function testSkipExistingAndUpsertLookUpByNaturalKey(): void
    {
        $entity = $this->entity(['result_path' => '$.data.createProduct.product', 'lookup' => ['query' => self::LOOKUP], 'update' => ['mutation' => self::UPDATE]]);
        $handler = $this->connect();
        $items = [$this->item(['sku' => 'KNOWN', 'name' => 'Renamed']), $this->item(['sku' => 'NEW', 'name' => 'New'])];

        self::assertSame([['id' => 'p-known', '@existed' => true], ['id' => 'p-NEW']], $handler->write($entity, $entity->steps[0], WriteMode::SkipExisting, $items));
        self::assertSame('Known', $this->products['KNOWN']['name']);

        $handler->write($entity, $entity->steps[0], WriteMode::Upsert, [$items[0]]);
        self::assertSame('Renamed', $this->products['KNOWN']['name']);
        self::assertSame(['id' => 'p-known', 'input' => ['sku' => 'KNOWN', 'name' => 'Renamed']], $this->operations[\count($this->operations) - 1]['variables']);
    }

    public function testFindUpdateAndDelete(): void
    {
        $entity = $this->entity(['lookup' => ['query' => self::LOOKUP], 'update' => ['mutation' => self::UPDATE], 'delete' => ['mutation' => self::DELETE]]);
        $handler = $this->connect();

        self::assertSame(['id' => 'p-known', 'sku' => 'KNOWN', 'name' => 'Known'], $handler->find($entity, $entity->steps[0], ['sku' => 'KNOWN']));
        self::assertNull($handler->find($entity, $entity->steps[0], ['sku' => 'NOPE']));

        $handler->update($entity, $entity->steps[0], [new WriteItem('shop.product.k', ['name' => 'Deferred'], ['id' => 'p-known'])]);
        self::assertSame('Deferred', $this->products['KNOWN']['name']);

        $handler->delete($entity, $entity->steps[0], [new WriteItem('shop.product.k', [], ['id' => 'p-known'])]);
        self::assertSame([], $this->products);
    }

    private function connect(): ConnectionHandlerInterface
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://shop.test/graphql', $url);
            $body = json_decode(\is_string($options['body'] ?? null) ? $options['body'] : '{}', true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($body);
            $query = \is_string($body['query'] ?? null) ? $body['query'] : '';
            $variables = \is_array($body['variables'] ?? null) ? Arrays::stringKeyed($body['variables']) : [];
            $this->operations[] = ['query' => $query, 'variables' => $variables];
            $input = \is_array($variables['input'] ?? null) ? $variables['input'] : [];
            $string = static fn (mixed $v): string => \is_string($v) ? $v : '';

            return new JsonMockResponse(match ($query) {
                self::CREATE => !isset($input['sku'])
                    ? ['data' => null, 'errors' => [['message' => 'sku is required']]]
                    : ['data' => ['createProduct' => ['product' => $this->products[$string($input['sku'])] = ['id' => 'p-'.$string($input['sku']), 'sku' => $string($input['sku']), 'name' => $string($input['name'] ?? '')]]]],
                self::LOOKUP => ['data' => ['product' => $this->products[$string($variables['sku'] ?? '')] ?? null]],
                self::UPDATE => ['data' => ['updateProduct' => ['id' => $this->rename($string($variables['id'] ?? ''), $string($input['name'] ?? ''))]]],
                self::DELETE => ['data' => ['deleteProduct' => ['id' => $this->remove($string($variables['id'] ?? ''))]]],
                default => ['errors' => [['message' => 'unknown operation']]],
            });
        });

        return new HandlerRegistry([new GraphQlHandlerFactory($client)])
            ->connect(new ConnectionDefinition('shop', 'api', 'graphql', ['endpoint' => 'https://shop.test/graphql']));
    }

    private function rename(string $id, string $name): string
    {
        foreach ($this->products as $sku => $product) {
            if ($product['id'] === $id) {
                $this->products[$sku]['name'] = $name;
            }
        }

        return $id;
    }

    private function remove(string $id): string
    {
        $this->products = array_filter($this->products, static fn (array $product): bool => $product['id'] !== $id);

        return $id;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function entity(array $options): EntityMapping
    {
        $options = new HandlerRegistry([new GraphQlHandlerFactory(new MockHttpClient())])
            ->resolveStepOptions('graphql', ['mutation' => self::CREATE] + $options, 'test');

        return new EntityMapping('shop', 'product', 'id', ['sku'], null, [new StepMapping('shop.api', null, $options)]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function item(array $payload): WriteItem
    {
        return new WriteItem('shop.product.x', $payload, $payload);
    }
}
