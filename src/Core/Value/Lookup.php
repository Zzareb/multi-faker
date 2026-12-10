<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * "@crm.customer[email=ops@acme.test].company": a record that already exists in a target, found by
 * field values instead of a fixture key (reference data, shared environments).
 */
final readonly class Lookup implements Value
{
    /**
     * @param array<string, string> $criteria field => value; values may contain "{current}"
     * @param list<string>          $path     field path; empty for the identifier
     */
    public function __construct(
        public string $entity,
        public array $criteria,
        public array $path,
        public string $source,
    ) {
    }

    public function dependencies(): array
    {
        return [new Dependency($this->entity, null, Dependency::ALL_FIELDS, external: true)];
    }
}
