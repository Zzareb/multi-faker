<?php

declare(strict_types=1);

namespace App\Core\Event;

use App\Core\Runtime\PreparedRun;

final readonly class RunStarted
{
    public function __construct(public PreparedRun $run, public string $runId = '', public bool $resumed = false)
    {
    }
}
