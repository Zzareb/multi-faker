<?php

declare(strict_types=1);

namespace App\Core\Fixture;

use App\Core\Value\Deferred;
use App\Core\Value\Dependency;
use App\Core\Value\Value;

/**
 * One fixture entry of a file, possibly a range producing many fixtures.
 */
final readonly class FixtureDefinition
{
    /**
     * @param string               $entity    "app.entity"
     * @param array<string, Value> $fields    compiled values, in declaration order
     * @param list<string>         $dependsOn entities to write first, declared explicitly (PHP callbacks)
     */
    public function __construct(
        public string $entity,
        public KeyRange $keys,
        public array $fields,
        public array $dependsOn,
        public string $source,
    ) {
    }

    /**
     * @return list<Dependency>
     */
    public function dependencies(): array
    {
        $dependencies = [];
        foreach ($this->fields as $value) {
            $dependencies = [...$dependencies, ...$value->dependencies()];
        }
        foreach ($this->dependsOn as $entity) {
            $dependencies[] = new Dependency($entity, null, Dependency::ALL_FIELDS);
        }

        return $dependencies;
    }

    /**
     * @return list<Dependency>
     */
    public function deferredDependencies(): array
    {
        $dependencies = [];
        foreach ($this->deferredFields() as $value) {
            $dependencies = [...$dependencies, ...$value->deferredDependencies()];
        }

        return $dependencies;
    }

    /**
     * @return array<string, Deferred>
     */
    public function deferredFields(): array
    {
        return array_filter($this->fields, static fn (Value $value): bool => $value instanceof Deferred);
    }

    /**
     * @return list<string>
     */
    public function fieldNames(): array
    {
        return array_keys($this->fields);
    }

    /**
     * @return \Generator<int, FixtureInstance>
     */
    public function instances(): \Generator
    {
        foreach ($this->keys->keys() as $key => $current) {
            yield new FixtureInstance($this, $key, $current);
        }
    }
}
