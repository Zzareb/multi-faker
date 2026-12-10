<?php

declare(strict_types=1);

namespace App\Core\Config;

use App\Core\Config\Definition\AppConfiguration;
use App\Core\Config\Definition\EnvironmentConfiguration;
use App\Core\Config\Definition\ScenarioConfiguration;
use App\Core\Exception\ConfigurationException;
use App\Core\Handler\HandlerRegistry;
use App\Core\Runtime\ReferenceStoreType;
use App\Core\Util\Arrays;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\Exception as ConfigException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a fixtures workspace:
 *
 *   apps/<app>.yaml              connections and entity mappings of each application
 *   environments/<env>.yaml      where connections point, safety guards
 *   scenarios/<scenario>.yaml    which fixture files to load, seed, write mode
 *   fixtures/...                 fixture files (.yaml, .php), referenced by scenarios
 */
final class WorkspaceLoader
{
    /** Keys of an entity mapping handled by the engine; every other key is a handler option. */
    private const array ENTITY_KEYS = ['identifier', 'natural_key', 'mode', 'steps'];

    /** Names of apps, connections and entities. */
    public const string NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]*$/';

    /** @var array<string, AppDefinition>|null */
    private ?array $apps = null;

    private readonly EnvVarInterpolator $interpolator;

    public function __construct(
        #[Autowire(param: 'multi_faker.workspace_dir')]
        private readonly string $root,
        private readonly HandlerRegistry $handlers,
        ?EnvVarInterpolator $interpolator = null,
    ) {
        $this->interpolator = $interpolator ?? new EnvVarInterpolator();
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * @return array<string, AppDefinition>
     */
    public function apps(): array
    {
        if (null !== $this->apps) {
            return $this->apps;
        }

        $apps = [];
        foreach ($this->files('apps') as $name => $file) {
            $app = $this->buildApp($name, $file);
            if (isset($apps[$app->name])) {
                throw new ConfigurationException(\sprintf('App "%s" is defined twice (%s).', $app->name, $file));
            }
            $apps[$app->name] = $app;
        }

        return $this->apps = $apps;
    }

    public function app(string $name): AppDefinition
    {
        return $this->apps()[$name] ?? throw new ConfigurationException(\sprintf('Unknown app "%s". Known apps: %s.', $name, implode(', ', array_keys($this->apps())) ?: 'none'));
    }

    /**
     * @param string $entityId "app.entity"
     */
    public function entity(string $entityId): EntityMapping
    {
        $parts = explode('.', $entityId);
        if (2 !== \count($parts)) {
            throw new ConfigurationException(\sprintf('Invalid entity id "%s": expected "<app>.<entity>".', $entityId));
        }

        return $this->app($parts[0])->entity($parts[1]);
    }

    /**
     * The connections, with the environment options merged in. Environment variables are read here, so
     * that a run only needs the variables of the connections it uses.
     *
     * @param list<string>|null $ids connection ids, or null for every connection
     *
     * @return array<string, ConnectionDefinition> indexed by connection id
     */
    public function connections(Environment $environment, ?array $ids = null): array
    {
        $file = $this->files('environments')[$environment->name] ?? $environment->name;
        $declared = [];
        foreach ($this->apps() as $app) {
            foreach ($app->connections as $connection) {
                $declared[$connection->id()] = $connection;
            }
        }
        foreach (array_keys($environment->connections) as $id) {
            if (!isset($declared[$id])) {
                throw new ConfigurationException(\sprintf('Environment "%s" configures connection "%s", which no app declares.', $environment->name, $id));
            }
        }

        $connections = [];
        foreach ($declared as $id => $connection) {
            if (null === $ids || \in_array($id, $ids, true)) {
                $options = $this->interpolator->interpolate($environment->connectionOptions($id), $file);
                $connections[$id] = $connection->withOptions(\is_array($options) ? Arrays::stringKeyed($options) : []);
            }
        }

        return $connections;
    }

    /**
     * @return list<string>
     */
    public function environmentNames(): array
    {
        return array_keys($this->files('environments'));
    }

    public function environment(string $name): Environment
    {
        $file = $this->files('environments')[$name] ?? throw new ConfigurationException(\sprintf('Unknown environment "%s". Known environments: %s.', $name, implode(', ', $this->environmentNames()) ?: 'none'));
        $raw = $this->parseYaml($file);
        if (\is_array($raw)) {
            // Connection options are interpolated by connections(), when a run uses them.
            $connections = $raw['connections'] ?? null;
            unset($raw['connections']);
            $raw = $this->interpolator->interpolate($raw, $file);
            if (\is_array($raw) && null !== $connections) {
                $raw['connections'] = $connections;
            }
        }
        $config = $this->process(new EnvironmentConfiguration(), $raw, $file);

        return new Environment($name, (bool) $config['production'], Arrays::stringList($config['allowed_hosts']), (bool) $config['allow_truncate'], Arrays::mapOfMaps($config['connections']));
    }

    /**
     * @return list<string>
     */
    public function scenarioNames(): array
    {
        return array_keys($this->files('scenarios'));
    }

    public function scenario(string $name): Scenario
    {
        $file = $this->files('scenarios')[$name] ?? throw new ConfigurationException(\sprintf('Unknown scenario "%s". Known scenarios: %s.', $name, implode(', ', $this->scenarioNames()) ?: 'none'));
        $config = $this->process(new ScenarioConfiguration(), $this->parseYaml($file), $file);

        $truncate = \is_bool($config['truncate']) ? $config['truncate'] : Arrays::stringList($config['truncate']);

        return new Scenario(
            name: $name,
            description: $this->nullableString($config['description']),
            seed: $this->int($config['seed']),
            locale: $this->string($config['locale']),
            fixtures: Arrays::stringList($config['fixtures']),
            mode: WriteMode::from($this->string($config['mode'])),
            batchSize: $this->int($config['batch_size']),
            truncate: $truncate,
            referenceStore: ReferenceStoreType::from($this->string($config['reference_store'])),
            parameters: Arrays::stringKeyed(\is_array($config['parameters']) ? $config['parameters'] : []),
        );
    }

    /**
     * Fixture files of a scenario, in pattern order then alphabetical order, without duplicates.
     *
     * @return list<string>
     */
    public function fixtureFiles(Scenario $scenario): array
    {
        $files = [];
        foreach ($scenario->fixtures as $pattern) {
            $matches = glob($this->root.'/'.ltrim($pattern, '/')) ?: [];
            if ([] === $matches) {
                throw new ConfigurationException(\sprintf('Scenario "%s": pattern "%s" matches no file.', $scenario->name, $pattern));
            }
            sort($matches);
            foreach ($matches as $match) {
                if (is_file($match)) {
                    $files[$match] = true;
                }
            }
        }

        return array_keys($files);
    }

    private function buildApp(string $fileName, string $file): AppDefinition
    {
        $config = $this->process(new AppConfiguration(), $this->parseYaml($file), $file);
        $name = $this->nullableString($config['name']) ?? $fileName;
        $this->assertName($name, 'app', $file);

        $connections = [];
        foreach ($this->map($config['connections']) as $connectionName => $options) {
            $this->assertName($connectionName, 'connection', $file);
            $options = $this->map($options);
            $type = $this->string($options['type']);
            unset($options['type']);
            if (!$this->handlers->has($type)) {
                $this->handlers->get($type); // throws with the list of known types
            }
            $connections[$connectionName] = new ConnectionDefinition($name, $connectionName, $type, $options);
        }

        $entities = [];
        foreach ($this->map($config['entities']) as $entityName => $entity) {
            $this->assertName($entityName, 'entity', $file);
            $entities[$entityName] = $this->buildEntity($name, $entityName, $this->map($entity), $connections, $file);
        }

        return new AppDefinition($name, $this->nullableString($config['description']), $connections, $entities);
    }

    /**
     * @param array<string, mixed>                $config
     * @param array<string, ConnectionDefinition> $connections
     */
    private function buildEntity(string $app, string $name, array $config, array $connections, string $file): EntityMapping
    {
        $context = \sprintf('%s: entity "%s.%s"', $file, $app, $name);
        $rawSteps = $this->listOfMaps($config['steps'] ?? []);
        $shorthand = array_diff_key($config, array_flip(self::ENTITY_KEYS));

        if ([] !== $rawSteps && [] !== $shorthand) {
            throw new ConfigurationException(\sprintf('%s: use either "steps" or the single-step keys (%s), not both.', $context, implode(', ', array_keys($shorthand))));
        }
        if ([] === $rawSteps) {
            if (!isset($shorthand['connection'])) {
                throw new ConfigurationException(\sprintf('%s: a "connection" (or a list of "steps") is required.', $context));
            }
            $rawSteps = [$shorthand];
        }

        $steps = [];
        foreach ($rawSteps as $i => $step) {
            $connectionName = $this->string($step['connection'] ?? '');
            $connection = $connections[$connectionName] ?? throw new ConfigurationException(\sprintf('%s: step %d uses unknown connection "%s". Known: %s.', $context, $i + 1, $connectionName, implode(', ', array_keys($connections)) ?: 'none'));
            $fields = isset($step['fields']) && [] !== $step['fields'] ? array_values(array_map($this->string(...), (array) $step['fields'])) : null;
            unset($step['connection'], $step['fields']);
            $options = $this->handlers->resolveStepOptions($connection->type, $step, \sprintf('%s, step %d', $context, $i + 1));
            $steps[] = new StepMapping($connection->id(), $fields, $options);
        }

        $mode = $this->nullableString($config['mode'] ?? null);
        $naturalKey = array_values(array_map($this->string(...), (array) ($config['natural_key'] ?? [])));
        $mapping = new EntityMapping($app, $name, $this->string($config['identifier'] ?? 'id'), $naturalKey, null === $mode ? null : WriteMode::from($mode), $steps);

        if ($mapping->mode instanceof WriteMode && $mapping->mode->needsNaturalKey() && [] === $naturalKey) {
            throw new ConfigurationException(\sprintf('%s: mode "%s" requires a "natural_key".', $context, $mapping->mode->value));
        }

        return $mapping;
    }

    /**
     * @return array<string, string> name => absolute path, sorted by name
     */
    private function files(string $directory): array
    {
        $files = [];
        foreach (glob($this->root.'/'.$directory.'/*.{yaml,yml}', \defined('GLOB_BRACE') ? \GLOB_BRACE : 0) ?: [] as $file) {
            $files[pathinfo($file, \PATHINFO_FILENAME)] = $file;
        }
        ksort($files);

        return $files;
    }

    private function parseYaml(string $file): mixed
    {
        try {
            return Yaml::parseFile($file) ?? [];
        } catch (ParseException $e) {
            throw new ConfigurationException(\sprintf('Invalid YAML in %s: %s', $file, $e->getMessage()), previous: $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function process(ConfigurationInterface $configuration, mixed $raw, string $file): array
    {
        try {
            return Arrays::stringKeyed(new Processor()->processConfiguration($configuration, [$raw]));
        } catch (ConfigException $e) {
            throw new ConfigurationException(\sprintf('Invalid %s: %s', $file, $e->getMessage()), previous: $e);
        }
    }

    private function assertName(string $name, string $kind, string $file): void
    {
        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw new ConfigurationException(\sprintf('%s: invalid %s name "%s" (letters, digits and "_" only, starting with a letter).', $file, $kind, $name));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function map(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listOfMaps(mixed $value): array
    {
        return array_values(array_map($this->map(...), \is_array($value) ? $value : []));
    }

    private function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private function nullableString(mixed $value): ?string
    {
        return null === $value ? null : $this->string($value);
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
