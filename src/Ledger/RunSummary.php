<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Core\Ledger\RunStatus;

/**
 * A run as shown in the history.
 */
final readonly class RunSummary
{
    /**
     * @param list<RunEntitySummary> $entities
     */
    public function __construct(
        public string $id,
        public string $scenario,
        public string $environment,
        public int $seed,
        public RunStatus $status,
        public int $total,
        public ?string $error,
        public \DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $finishedAt,
        public array $entities = [],
    ) {
    }

    public function canResume(): bool
    {
        return RunStatus::Failed === $this->status || RunStatus::Running === $this->status;
    }

    public function canTearDown(): bool
    {
        return RunStatus::TornDown !== $this->status;
    }
}
