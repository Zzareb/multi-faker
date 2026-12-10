<?php

declare(strict_types=1);

namespace App\Command;

use App\Core\Exception\MultiFakerException;
use App\Core\Runtime\Teardown;
use App\Ledger\DbalRunLedger;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'multi-faker:teardown',
    description: 'Deletes what a run created',
    aliases: ['mf:teardown'],
    help: <<<'HELP'
        Deletes the fixtures a run created, in reverse dependency order. Records the run found in the
        target (upsert, skip_existing) are kept. REST steps need a "delete" option.

          <info>%command.full_name% 01937c4e-...</info>
        HELP,
)]
final readonly class TeardownCommand
{
    public function __construct(
        private Teardown $teardown,
        private DbalRunLedger $ledger,
    ) {
    }

    public function __invoke(
        InputInterface $input,
        SymfonyStyle $io,
        #[Argument('Run id (see mf:runs)')]
        string $run,
        #[Option('Do not ask for confirmation')]
        bool $force = false,
    ): int {
        try {
            $summary = $this->ledger->summary($run);
            if (!$force && !$input->isInteractive()) {
                $io->error('Pass --force to delete without confirmation.');

                return Command::FAILURE;
            }
            if (!$force && !$io->confirm(\sprintf('Delete what run %s ("%s" into "%s") created?', $run, $summary->scenario, $summary->environment), false)) {
                return Command::SUCCESS;
            }

            $deleted = $this->teardown->run($run, static function (string $entity, int $count) use ($io): void {
                $io->writeln(\sprintf(' <info>%s</info>: %d deleted', $entity, $count));
            });
        } catch (MultiFakerException $e) {
            $io->error(RunOutput::messages($e));

            return Command::FAILURE;
        }

        $io->success(\sprintf('Deleted %d fixtures of run %s.', array_sum($deleted), $run));

        return Command::SUCCESS;
    }
}
