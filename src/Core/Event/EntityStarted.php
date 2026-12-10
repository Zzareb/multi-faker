<?php

declare(strict_types=1);

namespace App\Core\Event;

use App\Core\Config\WriteMode;
use App\Core\Plan\EntityPlan;

final readonly class EntityStarted
{
    public function __construct(public EntityPlan $plan, public WriteMode $mode)
    {
    }
}
