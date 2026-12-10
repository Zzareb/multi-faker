<?php

declare(strict_types=1);

namespace App\Core\Config;

/**
 * Describes how fixtures of one entity ("crm.customer") are written to their target(s).
 */
final readonly class EntityMapping
{
    /**
     * @param string                      $identifier field holding the entity identity, what "@app.entity.key" resolves to
     * @param list<string>                $naturalKey fields identifying an existing record (upsert / skip_existing)
     * @param non-empty-list<StepMapping> $steps
     */
    public function __construct(
        public string $app,
        public string $name,
        public string $identifier,
        public array $naturalKey,
        public ?WriteMode $mode,
        public array $steps,
    ) {
    }

    public function id(): string
    {
        return $this->app.'.'.$this->name;
    }
}
