<?php

declare(strict_types=1);

namespace App\Core\Config;

/**
 * A named connection of an app ("crm.db"), handled by one handler type ("dbal", "rest").
 *
 * Options come from the app file (structure) merged with the environment file (where/credentials).
 */
final readonly class ConnectionDefinition
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public string $app,
        public string $name,
        public string $type,
        public array $options = [],
    ) {
    }

    public function id(): string
    {
        return $this->app.'.'.$this->name;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): self
    {
        return new self($this->app, $this->name, $this->type, self::merge($this->options, $options));
    }

    /**
     * Recursive merge where maps are merged and lists or scalars are replaced.
     *
     * @template K of array-key
     *
     * @param array<K, mixed> $base
     * @param array<K, mixed> $override
     *
     * @return array<K, mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            $current = $base[$key] ?? null;
            $base[$key] = \is_array($value) && \is_array($current) && !array_is_list($value) ? self::merge($current, $value) : $value;
        }

        return $base;
    }
}
