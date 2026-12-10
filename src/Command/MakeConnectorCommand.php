<?php

declare(strict_types=1);

namespace App\Command;

use App\Core\Config\WorkspaceLoader;
use App\Core\Exception\MultiFakerException;
use App\Core\Handler\HandlerRegistry;
use App\Handler\Rest\Auth\AuthType;
use App\Scaffold\Connector;
use App\Scaffold\ConnectorScaffolder;
use App\Scaffold\ConnectorType;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Ask;
use Symfony\Component\Console\Attribute\AskChoice;
use Symfony\Component\Console\Attribute\Interact;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

#[AsCommand(name: 'make:connector', description: 'Creates the app file of a database or API, and adds its connection to the environments')]
final readonly class MakeConnectorCommand
{
    public function __construct(
        private WorkspaceLoader $workspace,
        private HandlerRegistry $handlers,
        private ConnectorScaffolder $scaffolder,
    ) {
    }

    #[Interact]
    public function askOptions(InputInterface $input, SymfonyStyle $io): void
    {
        // #[AskChoice] stores the answer as the enum case, the command line as a string.
        $type = $input->getArgument('type');
        $type = $type instanceof ConnectorType ? $type : ConnectorType::tryFrom(\is_string($type) ? $type : '');
        if (null === $input->getOption('connection')) {
            $input->setOption('connection', $io->ask('Connection name', ($type ?? ConnectorType::Rest)->defaultConnectionName()));
        }
        if (null === $input->getOption('auth') && true === $type?->hasAuth()) {
            $input->setOption('auth', $io->choice('Authentication', array_column(AuthType::cases(), 'value'), AuthType::None->value));
        }
        if (true === $type?->hasAuth() && [] === $input->getOption('header')) {
            $headers = [];
            while (\is_string($header = $io->ask('Header sent with every request, as "Name: value" (empty to finish)')) && '' !== trim($header)) {
                $headers[] = $header;
            }
            $input->setOption('header', $headers);
        }
        $auth = $input->getOption('auth');
        if (($auth instanceof AuthType ? $auth : AuthType::tryFrom(\is_string($auth) ? $auth : ''))?->usesTokenEndpoint()) {
            if (false === $input->getOption('issuer')) {
                $input->setOption('issuer', $io->confirm('Find the token endpoint with the OpenID Connect discovery of an issuer URL?', false));
            }
            if (null === $input->getOption('scope')) {
                $scope = $io->ask('Scope (empty for none)');
                $input->setOption('scope', \is_string($scope) && '' !== trim($scope) ? trim($scope) : null);
            }
            if (null === $input->getOption('client-auth')) {
                $input->setOption('client-auth', $io->choice('How the client authenticates to the token endpoint: post (form fields) or basic (Authorization header)', ['post', 'basic'], 'post'));
            }
        }
        if ([] === $input->getOption('entity')) {
            $answer = $io->ask('Entities to declare, separated by commas (empty for none)');
            $input->setOption('entity', $this->names(\is_string($answer) ? [$answer] : []));
        }
        $environments = $this->workspace->environmentNames();
        if ([] === $input->getOption('target') && [] !== $environments) {
            $input->setOption('target', $io->choice('Environments to add the connection to (separate several with commas)', $environments, implode(',', array_keys($environments)), true));
        }
    }

    /**
     * @param list<string> $entity
     * @param list<string> $target
     * @param list<string> $header
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('App name: the file apps/<app>.yaml'), Ask('App name (letters, digits and "_")')]
        string $app,
        #[Argument('Connection type'), AskChoice('Connection type')]
        ConnectorType $type,
        #[Option('Connection name (default: db for dbal, api otherwise)')]
        ?string $connection = null,
        #[Option('Authentication of a rest or graphql connection')]
        ?AuthType $auth = null,
        #[Option('Entity to declare (repeat the option, or separate names with commas)')]
        array $entity = [],
        #[Option('Environment to add the connection to (repeat the option; default: every environment)', shortcut: 't')]
        array $target = [],
        #[Option('Description of the app')]
        ?string $description = null,
        #[Option('Header sent with every request of a rest or graphql connection, as "Name: value" (repeat the option)')]
        array $header = [],
        #[Option('OAuth2: find the token endpoint with the OpenID Connect discovery of an issuer URL')]
        bool $issuer = false,
        #[Option('OAuth2: scope of the token')]
        ?string $scope = null,
        #[Option('OAuth2: how the client authenticates to the token endpoint, post (form fields) or basic (Authorization header)')]
        ?string $clientAuth = null,
    ): int {
        try {
            $connector = new Connector($app, $connection ?? $type->defaultConnectionName(), $type, $auth ?? AuthType::None, $this->names($entity), $description,
                $this->headers($header), $issuer, $scope, $clientAuth ?? 'post');
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $root = $this->workspace->root();
        foreach (['yaml', 'yml'] as $extension) {
            if (is_file(\sprintf('%s/apps/%s.%s', $root, $app, $extension))) {
                $io->error(\sprintf('App "%s" already exists: edit apps/%s.%s.', $app, $app, $extension));

                return Command::FAILURE;
            }
        }

        $known = $this->workspace->environmentNames();
        $targets = $this->names($target) ?: $known;
        if ([] !== $unknown = array_diff($targets, $known)) {
            $io->error(\sprintf('Unknown environment "%s". Known environments: %s.', implode('", "', $unknown), implode(', ', $known) ?: 'none'));

            return Command::FAILURE;
        }

        // Compute every change before writing anything.
        $changes = [];
        $manual = [];
        $unchanged = [];
        foreach ($targets as $name) {
            $file = $this->environmentFile($root, $name);
            $yaml = (string) file_get_contents($file);
            try {
                $parsed = Yaml::parse($yaml);
            } catch (ParseException $e) {
                $io->error(\sprintf('%s: %s', $file, $e->getMessage()));

                return Command::FAILURE;
            }
            if (\is_array($parsed) && \is_array($parsed['connections'] ?? null) && \array_key_exists($connector->id(), $parsed['connections'])) {
                $unchanged[] = $name;
                continue;
            }
            $new = $this->scaffolder->addToEnvironment($yaml, $connector);
            if (null === $new) {
                $manual[] = $name;
            } else {
                $changes[$file] = $new;
            }
        }

        $appFile = \sprintf('%s/apps/%s.yaml', $root, $app);
        $readOnly = array_filter(
            [is_dir(\dirname($appFile)) ? \dirname($appFile) : $root, ...array_keys($changes)],
            static fn (string $path): bool => !is_writable($path),
        );
        if ([] !== $readOnly) {
            $io->error(array_map(static fn (string $path): string => \sprintf('Cannot write %s. Nothing was written.', substr($path, \strlen($root) + 1) ?: $path), $readOnly));

            return Command::FAILURE;
        }

        if (!is_dir(\dirname($appFile))) {
            mkdir(\dirname($appFile), 0o777, true);
        }
        if (false === file_put_contents($appFile, $this->scaffolder->appFile($connector))) {
            $io->error(\sprintf('Cannot write apps/%s.yaml. Nothing was written.', $app));

            return Command::FAILURE;
        }
        try {
            new WorkspaceLoader($root, $this->handlers)->app($app);
        } catch (MultiFakerException $e) {
            unlink($appFile);
            $io->error(['The workspace does not load with the new app, so nothing was written.', ...RunOutput::messages($e)]);

            return Command::FAILURE;
        }
        $written = ['apps/'.$app.'.yaml'];
        foreach ($changes as $file => $yaml) {
            if (false === file_put_contents($file, $yaml)) {
                $io->error(\sprintf('Cannot write environments/%s. Already written: %s. Add this entry to its "connections" by hand:', basename($file), implode(', ', $written)));
                $io->writeln($this->scaffolder->environmentEntry($connector));

                return Command::FAILURE;
            }
            $written[] = 'environments/'.basename($file);
        }

        $io->success(\sprintf('Created apps/%s.yaml with connection "%s" (%s).', $app, $connector->id(), $type->value));
        $io->listing([
            ...array_map(static fn (string $file): string => 'Added "'.$connector->id().'" to environments/'.basename($file), array_keys($changes)),
            ...array_map(static fn (string $name): string => \sprintf('environments/%s.yaml already configures "%s"', $name, $connector->id()), $unchanged),
        ]);
        if ([] !== $manual) {
            $io->warning(\sprintf('Cannot edit %s safely. Add this entry to its "connections":', implode(', ', array_map(static fn (string $name): string => 'environments/'.$name.'.yaml', $manual))));
            $io->writeln($this->scaffolder->environmentEntry($connector));
        }

        $io->section('Set these variables in .env.local');
        $io->writeln(array_map(static fn (string $name, string $value): string => $name.'='.$value, array_keys($this->scaffolder->variables($connector)), $this->scaffolder->variables($connector)));
        $io->newLine();
        $io->text('Until they are set, the environments that read them cannot be used.');

        $io->section('Next steps');
        $io->listing(array_values(array_filter([
            'Add the host of the connection to "allowed_hosts" in each environment.',
            [] === $connector->entities
                ? \sprintf('Declare entities in apps/%s.yaml.', $app)
                : \sprintf('Check the %s of each entity in apps/%s.yaml.', match ($type) {
                    ConnectorType::Dbal => 'table',
                    ConnectorType::Rest => 'endpoint',
                    ConnectorType::GraphQl => 'mutation',
                }, $app),
            [] === $connector->entities ? null : \sprintf('Write fixtures for %s, and list their files in a scenario.', implode(', ', array_map(static fn (string $entity): string => $app.'.'.$entity, $connector->entities))),
            'Run bin/console mf:validate.',
        ])));

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $values names, possibly separated by commas
     *
     * @return list<string>
     */
    private function names(array $values): array
    {
        $names = [];
        foreach ($values as $value) {
            foreach (explode(',', $value) as $name) {
                if ('' !== $name = trim($name)) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param list<string> $values "Name: value"
     *
     * @return array<string, string>
     */
    private function headers(array $values): array
    {
        $headers = [];
        foreach ($values as $value) {
            if (1 !== preg_match('/^\s*([!#$%&\'*+.^_`|~0-9A-Za-z-]+)\s*:\s*(.*?)\s*$/', $value, $m)) {
                throw new \InvalidArgumentException(\sprintf('Invalid header "%s": use "Name: value".', $value));
            }
            $headers[$m[1]] = $m[2];
        }

        return $headers;
    }

    private function environmentFile(string $root, string $name): string
    {
        $yaml = \sprintf('%s/environments/%s.yaml', $root, $name);

        return is_file($yaml) ? $yaml : \sprintf('%s/environments/%s.yml', $root, $name);
    }
}
