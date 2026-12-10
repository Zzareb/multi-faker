<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * "@app.entity.key[.field[.sub]]": a field of another fixture, the identifier when no field is given.
 *
 * The key may contain "{current}" (replaced by the range value) or "*" (a random matching fixture,
 * stable for a given seed).
 */
final readonly class Reference implements Value
{
    /**
     * @param list<string> $path field path; empty for the identifier
     */
    public function __construct(
        public string $entity,
        public string $key,
        public array $path,
        public string $source,
    ) {
    }

    public function dependencies(): array
    {
        return [new Dependency($this->entity, $this->key, $this->path[0] ?? null)];
    }
}
