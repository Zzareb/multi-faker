<?php

declare(strict_types=1);

namespace App\Core\Config;

use App\Core\Runtime\ReferenceStoreType;

/**
 * A named dataset: which fixture files to load, with which seed and write mode.
 */
final readonly class Scenario
{
    /**
     * @param list<string>         $fixtures   glob patterns relative to the workspace root
     * @param list<string>|bool    $truncate   true for every loaded entity, or a list of entity ids
     * @param array<string, mixed> $parameters values of "%name%" placeholders in fixture files
     */
    public function __construct(
        public string $name,
        public ?string $description,
        public int $seed,
        public string $locale,
        public array $fixtures,
        public WriteMode $mode,
        public int $batchSize,
        public array|bool $truncate,
        public ReferenceStoreType $referenceStore = ReferenceStoreType::Memory,
        public array $parameters = [],
    ) {
    }
}
