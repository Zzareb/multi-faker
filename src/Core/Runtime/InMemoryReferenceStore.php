<?php

declare(strict_types=1);

namespace App\Core\Runtime;

/**
 * ReferenceStore keeping retained fields in PHP arrays.
 */
final class InMemoryReferenceStore implements ReferenceStore
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $records = [];

    /** @var array<string, array<string, true>|null> */
    private array $retained = [];

    /** @var array<string, string> */
    private array $identifiers = [];

    /** @var array<string, array<string, list<string>>> entity => pattern => keys */
    private array $patternCache = [];

    public function retain(string $entity, string $identifier, ?array $fields): void
    {
        $this->identifiers[$entity] = $identifier;
        $this->retained[$entity] = null === $fields ? null : array_fill_keys([$identifier, ...$fields], true);
    }

    public function put(string $entity, string $key, array $record): void
    {
        $retained = $this->retained[$entity] ?? null;
        $this->records[$entity][$key] = null === $retained ? $record : array_intersect_key($record, $retained);
        unset($this->patternCache[$entity]);
    }

    public function get(string $entity, string $key): ?array
    {
        return $this->records[$entity][$key] ?? null;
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

        $keys = array_map(strval(...), array_keys($this->records[$entity] ?? []));
        if ('*' !== $pattern) {
            $keys = array_values(array_filter($keys, static fn (string $key): bool => fnmatch($pattern, $key)));
        }

        return $this->patternCache[$entity][$pattern] = $keys;
    }
}
