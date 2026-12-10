<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use App\Core\Config\WriteMode;

/**
 * What to load, where, and the overrides of scenario settings.
 */
final readonly class RunRequest
{
    /**
     * @param bool|null            $truncate   null keeps the scenario setting
     * @param array<string, mixed> $parameters override scenario parameters
     * @param string|null          $runId      id to record the run under; the web UI chooses it before queueing
     */
    public function __construct(
        public string $scenario,
        public string $environment,
        public ?int $seed = null,
        public ?WriteMode $mode = null,
        public bool $dryRun = false,
        public ?bool $truncate = null,
        public ?int $batchSize = null,
        public array $parameters = [],
        public ?ReferenceStoreType $referenceStore = null,
        public ?string $runId = null,
    ) {
    }
}
