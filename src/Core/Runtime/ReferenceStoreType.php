<?php

declare(strict_types=1);

namespace App\Core\Runtime;

/**
 * Where a run keeps the fields of written fixtures that references need.
 */
enum ReferenceStoreType: string
{
    /** PHP arrays: fastest, about 0.5 KB per referenced fixture. */
    case Memory = 'memory';

    /** Temporary SQLite file: constant memory, for millions of fixtures. */
    case Sqlite = 'sqlite';

    public function create(): ReferenceStore
    {
        return match ($this) {
            self::Memory => new InMemoryReferenceStore(),
            self::Sqlite => new SqliteReferenceStore(),
        };
    }
}
