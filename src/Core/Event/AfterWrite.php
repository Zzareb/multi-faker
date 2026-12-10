<?php

declare(strict_types=1);

namespace App\Core\Event;

use App\Core\Fixture\FixtureInstance;
use App\Core\Plan\EntityPlan;

/**
 * Dispatched after a batch is written, with captured fields merged into the records.
 */
final readonly class AfterWrite
{
    /**
     * @param list<FixtureInstance>      $instances
     * @param list<array<string, mixed>> $records
     */
    public function __construct(
        public EntityPlan $plan,
        public array $instances,
        public array $records,
    ) {
    }
}
