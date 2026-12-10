<?php

declare(strict_types=1);

namespace App\Core\Fixture;

/**
 * Adds fixtures of one entity; see FixtureBuilder.
 */
final class EntityFixtureBuilder
{
    /** @var list<string> */
    private array $dependsOn = [];

    public function __construct(
        private readonly string $entity,
        private readonly FixtureBuilder $builder,
    ) {
    }

    /**
     * Entities that closures of the next added fixtures read with $ctx->ref().
     */
    public function dependsOn(string ...$entities): self
    {
        $this->dependsOn = array_values(array_unique([...$this->dependsOn, ...$entities]));

        return $this;
    }

    /**
     * @param string               $key     "alice", "customer_{1..100}", "user_{alice, bob}"
     * @param array<string, mixed> $fields
     * @param list<string>         $extends templates whose fields come first
     */
    public function add(string $key, array $fields, array $extends = []): self
    {
        $this->builder->define($this->entity, $key, $fields, $this->dependsOn, $extends);

        return $this;
    }

    /**
     * A template: not loaded, only inherited by fixtures (and templates) listing it in "extends".
     *
     * @param array<string, mixed> $fields
     * @param list<string>         $extends
     */
    public function template(string $name, array $fields, array $extends = []): self
    {
        $this->builder->define($this->entity, $name, $fields, $this->dependsOn, $extends, template: true);

        return $this;
    }
}
