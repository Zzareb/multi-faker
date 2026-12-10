<?php

declare(strict_types=1);

namespace App\Tests\Unit\Fixture;

use App\Core\Exception\FixtureException;
use App\Core\Fixture\KeyRange;
use PHPUnit\Framework\TestCase;

final class KeyRangeTest extends TestCase
{
    public function testPlainKey(): void
    {
        $range = KeyRange::parse('alice', 'test');

        self::assertSame(['alice' => null], iterator_to_array($range->keys()));
        self::assertSame(1, $range->count());
    }

    public function testNumericRange(): void
    {
        $range = KeyRange::parse('customer_{1..3}_x', 'test');

        self::assertSame(['customer_1_x' => 1, 'customer_2_x' => 2, 'customer_3_x' => 3], iterator_to_array($range->keys()));
    }

    public function testListRange(): void
    {
        $range = KeyRange::parse('user_{alice, bob}', 'test');

        self::assertSame(['user_alice' => 'alice', 'user_bob' => 'bob'], iterator_to_array($range->keys()));
    }

    public function testInvalidKey(): void
    {
        $this->expectException(FixtureException::class);

        KeyRange::parse('a.b', 'test');
    }

    public function testEmptyRange(): void
    {
        $this->expectException(FixtureException::class);

        KeyRange::parse('x_{5..1}', 'test');
    }
}
