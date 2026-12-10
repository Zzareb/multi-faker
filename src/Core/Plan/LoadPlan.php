<?php

declare(strict_types=1);

namespace App\Core\Plan;

use App\Core\Config\EntityMapping;
use App\Core\Fixture\FixtureSet;

/**
 * Entities of a scenario in write order.
 */
final readonly class LoadPlan
{
    /**
     * @param list<EntityPlan>             $entities in dependency order
     * @param array<string, EntityMapping> $lookups  entities read with lookup(), by id
     */
    public function __construct(
        public FixtureSet $fixtures,
        public array $entities,
        public array $lookups = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public function order(): array
    {
        return array_map(static fn (EntityPlan $p): string => $p->entity, $this->entities);
    }

    /**
     * Connection ids used by the plan.
     *
     * @return list<string>
     */
    public function connections(): array
    {
        $ids = [];
        foreach ($this->entities as $plan) {
            foreach ($plan->mapping->steps as $step) {
                $ids[$step->connection] = true;
            }
        }
        foreach ($this->lookups as $mapping) {
            $ids[$mapping->steps[0]->connection] = true;
        }

        return array_keys($ids);
    }

    public function count(): int
    {
        return array_sum(array_map(static fn (EntityPlan $p): int => $p->count, $this->entities));
    }
}
