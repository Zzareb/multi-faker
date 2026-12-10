<?php

declare(strict_types=1);

namespace App\Tests\Unit\Runtime;

use App\Core\Runtime\InMemoryReferenceStore;
use App\Core\Runtime\ReferenceStore;
use App\Core\Runtime\ReferenceStoreType;
use App\Core\Runtime\SqliteReferenceStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqliteReferenceStoreTest extends TestCase
{
    /**
     * @return iterable<string, array{ReferenceStore}>
     */
    public static function stores(): iterable
    {
        yield 'memory' => [new InMemoryReferenceStore()];
        yield 'sqlite' => [new SqliteReferenceStore()];
    }

    #[DataProvider('stores')]
    public function testKeepsOnlyRetainedFields(ReferenceStore $store): void
    {
        $store->retain('crm.customer', 'id', ['email']);
        $store->put('crm.customer', 'alice', ['id' => 1, 'email' => 'a@x.test', 'bio' => str_repeat('x', 1000)]);

        self::assertSame(['id' => 1, 'email' => 'a@x.test'], $store->get('crm.customer', 'alice'));
        self::assertNull($store->get('crm.customer', 'bob'));
        self::assertSame('id', $store->identifier('crm.customer'));
    }

    #[DataProvider('stores')]
    public function testKeepsTypesAndMatchesKeys(ReferenceStore $store): void
    {
        $store->retain('billing.invoice', 'id', null);
        $date = new \DateTimeImmutable('2030-01-02 03:04:05');
        foreach (range(1, 3) as $i) {
            $store->put('billing.invoice', 'invoice_'.$i, ['id' => $i, 'issued_at' => $date, 'lines' => [['amount' => 1.5]]]);
        }
        $store->put('billing.invoice', 'other', ['id' => 9]);

        self::assertEquals(['id' => 2, 'issued_at' => $date, 'lines' => [['amount' => 1.5]]], $store->get('billing.invoice', 'invoice_2'));
        self::assertSame(['invoice_1', 'invoice_2', 'invoice_3'], $store->keys('billing.invoice', 'invoice_*'));
    }

    #[DataProvider('stores')]
    public function testAKeyPutTwiceIsListedOnce(ReferenceStore $store): void
    {
        $store->retain('crm.employee', 'id', null);
        $store->put('crm.employee', 'a', ['id' => 1]);
        $store->put('crm.employee', 'b', ['id' => 2]);
        // The deferred pass puts records again: random picks must not change with the store type.
        $store->put('crm.employee', 'a', ['id' => 1, 'manager_id' => 2]);

        self::assertSame(['a', 'b'], $store->keys('crm.employee', '*'));
    }

    public function testDiskStoreRemovesItsFile(): void
    {
        $directory = sys_get_temp_dir().'/mf-store-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $store = new SqliteReferenceStore($directory);
        $store->retain('crm.customer', 'id', null);
        $store->put('crm.customer', 'alice', ['id' => 1]);
        self::assertSame(['id' => 1], $store->get('crm.customer', 'alice'));
        self::assertCount(1, glob($directory.'/*') ?: []);

        unset($store);

        self::assertSame([], glob($directory.'/*') ?: []);
        rmdir($directory);
    }

    public function testTypeCreatesTheStore(): void
    {
        self::assertInstanceOf(InMemoryReferenceStore::class, ReferenceStoreType::Memory->create());
        self::assertInstanceOf(SqliteReferenceStore::class, ReferenceStoreType::Sqlite->create());
    }
}
