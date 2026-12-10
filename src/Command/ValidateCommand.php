<?php

declare(strict_types=1);

namespace App\Command;

use App\Core\Config\WorkspaceLoader;
use App\Core\Exception\MissingEnvVarException;
use App\Core\Exception\MultiFakerException;
use App\Core\Runtime\Runner;
use App\Core\Runtime\RunRequest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'multi-faker:validate', description: 'Validates the workspace: apps, environments, every scenario and its fixtures', aliases: ['mf:validate'])]
final readonly class ValidateCommand
{
    public function __construct(
        private WorkspaceLoader $workspace,
        private Runner $runner,
        #[Autowire(env: 'MULTI_FAKER_ENV')]
        private string $defaultTarget,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Target environment used to validate scenarios', shortcut: 't')]
        ?string $target = null,
    ): int {
        $target ??= $this->defaultTarget;
        $errors = 0;
        $io->title('Workspace '.$this->workspace->root());

        try {
            $rows = [];
            foreach ($this->workspace->apps() as $app) {
                foreach ($app->entities as $entity) {
                    $rows[] = [$entity->id(), implode(' → ', array_map(static fn ($s): string => $s->connection, $entity->steps)), implode(', ', $entity->naturalKey) ?: '-'];
                }
            }
            $io->section('Apps');
            $io->table(['Entity', 'Connections', 'Natural key'], $rows);
        } catch (MultiFakerException $e) {
            $io->error(RunOutput::messages($e));

            return Command::FAILURE;
        }

        $io->section('Environments');
        foreach ($this->workspace->environmentNames() as $name) {
            try {
                $environment = $this->workspace->environment($name);
                $this->workspace->connections($environment);
                $io->writeln(\sprintf(' <info>✔</info> %s%s', $name, $environment->production ? ' <error>production: refused</error>' : ''));
            } catch (MissingEnvVarException $e) {
                $io->writeln(\sprintf(' <comment>!</comment> %s: needs environment variable %s to be used', $name, $e->variable));
            } catch (MultiFakerException $e) {
                ++$errors;
                $io->writeln(\sprintf(' <error>✘</error> %s: %s', $name, $e->getMessage()));
            }
        }

        $io->section(\sprintf('Scenarios (against "%s")', $target));
        foreach ($this->workspace->scenarioNames() as $name) {
            try {
                $run = $this->runner->prepare(new RunRequest($name, $target, dryRun: true));
                $io->writeln(\sprintf(' <info>✔</info> %s: %d fixtures, %d entities', $name, $run->plan->count(), \count($run->plan->entities)));
            } catch (MultiFakerException $e) {
                ++$errors;
                $io->writeln(\sprintf(' <error>✘</error> %s: %s', $name, $e->getMessage()));
            }
        }

        if ($errors > 0) {
            $io->error(\sprintf('%d error(s).', $errors));

            return Command::FAILURE;
        }

        $io->success('Workspace is valid.');

        return Command::SUCCESS;
    }
}
