<?php

declare(strict_types=1);

namespace App\Core\Ledger;

enum EntityStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
}
