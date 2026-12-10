<?php

declare(strict_types=1);

namespace App\Handler\Dbal;

use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;
use App\Core\Exception\HandlerException;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\WriteItem;
use App\Core\Util\Arrays;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Writes batches with multi-row INSERTs.
 *
 * Capturing generated values (auto-increment ids...):
 *  - PostgreSQL: INSERT ... RETURNING, in batch;
 *  - other platforms with a natural key: batch INSERT, then SELECT by natural key;
 *  - otherwise: one INSERT per row (RETURNING on SQLite, lastInsertId() on MySQL).
 *
 * upsert / skip_existing look existing rows up by natural key first, then insert the missing ones
 * and (upsert) update the existing ones. Portable, and resumable after a failure.
 */
final readonly class DbalConnectionHandler implements ConnectionHandlerInterface
{
    /** Bound parameters per statement, under every supported platform limit. */
    private const int MAX_PARAMETERS = 30000;

    /** Rows looked up per SELECT by natural key. */
    private const int LOOKUP_ROWS = 1000;

    public function __construct(
        private Connection $connection,
        private string $connectionId,
    ) {
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function targetHosts(): array
    {
        $params = $this->connection->getParams();
        $host = $params['host'] ?? null;

        return \is_string($host) && '' !== $host ? [$host] : [];
    }

    public function begin(): void
    {
        $this->connection->beginTransaction();
    }

    public function commit(): void
    {
        $this->connection->commit();
    }

    public function rollBack(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
    }

    public function truncate(EntityMapping $entity, StepMapping $step): void
    {
        $table = $this->quoteTable($this->table($step));
        $platform = $this->connection->getDatabasePlatform();

        match (true) {
            $platform instanceof PostgreSQLPlatform => $this->connection->executeStatement(\sprintf('TRUNCATE TABLE %s RESTART IDENTITY CASCADE', $table)),
            $platform instanceof AbstractMySQLPlatform => $this->mysqlTruncate($table),
            $platform instanceof SQLitePlatform => $this->sqliteTruncate($table, $this->table($step)),
            default => $this->connection->executeStatement($this->connection->getDatabasePlatform()->getTruncateTableSQL($table, true)),
        };
    }

    public function write(EntityMapping $entity, StepMapping $step, WriteMode $mode, array $items): array
    {
        $rows = array_map(fn (WriteItem $item): array => $this->toColumns($step, $item->payload), $items);
        $capture = $this->captureColumns($entity, $step, $items);

        if (WriteMode::Insert === $mode) {
            return $this->insert($entity, $step, $rows, $capture);
        }

        $naturalKey = array_map(fn (string $field): string => $this->column($step, $field), $entity->naturalKey);
        foreach ($rows as $i => $row) {
            foreach ($naturalKey as $j => $column) {
                if (!\array_key_exists($column, $row)) {
                    throw new HandlerException(\sprintf('%s: natural key field "%s" is not written by this step of "%s".', $items[$i]->fixtureId, $entity->naturalKey[$j], $this->connectionId));
                }
            }
        }

        $existing = $this->selectByNaturalKey($step, $naturalKey, $rows, $capture);
        $missing = [];
        $results = [];
        foreach ($rows as $i => $row) {
            $found = $existing[$this->tupleKey($row, $naturalKey)] ?? null;
            if (null === $found) {
                $missing[$i] = $row;
                continue;
            }
            if (WriteMode::Upsert === $mode) {
                $this->updateByNaturalKey($step, $naturalKey, $row);
            }
            $results[$i] = [...$this->captured($found, $capture), self::EXISTED => true];
        }

        if ([] !== $missing) {
            $inserted = $this->insert($entity, $step, array_values($missing), $capture);
            foreach (array_keys($missing) as $n => $i) {
                $results[$i] = $inserted[$n];
            }
        }

        ksort($results);

        return array_values($results);
    }

    public function find(EntityMapping $entity, StepMapping $step, array $criteria): ?array
    {
        $columns = [...Arrays::stringMap($step->options['columns'] ?? null) ?? [], ...Arrays::stringMap($step->options['returning'] ?? null) ?? []];
        $where = [];
        $values = [];
        foreach ($criteria as $field => $value) {
            $where[] = $this->connection->quoteSingleIdentifier($columns[$field] ?? $field).' = ?';
            $values[] = $this->convert($value);
        }
        [$params, $types] = $this->bind($values);
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT * FROM %s WHERE %s %s', $this->quoteTable($this->table($step)), implode(' AND ', $where) ?: '1 = 1', $this->connection->getDatabasePlatform()->modifyLimitQuery('', 2)),
            $params,
            $types,
        );

        if (\count($rows) > 1) {
            throw new HandlerException(\sprintf('Lookup in "%s" matches several rows for %s; add criteria.', $this->table($step), json_encode($criteria)));
        }
        if ([] === $rows) {
            return null;
        }

        // Columns back to field names.
        $fields = array_flip($columns);
        $record = [];
        foreach ($rows[0] as $column => $value) {
            $record[$fields[$column] ?? $column] = \is_string($value) && 1 === preg_match('/^-?[1-9]\d{0,17}$|^0$/', $value) ? (int) $value : $value;
        }

        return $record;
    }

    public function update(EntityMapping $entity, StepMapping $step, array $items): void
    {
        [$field, $column] = $this->matchBy($entity, $step);
        foreach ($items as $item) {
            $set = $this->toColumns($step, $item->payload);
            if ([] === $set) {
                continue;
            }
            [$params, $types] = $this->bind([...array_values($set), $this->matchValue($item, $field)]);
            $this->connection->executeStatement(
                \sprintf(
                    'UPDATE %s SET %s WHERE %s = ?',
                    $this->quoteTable($this->table($step)),
                    implode(', ', array_map(fn (string $c): string => $this->connection->quoteSingleIdentifier($c).' = ?', array_keys($set))),
                    $this->connection->quoteSingleIdentifier($column),
                ),
                $params,
                $types,
            );
        }
    }

    public function delete(EntityMapping $entity, StepMapping $step, array $items): void
    {
        [$field, $column] = $this->matchBy($entity, $step);
        $values = array_map(fn (WriteItem $item): mixed => $this->matchValue($item, $field), $items);

        foreach (array_chunk($values, self::LOOKUP_ROWS) as $chunk) {
            [$params, $types] = $this->bind($chunk);
            $this->connection->executeStatement(
                \sprintf('DELETE FROM %s WHERE %s IN (%s)', $this->quoteTable($this->table($step)), $this->connection->quoteSingleIdentifier($column), implode(', ', array_fill(0, \count($chunk), '?'))),
                $params,
                $types,
            );
        }
    }

    public function close(): void
    {
        $this->connection->close();
    }

    /**
     * @return array{string, string} field and column locating a row of this step
     */
    private function matchBy(EntityMapping $entity, StepMapping $step): array
    {
        $field = \is_string($step->options['match_by'] ?? null) ? $step->options['match_by'] : $entity->identifier;
        $returning = Arrays::stringMap($step->options['returning'] ?? null) ?? [];

        return [$field, $returning[$field] ?? $this->column($step, $field)];
    }

    private function matchValue(WriteItem $item, string $field): mixed
    {
        $value = $item->record[$field] ?? throw new HandlerException(\sprintf('%s: no "%s" value to locate the row (set "match_by" on the step).', $item->fixtureId, $field));

        return $this->convert($value);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, string>      $capture field => column
     *
     * @return list<array<string, mixed>>
     */
    private function insert(EntityMapping $entity, StepMapping $step, array $rows, array $capture): array
    {
        $platform = $this->connection->getDatabasePlatform();
        $results = array_fill(0, \count($rows), []);

        // Rows of one statement must share their columns.
        $groups = [];
        foreach ($rows as $i => $row) {
            $groups[implode(',', array_keys($row))][$i] = $row;
        }

        foreach ($groups as $group) {
            if ([] === $capture) {
                $this->insertRows($step, array_values($group), []);
                continue;
            }

            if ($platform instanceof PostgreSQLPlatform) {
                // Rows come back in VALUES order for a single INSERT ... VALUES statement.
                foreach ($this->chunks($group) as $chunk) {
                    $returned = $this->insertRows($step, array_values($chunk), array_values($capture));
                    foreach (array_keys($chunk) as $n => $i) {
                        $results[$i] = $this->captured($returned[$n] ?? [], $capture);
                    }
                }
                continue;
            }

            if ([] !== $entity->naturalKey) {
                $naturalKey = array_map(fn (string $field): string => $this->column($step, $field), $entity->naturalKey);
                $this->insertRows($step, array_values($group), []);
                $found = $this->selectByNaturalKey($step, $naturalKey, $group, $capture);
                foreach ($group as $i => $row) {
                    $results[$i] = $this->captured($found[$this->tupleKey($row, $naturalKey)] ?? throw new HandlerException(\sprintf('Row inserted in "%s" not found back by natural key.', $this->table($step))), $capture);
                }
                continue;
            }

            foreach ($group as $i => $row) {
                $results[$i] = $this->captured($this->insertOne($step, $row, $capture), $capture);
            }
        }

        return $results;
    }

    /**
     * @param list<array<string, mixed>> $rows      same columns
     * @param list<string>               $returning
     *
     * @return list<array<string, mixed>>
     */
    private function insertRows(StepMapping $step, array $rows, array $returning): array
    {
        $returned = [];
        foreach ($this->chunks($rows) as $chunk) {
            $columns = array_keys($chunk[array_key_first($chunk)]);
            $placeholders = '('.implode(', ', array_fill(0, \count($columns), '?')).')';
            $sql = \sprintf(
                'INSERT INTO %s (%s) VALUES %s',
                $this->quoteTable($this->table($step)),
                implode(', ', array_map($this->connection->quoteSingleIdentifier(...), $columns)),
                implode(', ', array_fill(0, \count($chunk), $placeholders)),
            );
            if ([] === $columns) {
                $sql = \sprintf('INSERT INTO %s DEFAULT VALUES', $this->quoteTable($this->table($step)));
            }

            [$params, $types] = $this->bind(array_merge(...array_map(array_values(...), array_values($chunk))));

            if ([] === $returning) {
                $this->connection->executeStatement($sql, $params, $types);
                continue;
            }

            $sql .= ' RETURNING '.implode(', ', array_map($this->connection->quoteSingleIdentifier(...), $returning));
            foreach ($this->connection->fetchAllAssociative($sql, $params, $types) as $row) {
                $returned[] = $row;
            }
        }

        return $returned;
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $capture
     *
     * @return array<string, mixed>
     */
    private function insertOne(StepMapping $step, array $row, array $capture): array
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return $this->insertRows($step, [$row], array_values($capture))[0] ?? [];
        }

        $this->insertRows($step, [$row], []);
        $id = $this->connection->lastInsertId();
        $identifierColumn = array_values($capture)[0];
        $result = [$identifierColumn => $id];
        if (\count($capture) > 1) {
            $result = $this->connection->fetchAssociative(
                \sprintf('SELECT %s FROM %s WHERE %s = ?', implode(', ', array_map($this->connection->quoteSingleIdentifier(...), array_values($capture))), $this->quoteTable($this->table($step)), $this->connection->quoteSingleIdentifier($identifierColumn)),
                [$id],
            ) ?: $result;
        }

        return $result;
    }

    /**
     * @param list<string>                           $naturalKey columns
     * @param array<array-key, array<string, mixed>> $rows
     * @param array<string, string>                  $capture
     *
     * @return array<string, array<string, mixed>> tuple key => row
     */
    private function selectByNaturalKey(StepMapping $step, array $naturalKey, array $rows, array $capture): array
    {
        $columns = array_values(array_unique([...$naturalKey, ...array_values($capture)]));
        $found = [];

        $quoted = array_map($this->connection->quoteSingleIdentifier(...), $naturalKey);
        $tuple = 1 === \count($naturalKey) ? '?' : '('.implode(', ', array_fill(0, \count($naturalKey), '?')).')';

        foreach ($this->chunks($rows, \count($naturalKey), self::LOOKUP_ROWS) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                foreach ($naturalKey as $column) {
                    $values[] = $row[$column];
                }
            }
            [$params, $types] = $this->bind($values);
            // Row values "(a, b) IN ((?, ?), ...)" work on PostgreSQL, MySQL and SQLite.
            $sql = \sprintf(
                'SELECT %s FROM %s WHERE %s IN (%s)',
                implode(', ', array_map($this->connection->quoteSingleIdentifier(...), $columns)),
                $this->quoteTable($this->table($step)),
                1 === \count($quoted) ? $quoted[0] : '('.implode(', ', $quoted).')',
                implode(', ', array_fill(0, \count($chunk), $tuple)),
            );
            foreach ($this->connection->fetchAllAssociative($sql, $params, $types) as $row) {
                $found[$this->tupleKey($row, $naturalKey)] = $row;
            }
        }

        return $found;
    }

    /**
     * @param list<string>         $naturalKey
     * @param array<string, mixed> $row
     */
    private function updateByNaturalKey(StepMapping $step, array $naturalKey, array $row): void
    {
        $set = array_diff_key($row, array_flip($naturalKey));
        if ([] === $set) {
            return;
        }

        [$params, $types] = $this->bind([...array_values($set), ...array_map(static fn (string $c): mixed => $row[$c], $naturalKey)]);
        $this->connection->executeStatement(
            \sprintf(
                'UPDATE %s SET %s WHERE %s',
                $this->quoteTable($this->table($step)),
                implode(', ', array_map(fn (string $c): string => $this->connection->quoteSingleIdentifier($c).' = ?', array_keys($set))),
                implode(' AND ', array_map(fn (string $c): string => $this->connection->quoteSingleIdentifier($c).' = ?', $naturalKey)),
            ),
            $params,
            $types,
        );
    }

    /**
     * Columns to capture, as field => column.
     *
     * @param list<WriteItem> $items
     *
     * @return array<string, string>
     */
    private function captureColumns(EntityMapping $entity, StepMapping $step, array $items): array
    {
        $returning = Arrays::stringMap($step->options['returning'] ?? null);
        if (null !== $returning) {
            return $returning;
        }

        foreach ($items as $item) {
            if (!\array_key_exists($entity->identifier, $item->record) || null === $item->record[$entity->identifier]) {
                return [$entity->identifier => $this->column($step, $entity->identifier)];
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $capture
     *
     * @return array<string, mixed>
     */
    private function captured(array $row, array $capture): array
    {
        $result = [];
        foreach ($capture as $field => $column) {
            $value = $row[$column] ?? null;
            $result[$field] = \is_string($value) && 1 === preg_match('/^-?[1-9]\d{0,17}$|^0$/', $value) ? (int) $value : $value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function toColumns(StepMapping $step, array $payload): array
    {
        $row = [];
        foreach ($payload as $field => $value) {
            $row[$this->column($step, $field)] = $this->convert($value);
        }

        return $row;
    }

    private function column(StepMapping $step, string $field): string
    {
        $columns = $step->options['columns'] ?? [];

        return \is_array($columns) && \is_string($columns[$field] ?? null) ? $columns[$field] : $field;
    }

    private function table(StepMapping $step): string
    {
        $table = $step->options['table'] ?? null;

        return \is_string($table) ? $table : throw new HandlerException('Missing "table" option.');
    }

    private function quoteTable(string $table): string
    {
        return implode('.', array_map($this->connection->quoteSingleIdentifier(...), explode('.', $table)));
    }

    private function mysqlTruncate(string $table): void
    {
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $this->connection->executeStatement(\sprintf('TRUNCATE TABLE %s', $table));
        } finally {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function sqliteTruncate(string $quoted, string $table): void
    {
        $this->connection->executeStatement(\sprintf('DELETE FROM %s', $quoted));
        if (false !== $this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'")) {
            $this->connection->executeStatement('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
        }
    }

    /**
     * Splits rows so that a statement stays under the parameter limit.
     *
     * @template K of array-key
     *
     * @param array<K, array<string, mixed>> $rows
     *
     * @return \Generator<int, non-empty-array<K, array<string, mixed>>>
     */
    private function chunks(array $rows, ?int $parametersPerRow = null, int $maxRows = \PHP_INT_MAX): \Generator
    {
        if ([] === $rows) {
            return;
        }
        $perRow = max(1, $parametersPerRow ?? \count($rows[array_key_first($rows)]));
        $size = max(1, min($maxRows, intdiv(self::MAX_PARAMETERS, $perRow)));

        yield from array_chunk($rows, $size, true);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     */
    private function tupleKey(array $row, array $columns): string
    {
        return implode("\x1F", array_map(static function (string $column) use ($row): string {
            $value = $row[$column] ?? null;

            return match (true) {
                \is_bool($value) => $value ? '1' : '0',
                \is_scalar($value) => (string) $value,
                default => '',
            };
        }, $columns));
    }

    private function convert(mixed $value): mixed
    {
        return match (true) {
            null === $value, \is_scalar($value) => $value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \Stringable => (string) $value,
            default => json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        };
    }

    /**
     * @param list<mixed> $values
     *
     * @return array{list<mixed>, list<ParameterType>}
     */
    private function bind(array $values): array
    {
        $types = array_map(static fn (mixed $v): ParameterType => match (true) {
            null === $v => ParameterType::NULL,
            \is_bool($v) => ParameterType::BOOLEAN,
            \is_int($v) => ParameterType::INTEGER,
            default => ParameterType::STRING,
        }, $values);

        return [$values, $types];
    }
}
