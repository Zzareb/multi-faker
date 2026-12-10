<?php

declare(strict_types=1);

namespace App\Core\Runtime;

/**
 * Outcome of a run.
 */
final readonly class RunReport
{
    /**
     * @param array<string, int> $written  fixtures written per entity, in write order
     * @param array<string, int> $restored fixtures taken from the ledger of a resumed run, per entity
     * @param array<string, int> $deferred fixtures whose deferred fields were updated, per entity
     * @param array<string, int> $existing fixtures found in the target instead of created (upsert, skip_existing)
     */
    public function __construct(
        public string $scenario,
        public string $environment,
        public int $seed,
        public bool $dryRun,
        public array $written,
        public float $seconds,
        public ?string $runId = null,
        public array $restored = [],
        public array $deferred = [],
        public array $existing = [],
    ) {
    }

    public function total(): int
    {
        return array_sum($this->written);
    }
}
