<?php

declare(strict_types=1);

namespace App\Core\Fixture;

use App\Core\Exception\FixtureException;
use App\Core\Value\ValueCompiler;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads fixture files (.yaml/.yml and .php) into a FixtureSet.
 *
 * YAML layout:
 *
 *     crm.customer:              # <app>.<entity>
 *       alice:                   # fixture key
 *         email: alice@example.com
 *       customer_{1..100}:       # range: 100 fixtures, {current} = 1..100
 *         email: '<unique().safeEmail()>'
 *       base (template):         # not loaded; inherited with "vip (extends base)"
 *         segment: standard
 *       vip_{1..%vips%} (extends base):   # %vips% is a scenario parameter
 *         segment: vip
 */
final readonly class FixtureLoader
{
    public function __construct(private ValueCompiler $compiler)
    {
    }

    /**
     * @param list<string>         $files      loaded in order; templates are shared between them
     * @param array<string, mixed> $parameters scenario parameters ("%name%")
     */
    public function load(array $files, array $parameters = []): FixtureSet
    {
        $context = new FixtureLoadContext($parameters);
        $set = new FixtureSet();
        foreach ($files as $file) {
            $set->merge($this->loadFile($file, $context));
        }

        return $set;
    }

    public function loadFile(string $file, ?FixtureLoadContext $context = null): FixtureSet
    {
        $builder = new FixtureBuilder($this->compiler, $file, $context);

        match (strtolower(pathinfo($file, \PATHINFO_EXTENSION))) {
            'yaml', 'yml' => $this->loadYaml($file, $builder),
            'php' => $this->loadPhp($file, $builder),
            default => throw new FixtureException(\sprintf('Unsupported fixture file "%s" (expected .yaml, .yml or .php).', $file)),
        };

        return $builder->fixtures();
    }

    private function loadYaml(string $file, FixtureBuilder $builder): void
    {
        try {
            $content = Yaml::parseFile($file, Yaml::PARSE_DATETIME | Yaml::PARSE_CUSTOM_TAGS) ?? [];
        } catch (ParseException $e) {
            throw new FixtureException(\sprintf('Invalid YAML in %s: %s', $file, $e->getMessage()), previous: $e);
        }

        $this->addArray($content, $file, $builder);
    }

    /**
     * Loads fixtures given as an array with the YAML layout.
     */
    public function loadArray(mixed $content, string $source, ?FixtureLoadContext $context = null): FixtureSet
    {
        $builder = new FixtureBuilder($this->compiler, $source, $context);
        $this->addArray($content, $source, $builder);

        return $builder->fixtures();
    }

    private function addArray(mixed $content, string $file, FixtureBuilder $builder): void
    {
        if (!\is_array($content)) {
            throw new FixtureException(\sprintf('%s: expected a map of "<app>.<entity>" to fixtures.', $file));
        }

        foreach ($content as $entity => $fixtures) {
            $entityBuilder = $builder->entity((string) $entity);
            if (!\is_array($fixtures)) {
                throw new FixtureException(\sprintf('%s: "%s" must be a map of fixture keys to fields.', $file, $entity));
            }
            foreach ($fixtures as $key => $fields) {
                if (null !== $fields && (!\is_array($fields) || array_is_list($fields) && [] !== $fields)) {
                    throw new FixtureException(\sprintf('%s: fixture "%s.%s" must be a map of fields.', $file, $entity, $key));
                }
                $normalized = [];
                foreach ($fields ?? [] as $field => $value) {
                    $normalized[(string) $field] = $value;
                }
                $entityBuilder->add((string) $key, $normalized);
            }
        }
    }

    private function loadPhp(string $file, FixtureBuilder $builder): void
    {
        $callable = (static fn (string $file): mixed => require $file)($file);
        if (!\is_callable($callable)) {
            throw new FixtureException(\sprintf('%s must return a callable receiving a %s.', $file, FixtureBuilder::class));
        }

        $callable($builder);
    }
}
