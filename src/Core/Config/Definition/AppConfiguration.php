<?php

declare(strict_types=1);

namespace App\Core\Config\Definition;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Schema of workspace/apps/<app>.yaml.
 */
final class AppConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('app');

        $tree->getRootNode()
            ->children()
                ->scalarNode('name')->defaultNull()->info('Defaults to the file name.')->end()
                ->scalarNode('description')->defaultNull()->end()
                ->arrayNode('connections')
                    ->info('Connection structure; where they point is set per environment.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->ignoreExtraKeys(false)
                        ->children()
                            ->scalarNode('type')->isRequired()->cannotBeEmpty()->info('Handler type: dbal, rest...')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('entities')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->ignoreExtraKeys(false)
                        ->children()
                            ->scalarNode('identifier')->defaultValue('id')->end()
                            ->arrayNode('natural_key')
                                ->beforeNormalization()->castToArray()->end()
                                ->scalarPrototype()->end()
                            ->end()
                            ->enumNode('mode')->values(['insert', 'upsert', 'skip_existing', null])->defaultNull()->end()
                            ->arrayNode('steps')
                                ->arrayPrototype()
                                    ->ignoreExtraKeys(false)
                                    ->children()
                                        ->scalarNode('connection')->isRequired()->cannotBeEmpty()->end()
                                        ->arrayNode('fields')->scalarPrototype()->end()->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $tree;
    }
}
