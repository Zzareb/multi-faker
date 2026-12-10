<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use App\Core\Config\WriteMode;
use App\Core\Exception\MultiFakerException;
use App\Core\Runtime\PreparedRun;
use App\Core\Runtime\RunReport;
use App\Core\Runtime\RunRequest;
use Symfony\Component\Uid\Uuid;

/**
 * Remembers nothing: dry runs, tests, and setups without a tool database.
 */
final class NullRunLedger implements RunLedger
{
    public function start(PreparedRun $run): string
    {
        return $run->request->runId ?? Uuid::v7()->toRfc4122();
    }

    public function reopen(string $runId): void
    {
        throw new MultiFakerException('Run history is disabled: runs cannot be resumed.');
    }

    public function request(string $runId): RunRequest
    {
        throw new MultiFakerException('Run history is disabled: runs cannot be resumed.');
    }

    public function status(string $runId): RunStatus
    {
        throw new MultiFakerException('Run history is disabled: runs cannot be resumed.');
    }

    public function entityStatuses(string $runId): array
    {
        return [];
    }

    public function entries(string $runId, string $entity): iterable
    {
        return [];
    }

    public function forget(string $runId, string $entity): void
    {
    }

    public function entityStarted(string $runId, string $entity, WriteMode $mode): void
    {
    }

    public function record(string $runId, string $entity, array $entries): void
    {
    }

    public function entityCompleted(string $runId, string $entity, int $written): void
    {
    }

    public function entityFailed(string $runId, string $entity): void
    {
    }

    public function completed(string $runId, RunReport $report): void
    {
    }

    public function failed(string $runId, \Throwable $error): void
    {
    }

    public function tornDown(string $runId): void
    {
    }
}
