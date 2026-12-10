<?php

declare(strict_types=1);

namespace App\Core\Plan;

use App\Core\Config\EntityMapping;

/**
 * How one entity is loaded within a run.
 */
final readonly class EntityPlan
{
    /**
     * @param list<string>      $dependsOn       entities written before this one
     * @param bool              $selfReferencing fixtures reference other fixtures of the same entity
     *                                           (trees: category.parent), loaded in waves
     * @param list<string>|null $retainedFields  fields kept in memory for references, null for all
     * @param list<string>      $deferredFields  fields written as null, then updated after every entity
     */
    public function __construct(
        public string $entity,
        public EntityMapping $mapping,
        public array $dependsOn,
        public bool $selfReferencing,
        public ?array $retainedFields,
        public int $count,
        public array $deferredFields = [],
    ) {
    }
}
