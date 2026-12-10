<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Asks a worker to load a scenario (runs launched from the web UI).
 */
final readonly class LoadScenario
{
    public function __construct(
        public string $scenario,
        public string $environment,
        public ?int $seed = null,
        public ?string $mode = null,
        public bool $dryRun = false,
        public ?string $runId = null,
    ) {
    }
}
