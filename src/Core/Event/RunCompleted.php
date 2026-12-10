<?php

declare(strict_types=1);

namespace App\Core\Event;

use App\Core\Runtime\RunReport;

final readonly class RunCompleted
{
    public function __construct(public RunReport $report)
    {
    }
}
