<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Config\ConnectionDefinition;
use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;
use App\Core\Handler\HandlerRegistry;
use App\Core\Handler\WriteItem;
use App\Handler\Dbal\DbalConnectionHandler;
use App\Handler\Dbal\DbalHandlerFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the DBAL handler against real servers. Skipped unless TEST_PGSQL_URL / TEST_MYSQL_URL are set
 * (CI provides both; locally: `make demo-up` then see the Makefile "test-db" target).
 */
final class DbalPlatformsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function platforms(): iterable
    {
        yield 'postgresql' => ['TEST_PGSQL_URL'];
        yield 'mysql' => ['TEST_MYSQL_URL'];
    }

    #[DataProvider('platforms')]
    public function testCaptureAndModes(string $variable): void
    {
        $handler = $this->connect($variable);
        $isMysql = str_starts_with((string) getenv($variable), 'mysql');
        $connection = $handler->connection();
        $connection->executeStatement('DROP TABLE IF EXISTS mf_customer');
        $connection->executeStatement($isMysql
            ? 'CREATE TABLE mf_customer (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(100) NOT NULL UNIQUE, name VARCHAR(100), active BOOLEAN, created_at DATETIME)'
            : 'CREATE TABLE mf_customer (id SERIAL PRIMARY KEY, email VARCHAR(100) NOT NULL UNIQUE, name VARCHAR(100), active BOOLEAN, created_at TIMESTAMP)');

        $step = new StepMapping('test.db', null, ['table' => 'mf_customer', 'columns' => [], 'returning' => null]);
        $withKey = new EntityMapping('test', 'customer', 'id', ['email'], null, [$step]);
        $withoutKey = new EntityMapping('test', 'customer', 'id', [], null, [$step]);

        $handler->begin();
        $items = [];
        for ($i = 1; $i <= 2500; ++$i) {
            $items[] = $this->item("c$i", ['email' => "c$i@x.test", 'name' => "n$i", 'active' => 0 === $i % 2, 'created_at' => new \DateTimeImmutable('2026-01-01')]);
        }
        $captured = $handler->write($withKey, $step, WriteMode::Insert, $items);
        $handler->commit();

        self::assertCount(2500, $captured);
        self::assertSame(['id' => 1], $captured[0]);
        self::assertSame(['id' => 2500], $captured[2499]);
        self::assertEquals(1250, $connection->fetchOne('SELECT COUNT(*) FROM mf_customer WHERE active = '.($isMysql ? '1' : 'true')));

        self::assertSame([['id' => 2501]], $handler->write($withoutKey, $step, WriteMode::Insert, [$this->item('x', ['email' => 'x@x.test'])]));

        self::assertSame(
            [['id' => 2, '@existed' => true], ['id' => 2502]],
            $handler->write($withKey, $step, WriteMode::SkipExisting, [$this->item('c2', ['email' => 'c2@x.test', 'name' => 'ignored']), $this->item('new', ['email' => 'new@x.test'])]),
        );
        self::assertSame('n2', $connection->fetchOne("SELECT name FROM mf_customer WHERE email = 'c2@x.test'"));

        $handler->write($withKey, $step, WriteMode::Upsert, [$this->item('c2', ['email' => 'c2@x.test', 'name' => 'updated'])]);
        self::assertSame('updated', $connection->fetchOne("SELECT name FROM mf_customer WHERE email = 'c2@x.test'"));

        $handler->truncate($withKey, $step);
        self::assertSame([['id' => 1]], $handler->write($withoutKey, $step, WriteMode::Insert, [$this->item('again', ['email' => 'again@x.test'])]));

        $connection->executeStatement('DROP TABLE mf_customer');
        $handler->close();
    }

    private function connect(string $variable): DbalConnectionHandler
    {
        $url = getenv($variable);
        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped(\sprintf('Set %s to run this test.', $variable));
        }

        $handler = new HandlerRegistry([new DbalHandlerFactory()])->connect(new ConnectionDefinition('test', 'db', 'dbal', ['url' => $url]));
        self::assertInstanceOf(DbalConnectionHandler::class, $handler);

        return $handler;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function item(string $key, array $payload): WriteItem
    {
        return new WriteItem('test.customer.'.$key, $payload, $payload);
    }
}
