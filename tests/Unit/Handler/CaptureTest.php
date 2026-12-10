<?php

declare(strict_types=1);

namespace App\Tests\Unit\Handler;

use App\Core\Exception\HandlerException;
use App\Handler\Rest\Capture;
use PHPUnit\Framework\TestCase;

final class CaptureTest extends TestCase
{
    public function testJsonPath(): void
    {
        self::assertSame('INV-1', Capture::parse('$.data.number')->read([], '{"data":{"number":"INV-1"}}'));
    }

    public function testHeaderWithFilters(): void
    {
        $headers = ['location' => ['https://sso.test/admin/realms/demo/users/42/']];

        self::assertSame(42, Capture::parse('header:Location | basename | int')->read($headers, ''));
    }

    public function testNoMatch(): void
    {
        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageIsOrContains('matched nothing');

        Capture::parse('$.id')->read([], '{"uuid":"x"}');
    }

    public function testInvalidSpec(): void
    {
        $this->expectException(HandlerException::class);

        Capture::parse('id');
    }
}
