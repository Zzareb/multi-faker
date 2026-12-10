<?php

declare(strict_types=1);

namespace App\Core\Event;

use App\Core\Plan\EntityPlan;

final readonly class EntityCompleted
{
    /**
     * @param bool $restored taken from the ledger of the resumed run, not written again
     */
    public function __construct(public EntityPlan $plan, public int $written, public float $seconds, public bool $restored = false)
    {
    }
}
