<?php

declare(strict_types=1);

namespace App\Core\Event;

use App\Core\Plan\EntityPlan;

/**
 * Dispatched once the "!deferred" fields of an entity are updated.
 */
final readonly class DeferredWritten
{
    public function __construct(public EntityPlan $plan, public int $updated)
    {
    }
}
