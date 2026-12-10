<?php

declare(strict_types=1);

namespace App\Scaffold;

enum ConnectorType: string
{
    case Dbal = 'dbal';
    case Rest = 'rest';
    case GraphQl = 'graphql';

    public function defaultConnectionName(): string
    {
        return self::Dbal === $this ? 'db' : 'api';
    }

    public function hasAuth(): bool
    {
        return self::Dbal !== $this;
    }
}
