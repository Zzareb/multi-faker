<?php

declare(strict_types=1);

namespace App\Core\Handler;

use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;

/**
 * An open connection to one target, used by the runner for the whole run.
 */
interface ConnectionHandlerInterface
{
    /**
     * Key a handler adds (true) to the captures of an item that already existed in the target
     * (upsert / skip_existing). The runner removes it; teardown never deletes such items.
     */
    public const string EXISTED = '@existed';

    /**
     * Hosts this connection talks to, checked against the environment allow-list.
     *
     * @return list<string>
     */
    public function targetHosts(): array;

    /**
     * Starts a unit of work (one entity). Non transactional targets do nothing.
     */
    public function begin(): void;

    public function commit(): void;

    public function rollBack(): void;

    /**
     * Empties the step's target before loading.
     */
    public function truncate(EntityMapping $entity, StepMapping $step): void;

    /**
     * Writes a batch and returns, for each item in the same order, the fields captured from the target
     * (generated identifier, server-computed values...).
     *
     * @param list<WriteItem> $items
     *
     * @return list<array<string, mixed>>
     */
    public function write(EntityMapping $entity, StepMapping $step, WriteMode $mode, array $items): array;

    /**
     * Finds one existing record by field values (lookups of reference data): fields => values, the
     * identifier included. Null when nothing matches; an error when several records match.
     *
     * @param array<string, mixed> $criteria
     *
     * @return array<string, mixed>|null
     */
    public function find(EntityMapping $entity, StepMapping $step, array $criteria): ?array;

    /**
     * Updates already written items (deferred fields). The payload holds the fields to set; the record
     * holds the identifier and captured fields locating each item.
     *
     * @param list<WriteItem> $items
     */
    public function update(EntityMapping $entity, StepMapping $step, array $items): void;

    /**
     * Deletes items written by a previous run (teardown), located by their record.
     *
     * @param list<WriteItem> $items
     */
    public function delete(EntityMapping $entity, StepMapping $step, array $items): void;

    public function close(): void;
}
