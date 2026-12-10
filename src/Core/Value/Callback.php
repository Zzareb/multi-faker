<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * A PHP closure value from a PHP fixture file: fn (ExpressionContext $ctx): mixed.
 *
 * Its dependencies cannot be read from code: declare them with dependsOn() in the fixture builder.
 */
final readonly class Callback implements Value
{
    public function __construct(public \Closure $closure)
    {
    }

    public function dependencies(): array
    {
        return [];
    }
}
