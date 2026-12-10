<?php

declare(strict_types=1);

namespace App\Command;

use App\Ledger\DbalRunLedger;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'multi-faker:runs', description: 'Lists recent runs, or the entities of one run', aliases: ['mf:runs'])]
final readonly class RunsCommand
{
    public function __construct(private DbalRunLedger $ledger)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Run id: show its entities')]
        ?string $run = null,
        #[Option('Number of runs to list')]
        int $limit = 20,
    ): int {
        if (null !== $run) {
            $summary = $this->ledger->find($run);
            if (!$summary instanceof \App\Ledger\RunSummary) {
                $io->error(\sprintf('Unknown run "%s".', $run));

                return Command::FAILURE;
            }
            $io->title(\sprintf('Run %s: %s into %s (seed %d), %s', $summary->id, $summary->scenario, $summary->environment, $summary->seed, $summary->status->value));
            $io->table(['Entity', 'Status', 'Mode', 'Written', 'Fixtures'], array_map(
                static fn (\App\Ledger\RunEntitySummary $e): array => [$e->entity, $e->status->value, $e->mode ?? '', $e->written, $e->fixtures],
                $summary->entities,
            ));
            if (null !== $summary->error) {
                $io->error($summary->error);
            }

            return Command::SUCCESS;
        }

        $io->table(['Run', 'Scenario', 'Target', 'Status', 'Fixtures', 'Started'], array_map(
            static fn (\App\Ledger\RunSummary $r): array => [$r->id, $r->scenario, $r->environment, $r->status->value, $r->total, $r->startedAt->format('Y-m-d H:i:s')],
            $this->ledger->recent($limit),
        ));

        return Command::SUCCESS;
    }
}
