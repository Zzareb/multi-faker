<?php

declare(strict_types=1);

namespace App\Core\Fixture;

use App\Core\Exception\FixtureException;

/**
 * Every fixture definition of a scenario, grouped by entity in declaration order.
 */
final class FixtureSet
{
    /** @var array<string, list<FixtureDefinition>> */
    private array $definitions = [];

    /** @var array<string, array<string, string>> entity => key => source, built on demand */
    private array $keyIndex = [];

    public function add(FixtureDefinition $definition): void
    {
        $this->definitions[$definition->entity][] = $definition;
        unset($this->keyIndex[$definition->entity]);
    }

    public function merge(self $other): void
    {
        foreach ($other->definitions as $definitions) {
            foreach ($definitions as $definition) {
                $this->add($definition);
            }
        }
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return array_keys($this->definitions);
    }

    /**
     * @return list<FixtureDefinition>
     */
    public function definitions(string $entity): array
    {
        return $this->definitions[$entity] ?? [];
    }

    public function count(?string $entity = null): int
    {
        $count = 0;
        foreach (null === $entity ? $this->definitions : [$this->definitions($entity)] as $definitions) {
            foreach ($definitions as $definition) {
                $count += $definition->keys->count();
            }
        }

        return $count;
    }

    /**
     * @return \Generator<int, FixtureInstance>
     */
    public function instances(string $entity): \Generator
    {
        foreach ($this->definitions($entity) as $definition) {
            yield from $definition->instances();
        }
    }

    public function has(string $entity, string $key): bool
    {
        return isset($this->keys($entity)[$key]);
    }

    /**
     * @return array<string, string> key => source file
     */
    public function keys(string $entity): array
    {
        if (isset($this->keyIndex[$entity])) {
            return $this->keyIndex[$entity];
        }

        $keys = [];
        foreach ($this->definitions($entity) as $definition) {
            foreach ($definition->keys->keys() as $key => $_) {
                if (isset($keys[$key])) {
                    throw new FixtureException(\sprintf('Fixture "%s.%s" is defined twice (%s and %s).', $entity, $key, $keys[$key], $definition->source));
                }
                $keys[$key] = $definition->source;
            }
        }

        return $this->keyIndex[$entity] = $keys;
    }
}
