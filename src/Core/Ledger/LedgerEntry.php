<?php

declare(strict_types=1);

namespace App\Core\Ledger;

/**
 * A fixture written by a run.
 */
final readonly class LedgerEntry
{
    /**
     * @param array<string, mixed> $record  every field, captured ones included
     * @param bool                 $existed found in the target (upsert / skip_existing): never torn down
     */
    public function __construct(
        public array $record,
        public bool $existed,
    ) {
    }
}
