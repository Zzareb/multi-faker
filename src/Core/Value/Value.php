<?php

declare(strict_types=1);

namespace App\Core\Value;

/**
 * A compiled fixture field value.
 */
interface Value
{
    /**
     * @return list<Dependency>
     */
    public function dependencies(): array;
}
