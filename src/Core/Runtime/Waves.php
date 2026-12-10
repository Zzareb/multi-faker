<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use App\Core\Exception\PlanException;
use App\Core\Fixture\FixtureInstance;
use App\Core\Fixture\FixtureSet;
use App\Core\Plan\EntityPlan;

/**
 * Splits the fixtures of an entity into waves that can each be written in batches:
 * a fixture only references fixtures of the same entity from earlier waves.
 */
final class Waves
{
    /**
     * @return iterable<iterable<FixtureInstance>>
     */
    public static function of(EntityPlan $plan, FixtureSet $fixtures): iterable
    {
        if (!$plan->selfReferencing) {
            return [$fixtures->instances($plan->entity)];
        }

        /** @var array<string, FixtureInstance> $instances */
        $instances = [];
        /** @var array<string, list<string>> $dependencies */
        $dependencies = [];
        foreach ($fixtures->instances($plan->entity) as $instance) {
            $instances[$instance->key] = $instance;
            $dependencies[$instance->key] = [];
            foreach ($instance->definition->dependencies() as $dependency) {
                if ($dependency->entity === $plan->entity && null !== $dependency->key) {
                    $dependencies[$instance->key][] = str_replace('{current}', (string) $instance->current, $dependency->key);
                }
            }
        }

        $levels = [];
        foreach (array_keys($instances) as $key) {
            self::level((string) $key, $dependencies, $levels, [], $plan->entity);
        }

        $waves = [];
        foreach ($levels as $key => $level) {
            $waves[$level][] = $instances[$key];
        }
        ksort($waves);

        return array_values($waves);
    }

    /**
     * @param array<string, list<string>> $dependencies
     * @param array<string, int>          $levels
     * @param array<string, true>         $visiting
     */
    private static function level(string $key, array $dependencies, array &$levels, array $visiting, string $entity): int
    {
        if (isset($levels[$key])) {
            return $levels[$key];
        }
        if (isset($visiting[$key])) {
            throw new PlanException(\sprintf('Cyclic references between "%s" fixtures: %s -> %s.', $entity, implode(' -> ', array_keys($visiting)), $key));
        }

        $visiting[$key] = true;
        $level = 0;
        foreach ($dependencies[$key] ?? [] as $dependency) {
            $level = max($level, self::level($dependency, $dependencies, $levels, $visiting, $entity) + 1);
        }

        return $levels[$key] = $level;
    }

    /**
     * @template T
     *
     * @param iterable<T> $items
     *
     * @return \Generator<int, non-empty-list<T>>
     */
    public static function chunk(iterable $items, int $size): \Generator
    {
        $chunk = [];
        foreach ($items as $item) {
            $chunk[] = $item;
            if (\count($chunk) >= $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ([] !== $chunk) {
            yield $chunk;
        }
    }
}
