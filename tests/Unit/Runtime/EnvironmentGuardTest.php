<?php

declare(strict_types=1);

namespace App\Tests\Unit\Runtime;

use App\Core\Config\Environment;
use App\Core\Exception\GuardException;
use App\Core\Guard\EnvironmentGuard;
use PHPUnit\Framework\TestCase;

final class EnvironmentGuardTest extends TestCase
{
    public function testProductionIsAlwaysRefused(): void
    {
        $this->expectException(GuardException::class);

        new EnvironmentGuard()->assertEnvironment(new Environment('prod', true, ['*'], false, []));
    }

    public function testHostsMustBeAllowed(): void
    {
        $guard = new EnvironmentGuard();
        $environment = new Environment('staging', false, ['*.staging.internal', 'localhost'], false, []);

        $guard->assertHosts($environment, 'crm.db', ['crm.STAGING.internal', 'localhost']);

        $this->expectException(GuardException::class);
        $this->expectExceptionMessageIsOrContains('Connection "crm.db" targets host "crm.prod.internal"');
        $guard->assertHosts($environment, 'crm.db', ['crm.prod.internal']);
    }

    public function testTruncateMustBeAllowed(): void
    {
        $this->expectException(GuardException::class);

        new EnvironmentGuard()->assertTruncate(new Environment('staging', false, ['*'], false, []));
    }
}
