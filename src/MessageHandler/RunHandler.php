<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Core\Config\WriteMode;
use App\Core\Exception\MultiFakerException;
use App\Core\Ledger\RunLedger;
use App\Core\Runtime\Runner;
use App\Core\Runtime\RunReport;
use App\Core\Runtime\RunRequest;
use App\Core\Runtime\Teardown;
use App\Message\LoadScenario;
use App\Message\ResumeRun;
use App\Message\TeardownRun;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs launched from the web UI, on the worker.
 */
final readonly class RunHandler
{
    public function __construct(
        private Runner $runner,
        private Teardown $teardown,
        private RunLedger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler]
    public function load(LoadScenario $message): void
    {
        if (null !== $message->runId && $this->recorded($message->runId)) {
            // Delivered again after a worker stopped during the run: the run page offers to resume it.
            $this->logger->warning('Run {run} was started already: not starting it again.', ['run' => $message->runId]);

            return;
        }

        $this->log($this->runner->run(new RunRequest(
            scenario: $message->scenario,
            environment: $message->environment,
            seed: $message->seed,
            mode: null === $message->mode ? null : WriteMode::from($message->mode),
            dryRun: $message->dryRun,
            runId: $message->runId,
        )));
    }

    #[AsMessageHandler]
    public function resume(ResumeRun $message): void
    {
        $this->log($this->runner->resume($message->runId));
    }

    #[AsMessageHandler]
    public function teardown(TeardownRun $message): void
    {
        $deleted = $this->teardown->run($message->runId);
        $this->logger->info('Run {run} torn down: {total} fixtures deleted.', ['run' => $message->runId, 'total' => array_sum($deleted)]);
    }

    private function recorded(string $runId): bool
    {
        try {
            $this->ledger->status($runId);

            return true;
        } catch (MultiFakerException) {
            return false;
        }
    }

    private function log(RunReport $report): void
    {
        $this->logger->info('Loaded {total} fixtures of {scenario} into {environment} in {seconds}s.', [
            'total' => $report->total(),
            'scenario' => $report->scenario,
            'environment' => $report->environment,
            'seconds' => round($report->seconds, 1),
        ]);
    }
}
