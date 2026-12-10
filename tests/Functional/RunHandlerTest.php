<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Core\Ledger\RunStatus;
use App\Ledger\DbalRunLedger;
use App\Ledger\LedgerSchema;
use App\Message\LoadScenario;
use App\MessageHandler\RunHandler;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class RunHandlerTest extends KernelTestCase
{
    public function testALoadDeliveredAgainDoesNotStartTheRunTwice(): void
    {
        $container = self::getContainer();
        $ledger = $container->get(DbalRunLedger::class);
        $ledger->setup();
        $runId = Uuid::v7()->toRfc4122();
        // As left by a worker that died during the run: the transport delivers the message again.
        $container->get(Connection::class)->insert(LedgerSchema::RUN, [
            'id' => $runId, 'scenario' => 'demo', 'environment' => 'local', 'seed' => 1, 'status' => 'running',
            'request' => '{"scenario":"demo","environment":"local"}', 'total' => 15, 'started_at' => '2030-01-01 10:00:00',
        ]);

        $container->get(RunHandler::class)->load(new LoadScenario('demo', 'local', 1, null, false, $runId));

        self::assertSame(RunStatus::Running, $ledger->status($runId), 'resume continues the run, from the run page');
    }
}
