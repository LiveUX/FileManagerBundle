<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\DataCollector;

use LiveUX\FileManagerBundle\DataCollector\LiveUXHubDataCollector;
use LiveUX\FileManagerBundle\DependencyInjection\Compiler\LiveUXProfilerHubPass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class LiveUXProfilerHubTest extends TestCase
{
    public function testPassRegistersSingleHubAggregatingAllTaggedPanelsIdempotently(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('profiler', new Definition(stdClass::class));

        $container->setDefinition('collector.netgsm', (new Definition(stdClass::class))->addTag(LiveUXProfilerHubPass::PANEL_TAG, [
            'id' => 'liveux_netgsm',
            'label' => 'Netgsm',
            'template' => '@LiveUXNetgsm/data_collector/netgsm.html.twig',
            'priority' => 10,
        ]));
        $container->setDefinition('collector.fm', (new Definition(stdClass::class))->addTag(LiveUXProfilerHubPass::PANEL_TAG, [
            'id' => 'liveux_file_manager',
            'label' => 'FileManager',
            'template' => '@LiveUXFileManager/data_collector/file_manager.html.twig',
            'priority' => 40,
        ]));
        $container->setDefinition('collector.pb', (new Definition(stdClass::class))->addTag(LiveUXProfilerHubPass::PANEL_TAG, [
            'id' => 'liveux_page_builder',
            'label' => 'PageBuilder',
            'template' => '@LiveUXPageBuilder/profiler/page_builder.html.twig',
            'priority' => 30,
        ]));
        $container->setDefinition('collector.mb', (new Definition(stdClass::class))->addTag(LiveUXProfilerHubPass::PANEL_TAG, [
            'id' => 'liveux_menu_builder',
            'label' => 'MenuBuilder',
            'template' => '@LiveUXMenuBuilder/profiler/menu_builder.html.twig',
            'priority' => 20,
        ]));

        // Simulate two bundles running the pass in sequence — second pass must be a no-op.
        (new LiveUXProfilerHubPass('@LiveUXFileManager/data_collector/liveux_hub.html.twig'))->process($container);
        (new LiveUXProfilerHubPass('@LiveUXNetgsm/data_collector/liveux_hub.html.twig'))->process($container);

        self::assertTrue($container->hasDefinition(LiveUXProfilerHubPass::HUB_SERVICE_ID));
        $hubDef = $container->getDefinition(LiveUXProfilerHubPass::HUB_SERVICE_ID);
        $tags = $hubDef->getTag('data_collector');
        self::assertCount(1, $tags);
        self::assertSame('liveux', $tags[0]['id']);
        self::assertSame('@LiveUXFileManager/data_collector/liveux_hub.html.twig', $tags[0]['template']);

        /** @var list<array{id: string, label: string, template: string, priority: int}> $panels */
        $panels = $hubDef->getArgument(0);
        self::assertSame(
            ['liveux_file_manager', 'liveux_page_builder', 'liveux_menu_builder', 'liveux_netgsm'],
            array_column($panels, 'id'),
        );
    }

    public function testPassSkipsWhenProfilerServiceIsAbsent(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('collector.fm', (new Definition(stdClass::class))->addTag(LiveUXProfilerHubPass::PANEL_TAG, [
            'id' => 'liveux_file_manager',
            'label' => 'FileManager',
            'template' => '@LiveUXFileManager/data_collector/file_manager.html.twig',
            'priority' => 40,
        ]));

        (new LiveUXProfilerHubPass())->process($container);

        self::assertFalse($container->hasDefinition(LiveUXProfilerHubPass::HUB_SERVICE_ID));
    }

    public function testHubCollectorSummarizesCustomAndFallbackCollectors(): void
    {
        $hub = new LiveUXHubDataCollector([
            ['id' => 'liveux_file_manager', 'label' => 'FileManager', 'template' => '@LiveUXFileManager/data_collector/file_manager.html.twig', 'priority' => 40],
        ]);
        $hub->collect(new Request(), new Response());

        self::assertSame('liveux', $hub->getName());
        self::assertCount(1, $hub->getPanels());

        $custom = new class {
            /** @return array<string, mixed> */
            public function getLiveuxProfilerSummary(): array
            {
                return [
                    'label' => 'Netgsm',
                    'shortLabel' => 'Netgsm',
                    'version' => '1.0.0',
                    'count' => 3,
                    'badge' => '3',
                    'status' => 'error',
                    'metrics' => [
                        ['label' => 'Errors', 'value' => '1', 'status' => 'red'],
                    ],
                ];
            }
        };

        $summary = $hub->summarize($custom, 'Fallback');
        self::assertSame('Netgsm', $summary['label']);
        self::assertSame('1.0.0', $summary['version']);
        self::assertSame('error', $summary['status']);
        self::assertSame('3', $summary['badge']);
        self::assertSame([['label' => 'Errors', 'value' => '1', 'status' => 'red']], $summary['metrics']);

        $fallback = $hub->summarize(new stdClass(), 'UnknownBundle');
        self::assertSame('UnknownBundle', $fallback['label']);
        self::assertSame('normal', $fallback['status']);
        self::assertNull($fallback['badge']);
    }
}
