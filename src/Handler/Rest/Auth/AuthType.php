<?php

declare(strict_types=1);

namespace App\Handler\Rest\Auth;

/**
 * The "auth" types of a rest or graphql connection.
 */
enum AuthType: string
{
    case None = 'none';
    case Bearer = 'bearer';
    case ApiKey = 'api_key';
    case ClientCredentials = 'client_credentials';
    case Password = 'password';
    case TokenExchange = 'token_exchange';

    public function usesTokenEndpoint(): bool
    {
        return \in_array($this, [self::ClientCredentials, self::Password, self::TokenExchange], true);
    }
}
