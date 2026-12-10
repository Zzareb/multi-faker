<?php

declare(strict_types=1);

namespace App\Core\Config;

/**
 * A target environment (local, ci, staging...): where each connection points and safety settings.
 */
final readonly class Environment
{
    /**
     * @param list<string>                        $allowedHosts host patterns (fnmatch) every target must match
     * @param array<string, array<string, mixed>> $connections  options per connection id ("crm.db")
     */
    public function __construct(
        public string $name,
        public bool $production,
        public array $allowedHosts,
        public bool $allowTruncate,
        public array $connections,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function connectionOptions(string $connectionId): array
    {
        return $this->connections[$connectionId] ?? [];
    }
}
