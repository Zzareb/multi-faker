<?php

declare(strict_types=1);

namespace App\Core\Plan;

use App\Core\Config\EntityMapping;
use App\Core\Exception\PlanException;
use App\Core\Fixture\FixtureDefinition;
use App\Core\Fixture\FixtureSet;
use App\Core\Value\Dependency;

/**
 * Orders entities so that every referenced fixture is written before the fixtures referencing it.
 *
 * The graph is built per entity, not per fixture, so 100k fixtures referencing "@crm.customer.*"
 * cost one edge. References between fixtures of the same entity are ordered at run time in waves.
 */
final class Planner
{
    /**
     * @param \Closure(string): EntityMapping $mappings resolves "app.entity" to its mapping
     */
    public function plan(FixtureSet $fixtures, \Closure $mappings): LoadPlan
    {
        $entities = $fixtures->entities();
        $edges = array_fill_keys($entities, []);
        $selfReferencing = array_fill_keys($entities, false);
        $deferred = array_fill_keys($entities, []);
        $external = [];
        $retained = [];
        $resolved = [];

        foreach ($entities as $entity) {
            // Indexes the keys, which reports a key defined twice: the ledger records fixtures by key.
            $fixtures->keys($entity);
            $resolved[$entity] = $mappings($entity);
            $retained[$entity] = [$resolved[$entity]->identifier => true];
        }

        foreach ($entities as $entity) {
            foreach ($fixtures->definitions($entity) as $definition) {
                foreach (array_keys($definition->deferredFields()) as $field) {
                    $deferred[$entity][$field] = true;
                }

                $dependencies = array_map(static fn (Dependency $d): array => [$d, false], $definition->dependencies());
                foreach ($definition->deferredDependencies() as $dependency) {
                    $dependencies[] = [$dependency, true];
                }

                foreach ($dependencies as [$dependency, $isDeferred]) {
                    if ($dependency->external) {
                        // lookup(): an existing record, read from the target. If the scenario also
                        // loads that entity, load it first so that lookups can find those rows.
                        $external[$dependency->entity] ??= $mappings($dependency->entity);
                        if (!$isDeferred && $dependency->entity !== $entity && isset($edges[$dependency->entity])) {
                            $edges[$entity][$dependency->entity] = true;
                        }
                        continue;
                    }

                    $this->checkDependency($fixtures, $definition, $dependency, $isDeferred);

                    if ($isDeferred) {
                        // Written after every entity: no ordering constraint.
                    } elseif ($dependency->entity === $entity) {
                        $selfReferencing[$entity] = true;
                    } else {
                        $edges[$entity][$dependency->entity] = true;
                    }

                    if (Dependency::ALL_FIELDS === $dependency->field) {
                        $retained[$dependency->entity] = null;
                    } elseif (null !== $retained[$dependency->entity] && null !== $dependency->field) {
                        $retained[$dependency->entity][$dependency->field] = true;
                    }
                }
            }
        }

        foreach ($deferred as $entity => $fields) {
            if ([] !== $fields) {
                $retained[$entity] = null; // the deferred update locates rows with any captured field
            }
        }

        $plans = [];
        foreach ($this->sort($entities, $edges) as $entity) {
            $plans[] = new EntityPlan(
                $entity,
                $resolved[$entity],
                array_keys($edges[$entity]),
                $selfReferencing[$entity],
                null === $retained[$entity] ? null : array_keys($retained[$entity]),
                $fixtures->count($entity),
                array_keys($deferred[$entity]),
            );
        }

        return new LoadPlan($fixtures, $plans, $external);
    }

    private function checkDependency(FixtureSet $fixtures, FixtureDefinition $definition, Dependency $dependency, bool $deferred = false): void
    {
        $context = \sprintf('%s: %s.%s', $definition->source, $definition->entity, $definition->keys->pattern);

        if ([] === $fixtures->definitions($dependency->entity)) {
            throw new PlanException(\sprintf('%s references "%s", but the scenario has no fixture of that entity.', $context, $dependency->entity));
        }

        if (!$deferred && $dependency->entity === $definition->entity && $dependency->isWildcard()) {
            throw new PlanException(\sprintf('%s: a fixture cannot reference a random or computed key of its own entity "%s" (the order would be undefined). Use an explicit key, or defer the value with "!deferred".', $context, $dependency->entity));
        }

        if (null === $dependency->key || str_contains($dependency->key, '*')) {
            if (null !== $dependency->key && !$this->anyKeyMatches($fixtures, $dependency->entity, $dependency->key)) {
                throw new PlanException(\sprintf('%s: no "%s" fixture matches "%s".', $context, $dependency->entity, $dependency->key));
            }

            return;
        }

        foreach ($definition->keys->keys() as $key => $current) {
            $target = str_replace('{current}', (string) $current, $dependency->key);
            if (!$fixtures->has($dependency->entity, $target)) {
                throw new PlanException(\sprintf('%s references unknown fixture "%s.%s".', $context, $dependency->entity, $target));
            }
            if (!$deferred && $dependency->entity === $definition->entity && $target === $key) {
                throw new PlanException(\sprintf('%s references itself.', $context));
            }
            if (!str_contains($dependency->key, '{current}')) {
                return;
            }
        }
    }

    private function anyKeyMatches(FixtureSet $fixtures, string $entity, string $pattern): bool
    {
        return array_any(array_keys($fixtures->keys($entity)), static fn (string $key): bool => fnmatch($pattern, $key));
    }

    /**
     * Stable topological sort: among ready entities, declaration order wins.
     *
     * @param list<string>                       $entities
     * @param array<string, array<string, true>> $edges    entity => entities it depends on
     *
     * @return list<string>
     */
    private function sort(array $entities, array $edges): array
    {
        $sorted = [];
        $done = [];
        $remaining = $entities;

        while ([] !== $remaining) {
            $ready = array_find_key($remaining, static fn ($entity): bool => [] === array_diff_key($edges[$entity], $done));
            if (null === $ready) {
                throw new PlanException(\sprintf('Cyclic dependency between entities: %s. Break the cycle by deferring one of the references: "field: !deferred \'@app.entity.key\'".', implode(' -> ', $this->findCycle($remaining, $edges))));
            }

            $sorted[] = $done[$remaining[$ready]] = $remaining[$ready];
            unset($remaining[$ready]);
        }

        return $sorted;
    }

    /**
     * @param array<int, string>                 $remaining
     * @param array<string, array<string, true>> $edges
     *
     * @return list<string>
     */
    private function findCycle(array $remaining, array $edges): array
    {
        $inCycle = array_flip($remaining);
        $path = [];
        $entity = reset($remaining);

        while (false !== $entity && !\in_array($entity, $path, true)) {
            $path[] = $entity;
            $next = array_values(array_filter(array_keys($edges[$entity]), static fn (string $e): bool => isset($inCycle[$e])));
            $entity = $next[0] ?? false;
        }

        if (false === $entity) {
            return array_values($remaining);
        }

        $cycle = \array_slice($path, (int) array_search($entity, $path, true));
        $cycle[] = $entity;

        return $cycle;
    }
}
