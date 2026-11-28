<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\Driver\GdThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\Driver\ImagickThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PerformanceOptimizationPaketDTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_paket_d_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            @rmdir($this->tempDir);
        }
    }

    public function testInlineSvgIconsOmitRedundantXmlnsWhilePayloadRetainsItForDomParser(): void
    {
        $registry = new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons');

        $inline = $registry->renderInlineIcon('folder', 'classic', 16, 'icons');
        self::assertStringContainsString('<svg width="16" height="16"', $inline);
        self::assertStringNotContainsString('xmlns="http://www.w3.org/2000/svg"', $inline);

        $payload = $registry->getIconSetPayload('classic');
        self::assertStringContainsString('xmlns="http://www.w3.org/2000/svg"', $payload['icons']['folder']);
    }

    public function testBrowserComponentStripsUnusedBuiltinBadgesAndDisabledCapabilityI18nGroups(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'readonly' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'permissions' => [
                        'upload' => false,
                        'delete' => false,
                        'edit_image' => false,
                        'share' => false,
                        'edit_metadata' => false,
                    ],
                    'trash' => ['enabled' => false],
                    'ui' => [
                        'show_quota' => false,
                        'keyboard_shortcuts' => false,
                    ],
                ],
                'admin' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'permissions' => [
                        'upload' => true,
                        'delete' => true,
                        'edit_image' => true,
                        'share' => true,
                        'edit_metadata' => true,
                    ],
                    'trash' => ['enabled' => true],
                    'ui' => [
                        'show_quota' => true,
                        'keyboard_shortcuts' => true,
                    ],
                ],
            ],
        );

        $fs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $factory = new class($fs) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $factory);
        $normalizer = new PathNormalizer();
        $component = new BrowserComponent(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: new DirectoryLister($registry, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), new NullMetadataStorage(), authChecker: null, hasExternalVoters: false),
            trashManager: new TrashManager($registry, $normalizer, new EventDispatcher()),
            thumbnailManager: new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()),
            zipArchiveService: new ZipArchiveService($registry, $normalizer),
            pathNormalizer: $normalizer,
            urlGenerator: $this->createStub(UrlGeneratorInterface::class),
            iconSetRegistry: new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons'),
            csrfValidator: new CsrfRequestValidator(null, false),
        );

        $component->mount('readonly', 'local', '', false, 'inline', 'classic', 'en');
        $iconPayload = $component->getIconSetJson();
        self::assertSame([], $iconPayload['badges'], 'Unused built-in folder badges should be omitted from initial SSR JSON.');
        self::assertSame([], $iconPayload['ui'], 'Built-in UI SVGs should remain omitted from SSR JSON.');

        $readonlyI18n = $component->getI18nJson();
        self::assertArrayHasKey('actions.open', $readonlyI18n);
        self::assertArrayHasKey('errors.network', $readonlyI18n);
        self::assertArrayNotHasKey('trash.title', $readonlyI18n);
        self::assertArrayNotHasKey('quota.used', $readonlyI18n);
        self::assertArrayNotHasKey('actions.ai_suggest', $readonlyI18n);
        self::assertArrayNotHasKey('modals.share_title', $readonlyI18n);
        self::assertArrayNotHasKey('modals.edit_image_title', $readonlyI18n);
        self::assertArrayNotHasKey('modals.upload_title', $readonlyI18n);
        self::assertArrayNotHasKey('shortcuts.title', $readonlyI18n);

        $component->mount('admin', 'local', '', false, 'inline', 'classic', 'en');
        $adminI18n = $component->getI18nJson();
        self::assertArrayHasKey('trash.title', $adminI18n);
        self::assertArrayHasKey('quota.used', $adminI18n);
        self::assertArrayHasKey('modals.edit_image_title', $adminI18n);
        self::assertArrayHasKey('modals.upload_title', $adminI18n);
        self::assertArrayHasKey('shortcuts.title', $adminI18n);
        self::assertGreaterThan(count($readonlyI18n) + 40, count($adminI18n));
    }

    public function testOverlaysTemplateDropsEagerModalTemplatesWhileLazyModulePreservesAboutGithubLink(): void
    {
        $root = dirname(__DIR__, 3);
        $overlays = (string) file_get_contents($root . '/templates/base/parts/_overlays.html.twig');
        self::assertStringNotContainsString('shortcutsTemplate', $overlays);
        self::assertStringNotContainsString('aboutTemplate', $overlays);

        $crudModule = (string) file_get_contents($root . '/assets/js/crud_modals_module.js');
        self::assertStringContainsString('https://github.com/LiveUX/file-manager-bundle', $crudModule);
    }
}
