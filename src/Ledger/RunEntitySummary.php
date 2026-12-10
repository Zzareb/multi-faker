<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Core\Ledger\EntityStatus;

final readonly class RunEntitySummary
{
    public function __construct(
        public string $entity,
        public int $fixtures,
        public EntityStatus $status,
        public ?string $mode,
        public int $written,
    ) {
    }
}
