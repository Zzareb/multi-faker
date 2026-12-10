<?php

declare(strict_types=1);

namespace App\Core\Ledger;

enum RunStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case TornDown = 'torn_down';
}
