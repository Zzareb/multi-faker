<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * A string mixing text and expressions: "Dear <firstName()> <lastName()>".
 */
final readonly class Interpolation implements Value
{
    /**
     * @param list<string|Expression> $parts
     */
    public function __construct(public array $parts)
    {
    }

    public function dependencies(): array
    {
        $dependencies = [];
        foreach ($this->parts as $part) {
            if ($part instanceof Expression) {
                $dependencies = [...$dependencies, ...$part->dependencies];
            }
        }

        return $dependencies;
    }
}
