<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mercure;

use App\Core\Config\WriteMode;
use App\Core\Event\AfterWrite;
use App\Core\Event\EntityCompleted;
use App\Core\Event\EntityStarted;
use App\Core\Event\RunFailed;
use App\Core\Event\RunStarted;
use App\Core\Runtime\PreparedRun;
use App\Core\Runtime\Runner;
use App\Core\Runtime\RunRequest;
use App\Mercure\RunProgressPublisher;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Twig\Environment;

final class RunProgressPublisherTest extends KernelTestCase
{
    /** @var list<Update> */
    private array $updates = [];

    public function testPublishesTurboStreamsForTheRunTopic(): void
    {
        $publisher = $this->publisher(static fn (): string => 'id');
        $run = $this->preparedRun();
        $plan = $run->plan->entities[0];

        $publisher->onRunStarted(new RunStarted($run, 'run-1'));
        $publisher->onEntityStarted(new EntityStarted($plan, WriteMode::Insert));
        $publisher->onAfterWrite(new AfterWrite($plan, [], []));
        $publisher->onEntityCompleted(new EntityCompleted($plan, $plan->count, 0.1));
        $publisher->onRunCompleted();

        self::assertGreaterThanOrEqual(4, \count($this->updates));
        foreach ($this->updates as $update) {
            self::assertSame(['runs/run-1'], $update->getTopics());
            self::assertStringContainsString('<turbo-stream action="replace" target="run-progress">', $update->getData());
        }
        $last = end($this->updates)->getData();
        self::assertStringContainsString('completed', $last);
        self::assertStringContainsString(\sprintf('%1$d / %1$d', $plan->count), $last);
    }

    public function testAFailingHubDoesNotStopTheRun(): void
    {
        $publisher = $this->publisher(static fn (): string => throw new \RuntimeException('hub down'));
        $run = $this->preparedRun();

        $publisher->onRunStarted(new RunStarted($run, 'run-2'));
        $publisher->onRunFailed(new RunFailed($run, new \RuntimeException('boom')));

        self::assertSame([], $this->updates);
    }

    public function testTheNextRunTriesTheHubAgain(): void
    {
        $calls = 0;
        $publisher = $this->publisher(static function () use (&$calls): string {
            if (1 === ++$calls) {
                throw new \RuntimeException('hub down');
            }

            return 'id';
        });
        $run = $this->preparedRun();

        $publisher->onRunStarted(new RunStarted($run, 'run-1'));
        $publisher->onRunStarted(new RunStarted($run, 'run-2'));

        self::assertCount(1, $this->updates, 'a worker runs many messages: one hub error must not silence the next runs');
    }

    /**
     * @param callable(Update): string $hub
     */
    private function publisher(callable $hub): RunProgressPublisher
    {
        $twig = self::getContainer()->get(Environment::class);

        return new RunProgressPublisher(
            new MockHub('https://hub.test/.well-known/mercure', new StaticTokenProvider('token'), function (Update $update) use ($hub): string {
                $id = $hub($update);
                $this->updates[] = $update;

                return $id;
            }),
            $twig,
            new NullLogger(),
        );
    }

    private function preparedRun(): PreparedRun
    {
        return self::getContainer()->get(Runner::class)->prepare(new RunRequest('demo', 'local', dryRun: true));
    }
}
