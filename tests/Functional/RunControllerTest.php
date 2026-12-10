<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Ledger\DbalRunLedger;
use App\Ledger\LedgerSchema;
use App\Message\ResumeRun;
use App\Message\TeardownRun;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

final class RunControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    private string $runId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->runId = Uuid::v7()->toRfc4122();

        $container = self::getContainer();
        $container->get(DbalRunLedger::class)->setup();
        $connection = $container->get(Connection::class);

        $connection->insert(LedgerSchema::RUN, [
            'id' => $this->runId, 'scenario' => 'demo', 'environment' => 'local', 'seed' => 1, 'status' => 'failed',
            'request' => '{"scenario":"demo","environment":"local"}', 'total' => 15, 'error' => 'Table "invoice" does not exist',
            'started_at' => '2030-01-01 10:00:00',
        ]);
        $connection->insert(LedgerSchema::ENTITY, ['run_id' => $this->runId, 'entity' => 'crm.customer', 'position' => 0, 'fixtures' => 10, 'status' => 'completed', 'mode' => 'insert', 'written' => 10]);
        $connection->insert(LedgerSchema::ENTITY, ['run_id' => $this->runId, 'entity' => 'billing.invoice', 'position' => 1, 'fixtures' => 5, 'status' => 'failed', 'mode' => 'insert', 'written' => 0]);
    }

    public function testHistoryListsRuns(): void
    {
        $this->client->request('GET', '/runs');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(\sprintf('a[href="/runs/%s"]', $this->runId));
    }

    public function testRunPageShowsProgressAndSubscribesToUpdates(): void
    {
        $crawler = $this->client->request('GET', '/runs/'.$this->runId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#run-progress .flash.error', 'Table "invoice" does not exist');
        self::assertSame(['10 / 10', '0 / 5'], $crawler->filter('#run-progress tbody td:nth-child(5)')->each(static fn ($node): string => $node->text()));
        self::assertStringContainsString('runs%2F'.$this->runId, (string) $crawler->filter('turbo-mercure-stream-source')->attr('src'));
        self::assertSelectorExists('button:contains("Resume")');
    }

    public function testUnknownRunWaitsForTheWorker(): void
    {
        $this->client->request('GET', '/runs/'.Uuid::v7()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#run-progress', 'Waiting for a worker');
    }

    public function testResumeAndTeardownAreQueued(): void
    {
        foreach (['Resume' => new ResumeRun($this->runId), 'Tear down' => new TeardownRun($this->runId)] as $button => $message) {
            $crawler = $this->client->request('GET', '/runs/'.$this->runId);
            $this->client->submit($crawler->selectButton($button)->form(), [], ['HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseRedirects('/runs/'.$this->runId);

            $transport = self::getContainer()->get('messenger.transport.async');
            self::assertInstanceOf(InMemoryTransport::class, $transport);
            self::assertEquals([$message], array_map(static fn (\Symfony\Component\Messenger\Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()));
        }
    }
}
