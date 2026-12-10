<?php

declare(strict_types=1);

namespace App\Core\Config\Definition;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Schema of workspace/scenarios/<scenario>.yaml.
 */
final class ScenarioConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('scenario');

        $tree->getRootNode()
            ->children()
                ->scalarNode('description')->defaultNull()->end()
                ->integerNode('seed')->defaultValue(1)->info('Same seed, same data.')->end()
                ->scalarNode('locale')->defaultValue('en_US')->end()
                ->arrayNode('fixtures')
                    ->info('Glob patterns relative to the workspace root (.yaml and .php files).')
                    ->isRequired()
                    ->requiresAtLeastOneElement()
                    ->beforeNormalization()->castToArray()->end()
                    ->scalarPrototype()->end()
                ->end()
                ->enumNode('mode')->values(['insert', 'upsert', 'skip_existing'])->defaultValue('insert')->end()
                ->integerNode('batch_size')->min(1)->defaultValue(500)->end()
                ->enumNode('reference_store')
                    ->info('memory (fast) or sqlite (constant memory, for millions of fixtures)')
                    ->values(['memory', 'sqlite'])->defaultValue('memory')
                ->end()
                ->arrayNode('parameters')
                    ->info('Values for "%name%" placeholders in fixture files; override with --param name=value.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->variablePrototype()->end()
                ->end()
                ->variableNode('truncate')
                    ->info('true for every loaded entity, or a list of entity ids ("crm.customer").')
                    ->defaultFalse()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !\is_bool($v) && !(\is_array($v) && array_is_list($v) && array_filter($v, is_string(...)) === $v))
                        ->thenInvalid('"truncate" must be a boolean or a list of entity ids.')
                    ->end()
                ->end()
            ->end();

        return $tree;
    }
}
