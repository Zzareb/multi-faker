<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * A fixture value needs another fixture to be written first.
 */
final readonly class Dependency
{
    public const string ALL_FIELDS = '*';

    /**
     * @param string      $entity   "app.entity"
     * @param string|null $key      fixture key; may contain "{current}" (range template) or "*" (wildcard);
     *                              null when only known at runtime
     * @param string|null $field    top-level field read; null for the identifier, "*" for any field
     * @param bool        $external the record is looked up in the target (lookup()), not a fixture
     */
    public function __construct(
        public string $entity,
        public ?string $key,
        public ?string $field,
        public bool $external = false,
    ) {
    }

    public function isWildcard(): bool
    {
        return null === $this->key || str_contains($this->key, '*');
    }
}
