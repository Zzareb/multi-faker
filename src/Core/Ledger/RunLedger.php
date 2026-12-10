<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use App\Core\Config\WriteMode;
use App\Core\Runtime\PreparedRun;
use App\Core\Runtime\RunReport;
use App\Core\Runtime\RunRequest;

/**
 * Remembers runs: their request, the progress of each entity and every fixture written. Makes runs
 * resumable and reversible (teardown), and feeds the run history.
 */
interface RunLedger
{
    public function start(PreparedRun $run): string;

    /**
     * Marks a failed run as running again.
     */
    public function reopen(string $runId): void;

    /**
     * The request of a recorded run, to resume it with the same scenario, target, seed and parameters.
     */
    public function request(string $runId): RunRequest;

    public function status(string $runId): RunStatus;

    /**
     * @return array<string, EntityStatus> entity => status, in plan (write) order
     */
    public function entityStatuses(string $runId): array;

    /**
     * @return iterable<string, LedgerEntry> fixture key => entry
     */
    public function entries(string $runId, string $entity): iterable;

    /**
     * Forgets the entries of an entity (before writing it again on resume).
     */
    public function forget(string $runId, string $entity): void;

    public function entityStarted(string $runId, string $entity, WriteMode $mode): void;

    /**
     * @param array<string, LedgerEntry> $entries fixture key => entry
     */
    public function record(string $runId, string $entity, array $entries): void;

    public function entityCompleted(string $runId, string $entity, int $written): void;

    public function entityFailed(string $runId, string $entity): void;

    public function completed(string $runId, RunReport $report): void;

    public function failed(string $runId, \Throwable $error): void;

    public function tornDown(string $runId): void;
}
