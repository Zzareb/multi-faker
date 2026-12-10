<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * A plain value. In strings, "{current}" is replaced by the range value of the fixture.
 */
final readonly class Literal implements Value
{
    public function __construct(public mixed $value)
    {
    }

    public function dependencies(): array
    {
        return [];
    }
}
