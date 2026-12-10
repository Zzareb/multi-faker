<?php

declare(strict_types=1);

namespace App\Tests\Unit\Scaffold;

use App\Handler\Rest\Auth\AuthType;
use App\Scaffold\Connector;
use App\Scaffold\ConnectorScaffolder;
use App\Scaffold\ConnectorType;
use PHPUnit\Framework\TestCase;

final class ConnectorScaffolderTest extends TestCase
{
    public function testAddsTheConnectionAfterTheLastOneAndKeepsCommentsAndAnchors(): void
    {
        $yaml = <<<'YAML'
            # Shared QA environment.
            production: false
            allowed_hosts: ['*.qa.internal']

            connections:
              crm.db:
                url: '${CRM_DATABASE_URL}'   # PostgreSQL
              crm.sso: &sso
                base_uri: https://sso.qa.internal
                # auth comes later
              iam.keycloak: *sso

            # Truncation is forbidden here.
            allow_truncate: false

            YAML;

        $new = new ConnectorScaffolder()->addToEnvironment($yaml, new Connector('catalog', 'api', ConnectorType::Rest, AuthType::ApiKey));

        self::assertSame(<<<'YAML'
            # Shared QA environment.
            production: false
            allowed_hosts: ['*.qa.internal']

            connections:
              crm.db:
                url: '${CRM_DATABASE_URL}'   # PostgreSQL
              crm.sso: &sso
                base_uri: https://sso.qa.internal
                # auth comes later
              iam.keycloak: *sso
              catalog.api:
                base_uri: '${CATALOG_API_URL}'
                auth: { type: api_key, header: X-Api-Key, key: '${CATALOG_API_KEY}' }

            # Truncation is forbidden here.
            allow_truncate: false

            YAML, $new);
    }

    public function testUsesTheIndentationOfTheFile(): void
    {
        $yaml = "production: false\nconnections:\n    crm.db:\n        url: x\n";

        $new = new ConnectorScaffolder()->addToEnvironment($yaml, new Connector('orders', 'api', ConnectorType::Rest, AuthType::ClientCredentials));

        self::assertSame(<<<'YAML'
            production: false
            connections:
                crm.db:
                    url: x
                orders.api:
                    base_uri: '${ORDERS_API_URL}'
                    auth:
                        type: client_credentials
                        token_endpoint: '${ORDERS_API_TOKEN_ENDPOINT}'   # or issuer: <url>, to use OIDC discovery
                        client_id: '${ORDERS_API_CLIENT_ID}'
                        client_secret: '${ORDERS_API_CLIENT_SECRET}'

            YAML, $new);
    }

    public function testAnOidcPasswordClientWithDiscoveryScopeBasicAuthAndHeaders(): void
    {
        $connector = new Connector('orders', 'api', ConnectorType::Rest, AuthType::Password,
            headers: ['x-custom-header' => 'custom-value', 'user-agent' => 'multi-faker'], issuer: true, scope: 'openid', clientAuth: 'basic');

        self::assertSame(<<<'YAML'
              orders.api:
                base_uri: '${ORDERS_API_URL}'
                headers: { x-custom-header: custom-value, user-agent: multi-faker }
                auth:
                  type: password
                  issuer: '${ORDERS_API_ISSUER}'
                  client_id: '${ORDERS_API_CLIENT_ID}'
                  client_secret: '${ORDERS_API_CLIENT_SECRET}'
                  username: '${ORDERS_API_USERNAME}'
                  password: '${ORDERS_API_PASSWORD}'
                  scope: openid
                  client_auth: basic

            YAML, new ConnectorScaffolder()->environmentEntry($connector));
        self::assertSame(
            ['ORDERS_API_URL', 'ORDERS_API_ISSUER', 'ORDERS_API_CLIENT_ID', 'ORDERS_API_CLIENT_SECRET', 'ORDERS_API_USERNAME', 'ORDERS_API_PASSWORD'],
            array_keys(new ConnectorScaffolder()->variables($connector)),
        );
    }

    public function testRejectsOidcOptionsWithoutOidc(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('need an OAuth2 authentication');

        new Connector('catalog', 'api', ConnectorType::Rest, AuthType::ApiKey, scope: 'read');
    }

    public function testFillsAnEmptyMapOrAddsIt(): void
    {
        $scaffolder = new ConnectorScaffolder();
        $connector = new Connector('crm', 'db', ConnectorType::Dbal);

        self::assertSame(
            "production: false\nconnections: # set below\n  crm.db:\n    url: '\${CRM_DB_URL}'\n",
            $scaffolder->addToEnvironment("production: false\nconnections: {} # set below\n", $connector),
        );
        self::assertSame(
            "production: false\n\nconnections:\n  crm.db:\n    url: '\${CRM_DB_URL}'\n",
            $scaffolder->addToEnvironment("production: false\n", $connector),
        );
    }

    public function testDoesNotRewriteAnInlineMap(): void
    {
        self::assertNull(new ConnectorScaffolder()->addToEnvironment(
            "production: false\nconnections: { crm.db: { url: x } }\n",
            new Connector('billing', 'db', ConnectorType::Dbal),
        ));
    }

    public function testRejectsInvalidNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Invalid entity name "order-line"');

        new Connector('orders', 'api', ConnectorType::Rest, entities: ['order', 'order-line']);
    }

    public function testRejectsAuthOnADatabase(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('A dbal connection has no authentication');

        new Connector('crm', 'db', ConnectorType::Dbal, AuthType::Bearer);
    }
}
