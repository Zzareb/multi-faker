<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Command\MakeConnectorCommand;
use App\Core\Config\EnvVarInterpolator;
use App\Core\Config\WorkspaceLoader;
use App\Core\Handler\HandlerRegistry;
use App\Handler\Dbal\DbalHandlerFactory;
use App\Handler\GraphQl\GraphQlHandlerFactory;
use App\Handler\Rest\RestHandlerFactory;
use App\Scaffold\ConnectorScaffolder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;

final class MakeConnectorCommandTest extends TestCase
{
    private const string ENVIRONMENT = <<<'YAML'
        production: false
        allowed_hosts: [localhost]   # every host of the run
        connections:
          crm.db:
            url: '${CRM_DATABASE_URL}'

        YAML;

    private string $directory;

    private HandlerRegistry $handlers;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/multi-faker-make-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/apps', 0o777, true);
        mkdir($this->directory.'/environments');
        file_put_contents($this->directory.'/apps/crm.yaml', "connections:\n  db: { type: dbal }\n");
        file_put_contents($this->directory.'/environments/local.yaml', self::ENVIRONMENT);
        file_put_contents($this->directory.'/environments/ci.yaml', self::ENVIRONMENT);

        $http = new MockHttpClient();
        $this->handlers = new HandlerRegistry([new DbalHandlerFactory(), new RestHandlerFactory($http), new GraphQlHandlerFactory($http)]);
    }

    protected function tearDown(): void
    {
        foreach (['apps', 'environments'] as $directory) {
            array_map(unlink(...), glob($this->directory.'/'.$directory.'/*') ?: []);
            rmdir($this->directory.'/'.$directory);
        }
        rmdir($this->directory);
    }

    /**
     * @return iterable<string, array{array<string, string|bool|list<string>>, string, array<string, string>}>
     */
    public static function connectors(): iterable
    {
        yield 'database' => [['app' => 'billing', 'type' => 'dbal', '--entity' => ['invoice,invoice_line']], 'billing.db', ['BILLING_DB_URL' => 'sqlite:///:memory:']];
        yield 'api key' => [['app' => 'catalog', 'type' => 'rest', '--auth' => 'api_key', '--entity' => ['product']], 'catalog.api', ['CATALOG_API_URL' => 'https://catalog.test', 'CATALOG_API_KEY' => 'key']];
        yield 'client credentials' => [['app' => 'orders', 'type' => 'rest', '--auth' => 'client_credentials', '--connection' => 'backend', '--entity' => ['order']], 'orders.backend', [
            'ORDERS_BACKEND_URL' => 'https://orders.test', 'ORDERS_BACKEND_TOKEN_ENDPOINT' => 'https://sso.test/token', 'ORDERS_BACKEND_CLIENT_ID' => 'id', 'ORDERS_BACKEND_CLIENT_SECRET' => 'secret',
        ]];
        yield 'okta password client behind a gateway' => [[
            'app' => 'orders', 'type' => 'rest', '--auth' => 'password', '--issuer' => true, '--scope' => 'openid', '--client-auth' => 'basic',
            '--header' => ['x-custom-header: custom-value', 'user-agent: multi-faker'], '--entity' => ['order'],
        ], 'orders.api', [
            'ORDERS_API_URL' => 'https://gateway.test/orders', 'ORDERS_API_ISSUER' => 'https://okta.test/oauth2/default', 'ORDERS_API_CLIENT_ID' => 'id', 'ORDERS_API_CLIENT_SECRET' => 'secret', 'ORDERS_API_USERNAME' => 'user', 'ORDERS_API_PASSWORD' => 'password',
        ]];
        yield 'graphql with password' => [['app' => 'shop', 'type' => 'graphql', '--auth' => 'password', '--entity' => ['product']], 'shop.api', [
            'SHOP_API_URL' => 'https://shop.test/graphql', 'SHOP_API_TOKEN_ENDPOINT' => 'https://sso.test/token', 'SHOP_API_CLIENT_ID' => 'id', 'SHOP_API_CLIENT_SECRET' => 'secret', 'SHOP_API_USERNAME' => 'user', 'SHOP_API_PASSWORD' => 'password',
        ]];
    }

    /**
     * @param array<string, string|bool|list<string>> $input
     * @param array<string, string>                   $variables
     */
    #[DataProvider('connectors')]
    public function testTheConnectorIsAcceptedByItsHandler(array $input, string $connectionId, array $variables): void
    {
        $tester = $this->tester();
        $tester->execute($input, ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        foreach (array_keys($variables) as $name) {
            self::assertStringContainsString($name.'=', $tester->getDisplay(), 'the variable is listed for .env.local');
        }

        $variables['CRM_DATABASE_URL'] = 'sqlite:///:memory:';
        $workspace = new WorkspaceLoader($this->directory, $this->handlers, new EnvVarInterpolator(static fn (string $name): ?string => $variables[$name] ?? null));
        self::assertNotSame([], $workspace->app(explode('.', $connectionId)[0])->entities);
        foreach (['local', 'ci'] as $environment) {
            $this->handlers->connect($workspace->connections($workspace->environment($environment))[$connectionId]);
        }
    }

    public function testAsksWhatTheArgumentsDoNotSay(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['catalog', 'rest', '', 'api_key', '', 'product, category', 'ci']);
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString("  product:\n    connection: api\n    endpoint: /product", (string) file_get_contents($this->directory.'/apps/catalog.yaml'));
        self::assertStringContainsString("  category:\n", (string) file_get_contents($this->directory.'/apps/catalog.yaml'));
        self::assertStringContainsString('catalog.api:', (string) file_get_contents($this->directory.'/environments/ci.yaml'));
        self::assertSame(self::ENVIRONMENT, file_get_contents($this->directory.'/environments/local.yaml'), 'only the chosen environment changes');
    }

    public function testTheDefaultEnvironmentsAreAllOfThem(): void
    {
        // phpunit.dist.xml hides warnings raised in vendor/, where the question helper renders the default.
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $tester = $this->tester();
            $tester->setInputs(['catalog', 'rest', '', 'none', '', '', '']);
            $tester->execute([]);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('catalog.api:', (string) file_get_contents($this->directory.'/environments/ci.yaml'));
        self::assertStringContainsString('catalog.api:', (string) file_get_contents($this->directory.'/environments/local.yaml'));
    }

    public function testAsksForTheHeadersAndTheOauth2Options(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['orders', 'rest', '', 'password', 'x-custom-header: custom-value', 'user-agent: multi-faker', '', 'yes', 'openid', 'basic', 'order', 'local']);
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString(<<<'YAML'
              orders.api:
                base_uri: '${ORDERS_API_URL}'
                headers: { x-custom-header: custom-value, user-agent: multi-faker }
                auth:
                  type: password
                  issuer: '${ORDERS_API_ISSUER}'
            YAML, (string) file_get_contents($this->directory.'/environments/local.yaml'));
        self::assertStringContainsString("      scope: openid\n      client_auth: basic\n", (string) file_get_contents($this->directory.'/environments/local.yaml'));
    }

    public function testRejectsAnInvalidHeader(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::INVALID, $tester->execute(['app' => 'orders', 'type' => 'rest', '--header' => ['x-custom-header custom-value']], ['interactive' => false]));
        self::assertStringContainsString('Invalid header "x-custom-header custom-value"', $tester->getDisplay());
    }

    public function testWritesNothingWhenTheAppExistsOrTheEnvironmentIsUnknown(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['app' => 'crm', 'type' => 'dbal'], ['interactive' => false]));
        self::assertStringContainsString('App "crm" already exists', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['app' => 'billing', 'type' => 'dbal', '--target' => ['staging']], ['interactive' => false]));
        self::assertStringContainsString('Unknown environment "staging"', $tester->getDisplay());
        self::assertFileDoesNotExist($this->directory.'/apps/billing.yaml');
        self::assertSame(self::ENVIRONMENT, file_get_contents($this->directory.'/environments/local.yaml'));
    }

    public function testWritesNothingWhenAFileCannotBeWritten(): void
    {
        $ci = (string) file_get_contents($this->directory.'/environments/ci.yaml');
        chmod($this->directory.'/environments/local.yaml', 0o444);
        $tester = $this->tester();

        try {
            self::assertSame(Command::FAILURE, $tester->execute(['app' => 'billing', 'type' => 'dbal'], ['interactive' => false]));
        } finally {
            chmod($this->directory.'/environments/local.yaml', 0o644);
        }
        self::assertStringContainsString('Cannot write environments/local.yaml', $tester->getDisplay(true));
        self::assertFileDoesNotExist($this->directory.'/apps/billing.yaml');
        self::assertSame($ci, file_get_contents($this->directory.'/environments/ci.yaml'));
    }

    public function testShowsTheEntryOfAnEnvironmentItCannotEdit(): void
    {
        file_put_contents($this->directory.'/environments/ci.yaml', "production: false\nallowed_hosts: [localhost]\nconnections: { crm.db: { url: x } }\n");
        $tester = $this->tester();
        $tester->execute(['app' => 'billing', 'type' => 'dbal'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Cannot edit environments/ci.yaml safely', $tester->getDisplay(true));
        self::assertStringContainsString("billing.db:\n    url: '\${BILLING_DB_URL}'", $tester->getDisplay(true));
        self::assertStringContainsString('billing.db:', (string) file_get_contents($this->directory.'/environments/local.yaml'));
    }

    private function tester(): CommandTester
    {
        $application = new Application();
        $application->addCommand(new MakeConnectorCommand(new WorkspaceLoader($this->directory, $this->handlers), $this->handlers, new ConnectorScaffolder()));

        return new CommandTester($application->find('make:connector'));
    }
}
