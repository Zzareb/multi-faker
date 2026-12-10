<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use App\Core\Config\WorkspaceLoader;
use App\Core\Config\WriteMode;
use App\Core\Event\AfterWrite;
use App\Core\Event\BeforeWrite;
use App\Core\Event\DeferredWritten;
use App\Core\Event\EntityCompleted;
use App\Core\Event\EntityStarted;
use App\Core\Event\RunCompleted;
use App\Core\Event\RunFailed;
use App\Core\Event\RunStarted;
use App\Core\Exception\ConfigurationException;
use App\Core\Exception\FixtureException;
use App\Core\Exception\HandlerException;
use App\Core\Exception\MultiFakerException;
use App\Core\Fixture\FixtureLoader;
use App\Core\Guard\EnvironmentGuard;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\HandlerRegistry;
use App\Core\Handler\WriteItem;
use App\Core\Ledger\EntityStatus;
use App\Core\Ledger\LedgerEntry;
use App\Core\Ledger\NullRunLedger;
use App\Core\Ledger\RunLedger;
use App\Core\Ledger\RunStatus;
use App\Core\Plan\EntityPlan;
use App\Core\Plan\Planner;
use App\Core\Util\Arrays;
use App\Core\Value\FixtureExpressionLanguage;
use App\Core\Value\FixtureView;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Loads a scenario into an environment.
 *
 * Entities are written in dependency order; each entity is one unit of work per transactional
 * connection (committed when the entity is complete). "!deferred" fields are updated once every
 * entity is written. Every written fixture is recorded in the run ledger: a failed run can be
 * resumed (completed entities are restored from the ledger, not written again) and torn down.
 */
