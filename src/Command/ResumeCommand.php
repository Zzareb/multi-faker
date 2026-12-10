<?php

declare(strict_types=1);

namespace App\Command;

use App\Core\Exception\MultiFakerException;
use App\Core\Runtime\Runner;
use App\Core\Runtime\RunReport;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[AsCommand(
    name: 'multi-faker:resume',
    description: 'Continues a failed run where it stopped',
    aliases: ['mf:resume'],
    help: <<<'HELP'
        Runs a failed run again with its scenario, target, seed and parameters. Completed entities
        are restored from the run ledger instead of being written again; the entity that failed is
        written again (in skip_existing mode when it has a natural key, as API calls are not rolled back).

          <info>%command.full_name% 01937c4e-...</info>
        HELP,
)]
final readonly class ResumeCommand
{
    public function __construct(
        private Runner $runner,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Run id (see mf:runs)')]
        string $run,
        #[Option('Print the first records of each entity')]
        bool $dump = false,
    ): int {
        $output = new RunOutput($io, $this->dispatcher, $dump);
        try {
            $report = $output->around(fn (): RunReport => $this->runner->resume($run));
        } catch (MultiFakerException $e) {
            $io->newLine();
            $io->error(RunOutput::messages($e));

            return Command::FAILURE;
        }
        $output->summary($report);

        return Command::SUCCESS;
    }
}
