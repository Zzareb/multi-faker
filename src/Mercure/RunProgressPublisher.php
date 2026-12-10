<?php

declare(strict_types=1);

namespace App\Mercure;

use App\Core\Event\AfterWrite;
use App\Core\Event\DeferredWritten;
use App\Core\Event\EntityCompleted;
use App\Core\Event\EntityStarted;
use App\Core\Event\RunCompleted;
use App\Core\Event\RunFailed;
use App\Core\Event\RunStarted;
use App\Core\Ledger\EntityStatus;
use App\Core\Ledger\RunStatus;
use App\Ledger\RunEntitySummary;
use App\Ledger\RunSummary;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Twig\Environment;

/**
 * Publishes the progress of runs to Mercure as Turbo Streams: the run page (/runs/{id}) updates live.
 * Publishing is best effort: without a reachable hub (CLI runs often have none), runs go on and an
 * info message is logged once.
 */
final class RunProgressPublisher
{
    public const string TARGET = 'run-progress';

    private const float INTERVAL = 0.5;

    private ?string $runId = null;

    private string $scenario = '';

    private string $environment = '';

    private int $seed = 0;

    private \DateTimeImmutable $startedAt;

    /** @var array<string, array{fixtures: int, written: int, status: EntityStatus, mode: ?string}> */
    private array $entities = [];

    private float $lastPublish = 0.0;

    private bool $hubDown = false;

    public function __construct(
        private readonly HubInterface $hub,
        private readonly Environment $twig,
        private readonly LoggerInterface $logger,
    ) {
        $this->startedAt = new \DateTimeImmutable();
    }

    public static function topic(string $runId): string
    {
        return 'runs/'.$runId;
    }

    #[AsEventListener]
    public function onRunStarted(RunStarted $event): void
    {
        $this->hubDown = false;
        $this->runId = $event->runId;
        $this->scenario = $event->run->scenario->name;
        $this->environment = $event->run->environment->name;
        $this->seed = $event->run->seed;
        $this->startedAt = new \DateTimeImmutable();
        $this->entities = [];
        foreach ($event->run->plan->entities as $plan) {
            $this->entities[$plan->entity] = ['fixtures' => $plan->count, 'written' => 0, 'status' => EntityStatus::Pending, 'mode' => null];
        }
        $this->publish(RunStatus::Running);
    }

    #[AsEventListener]
    public function onEntityStarted(EntityStarted $event): void
    {
        $this->update($event->plan->entity, ['status' => EntityStatus::Running, 'mode' => $event->mode->value]);
        $this->publish(RunStatus::Running);
    }

    #[AsEventListener]
    public function onAfterWrite(AfterWrite $event): void
    {
        if (isset($this->entities[$event->plan->entity])) {
            $this->entities[$event->plan->entity]['written'] += \count($event->instances);
        }
        if (microtime(true) - $this->lastPublish >= self::INTERVAL) {
            $this->publish(RunStatus::Running);
        }
    }

    #[AsEventListener]
    public function onEntityCompleted(EntityCompleted $event): void
    {
        $this->update($event->plan->entity, ['status' => EntityStatus::Completed, 'written' => $event->written]);
        $this->publish(RunStatus::Running);
    }

    #[AsEventListener(DeferredWritten::class)]
    public function onDeferredWritten(): void
    {
        $this->publish(RunStatus::Running);
    }

    #[AsEventListener(RunCompleted::class)]
    public function onRunCompleted(): void
    {
        $this->publish(RunStatus::Completed);
        $this->runId = null;
    }

    #[AsEventListener]
    public function onRunFailed(RunFailed $event): void
    {
        foreach ($this->entities as $entity => $state) {
            if (EntityStatus::Running === $state['status']) {
                $this->entities[$entity]['status'] = EntityStatus::Failed;
            }
        }
        $this->publish(RunStatus::Failed, $event->error->getMessage());
        $this->runId = null;
    }

    /**
     * @param array{status?: EntityStatus, mode?: string, written?: int} $changes
     */
    private function update(string $entity, array $changes): void
    {
        if (isset($this->entities[$entity])) {
            $this->entities[$entity] = [...$this->entities[$entity], ...$changes];
        }
    }

    private function publish(RunStatus $status, ?string $error = null): void
    {
        if (null === $this->runId || $this->hubDown) {
            return;
        }
        $this->lastPublish = microtime(true);

        $entities = [];
        foreach ($this->entities as $entity => $state) {
            $entities[] = new RunEntitySummary($entity, $state['fixtures'], $state['status'], $state['mode'], $state['written']);
        }
        $summary = new RunSummary(
            id: $this->runId,
            scenario: $this->scenario,
            environment: $this->environment,
            seed: $this->seed,
            status: $status,
            total: array_sum(array_column($this->entities, 'fixtures')),
            error: $error,
            startedAt: $this->startedAt,
            finishedAt: RunStatus::Running === $status ? null : new \DateTimeImmutable(),
            entities: $entities,
        );

        try {
            $this->hub->publish(new Update(self::topic($this->runId), $this->twig->render('run/progress.stream.html.twig', ['run' => $summary])));
        } catch (\Throwable $e) {
            $this->hubDown = true;
            $this->logger->info('Live progress disabled: cannot publish to Mercure ({message}).', ['message' => $e->getMessage()]);
        }
    }
}
