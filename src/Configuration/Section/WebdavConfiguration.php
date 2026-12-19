<?php

namespace Photobooth\Configuration\Section;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

/**
 * WebDAV photo upload (booth FSD §8f): the server as one URL (scheme, host, port and path) and one folder
 * below it (`path`, several levels). No base folder, title, URL template or gallery page (FSD v0.88, OD15):
 * their keys in an older configuration are dropped (ignoreExtraKeys).
 */
final class WebdavConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('webdav'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultValue(false)->end()
                ->scalarNode('url')->defaultValue('')->end()
                ->scalarNode('username')->defaultValue('')->end()
                ->scalarNode('password')->defaultValue('')->end()
                ->scalarNode('path')->defaultValue('')->end()
                ->booleanNode('useForQr')->defaultValue(false)->end()
                ->scalarNode('website')->defaultValue('')->end()
                ->booleanNode('delete')->defaultValue(false)->end()
            ->end();
    }
}
