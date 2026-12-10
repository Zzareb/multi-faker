<?php

declare(strict_types=1);

namespace App\Command;

use App\Core\Exception\MultiFakerException;
use App\Core\Runtime\Runner;
use App\Core\Runtime\RunRequest;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'multi-faker:plan', description: 'Shows the load order of a scenario without connecting to anything', aliases: ['mf:plan'])]
final readonly class PlanCommand
{
    public function __construct(
        private Runner $runner,
        #[Autowire(env: 'MULTI_FAKER_ENV')]
        private string $defaultTarget,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Scenario name')]
        string $scenario,
        #[Option('Target environment', shortcut: 't')]
        ?string $target = null,
    ): int {
        try {
            $run = $this->runner->prepare(new RunRequest($scenario, $target ?? $this->defaultTarget, dryRun: true));
        } catch (MultiFakerException $e) {
            $io->error(RunOutput::messages($e));

            return Command::FAILURE;
        }

        $io->title(\sprintf('Scenario "%s" → environment "%s"', $run->scenario->name, $run->environment->name));
        if (null !== $run->scenario->description) {
            $io->text($run->scenario->description);
        }

        $rows = [];
        foreach ($run->plan->entities as $i => $entity) {
            $rows[] = [
                $i + 1,
                $entity->entity,
                $entity->count,
                $run->mode($entity->mapping)->value.(\in_array($entity->entity, $run->truncate, true) ? ' +truncate' : ''),
                implode("\n", array_map(static fn ($s): string => $s->connection, $entity->mapping->steps)),
                implode(', ', $entity->dependsOn).($entity->selfReferencing ? ($entity->dependsOn ? ', ' : '').'itself' : ''),
                null === $entity->retainedFields ? 'all' : implode(', ', $entity->retainedFields),
            ];
        }
        $io->table(['#', 'Entity', 'Fixtures', 'Mode', 'Connections', 'Depends on', 'Kept for references'], $rows);

        $io->definitionList(
            ['Seed' => $run->seed],
            ['Batch size' => $run->batchSize],
            ['Total fixtures' => $run->plan->count()],
            ['Connections' => implode(', ', array_keys($run->connections))],
            ['Deferred fields' => implode(', ', array_merge(...array_map(
                static fn (\App\Core\Plan\EntityPlan $plan): array => array_map(static fn (string $field): string => $plan->entity.'.'.$field, $plan->deferredFields),
                $run->plan->entities,
            ))) ?: 'none'],
            ['Looked up in targets' => implode(', ', array_keys($run->plan->lookups)) ?: 'none'],
        );

        return Command::SUCCESS;
    }
}
