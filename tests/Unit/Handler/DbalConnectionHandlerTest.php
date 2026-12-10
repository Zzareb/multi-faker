<?php

declare(strict_types=1);

namespace App\Tests\Unit\Handler;

use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;
use App\Core\Handler\WriteItem;
use App\Handler\Dbal\DbalConnectionHandler;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class DbalConnectionHandlerTest extends TestCase
{
    private DbalConnectionHandler $handler;

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE customer (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, first_name TEXT, active BOOLEAN, created_at TEXT, tags TEXT)');
        $this->handler = new DbalConnectionHandler($connection, 'crm.db');
    }

    public function testInsertCapturesGeneratedIdentifiersInOrder(): void
    {
        $captured = $this->handler->write($this->entity([]), $this->step(), WriteMode::Insert, [
            $this->item('a', ['email' => 'a@x.test', 'firstName' => 'Ann', 'active' => true, 'created_at' => new \DateTimeImmutable('2026-01-02 03:04:05'), 'tags' => ['x']]),
            $this->item('b', ['email' => 'b@x.test', 'firstName' => 'Bob', 'active' => false, 'created_at' => null, 'tags' => []]),
        ]);

        self::assertSame([['id' => 1], ['id' => 2]], $captured);
        self::assertSame(
            ['id' => 1, 'email' => 'a@x.test', 'first_name' => 'Ann', 'active' => 1, 'created_at' => '2026-01-02 03:04:05', 'tags' => '["x"]'],
            $this->handler->connection()->fetchAssociative('SELECT * FROM customer WHERE id = 1'),
        );
    }

    public function testInsertWithNaturalKeyUsesBatchAndSelectsBack(): void
    {
        $captured = $this->handler->write($this->entity(['email']), $this->step(), WriteMode::Insert, [
            $this->item('a', ['email' => 'a@x.test']),
            $this->item('b', ['email' => 'b@x.test']),
        ]);

        self::assertSame([['id' => 1], ['id' => 2]], $captured);
    }

    public function testAssignedIdentifiersAreNotCaptured(): void
    {
        $captured = $this->handler->write($this->entity([]), $this->step(), WriteMode::Insert, [
            $this->item('a', ['id' => 10, 'email' => 'a@x.test']),
        ]);

        self::assertSame([[]], $captured);
        self::assertEquals(10, $this->handler->connection()->fetchOne('SELECT id FROM customer'));
    }

    public function testSkipExistingKeepsExistingRows(): void
    {
        $entity = $this->entity(['email']);
        $this->handler->write($entity, $this->step(), WriteMode::Insert, [$this->item('a', ['email' => 'a@x.test', 'firstName' => 'Ann'])]);

        $captured = $this->handler->write($entity, $this->step(), WriteMode::SkipExisting, [
            $this->item('b', ['email' => 'b@x.test', 'firstName' => 'Bob']),
            $this->item('a', ['email' => 'a@x.test', 'firstName' => 'Changed']),
        ]);

        self::assertSame([['id' => 2], ['id' => 1, '@existed' => true]], $captured);
        self::assertSame('Ann', $this->handler->connection()->fetchOne('SELECT first_name FROM customer WHERE id = 1'));
        self::assertEquals(2, $this->handler->connection()->fetchOne('SELECT COUNT(*) FROM customer'));
    }

    public function testUpsertUpdatesExistingRows(): void
    {
        $entity = $this->entity(['email']);
        $this->handler->write($entity, $this->step(), WriteMode::Insert, [$this->item('a', ['email' => 'a@x.test', 'firstName' => 'Ann'])]);

        $captured = $this->handler->write($entity, $this->step(), WriteMode::Upsert, [$this->item('a', ['email' => 'a@x.test', 'firstName' => 'Anna'])]);

        self::assertSame([['id' => 1, '@existed' => true]], $captured);
        self::assertSame('Anna', $this->handler->connection()->fetchOne('SELECT first_name FROM customer WHERE id = 1'));
    }

    public function testFindMapsReturnedColumnsToFields(): void
    {
        $this->handler->connection()->insert('customer', ['email' => 'a@x.test', 'first_name' => 'Ann']);
        $step = new StepMapping('crm.db', null, ['table' => 'customer', 'columns' => ['firstName' => 'first_name'], 'returning' => ['customerId' => 'id']]);
        $entity = new EntityMapping('crm', 'customer', 'customerId', [], null, [$step]);

        self::assertSame(
            ['customerId' => 1, 'email' => 'a@x.test', 'firstName' => 'Ann', 'active' => null, 'created_at' => null, 'tags' => null],
            $this->handler->find($entity, $step, ['email' => 'a@x.test']),
        );
        self::assertSame('Ann', $this->handler->find($entity, $step, ['customerId' => 1])['firstName'] ?? null);
    }

    public function testTruncateResetsTheSequence(): void
    {
        $entity = $this->entity([]);
        $this->handler->write($entity, $this->step(), WriteMode::Insert, [$this->item('a', ['email' => 'a@x.test'])]);
        $this->handler->truncate($entity, $this->step());

        self::assertSame([['id' => 1]], $this->handler->write($entity, $this->step(), WriteMode::Insert, [$this->item('a', ['email' => 'a@x.test'])]));
    }

    public function testLargeBatchesAreSplitUnderTheParameterLimit(): void
    {
        $items = [];
        for ($i = 1; $i <= 12000; ++$i) {
            $items[] = $this->item('c'.$i, ['email' => "c$i@x.test", 'firstName' => 'n', 'active' => true]);
        }

        $captured = $this->handler->write($this->entity(['email']), $this->step(), WriteMode::Insert, $items);

        self::assertCount(12000, $captured);
        self::assertSame(['id' => 12000], $captured[11999]);
    }

    /**
     * @param list<string> $naturalKey
     */
    private function entity(array $naturalKey): EntityMapping
    {
        return new EntityMapping('crm', 'customer', 'id', $naturalKey, null, [$this->step()]);
    }

    private function step(): StepMapping
    {
        return new StepMapping('crm.db', null, ['table' => 'customer', 'columns' => ['firstName' => 'first_name'], 'returning' => null]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function item(string $key, array $payload): WriteItem
    {
        return new WriteItem('crm.customer.'.$key, $payload, $payload);
    }
}
