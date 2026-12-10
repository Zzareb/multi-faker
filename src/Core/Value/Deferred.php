<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * A value set after every entity is written: the field is first written as null, then updated.
 *
 * Breaks cycles (employee.manager_id, A ⇄ B) and allows random references within the same entity:
 *
 *     manager_id: !deferred '@crm.employee.*'
 */
final readonly class Deferred implements Value
{
    public const string TAG = 'deferred';

    public function __construct(public Value $value)
    {
    }

    /**
     * None: deferred values do not constrain the write order.
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * @return list<Dependency>
     */
    public function deferredDependencies(): array
    {
        return $this->value->dependencies();
    }
}
