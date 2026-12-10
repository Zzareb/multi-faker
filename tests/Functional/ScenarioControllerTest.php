<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Message\LoadScenario;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class ScenarioControllerTest extends WebTestCase
{
    public function testDashboardListsTheWorkspace(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'demo');
        self::assertSelectorTextContains('table', 'crm.customer');
    }

    public function testScenarioPageShowsThePlan(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/scenarios/demo?target=local');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['iam.user', 'crm.category', 'crm.customer', 'crm.contact', 'crm.agent', 'billing.account', 'billing.invoice'],
            $crawler->filter('tbody td:nth-child(2)')->each(static fn ($node): string => $node->text()),
        );
    }

    public function testErrorsAreShownNotThrown(): void
    {
        $client = self::createClient();
        $client->request('GET', '/scenarios/unknown');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash.error', 'Unknown scenario "unknown"');
    }

    public function testLaunchingARunQueuesAMessage(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/scenarios/demo?target=local');
        $form = $crawler->selectButton('Load into local')->form(['seed' => '12', 'dry_run' => '1']);
        $client->submit($form, [], ['HTTP_ORIGIN' => 'http://localhost']);

        $location = $client->getResponse()->headers->get('Location');
        self::assertIsString($location);
        self::assertMatchesRegularExpression('#^/runs/[0-9a-f-]{36}$#', $location, 'the run page, which follows the worker live');

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = $transport->getSent();
        self::assertCount(1, $messages);
        self::assertEquals(new LoadScenario('demo', 'local', 12, null, true, substr($location, 6)), $messages[0]->getMessage());
    }

    public function testAnInvalidRunIsRefusedBeforeItIsQueued(): void
    {
        $client = self::createClient();
        foreach ([
            ['seed' => 'abc', 'error' => 'The seed must be a whole number from 0 to 2147483647.'],
            ['seed' => '99999999999', 'error' => 'The seed must be a whole number from 0 to 2147483647.'],
            ['target' => 'nowhere', 'error' => 'Unknown environment "nowhere"'],
        ] as $case) {
            $crawler = $client->request('GET', '/scenarios/demo?target=local');
            $values = $crawler->selectButton('Load into local')->form()->getPhpValues();
            $client->request('POST', '/scenarios/demo/runs', [...$values, 'seed' => $case['seed'] ?? '', 'target' => $case['target'] ?? 'local'], [], ['HTTP_ORIGIN' => 'http://localhost']);

            self::assertResponseRedirects();
            $client->followRedirect();
            self::assertSelectorTextContains('.flash.error', $case['error']);
        }

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertSame([], $transport->getSent());
    }
}
