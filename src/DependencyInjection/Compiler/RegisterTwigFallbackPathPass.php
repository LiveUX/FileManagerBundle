<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Registers the bundle's default templates directory under the `@LiveUXFileManager` namespace
 * AFTER TwigExtension loads host `twig.paths` so host app overrides (`templates/bundles/FileManagerBundle`
 * and custom `config/packages/twig.yaml` paths) always take precedence.
 */
final readonly class RegisterTwigFallbackPathPass implements CompilerPassInterface
{
    public function __construct(
        private string $templatesPath,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!is_dir($this->templatesPath) || !$container->hasDefinition('twig.loader.native_filesystem')) {
            return;
        }

        $container->getDefinition('twig.loader.native_filesystem')
            ->addMethodCall('addPath', [$this->templatesPath, 'LiveUXFileManager']);
    }
}
