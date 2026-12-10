<?php

declare(strict_types=1);

namespace App\Command;

use App\Core\Config\WriteMode;
use App\Core\Exception\MultiFakerException;
use App\Core\Runtime\ReferenceStoreType;
use App\Core\Runtime\Runner;
use App\Core\Runtime\RunReport;
use App\Core\Runtime\RunRequest;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

#[AsCommand(
    name: 'multi-faker:load',
    description: 'Loads a scenario into a target environment',
    aliases: ['mf:load'],
    help: <<<'HELP'
        Loads the fixtures of a scenario, entity by entity in dependency order:

          <info>%command.full_name% demo</info>                       into the default target (MULTI_FAKER_ENV)
          <info>%command.full_name% demo -t ci --seed=42</info>       another target and seed
          <info>%command.full_name% demo --dry-run --dump</info>      evaluate without writing, show records
          <info>%command.full_name% demo --mode=skip_existing</info>  top up a dataset without duplicates
          <info>%command.full_name% load-test --param customers=1000000 --store=sqlite</info>

        Every run is recorded (see <info>mf:runs</info>): a failed run continues with <info>mf:resume</info>,
        and <info>mf:teardown</info> deletes what a run created.
        HELP,
)]
final readonly class LoadCommand
{
    public function __construct(
        private Runner $runner,
        private EventDispatcherInterface $dispatcher,
        #[Autowire(env: 'MULTI_FAKER_ENV')]
        private string $defaultTarget,
    ) {
    }

    /**
     * @param list<string> $param
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Scenario name (workspace/scenarios/<name>.yaml)')]
        string $scenario,
        #[Option('Target environment (workspace/environments/<name>.yaml)', shortcut: 't')]
        ?string $target = null,
        #[Option('Faker seed, overrides the scenario seed')]
        ?int $seed = null,
        #[Option('Write mode for every entity: insert, upsert or skip_existing')]
        ?WriteMode $mode = null,
        #[Option('Evaluate fixtures and resolve references without writing anything')]
        bool $dryRun = false,
        #[Option('Empty loaded entities first (--no-truncate to skip the scenario setting)')]
        ?bool $truncate = null,
        #[Option('Fixtures per batch, overrides the scenario setting')]
        ?int $batchSize = null,
        #[Option('Print the first records of each entity')]
        bool $dump = false,
        #[Option('Scenario parameter override, name=value (repeatable): --param customers=10000')]
        array $param = [],
        #[Option('Reference store: memory, or sqlite for millions of fixtures')]
        ?ReferenceStoreType $store = null,
    ): int {
        try {
            $parameters = self::parameters($param);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        $request = new RunRequest($scenario, $target ?? $this->defaultTarget, $seed, $mode, $dryRun, $truncate, $batchSize, $parameters, $store);

        $output = new RunOutput($io, $this->dispatcher, $dump);
        try {
            $report = $output->around(fn (): RunReport => $this->runner->run($request));
        } catch (MultiFakerException $e) {
            $io->newLine();
            $io->error(RunOutput::messages($e));

            return Command::FAILURE;
        }
        $output->summary($report);

        return Command::SUCCESS;
    }

    /**
     * @param array<mixed> $options "name=value" strings; values are YAML scalars (10 is an int)
     *
     * @return array<string, mixed>
     */
    public static function parameters(array $options): array
    {
        $parameters = [];
        foreach ($options as $option) {
            if (!\is_string($option) || 1 !== preg_match('/^([A-Za-z_][A-Za-z0-9_.]*)=(.*)$/s', $option, $m)) {
                throw new \InvalidArgumentException(\sprintf('Invalid --param "%s": expected name=value.', \is_scalar($option) ? $option : get_debug_type($option)));
            }
            try {
                $parameters[$m[1]] = Yaml::parse($m[2]);
            } catch (ParseException $e) {
                throw new \InvalidArgumentException(\sprintf('Invalid --param "%s": %s', $option, $e->getMessage()), previous: $e);
            }
        }

        return $parameters;
    }
}
