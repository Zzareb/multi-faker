<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Config\EnvVarInterpolator;
use App\Core\Config\WorkspaceLoader;
use App\Core\Config\WriteMode;
use App\Core\Event\BeforeWrite;
use App\Core\Exception\GuardException;
use App\Core\Exception\HandlerException;
use App\Core\Exception\MultiFakerException;
use App\Core\Fixture\FixtureLoader;
use App\Core\Guard\EnvironmentGuard;
use App\Core\Handler\HandlerRegistry;
use App\Core\Ledger\EntityStatus;
use App\Core\Ledger\NullRunLedger;
use App\Core\Ledger\RunLedger;
use App\Core\Ledger\RunStatus;
use App\Core\Plan\Planner;
use App\Core\Runtime\Runner;
use App\Core\Runtime\RunRequest;
use App\Core\Runtime\Teardown;
use App\Core\Value\FixtureExpressionLanguage;
use App\Core\Value\ValueCompiler;
use App\Handler\Dbal\DbalHandlerFactory;
use App\Handler\Rest\RestHandlerFactory;
use App\Ledger\DbalRunLedger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Loads tests/Fixtures/workspace into two SQLite databases (crm, billing) and a fake identity API.
 */
final class RunnerTest extends TestCase
{
    private string $directory;

    private Connection $crm;

    private Connection $billing;

    /** @var array<string, string> username => id, the fake identity provider's users */
    private array $users = [];

    private int $posts = 0;

    private int $httpCalls = 0;

    private ?Connection $ledgerConnection = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/multi-faker-test-'.bin2hex(random_bytes(4));
        mkdir($this->directory);

