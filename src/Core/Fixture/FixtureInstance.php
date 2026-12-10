<?php

declare(strict_types=1);

namespace App\Core\Fixture;

/**
 * One concrete fixture ("crm.customer.customer_42"), created lazily from its definition.
 */
final readonly class FixtureInstance
{
    public function __construct(
        public FixtureDefinition $definition,
        public string $key,
        public int|string|null $current,
    ) {
    }

    public function entity(): string
    {
        return $this->definition->entity;
    }

    public function id(): string
    {
        return $this->definition->entity.'.'.$this->key;
    }
}
