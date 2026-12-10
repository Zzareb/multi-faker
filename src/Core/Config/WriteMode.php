<?php

declare(strict_types=1);

namespace App\Core\Config;

/**
 * How a handler writes a fixture whose natural key may already exist in the target.
 */
enum WriteMode: string
{
    /** Always create; duplicates are the target's problem (fastest). */
    case Insert = 'insert';

    /** Look up by natural key: update when found, create otherwise. */
    case Upsert = 'upsert';

    /** Look up by natural key: keep (and capture) when found, create otherwise. Makes re-runs resume. */
    case SkipExisting = 'skip_existing';

    public function needsNaturalKey(): bool
    {
        return self::Insert !== $this;
    }
}
