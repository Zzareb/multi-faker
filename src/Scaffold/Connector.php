<?php

declare(strict_types=1);

namespace App\Scaffold;

use App\Core\Config\WorkspaceLoader;
use App\Handler\Rest\Auth\AuthType;

/**
 * An app with one connection, as make:connector creates it.
 */
final readonly class Connector
{
    /**
     * @param list<string>          $entities
     * @param array<string, string> $headers    sent with every request of a rest or graphql connection
     * @param bool                  $issuer     find the token endpoint with the OIDC discovery of an issuer
     * @param string                $clientAuth how the client authenticates to the token endpoint: post or basic
     */
    public function __construct(
        public string $app,
        public string $connection,
        public ConnectorType $type,
        public AuthType $auth = AuthType::None,
        public array $entities = [],
        public ?string $description = null,
        public array $headers = [],
        public bool $issuer = false,
        public ?string $scope = null,
        public string $clientAuth = 'post',
    ) {
        foreach (['app' => [$app], 'connection' => [$connection], 'entity' => $entities] as $kind => $names) {
            foreach ($names as $name) {
                if (1 !== preg_match(WorkspaceLoader::NAME_PATTERN, $name)) {
                    throw new \InvalidArgumentException(\sprintf('Invalid %s name "%s": use letters, digits and "_", starting with a letter.', $kind, $name));
                }
            }
        }
        if (!$type->hasAuth() && AuthType::None !== $auth) {
            throw new \InvalidArgumentException(\sprintf('A %s connection has no authentication: remove the auth option.', $type->value));
        }
        if (!$type->hasAuth() && [] !== $headers) {
            throw new \InvalidArgumentException(\sprintf('A %s connection sends no HTTP headers: remove the header option.', $type->value));
        }
        if (!\in_array($clientAuth, ['post', 'basic'], true)) {
            throw new \InvalidArgumentException(\sprintf('Invalid client auth "%s": use post or basic.', $clientAuth));
        }
        if (!$auth->usesTokenEndpoint() && ($issuer || null !== $scope || 'post' !== $clientAuth)) {
            throw new \InvalidArgumentException('The issuer, scope and client auth options need an OAuth2 authentication: client_credentials, password or token_exchange.');
        }
    }

    /** "<app>.<connection>", as environments name the connection. */
    public function id(): string
    {
        return $this->app.'.'.$this->connection;
    }

    /** Prefix of the environment variables of the connection, e.g. CRM_DB. */
    public function variablePrefix(): string
    {
        return strtoupper($this->app.'_'.$this->connection);
    }
}
