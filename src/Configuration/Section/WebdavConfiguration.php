<?php

namespace Photobooth\Configuration\Section;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

/**
 * WebDAV photo upload (booth FSD §8f): the FTP section's fields, with the
 * server given as one URL (scheme, host, port and path) instead of
 * type/host/port.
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
                ->scalarNode('baseFolder')->defaultValue('')->end()
                ->scalarNode('folder')->defaultValue('')->end()
                ->scalarNode('title')->defaultValue('')->end()
                ->booleanNode('useForQr')->defaultValue(false)->end()
                ->scalarNode('website')->defaultValue('')->end()
                ->scalarNode('urlTemplate')->defaultValue('%website%/%folder%/%title%')->end()
                ->booleanNode('create_webpage')->defaultValue(false)->end()
                ->scalarNode('template_location')->defaultValue('resources/template/index.php')->end()
                ->booleanNode('delete')->defaultValue(false)->end()
            ->end();
    }
}
