<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use Countable;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use IteratorAggregate;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\AI\AssetEnricherInterface;
use LiveUX\FileManagerBundle\AI\AssetEnrichmentResult;
use LiveUX\FileManagerBundle\Bridge\Doctrine\DoctrineDbalMetadataStorage;
use LiveUX\FileManagerBundle\Command\ThumbnailClearCommand;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\DataCollector\FileManagerDataCollector;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Event\FolderCreatedEvent;
use LiveUX\FileManagerBundle\Event\FolderDeletedEvent;
use LiveUX\FileManagerBundle\Event\ItemMovedEvent;
use LiveUX\FileManagerBundle\Event\TrashPurgedEvent;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Model\FileItem;
use LiveUX\FileManagerBundle\Model\FolderItem;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\AssetUsageGuardService;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\FileOperationsService;
use LiveUX\FileManagerBundle\Service\ImageOptimizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Service\RemoteUrlImporter;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\ManagedLocalScanner;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\Driver\GdThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\Driver\ImagickThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use LiveUX\FileManagerBundle\Twig\Extension\FileManagerTwigExtension;
use LiveUX\FileManagerBundle\Twig\Extension\FileManagerTwigRuntime;
use LiveUX\FileManagerBundle\Usage\AssetUsageCheckerInterface;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Traversable;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PerformanceOptimizationRound2Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_perf_r2_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testSessionLockReleaserWarmsLazyTokenBeforeSavingSession(): void
    {
        $order = [];

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects(self::once())
            ->method('getToken')
            ->willReturnCallback(static function () use (&$order): null {
                $order[] = 'getToken';

                return null;
            });

        $session = $this->createMock(SessionInterface::class);
        $session->method('isStarted')->willReturn(true);
        $session->method('getName')->willReturn('PHPSESSID');
        $session->method('getId')->willReturn('sess-existing-1');
        $session->expects(self::once())
            ->method('save')
            ->willReturnCallback(static function () use (&$order): void {
                $order[] = 'save';
            });

        $request = Request::create('/upload', 'POST');
        $request->cookies->set('PHPSESSID', 'sess-existing-1');
        $request->setSession($session);

        SessionLockReleaser::release($request, $tokenStorage);

        self::assertSame(['getToken', 'save'], $order);
    }

    public function testCsrfRequestValidatorCachesTokenPerRequestAndResets(): void
    {
        $manager = $this->createMock(CsrfTokenManagerInterface::class);
        $manager->expects(self::exactly(2))
            ->method('getToken')
            ->with(CsrfRequestValidator::TOKEN_ID)
            ->willReturnOnConsecutiveCalls(
                new CsrfToken(CsrfRequestValidator::TOKEN_ID, 'tok-1'),
                new CsrfToken(CsrfRequestValidator::TOKEN_ID, 'tok-2'),
            );

        $validator = new CsrfRequestValidator($manager, true);

        self::assertSame('tok-1', $validator->getTokenValue());
        self::assertSame('tok-1', $validator->getTokenValue());

        $validator->reset();

        self::assertSame('tok-2', $validator->getTokenValue());
    }

    public function testDirectoryCacheManagerPeekRespectsPerVolumeTtlOverride(): void
    {
        $pool = new ArrayAdapter();
        $cacheManager = new DirectoryCacheManager($pool);
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['s3' => ['label' => 'S3', 'driver' => 'AwsS3', 'cache_ttl' => 300]],
            profiles: ['default' => ['volumes' => ['s3'], 'cache' => ['enabled' => true, 'ttl' => 0], 'security' => ['voter_enabled' => false]]],
        );
        $profile = $provider->getProfile('default');

        $cacheManager->remember($profile, 's3::__cloud_deep_index__', static fn (): array => ['complete' => true, 'entries' => []], 300, 's3::');

        $withoutOverride = $cacheManager->peek($profile, 's3::__cloud_deep_index__', 's3::');
        self::assertFalse($withoutOverride['hit']);

        $withOverride = $cacheManager->peek($profile, 's3::__cloud_deep_index__', 's3::', null, 300);
        self::assertTrue($withOverride['hit']);
        self::assertIsArray($withOverride['data']);
        self::assertTrue($withOverride['data']['complete']);
    }

    public function testMetadataSyncListenerBatchesBulkTrashRelocations(): void
    {
        $metaFile = $this->tempDir . DIRECTORY_SEPARATOR . 'metadata.json';
        $storage = new JsonFileMetadataStorage($metaFile);
        $storage->save('local::docs/a.pdf', new FolderMetadata(alt: 'Doc A'));
        $storage->save('local::docs/b.pdf', new FolderMetadata(alt: 'Doc B'));

        $listener = new MetadataSyncListener($storage);
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => false]]],
        );
        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');

        $listener->runInBatch(static function () use ($listener, $profile, $volume, $storage): void {
            $listener->onFileDeleted(new FileDeletedEvent($profile, $volume, 'docs/a.pdf', 'local::docs/a.pdf', true, 'local::__trash_meta__/t1'));
            $listener->onFileDeleted(new FileDeletedEvent($profile, $volume, 'docs/b.pdf', 'local::docs/b.pdf', true, 'local::__trash_meta__/t2'));
            // Buffered until batch completes
            self::assertSame('Doc A', $storage->get('local::docs/a.pdf')->alt);
            self::assertTrue($storage->get('local::__trash_meta__/t1')->isEmpty());
        });

        self::assertTrue($storage->get('local::docs/a.pdf')->isEmpty());
        self::assertTrue($storage->get('local::docs/b.pdf')->isEmpty());
        self::assertSame('Doc A', $storage->get('local::__trash_meta__/t1')->alt);
        self::assertSame('Doc B', $storage->get('local::__trash_meta__/t2')->alt);
    }

    public function testAutoInjectDialogHostCachesRenderedSnippetAcrossResponses(): void
    {
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::exactly(3))
            ->method('render')
            ->willReturn('<div data-controller="liveux--file-manager-bundle--dialog"></div>');

        $subscriber = new AutoInjectDialogHostSubscriber($twig, true, 'default', 1050);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $dispatch = static function () use ($subscriber, $kernel): Response {
            $request = Request::create('/admin');
            $request->setLocale('en');
            $response = new Response('<html><body><h1>Hi</h1></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
            $subscriber->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

            return $response;
        };

        $r1 = $dispatch();
        $r2 = $dispatch();
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $r1->getContent());
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $r2->getContent());

        // Worker reset() clears renderedHostCache so per-request CSP nonces/tenant overrides never leak across requests.
        $subscriber->reset();
        $r3 = $dispatch();
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $r3->getContent());

        $trRequest = Request::create('/admin');
        $trRequest->setLocale('tr');
        $trResponse = new Response('<html><body><h1>Merhaba</h1></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, $trRequest, HttpKernelInterface::MAIN_REQUEST, $trResponse));
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $trResponse->getContent());
    }

    public function testBrowserComponentCompactItemsFactorOutDirAndPublicPrefixAndIconSetMinifiesSvg(): void
    {
        $subDir = $this->tempDir . DIRECTORY_SEPARATOR . 'gallery';
        mkdir($subDir, 0775, true);
        $heroPath = $subDir . DIRECTORY_SEPARATOR . 'hero.jpg';
        file_put_contents($heroPath, 'img-bytes');
        // Use a future mtime so POSIX/Linux ctime-clamping (ctime <= mtime) preserves createdAt !== lastModified
        touch($heroPath, time() + 3600);
        mkdir($subDir . DIRECTORY_SEPARATOR . 'nested', 0775, true);

        $configProvider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'public' => [
                    'label' => 'Public',
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                    'url_prefix' => '/uploads',
                    'private' => false,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['public'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($configProvider, $factory);
        $normalizer = new PathNormalizer();
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'meta.json');
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $lister = new DirectoryLister($volumeRegistry, $normalizer, $cacheManager, $metaStorage);
        $dispatcher = new EventDispatcher();
        $trash = new TrashManager($volumeRegistry, $normalizer, $dispatcher);
        $thumb = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $zip = new ZipArchiveService($volumeRegistry, $normalizer);
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static fn (string $route, array $params = []): string => '/' . $route . ($params !== [] ? '?' . http_build_query($params) : ''));

        $iconsDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'icons';
        $iconRegistry = new IconSetRegistry($iconsDir);
        $payload = $iconRegistry->getIconSetPayload('classic');
        self::assertStringNotContainsString("\n", $payload['icons']['folder']);

        $component = new BrowserComponent(
            $configProvider,
            $volumeRegistry,
            $lister,
            $trash,
            $thumb,
            $zip,
            $normalizer,
            $urlGen,
            $iconRegistry,
            new CsrfRequestValidator(),
            null,
            null,
            quotaChecker: new StorageQuotaChecker($volumeRegistry, $normalizer, $cacheManager),
        );
        $component->mount(profile: 'default', volume: 'public', path: 'gallery');

        $bases = $component->getInitialUrlBasesJson();
        self::assertSame('gallery', $bases['dir']);
        self::assertSame('/uploads', $bases['publicPrefix']);

        $listing = $component->getListing();
        $hydratedFile = null;
        foreach ($listing->items as $listedItem) {
            if ($listedItem instanceof FileItem) {
                $hydratedFile = $listedItem;
                self::assertIsInt($listedItem->createdAt, 'Deferred local createdAt must be hydrated on visible FileItem');
                self::assertGreaterThan(0, $listedItem->createdAt);
            }
        }
        self::assertNotNull($hydratedFile);

        $compact = $component->getInitialCompactItemsJson();
        self::assertCount(2, $compact);
        foreach ($compact as $row) {
            self::assertArrayNotHasKey('path', $row, 'Default child path must be omitted when reconstructible from urlBases.dir + name');
            if (($row['kind'] ?? 'file') === 'file') {
                self::assertArrayNotHasKey('url', $row, 'Default public URL must be omitted when reconstructible from urlBases.publicPrefix');
                self::assertArrayHasKey('createdAt', $row, 'Deferred local createdAt must be emitted in compact JSON when it differs from lastModified');
                self::assertSame($hydratedFile->createdAt, $row['createdAt']);
            }
        }
    }

    public function testDoctrineDbalRelocatePrefixesAndOptimisticWriteAndCustomIconCache(): void
    {
        // 1. Custom icon directory PSR-6 caching + xmlns stripping + custom override isolation
        $customIconsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'custom_icons';
        mkdir($customIconsDir, 0775, true);
        file_put_contents($customIconsDir . DIRECTORY_SEPARATOR . 'folder.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M2 6h20v12H2z"/></svg>');
        $iconsDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'icons';
        $iconPool = new ArrayAdapter();
        $iconRegistry = new IconSetRegistry($iconsDir, cachePool: $iconPool);
        $first = $iconRegistry->getIconSetPayload($customIconsDir, true);
        self::assertStringContainsString('xmlns="http://www.w3.org/2000/svg"', $iconRegistry->getIconSetPayload('classic')['icons']['folder']);
        self::assertStringNotContainsString('xmlns=', $iconRegistry->renderInlineIcon('folder', 'classic', 16, 'icons'));
        $overrides = $iconRegistry->getCustomOverrideKeySets($customIconsDir);
        self::assertSame([], $overrides['ui']);
        self::assertSame([], $overrides['badges']);
        // Fresh instance hits PSR-6 cache for custom icon directory
        $iconRegistry2 = new IconSetRegistry($iconsDir, cachePool: $iconPool);
        $second = $iconRegistry2->getIconSetPayload($customIconsDir, true);
        self::assertSame($first, $second);

        // 2. DoctrineDbalMetadataStorage::relocatePrefixes() batches relocations in 1 transaction & creates table lazily on write
        if (extension_loaded('pdo_sqlite')) {
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbStorage = new DoctrineDbalMetadataStorage($conn);
            $dbStorage->save('local::a/one.jpg', new FolderMetadata(alt: 'One'));
            $dbStorage->save('local::b/two.jpg', new FolderMetadata(alt: 'Two'));
            $dbStorage->relocatePrefixes([
                ['old' => 'local::a/one.jpg', 'new' => 'local::__trash_meta__/t1'],
                ['old' => 'local::b/two.jpg', 'new' => 'local::__trash_meta__/t2'],
            ]);
            self::assertTrue($dbStorage->get('local::a/one.jpg')->isEmpty());
            self::assertTrue($dbStorage->get('local::b/two.jpg')->isEmpty());
            self::assertSame('One', $dbStorage->get('local::__trash_meta__/t1')->alt);
            self::assertSame('Two', $dbStorage->get('local::__trash_meta__/t2')->alt);
        }
    }

    public function testRound4DoctrineDbalTuplesChainedRelocationsAndExactDeletes(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite required for DoctrineDbalMetadataStorage test.');
        }

        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbStorage = new DoctrineDbalMetadataStorage($conn);
        $dbStorage->save('local::a/doc.pdf', new FolderMetadata(alt: 'Doc A'));
        $dbStorage->save('local::exact/one.jpg', new FolderMetadata(alt: 'Exact One'));
        $dbStorage->save('local::exact/one.jpg/child.txt', new FolderMetadata(alt: 'Nested Child'));

        // Numeric tuples + chained relocation (a -> b -> c) must work cleanly without TypeError
        $dbStorage->relocatePrefixes([
            ['local::a/doc.pdf', 'local::b/doc.pdf'],
            ['local::b/doc.pdf', 'local::c/doc.pdf'],
        ]);
        self::assertTrue($dbStorage->get('local::a/doc.pdf')->isEmpty());
        self::assertTrue($dbStorage->get('local::b/doc.pdf')->isEmpty());
        self::assertSame('Doc A', $dbStorage->get('local::c/doc.pdf')->alt);

        // Exact-key deleteMany fast-path deletes ONLY the exact key, preserving any nested prefix rows
        $dbStorage->deleteMany([], ['local::exact/one.jpg']);
        self::assertTrue($dbStorage->get('local::exact/one.jpg')->isEmpty());
        self::assertSame('Nested Child', $dbStorage->get('local::exact/one.jpg/child.txt')->alt);

        // MetadataSyncListener::runInBatch() with DoctrineDbalMetadataStorage must never crash on bulk soft-delete
        $dbStorage->save('local::bulk/x.png', new FolderMetadata(alt: 'Bulk X'));
        $listener = new MetadataSyncListener($dbStorage);
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => false]]],
        );
        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');
        $listener->runInBatch(static function () use ($listener, $profile, $volume): void {
            $listener->onFileDeleted(new FileDeletedEvent($profile, $volume, 'bulk/x.png', 'local::bulk/x.png', true, 'local::__trash_meta__/tx'));
        });
        self::assertTrue($dbStorage->get('local::bulk/x.png')->isEmpty());
        self::assertSame('Bulk X', $dbStorage->get('local::__trash_meta__/tx')->alt);
    }

    public function testRound4CacheInvalidationBatchDoesNotSkipQuotaAfterTrashEviction(): void
    {
        $pool = new ArrayAdapter();
        $cacheManager = new DirectoryCacheManager($pool);
        $normalizer = new PathNormalizer();
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['local'], 'cache' => ['enabled' => true, 'ttl' => 300], 'security' => ['voter_enabled' => false]]],
        );
        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($provider, $factory);
        $quotaChecker = new StorageQuotaChecker($volumeRegistry, $normalizer, $cacheManager);
        $listener = new CacheInvalidationListener($cacheManager, $normalizer, $provider, $volumeRegistry, $quotaChecker);

        $cacheManager->remember($profile, 'local::__quota__', static fn (): array => ['bytes' => 5000, 'capped' => false], 300, 'local::');
        self::assertTrue($cacheManager->peek($profile, 'local::__quota__', 'local::')['hit']);

        // Simulate FIFO trash eviction followed by a quota-adjusted soft-delete inside one batch
        $quotaChecker->markQuotaAdjusted('local::a.jpg');
        $listener->runInBatch(static function () use ($listener, $profile, $volume): void {
            $listener->onMutate(new TrashPurgedEvent($profile, $volume, 'old.jpg', 'local::old.jpg', 1));
            $listener->onMutate(new FileDeletedEvent($profile, $volume, 'a.jpg', 'local::a.jpg', true, 'local::__trash_meta__/t1'));
        });

        self::assertFalse($cacheManager->peek($profile, 'local::__quota__', 'local::')['hit'], 'Batch containing TrashPurgedEvent must invalidate __quota__ even when another event was quota-adjusted');
    }

    public function testRound4LazyTranslatorCataloguesCompactPayloadsAndPassiveDialogHost(): void
    {
        // 1. MessageTranslator loads only the primary locale catalogue when all keys exist
        $catTr = new MessageCatalogue('tr', [MessageTranslator::DOMAIN => ['actions.save' => 'Kaydet', 'actions.cancel' => 'İptal']]);
        $catEn = new MessageCatalogue('en', [MessageTranslator::DOMAIN => ['actions.save' => 'Save', 'actions.cancel' => 'Cancel']]);
        $requestedLocales = [];
        $fakeTranslator = new class($catTr, $catEn, $requestedLocales) implements TranslatorInterface, TranslatorBagInterface {
            /** @var list<string> */
            public array $requested = [];

            public function __construct(
                private readonly MessageCatalogue $tr,
                private readonly MessageCatalogue $en,
                array &$ignored,
            ) {
                $ignored = [];
            }

            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }

            public function getLocale(): string
            {
                return 'tr';
            }

            public function getCatalogue(?string $locale = null): MessageCatalogueInterface
            {
                $loc = (string) ($locale ?? 'tr');
                $this->requested[] = $loc;

                return $loc === 'tr' ? $this->tr : $this->en;
            }

            public function getCatalogues(): array
            {
                return [$this->tr, $this->en];
            }
        };

        $msgTranslator = new MessageTranslator($fakeTranslator);
        $translated = $msgTranslator->transMany(['actions.save', 'actions.cancel'], 'tr');
        self::assertSame(['actions.save' => 'Kaydet', 'actions.cancel' => 'İptal'], $translated);
        self::assertSame(['tr'], $fakeTranslator->requested, 'Lazy catalogue resolution must not eagerly load fallback en catalogue when all keys exist in tr');

        // 2. Custom icon set deterministic cache key + BrowserComponent omits absolute dir path, tree name/parent, and compact extension/isImage
        $customIconsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'my_brand_icons';
        mkdir($customIconsDir . DIRECTORY_SEPARATOR . 'ui', 0775, true);
        file_put_contents($customIconsDir . DIRECTORY_SEPARATOR . 'ui' . DIRECTORY_SEPARATOR . 'Menu.SVG', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M3 6h18"/></svg>');
        $iconsDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'icons';
        $iconPool = new ArrayAdapter();
        $iconRegistry = new IconSetRegistry($iconsDir, cachePool: $iconPool);
        $overrides = $iconRegistry->getCustomOverrideKeySets($customIconsDir);
        self::assertArrayHasKey('menu', $overrides['ui'], 'Case-insensitive custom SVG override (Menu.SVG) must be tracked in custom override keys');

        // Editing SVG updates cached payload in-place under deterministic key (0 orphaned entries)
        $poolCountBefore = count($iconPool->getValues());
        file_put_contents($customIconsDir . DIRECTORY_SEPARATOR . 'ui' . DIRECTORY_SEPARATOR . 'Menu.SVG', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M4 8h16v2H4z"/></svg>');
        clearstatcache();
        $iconRegistry->reset();
        $updatedPayload = $iconRegistry->getIconSetPayload($customIconsDir, true);
        self::assertStringContainsString('M4 8h16v2H4z', $updatedPayload['ui']['menu']);
        self::assertSame($poolCountBefore, count($iconPool->getValues()), 'Custom icon PSR-6 key must be deterministic so edits overwrite in-place');

        $subDir = $this->tempDir . DIRECTORY_SEPARATOR . 'photos';
        mkdir($subDir . DIRECTORY_SEPARATOR . '2026', 0775, true);
        file_put_contents($subDir . DIRECTORY_SEPARATOR . 'hero.webp', 'webp');

        $configProvider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'public' => [
                    'label' => 'Public',
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                    'url_prefix' => '/uploads',
                    'private' => false,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['public'],
                    'ui' => ['icon_set' => $customIconsDir],
                    'thumbnail' => ['enabled' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($configProvider, $factory);
        $normalizer = new PathNormalizer();
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'meta_r4.json');
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $lister = new DirectoryLister($volumeRegistry, $normalizer, $cacheManager, $metaStorage);
        $dispatcher = new EventDispatcher();
        $trash = new TrashManager($volumeRegistry, $normalizer, $dispatcher);
        $thumb = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $zip = new ZipArchiveService($volumeRegistry, $normalizer);
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static fn (string $route, array $params = []): string => '/' . $route . ($params !== [] ? '?' . http_build_query($params) : ''));

        $component = new BrowserComponent(
            $configProvider,
            $volumeRegistry,
            $lister,
            $trash,
            $thumb,
            $zip,
            $normalizer,
            $urlGen,
            $iconRegistry,
            new CsrfRequestValidator(),
        );
        $component->mount(profile: 'default', volume: 'public', path: 'photos');

        $publicIconName = $component->getPublicIconSetName();
        self::assertStringNotContainsString('/', $publicIconName);
        self::assertStringNotContainsString('\\', $publicIconName);
        self::assertStringStartsWith('custom:', $publicIconName);

        $compact = $component->getInitialCompactItemsJson();
        $fileRows = array_values(array_filter($compact, static fn (array $r): bool => ($r['kind'] ?? 'file') === 'file'));
        self::assertCount(1, $fileRows);
        self::assertArrayNotHasKey('extension', $fileRows[0], 'Derivable extension must be omitted from compact SSR items');
        self::assertArrayNotHasKey('isImage', $fileRows[0], 'Derivable isImage must be omitted from compact SSR items');

        $tree = $component->getInitialTreeJson();
        self::assertNotEmpty($tree);
        foreach ($tree as $node) {
            if (is_array($node)) {
                self::assertArrayNotHasKey('name', $node, 'Redundant tree node name must be omitted');
                self::assertArrayNotHasKey('parent', $node, 'Redundant tree node parent must be omitted');
            } else {
                self::assertIsString($node, 'Plain tree folders without metadata serialize as compact path strings');
            }
        }

        // 3. FileManagerPickerType omits thumb_url when thumbnail.enabled=false on public volumes or preview=false
        $pickerType = new FileManagerPickerType($configProvider, null, $volumeRegistry, $urlGen);
        $view = new FormView();
        $form = $this->createStub(FormInterface::class);
        $resolver = new OptionsResolver();
        $pickerType->configureOptions($resolver);
        $options = $resolver->resolve(['profile' => 'default', 'preview' => true]);
        $pickerType->buildView($view, $form, $options);
        self::assertSame('', $view->vars['thumb_url'], 'Public volume with thumbnail.enabled=false must omit thumb_url');

        // 4. AutoInjectDialogHostSubscriber emits passive=true on picker pages & ignores <textarea> picker markup
        $renderedCalls = [];
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback(static function (string $tpl, array $ctx) use (&$renderedCalls): string {
            $renderedCalls[] = $ctx;

            return !empty($ctx['passive']) ? '<div data-liveux-fm-dialog-host="1"></div>' : '<div data-controller="liveux--file-manager-bundle--dialog"></div>';
        });
        $subscriber = new AutoInjectDialogHostSubscriber($twig, true, 'default', 1050);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $pickerReq = Request::create('/form');
        $pickerRes = new Response('<html><body><div data-controller="liveux--file-manager-bundle--picker"></div></body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, $pickerReq, HttpKernelInterface::MAIN_REQUEST, $pickerRes));
        self::assertStringContainsString('data-liveux-fm-dialog-host="1"', (string) $pickerRes->getContent());
        self::assertTrue((bool) ($renderedCalls[0]['passive'] ?? false));

        $textareaReq = Request::create('/docs');
        $textareaRes = new Response('<html><body><textarea><div data-controller="liveux--file-manager-bundle--picker"></div></textarea></body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, $textareaReq, HttpKernelInterface::MAIN_REQUEST, $textareaRes));
        self::assertFalse((bool) ($renderedCalls[1]['passive'] ?? true), 'Picker markup inside <textarea> must not be treated as an active picker');
    }

    public function testRound5BackendFixesAndOptimizations(): void
    {
        // 1. AutoInjectDialogHostSubscriber: >64B EasyAdmin <body> fast-path, unclosed attr/textarea safety & real picker attribute check
        $renderedCalls = [];
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback(static function (string $tpl, array $ctx) use (&$renderedCalls): string {
            $renderedCalls[] = $ctx;

            return !empty($ctx['passive']) ? '<div data-liveux-fm-dialog-host="1"></div>' : '<div data-controller="liveux--file-manager-bundle--dialog"></div>';
        });
        $subscriber = new AutoInjectDialogHostSubscriber($twig, true, 'default', 1050);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $eaBody = '<body id="ea-edit-Product" class="ea ea-edit ea-content-width-normal" data-ea-content-width="normal" data-turbo="true">';
        $eaRes = new Response('<html>' . $eaBody . '<main>Hello</main></body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/admin'), HttpKernelInterface::MAIN_REQUEST, $eaRes));
        self::assertStringContainsString('data-controller="liveux--file-manager-bundle--dialog"', (string) $eaRes->getContent());

        // Unclosed attribute after a quoted `>` must not inject before </body>
        $unclosedAttrHtml = '<html><body><div data-a="<b>" data-b="still-open</body></html>';
        $unclosedAttrRes = new Response($unclosedAttrHtml, 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/unclosed'), HttpKernelInterface::MAIN_REQUEST, $unclosedAttrRes));
        self::assertSame($unclosedAttrHtml, (string) $unclosedAttrRes->getContent());

        // Malformed </textarea x> does not close <textarea>, so trailing </body> must not receive injection
        $malformedTextareaHtml = '<html><body><textarea>fake </textarea x></body></html>';
        $malformedTextareaRes = new Response($malformedTextareaHtml, 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/ta'), HttpKernelInterface::MAIN_REQUEST, $malformedTextareaRes));
        self::assertSame($malformedTextareaHtml, (string) $malformedTextareaRes->getContent());

        // Quoted example attribute mentioning picker controller must NOT trigger passive mode
        $quotedDemoRes = new Response('<html><body><div data-demo=\'data-controller="liveux--file-manager-bundle--picker"\'></div></body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/demo'), HttpKernelInterface::MAIN_REQUEST, $quotedDemoRes));
        self::assertFalse((bool) ($renderedCalls[array_key_last($renderedCalls)]['passive'] ?? true));

        // 2. DirectoryLister::list() hybridLimit early-slices before hydrating items
        $volADir = $this->tempDir . DIRECTORY_SEPARATOR . 'vol_a';
        $volBDir = $this->tempDir . DIRECTORY_SEPARATOR . 'vol_b';
        $thumbDir = $this->tempDir . DIRECTORY_SEPARATOR . 'thumbs';
        mkdir($volADir, 0775, true);
        mkdir($volBDir, 0775, true);
        mkdir($thumbDir, 0775, true);
        for ($i = 1; $i <= 10; ++$i) {
            file_put_contents($volADir . DIRECTORY_SEPARATOR . sprintf('file_%02d.txt', $i), 'hello-' . $i);
        }
        $svgPath = $volADir . DIRECTORY_SEPARATOR . 'icon.svg';
        file_put_contents($svgPath, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6"/></svg>');

        $configProvider = new YamlConfigProvider(
            defaults: ['base_path' => $volADir],
            volumes: [
                'vol_a' => [
                    'label' => 'Vol A',
                    'driver' => 'LocalFileSystem',
                    'path' => $volADir,
                    'url_prefix' => '/uploads-a',
                    'private' => false,
                ],
                'vol_b' => [
                    'label' => 'Vol B',
                    'driver' => 'LocalFileSystem',
                    'path' => $volBDir,
                    'url_prefix' => '/uploads-b',
                    'private' => false,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['vol_a', 'vol_b'],
                    'storage_quota' => '50M',
                    'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbDir],
                    'ai' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($configProvider, $factory);
        $normalizer = new PathNormalizer();
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'meta_r5.json');
        $cachePool = new ArrayAdapter();
        $cacheManager = new DirectoryCacheManager($cachePool);
        $lister = new DirectoryLister($volumeRegistry, $normalizer, $cacheManager, $metaStorage);
        $profile = $configProvider->getProfile('default');

        $hybrid = $lister->list(
            profile: $profile,
            path: '',
            volumeName: 'vol_a',
            page: 1,
            perPage: 500,
            hybridLimit: 5,
            hybridFallbackPerPage: 2,
        );
        self::assertSame(11, $hybrid->total);
        self::assertSame(2, $hybrid->perPage);
        self::assertCount(2, $hybrid->items, 'hybridLimit must slice BEFORE hydrating all 11 items');
        self::assertSame(6, $hybrid->totalPages);

        // 3. AssetEnrichmentService::enrichAndSave(..., onlyMissing: true) short-circuits before calling enricher
        $volACfg = $volumeRegistry->getVolumeForProfile($profile, 'vol_a');
        $volBCfg = $volumeRegistry->getVolumeForProfile($profile, 'vol_b');
        $canonicalFile1 = $normalizer->buildCanonicalKey($volACfg, 'file_01.txt', $profile->basePath);
        $metaStorage->save($canonicalFile1, new FolderMetadata(
            alt: 'Existing alt',
            title: 'Existing title',
            caption: 'Existing caption',
            tags: ['tag1'],
        ));
        $enricher = $this->createMock(AssetEnricherInterface::class);
        $enricher->expects(self::never())->method('enrich');
        $enricher->method('supports')->willReturn(true);
        $enrichmentService = new AssetEnrichmentService(
            $volumeRegistry,
            $normalizer,
            $metaStorage,
            $cacheManager,
            enricher: $enricher,
        );
        $enrichedResult = $enrichmentService->enrichAndSave($profile, 'file_01.txt', 'vol_a', onlyMissing: true, skipVoter: true);
        self::assertTrue($enrichedResult->isEmpty(), 'enrichAndSave(onlyMissing: true) must return empty result without calling enricher when all fields are filled');
        $storedMeta = $metaStorage->get($canonicalFile1);
        self::assertSame('Existing alt', $storedMeta->alt);
        self::assertSame(['tag1'], $storedMeta->tags);

        // 4. ThumbnailClearCommand --orphans preserves valid cached .svg thumbnails while removing orphans
        $thumbManager = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $canonicalSvg = $normalizer->buildCanonicalKey($volACfg, 'icon.svg', $profile->basePath);
        $cachedSvgPath = $thumbManager->getCachedSvgPath($profile, $canonicalSvg);
        self::assertStringEndsWith('.svg', $cachedSvgPath);
        mkdir(dirname($cachedSvgPath), 0775, true);
        file_put_contents($cachedSvgPath, '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $orphanPath = $thumbManager->getCachedPath($profile, $volADir . DIRECTORY_SEPARATOR . 'deleted.png');
        if (!is_dir(dirname($orphanPath))) {
            mkdir(dirname($orphanPath), 0775, true);
        }
        file_put_contents($orphanPath, 'orphan');

        $scanner = new ProfileFileScanner($configProvider, $volumeRegistry, $normalizer);
        $clearCmd = new ThumbnailClearCommand($configProvider, $thumbManager, $scanner);
        $tester = new CommandTester($clearCmd);
        self::assertSame(Command::SUCCESS, $tester->execute(['--orphans' => true]));
        self::assertFileExists($cachedSvgPath, '--orphans must preserve valid cached .svg thumbnails');
        self::assertFileDoesNotExist($orphanPath, '--orphans must delete truly orphaned thumbnails');

        // 5. CacheInvalidationListener mixed batch invalidates cross-volume move target quota even when target also had a 0-byte event
        $quotaChecker = new StorageQuotaChecker($volumeRegistry, $normalizer, $cacheManager);
        self::assertSame(0, $quotaChecker->getUsedBytes($profile, $volBCfg->name));
        file_put_contents($volBDir . DIRECTORY_SEPARATOR . 'file_01.txt', str_repeat('x', 128));
        // Still cached at 0 bytes until invalidated
        self::assertSame(0, $quotaChecker->getUsedBytes($profile, $volBCfg->name));

        $listener = new CacheInvalidationListener($cacheManager, $normalizer, $configProvider, $volumeRegistry);
        $listener->runInBatch(static function () use ($listener, $profile, $volACfg, $volBCfg, $normalizer): void {
            $listener->onMutate(new FolderCreatedEvent(
                $profile,
                $volBCfg,
                'new_dir',
                $normalizer->buildCanonicalKey($volBCfg, 'new_dir', $profile->basePath),
            ));
            $listener->onMove(new ItemMovedEvent(
                $profile,
                $volACfg,
                'file_01.txt',
                $normalizer->buildCanonicalKey($volACfg, 'file_01.txt', $profile->basePath),
                $volBCfg,
                'file_01.txt',
                $normalizer->buildCanonicalKey($volBCfg, 'file_01.txt', $profile->basePath),
                false,
                false,
            ));
        });
        self::assertSame(
            128,
            $quotaChecker->getUsedBytes($profile, $volBCfg->name),
            'Mixed batch with 0-byte FolderCreatedEvent on vol_b + cross-volume move INTO vol_b must invalidate vol_b quota',
        );

        // 6. FileManagerTwigExtension::encodeJsonAttribute escapes ', <, >, & without &quot; expansion
        $encodedAttr = FileManagerTwigExtension::encodeJsonAttribute(['name' => "O'Reilly <script>&\"ok\""]);
        self::assertStringNotContainsString('&quot;', $encodedAttr);
        self::assertStringNotContainsString("'", $encodedAttr);
        self::assertStringNotContainsString('<', $encodedAttr);
        self::assertStringNotContainsString('>', $encodedAttr);
        self::assertStringNotContainsString('&', $encodedAttr);
        self::assertSame(['name' => "O'Reilly <script>&\"ok\""], json_decode($encodedAttr, true, 512, JSON_THROW_ON_ERROR));

        // 7. IconSetRegistry::loadIconMap matches custom icons case-insensitively
        $caseIconsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'case_icons';
        mkdir($caseIconsDir, 0775, true);
        file_put_contents($caseIconsDir . DIRECTORY_SEPARATOR . 'Pdf.SVG', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24"/></svg>');
        $iconReg = new IconSetRegistry(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'icons');
        $iconPayload = $iconReg->getIconSetPayload($caseIconsDir);
        self::assertArrayHasKey('pdf', $iconPayload['icons'], 'Mixed-case Pdf.SVG must resolve under lowercase key "pdf"');
    }

    public function testRound6PerformanceAndCorrectnessHardening(): void
    {
        // 1. AutoInjectDialogHostSubscriber: apostrophe fast-path, quoted tag rejection, and <template><!-- </template> --> guard
        $renderedCalls = [];
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback(static function (string $tpl, array $ctx) use (&$renderedCalls): string {
            $renderedCalls[] = $ctx;

            return '<div id="liveux-fm-dialog-host" data-passive="' . (($ctx['passive'] ?? false) ? '1' : '0') . '"></div>';
        });
        $subscriber = new AutoInjectDialogHostSubscriber($twig, true);
        $kernel = $this->createStub(HttpKernelInterface::class);

        // Apostrophe in prose must still inject right before </body>
        $apostropheRes = new Response("<html><body><p>It's working &amp; user's ready</p></body></html>", 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/apos'), HttpKernelInterface::MAIN_REQUEST, $apostropheRes));
        self::assertStringContainsString('<div id="liveux-fm-dialog-host"', (string) $apostropheRes->getContent());
        self::assertFalse((bool) ($renderedCalls[array_key_last($renderedCalls)]['passive'] ?? true));

        // HTML tag inside quoted attribute mentioning picker must NOT false-positive as active picker
        $quotedSpanHtml = '<html><body><div data-bs-content=\'<span data-controller="liveux--file-manager-bundle--picker"></span>\'></div></body></html>';
        $quotedSpanRes = new Response($quotedSpanHtml, 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/quoted-span'), HttpKernelInterface::MAIN_REQUEST, $quotedSpanRes));
        self::assertFalse((bool) ($renderedCalls[array_key_last($renderedCalls)]['passive'] ?? true), 'Quoted picker markup inside attribute must not trigger passive mode');

        // Commented </template> inside <template> must not fool the outer </body> scanner
        $tplCommentHtml = '<html><body><template><!-- </template> --></body></template></body></html>';
        $tplCommentRes = new Response($tplCommentHtml, 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/tpl-comment'), HttpKernelInterface::MAIN_REQUEST, $tplCommentRes));
        $tplOut = (string) $tplCommentRes->getContent();
        self::assertStringEndsWith("</template>\n<div id=\"liveux-fm-dialog-host\" data-passive=\"0\"></div>\n</body></html>", $tplOut);

        // 2. EasyAdmin private /download URL rewrites to /thumb when thumbnails are enabled
        $volDir = $this->tempDir . DIRECTORY_SEPARATOR . 'r6_vol';
        mkdir($volDir, 0775, true);
        $configProvider = new YamlConfigProvider(
            defaults: ['base_path' => $volDir],
            volumes: [
                'priv' => [
                    'label' => 'Private',
                    'driver' => 'LocalFileSystem',
                    'path' => $volDir,
                    'private' => true,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['priv'],
                    'thumbnail' => ['enabled' => true],
                    'trash' => ['enabled' => true, 'max_items' => 1],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static fn (string $name): string => match ($name) {
            'liveux_file_manager_thumb' => '/_liveux-file-manager/thumb',
            'liveux_file_manager_download' => '/_liveux-file-manager/download',
            default => '/' . $name,
        });
        $iconReg = new IconSetRegistry(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'icons');
        $twigRuntime = new FileManagerTwigRuntime($urlGen, $iconReg, null, $configProvider);
        $eaItem = $twigRuntime->describeFieldItem(
            '/_liveux-file-manager/download?profile=default&volume=priv&path=gallery%2Fhero.jpg&inline=1',
            'default',
            'priv',
            true,
            true,
        );
        self::assertSame('hero.jpg', $eaItem['name']);
        self::assertSame(
            '/_liveux-file-manager/thumb?profile=default&volume=priv&path=gallery%2Fhero.jpg&inline=1',
            $eaItem['imgSrc'],
            'Private /download image URLs must rewrite to /thumb in EasyAdmin listings when thumbnails are enabled',
        );

        // 3. TrashManager FIFO eviction preserves metadata of newly trashed file at reused path
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($configProvider, $factory);
        $normalizer = new PathNormalizer();
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'meta_r6.json');
        $dispatcher = new EventDispatcher();
        $trashManager = new TrashManager($volumeRegistry, $normalizer, $dispatcher, metadataStorage: $metaStorage);
        $profile = $configProvider->getProfile('default');
        $privVol = $volumeRegistry->getVolumeForProfile($profile, 'priv');

        file_put_contents($volDir . DIRECTORY_SEPARATOR . 'reuse.txt', 'v1');
        $trashManager->moveToTrash($profile, 'reuse.txt', 'priv');
        file_put_contents($volDir . DIRECTORY_SEPARATOR . 'reuse.txt', 'v2-new');
        $canonicalReuse = $normalizer->buildCanonicalKey($privVol, 'reuse.txt', $profile->basePath);
        $metaStorage->save($canonicalReuse, new FolderMetadata(alt: 'Keep Me'));
        // Trashing v2 triggers max_items=1 FIFO eviction of v1 (same originalPath = reuse.txt)
        $trashManager->moveToTrash($profile, 'reuse.txt', 'priv');
        self::assertSame('Keep Me', $metaStorage->get($canonicalReuse)->alt, 'FIFO eviction of older trash entry must not delete metadata of newly trashed reused path');

        // 4. FileOperationsService::deleteBatch deduplicates & prunes children under deleted folder
        $ops = new FileOperationsService($volumeRegistry, $normalizer, new FilenameNormalizer(), $trashManager, $metaStorage, $dispatcher);
        mkdir($volDir . DIRECTORY_SEPARATOR . 'grp', 0775, true);
        file_put_contents($volDir . DIRECTORY_SEPARATOR . 'grp' . DIRECTORY_SEPARATOR . 'child.txt', 'abc');
        $folderDeleteEvents = 0;
        $fileDeleteEvents = 0;
        $dispatcher->addListener(FolderDeletedEvent::class, static function () use (&$folderDeleteEvents): void {
            ++$folderDeleteEvents;
        });
        $dispatcher->addListener(FileDeletedEvent::class, static function () use (&$fileDeleteEvents): void {
            ++$fileDeleteEvents;
        });
        $ops->deleteBatch($profile, ['grp', 'grp/child.txt', 'grp/child.txt'], 'priv', true);
        self::assertDirectoryDoesNotExist($volDir . DIRECTORY_SEPARATOR . 'grp');
        self::assertSame(1, $folderDeleteEvents, 'deleteBatch must deduplicate and prune descendants under deleted parent folder');
        self::assertSame(0, $fileDeleteEvents, 'Pruned child file must not trigger a separate FileDeletedEvent');

        // 5. JsonFileMetadataStorage::relocatePrefixes exact:true fast-path does not touch sibling prefix
        $metaStorage->save('vol::a.jpg', new FolderMetadata(alt: 'Exact'));
        $metaStorage->save('vol::a.jpg.bak', new FolderMetadata(alt: 'Sibling'));
        $metaStorage->relocatePrefixes([['old' => 'vol::a.jpg', 'new' => 'vol::a.webp', 'exact' => true]]);
        self::assertSame('Exact', $metaStorage->get('vol::a.webp')->alt);
        self::assertSame('Sibling', $metaStorage->get('vol::a.jpg.bak')->alt);

        // 6. FileManagerDataCollector works with null ThumbnailManager (lazy profiler path)
        $collector = new FileManagerDataCollector($configProvider, null, null, null);
        $collector->collect(Request::create('/'), new Response());
        $diag = $collector->getDiagnostics();
        self::assertArrayHasKey('activeDriver', $diag);
        self::assertArrayHasKey('webp', $diag);
        self::assertContains($diag['activeDriver'], ['imagick', 'gd', 'none']);

        // 7. FileManagerPickerType variant:'input' omits previewUrlPrefix & thumbUrl
        $pickerType = new FileManagerPickerType($configProvider, null, $volumeRegistry, $urlGen);
        $view = new FormView();
        $formStub = $this->createStub(FormInterface::class);
        $pickerType->buildView($view, $formStub, [
            'profile' => 'default',
            'volume' => 'priv',
            'locale' => 'en',
            'theme' => 'bootstrap5',
            'color_scheme' => null,
            'variant' => 'input',
            'multiple' => false,
            'max_files' => 0,
            'mode' => 'modal',
            'position' => 'end',
            'mobile_mode' => '',
            'return_type' => 'url',
            'preview' => true,
            'button_label' => null,
            'placeholder' => null,
            'template' => null,
        ]);
        self::assertSame('', $view->vars['preview_url_prefix']);
        self::assertSame('', $view->vars['thumb_url']);

        // 8. BrowserComponent emits builtin marker with empty icons[] and trims Twig-only JS capabilities
        $component = new BrowserComponent(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: new DirectoryLister($volumeRegistry, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), $metaStorage, authChecker: null, hasExternalVoters: false),
            trashManager: $trashManager,
            thumbnailManager: new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()),
            zipArchiveService: new ZipArchiveService($volumeRegistry, $normalizer),
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            iconSetRegistry: $iconReg,
            csrfValidator: new CsrfRequestValidator(null, false),
        );
        $component->mount('default', 'priv', '', false, 'inline', 'classic', 'en');
        $iconJson = $component->getIconSetJson();
        self::assertSame('classic', $iconJson['builtin'] ?? null);
        self::assertSame([], $iconJson['icons']);
        $jsCaps = $component->getJsCapabilities();
        self::assertArrayNotHasKey('showNavButtons', $jsCaps);
        self::assertArrayNotHasKey('showBreadcrumbs', $jsCaps);
        self::assertArrayNotHasKey('showSettingsButton', $jsCaps);
        self::assertArrayNotHasKey('doubleClickToSelect', $jsCaps);
        self::assertArrayHasKey('cacheEnabled', $jsCaps);
    }

    public function testPerformanceRound7BackendHardeningAndOptimizations(): void
    {
        // 1. PathNormalizer::resolveConfinedLocalFile confines regular files and rejects traversal/missing files
        $volRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'r7_vol';
        mkdir($volRoot . DIRECTORY_SEPARATOR . 'docs', 0775, true);
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'guide.txt', 'hello');

        $resolved = PathNormalizer::resolveConfinedLocalFile($volRoot, 'docs/guide.txt');
        self::assertNotNull($resolved);
        self::assertFileExists($resolved);
        self::assertNull(PathNormalizer::resolveConfinedLocalFile($volRoot, '../outside.txt'));
        self::assertNull(PathNormalizer::resolveConfinedLocalFile($volRoot, 'docs/missing.txt'));
        self::assertNull(PathNormalizer::resolveConfinedLocalFile($volRoot, 'docs'));

        // 2. AutoInjectDialogHostSubscriber stays on fast-path with Stimulus `click->...` data-action attributes
        $twigStub = $this->createStub(Environment::class);
        $twigStub->method('render')->willReturn('<dialog data-liveux-fm-dialog-host="1"></dialog>');
        $subscriber = new AutoInjectDialogHostSubscriber($twigStub, true);
        $html = '<!doctype html><html><body><div data-controller="liveux--file-manager-bundle--picker" data-action="click->liveux--file-manager-bundle--picker#open"></div></body></html>';
        $response = new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        $kernelStub = $this->createStub(HttpKernelInterface::class);
        $subscriber->onKernelResponse(new ResponseEvent($kernelStub, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $response));
        $body = (string) $response->getContent();
        self::assertStringContainsString("<dialog data-liveux-fm-dialog-host=\"1\"></dialog>\n</body>", $body);

        // 3. MessageTranslator probes POSIX zh_CN before BCP-47 zh-CN so Chinese catalog resolves on first hit
        $probedLocales = [];
        $zhTranslator = new class($probedLocales) implements TranslatorInterface, TranslatorBagInterface {
            /**
             * @param list<string> $probedLocales
             */
            public function __construct(private array &$probedLocales)
            {
            }

            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }

            public function getCatalogue(?string $locale = null): MessageCatalogueInterface
            {
                $loc = $locale ?? 'en';
                $this->probedLocales[] = $loc;
                if ($loc === 'zh_CN') {
                    return new MessageCatalogue('zh_CN', [MessageTranslator::DOMAIN => ['actions.save' => '保存']]);
                }

                return new MessageCatalogue($loc, []);
            }

            public function getCatalogues(): array
            {
                return [];
            }
        };
        $msgTranslator = new MessageTranslator($zhTranslator);
        self::assertSame('保存', $msgTranslator->trans('actions.save', [], 'zh-CN'));
        self::assertSame(['zh_CN'], $probedLocales, 'zh-CN must probe POSIX zh_CN first without touching empty zh-CN catalogue');

        // 4. DirectoryLister managed-local fast-path scans nested folders, counts items, and ignores .trash
        mkdir($volRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'sub', 0775, true);
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'leaf.txt', 'x');
        mkdir($volRoot . DIRECTORY_SEPARATOR . '.trash' . DIRECTORY_SEPARATOR . 'deleted', 0775, true);
        $configProvider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $volRoot, 'private' => true],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'permissions' => [
                        'upload' => false,
                        'create_folder' => false,
                        'rename' => false,
                        'clone' => false,
                        'move' => false,
                        'copy' => false,
                        'delete' => false,
                        'edit_metadata' => false,
                        'download_zip' => false,
                        'extract_zip' => false,
                    ],
                    'trash' => ['enabled' => false],
                    'ui' => [
                        'inspector_mode' => 'hidden',
                        'show_sort' => false,
                        'show_view_toggle' => false,
                        'show_pagination' => false,
                        'show_fullscreen_button' => false,
                        'show_quota' => false,
                        'show_quota_details' => false,
                        'remember_last_dir' => false,
                        'keyboard_shortcuts' => false,
                    ],
                ],
            ],
        );
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($configProvider, $factory);
        $normalizer = new PathNormalizer();
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'r7_meta.json');
        $lister = new DirectoryLister(
            $volumeRegistry,
            $normalizer,
            new DirectoryCacheManager(new ArrayAdapter()),
            $metaStorage,
            authChecker: null,
            hasExternalVoters: false,
            storageFactory: $factory,
        );
        $profile = $configProvider->getProfile('default');
        $tree = $lister->listFullTree($profile, 'local');
        $treePaths = array_column($tree, 'path');
        self::assertSame(['docs', 'docs/sub'], $treePaths);
        self::assertSame(2, $tree[0]['itemCount'], 'docs has guide.txt + sub folder');
        self::assertSame(1, $tree[1]['itemCount'], 'docs/sub has leaf.txt');

        // 5. BrowserComponent Round 7 i18n capability pruning on minimal read-only profile
        $component = new BrowserComponent(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: $lister,
            trashManager: new TrashManager($volumeRegistry, $normalizer, new EventDispatcher()),
            thumbnailManager: new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()),
            zipArchiveService: new ZipArchiveService($volumeRegistry, $normalizer),
            pathNormalizer: $normalizer,
            urlGenerator: $this->createStub(UrlGeneratorInterface::class),
            iconSetRegistry: new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons'),
            csrfValidator: new CsrfRequestValidator(null, false),
        );
        $component->mount('default', 'local', '', false, 'inline', 'classic', 'en');
        $minimalI18n = $component->getI18nJson();
        self::assertArrayNotHasKey('actions.new_folder', $minimalI18n);
        self::assertArrayNotHasKey('actions.rename', $minimalI18n);
        self::assertArrayNotHasKey('actions.clone', $minimalI18n);
        self::assertArrayNotHasKey('actions.delete', $minimalI18n);
        self::assertArrayNotHasKey('actions.move', $minimalI18n);
        self::assertArrayNotHasKey('actions.download_zip', $minimalI18n);
        self::assertArrayNotHasKey('actions.extract_zip', $minimalI18n);
        self::assertArrayNotHasKey('actions.fullscreen', $minimalI18n);
        self::assertArrayNotHasKey('inspector.title', $minimalI18n);
        self::assertArrayHasKey('inspector.selected_count', $minimalI18n);
        self::assertArrayNotHasKey('sort.field_name', $minimalI18n);
        self::assertArrayNotHasKey('pagination.next', $minimalI18n);
        self::assertArrayNotHasKey('messages.restoring_last_dir', $minimalI18n);

        // 6. DoctrineDbalMetadataStorage::relocatePrefixes respects exact:true without colliding sibling keys
        if (extension_loaded('pdo_sqlite') && class_exists(DriverManager::class)) {
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbalStorage = new DoctrineDbalMetadataStorage($conn, 'liveux_r7_meta');
            $dbalStorage->save('local::a.jpg', new FolderMetadata(alt: 'Exact'));
            $dbalStorage->save('local::a.jpg.bak', new FolderMetadata(alt: 'Sibling'));
            $dbalStorage->relocatePrefixes([['old' => 'local::a.jpg', 'new' => 'local::a.webp', 'exact' => true]]);
            self::assertSame('Exact', $dbalStorage->get('local::a.webp')->alt);
            self::assertSame('Sibling', $dbalStorage->get('local::a.jpg.bak')->alt);
            self::assertNull($dbalStorage->get('local::a.jpg')->alt);
        }
    }

    public function testPerformanceRound8HardeningAndOptimizations(): void
    {
        // 1. Fail-closed confined local file & directory resolution
        $volRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'r8_vol';
        mkdir($volRoot . DIRECTORY_SEPARATOR . 'docs', 0775, true);
        mkdir($volRoot . DIRECTORY_SEPARATOR . '.trash', 0775, true);
        mkdir($volRoot . DIRECTORY_SEPARATOR . 'ignored_dir', 0775, true);
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'report.pdf', '%PDF-1.4 test');
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'photo.jpg', 'jpg-bytes');
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . '.trash' . DIRECTORY_SEPARATOR . 'report_trashed.pdf', '%PDF-1.4');
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'ignored_dir' . DIRECTORY_SEPARATOR . 'report_ignored.pdf', '%PDF-1.4');

        self::assertNotNull(PathNormalizer::resolveConfinedLocalFile($volRoot, 'docs/report.pdf'));
        self::assertNull(PathNormalizer::resolveConfinedLocalFile($volRoot, 'docs'));
        self::assertNull(PathNormalizer::resolveConfinedLocalFile($volRoot, "docs/report.pdf\0.txt"));
        self::assertNotNull(PathNormalizer::resolveConfinedLocalDirectory($volRoot, 'docs'));
        self::assertNotNull(PathNormalizer::resolveConfinedLocalDirectory($volRoot, ''));
        self::assertNull(PathNormalizer::resolveConfinedLocalDirectory($volRoot, 'docs/report.pdf'));
        self::assertNull(PathNormalizer::resolveConfinedLocalDirectory($volRoot, '../outside'));

        $configProvider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $volRoot,
                    'url_prefix' => '/uploads',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'ai' => ['enabled' => true],
                    'exclude_patterns' => ['/^ignored_dir$/'],
                    'thumbnail' => [
                        'enabled' => true,
                        'cache_dir' => $this->tempDir . DIRECTORY_SEPARATOR . 'r8_thumbs',
                    ],
                ],
                'nosort_grid_only' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'ui' => [
                        'show_sort' => false,
                        'show_view_toggle' => false,
                    ],
                ],
                'nosort_with_toggle' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'ui' => [
                        'show_sort' => false,
                        'show_view_toggle' => true,
                    ],
                ],
                'voter_profile' => [
                    'volumes' => ['local'],
                    'security' => [
                        'voter_enabled' => true,
                    ],
                    'permissions' => [
                        'clear_cache' => true,
                    ],
                ],
            ],
        );
        $normalizer = new PathNormalizer();
        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($configProvider, $storageFactory);

        $profile = $configProvider->getProfile('default');
        $vol = $volumeRegistry->getVolumeForProfile($profile, 'local');
        $fs = $volumeRegistry->getFilesystem($profile, 'local');
        self::assertTrue($volumeRegistry->isManagedLocalFilesystem($vol, $fs));
        self::assertNotNull($volumeRegistry->resolveManagedLocalFile($vol, $fs, 'docs/report.pdf'));
        self::assertNotNull($volumeRegistry->resolveManagedLocalDirectory($vol, $fs, 'docs'));

        // Fail-closed when filesystem is not a FlysystemStorageFactory-managed local adapter
        $unmanagedFs = $this->createStub(FilesystemOperator::class);
        self::assertFalse($volumeRegistry->isManagedLocalFilesystem($vol, $unmanagedFs));
        self::assertNull($volumeRegistry->resolveManagedLocalFile($vol, $unmanagedFs, 'docs/report.pdf'));
        self::assertNull($volumeRegistry->resolveManagedLocalDirectory($vol, $unmanagedFs, 'docs'));

        // 2. AutoInjectDialogHostSubscriber respects <script> inside <template> (never closes <template> early)
        $twigStub = $this->createStub(Environment::class);
        $twigStub->method('render')->willReturnCallback(
            static fn (string $tpl, array $ctx): string => '<div id="liveux-fm-dialog-host" data-passive="' . (($ctx['passive'] ?? false) ? '1' : '0') . '"></div>',
        );
        $voterOnlyConfig = new YamlConfigProvider(
            defaults: [],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $volRoot]],
            profiles: ['voter_only' => ['volumes' => ['local'], 'security' => ['voter_enabled' => true]]],
        );
        $subscriber = new AutoInjectDialogHostSubscriber($twigStub, true, 'voter_only', 1050, $voterOnlyConfig, null);
        $kernelStub = $this->createStub(HttpKernelInterface::class);

        // Unauthorized (voter_only + null authChecker fails closed): picker inside <template> after <script>"</template>"</script> must NOT be treated as active
        $nestedTplHtml = '<!doctype html><html><body><template><script>const x = "</template>";</script><div data-controller="liveux--file-manager-bundle--picker"></div></template></body></html>';
        $nestedResp = new Response($nestedTplHtml, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        $subscriber->onKernelResponse(new ResponseEvent($kernelStub, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $nestedResp));
        self::assertStringNotContainsString('liveux-fm-dialog-host', (string) $nestedResp->getContent());

        // Authorized: fake </body> inside <template> after <script>"</template>"</script> must NOT hijack injection offset
        $authSubscriber = new AutoInjectDialogHostSubscriber($twigStub, true);
        $bodyTplHtml = '<!doctype html><html><body><template><script>const x = "</template>";</script></body></template><main>ok</main></body></html>';
        $bodyTplResp = new Response($bodyTplHtml, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        $authSubscriber->onKernelResponse(new ResponseEvent($kernelStub, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $bodyTplResp));
        self::assertStringContainsString("<main>ok</main>\n<div id=\"liveux-fm-dialog-host\" data-passive=\"0\"></div>\n</body></html>", (string) $bodyTplResp->getContent());

        // 3. DirectoryLister managed-local fast-path, pruned local searchRecursive & single-pass hybrid serverPaginated filter
        $lister = new DirectoryLister(
            $volumeRegistry,
            $normalizer,
            new DirectoryCacheManager(new ArrayAdapter()),
            new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'r8_meta.json'),
            authChecker: null,
            hasExternalVoters: false,
        );
        $docsListing = $lister->list($profile, 'local', 'docs', page: 1, perPage: 24);
        self::assertSame(2, $docsListing->total);
        self::assertFalse($docsListing->serverPaginated);

        $hybridFiltered = $lister->list(
            $profile,
            'local',
            'docs',
            page: 1,
            perPage: 1,
            typeFilter: 'image',
            hybridLimit: 1,
            hybridFallbackPerPage: 1,
        );
        self::assertTrue($hybridFiltered->serverPaginated);
        self::assertSame(1, $hybridFiltered->total);
        self::assertCount(1, $hybridFiltered->items);
        self::assertSame('photo.jpg', $hybridFiltered->items[0]->name);

        $searchRes = $lister->searchRecursive($profile, 'local', '', 'report', 'all');
        self::assertSame(1, $searchRes->total);
        self::assertSame('docs/report.pdf', $searchRes->items[0]->path);

        // 4. ThumbnailManager::deleteCachedThumbnailIfPresent single-pass check+unlink
        $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $canonicalImg = $normalizer->buildCanonicalKey($vol, 'docs/photo.jpg', $profile->basePath);
        $cachedThumbPath = $thumbMgr->getCachedPath($profile, $canonicalImg);
        @mkdir(dirname($cachedThumbPath), 0775, true);
        file_put_contents($cachedThumbPath, 'webp-bytes');
        self::assertTrue($thumbMgr->deleteCachedThumbnailIfPresent($profile, $canonicalImg, true));
        self::assertFileExists($cachedThumbPath);
        self::assertTrue($thumbMgr->deleteCachedThumbnailIfPresent($profile, $canonicalImg, false));
        self::assertFileDoesNotExist($cachedThumbPath);
        self::assertFalse($thumbMgr->deleteCachedThumbnailIfPresent($profile, $canonicalImg, false));

        // 5. AssetEnrichmentService skips streaming unsupported file extensions via MIME pre-check
        $enricher = new class implements AssetEnricherInterface {
            public int $enrichCalls = 0;

            public function supports(string $mimeType): bool
            {
                return str_starts_with($mimeType, 'image/');
            }

            public function enrich(
                string $localFilePath,
                string $mimeType,
                string $locale = 'en',
                array $context = [],
            ): AssetEnrichmentResult {
                ++$this->enrichCalls;

                return new AssetEnrichmentResult(alt: 'ok');
            }
        };
        $enrichmentSvc = new AssetEnrichmentService(
            $volumeRegistry,
            $normalizer,
            new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'r8_meta.json'),
            new DirectoryCacheManager(new ArrayAdapter()),
            new ImageOptimizer(),
            $enricher,
        );
        $threwUnsupported = false;
        try {
            $enrichmentSvc->suggestMetadata($profile, 'docs/report.pdf', 'local', 'en');
        } catch (FileManagerException $e) {
            $threwUnsupported = $e->getTranslationKey() === 'errors.ai_unsupported_type';
        }
        self::assertTrue($threwUnsupported);
        self::assertSame(0, $enricher->enrichCalls);

        // 6. ImageOptimizer::optimizeIfEnabled accepts precomputed info cleanly
        $optimizer = new ImageOptimizer();
        $optRes = $optimizer->optimizeIfEnabled(
            $volRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'photo.jpg',
            'photo.jpg',
            'image/jpeg',
            $profile,
            [100, 100, IMAGETYPE_JPEG],
        );
        self::assertFalse($optRes['optimized']);

        // 7. IconSetRegistry cold single-file renderInlineIcon skips loading full 72-icon payload
        $coldIconReg = new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons');
        $menuSvg = $coldIconReg->renderInlineIcon('menu', 'classic', 15);
        self::assertStringContainsString('width="15" height="15" aria-hidden="true"', $menuSvg);
        self::assertStringNotContainsString('xmlns=', $menuSvg);

        // 8. BrowserComponent: show_sort=false preserves sort.field_* for list headers, Voter preserves clearCache i18n, sparse capabilities & elided builtin iconSet
        $makeComponent = fn (?AuthorizationCheckerInterface $authChecker = null): BrowserComponent => new BrowserComponent(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: $lister,
            trashManager: new TrashManager($volumeRegistry, $normalizer, new EventDispatcher()),
            thumbnailManager: $thumbMgr,
            zipArchiveService: new ZipArchiveService($volumeRegistry, $normalizer),
            pathNormalizer: $normalizer,
            urlGenerator: $this->createStub(UrlGeneratorInterface::class),
            iconSetRegistry: $coldIconReg,
            csrfValidator: new CsrfRequestValidator(null, false),
            authChecker: $authChecker,
        );

        $cToggle = $makeComponent();
        $cToggle->mount('nosort_with_toggle', 'local', '', false, 'inline', 'classic', 'en');
        $i18nToggle = $cToggle->getI18nJson();
        self::assertArrayNotHasKey('sort.title', $i18nToggle);
        self::assertArrayHasKey('sort.field_name', $i18nToggle);
        self::assertFalse($cToggle->shouldEmitIconSetJson());

        $cGridOnly = $makeComponent();
        $cGridOnly->mount('nosort_grid_only', 'local', '', false, 'inline', 'classic', 'en');
        $i18nGridOnly = $cGridOnly->getI18nJson();
        self::assertArrayNotHasKey('sort.field_name', $i18nGridOnly);

        $cDefault = $makeComponent();
        $cDefault->mount('default', 'local', '', false, 'inline', 'classic', 'en');
        $fullCaps = $cDefault->getJsCapabilities();
        $sparseCaps = $cDefault->getSparseJsCapabilities();
        self::assertLessThan(count($fullCaps), count($sparseCaps));

        $viewOnlyAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $viewOnlyAuth->method('isGranted')->willReturnCallback(
            static fn (mixed $attr): bool => $attr === 'FILE_MANAGER_VIEW',
        );
        $cVoter = $makeComponent($viewOnlyAuth);
        $cVoter->mount('voter_profile', 'local', '', false, 'inline', 'classic', 'en');
        self::assertFalse($cVoter->getJsCapabilities()['clearCache']);
        $i18nVoter = $cVoter->getI18nJson();
        self::assertArrayHasKey('settings.cache_dir', $i18nVoter);
    }

    public function testPerformanceRound9HardeningAndOptimizations(): void
    {
        $volRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'r9_vol';
        $thumbCache = $this->tempDir . DIRECTORY_SEPARATOR . 'r9_thumbs';
        mkdir($volRoot . DIRECTORY_SEPARATOR . 'docs', 0755, true);
        mkdir($volRoot . DIRECTORY_SEPARATOR . 'ignored_dir', 0755, true);
        mkdir($volRoot . DIRECTORY_SEPARATOR . '.secret_dir', 0755, true);
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'hero.jpg', 'fake-jpg');
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'spec.pdf', 'fake-pdf');
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'ignored_dir' . DIRECTORY_SEPARATOR . 'skip.txt', str_repeat('x', 2048));
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . '.secret_dir' . DIRECTORY_SEPARATOR . 'dot.txt', str_repeat('y', 2048));

        $configProvider = new YamlConfigProvider(
            defaults: [
                'theme' => 'bootstrap5',
                'base_path' => $volRoot,
            ],
            volumes: ['local' => ['driver' => 'LocalFileSystem', 'path' => $volRoot, 'url_prefix' => '/uploads']],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'storage_quota' => '10M',
                    'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCache, 'width' => 160, 'height' => 160, 'format' => 'webp'],
                    'cache' => ['enabled' => false],
                    'exclude_patterns' => ['/^ignored_dir$/'],
                    'ignore_dot_files' => true,
                    'upload_deny' => Configuration::DEFAULT_UPLOAD_DENY,
                    'share' => ['enabled' => true, 'signing_secret' => str_repeat('s', 32)],
                    'security' => ['voter_enabled' => false],
                    'permissions' => ['download' => false, 'share' => true],
                    'ui' => ['show_up_button' => false, 'show_history_buttons' => false],
                ],
                'custom_deny' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'upload_deny' => ['text/html'],
                ],
                'opt_test' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'image_optimization' => ['enabled' => true, 'max_width' => 100, 'max_height' => 100, 'convert_to_webp' => false],
                ],
            ],
        );

        $normalizer = new PathNormalizer();
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($configProvider, $factory);
        $profile = $configProvider->getProfile('default');
        $vol = $volumeRegistry->getVolumeForProfile($profile, 'local');

        // 1. ManagedLocalScanner prunes ignored & dot directories before descending + PathNormalizer precomputed root
        $fs = $volumeRegistry->getFilesystem($profile, 'local');
        $visitedFiles = [];
        $walked = ManagedLocalScanner::walk(
            $volumeRegistry,
            $normalizer,
            $vol,
            $fs,
            '',
            static fn (string $relPath, string $name): bool => $name === 'ignored_dir' || str_starts_with($name, '.'),
            static function (string $relPath, string $name, bool $isDir) use (&$visitedFiles): bool {
                if (!$isDir) {
                    $visitedFiles[] = $relPath;
                }

                return true;
            },
        );
        self::assertTrue($walked);
        sort($visitedFiles);
        self::assertSame(['docs/hero.jpg', 'docs/spec.pdf'], $visitedFiles);

        $rootReal = realpath($volRoot);
        self::assertIsString($rootReal);
        self::assertNotNull($normalizer->resolveConfinedLocalFile($volRoot, 'docs/hero.jpg', $rootReal));

        // 2. StorageQuotaChecker uses pruned managed-local walk (excludes ignored_dir & .secret_dir bytes)
        $quotaChecker = new StorageQuotaChecker($volumeRegistry, $normalizer, new DirectoryCacheManager(null));
        $summary = $quotaChecker->getQuotaSummary($profile, 'local');
        self::assertSame(16, $summary['usedBytes']);

        // 3. DirectoryLister hybrid small-folder itemCount & searchManagedLocalRecursive UTF-8 basename
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'r9_meta.json');
        $lister = new DirectoryLister(
            $volumeRegistry,
            $normalizer,
            new DirectoryCacheManager(null),
            $metaStorage,
            authChecker: null,
            hasExternalVoters: false,
        );
        $hybrid = $lister->list($profile, 'local', '', page: 1, perPage: 500, hybridLimit: 500, hybridFallbackPerPage: 24);
        self::assertCount(1, $hybrid->items);
        self::assertInstanceOf(FolderItem::class, $hybrid->items[0]);
        self::assertSame('docs', $hybrid->items[0]->name);
        self::assertSame(2, $hybrid->items[0]->itemCount);

        // 4. ThumbnailClearCommand single-pass inverted orphan cleanup + single-pass empty dir removal
        $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $canonicalImg = $normalizer->buildCanonicalKey($vol, 'docs/hero.jpg', $profile->basePath);
        $validThumbPath = $thumbMgr->getCachedPath($profile, $canonicalImg);
        $orphanShard = basename(dirname($validThumbPath)) === 'ff' ? 'fe' : 'ff';
        $orphanThumbPath = $thumbCache . DIRECTORY_SEPARATOR . $orphanShard . DIRECTORY_SEPARATOR . str_repeat('f', 32) . '.webp';
        mkdir(dirname($validThumbPath), 0755, true);
        mkdir(dirname($orphanThumbPath), 0755, true);
        file_put_contents($validThumbPath, 'valid');
        file_put_contents($orphanThumbPath, 'orphan');

        $scanner = new ProfileFileScanner($configProvider, $volumeRegistry, $normalizer);
        $clearCmd = new ThumbnailClearCommand($configProvider, $thumbMgr, $scanner);
        $tester = new CommandTester($clearCmd);
        self::assertSame(Command::SUCCESS, $tester->execute(['--orphans' => true]));
        self::assertFileExists($validThumbPath);
        self::assertFileDoesNotExist($orphanThumbPath);
        self::assertDirectoryDoesNotExist(dirname($orphanThumbPath));

        // 5. AssetUsageGuardService defers instantiating lazy checker iterable until inspect actually runs
        $instantiated = 0;
        /** @implements IteratorAggregate<int, AssetUsageCheckerInterface> */
        $lazyCheckers = new class($instantiated) implements IteratorAggregate, Countable {
            public function __construct(public int &$counter)
            {
            }

            /** @return Traversable<int, AssetUsageCheckerInterface> */
            public function getIterator(): Traversable
            {
                ++$this->counter;

                yield new class implements AssetUsageCheckerInterface {
                    public function findUsages(ProfileConfig $profile, VolumeConfig $volume, string $path, bool $isFolder = false): array
                    {
                        return [];
                    }
                };
            }

            public function count(): int
            {
                return 1;
            }
        };
        $guard = new AssetUsageGuardService($volumeRegistry, $normalizer, checkers: $lazyCheckers);
        self::assertTrue($guard->hasCheckers());
        self::assertSame(0, $instantiated, 'hasCheckers() must not materialize lazy checker services');

        // 6. BrowserComponent: lazy service_locator, actions.copied + shortcuts.up/back/forward fixes, default upload_deny elision, core i18n & compact items
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static function (string $name, array $params = []): string {
            $base = match ($name) {
                'liveux_file_manager_download' => '/_liveux-file-manager/download',
                'liveux_file_manager_thumb' => '/_liveux-file-manager/thumb',
                'liveux_file_manager_api_i18n' => '/_liveux-file-manager/api/i18n',
                default => '/_liveux-file-manager/' . $name,
            };

            return $params === [] ? $base : $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        });
        $locator = new ServiceLocator([
            'shareLinkService' => static fn (): ShareLinkService => new ShareLinkService($volumeRegistry, $normalizer, $urlGen, new UriSigner(str_repeat('s', 32))),
            'quotaChecker' => static fn (): StorageQuotaChecker => $quotaChecker,
            'usageGuardService' => static fn (): AssetUsageGuardService => $guard,
        ]);
        $dispatcher = new EventDispatcher();
        $trashMgr = new TrashManager($volumeRegistry, $normalizer, $dispatcher);
        $comp = new BrowserComponent(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: $lister,
            trashManager: $trashMgr,
            thumbnailManager: $thumbMgr,
            zipArchiveService: new ZipArchiveService($volumeRegistry, $normalizer),
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            iconSetRegistry: new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons'),
            csrfValidator: new CsrfRequestValidator(null, false),
            lazyServices: $locator,
        );
        $comp->mount('default', 'local', 'docs', false, 'inline', 'classic', 'en');
        $fullI18n = $comp->getI18nJson();
        $coreI18n = $comp->getCoreI18nJson();
        self::assertArrayHasKey('actions.copied', $fullI18n, 'actions.copied must remain when share=true even if download=false');
        self::assertArrayHasKey('shortcuts.up', $fullI18n, 'shortcuts.up must remain when keyboard shortcuts are enabled');
        self::assertArrayHasKey('shortcuts.back', $fullI18n);
        self::assertArrayHasKey('shortcuts.forward', $fullI18n);
        self::assertLessThan(count($fullI18n), count($coreI18n), 'Core SSR i18n must be dramatically smaller than full i18n');
        self::assertFalse($comp->shouldEmitUploadDeny(), 'Default 47-entry upload_deny must be elided from SSR HTML');
        self::assertNotNull($comp->getI18nUrl());

        $compactItems = $comp->getInitialCompactItemsJson();
        self::assertCount(2, $compactItems);
        self::assertArrayNotHasKey('kind', $compactItems[0], 'Compact file items must omit derivable kind=file');
        self::assertArrayNotHasKey('category', $compactItems[0], 'Compact file items must omit derivable category');

        $compCustom = clone $comp;
        $compCustom->mount('custom_deny', 'local', '', false, 'inline', 'classic', 'en');
        self::assertTrue($compCustom->shouldEmitUploadDeny(), 'Custom upload_deny must be emitted');
        self::assertArrayNotHasKey('dir', $compCustom->getCompactInitialUrlBasesJson(), 'Empty root dir must be omitted from compact URL bases');

        // 7. ApiController::i18n returns public immutable cacheable catalog + 304 ETag
        $filenameNorm = new FilenameNormalizer();
        $uploadMgr = new UploadManager($volumeRegistry, $normalizer, $filenameNorm, $dispatcher);
        $apiCtrl = new ApiController(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: $lister,
            operations: new FileOperationsService($volumeRegistry, $normalizer, $filenameNorm, $trashMgr, $metaStorage, $dispatcher),
            remoteUrlImporter: new RemoteUrlImporter($uploadMgr, $volumeRegistry, $normalizer),
            trashManager: $trashMgr,
            cacheManager: new DirectoryCacheManager(null),
            thumbnailManager: $thumbMgr,
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            twig: new Environment(new ArrayLoader([])),
            csrfValidator: new CsrfRequestValidator(null, false),
            messageTranslator: new MessageTranslator(),
        );
        $i18nRes = $apiCtrl->i18n(Request::create('/_liveux-file-manager/api/i18n?locale=en&v=0.2.0'));
        self::assertSame(Response::HTTP_OK, $i18nRes->getStatusCode());
        self::assertStringContainsString('public', (string) $i18nRes->headers->get('Cache-Control'));
        self::assertStringContainsString('immutable', (string) $i18nRes->headers->get('Cache-Control'));
        $etag = $i18nRes->getEtag();
        self::assertNotNull($etag);
        $i18n304 = $apiCtrl->i18n(Request::create('/_liveux-file-manager/api/i18n?locale=en&v=0.2.0', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => $etag]));
        self::assertSame(Response::HTTP_NOT_MODIFIED, $i18n304->getStatusCode());

        // 8. FileManagerPickerType pre-resolves labels in buildView()
        $pickerType = new FileManagerPickerType($configProvider, new MessageTranslator(), $volumeRegistry, $urlGen);
        $pickerResolver = new OptionsResolver();
        $pickerType->configureOptions($pickerResolver);
        $pickerOpts = $pickerResolver->resolve([
            'profile' => 'default',
            'volume' => 'local',
            'locale' => 'en',
            'multiple' => false,
            'variant' => 'compact',
            'preview' => true,
        ]);
        $formView = new FormView();
        $pickerType->buildView($formView, $this->createStub(FormInterface::class), $pickerOpts);
        self::assertArrayHasKey('resolved_button_label', $formView->vars);
        self::assertArrayHasKey('resolved_placeholder', $formView->vars);
        self::assertArrayHasKey('resolved_clear_label', $formView->vars);

        // 9. ImageOptimizer returns final width & height keys on optimized output (zero second getimagesize)
        if (function_exists('imagecreatetruecolor') && function_exists('imagepng')) {
            $optPngPath = $this->tempDir . DIRECTORY_SEPARATOR . 'r9_opt.png';
            $gdImg = imagecreatetruecolor(200, 100);
            self::assertNotFalse($gdImg);
            imagepng($gdImg, $optPngPath);
            $opt = (new ImageOptimizer())->optimizeIfEnabled(
                $optPngPath,
                'r9_opt.png',
                'image/png',
                $configProvider->getProfile('opt_test'),
                [200, 100, IMAGETYPE_PNG],
            );
            self::assertTrue($opt['optimized']);
            self::assertSame(100, $opt['width'] ?? null);
            self::assertSame(50, $opt['height'] ?? null);
        }
    }

    public function testPerformanceRound10HardeningAndOptimizations(): void
    {
        $volRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'r10_vol';
        mkdir($volRoot . DIRECTORY_SEPARATOR . '.internal' . DIRECTORY_SEPARATOR . 'trash', 0775, true);
        mkdir($volRoot . DIRECTORY_SEPARATOR . 'public_docs', 0775, true);
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . 'public_docs' . DIRECTORY_SEPARATOR . 'report.pdf', str_repeat('A', 200));
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . '.internal' . DIRECTORY_SEPARATOR . 'trash' . DIRECTORY_SEPARATOR . 'old.bin', str_repeat('B', 500));
        file_put_contents($volRoot . DIRECTORY_SEPARATOR . '.internal' . DIRECTORY_SEPARATOR . 'hidden_sibling.txt', str_repeat('C', 300));

        $configProvider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $volRoot,
                    'url_prefix' => '/uploads',
                    'private' => false,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'ui' => ['theme' => 'kurumsal'],
                    'storage_quota' => '10M',
                    'upload_deny' => [],
                    'trash' => ['enabled' => true, 'directory' => '.internal/trash'],
                    'thumbnail' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        // 1. Paket 1 P0: StorageQuotaChecker traverses nested hidden trash directory (`.internal/trash`) while excluding non-trash hidden siblings
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($configProvider, $factory);
        $normalizer = new PathNormalizer();
        $quotaChecker = new StorageQuotaChecker($volumeRegistry, $normalizer, new DirectoryCacheManager(null));
        $profile = $configProvider->getProfile('default');
        $summary = $quotaChecker->getQuotaSummary($profile, 'local');
        self::assertSame(700, $summary['usedBytes'], 'Quota must include hidden nested trash (500B) + active file (200B) and skip hidden non-trash sibling (300B)');
        $breakdown = $quotaChecker->getDetailedBreakdown($profile, 'local');
        self::assertSame(700, $breakdown['summary']['usedBytes']);
        self::assertSame(500, $breakdown['counts']['trashBytes'], 'Nested hidden trash directory bytes must be reported in trashBytes');

        // 2. Paket 1 P0: Custom CSS-only theme token survives FileManagerThemes::sanitizeDynamic + BrowserComponent
        self::assertSame('kurumsal', \LiveUX\FileManagerBundle\Theme\FileManagerThemes::sanitizeDynamic('kurumsal'));
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static fn (string $name, array $params = []): string => match ($name) {
            'liveux_file_manager_download' => '/_liveux-file-manager/download' . ($params !== [] ? '?' . http_build_query($params) : ''),
            'liveux_file_manager_thumb' => '/_liveux-file-manager/thumb' . ($params !== [] ? '?' . http_build_query($params) : ''),
            'liveux_file_manager_api_i18n' => '/_liveux-file-manager/api/i18n?locale=' . ($params['locale'] ?? 'en') . '&v=' . ($params['v'] ?? '1'),
            default => '/' . $name,
        });
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'r10_empty_meta.json');
        $lister = new DirectoryLister($volumeRegistry, $normalizer, new DirectoryCacheManager(null), $metaStorage, authChecker: null, hasExternalVoters: false);
        $dispatcher = new EventDispatcher();
        $trashMgr = new TrashManager($volumeRegistry, $normalizer, $dispatcher);
        $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $comp = new BrowserComponent(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: $lister,
            trashManager: $trashMgr,
            thumbnailManager: $thumbMgr,
            zipArchiveService: new ZipArchiveService($volumeRegistry, $normalizer),
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            iconSetRegistry: new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons'),
            csrfValidator: new CsrfRequestValidator(null, false),
        );
        $comp->mount('default', 'local', '', false, 'inline', 'classic', 'en');
        self::assertSame('kurumsal', $comp->getResolvedTheme(), 'Custom CSS-only theme token must be preserved');
        self::assertTrue($comp->shouldEmitUploadDeny(), 'Explicit upload_deny: [] must be emitted so JS does not fall back to default deny list');
        self::assertFalse($comp->shouldEmitInitialUrlBases(), 'Folder-only root elides initial-url-bases-value without probing UrlGenerator');
        $coreI18n = $comp->getCoreI18nJson();
        self::assertArrayNotHasKey('errors.upload_network', $coreI18n, 'Round 16 moved errors.upload_network out of eager SSR core i18n (lazy upload_engine_module awaits full i18n)');
        self::assertArrayHasKey('errors.upload_network', $comp->getI18nJson(), 'errors.upload_network remains available in full /api/i18n payload');
        self::assertArrayNotHasKey('ui.stats', $coreI18n, 'Round 13 moved ui.stats out of eager SSR core i18n (lazy settings popover awaits full i18n)');
        self::assertArrayHasKey('ui.stats', $comp->getI18nJson(), 'ui.stats remains available in full /api/i18n payload');

        // 3. Paket 1 & 2: ApiController lazy service_locator + non-scalar i18n guard + versioned immutable vs unversioned must-revalidate
        $lazyHits = 0;
        $lazyLocator = new ServiceLocator([
            'operations' => static function () use (&$lazyHits): never {
                ++$lazyHits;
                throw new RuntimeException('operations must not be instantiated on /api/i18n');
            },
        ]);
        $apiCtrl = new ApiController(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: $lister,
            cacheManager: new DirectoryCacheManager(null),
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            csrfValidator: new CsrfRequestValidator(null, false),
            messageTranslator: new MessageTranslator(),
            lazyServices: $lazyLocator,
        );
        $badLocale = $apiCtrl->i18n(Request::create('/_liveux-file-manager/api/i18n?locale[]=en'));
        self::assertSame(Response::HTTP_BAD_REQUEST, $badLocale->getStatusCode(), 'Non-scalar locale[] must return 400');
        $unversioned = $apiCtrl->i18n(Request::create('/_liveux-file-manager/api/i18n?locale=en'));
        self::assertSame(Response::HTTP_OK, $unversioned->getStatusCode());
        self::assertStringContainsString('must-revalidate', (string) $unversioned->headers->get('Cache-Control'));
        self::assertStringNotContainsString('immutable', (string) $unversioned->headers->get('Cache-Control'));
        $versioned = $apiCtrl->i18n(Request::create('/_liveux-file-manager/api/i18n?locale=en&v=0.2.0'));
        self::assertStringContainsString('immutable', (string) $versioned->headers->get('Cache-Control'));
        self::assertSame(0, $lazyHits, 'Lazy ApiController must never instantiate unused heavy services on /api/i18n');
        $apiCtrl->reset();

        // 4. Paket 2: PathNormalizer::normalizeSingleSegment + FileSecurityGuard::isSegmentAccessible + JsonFileMetadataStorage empty no-op
        self::assertSame('report.pdf', $normalizer->normalizeSingleSegment('report.pdf'));
        $secGuard = new \LiveUX\FileManagerBundle\Security\FileSecurityGuard();
        self::assertFalse($secGuard->isChildSegmentIgnored('public_docs/report.pdf', 'report.pdf', $profile));
        self::assertTrue($secGuard->isChildSegmentIgnored('.env', '.env', $profile));
        $metaStorage->deleteMany(['local::nonexistent.txt']);
        self::assertFileDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'r10_empty_meta.json', 'Empty metadata store deleteMany must not touch disk');

        // 5. Paket 2: Single-pass ThumbnailManager::purgeOrphansFromIndex
        $thumbDir = $this->tempDir . DIRECTORY_SEPARATOR . 'r10_thumbs';
        $subThumbDir = $thumbDir . DIRECTORY_SEPARATOR . 'ab';
        mkdir($subThumbDir, 0775, true);
        $orphanThumb = $subThumbDir . DIRECTORY_SEPARATOR . str_repeat('a', 32) . '.webp';
        file_put_contents($orphanThumb, 'WEBP');
        $orphanKey = str_replace('\\', '/', (string) (realpath($orphanThumb) ?: $orphanThumb));
        $purged = $thumbMgr->purgeOrphansFromIndex($thumbDir, [$orphanKey => true], []);
        self::assertSame(1, $purged);
        self::assertFileDoesNotExist($orphanThumb);
        self::assertDirectoryDoesNotExist($subThumbDir, 'Empty parent shard directory must be pruned after orphan deletion');

        // 6. Paket 4: FileManagerTwigRuntime ASCII fast-path + cached profile/thumb prefix + FileManagerPickerType memoized buildView
        $twigRuntime = new FileManagerTwigRuntime($urlGen, new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons'), null, $configProvider, $volumeRegistry);
        $described = $twigRuntime->describeFieldItem('/uploads/public_docs/report.pdf', 'default', 'local', true, true);
        self::assertSame('report.pdf', $described['name']);
        self::assertSame('/uploads/public_docs/report.pdf', $described['href']);
        self::assertSame('/_liveux-file-manager/thumb?profile=default&volume=local&path=public_docs%2Fhero.jpg', $twigRuntime->getThumbnailUrl('default', 'local', 'public_docs/hero.jpg'));
        $twigRuntime->reset();

        $pickerType = new FileManagerPickerType($configProvider, new MessageTranslator(), $volumeRegistry, $urlGen);
        $pickerResolver = new OptionsResolver();
        $pickerType->configureOptions($pickerResolver);
        $opts = $pickerResolver->resolve(['profile' => 'default', 'volume' => 'local', 'locale' => 'en', 'variant' => 'compact']);
        $v1 = new FormView();
        $v2 = new FormView();
        $pickerType->buildView($v1, $this->createStub(FormInterface::class), $opts);
        $pickerType->buildView($v2, $this->createStub(FormInterface::class), $opts);
        self::assertSame($v1->vars['resolved_button_label'], $v2->vars['resolved_button_label']);
        $pickerType->reset();
    }

    public function testPerformanceRound11HardeningAndOptimizations(): void
    {
        // 1. Paket 1: PrivateTempDirectory::resolve creates private scoped subdir & PathNormalizer guards
        $scopedTemp = PrivateTempDirectory::resolve('r11_test_scope');
        self::assertDirectoryExists($scopedTemp);
        self::assertStringContainsString('r11_test_scope', str_replace('\\', '/', $scopedTemp));
        @rmdir($scopedTemp);

        $normalizer = new PathNormalizer();
        self::assertSame('docs/file.txt', PathNormalizer::joinCanonicalRoot('docs', 'file.txt'));
        self::assertSame('file.txt', PathNormalizer::joinCanonicalRoot('', 'file.txt'));
        self::assertSame('local::docs/file.txt', PathNormalizer::joinCanonicalRoot('local::', 'docs/file.txt'));
        $volForPrefix = new VolumeConfig(name: 'local', label: 'Local', group: 'local', driver: 'LocalFileSystem', path: $this->tempDir, urlPrefix: '/uploads');
        self::assertNotSame('', $normalizer->resolveRootPrefix($volForPrefix));
        $this->expectExceptionIfInvalidSegment($normalizer, " \u{200B} ");
        $this->expectExceptionIfInvalidSegment($normalizer, "foo\u{FF0F}bar");

        // 2. Paket 1 & 4: FileManagerTwigRuntime blocks %20.env leading-space bypass + caches download URL prefix
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static function (string $name, array $params = []): string {
            $base = match ($name) {
                'liveux_file_manager_download' => '/_liveux-file-manager/download',
                'liveux_file_manager_thumb' => '/_liveux-file-manager/thumb',
                'liveux_file_manager_share' => '/_liveux-file-manager/share',
                'liveux_file_manager_api_i18n' => '/_liveux-file-manager/api/i18n',
                default => '/_liveux-file-manager/' . $name,
            };

            return $params === [] ? $base : $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        });
        $iconReg = new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons');
        $twigRuntime = new FileManagerTwigRuntime($urlGen, $iconReg);
        $spaceDot = $twigRuntime->describeFieldItem('/uploads/%20.env');
        self::assertNull($spaceDot['href'], 'Leading-space %20.env must be rejected as hidden dotfile');
        self::assertNull($spaceDot['imgSrc']);
        self::assertSame(
            '/_liveux-file-manager/download?profile=default&volume=local&path=a%2Fb.pdf&inline=0',
            $twigRuntime->getDownloadUrl('default', 'local', 'a/b.pdf', false),
        );
        self::assertSame(
            '/_liveux-file-manager/download?profile=default&volume=local&path=a%2Fc.pdf&inline=1',
            $twigRuntime->getDownloadUrl('default', 'local', 'a/c.pdf', true),
        );

        // 3. Paket 2 & 4: MessageTranslator::resolveEffectiveCatalogLocale + IconSetRegistry non-regex fast-path & selective reset
        $translator = new MessageTranslator();
        $scopedTranslator = new MessageTranslator($this->createStub(TranslatorInterface::class), null, ['en', 'tr', 'zh_CN']);
        self::assertSame('en', $scopedTranslator->resolveEffectiveCatalogLocale('zz-ZZ'));
        self::assertSame('tr', $scopedTranslator->resolveEffectiveCatalogLocale('tr_TR'));
        self::assertSame('zh_CN', $scopedTranslator->resolveEffectiveCatalogLocale('zh-CN'));
        $svgIcon = $iconReg->renderInlineIcon('settings', 'classic', 14, 'ui', 'liveux-fm-shrink-0');
        self::assertStringContainsString('width="14" height="14" aria-hidden="true" class="liveux-fm-shrink-0"', $svgIcon);
        self::assertStringNotContainsString('xmlns=', $svgIcon);
        $iconReg->reset();
        self::assertSame($svgIcon, $iconReg->renderInlineIcon('settings', 'classic', 14, 'ui', 'liveux-fm-shrink-0'));

        // 4. Paket 4: BrowserComponent trimmed CORE_SSR_I18N_KEYS + empty-dir fast-path + cached orderedVolumes/coreI18n
        self::assertNotContains('empty.subfolder_label', BrowserComponent::CORE_SSR_I18N_KEYS);
        self::assertNotContains('errors.access_denied', BrowserComponent::CORE_SSR_I18N_KEYS);
        self::assertNotContains('errors.preview_unsupported', BrowserComponent::CORE_SSR_I18N_KEYS);

        $emptyDir = $this->tempDir . DIRECTORY_SEPARATOR . 'r11_empty_vol';
        mkdir($emptyDir, 0775, true);
        $configProvider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $emptyDir,
                    'url_prefix' => '/uploads',
                    'private' => false,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'ui' => ['default_view' => 'grid'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $volumeRegistry = new VolumeRegistry($configProvider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'r11_meta.json');
        $lister = new DirectoryLister($volumeRegistry, $normalizer, new DirectoryCacheManager(null), $metaStorage, authChecker: null, hasExternalVoters: false);
        $trashMgr = new TrashManager($volumeRegistry, $normalizer, new EventDispatcher());
        $zipSvc = new ZipArchiveService($volumeRegistry, $normalizer);
        $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());

        $zeroUrlGen = $this->createMock(UrlGeneratorInterface::class);
        $zeroUrlGen->expects(self::never())->method('generate');
        $comp = new BrowserComponent(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: $lister,
            trashManager: $trashMgr,
            thumbnailManager: $thumbMgr,
            zipArchiveService: $zipSvc,
            pathNormalizer: $normalizer,
            urlGenerator: $zeroUrlGen,
            iconSetRegistry: $iconReg,
            csrfValidator: new CsrfRequestValidator(null, false),
            messageTranslator: $translator,
        );
        $comp->mount('default', 'local', '', false, 'inline', 'classic', 'en');
        self::assertSame([], $comp->getInitialCompactItemsJson(), 'Empty directory must return [] without probing UrlGenerator');
        self::assertSame($comp->getOrderedVolumes(), $comp->getOrderedVolumes());
        self::assertSame($comp->getCoreI18nJson(), $comp->getCoreI18nJson());
    }

    public function testPerformanceRound12HardeningAndOptimizations(): void
    {
        // 1. Paket 1: MessageTranslator strips .encoding/@modifier suffixes so unauthenticated requests cannot flood catalogues
        $probedLocales = [];
        $fakeTranslator = new class($probedLocales) implements TranslatorInterface, TranslatorBagInterface {
            /** @param list<string> $probed */
            public function __construct(private array &$probed)
            {
            }

            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }

            public function getCatalogue(?string $locale = null): MessageCatalogueInterface
            {
                $loc = $locale ?? 'en';
                $this->probed[] = $loc;

                return new MessageCatalogue($loc, ['LiveUXFileManagerBundle' => ['actions.open' => 'Open']]);
            }

            public function getCatalogues(): array
            {
                return [];
            }
        };
        $msgTranslator = new MessageTranslator($fakeTranslator, null, ['en', 'tr']);
        self::assertSame('Open', $msgTranslator->trans('actions.open', [], 'en_US.rand00001@foo00001'));
        foreach ($probedLocales as $probed) {
            self::assertStringNotContainsString('.', $probed, 'Catalogue probe must never include .encoding suffix');
            self::assertStringNotContainsString('@', $probed, 'Catalogue probe must never include @modifier suffix');
        }

        // 2. Paket 1: DynamicPathResolver never touches Security::getUser() when template has no {user_id} token
        $securityNeverUsed = new Security(new ServiceLocator([
            'security.token_storage' => static function (): never {
                throw new RuntimeException('Security::getUser() must not be invoked when {user_id} is absent');
            },
        ]));
        $pathResolver = new DynamicPathResolver($securityNeverUsed);
        self::assertSame('uploads/2026/11/28', $pathResolver->resolve('uploads/{Y}/{m}/{d}', new DateTimeImmutable('2026-11-28')));

        // 3. Paket 2: PrivateTempDirectory::createTempFile creates private scoped work file
        $tmpWorkFile = PrivateTempDirectory::createTempFile('r12_test_');
        self::assertIsString($tmpWorkFile);
        self::assertFileExists($tmpWorkFile);
        self::assertStringContainsString('liveux_fm_work_', str_replace('\\', '/', $tmpWorkFile));
        @unlink($tmpWorkFile);

        // 4. Paket 2: FileManagerAuthorizer with hasExternalVoters=false short-circuits O(depth*2) ancestor calls to 1
        $grantCalls = 0;
        $countingAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $countingAuth->method('isGranted')->willReturnCallback(static function () use (&$grantCalls): bool {
            ++$grantCalls;

            return true;
        });
        $authorizer = new FileManagerAuthorizer($countingAuth, hasExternalVoters: false);
        $thumbCacheDir = $this->tempDir . DIRECTORY_SEPARATOR . 'r12_thumbs';
        $r12Profiles = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                    'url_prefix' => '/uploads',
                ],
            ],
            profiles: [
                'voter' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => true],
                ],
                'thumb' => [
                    'volumes' => ['local'],
                    'thumbnail' => ['enabled' => true, 'driver' => 'gd', 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                ],
            ],
        );
        $voterProfile = $r12Profiles->getProfile('voter');
        self::assertTrue($authorizer->isPathAndAncestorsGranted($voterProfile, FileManagerPermissions::DELETE, 'a/b/c/d/file.txt', 'local'));
        self::assertSame(1, $grantCalls, 'Built-in-only authorizer must evaluate deep path in 1 isGranted call');

        // 5. Paket 2: ThumbnailManager minMtime freshness guard & generateCachedSvgFromLazy stampede guard
        $thumbProfile = $r12Profiles->getProfile('thumb');
        $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $cachedTarget = $thumbMgr->getCachedPath($thumbProfile, 'local::photo.jpg');
        @mkdir(dirname($cachedTarget), 0775, true);
        file_put_contents($cachedTarget, 'FRESH_THUMB');
        $loaderCalls = 0;
        $res = $thumbMgr->generateFromLazyFile(
            $thumbProfile,
            'local::photo.jpg',
            static function () use (&$loaderCalls): ?string {
                ++$loaderCalls;

                return null;
            },
            forceRegenerate: true,
            minMtime: time() - 60,
        );
        self::assertSame($cachedTarget, $res['path']);
        self::assertSame(0, $loaderCalls, 'Already-fresh cached thumbnail must skip regeneration even under forceRegenerate with minMtime');

        $svgCalls = 0;
        $svgRes1 = $thumbMgr->generateCachedSvgFromLazy($thumbProfile, 'local::logo.svg', static function () use (&$svgCalls): string {
            ++$svgCalls;

            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>';
        });
        $svgRes2 = $thumbMgr->generateCachedSvgFromLazy($thumbProfile, 'local::logo.svg', static function () use (&$svgCalls): string {
            ++$svgCalls;

            return '<svg/>';
        }, forceRegenerate: true, minMtime: time() - 60);
        self::assertNotNull($svgRes1['path']);
        self::assertSame($svgRes1['path'], $svgRes2['path']);
        self::assertSame(1, $svgCalls, 'generateCachedSvgFromLazy must reuse fresh cached SVG on second call');

        // 6. Paket 2 & 4: IconSetRegistry non-regex fast-path + BrowserComponent nullable trash/zip, string tree compaction & folder-only fast-path
        $iconReg = new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons');
        $renderedFolder = $iconReg->renderInlineIcon('folder', 'classic', 20, 'icons');
        self::assertStringContainsString('width="20" height="20" aria-hidden="true"', $renderedFolder);
        self::assertStringNotContainsString('xmlns=', $renderedFolder);

        $folderOnlyDir = $this->tempDir . DIRECTORY_SEPARATOR . 'r12_folder_only';
        mkdir($folderOnlyDir . DIRECTORY_SEPARATOR . 'alpha' . DIRECTORY_SEPARATOR . 'beta', 0775, true);
        $configProvider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $folderOnlyDir,
                    'url_prefix' => '/uploads',
                    'private' => false,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'ui' => ['default_view' => 'grid', 'show_pagination' => false, 'show_folder_item_count' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $normalizer = new PathNormalizer();
        $volumeRegistry = new VolumeRegistry($configProvider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $lister = new DirectoryLister($volumeRegistry, $normalizer, new DirectoryCacheManager(null), new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'r12_meta.json'), authChecker: null, hasExternalVoters: false);
        $zeroUrlGen = $this->createMock(UrlGeneratorInterface::class);
        $zeroUrlGen->expects(self::never())->method('generate');
        $comp = new BrowserComponent(
            configProvider: $configProvider,
            volumeRegistry: $volumeRegistry,
            directoryLister: $lister,
            trashManager: null,
            thumbnailManager: null,
            zipArchiveService: null,
            pathNormalizer: $normalizer,
            urlGenerator: $zeroUrlGen,
            iconSetRegistry: $iconReg,
            csrfValidator: new CsrfRequestValidator(null, false),
            messageTranslator: new MessageTranslator(),
            authorizer: new FileManagerAuthorizer(null, false),
        );
        $comp->mount('default', 'local', '', false, 'inline', 'classic', 'en');
        self::assertFalse($comp->shouldEmitInitialUrlBases(), 'Folder-only directory must elide initial-url-bases-value');
        $compactItems = $comp->getInitialCompactItemsJson();
        self::assertCount(1, $compactItems);
        self::assertSame('alpha', $compactItems[0]['path'] ?? null);
        $initialTree = $comp->getInitialTreeJson();
        self::assertContains('alpha', $initialTree, 'Plain folders in initial tree must serialize as compact strings');
        self::assertContains('alpha/beta', $initialTree, 'Nested plain folders in initial tree must serialize as compact strings');
        $coreI18n = $comp->getCoreI18nJson();
        self::assertArrayNotHasKey('ui.key_enter', $coreI18n, 'ui.key_enter must be pruned when show_pagination is false');
    }

    public function testPerformanceRound13HardeningAndOptimizations(): void
    {
        // 1. Paket 1A: MessageTranslator prefers +intl-icu key over plain domain key even when $params === []
        $intlTranslator = new class implements TranslatorInterface, TranslatorBagInterface {
            public int $calls = 0;

            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                ++$this->calls;

                return $id === 'actions.open' ? 'INTL_WIN' : $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }

            public function getCatalogue(?string $locale = null): MessageCatalogueInterface
            {
                $cat = new MessageCatalogue($locale ?? 'en', [
                    'LiveUXFileManagerBundle' => ['actions.open' => 'PLAIN_STALE'],
                    'LiveUXFileManagerBundle+intl-icu' => ['actions.open' => 'INTL_WIN'],
                ]);

                return $cat;
            }

            public function getCatalogues(): array
            {
                return [];
            }
        };
        $msgTranslator = new MessageTranslator($intlTranslator, null, ['en']);
        self::assertSame('INTL_WIN', $msgTranslator->trans('actions.open', [], 'en'), '+intl-icu catalogue must take precedence even with empty params');
        self::assertSame(1, $intlTranslator->calls, '+intl-icu entry must delegate to TranslatorInterface::trans() instead of returning stale plain catalogue string');

        // 2. Paket 1A: ManagedLocalScanner rejects leading/trailing ASCII space entries in walk() and iterate()
        $scanRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'r13_scan_root';
        mkdir($scanRoot, 0775, true);
        file_put_contents($scanRoot . DIRECTORY_SEPARATOR . 'ok.txt', 'ok');
        @file_put_contents($scanRoot . DIRECTORY_SEPARATOR . ' leading.txt', 'bad');
        $scanConfig = new YamlConfigProvider(
            defaults: [
                'cache' => ['enabled' => true, 'ttl' => 3600],
            ],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $scanRoot,
                    'url_prefix' => '/uploads',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'storage_quota' => '10M',
                    'thumbnail' => ['enabled' => true, 'cache_dir' => $this->tempDir . DIRECTORY_SEPARATOR . 'r13_thumbs'],
                    'security' => ['voter_enabled' => false],
                ],
                'sibling' => ['volumes' => ['local'], 'storage_quota' => '10M', 'security' => ['voter_enabled' => false]],
            ],
        );
        $normalizer = new PathNormalizer();
        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($scanConfig, $storageFactory);
        $defaultProfile = $scanConfig->getProfile('default');
        $localVol = $volumeRegistry->getVolumeForProfile($defaultProfile, 'local');
        $localFs = $volumeRegistry->getFilesystem($defaultProfile, 'local');
        $walked = [];
        ManagedLocalScanner::walk(
            $volumeRegistry,
            $normalizer,
            $localVol,
            $localFs,
            '',
            static fn (): bool => false,
            static function (string $rel) use (&$walked): bool {
                $walked[] = $rel;

                return true;
            },
        );
        self::assertSame(['ok.txt'], $walked, 'ManagedLocalScanner::walk must reject leading/trailing ASCII space filenames');
        $iterated = [];
        foreach (ManagedLocalScanner::iterate($volumeRegistry, $normalizer, $localVol, $localFs, '', static fn (): bool => false) as $entry) {
            $iterated[] = $entry['path'];
        }
        self::assertSame(['ok.txt'], $iterated, 'ManagedLocalScanner::iterate must reject leading/trailing ASCII space filenames');

        // 3. Paket 1A: PresignedUploadService fails closed on empty signingSecret
        $presigner = new PresignedUploadService(
            $volumeRegistry,
            $storageFactory,
            $normalizer,
            new FilenameNormalizer(),
            new EventDispatcher(),
            signingSecret: '',
        );
        $secretThrown = false;
        try {
            (new ReflectionMethod($presigner, 'resolveSigningKey'))->invoke($presigner);
        } catch (RuntimeException) {
            $secretThrown = true;
        }
        self::assertTrue($secretThrown, 'PresignedUploadService must fail closed when signingSecret is empty');

        // 4. Paket 1A & 4: IconSetRegistry canonicalizes unknown non-builtin set keys & compact settings/grid SVGs
        $iconReg = new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons');
        $unknownPayload = $iconReg->getIconSetPayload('nonexistent_evil_key', allowCustomDirectory: false);
        self::assertSame('classic', $unknownPayload['name']);
        $settingsSvgPath = dirname(__DIR__, 3) . '/resources/icons/_ui/settings.svg';
        $gridSvgPath = dirname(__DIR__, 3) . '/resources/icons/_ui/grid.svg';
        self::assertLessThan(450, filesize($settingsSvgPath), 'settings.svg must remain compact (<450 B)');
        self::assertLessThan(340, filesize($gridSvgPath), 'grid.svg must remain compact (<340 B)');

        // 5. Paket 1A: CacheInvalidationListener does NOT skip quota invalidation when a sibling profile shares the same root
        $cachePool = new ArrayAdapter();
        $cacheManager = new DirectoryCacheManager($cachePool);
        $quotaChecker = new StorageQuotaChecker($volumeRegistry, $normalizer, $cacheManager);
        $siblingProfile = $scanConfig->getProfile('sibling');
        $quotaKey = $normalizer->buildCanonicalKey($localVol, StorageQuotaChecker::QUOTA_CACHE_KEY, $defaultProfile->basePath);
        $volumeScope = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($localVol, '', $defaultProfile->basePath));
        $deletedCanonical = $normalizer->buildCanonicalKey($localVol, 'ok.txt', $defaultProfile->basePath);
        $cacheManager->put($defaultProfile, $quotaKey, ['bytes' => 100, 'capped' => false], null, $volumeScope);
        $cacheManager->put($siblingProfile, $quotaKey, ['bytes' => 12345, 'capped' => false], null, $volumeScope);
        self::assertTrue($quotaChecker->adjustCachedUsedBytes($defaultProfile, 'local', -2, $deletedCanonical));
        self::assertTrue($cacheManager->peek($siblingProfile, $quotaKey, $volumeScope)['hit']);
        $invalidationListener = new CacheInvalidationListener($cacheManager, $normalizer, $scanConfig, $volumeRegistry, $quotaChecker);
        $invalidationListener->onMutate(new FileDeletedEvent($defaultProfile, $localVol, 'ok.txt', $deletedCanonical, false));
        self::assertFalse(
            $cacheManager->peek($siblingProfile, $quotaKey, $volumeScope)['hit'],
            'Sibling profile sharing the same root must have __quota__ invalidated even when primary profile used incremental adjustment',
        );

        // 6. Paket 2: ThumbnailManager scopes candidate paths by source type (SVG vs raster) & FilenameNormalizer slugger pool
        $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $svgCandidates = $thumbMgr->getCandidateCachedPaths($defaultProfile, 'local::logo.svg');
        self::assertCount(1, $svgCandidates, 'SVG source must only probe 1 cached .svg candidate');
        self::assertStringEndsWith('.svg', $svgCandidates[0]);
        $jpgCandidates = $thumbMgr->getCandidateCachedPaths($defaultProfile, 'local::photo.jpg');
        foreach ($jpgCandidates as $cand) {
            self::assertStringEndsNotWith('.svg', $cand, 'Raster image must not probe .svg cache path');
        }
        $fnNorm = new FilenameNormalizer();
        self::assertSame('merhaba-dunya.txt', $fnNorm->normalizeForUpload('Merhaba Dünya.txt', $defaultProfile));

        // 7. Paket 4: BrowserComponent extractZip default=false, non-image skips /thumb probe, & trimmed coreI18nJson
        $nonImgDir = $this->tempDir . DIRECTORY_SEPARATOR . 'r13_nonimg';
        mkdir($nonImgDir, 0775, true);
        file_put_contents($nonImgDir . DIRECTORY_SEPARATOR . 'report.pdf', '%PDF-1.4');
        $nonImgConfig = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $nonImgDir,
                    'url_prefix' => '/uploads',
                    'private' => false,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'ui' => ['default_view' => 'grid', 'show_perf_badge' => false, 'inspector_mode' => 'on_select'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $nonImgReg = new VolumeRegistry($nonImgConfig, $storageFactory);
        $nonImgLister = new DirectoryLister($nonImgReg, $normalizer, new DirectoryCacheManager(null), new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'r13_meta.json'), authChecker: null, hasExternalVoters: false);
        $probedRoutes = [];
        $trackingUrlGen = $this->createStub(UrlGeneratorInterface::class);
        $trackingUrlGen->method('generate')->willReturnCallback(static function (string $name, array $params = []) use (&$probedRoutes): string {
            $probedRoutes[] = $name;
            $base = match ($name) {
                'liveux_file_manager_download' => '/_liveux-file-manager/download',
                'liveux_file_manager_thumb' => '/_liveux-file-manager/thumb',
                default => '/_liveux-file-manager/' . $name,
            };

            return $params === [] ? $base : $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        });
        $comp = new BrowserComponent(
            configProvider: $nonImgConfig,
            volumeRegistry: $nonImgReg,
            directoryLister: $nonImgLister,
            trashManager: null,
            thumbnailManager: null,
            zipArchiveService: null,
            pathNormalizer: $normalizer,
            urlGenerator: $trackingUrlGen,
            iconSetRegistry: $iconReg,
            csrfValidator: new CsrfRequestValidator(null, false),
            messageTranslator: new MessageTranslator(),
            authorizer: new FileManagerAuthorizer(null, false),
        );
        $comp->mount('default', 'local', '', false, 'inline', 'classic', 'en');
        self::assertArrayNotHasKey('extractZip', $comp->getSparseJsCapabilities(), 'Default profile must elide extractZip from sparse capabilities');
        $compactBases = $comp->getCompactInitialUrlBasesJson();
        self::assertArrayHasKey('download', $compactBases);
        self::assertArrayNotHasKey('thumb', $compactBases, 'Non-image directory must omit thumb base from compact SSR URL bases');
        self::assertNotContains('liveux_file_manager_thumb', $probedRoutes, 'Non-image directory must skip /thumb route probe');

        $comp->getInitialTreeJson();
        $coreI18n = $comp->getCoreI18nJson();
        self::assertNotContains('ui.stats', BrowserComponent::CORE_SSR_I18N_KEYS);
        self::assertArrayNotHasKey('footer.hint', $coreI18n, 'Inline mode must omit footer.* keys from coreI18nJson');
        self::assertArrayNotHasKey('ui.cache_hit', $coreI18n, 'show_perf_badge=false must omit ui.cache_hit from coreI18nJson');
        self::assertArrayNotHasKey('inspector.title', $coreI18n, 'inspector_mode=on_select must omit inspector.title from coreI18nJson');
        self::assertArrayHasKey('sidebar.pinned', $coreI18n, 'Round 15: sidebar.pinned stays in coreI18nJson so switching volumes before /api/i18n never renders raw keys');
    }

    private function expectExceptionIfInvalidSegment(PathNormalizer $normalizer, string $segment): void
    {
        try {
            $normalizer->normalizeSingleSegment($segment);
            self::fail('Expected invalid segment to throw FileManagerException: ' . $segment);
        } catch (FileManagerException) {
            $this->addToAssertionCount(1);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
