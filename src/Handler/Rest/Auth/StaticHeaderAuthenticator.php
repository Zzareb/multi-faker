<?php

declare(strict_types=1);

namespace App\Handler\Rest\Auth;

/**
 * Fixed headers: "none", "bearer" (Authorization: Bearer <token>) and "api_key" (<header>: <key>).
 */
final readonly class StaticHeaderAuthenticator implements Authenticator
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(private array $headers = [])
    {
    }

    public function headers(?string $subject = null): array
    {
        return $this->headers;
    }

    public function invalidate(): void
    {
    }

    public function hosts(): array
    {
        return [];
    }
}
