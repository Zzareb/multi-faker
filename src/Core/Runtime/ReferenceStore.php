<?php

declare(strict_types=1);

namespace App\Core\Runtime;

/**
 * Keeps what written fixtures expose to references: their identifier and referenced fields.
 *
 * Only retained fields are kept so that large runs stay in memory; an implementation spilling to
 * disk can replace the in-memory one for very large datasets.
 */
interface ReferenceStore
{
    /**
     * @param list<string>|null $fields fields to keep, null for every field
     */
    public function retain(string $entity, string $identifier, ?array $fields): void;

    /**
     * @param array<string, mixed> $record
     */
    public function put(string $entity, string $key, array $record): void;

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $entity, string $key): ?array;

    public function identifier(string $entity): string;

    /**
     * Keys written so far matching an fnmatch pattern, in write order.
     *
     * @return list<string>
     */
    public function keys(string $entity, string $pattern = '*'): array;
}
