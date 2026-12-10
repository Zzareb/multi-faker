<?php

declare(strict_types=1);

namespace App\Handler\Rest\Auth;

/**
 * Provides the authentication headers of REST requests.
 */
interface Authenticator
{
    /**
     * @param string|null $subject user to act as (token exchange); null for the configured identity
     *
     * @return array<string, string>
     */
    public function headers(?string $subject = null): array;

    /**
     * Forgets cached credentials (after a 401).
     */
    public function invalidate(): void;

    /**
     * Hosts contacted for authentication, checked by the environment guard.
     *
     * @return list<string>
     */
    public function hosts(): array;
}
