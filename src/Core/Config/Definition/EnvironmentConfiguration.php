<?php

declare(strict_types=1);

namespace App\Core\Config\Definition;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Schema of workspace/environments/<env>.yaml.
 */
final class EnvironmentConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('environment');

        $tree->getRootNode()
            ->children()
                ->booleanNode('production')
                    ->isRequired()
                    ->info('Must be stated explicitly. A production environment is always refused.')
                ->end()
                ->arrayNode('allowed_hosts')
                    ->info('fnmatch patterns; every connection target host must match one of them.')
                    ->isRequired()
                    ->requiresAtLeastOneElement()
                    ->scalarPrototype()->end()
                ->end()
                ->booleanNode('allow_truncate')->defaultFalse()->end()
                ->arrayNode('connections')
                    ->info('Options per connection id ("crm.db"), merged over the app file.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('id')
                    ->variablePrototype()->end()
                ->end()
            ->end();

        return $tree;
    }
}
