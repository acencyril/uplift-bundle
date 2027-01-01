<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Where things are. What may move is the policy, read from the UPLIFT_* environment
 * variables (see Policy), so that each server decides without a code change.
 */
final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('uplift');
        $tree->getRootNode()
            ->children()
                ->scalarNode('project_dir')->defaultValue('%kernel.project_dir%')->info('the directory holding composer.json')->end()
                ->scalarNode('report_dir')->defaultValue('%kernel.project_dir%/var/uplift')->info('where report.json and report.md are written')->end()
                ->scalarNode('php_advisories_url')->defaultValue('https://api.github.com/repos/php/php-src/security-advisories')->info('the published flaws of PHP itself, or a mirror with the same answers')->end()
                ->scalarNode('shelter_dir')->defaultValue('%kernel.project_dir%/var/uplift/shelter')->info('the copy the visitors read in read-only mode, and its switch; the web server must be able to read it')->end()
                ->scalarNode('composer')->defaultValue('composer')->info('the composer binary')->end()
                ->scalarNode('packagist_url')->defaultValue('https://repo.packagist.org')->end()
                ->scalarNode('php_releases_url')->defaultValue('https://www.php.net')->end()
                ->arrayNode('adopt_paths')
                    ->info('where uplift:adopt looks for code that could use a new feature, relative to project_dir')
                    ->scalarPrototype()->end()
                    ->defaultValue(['src'])
                ->end()
            ->end();

        return $tree;
    }
}
