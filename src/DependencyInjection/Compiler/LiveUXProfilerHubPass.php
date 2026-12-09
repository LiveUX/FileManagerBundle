<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\DependencyInjection\Compiler;

use LiveUX\FileManagerBundle\DataCollector\LiveUXHubDataCollector;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Registers the shared "liveux" Web Profiler hub collector once across all installed LiveUX bundles.
 *
 * Runs before Symfony's FrameworkBundle ProfilerPass (priority 10 > 0). The first LiveUX bundle
 * to execute creates `liveux.profiler.hub_collector` aggregating every service tagged
 * `liveux.profiler_panel`; subsequent LiveUX bundles see the existing service and exit idempotently.
 */
final class LiveUXProfilerHubPass implements CompilerPassInterface
{
    public const string HUB_SERVICE_ID = 'liveux.profiler.hub_collector';
    public const string PANEL_TAG = 'liveux.profiler_panel';

    public function __construct(
        private readonly string $hubTemplate = '@LiveUXFileManager/data_collector/liveux_hub.html.twig',
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('profiler') || $container->hasDefinition(self::HUB_SERVICE_ID)) {
            return;
        }

        $panels = $this->collectPanels($container);
        if ($panels === []) {
            return;
        }

        $definition = new Definition(LiveUXHubDataCollector::class, [$panels]);
        $definition->addTag('data_collector', [
            'id' => 'liveux',
            'template' => $this->hubTemplate,
            'priority' => 250,
        ]);

        $container->setDefinition(self::HUB_SERVICE_ID, $definition);
    }

    /**
     * @return list<array{id: string, label: string, template: string, priority: int}>
     */
    private function collectPanels(ContainerBuilder $container): array
    {
        $byId = [];
        foreach ($container->findTaggedServiceIds(self::PANEL_TAG, true) as $serviceId => $tags) {
            foreach ($tags as $attrs) {
                $id = is_string($attrs['id'] ?? null) ? trim($attrs['id']) : '';
                $template = is_string($attrs['template'] ?? null) ? trim($attrs['template']) : '';
                if ($id === '' || $template === '') {
                    continue;
                }

                $label = is_string($attrs['label'] ?? null) && trim($attrs['label']) !== ''
                    ? trim($attrs['label'])
                    : $id;
                $priority = is_int($attrs['priority'] ?? null) ? $attrs['priority'] : 0;

                $byId[$id] = [
                    'id' => $id,
                    'label' => $label,
                    'template' => $template,
                    'priority' => $priority,
                ];
            }
        }

        $panels = array_values($byId);
        usort($panels, static function (array $a, array $b): int {
            if ($a['priority'] !== $b['priority']) {
                return $b['priority'] <=> $a['priority'];
            }

            return strcmp($a['label'], $b['label']);
        });

        return $panels;
    }
}
