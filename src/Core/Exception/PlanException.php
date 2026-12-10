<?php

declare(strict_types=1);

namespace App\Core\Exception;

/**
 * The load plan cannot be built (unknown entity, cyclic dependency...).
 */
class PlanException extends MultiFakerException
{
}
