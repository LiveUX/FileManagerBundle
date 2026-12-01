<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use FilesystemIterator;
use LiveUX\FileManagerBundle\AI\AssetEnricherInterface;
use LiveUX\FileManagerBundle\AI\AssetEnrichmentResult;
use LiveUX\FileManagerBundle\Bridge\SymfonyAI\SymfonyAiAssetEnricher;
use LiveUX\FileManagerBundle\Config\ChainConfigProvider;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\ThumbnailController;
use LiveUX\FileManagerBundle\DependencyInjection\Compiler\DetectExternalVotersPass;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\DeferredEnrichmentTerminateListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\EventListener\ThumbnailCleanupListener;
use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\FileOperationsService;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\Driver\GdThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\Driver\ImagickThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;
use stdClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class PerformanceRound16BackendTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_r16_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $file */
        foreach ($it as $file) {
            if ($file->isDir() && !$file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($this->tempDir);
    }

    public function testMetadataSyncListenerEliminatesHostKernelRequestAndDefersViaRequestStackLazily(): void
    {
        $subscribed = MetadataSyncListener::getSubscribedEvents();
        self::assertArrayNotHasKey(KernelEvents::REQUEST, $subscribed, 'MetadataSyncListener must not subscribe to kernel.request');
        self::assertArrayNotHasKey(KernelEvents::TERMINATE, $subscribed, 'MetadataSyncListener must delegate kernel.terminate to DeferredEnrichmentTerminateListener');
        self::assertArrayNotHasKey('console.terminate', $subscribed, 'MetadataSyncListener must delegate console.terminate to DeferredEnrichmentTerminateListener');

        $terminateSubscribed = DeferredEnrichmentTerminateListener::getSubscribedEvents();
        self::assertArrayHasKey(KernelEvents::TERMINATE, $terminateSubscribed);

        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'meta_lazy';
        mkdir($root, 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'photo.jpg', "\xFF\xD8\xFF\xE0" . str_repeat('a', 64));

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root]],
            profiles: [
                'no_ai' => ['volumes' => ['local'], 'security' => ['voter_enabled' => false]],
                'with_ai' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'ai' => ['enabled' => true, 'auto_enrich_on_upload' => true],
                ],
            ],
        );
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()));
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'meta_r16.json');

        $enrichCalls = 0;
        $enricher = new class($enrichCalls) implements AssetEnricherInterface {
            public function __construct(private int &$calls)
            {
            }

            public function supports(string $mimeType): bool
            {
                return str_starts_with($mimeType, 'image/');
            }

            /** @param array<string, mixed> $context */
            public function enrich(string $localFilePath, string $mimeType, string $locale = 'en', array $context = []): AssetEnrichmentResult
            {
                ++$this->calls;

                return new AssetEnrichmentResult(alt: 'Lazy Alt');
            }
        };

        $resolvedIds = [];
        $locator = $this->createSpyLocator([
            'metadataStorage' => static fn (): JsonFileMetadataStorage => $metaStorage,
            'enrichmentService' => static fn (): AssetEnrichmentService => new AssetEnrichmentService(
                volumeRegistry: $registry,
                pathNormalizer: new PathNormalizer(),
                metadataStorage: $metaStorage,
                cacheManager: new DirectoryCacheManager(null),
                enricher: $enricher,
            ),
            'volumeRegistry' => static fn (): VolumeRegistry => $registry,
        ], $resolvedIds);

        $requestStack = new RequestStack();
        $listener = new MetadataSyncListener(null, null, null, $requestStack, $locator);
        $terminateListener = new DeferredEnrichmentTerminateListener($listener);

        // 1. Terminate with no pending enrichments must instantiate ZERO lazy services
        $terminateListener->onTerminate();
        self::assertSame([], $resolvedIds, 'onTerminate() with empty queue must instantiate 0 heavy services');

        // 2. Upload on profile with auto_enrich_on_upload=false must instantiate ZERO lazy services
        $noAiProfile = $config->getProfile('no_ai');
        $vol = $registry->getVolumeForProfile($noAiProfile, 'local');
        $listener->onFileUploaded(new FileUploadedEvent($noAiProfile, $vol, 'photo.jpg', 'local::photo.jpg', 68, 'image/jpeg'));
        self::assertSame([], $resolvedIds, 'Upload without auto-enrich must instantiate 0 heavy services');

        // 3. Upload during active main HTTP request (RequestStack) defers to DeferredEnrichmentTerminateListener::onTerminate()
        $requestStack->push(Request::create('/upload', 'POST'));
        $aiProfile = $config->getProfile('with_ai');
        $listener->onFileUploaded(new FileUploadedEvent($aiProfile, $vol, 'photo.jpg', 'local::photo.jpg', 68, 'image/jpeg'));
        self::assertSame(0, $enrichCalls, 'HTTP upload must defer enrichment via RequestStack without kernel.request subscriber');

        $terminateListener->onTerminate();
        self::assertSame(1, $enrichCalls, 'DeferredEnrichmentTerminateListener::onTerminate() must execute queued enrichment');

        // 4. Upload in CLI (empty RequestStack) runs enrichment inline immediately
        $requestStack->pop();
        $metaStorage->delete('local::photo.jpg');
        $listener->onFileUploaded(new FileUploadedEvent($aiProfile, $vol, 'photo.jpg', 'local::photo.jpg', 68, 'image/jpeg'));
        self::assertSame(2, $enrichCalls, 'CLI upload (no main request) must execute enrichment inline');
    }

    public function testDetectExternalVotersPassPrunesMetadataTerminateThumbnailAndCacheListeners(): void
    {
        $pass = new DetectExternalVotersPass();

        // Case 1: Default config (metadata enabled, auto-enrich disabled, thumbnails enabled, cache enabled)
        $c1 = $this->createStaticYamlContainer(
            defaults: ['metadata' => ['enabled' => true, 'driver' => 'json_file'], 'cache' => ['enabled' => true]],
            profiles: ['default' => ['ai' => ['enabled' => false, 'auto_enrich_on_upload' => false]]],
        );
        $pass->process($c1);
        self::assertFalse($c1->getDefinition(DeferredEnrichmentTerminateListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c1->getDefinition(MetadataSyncListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c1->getDefinition(ThumbnailCleanupListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c1->getDefinition(CacheInvalidationListener::class)->hasTag('kernel.event_subscriber'));

        // Case 2: All disabled (metadata none, auto-enrich off, thumbnails disabled / driver=none, cache disabled)
        $c2 = $this->createStaticYamlContainer(
            defaults: [
                'metadata' => ['enabled' => true, 'driver' => 'none'],
                'cache' => ['enabled' => false],
            ],
            profiles: [
                'p1' => ['thumbnail' => ['enabled' => false]],
                'p2' => ['thumbnail' => ['enabled' => true, 'driver' => 'none']],
            ],
        );
        $pass->process($c2);
        self::assertFalse($c2->getDefinition(DeferredEnrichmentTerminateListener::class)->hasTag('kernel.event_subscriber'));
        self::assertFalse($c2->getDefinition(MetadataSyncListener::class)->hasTag('kernel.event_subscriber'));
        self::assertFalse($c2->getDefinition(ThumbnailCleanupListener::class)->hasTag('kernel.event_subscriber'));
        self::assertFalse($c2->getDefinition(CacheInvalidationListener::class)->hasTag('kernel.event_subscriber'));

        // Case 3: Per-profile overrides re-enable auto-enrich (when metadata is active), thumbnails, and cache -> all kept!
        $c3 = $this->createStaticYamlContainer(
            defaults: [
                'metadata' => ['enabled' => true, 'driver' => 'json_file'],
                'ai' => ['enabled' => false, 'auto_enrich_on_upload' => false],
                'cache' => ['enabled' => false],
            ],
            profiles: [
                'p1' => [
                    'ai' => ['enabled' => true, 'auto_enrich_on_upload' => true],
                    'thumbnail' => ['enabled' => true, 'driver' => 'auto'],
                    'cache' => ['enabled' => true],
                ],
            ],
        );
        $pass->process($c3);
        self::assertTrue($c3->getDefinition(DeferredEnrichmentTerminateListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c3->getDefinition(MetadataSyncListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c3->getDefinition(ThumbnailCleanupListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c3->getDefinition(CacheInvalidationListener::class)->hasTag('kernel.event_subscriber'));

        // Case 3b: When metadata.driver is 'none', auto-enrich cannot persist -> both metadata & terminate listeners are pruned!
        $c3b = $this->createStaticYamlContainer(
            defaults: [
                'metadata' => ['enabled' => true, 'driver' => 'none'],
                'cache' => ['enabled' => false],
            ],
            profiles: [
                'p1' => [
                    'ai' => ['enabled' => true, 'auto_enrich_on_upload' => true],
                ],
            ],
        );
        $pass->process($c3b);
        self::assertFalse($c3b->getDefinition(DeferredEnrichmentTerminateListener::class)->hasTag('kernel.event_subscriber'));
        self::assertFalse($c3b->getDefinition(MetadataSyncListener::class)->hasTag('kernel.event_subscriber'));

        // Case 4: Custom ConfigProviderInterface registered -> NOTHING pruned (fail-safe)
        $c4 = $this->createStaticYamlContainer(
            defaults: ['metadata' => ['enabled' => false], 'cache' => ['enabled' => false]],
            profiles: ['p1' => ['thumbnail' => ['enabled' => false]]],
            customProvider: true,
        );
        $pass->process($c4);
        self::assertTrue($c4->getDefinition(DeferredEnrichmentTerminateListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c4->getDefinition(MetadataSyncListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c4->getDefinition(ThumbnailCleanupListener::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($c4->getDefinition(CacheInvalidationListener::class)->hasTag('kernel.event_subscriber'));
    }

    public function testSymfonyAiAssetEnricherDefersPlatformInstantiationAndFileOperationsSkipsThumbnailManager(): void
    {
        // 1. SymfonyAiAssetEnricher accepts a lazy PSR-11 locator without invoking get() during construction or supports()
        $resolved = [];
        $locator = $this->createSpyLocator([
            'platform' => static fn (): object => new stdClass(),
        ], $resolved);
        $enricher = new SymfonyAiAssetEnricher(null, 'gpt-4o-mini', $locator);
        $enricher->supports('image/jpeg');
        self::assertSame([], $resolved, 'SymfonyAiAssetEnricher::supports() must never instantiate PlatformInterface');

        // 2. config/services.php wires FileOperationsService::$thumbnailManager => null
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.project_dir', $this->tempDir);
        $builder->setParameter('kernel.secret', 'test-secret');
        $builder->setParameter('kernel.debug', false);

        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[]]);
        $loader = new PhpFileLoader($builder, new FileLocator(dirname(__DIR__, 3) . '/config'));
        $instanceof = [];
        $configurator = new ContainerConfigurator($builder, $loader, $instanceof, dirname(__DIR__, 3) . '/src/FileManagerBundle.php', 'FileManagerBundle.php');

        (new FileManagerBundle())->loadExtension($config, $configurator, $builder);

        $opsDef = $builder->getDefinition(FileOperationsService::class);
        self::assertNull($opsDef->getArgument('$thumbnailManager'));
        self::assertTrue($builder->hasDefinition(DeferredEnrichmentTerminateListener::class));
        self::assertNull($builder->getDefinition(MetadataSyncListener::class)->getArgument('$metadataStorage'));
        self::assertNull($builder->getDefinition(CacheInvalidationListener::class)->getArgument('$quotaChecker'));
        self::assertNull($builder->getDefinition(CacheInvalidationListener::class)->getArgument('$duplicateDetector'));
    }

    public function testThumbnailCleanupListenerAndThumbnailControllerRespectDisabledThumbnails(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'thumbs_disabled';
        $cacheDir = $this->tempDir . DIRECTORY_SEPARATOR . 'thumb_cache';
        mkdir($root, 0775, true);
        mkdir($cacheDir, 0775, true);

        $svgContent = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><script>alert(1)</script><rect width="16" height="16"/></svg>';
        file_put_contents($root . DIRECTORY_SEPARATOR . 'logo.svg', $svgContent);

        // Minimal valid 1x1 PNG
        $pngBinary = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        self::assertIsString($pngBinary);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'dot.png', $pngBinary);

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root]],
            profiles: [
                'disabled_bool' => [
                    'volumes' => ['local'],
                    'thumbnail' => ['enabled' => false, 'on_missing_driver' => 'icon', 'cache_dir' => $cacheDir],
                    'security' => ['voter_enabled' => false, 'sanitize_svg' => true],
                ],
                'disabled_driver' => [
                    'volumes' => ['local'],
                    'thumbnail' => ['enabled' => true, 'driver' => 'none', 'on_missing_driver' => 'icon', 'cache_dir' => $cacheDir],
                    'security' => ['voter_enabled' => false, 'sanitize_svg' => true],
                ],
            ],
        );

        $normalizer = new PathNormalizer();
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()));
        $thumbManager = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver(), null, 'r16-secret');

        $profileDisabled = $config->getProfile('disabled_bool');
        $profileDriverNone = $config->getProfile('disabled_driver');
        $volume = $registry->getVolumeForProfile($profileDisabled, 'local');

        // Pre-seed stale cached raster & SVG files in cacheDir
        $pngCanonical = $normalizer->buildCanonicalKey($volume, 'dot.png', $profileDisabled->basePath);
        $staleRasterPath = $thumbManager->getCachedPath($profileDisabled, $pngCanonical);
        mkdir(dirname($staleRasterPath), 0775, true);
        file_put_contents($staleRasterPath, 'STALE_THUMB_BYTES');

        // 1. ThumbnailCleanupListener skips profiles where thumbnail.enabled=false or driver=none
        $cleanupListener = new ThumbnailCleanupListener($thumbManager, $config, $registry, $normalizer);
        $cleanupListener->onFileDeleted(new FileDeletedEvent($profileDisabled, $volume, 'dot.png', $pngCanonical, false));
        self::assertFileExists($staleRasterPath, 'ThumbnailCleanupListener must skip profiles with thumbnail.enabled=false / driver=none');

        // 2. ThumbnailController serves sanitized SVG in-memory WITHOUT writing to cache_dir when disabled
        $controller = new ThumbnailController($config, $registry, $normalizer, $thumbManager);
        $svgRes = $controller(Request::create('/thumb', 'GET', [
            'profile' => 'disabled_bool',
            'volume' => 'local',
            'path' => 'logo.svg',
        ]));
        self::assertSame('image/svg+xml', $svgRes->headers->get('Content-Type'));
        $svgBody = (string) $svgRes->getContent();
        self::assertStringContainsString('<rect', $svgBody);
        self::assertStringNotContainsString('<script', $svgBody);

        $svgCanonical = $normalizer->buildCanonicalKey($volume, 'logo.svg', $profileDisabled->basePath);
        $cachedSvgPath = $thumbManager->getCachedSvgPath($profileDisabled, $svgCanonical);
        self::assertFileDoesNotExist($cachedSvgPath, 'Disabled thumbnails must not write sanitized SVGs to thumbnail.cache_dir');

        // 3. ThumbnailController must NOT serve stale cached raster file from disk when disabled (on_missing_driver=icon -> 404)
        $notFoundThrown = false;
        try {
            $controller(Request::create('/thumb', 'GET', [
                'profile' => 'disabled_driver',
                'volume' => 'local',
                'path' => 'dot.png',
            ]));
        } catch (NotFoundHttpException) {
            $notFoundThrown = true;
        }
        self::assertTrue($notFoundThrown, 'ThumbnailController must ignore stale cached raster thumbnails when driver=none / enabled=false');
    }

    public function testCaptureWriteTokenAndCacheInvalidationListenerSkipDisabledFeatures(): void
    {
        // 1. DirectoryCacheManager::captureWriteToken() makes ZERO cache.app calls when cache disabled or TTL=0
        $explodingPool = $this->createExplodingCachePool();
        $disabledCacheManager = new DirectoryCacheManager($explodingPool);

        $disabledProfile = $this->createProfile(['cache' => ['enabled' => false, 'ttl' => 3600]]);
        $zeroTtlProfile = $this->createProfile(['cache' => ['enabled' => true, 'ttl' => 0]]);

        $t1 = $disabledCacheManager->captureWriteToken($disabledProfile, 'local');
        self::assertSame('none', $t1['mode']);
        $t2 = $disabledCacheManager->captureWriteToken($zeroTtlProfile, 'local');
        self::assertSame('none', $t2['mode']);

        // 2. CacheInvalidationListener skips ALL cache.app writes when cache.enabled=false and no overlapping profile has cache enabled
        $normalizer = new PathNormalizer();
        $volume = new VolumeConfig('local', 'Local', 'local', 'LocalFileSystem', $this->tempDir);
        $listenerNoCache = new CacheInvalidationListener($disabledCacheManager, $normalizer);
        $listenerNoCache->onMutate(new FileDeletedEvent($disabledProfile, $volume, 'a.txt', 'local::a.txt'));
        $listenerNoCache->runInBatch(static function () use ($listenerNoCache, $disabledProfile, $volume): void {
            $listenerNoCache->onMutate(new FileDeletedEvent($disabledProfile, $volume, 'b.txt', 'local::b.txt'));
        });
        self::assertSame(0, $disabledCacheManager->getInvalidationEpoch(), 'Disabled cache profile with no overlapping cached profile must perform 0 cache invalidations');

        // 3. When cache.enabled=false on triggering profile BUT an overlapping profile has cache.enabled=true, it STILL invalidates!
        $overlapConfig = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'uncached' => ['volumes' => ['local'], 'cache' => ['enabled' => false]],
                'cached_sibling' => ['volumes' => ['local'], 'cache' => ['enabled' => true, 'ttl' => 300]],
            ],
        );
        $realPool = new ArrayAdapter();
        $realCache = new DirectoryCacheManager($realPool);
        $registry = new VolumeRegistry($overlapConfig, new FlysystemStorageFactory(new DynamicPathResolver()));
        $uncachedProfile = $overlapConfig->getProfile('uncached');
        $cachedSibling = $overlapConfig->getProfile('cached_sibling');
        $localVol = $registry->getVolumeForProfile($uncachedProfile, 'local');
        $rootCanon = $normalizer->buildCanonicalKey($localVol, '', $cachedSibling->basePath);
        $scope = $realCache->resolveVolumeScopeForRoot($rootCanon);
        $realCache->put($cachedSibling, $rootCanon, ['files' => ['old.txt']], 300, $scope);
        self::assertTrue($realCache->peek($cachedSibling, $rootCanon, $scope)['hit']);

        $overlapListener = new CacheInvalidationListener($realCache, $normalizer, $overlapConfig, $registry);
        $overlapListener->onMutate(new FileDeletedEvent($uncachedProfile, $localVol, 'old.txt', $normalizer->buildCanonicalKey($localVol, 'old.txt', $uncachedProfile->basePath)));
        self::assertFalse($realCache->peek($cachedSibling, $rootCanon, $scope)['hit'], 'Overlapping cache-enabled sibling must still be invalidated');

        // 4. When quota, quota_details, and duplicate_detection are all disabled: 0 lazy instantiations and those keys are skipped
        $disabledFeaturesConfig = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir, 'cache' => ['enabled' => true, 'ttl' => 300]],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'minimal' => [
                    'volumes' => ['local'],
                    'storage_quota' => null,
                    'ui' => ['show_quota' => false, 'show_quota_details' => false],
                    'duplicate_detection' => ['enabled' => false],
                ],
            ],
        );
        $minProfile = $disabledFeaturesConfig->getProfile('minimal');
        $minRegistry = new VolumeRegistry($disabledFeaturesConfig, new FlysystemStorageFactory(new DynamicPathResolver()));
        $minVol = $minRegistry->getVolumeForProfile($minProfile, 'local');
        $minPool = new ArrayAdapter();
        $minCache = new DirectoryCacheManager($minPool);

        $quotaKey = $normalizer->buildCanonicalKey($minVol, StorageQuotaChecker::QUOTA_CACHE_KEY, $minProfile->basePath);
        $detailKey = $normalizer->buildCanonicalKey($minVol, StorageQuotaChecker::QUOTA_DETAIL_CACHE_KEY, $minProfile->basePath);
        $hashKey = $normalizer->buildCanonicalKey($minVol, '__sha256__', $minProfile->basePath);
        $hashesKey = $normalizer->buildCanonicalKey($minVol, '__sha256_hashes__', $minProfile->basePath);
        $minScope = $minCache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($minVol, '', $minProfile->basePath));
        $minCache->put($minProfile, $quotaKey, ['bytes' => 1], 300, $minScope);
        $minCache->put($minProfile, $detailKey, ['totalBytes' => 1], 300, $minScope);
        $minCache->put($minProfile, $hashKey, ['sizes' => []], 300, $minScope);
        $minCache->put($minProfile, $hashesKey, ['hashes' => []], 300, $minScope);

        $lazyFetched = [];
        $lazyLocator = $this->createSpyLocator([
            'quotaChecker' => static fn (): object => throw new RuntimeException('quotaChecker must not be instantiated'),
            'duplicateDetector' => static fn (): object => throw new RuntimeException('duplicateDetector must not be instantiated'),
        ], $lazyFetched);

        $minListener = new CacheInvalidationListener($minCache, $normalizer, $disabledFeaturesConfig, $minRegistry, null, null, $lazyLocator);
        $minListener->onMutate(new FileDeletedEvent($minProfile, $minVol, 'a.txt', $normalizer->buildCanonicalKey($minVol, 'a.txt', $minProfile->basePath)));

        self::assertSame([], $lazyFetched, 'quotaChecker and duplicateDetector must not be instantiated when disabled');
        self::assertTrue($minCache->peek($minProfile, $quotaKey, $minScope)['hit'], '__quota__ must be skipped when storage_quota is disabled');
        self::assertTrue($minCache->peek($minProfile, $detailKey, $minScope)['hit'], '__quota_detail__ must be skipped when show_quota is disabled');
        self::assertTrue($minCache->peek($minProfile, $hashKey, $minScope)['hit'], '__sha256__ must be skipped when duplicate_detection is disabled');
        self::assertTrue($minCache->peek($minProfile, $hashesKey, $minScope)['hit'], '__sha256_hashes__ must be skipped when duplicate_detection is disabled');

        // 5. Sibling sharing root WITH quota & duplicate_detection enabled MUST still have its keys invalidated!
        $siblingFeatureConfig = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir, 'cache' => ['enabled' => true, 'ttl' => 300]],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'minimal' => [
                    'volumes' => ['local'],
                    'storage_quota' => null,
                    'ui' => ['show_quota' => false, 'show_quota_details' => false],
                    'duplicate_detection' => ['enabled' => false],
                ],
                'strict_sibling' => [
                    'volumes' => ['local'],
                    'storage_quota' => '10M',
                    'duplicate_detection' => ['enabled' => true],
                ],
            ],
        );
        $sibReg = new VolumeRegistry($siblingFeatureConfig, new FlysystemStorageFactory(new DynamicPathResolver()));
        $sibPool = new ArrayAdapter();
        $sibCache = new DirectoryCacheManager($sibPool);
        $pMin = $siblingFeatureConfig->getProfile('minimal');
        $pStrict = $siblingFeatureConfig->getProfile('strict_sibling');
        $sibVol = $sibReg->getVolumeForProfile($pMin, 'local');
        $sibScope = $sibCache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($sibVol, '', $pStrict->basePath));
        $sibCache->put($pStrict, $quotaKey, ['bytes' => 100, 'capped' => false], 300, $sibScope);
        $sibCache->put($pStrict, $hashKey, ['sizes' => [10 => ['a.txt']]], 300, $sibScope);

        $sibListener = new CacheInvalidationListener($sibCache, $normalizer, $siblingFeatureConfig, $sibReg);
        $sibListener->onMutate(new FileDeletedEvent($pMin, $sibVol, 'a.txt', $normalizer->buildCanonicalKey($sibVol, 'a.txt', $pMin->basePath)));
        self::assertFalse($sibCache->peek($pStrict, $quotaKey, $sibScope)['hit'], 'Sibling with storage_quota enabled must have __quota__ invalidated');
        self::assertFalse($sibCache->peek($pStrict, $hashKey, $sibScope)['hit'], 'Sibling with duplicate_detection enabled must have __sha256__ invalidated');
    }

    public function testApiControllerAndStorageQuotaCheckerDisabledFeatureFastPaths(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'api_fast';
        mkdir($root, 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'sample.txt', 'hello');

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root, 'cache' => ['enabled' => true, 'ttl' => 300]],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root]],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'storage_quota' => null,
                    'trash' => ['enabled' => false],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
                'with_trash' => [
                    'volumes' => ['local'],
                    'storage_quota' => null,
                    'trash' => ['enabled' => true],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
            ],
        );

        $normalizer = new PathNormalizer();
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()));
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $defaultProfile = $config->getProfile('default');

        // 1. StorageQuotaChecker::adjustCachedUsedBytes() returns false immediately when storage_quota is null
        //    (and skips __quota__ cache updates; when follow-up eventCanonicalPath is provided, makes 0 cache calls)
        $quotaCheckerWithExplodingCache = new StorageQuotaChecker($registry, $normalizer, new DirectoryCacheManager($this->createExplodingCachePool()));
        self::assertFalse($quotaCheckerWithExplodingCache->adjustCachedUsedBytes($defaultProfile, 'local', 100, 'local::sample.txt'));

        // When eventCanonicalPath is null and show_quota_details is true, it invalidates __quota_detail__ and returns false
        $realQuotaChecker = new StorageQuotaChecker($registry, $normalizer, $cache);
        $vol = $registry->getVolumeForProfile($defaultProfile, 'local');
        $detailKey = $normalizer->buildCanonicalKey($vol, StorageQuotaChecker::QUOTA_DETAIL_CACHE_KEY, $defaultProfile->basePath);
        $volScope = $cache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($vol, '', $defaultProfile->basePath));
        $cache->put($defaultProfile, $detailKey, ['totalBytes' => 5], 300, $volScope);
        self::assertTrue($cache->peek($defaultProfile, $detailKey, $volScope)['hit']);
        self::assertFalse($realQuotaChecker->adjustCachedUsedBytes($defaultProfile, 'local', 100, null));
        self::assertFalse($cache->peek($defaultProfile, $detailKey, $volScope)['hit']);

        // 2. ApiController::list() does NOT instantiate quotaChecker when storage_quota is null
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturn('/fm/mock');
        $lister = new DirectoryLister($registry, $normalizer, $cache, new NullMetadataStorage());
        $trashManager = new TrashManager($registry, $normalizer, new EventDispatcher());
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trashManager, new NullMetadataStorage(), new EventDispatcher());

        $fetched = [];
        $lazyServices = $this->createSpyLocator([
            'directoryLister' => static fn (): DirectoryLister => $lister,
            'urlGenerator' => static fn (): UrlGeneratorInterface => $urlGen,
            'operations' => static fn (): FileOperationsService => $ops,
            'quotaChecker' => static fn (): object => throw new RuntimeException('quotaChecker must NOT be instantiated when storage_quota is null'),
            'trashManager' => static fn (): object => throw new RuntimeException('trashManager must NOT be instantiated when trash is disabled or force=true'),
        ], $fetched);

        $controller = new ApiController(
            configProvider: $config,
            volumeRegistry: $registry,
            cacheManager: $cache,
            pathNormalizer: $normalizer,
            csrfValidator: new CsrfRequestValidator(null, false),
            lazyServices: $lazyServices,
        );

        $listRes = $controller->list(Request::create('/api/list', 'GET', ['profile' => 'default', 'volume' => 'local']));
        $listData = json_decode((string) $listRes->getContent(), true);
        self::assertTrue($listData['ok']);
        self::assertSame([
            'enabled' => false,
            'usedBytes' => 0,
            'maxBytes' => 0,
            'remainingBytes' => 0,
            'percent' => 0,
            'usedFormatted' => '0 B',
            'maxFormatted' => '',
            'remainingFormatted' => '',
        ], $listData['quota']);
        self::assertNotContains('quotaChecker', $fetched);

        // 3. ApiController::trash() on profile with trash.enabled=true and storage_quota=null skips quotaChecker
        $trashFetched = [];
        $trashLazy = $this->createSpyLocator([
            'trashManager' => static fn (): TrashManager => $trashManager,
            'quotaChecker' => static fn (): object => throw new RuntimeException('quotaChecker must NOT be instantiated in trash() when storage_quota is null'),
        ], $trashFetched);
        $trashController = new ApiController(
            configProvider: $config,
            volumeRegistry: $registry,
            cacheManager: $cache,
            pathNormalizer: $normalizer,
            csrfValidator: new CsrfRequestValidator(null, false),
            lazyServices: $trashLazy,
        );
        $trashRes = $trashController->trash(Request::create('/api/trash', 'GET', ['profile' => 'with_trash', 'volume' => 'local']));
        $trashData = json_decode((string) $trashRes->getContent(), true);
        self::assertTrue($trashData['ok']);
        self::assertFalse($trashData['quota']['enabled']);
        self::assertSame('', $trashData['quota']['maxFormatted']);
        self::assertNotContains('quotaChecker', $trashFetched);

        // 4. ApiController::handleDelete() with trash.enabled=false executes permanently WITHOUT instantiating trashManager
        $delReq = Request::create(
            '/api/action',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['action' => 'delete', 'profile' => 'default', 'volume' => 'local', 'paths' => ['sample.txt']]),
        );
        $delRes = $controller->action($delReq);
        $delData = json_decode((string) $delRes->getContent(), true);
        self::assertTrue($delData['ok']);
        self::assertFileDoesNotExist($root . DIRECTORY_SEPARATOR . 'sample.txt');
        self::assertNotContains('trashManager', $fetched);

        // 5. ApiController::handleDelete() with trash.enabled=true AND force=true also skips trashManager instantiation
        file_put_contents($root . DIRECTORY_SEPARATOR . 'force.txt', 'bye');
        $forceDelReq = Request::create(
            '/api/action',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['action' => 'delete', 'profile' => 'with_trash', 'volume' => 'local', 'paths' => ['force.txt'], 'force' => true]),
        );
        $forceDelRes = $controller->action($forceDelReq);
        $forceDelData = json_decode((string) $forceDelRes->getContent(), true);
        self::assertTrue($forceDelData['ok']);
        self::assertFileDoesNotExist($root . DIRECTORY_SEPARATOR . 'force.txt');
        self::assertNotContains('trashManager', $fetched);
    }

    public function testPrependAssetMapperFallbackExposesOnlyExplicitSubdirectories(): void
    {
        $bundle = new FileManagerBundle();
        $method = new ReflectionMethod($bundle, 'resolveAssetMapperPaths');

        // 1. Fake bundle root WITHOUT assets/dist (contains node_modules, build.mjs, package.json + runtime subdirs)
        $fallbackRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'fake_bundle_fallback';
        mkdir($fallbackRoot . '/assets/controllers', 0775, true);
        mkdir($fallbackRoot . '/assets/js', 0775, true);
        mkdir($fallbackRoot . '/assets/styles', 0775, true);
        mkdir($fallbackRoot . '/assets/images', 0775, true);
        mkdir($fallbackRoot . '/assets/node_modules/esbuild', 0775, true);
        file_put_contents($fallbackRoot . '/assets/build.mjs', '// build');
        file_put_contents($fallbackRoot . '/assets/package.json', '{}');

        /** @var array<string, string> $fallbackPaths */
        $fallbackPaths = $method->invoke($bundle, $fallbackRoot);
        self::assertSame([
            $fallbackRoot . '/assets/controllers' => '@liveux/file-manager-bundle/controllers',
            $fallbackRoot . '/assets/js' => '@liveux/file-manager-bundle/js',
            $fallbackRoot . '/assets/styles' => '@liveux/file-manager-bundle/styles',
            $fallbackRoot . '/assets/images' => '@liveux/file-manager-bundle/images',
        ], $fallbackPaths);
        self::assertArrayNotHasKey($fallbackRoot . '/assets', $fallbackPaths);
        self::assertArrayNotHasKey($fallbackRoot . '/assets/node_modules', $fallbackPaths);

        // 2. Fake bundle root WITH assets/dist uses single dist mapping
        $distRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'fake_bundle_dist';
        mkdir($distRoot . '/assets/dist', 0775, true);
        /** @var array<string, string> $distPaths */
        $distPaths = $method->invoke($bundle, $distRoot);
        self::assertSame([
            $distRoot . '/assets/dist' => '@liveux/file-manager-bundle',
        ], $distPaths);
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $profiles
     */
    private function createStaticYamlContainer(array $defaults, array $profiles, bool $customProvider = false): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('liveux_file_manager.defaults', $defaults);
        $container->setParameter('liveux_file_manager.profiles', $profiles);
        $container->setDefinition(YamlConfigProvider::class, (new Definition(YamlConfigProvider::class))->addTag('liveux_file_manager.config_provider'));
        if ($customProvider) {
            $container->setDefinition('app.custom_config_provider', (new Definition(YamlConfigProvider::class))->addTag('liveux_file_manager.config_provider'));
        }
        $container->setDefinition(ChainConfigProvider::class, new Definition(ChainConfigProvider::class));
        $container->setAlias(ConfigProviderInterface::class, ChainConfigProvider::class);

        foreach ([
            MetadataSyncListener::class,
            DeferredEnrichmentTerminateListener::class,
            ThumbnailCleanupListener::class,
            CacheInvalidationListener::class,
        ] as $listenerClass) {
            $container->setDefinition($listenerClass, (new Definition($listenerClass))->addTag('kernel.event_subscriber'));
        }

        return $container;
    }

    /**
     * @param array<string, callable(): object> $factories
     * @param list<string>                      $resolvedIds
     */
    private function createSpyLocator(array $factories, array &$resolvedIds): ContainerInterface
    {
        return new class($factories, $resolvedIds) implements ContainerInterface {
            /**
             * @param array<string, callable(): object> $factories
             * @param list<string>                      $resolvedIds
             */
            public function __construct(
                private readonly array $factories,
                private array &$resolvedIds,
            ) {
            }

            public function get(string $id): mixed
            {
                $this->resolvedIds[] = $id;

                return ($this->factories[$id])();
            }

            public function has(string $id): bool
            {
                return isset($this->factories[$id]);
            }
        };
    }

    private function createExplodingCachePool(): CacheItemPoolInterface
    {
        return new class implements CacheItemPoolInterface {
            public function getItem(string $key): CacheItemInterface
            {
                throw new RuntimeException('Cache pool must not be called for key: ' . $key);
            }

            /** @return iterable<string, CacheItemInterface> */
            public function getItems(array $keys = []): iterable
            {
                throw new RuntimeException('Cache pool must not be called for getItems()');
            }

            public function hasItem(string $key): bool
            {
                throw new RuntimeException('Cache pool must not be called');
            }

            public function clear(): bool
            {
                throw new RuntimeException('Cache pool must not be called');
            }

            public function deleteItem(string $key): bool
            {
                throw new RuntimeException('Cache pool must not be called');
            }

            public function deleteItems(array $keys): bool
            {
                throw new RuntimeException('Cache pool must not be called');
            }

            public function save(CacheItemInterface $item): bool
            {
                throw new RuntimeException('Cache pool must not be called');
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                throw new RuntimeException('Cache pool must not be called');
            }

            public function commit(): bool
            {
                throw new RuntimeException('Cache pool must not be called');
            }
        };
    }

    public function testBrowserComponentCsrfVolumeMaxSizesRouteCacheAndCoreI18nPruning(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'browser_r16';
        mkdir($root, 0775, true);

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $root,
                    'upload_max_size' => '500M',
                ],
                'plain' => [
                    'label' => 'Plain',
                    'driver' => 'LocalFileSystem',
                    'path' => $root,
                ],
            ],
            profiles: [
                'stateless_min' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    'direct_upload' => ['enabled' => false],
                    'ui' => [
                        'show_footer' => false,
                        'allow_context_menu' => false,
                        'show_search' => false,
                        'show_type_filter' => false,
                        'show_view_toggle' => false,
                        'default_view' => 'grid',
                    ],
                ],
                'direct_no_s3' => [
                    'volumes' => ['plain'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    'direct_upload' => ['enabled' => true],
                ],
            ],
        );

        $normalizer = new PathNormalizer();
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()));
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $lister = new DirectoryLister($registry, $normalizer, $cache, new NullMetadataStorage());
        $iconReg = new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons');

        $throwingCsrf = $this->createStub(CsrfTokenManagerInterface::class);
        $throwingCsrf->method('getToken')->willThrowException(new RuntimeException('CSRF/session must not start when csrf_protection is false'));

        $generateCalls = 0;
        $ctx = new RequestContext();
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('getContext')->willReturn($ctx);
        $urlGen->method('generate')->willReturnCallback(static function (string $name) use (&$generateCalls): string {
            ++$generateCalls;

            return match ($name) {
                'liveux_file_manager_api_list' => '/_liveux-file-manager/api/list',
                'liveux_file_manager_api_tree' => '/_liveux-file-manager/api/tree',
                'liveux_file_manager_api_trash' => '/_liveux-file-manager/api/trash',
                'liveux_file_manager_api_preview_text' => '/_liveux-file-manager/api/preview-text',
                'liveux_file_manager_api_action' => '/_liveux-file-manager/api/action',
                'liveux_file_manager_upload' => '/_liveux-file-manager/upload',
                'liveux_file_manager_image_edit' => '/_liveux-file-manager/image-edit',
                'liveux_file_manager_zip' => '/_liveux-file-manager/zip',
                default => '/_liveux-file-manager/' . $name,
            };
        });

        $comp = new BrowserComponent(
            configProvider: $config,
            volumeRegistry: $registry,
            directoryLister: $lister,
            trashManager: null,
            thumbnailManager: null,
            zipArchiveService: null,
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            iconSetRegistry: $iconReg,
            csrfValidator: new CsrfRequestValidator($throwingCsrf, true),
            messageTranslator: new MessageTranslator(),
            authorizer: new FileManagerAuthorizer(null, false),
        );
        $comp->mount('stateless_min', 'local', '', false, 'modal', 'classic', 'en');

        // 1. csrf_protection=false returns '' without touching CsrfTokenManagerInterface
        self::assertSame('', $comp->getCsrfToken());

        // 2. Per-volume upload_max_size is emitted even when direct_upload.enabled=false
        $effectiveDirect = $comp->getEffectiveDirectUploadPayload();
        self::assertIsArray($effectiveDirect);
        self::assertFalse($effectiveDirect['enabled']);
        self::assertArrayHasKey('volumeMaxSizes', $effectiveDirect);
        self::assertIsArray($effectiveDirect['volumeMaxSizes']);
        self::assertSame('500M', $effectiveDirect['volumeMaxSizes']['local']['label']);

        // 3. Route URLs are canonical-elided and WeakMap-cached across renders (0 extra generate calls on 2nd call)
        $apiUrls1 = $comp->getApiUrlsForTemplate(true, true, true, false, true, true);
        self::assertSame('/_liveux-file-manager/api/list', $apiUrls1['list']);
        self::assertSame('/_liveux-file-manager', $apiUrls1['apiPrefix']);
        self::assertSame([], $apiUrls1['overrides']);
        $callsAfterFirst = $generateCalls;
        $apiUrls2 = $comp->getApiUrlsForTemplate(true, true, true, false, true, true);
        self::assertSame($apiUrls1, $apiUrls2);
        self::assertSame($callsAfterFirst, $generateCalls, 'Second render with same UrlGenerator + RequestContext must hit WeakMap cache');

        // 4. Disabled UI features prune core i18n keys cleanly (including footer.* in modal mode)
        $coreI18n = $comp->getCoreI18nJson();
        self::assertArrayNotHasKey('errors.upload_network', $coreI18n);
        self::assertArrayNotHasKey('footer.hint', $coreI18n);
        self::assertArrayNotHasKey('actions.more', $coreI18n);
        self::assertArrayNotHasKey('actions.clear_filters', $coreI18n);
        self::assertArrayNotHasKey('empty.filtered', $coreI18n);
        self::assertArrayNotHasKey('sort.field_name', $coreI18n);
        self::assertArrayNotHasKey('empty.folder_label', $coreI18n);
        self::assertArrayNotHasKey('inspector.selected_count', $coreI18n);

        // 5. direct_upload.enabled=true with 0 AwsS3 volumes and 0 custom volumeMaxSizes returns null (skips presign routes)
        $comp->mount('direct_no_s3', 'plain', '', false, 'inline', 'classic', 'en');
        self::assertNull($comp->getEffectiveDirectUploadPayload());
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createProfile(array $overrides = []): ProfileConfig
    {
        $cfg = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => array_merge(['volumes' => ['local']], $overrides)],
        );

        return $cfg->getProfile('default');
    }
}
