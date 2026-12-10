<?php

declare(strict_types=1);

namespace App\Command;

use App\Core\Event\AfterWrite;
use App\Core\Event\DeferredWritten;
use App\Core\Event\EntityCompleted;
use App\Core\Event\EntityStarted;
use App\Core\Runtime\RunReport;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Console output of a run: progress per entity, optional record dump, summary.
 */
final class RunOutput
{
    private ?ProgressBar $progress = null;

    /** @var array<string, array<string, mixed>> */
    private array $dumped = [];

    /** @var array<class-string, \Closure> */
    private readonly array $listeners;

    public function __construct(
        private readonly SymfonyStyle $io,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly bool $dump = false,
    ) {
        $this->listeners = [
            EntityStarted::class => $this->onEntityStarted(...),
            AfterWrite::class => $this->onAfterWrite(...),
            EntityCompleted::class => $this->onEntityCompleted(...),
            DeferredWritten::class => $this->onDeferredWritten(...),
        ];
    }

    /**
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @return T
     */
    public function around(\Closure $run): mixed
    {
        foreach ($this->listeners as $event => $listener) {
            $this->dispatcher->addListener($event, $listener);
        }
        try {
            return $run();
        } finally {
            foreach ($this->listeners as $event => $listener) {
                $this->dispatcher->removeListener($event, $listener);
            }
        }
    }

    public function summary(RunReport $report): void
    {
        $restored = array_sum($report->restored);
        $this->io->success(\sprintf(
            '%s %d fixtures of "%s" into "%s" in %.1fs (seed %d)%s.',
            $report->dryRun ? 'Evaluated (dry run)' : 'Loaded',
            $report->total(),
            $report->scenario,
            $report->environment,
            $report->seconds,
            $report->seed,
            ($restored > 0 ? \sprintf(', %d restored from the failed run', $restored) : '').(($existing = array_sum($report->existing)) > 0 ? \sprintf(', %d already existed', $existing) : ''),
        ));
        if (!$report->dryRun && null !== $report->runId) {
            $this->io->writeln(\sprintf(' Run <info>%s</info>: <comment>bin/console mf:teardown %1$s</comment> deletes what it created.', $report->runId));
        }
    }

    /**
     * @return list<string>
     */
    public static function messages(\Throwable $e): array
    {
        $messages = [$e->getMessage()];
        while (($e = $e->getPrevious()) instanceof \Throwable) {
            if (!\in_array($e->getMessage(), $messages, true) && !str_contains($messages[0], $e->getMessage())) {
                $messages[] = 'Caused by: '.$e->getMessage();
            }
        }

        return $messages;
    }

    private function onEntityStarted(EntityStarted $event): void
    {
        $this->io->writeln(\sprintf(' <info>%s</info> <comment>(%s)</comment>', $event->plan->entity, $event->mode->value));
        $this->progress = $this->io->createProgressBar($event->plan->count);
        $this->progress->setFormat(' %current%/%max% [%bar%] %percent:3s%% %elapsed:6s% %memory:6s%');
    }

    private function onAfterWrite(AfterWrite $event): void
    {
        $this->progress?->advance(\count($event->instances));
        foreach ($event->instances as $i => $instance) {
            if (!$this->dump || \count($this->dumped) >= 3) {
                return;
            }
            $this->dumped[$instance->id()] = $event->records[$i];
        }
    }

    private function onEntityCompleted(EntityCompleted $event): void
    {
        if ($event->restored) {
            $this->io->writeln(\sprintf(' <info>%s</info> <comment>(%d restored from the ledger)</comment>', $event->plan->entity, $event->written));

            return;
        }

        $this->progress?->finish();
        $this->progress = null;
        $this->io->newLine();
        foreach ($this->dumped as $id => $record) {
            $this->io->writeln(\sprintf('   <comment>%s</comment> %s', $id, json_encode(self::printable($record), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR)));
        }
        $this->dumped = [];
    }

    private function onDeferredWritten(DeferredWritten $event): void
    {
        $this->io->writeln(\sprintf(' <info>%s</info> <comment>(%d deferred updates)</comment>', $event->plan->entity, $event->updated));
    }

    private static function printable(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::printable(...), $value),
            $value instanceof \DateTimeInterface => $value->format(\DATE_ATOM),
            default => $value,
        };
    }
}
