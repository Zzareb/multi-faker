<?php

declare(strict_types=1);

namespace App\Core\Handler;

/**
 * One fixture handed to a handler step.
 */
final readonly class WriteItem
{
    /**
     * @param string               $fixtureId "app.entity.key", for error messages
     * @param array<string, mixed> $payload   fields this step must write
     * @param array<string, mixed> $record    every field known so far (for endpoint placeholders, impersonation...)
     */
    public function __construct(
        public string $fixtureId,
        public array $payload,
        public array $record,
    ) {
    }
}
