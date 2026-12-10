<?php

declare(strict_types=1);

namespace App\Core\Value;

use Faker\Generator;

/**
 * What expressions and PHP callbacks can use while a fixture is evaluated.
 */
interface ExpressionContext
{
    public function faker(): Generator;

    /**
     * The range value of the fixture ("customer_{1..10}" gives 1 to 10), null outside ranges.
     */
    public function current(): int|string|null;

    /**
     * Another fixture (already written). The key may contain "*" to pick a random matching one.
     */
    public function ref(string $entity, string $key): FixtureView;

    /**
     * An existing record of the target, found by field values: lookup('crm.customer', {email: 'x@y.z'}).
     *
     * @param array<string, mixed> $criteria
     */
    public function lookup(string $entity, array $criteria): FixtureView;

    /**
     * Fields of the fixture evaluated so far (declaration order).
     */
    public function self(): FixtureView;

    /**
     * A UUID derived from the seed and the fixture key: stable across runs, unique per call.
     */
    public function uuid(): string;
}