final readonly class Runner
{
    public function __construct(
        private WorkspaceLoader $workspace,
        private FixtureLoader $fixtureLoader,
        private Planner $planner,
        private HandlerRegistry $handlers,
        private EnvironmentGuard $guard,
        private FixtureExpressionLanguage $expressionLanguage,
        private FakerFactory $fakerFactory = new FakerFactory(),
        private ?EventDispatcherInterface $dispatcher = null,
        private LoggerInterface $logger = new NullLogger(),
        private RunLedger $ledger = new NullRunLedger(),
    ) {
    }

    /**
     * Validates everything that can be validated without connecting: files, fixtures, plan, guards.
     */
    public function prepare(RunRequest $request): PreparedRun
    {
        $scenario = $this->workspace->scenario($request->scenario);
        $environment = $this->workspace->environment($request->environment);
        $this->guard->assertEnvironment($environment);

        $fixtures = $this->fixtureLoader->load($this->workspace->fixtureFiles($scenario), array_replace($scenario->parameters, $request->parameters));
        $plan = $this->planner->plan($fixtures, $this->workspace->entity(...));

        $allConnections = $this->workspace->connections($environment, $plan->connections());
        $connections = [];
        foreach ($plan->connections() as $id) {
            $connections[$id] = $allConnections[$id] ?? throw new ConfigurationException(\sprintf('Unknown connection "%s".', $id));
        }

        // --truncate / --no-truncate override the scenario; a scenario list is kept when forcing.
        $truncate = match (true) {
            false === $request->truncate => [],
            \is_array($scenario->truncate) => $scenario->truncate,
            true === $request->truncate, $scenario->truncate => $plan->order(),
            default => [],
        };
        foreach (array_diff($truncate, $plan->order()) as $unknown) {
            throw new ConfigurationException(\sprintf('Scenario "%s" truncates "%s", which it does not load.', $scenario->name, $unknown));
        }
        if ([] !== $truncate && !$request->dryRun) {
            $this->guard->assertTruncate($environment);
        }

        $prepared = new PreparedRun(
            request: $request,
            scenario: $scenario,
            environment: $environment,
            plan: $plan,
            connections: $connections,
            seed: $request->seed ?? $scenario->seed,
            batchSize: max(1, $request->batchSize ?? $scenario->batchSize),
            truncate: $truncate,
        );

        foreach ($plan->entities as $entity) {
            $prepared->mode($entity->mapping); // fails early on a mode without natural key
        }

        return $prepared;
    }

    public function run(RunRequest $request): RunReport
    {
        return $this->execute($this->prepare($request));
    }

    /**
     * Resumes a failed run with its original request: completed entities are restored from the
     * ledger, the failed one is written again in skip_existing mode when it has a natural key.
     */
    public function resume(string $runId): RunReport
    {
        if (RunStatus::TornDown === $this->ledger->status($runId)) {
            throw new MultiFakerException(\sprintf('Run "%s" was torn down: start a new run instead.', $runId));
        }
        $statuses = $this->ledger->entityStatuses($runId);
        if ([] !== $statuses && [] === array_filter($statuses, static fn (EntityStatus $s): bool => EntityStatus::Completed !== $s)) {
            throw new MultiFakerException(\sprintf('Run "%s" is already complete.', $runId));
        }

        return $this->execute($this->prepare($this->ledger->request($runId)), $runId);
    }

    public function execute(PreparedRun $run, ?string $resumeRunId = null): RunReport
    {
        $started = microtime(true);
        $ledger = $run->request->dryRun ? new NullRunLedger() : $this->ledger;
        $handlers = [];
        $written = [];
        $restored = [];
        $deferred = [];
        /** @var array<string, array<string, true>> $existed entity => keys found in the target */
        $existed = [];

        if (null !== $resumeRunId) {
            $ledger->reopen($resumeRunId);
            $runId = $resumeRunId;
            $statuses = $ledger->entityStatuses($runId);
        } else {
            $runId = $ledger->start($run);
            $statuses = [];
        }

        try {
            foreach ($run->connections as $id => $connection) {
                $handler = $run->request->dryRun ? new DryRunConnectionHandler($this->handlers->get($connection->type)) : $this->handlers->connect($connection);
                $handlers[$id] = $handler;
                $this->guard->assertHosts($run->environment, $id, $handler->targetHosts());
            }

            $store = ($run->request->referenceStore ?? $run->scenario->referenceStore)->create();
            foreach ($run->plan->entities as $plan) {
                $store->retain($plan->entity, $plan->mapping->identifier, $plan->retainedFields);
            }
            $evaluator = new Evaluator($this->expressionLanguage, $store, $this->fakerFactory->create($run->scenario->locale), $run->seed, $this->lookupResolver($run, $handlers));

            $this->dispatch(new RunStarted($run, $runId, null !== $resumeRunId));
            if (null === $resumeRunId) {
                $this->truncate($run, $handlers);
            }

            foreach ($run->plan->entities as $plan) {
                $status = $statuses[$plan->entity] ?? EntityStatus::Pending;
                if (EntityStatus::Completed === $status) {
                    $restored[$plan->entity] = $this->restore($ledger, $runId, $plan, $store, $existed);
                    continue;
                }

                $createdBefore = [];
                $mode = $run->mode($plan->mapping);
                if (EntityStatus::Pending !== $status) {
                    // Partially written by the failed attempt: API calls are not rolled back.
                    foreach ($ledger->entries($runId, $plan->entity) as $key => $entry) {
                        if (!$entry->existed) {
                            $createdBefore[$key] = true;
                        }
                    }
                    $ledger->forget($runId, $plan->entity);
                    if ([] !== $plan->mapping->naturalKey) {
                        $mode = WriteMode::SkipExisting;
                    }
                }

                $ledger->entityStarted($runId, $plan->entity, $mode);
                try {
                    $written[$plan->entity] = $this->loadEntity($run, $runId, $ledger, $plan, $mode, $handlers, $evaluator, $store, $existed, $createdBefore);
                } catch (\Throwable $e) {
                    $ledger->entityFailed($runId, $plan->entity);

                    throw $e;
                }
                $ledger->entityCompleted($runId, $plan->entity, $written[$plan->entity]);
            }

            foreach ($run->plan->entities as $plan) {
                if ([] !== $plan->deferredFields) {
                    $deferred[$plan->entity] = $this->writeDeferred($run, $plan, $handlers, $evaluator, $store, $existed[$plan->entity] ?? []);
                }
            }
        } catch (\Throwable $e) {
            $ledger->failed($runId, $e);
            $this->dispatch(new RunFailed($run, $e));

            throw $e;
        } finally {
            foreach ($handlers as $handler) {
                $handler->close();
            }
        }

        $report = new RunReport($run->scenario->name, $run->environment->name, $run->seed, $run->request->dryRun, $written, microtime(true) - $started, $runId, $restored, $deferred, array_map(\count(...), $existed));
        $ledger->completed($runId, $report);
        $this->dispatch(new RunCompleted($report));

        return $report;
    }

    /**
     * @param array<string, ConnectionHandlerInterface> $handlers
     *
     * @return \Closure(string, array<string, mixed>): FixtureView
     */
    private function lookupResolver(PreparedRun $run, array $handlers): \Closure
    {
        $cache = [];

        return function (string $entity, array $criteria) use ($run, $handlers, &$cache): FixtureView {
            $criteria = Arrays::stringKeyed($criteria);
            $mapping = $run->plan->lookups[$entity] ?? $this->workspace->entity($entity);
            $name = $entity.'['.http_build_query($criteria, '', ',').']';

            if (!\array_key_exists($name, $cache)) {
                $step = $mapping->steps[0];
                $handler = $handlers[$step->connection] ?? throw new ConfigurationException(\sprintf('Connection "%s" is not open for lookups of "%s".', $step->connection, $entity));
                $cache[$name] = $handler->find($mapping, $step, $criteria);
            }

            $record = $cache[$name] ?? throw new FixtureException(\sprintf('No existing "%s" matches %s.', $entity, json_encode($criteria)));

            return new FixtureView($name, $record, $mapping->identifier, lenient: $run->request->dryRun);
        };
    }

    /**
     * @param array<string, array<string, true>> $existed
     */
    private function restore(RunLedger $ledger, string $runId, EntityPlan $plan, ReferenceStore $store, array &$existed): int
    {
        $count = 0;
        foreach ($ledger->entries($runId, $plan->entity) as $key => $entry) {
            $store->put($plan->entity, $key, $entry->record);
            if ($entry->existed) {
                $existed[$plan->entity][$key] = true;
            }
            ++$count;
        }
        $this->dispatch(new EntityCompleted($plan, $count, 0.0, restored: true));

        return $count;
    }

    /**
     * @param array<string, ConnectionHandlerInterface> $handlers
     */
    private function truncate(PreparedRun $run, array $handlers): void
    {
        foreach (array_reverse($run->plan->entities) as $plan) {
            if (!\in_array($plan->entity, $run->truncate, true)) {
                continue;
            }
            foreach (array_reverse($plan->mapping->steps) as $step) {
                $this->logger->info('Truncating {entity} on {connection}.', ['entity' => $plan->entity, 'connection' => $step->connection]);
                $handlers[$step->connection]->truncate($plan->mapping, $step);
            }
        }
    }

    /**
     * @param array<string, ConnectionHandlerInterface> $handlers
     * @param array<string, array<string, true>>        $existed
     * @param array<string, true>                       $createdBefore keys created by a failed attempt
     */
    private function loadEntity(PreparedRun $run, string $runId, RunLedger $ledger, EntityPlan $plan, WriteMode $mode, array $handlers, Evaluator $evaluator, ReferenceStore $store, array &$existed, array $createdBefore): int
    {
        $started = microtime(true);
        $this->dispatch(new EntityStarted($plan, $mode));
        $involved = $this->involved($plan, $handlers);

        foreach ($involved as $handler) {
            $handler->begin();
        }

        $count = 0;
        try {
            foreach (Waves::of($plan, $run->plan->fixtures) as $wave) {
                foreach (Waves::chunk($wave, $run->batchSize) as $instances) {
                    $event = new BeforeWrite($plan, $instances, array_map($evaluator->evaluate(...), $instances));
                    $this->dispatch($event);
                    $records = $event->records;
                    // Fields added by BeforeWrite listeners are written too; captures of earlier steps are not.
                    $recordFields = array_map(static fn (array $record): array => array_map(strval(...), array_keys($record)), $records);
                    $found = [];

                    foreach ($plan->mapping->steps as $i => $step) {
                        $items = [];
                        foreach ($instances as $j => $instance) {
                            $items[] = new WriteItem($instance->id(), $step->project($records[$j], $recordFields[$j]), $records[$j]);
                        }

                        foreach ($this->write($handlers[$step->connection], $plan, $i, $mode, $items) as $j => $fields) {
                            if (true === ($fields[ConnectionHandlerInterface::EXISTED] ?? false)) {
                                $found[$j] = true;
                            }
                            unset($fields[ConnectionHandlerInterface::EXISTED]);
                            $records[$j] = array_replace($records[$j], $fields);
                        }
                    }

                    $entries = [];
                    foreach ($instances as $j => $instance) {
                        $store->put($plan->entity, $instance->key, $records[$j]);
                        $wasFound = isset($found[$j]) && !isset($createdBefore[$instance->key]);
                        if ($wasFound) {
                            $existed[$plan->entity][$instance->key] = true;
                        }
                        $entries[$instance->key] = new LedgerEntry($records[$j], $wasFound);
                    }
                    $ledger->record($runId, $plan->entity, $entries);

                    $count += \count($instances);
                    $this->dispatch(new AfterWrite($plan, $instances, $records));
                }
            }

            foreach ($involved as $handler) {
                $handler->commit();
            }
        } catch (\Throwable $e) {
            $this->rollBack($involved);

            throw $e;
        }

        $this->dispatch(new EntityCompleted($plan, $count, microtime(true) - $started));

        return $count;
    }

    /**
     * Updates "!deferred" fields once every entity is written. Records that skip_existing found in the
     * target are left untouched; an upsert wrote null into their deferred fields, so they are updated.
     *
     * @param array<string, ConnectionHandlerInterface> $handlers
     * @param array<string, true>                       $existed
     */
    private function writeDeferred(PreparedRun $run, EntityPlan $plan, array $handlers, Evaluator $evaluator, ReferenceStore $store, array $existed): int
    {
        $involved = $this->involved($plan, $handlers);
        foreach ($involved as $handler) {
            $handler->begin();
        }

        if (WriteMode::Upsert === $run->mode($plan->mapping)) {
            $existed = [];
        }

        $count = 0;
        try {
            $instances = (static function () use ($run, $plan, $existed): \Generator {
                foreach ($run->plan->fixtures->definitions($plan->entity) as $definition) {
                    if ([] === $definition->deferredFields()) {
                        continue;
                    }
                    foreach ($definition->instances() as $instance) {
                        if (!isset($existed[$instance->key])) {
                            yield $instance;
                        }
                    }
                }
            })();

            foreach (Waves::chunk($instances, $run->batchSize) as $chunk) {
                $records = [];
                $values = [];
                foreach ($chunk as $j => $instance) {
                    $values[$j] = $evaluator->evaluateDeferred($instance);
                    $records[$j] = array_replace($store->get($plan->entity, $instance->key) ?? [], $values[$j]);
                }

                foreach ($plan->mapping->steps as $step) {
                    $items = [];
                    foreach ($chunk as $j => $instance) {
                        $payload = $step->project($values[$j], $instance->definition->fieldNames());
                        if ([] !== $payload) {
                            $items[] = new WriteItem($instance->id(), $payload, $records[$j]);
                        }
                    }
                    if ([] !== $items) {
                        $handlers[$step->connection]->update($plan->mapping, $step, $items);
                    }
                }

                foreach ($chunk as $j => $instance) {
                    $store->put($plan->entity, $instance->key, $records[$j]);
                }
                $count += \count($chunk);
            }

            foreach ($involved as $handler) {
                $handler->commit();
            }
        } catch (\Throwable $e) {
            $this->rollBack($involved);

            throw $e;
        }

        $this->dispatch(new DeferredWritten($plan, $count));

        return $count;
    }

    /**
     * @param array<string, ConnectionHandlerInterface> $handlers
     *
     * @return array<string, ConnectionHandlerInterface>
     */
    private function involved(EntityPlan $plan, array $handlers): array
    {
        $involved = [];
        foreach ($plan->mapping->steps as $step) {
            $involved[$step->connection] = $handlers[$step->connection];
        }

        return $involved;
    }

    /**
     * @param array<string, ConnectionHandlerInterface> $handlers
     */
    private function rollBack(array $handlers): void
    {
        foreach ($handlers as $handler) {
            try {
                $handler->rollBack();
            } catch (\Throwable $e) {
                $this->logger->error('Rollback failed: {message}', ['message' => $e->getMessage()]);
            }
        }
    }

    /**
     * @param list<WriteItem> $items
     *
     * @return list<array<string, mixed>>
     */
    private function write(ConnectionHandlerInterface $handler, EntityPlan $plan, int $step, WriteMode $mode, array $items): array
    {
        try {
            $captured = $handler->write($plan->mapping, $plan->mapping->steps[$step], $mode, $items);
        } catch (MultiFakerException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new HandlerException(\sprintf('Writing %s (step %d, %s) failed: %s', $plan->entity, $step + 1, $plan->mapping->steps[$step]->connection, $e->getMessage()), previous: $e);
        }

        if (\count($captured) !== \count($items)) {
            throw new HandlerException(\sprintf('Handler of "%s" returned %d results for %d items.', $plan->mapping->steps[$step]->connection, \count($captured), \count($items)));
        }

        return $captured;
    }

    private function dispatch(object $event): void
    {
        $this->dispatcher?->dispatch($event);
    }
}
