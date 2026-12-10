<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Core\Config\WriteMode;
use App\Core\Exception\MultiFakerException;
use App\Core\Ledger\EntityStatus;
use App\Core\Ledger\LedgerEntry;
use App\Core\Ledger\RecordCodec;
use App\Core\Ledger\RunLedger;
use App\Core\Ledger\RunStatus;
use App\Core\Runtime\PreparedRun;
use App\Core\Runtime\ReferenceStoreType;
use App\Core\Runtime\RunReport;
use App\Core\Runtime\RunRequest;
use App\Core\Util\Arrays;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;

/**
 * Run ledger in the tool's database (DATABASE_URL). Like the Messenger Doctrine transport, it creates
 * its tables on first use.
 */
final class DbalRunLedger implements RunLedger
{
    private bool $ready = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock = new NativeClock(),
    ) {
    }

    public function setup(): void
    {
        if ($this->ready) {
            return;
        }
        if (!$this->connection->createSchemaManager()->tablesExist([LedgerSchema::RUN, LedgerSchema::ENTITY, LedgerSchema::FIXTURE])) {
            LedgerSchema::create($this->connection);
        }
        $this->ready = true;
    }

    public function start(PreparedRun $run): string
    {
        $this->setup();
        $id = $run->request->runId ?? Uuid::v7()->toRfc4122();
        $request = $run->request;

        $this->connection->transactional(function () use ($id, $run, $request): void {
            $this->connection->insert(LedgerSchema::RUN, [
                'id' => $id,
                'scenario' => $run->scenario->name,
                'environment' => $run->environment->name,
                'seed' => $run->seed,
                'status' => RunStatus::Running->value,
                'request' => RecordCodec::encode([
                    'scenario' => $request->scenario,
                    'environment' => $request->environment,
                    'seed' => $run->seed,
                    'mode' => $request->mode?->value,
                    'truncate' => $request->truncate,
                    'batch_size' => $request->batchSize,
                    'parameters' => $request->parameters,
                    'reference_store' => $request->referenceStore?->value,
                ]),
                'total' => $run->plan->count(),
                'started_at' => $this->now(),
            ]);
            foreach ($run->plan->entities as $position => $plan) {
                $this->connection->insert(LedgerSchema::ENTITY, [
                    'run_id' => $id,
                    'entity' => $plan->entity,
                    'position' => $position,
                    'fixtures' => $plan->count,
                    'status' => EntityStatus::Pending->value,
                    'written' => 0,
                ]);
            }
        });

        return $id;
    }

    public function reopen(string $runId): void
    {
        $this->summary($runId);
        $this->connection->update(LedgerSchema::RUN, ['status' => RunStatus::Running->value, 'error' => null, 'finished_at' => null], ['id' => $runId]);
    }

    public function request(string $runId): RunRequest
    {
        $this->setup();
        $json = $this->connection->fetchOne('SELECT request FROM '.LedgerSchema::RUN.' WHERE id = ?', [$runId]);
        if (!\is_string($json)) {
            throw new MultiFakerException(\sprintf('Unknown run "%s".', $runId));
        }
        $data = RecordCodec::decode($json);

        return new RunRequest(
            scenario: Arrays::string($data['scenario'] ?? null),
            environment: Arrays::string($data['environment'] ?? null),
            seed: \is_int($data['seed'] ?? null) ? $data['seed'] : null,
            mode: \is_string($data['mode'] ?? null) ? WriteMode::from($data['mode']) : null,
            truncate: \is_bool($data['truncate'] ?? null) ? $data['truncate'] : null,
            batchSize: \is_int($data['batch_size'] ?? null) ? $data['batch_size'] : null,
            parameters: Arrays::nullableStringKeyed($data['parameters'] ?? null) ?? [],
            referenceStore: \is_string($data['reference_store'] ?? null) ? ReferenceStoreType::from($data['reference_store']) : null,
        );
    }

    public function status(string $runId): RunStatus
    {
        return $this->summary($runId)->status;
    }

    public function entityStatuses(string $runId): array
    {
        $statuses = [];
        foreach ($this->summary($runId)->entities as $entity) {
            $statuses[$entity->entity] = $entity->status;
        }

        return $statuses;
    }

    public function entries(string $runId, string $entity): iterable
    {
        $this->setup();
        $result = $this->connection->executeQuery(
            'SELECT fixture_key, record, existed FROM '.LedgerSchema::FIXTURE.' WHERE run_id = ? AND entity = ?',
            [$runId, $entity],
        );
        while (false !== $row = $result->fetchAssociative()) {
            yield Arrays::string($row['fixture_key']) => new LedgerEntry(RecordCodec::decode(Arrays::string($row['record'])), (bool) $row['existed']);
        }
    }

    public function forget(string $runId, string $entity): void
    {
        $this->connection->delete(LedgerSchema::FIXTURE, ['run_id' => $runId, 'entity' => $entity]);
    }

    public function entityStarted(string $runId, string $entity, WriteMode $mode): void
    {
        $this->connection->update(LedgerSchema::ENTITY, ['status' => EntityStatus::Running->value, 'mode' => $mode->value, 'written' => 0], ['run_id' => $runId, 'entity' => $entity]);
    }

    public function record(string $runId, string $entity, array $entries): void
    {
        $this->connection->transactional(function () use ($runId, $entity, $entries): void {
            foreach ($entries as $key => $entry) {
                $this->connection->insert(
                    LedgerSchema::FIXTURE,
                    ['run_id' => $runId, 'entity' => $entity, 'fixture_key' => (string) $key, 'record' => RecordCodec::encode($entry->record), 'existed' => $entry->existed],
                    ['existed' => ParameterType::BOOLEAN],
                );
            }
            $this->connection->executeStatement(
                'UPDATE '.LedgerSchema::ENTITY.' SET written = written + ? WHERE run_id = ? AND entity = ?',
                [\count($entries), $runId, $entity],
            );
        });
    }

    public function entityCompleted(string $runId, string $entity, int $written): void
    {
        $this->connection->update(LedgerSchema::ENTITY, ['status' => EntityStatus::Completed->value, 'written' => $written], ['run_id' => $runId, 'entity' => $entity]);
    }

    public function entityFailed(string $runId, string $entity): void
    {
        $this->connection->update(LedgerSchema::ENTITY, ['status' => EntityStatus::Failed->value], ['run_id' => $runId, 'entity' => $entity]);
    }

    public function completed(string $runId, RunReport $report): void
    {
        $this->finish($runId, RunStatus::Completed, null);
    }

    public function failed(string $runId, \Throwable $error): void
    {
        $this->finish($runId, RunStatus::Failed, $error->getMessage());
    }

    public function tornDown(string $runId): void
    {
        $this->finish($runId, RunStatus::TornDown, null);
    }

    /**
     * @return list<RunSummary> most recent first
     */
    public function recent(int $limit = 50): array
    {
        $this->setup();
        $runs = [];
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM '.LedgerSchema::RUN.' ORDER BY started_at DESC, id DESC '.$this->connection->getDatabasePlatform()->modifyLimitQuery('', $limit));
        foreach ($rows as $row) {
            $runs[] = $this->hydrate($row, []);
        }

        return $runs;
    }

    public function find(string $runId): ?RunSummary
    {
        $this->setup();
        $row = $this->connection->fetchAssociative('SELECT * FROM '.LedgerSchema::RUN.' WHERE id = ?', [$runId]);
        if (false === $row) {
            return null;
        }

        $entities = [];
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM '.LedgerSchema::ENTITY.' WHERE run_id = ? ORDER BY position', [$runId]) as $entity) {
            $entities[] = new RunEntitySummary(
                Arrays::string($entity['entity']),
                $this->int($entity['fixtures']),
                EntityStatus::from(Arrays::string($entity['status'])),
                \is_string($entity['mode']) ? $entity['mode'] : null,
                $this->int($entity['written']),
            );
        }

        return $this->hydrate($row, $entities);
    }

    public function summary(string $runId): RunSummary
    {
        return $this->find($runId) ?? throw new MultiFakerException(\sprintf('Unknown run "%s".', $runId));
    }

    private function finish(string $runId, RunStatus $status, ?string $error): void
    {
        $this->connection->update(LedgerSchema::RUN, ['status' => $status->value, 'error' => $error, 'finished_at' => $this->now()], ['id' => $runId]);
    }

    /**
     * @param array<string, mixed>   $row
     * @param list<RunEntitySummary> $entities
     */
    private function hydrate(array $row, array $entities): RunSummary
    {
        return new RunSummary(
            id: Arrays::string($row['id']),
            scenario: Arrays::string($row['scenario']),
            environment: Arrays::string($row['environment']),
            seed: $this->int($row['seed']),
            status: RunStatus::from(Arrays::string($row['status'])),
            total: $this->int($row['total']),
            error: \is_string($row['error']) ? $row['error'] : null,
            startedAt: new \DateTimeImmutable(Arrays::string($row['started_at'])),
            finishedAt: \is_string($row['finished_at']) ? new \DateTimeImmutable($row['finished_at']) : null,
            entities: $entities,
        );
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
