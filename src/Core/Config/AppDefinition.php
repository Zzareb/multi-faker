<?php

declare(strict_types=1);

namespace App\Core\Config;

use App\Core\Exception\ConfigurationException;

/**
 * One application of the information system: its connections and entity mappings.
 */
final readonly class AppDefinition
{
    /**
     * @param array<string, ConnectionDefinition> $connections indexed by connection name
     * @param array<string, EntityMapping>        $entities    indexed by entity name
     */
    public function __construct(
        public string $name,
        public ?string $description,
        public array $connections,
        public array $entities,
    ) {
    }

    public function entity(string $name): EntityMapping
    {
        return $this->entities[$name] ?? throw new ConfigurationException(\sprintf('App "%s" has no entity "%s". Known entities: %s.', $this->name, $name, implode(', ', array_keys($this->entities)) ?: 'none'));
    }
}