        $this->crm = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->directory.'/crm.sqlite']);
        $this->crm->executeStatement('CREATE TABLE category (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, parent_id INTEGER REFERENCES category(id))');
        $this->crm->executeStatement('CREATE TABLE customer (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE, company TEXT, category_id INTEGER, portal_user_id TEXT)');
        $this->crm->executeStatement('CREATE TABLE agent (id INTEGER PRIMARY KEY AUTOINCREMENT, sso_id TEXT, email TEXT UNIQUE)');

        $this->billing = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->directory.'/billing.sqlite']);
        $this->billing->executeStatement('CREATE TABLE account (id INTEGER PRIMARY KEY AUTOINCREMENT, number TEXT UNIQUE, crm_customer_id INTEGER, email TEXT)');
        $this->billing->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY AUTOINCREMENT, number TEXT UNIQUE, account_id INTEGER, agent_sso_id TEXT)');
    }

    private function createFeatureTables(bool $withNotes = true): void
    {
        $this->crm->executeStatement('CREATE TABLE employee (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE, manager_id INTEGER, customer_id INTEGER, company TEXT)');
        $this->crm->insert('customer', ['email' => 'existing@acme.test', 'company' => 'Acme']);
        if ($withNotes) {
            $this->billing->executeStatement('CREATE TABLE note (id INTEGER PRIMARY KEY AUTOINCREMENT, ref TEXT UNIQUE, employee_email TEXT)');
        }
    }

    protected function tearDown(): void
    {
        $this->crm->close();
        $this->billing->close();
        $this->ledgerConnection?->close();
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    public function testLoadsEveryAppWithCrossReferences(): void
    {
        $report = $this->runner()->run(new RunRequest('main', 'test'));

        self::assertSame(['iam.user' => 3, 'crm.category' => 3, 'crm.customer' => 10, 'crm.agent' => 2, 'billing.account' => 10, 'billing.invoice' => 5], $report->written);
        self::assertCount(5, $this->users, 'portal users and agents were created in the identity provider');

        // Self-referencing tree written root first.
        self::assertSame(
            [['code' => 'ROOT', 'parent' => null], ['code' => 'MID', 'parent' => 'ROOT'], ['code' => 'LEAF', 'parent' => 'MID']],
            $this->crm->fetchAllAssociative('SELECT c.code, p.code AS parent FROM category c LEFT JOIN category p ON p.id = c.parent_id ORDER BY c.id'),
        );

        // Customers point to identity provider ids captured from the Location header.
        foreach ($this->crm->fetchFirstColumn('SELECT portal_user_id FROM customer') as $portalUserId) {
            self::assertContains($portalUserId, \array_slice(array_values($this->users), 0, 3));
        }

        // Billing (another database) references CRM ids and copies a CRM field.
        $customers = $this->crm->fetchAllKeyValue('SELECT id, email FROM customer');
        foreach ($this->billing->fetchAllAssociative('SELECT number, crm_customer_id, email FROM account') as $account) {
            $customerId = $account['crm_customer_id'];
            self::assertIsInt($customerId);
            self::assertSame($customers[$customerId], $account['email']);
            self::assertSame('ACC-'.$customerId, $account['number']);
        }

        // Two-step entity: identity provider id captured by step 1, written by step 2.
        self::assertSame($this->users['agent1'], $this->crm->fetchOne("SELECT sso_id FROM agent WHERE email = 'agent1@x.test'"));
        self::assertSame([$this->users['agent1']], $this->billing->fetchFirstColumn('SELECT DISTINCT agent_sso_id FROM invoice'));
    }

    public function testRerunWithSkipExistingResumesWithoutDuplicates(): void
    {
        $this->runner()->run(new RunRequest('main', 'test'));
        $customers = $this->crm->fetchAllAssociative('SELECT * FROM customer ORDER BY id');
        $posts = $this->posts;

        $report = $this->runner()->run(new RunRequest('main', 'test', mode: WriteMode::SkipExisting, truncate: false));

        self::assertSame($report->written, $report->existing, 'every fixture was found, none created');
        self::assertSame($customers, $this->crm->fetchAllAssociative('SELECT * FROM customer ORDER BY id'));
        self::assertEquals(10, $this->billing->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame($posts, $this->posts, 'existing users are looked up, not created again');
    }

    public function testSameSeedProducesSameData(): void
    {
        $this->runner()->run(new RunRequest('main', 'test'));
        $first = $this->crm->fetchAllAssociative('SELECT email, company FROM customer ORDER BY id');

        $this->runner()->run(new RunRequest('main', 'test'));
        self::assertSame($first, $this->crm->fetchAllAssociative('SELECT email, company FROM customer ORDER BY id'));

        $this->runner()->run(new RunRequest('main', 'test', seed: 8));
        self::assertNotSame($first, $this->crm->fetchAllAssociative('SELECT email, company FROM customer ORDER BY id'));
    }

    public function testDryRunWritesNothing(): void
    {
        $report = $this->runner()->run(new RunRequest('main', 'test', dryRun: true));

        self::assertSame(33, $report->total());
        self::assertEquals(0, $this->crm->fetchOne('SELECT COUNT(*) FROM customer'));
        self::assertSame(0, $this->httpCalls);
    }

    public function testProductionIsRefused(): void
    {
        $this->expectException(GuardException::class);

        $this->runner()->run(new RunRequest('main', 'production'));
    }

    public function testHostsOutsideTheAllowListAreRefused(): void
    {
        $this->expectException(GuardException::class);
        $this->expectExceptionMessageIsOrContains('targets host "iam.test"');

        $this->runner()->run(new RunRequest('main', 'restricted', truncate: false));
    }

    public function testDeferredFieldsAreWrittenAfterEveryEntity(): void
    {
        $this->createFeatureTables();

        $report = $this->runner()->run(new RunRequest('features', 'test'));

        self::assertSame(['crm.employee' => 5], $report->deferred);
        $employees = $this->crm->fetchAllAssociative('SELECT id, email, manager_id FROM employee ORDER BY id');
        self::assertNull($employees[0]['manager_id']);
        $ids = array_column($employees, 'id');
        foreach (\array_slice($employees, 1) as $employee) {
            self::assertContains($employee['manager_id'], $ids, 'a random employee of the same run');
        }
    }

    public function testUpsertSetsDeferredFieldsOfExistingRowsAgain(): void
    {
        $this->createFeatureTables();
        $this->crm->insert('employee', ['email' => 'employee2@x.test', 'manager_id' => 999]);

        $report = $this->runner()->run(new RunRequest('features', 'test', mode: WriteMode::Upsert));

        self::assertSame(['crm.employee' => 5], $report->deferred);
        $ids = $this->crm->fetchFirstColumn('SELECT id FROM employee');
        self::assertContains(
            $this->crm->fetchOne("SELECT manager_id FROM employee WHERE email = 'employee2@x.test'"),
            $ids,
            'the upsert wrote null, so the deferred pass writes the value',
        );
    }

    public function testBeforeWriteListenersCanAddColumns(): void
    {
        $this->createFeatureTables();
        $this->crm->executeStatement('ALTER TABLE employee ADD COLUMN badge TEXT');
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(BeforeWrite::class, static function (BeforeWrite $event): void {
            if ('crm.employee' !== $event->plan->entity) {
                return;
            }
            foreach ($event->records as $j => $record) {
                $event->records[$j]['badge'] = 'B-'.(\is_string($record['email'] ?? null) ? $record['email'] : '');
            }
        });
        [$workspace, $handlers] = $this->workspace();
        $expressionLanguage = new FixtureExpressionLanguage();
        $runner = new Runner($workspace, new FixtureLoader(new ValueCompiler($expressionLanguage)), new Planner(), $handlers, new EnvironmentGuard(), $expressionLanguage, dispatcher: $dispatcher);

        $runner->run(new RunRequest('features', 'test'));

        self::assertSame('B-boss@x.test', $this->crm->fetchOne("SELECT badge FROM employee WHERE email = 'boss@x.test'"));
    }

    public function testLookupsReadExistingData(): void
    {
        $this->createFeatureTables();
        $customerId = $this->crm->fetchOne("SELECT id FROM customer WHERE email = 'existing@acme.test'");

        $this->runner()->run(new RunRequest('features', 'test'));

        self::assertSame(
            [[$customerId, 'Acme']],
            $this->crm->fetchAllNumeric("SELECT customer_id, company FROM employee WHERE email = 'boss@x.test'"),
            'the identifier and a column mapped to another field name',
        );
        self::assertSame([$customerId], $this->crm->fetchFirstColumn("SELECT DISTINCT customer_id FROM employee WHERE email <> 'boss@x.test'"), 'lookup() in an expression');
    }

    public function testMissingLookupFails(): void
    {
        $this->createFeatureTables();
        $this->crm->executeStatement('DELETE FROM customer');

        $this->expectExceptionMessageIsOrContains('No existing "crm.customer" matches {"email":"existing@acme.test"}');

        $this->runner()->run(new RunRequest('features', 'test'));
    }

    public function testFailedRunResumesWithoutWritingCompletedEntitiesAgain(): void
    {
        $this->createFeatureTables(withNotes: false);
        $ledger = $this->ledger();

        try {
            $this->runner($ledger)->run(new RunRequest('features', 'test'));
            self::fail('billing.note has no table');
        } catch (HandlerException) {
        }
        [$run] = $ledger->recent();
        self::assertSame(RunStatus::Failed, $run->status);
        self::assertSame(['crm.employee' => EntityStatus::Completed, 'billing.note' => EntityStatus::Failed], $ledger->entityStatuses($run->id));

        $this->billing->executeStatement('CREATE TABLE note (id INTEGER PRIMARY KEY AUTOINCREMENT, ref TEXT UNIQUE, employee_email TEXT)');
        $report = $this->runner($ledger)->resume($run->id);

        self::assertSame(['crm.employee' => 6], $report->restored);
        self::assertSame(['billing.note' => 3], $report->written);
        self::assertEquals(6, $this->crm->fetchOne('SELECT COUNT(*) FROM employee'), 'employees were not inserted again');
        self::assertSame(['boss@x.test', 'employee2@x.test', 'employee3@x.test'], $this->billing->fetchFirstColumn('SELECT employee_email FROM note ORDER BY ref'));
        self::assertSame(RunStatus::Completed, $ledger->summary($run->id)->status);

        $this->expectExceptionMessageIsOrContains('already complete');
        $this->runner($ledger)->resume($run->id);
    }

    public function testTeardownDeletesOnlyWhatTheRunCreated(): void
    {
        $this->createFeatureTables();
        $this->crm->insert('employee', ['email' => 'employee2@x.test']);
        $ledger = $this->ledger();

        $report = $this->runner($ledger)->run(new RunRequest('features', 'test', mode: WriteMode::SkipExisting));
        self::assertNotNull($report->runId);
        self::assertEquals(6, $this->crm->fetchOne('SELECT COUNT(*) FROM employee'));
        self::assertNull($this->crm->fetchOne("SELECT manager_id FROM employee WHERE email = 'employee2@x.test'"), 'deferred fields leave existing rows alone');

        $deleted = $this->teardownService($ledger)->run($report->runId);

        self::assertSame(['billing.note' => 3, 'crm.employee' => 5], $deleted);
        self::assertSame(['employee2@x.test'], $this->crm->fetchFirstColumn('SELECT email FROM employee'));
        self::assertEquals(1, $this->crm->fetchOne('SELECT COUNT(*) FROM customer'), 'looked-up data is not touched');
        self::assertSame(RunStatus::TornDown, $ledger->summary($report->runId)->status);
    }

    public function testATornDownRunCanNeitherBeResumedNorTornDownAgain(): void
    {
        $this->createFeatureTables(withNotes: false);
        $ledger = $this->ledger();
        try {
            $this->runner($ledger)->run(new RunRequest('features', 'test'));
            self::fail('billing.note has no table');
        } catch (HandlerException) {
        }
        [$run] = $ledger->recent();
        $this->teardownService($ledger)->run($run->id);
        $this->billing->executeStatement('CREATE TABLE note (id INTEGER PRIMARY KEY AUTOINCREMENT, ref TEXT UNIQUE, employee_email TEXT)');

        foreach ([
            fn (): mixed => $this->runner($ledger)->resume($run->id),
            fn (): mixed => $this->teardownService($ledger)->run($run->id),
        ] as $action) {
            try {
                $action();
                self::fail('a torn down run is refused');
            } catch (MultiFakerException $e) {
                self::assertStringContainsString(\sprintf('Run "%s" was torn down', $run->id), $e->getMessage());
            }
        }
        self::assertEquals(0, $this->billing->fetchOne('SELECT COUNT(*) FROM note'));
    }

    private function ledger(): DbalRunLedger
    {
        $this->ledgerConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        return new DbalRunLedger($this->ledgerConnection);
    }

    private function teardownService(RunLedger $ledger): Teardown
    {
        [$workspace, $handlers] = $this->workspace();

        return new Teardown($workspace, $handlers, new EnvironmentGuard(), $ledger);
    }

    private function runner(RunLedger $ledger = new NullRunLedger()): Runner
    {
        [$workspace, $handlers] = $this->workspace();
        $expressionLanguage = new FixtureExpressionLanguage();

        return new Runner($workspace, new FixtureLoader(new ValueCompiler($expressionLanguage)), new Planner(), $handlers, new EnvironmentGuard(), $expressionLanguage, ledger: $ledger);
    }

    /**
     * @return array{WorkspaceLoader, HandlerRegistry}
     */
    private function workspace(): array
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            ++$this->httpCalls;
            if ('https://sso.test/token' === $url) {
                return new JsonMockResponse(['access_token' => 'token', 'expires_in' => 60]);
            }
            if ('GET' === $method && preg_match('#/users\?username=(\w+)#', $url, $m)) {
                return new JsonMockResponse(isset($this->users[$m[1]]) ? [['id' => $this->users[$m[1]], 'username' => $m[1], 'email' => $m[1].'@x.test']] : []);
            }
            if ('POST' === $method && str_ends_with($url, '/api/users')) {
                ++$this->posts;
                $body = json_decode(\is_string($options['body'] ?? null) ? $options['body'] : '{}', true);
                $username = \is_array($body) && \is_string($body['username'] ?? null) ? $body['username'] : 'unknown';
                $this->users[$username] = 'uid-'.substr(md5($username), 0, 8);

                return new MockResponse('', ['http_code' => 201, 'response_headers' => ['Location' => $url.'/'.$this->users[$username]]]);
            }

            return new MockResponse('not found', ['http_code' => 404]);
        });

        $handlers = new HandlerRegistry([new DbalHandlerFactory(), new RestHandlerFactory($http)]);
        $env = [
            'TEST_CRM_URL' => 'sqlite:///'.$this->directory.'/crm.sqlite',
            'TEST_BILLING_URL' => 'sqlite:///'.$this->directory.'/billing.sqlite',
        ];
        $workspace = new WorkspaceLoader(__DIR__.'/../Fixtures/workspace', $handlers, new EnvVarInterpolator(static fn (string $name): ?string => $env[$name] ?? null));

        return [$workspace, $handlers];
    }
}
