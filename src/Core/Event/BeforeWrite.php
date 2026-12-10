<?php

declare(strict_types=1);

namespace App\Core\Event;

use App\Core\Fixture\FixtureInstance;
use App\Core\Plan\EntityPlan;

/**
 * Dispatched before a batch is written: listeners may change the records (hashing passwords,
 * computing derived columns...). This is the hook point for custom PHP logic.
 */
final class BeforeWrite
{
    /**
     * @param list<FixtureInstance>      $instances
     * @param list<array<string, mixed>> $records   same order as $instances
     */
    public function __construct(
        public readonly EntityPlan $plan,
        public readonly array $instances,
        public array $records,
    ) {
    }
}
