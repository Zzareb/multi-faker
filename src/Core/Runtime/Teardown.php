<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use App\Core\Config\WorkspaceLoader;
use App\Core\Exception\MultiFakerException;
use App\Core\Guard\EnvironmentGuard;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\HandlerRegistry;
use App\Core\Handler\WriteItem;
use App\Core\Ledger\RunLedger;
use App\Core\Ledger\RunStatus;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Deletes what a run created, in reverse dependency order. Records that already existed in the
 * target (found by upsert / skip_existing) are kept.
 */
final readonly class Teardown
{
    private const int BATCH = 500;

    public function __construct(
        private WorkspaceLoader $workspace,
        private HandlerRegistry $handlers,
        private EnvironmentGuard $guard,
        private RunLedger $ledger,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param (\Closure(string, int): void)|null $progress called with each entity and its deleted count
     *
     * @return array<string, int> deleted fixtures per entity, in delete order
     */
    public function run(string $runId, ?\Closure $progress = null): array
    {
        // A second teardown would delete the stored identifiers again, which a later run may have reused.
        if (RunStatus::TornDown === $this->ledger->status($runId)) {
            throw new MultiFakerException(\sprintf('Run "%s" was torn down already.', $runId));
        }
        $request = $this->ledger->request($runId);
        $environment = $this->workspace->environment($request->environment);
        $this->guard->assertEnvironment($environment);
        $entities = array_reverse(array_keys($this->ledger->entityStatuses($runId)));
        $mappings = [];
        foreach ($entities as $entity) {
            $mappings[$entity] = $this->workspace->entity($entity);
        }
        $ids = [];
        foreach ($mappings as $mapping) {
            foreach ($mapping->steps as $step) {
                $ids[$step->connection] = $step->connection;
            }
        }
        $connections = $this->workspace->connections($environment, array_values($ids));

        /** @var array<string, ConnectionHandlerInterface> $handlers */
        $handlers = [];
        $deleted = [];
        try {
            foreach ($entities as $entity) {
                $mapping = $mappings[$entity];
                foreach ($mapping->steps as $step) {
                    if (!isset($handlers[$step->connection])) {
                        $connection = $connections[$step->connection] ?? throw new MultiFakerException(\sprintf('Unknown connection "%s".', $step->connection));
                        $handlers[$step->connection] = $this->handlers->connect($connection);
                        $this->guard->assertHosts($environment, $step->connection, $handlers[$step->connection]->targetHosts());
                    }
                }

                $items = [];
                foreach ($this->ledger->entries($runId, $entity) as $key => $entry) {
                    if (!$entry->existed) {
                        $items[] = new WriteItem($entity.'.'.$key, [], $entry->record);
                    }
                }

                foreach (array_chunk($items, self::BATCH) as $chunk) {
                    foreach (array_reverse($mapping->steps) as $step) {
                        $handler = $handlers[$step->connection];
                        $handler->begin();
                        try {
                            $handler->delete($mapping, $step, $chunk);
                            $handler->commit();
                        } catch (\Throwable $e) {
                            $handler->rollBack();

                            throw $e;
                        }
                    }
                }

                $deleted[$entity] = \count($items);
                $this->logger->info('Deleted {count} {entity}.', ['count' => \count($items), 'entity' => $entity]);
                if ($progress instanceof \Closure) {
                    $progress($entity, \count($items));
                }
            }
        } finally {
            foreach ($handlers as $handler) {
                $handler->close();
            }
        }

        $this->ledger->tornDown($runId);

        return $deleted;
    }
}
