<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use App\Core\Config\ConnectionDefinition;
use App\Core\Config\EntityMapping;
use App\Core\Config\Environment;
use App\Core\Config\Scenario;
use App\Core\Config\WriteMode;
use App\Core\Exception\ConfigurationException;
use App\Core\Plan\LoadPlan;

/**
 * A validated run: scenario, environment, plan and effective settings. Nothing is written yet.
 */
final readonly class PreparedRun
{
    /**
     * @param array<string, ConnectionDefinition> $connections connections used by the plan
     * @param list<string>                        $truncate    entities to empty before loading
     */
    public function __construct(
        public RunRequest $request,
        public Scenario $scenario,
        public Environment $environment,
        public LoadPlan $plan,
        public array $connections,
        public int $seed,
        public int $batchSize,
        public array $truncate,
    ) {
    }

    public function mode(EntityMapping $mapping): WriteMode
    {
        $mode = $this->request->mode ?? $mapping->mode ?? $this->scenario->mode;
        if ($mode->needsNaturalKey() && [] === $mapping->naturalKey) {
            if (!$this->request->mode instanceof WriteMode && !$mapping->mode instanceof WriteMode) {
                return WriteMode::Insert;
            }

            throw new ConfigurationException(\sprintf('Entity "%s" cannot be written in "%s" mode: it has no "natural_key".', $mapping->id(), $mode->value));
        }

        return $mode;
    }
}
