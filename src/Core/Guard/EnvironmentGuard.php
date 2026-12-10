<?php

declare(strict_types=1);

namespace App\Core\Guard;

use App\Core\Config\Environment;
use App\Core\Exception\GuardException;

/**
 * Refuses to run against production or against hosts the environment does not allow.
 */
final class EnvironmentGuard
{
    public function assertEnvironment(Environment $environment): void
    {
        if ($environment->production) {
            throw new GuardException(\sprintf('Environment "%s" is marked "production: true": multi-faker never writes to production.', $environment->name));
        }
    }

    /**
     * @param list<string> $hosts
     */
    public function assertHosts(Environment $environment, string $connectionId, array $hosts): void
    {
        foreach ($hosts as $host) {
            if (!$this->isAllowed($environment, $host)) {
                throw new GuardException(\sprintf('Connection "%s" targets host "%s", which environment "%s" does not allow (allowed_hosts: %s).', $connectionId, $host, $environment->name, implode(', ', $environment->allowedHosts)));
            }
        }
    }

    public function assertTruncate(Environment $environment): void
    {
        if (!$environment->allowTruncate) {
            throw new GuardException(\sprintf('Environment "%s" does not allow truncation (set "allow_truncate: true").', $environment->name));
        }
    }

    public function isAllowed(Environment $environment, string $host): bool
    {
        return array_any($environment->allowedHosts, static fn (string $pattern): bool => fnmatch(strtolower($pattern), strtolower($host)));
    }
}
