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
     * @return iterable<string, array{list<string>, string, array<string, string>}>
     */
    public static function connectors(): iterable
    {
        yield 'database' => [['billing', 'dbal', '--entity=invoice,invoice_line'], 'billing.db', ['BILLING_DB_URL' => 'sqlite:///:memory:']];
        yield 'api key' => [['catalog', 'rest', '--auth=api_key', '--entity=product'], 'catalog.api', ['CATALOG_API_URL' => 'https://catalog.test', 'CATALOG_API_KEY' => 'key']];
        yield 'client credentials' => [['orders', 'rest', '--auth=client_credentials', '--connection=backend', '--entity=order'], 'orders.backend', [
            'ORDERS_BACKEND_URL' => 'https://orders.test', 'ORDERS_BACKEND_TOKEN_ENDPOINT' => 'https://sso.test/token', 'ORDERS_BACKEND_CLIENT_ID' => 'id', 'ORDERS_BACKEND_CLIENT_SECRET' => 'secret',
        ]];
        yield 'graphql with password' => [['shop', 'graphql', '--auth=password', '--entity=product'], 'shop.api', [
            'SHOP_API_URL' => 'https://shop.test/graphql', 'SHOP_API_TOKEN_ENDPOINT' => 'https://sso.test/token', 'SHOP_API_CLIENT_ID' => 'id', 'SHOP_API_CLIENT_SECRET' => 'secret', 'SHOP_API_USERNAME' => 'user', 'SHOP_API_PASSWORD' => 'password',
        ]];
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $variables
     */
    #[DataProvider('connectors')]
    public function testTheConnectorIsAcceptedByItsHandler(array $arguments, string $connectionId, array $variables): void
    {
        $tester = $this->tester();
        $tester->execute(['app' => $arguments[0], 'type' => $arguments[1], ...$this->options(\array_slice($arguments, 2))], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        foreach ($variables as $name => $value) {
            self::assertStringContainsString($name.'=', $tester->getDisplay(), 'the variable is listed for .env.local');
        }

        $variables['CRM_DATABASE_URL'] = 'sqlite:///:memory:';
        $workspace = new WorkspaceLoader($this->directory, $this->handlers, new EnvVarInterpolator(static fn (string $name): ?string => $variables[$name] ?? null));
        self::assertNotSame([], $workspace->app($arguments[0])->entities);
        foreach (['local', 'ci'] as $environment) {
            $this->handlers->connect($workspace->connections($workspace->environment($environment))[$connectionId]);
        }
    }

    public function testAsksWhatTheArgumentsDoNotSay(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['catalog', 'rest', '', 'api_key', 'product, category', 'ci']);
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString("  product:\n    connection: api\n    endpoint: /product", (string) file_get_contents($this->directory.'/apps/catalog.yaml'));
        self::assertStringContainsString("  category:\n", (string) file_get_contents($this->directory.'/apps/catalog.yaml'));
        self::assertStringContainsString('catalog.api:', (string) file_get_contents($this->directory.'/environments/ci.yaml'));
        self::assertSame(self::ENVIRONMENT, file_get_contents($this->directory.'/environments/local.yaml'), 'only the chosen environment changes');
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

    /**
     * @param list<string> $options "--name=value"
     *
     * @return array<string, string|list<string>>
     */
    private function options(array $options): array
    {
        $input = [];
        foreach ($options as $option) {
            [$name, $value] = explode('=', $option, 2);
            $input[$name] = '--entity' === $name ? [$value] : $value;
        }

        return $input;
    }
}
