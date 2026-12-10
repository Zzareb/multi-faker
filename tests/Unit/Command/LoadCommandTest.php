<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\LoadCommand;
use PHPUnit\Framework\TestCase;

final class LoadCommandTest extends TestCase
{
    public function testParametersAreYamlScalars(): void
    {
        self::assertSame(
            ['customers' => 1000, 'region' => 'EU', 'vip' => true, 'list' => [1, 2], 'empty' => null],
            LoadCommand::parameters(['customers=1000', 'region=EU', 'vip=true', 'list=[1, 2]', 'empty=']),
        );
    }

    public function testInvalidParameter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('expected name=value');

        LoadCommand::parameters(['customers']);
    }

    public function testAParameterThatIsNotYamlNamesTheOption(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Invalid --param "ids=[1": Malformed inline YAML string');

        LoadCommand::parameters(['ids=[1']);
    }
}
