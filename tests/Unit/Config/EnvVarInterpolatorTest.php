<?php

declare(strict_types=1);

namespace App\Tests\Unit\Config;

use App\Core\Config\EnvVarInterpolator;
use App\Core\Exception\MissingEnvVarException;
use PHPUnit\Framework\TestCase;

final class EnvVarInterpolatorTest extends TestCase
{
    public function testInterpolatesRecursively(): void
    {
        $interpolator = new EnvVarInterpolator(static fn (string $name): ?string => ['HOST' => 'db.local', 'EMPTY' => ''][$name] ?? null);

        self::assertSame(
            ['url' => 'pgsql://db.local:5432', 'nested' => ['x' => 'fallback'], 'port' => 5432, 'empty' => '', 'escaped' => '${HOST}'],
            $interpolator->interpolate(['url' => 'pgsql://${HOST}:5432', 'nested' => ['x' => '${NOPE:-fallback}'], 'port' => 5432, 'empty' => '${EMPTY}', 'escaped' => '$${HOST}'], 'test'),
        );
    }

    public function testMissingVariable(): void
    {
        $interpolator = new EnvVarInterpolator(static fn (): ?string => null);

        try {
            $interpolator->interpolate('${MISSING}', 'env.yaml');
            self::fail('Expected an exception.');
        } catch (MissingEnvVarException $e) {
            self::assertSame('MISSING', $e->variable);
            self::assertStringContainsString('env.yaml: environment variable "MISSING" is not set', $e->getMessage());
        }
    }
}
