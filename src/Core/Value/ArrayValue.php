<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * A list or map of values (JSON columns, nested API payloads).
 */
final readonly class ArrayValue implements Value
{
    /**
     * @param array<array-key, Value> $items
     */
    public function __construct(public array $items)
    {
    }

    public function dependencies(): array
    {
        $dependencies = [];
        foreach ($this->items as $item) {
            $dependencies = [...$dependencies, ...$item->dependencies()];
        }

        return $dependencies;
    }
}
