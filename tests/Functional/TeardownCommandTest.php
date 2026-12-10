<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Ledger\DbalRunLedger;
use App\Ledger\LedgerSchema;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class TeardownCommandTest extends KernelTestCase
{
    public function testWithoutInteractionItNeedsForce(): void
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $container->get(DbalRunLedger::class)->setup();
        $runId = Uuid::v7()->toRfc4122();
        $container->get(Connection::class)->insert(LedgerSchema::RUN, [
            'id' => $runId, 'scenario' => 'demo', 'environment' => 'local', 'seed' => 1, 'status' => 'completed',
            'request' => '{"scenario":"demo","environment":"local"}', 'total' => 0, 'started_at' => '2030-01-01 10:00:00',
        ]);

        $tester = new CommandTester(new Application($kernel)->find('mf:teardown'));
        $tester->execute(['run' => $runId], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), 'a CI step must not pass without deleting anything');
        self::assertStringContainsString('Pass --force', $tester->getDisplay());
    }
}
