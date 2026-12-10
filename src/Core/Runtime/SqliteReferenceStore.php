<?php

declare(strict_types=1);

namespace App\Core\Runtime;

/**
 * ReferenceStore spilling records to a temporary SQLite file, for runs in the millions.
 *
 * Writes are buffered and flushed in transactions; keys stay in memory (a few dozen bytes each) so
 * that random picks ("@crm.customer.*") stay fast.
 */
final class SqliteReferenceStore implements ReferenceStore
{
    private const int FLUSH_EVERY = 2000;

    private readonly \PDO $pdo;

    private readonly string $path;

    /** @var array<string, array<string, true>|null> */
    private array $retained = [];

    /** @var array<string, string> */
    private array $identifiers = [];

    /** @var list<array{string, string, string}> */
    private array $buffer = [];

    /** @var array<string, array<string>> entity => key => key, in first write order */
    private array $keys = [];

    /** @var array<string, array<string, list<string>>> */
    private array $patternCache = [];

    private ?\PDOStatement $select = null;

    public function __construct(?string $directory = null)
    {
        $this->path = tempnam($directory ?? sys_get_temp_dir(), 'multi-faker-refs-') ?: throw new \RuntimeException('Cannot create the reference store file.');
        $this->pdo = new \PDO('sqlite:'.$this->path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF; PRAGMA temp_store = MEMORY');
        $this->pdo->exec('CREATE TABLE refs (entity TEXT NOT NULL, key TEXT NOT NULL, data BLOB NOT NULL, PRIMARY KEY (entity, key)) WITHOUT ROWID');
    }

    public function __destruct()
    {
        $this->select = null;
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }

    public function retain(string $entity, string $identifier, ?array $fields): void
    {
        $this->identifiers[$entity] = $identifier;
        $this->retained[$entity] = null === $fields ? null : array_fill_keys([$identifier, ...$fields], true);
    }

    public function put(string $entity, string $key, array $record): void
    {
        $retained = $this->retained[$entity] ?? null;
        $this->buffer[] = [$entity, $key, serialize(null === $retained ? $record : array_intersect_key($record, $retained))];
        $this->keys[$entity][$key] = $key;
        unset($this->patternCache[$entity]);

        if (\count($this->buffer) >= self::FLUSH_EVERY) {
            $this->flush();
        }
    }

    public function get(string $entity, string $key): ?array
    {
        $this->flush();
        $this->select ??= $this->pdo->prepare('SELECT data FROM refs WHERE entity = ? AND key = ?');
        $this->select->execute([$entity, $key]);
        $data = $this->select->fetchColumn();
        $this->select->closeCursor();

        if (!\is_string($data)) {
            return null;
        }

        $record = unserialize($data);

        return \is_array($record) ? $this->stringKeyed($record) : null;
    }

    public function identifier(string $entity): string
    {
        return $this->identifiers[$entity] ?? 'id';
    }

    public function keys(string $entity, string $pattern = '*'): array
    {
        if (isset($this->patternCache[$entity][$pattern])) {
            return $this->patternCache[$entity][$pattern];
        }

        $keys = array_values($this->keys[$entity] ?? []);
        if ('*' !== $pattern) {
            $keys = array_values(array_filter($keys, static fn (string $key): bool => fnmatch($pattern, $key)));
        }

        return $this->patternCache[$entity][$pattern] = $keys;
    }

    private function flush(): void
    {
        if ([] === $this->buffer) {
            return;
        }

        $this->pdo->beginTransaction();
        $insert = $this->pdo->prepare('INSERT OR REPLACE INTO refs (entity, key, data) VALUES (?, ?, ?)');
        foreach ($this->buffer as $row) {
            $insert->execute($row);
        }
        $this->pdo->commit();
        $this->buffer = [];
    }

    /**
     * @param array<mixed> $record
     *
     * @return array<string, mixed>
     */
    private function stringKeyed(array $record): array
    {
        $result = [];
        foreach ($record as $field => $value) {
            $result[(string) $field] = $value;
        }

        return $result;
    }
}
