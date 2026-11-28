<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use FilesystemIterator;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\AI\AssetEnricherInterface;
use LiveUX\FileManagerBundle\AI\AssetEnrichmentResult;
use LiveUX\FileManagerBundle\Config\ChainConfigProvider;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\DependencyInjection\Compiler\DetectExternalVotersPass;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\EventListener\AuditLogListener;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Twig\Extension\FileManagerTwigRuntime;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PerformanceRound15BackendTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_r15_' . bin2hex(random_bytes(4));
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

    public function testAutoInjectDialogHostSubscriberResetsAuthorizerBetweenRequests(): void
    {
        $granted = true;
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(static function () use (&$granted): bool {
            return $granted;
        });

        $sharedAuthorizer = new FileManagerAuthorizer($authChecker, false);
        $config = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => true]]],
        );
        $twig = new Environment(new ArrayLoader([
            '@LiveUXFileManager/components/DialogHost.html.twig' => '<div data-controller="liveux--file-manager-bundle--dialog"></div>',
        ]));

        $services = [
            'twig' => $twig,
            'configProvider' => $config,
            'authorizer' => $sharedAuthorizer,
        ];
        $locator = new class($services) implements ContainerInterface {
            /** @param array<string, object> $services */
            public function __construct(private readonly array $services)
            {
            }

            public function get(string $id): mixed
            {
                return $this->services[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };

        $subscriber = new AutoInjectDialogHostSubscriber(
            twig: null,
            enabled: true,
            defaultProfile: 'default',
            defaultZIndex: 1050,
            configProvider: null,
            authChecker: null,
            lazyServices: $locator,
        );

        $kernel = $this->createStub(HttpKernelInterface::class);

        // User 1 (authorized) receives the DialogHost snippet.
        $res1 = new Response('<html><body><p>Hello</p></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/page'), HttpKernelInterface::MAIN_REQUEST, $res1));
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $res1->getContent());

        // Between worker requests, reset() clears the shared authorizer's memoized decision.
        $subscriber->reset();
        $granted = false;

        // User 2 (unauthorized) must NOT inherit User 1's cached grant!
        $res2 = new Response('<html><body><p>Hello</p></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/page'), HttpKernelInterface::MAIN_REQUEST, $res2));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $res2->getContent());
    }

    public function testMetadataSyncListenerResetClearsPendingEnrichmentsWithoutRunningThem(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'enrich';
        mkdir($root, 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'photo.jpg', "\xFF\xD8\xFF\xE0" . str_repeat('a', 64));

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root]],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'ai' => ['enabled' => true, 'auto_enrich_on_upload' => true],
                ],
            ],
        );
        $profile = $config->getProfile('default');
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()));
        $volume = $registry->getVolumeForProfile($profile, 'local');

        $calls = 0;
        $enricher = new class($calls) implements AssetEnricherInterface {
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

                return new AssetEnrichmentResult(alt: 'Generated Alt');
            }
        };

        $metaStorage = new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'meta_enrich.json');
        $enrichmentService = new AssetEnrichmentService(
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            metadataStorage: $metaStorage,
            cacheManager: new DirectoryCacheManager(null),
            enricher: $enricher,
        );

        $listener = new MetadataSyncListener($metaStorage, $enrichmentService, $registry);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onKernelRequest(new RequestEvent($kernel, Request::create('/upload'), HttpKernelInterface::MAIN_REQUEST));

        $event = new FileUploadedEvent($profile, $volume, 'photo.jpg', 'local::/photo.jpg', 68, 'image/jpeg');
        $listener->onFileUploaded($event);
        self::assertSame(0, $calls, 'Upload during HTTP request must defer AI enrichment');

        // reset() must discard pending enrichments WITHOUT executing them.
        $listener->reset();
        self::assertSame(0, $calls, 'MetadataSyncListener::reset() must NOT execute pending enrichments');
        $listener->onTerminate();
        self::assertSame(0, $calls, 'onTerminate() after reset() must have no stale enrichments left');

        // When terminate runs normally without reset, captured VolumeConfig is enriched cleanly.
        $listener->onKernelRequest(new RequestEvent($kernel, Request::create('/upload'), HttpKernelInterface::MAIN_REQUEST));
        $listener->onFileUploaded($event);
        $listener->onTerminate();
        self::assertSame(1, $calls, 'onTerminate() must execute deferred enrichment');
    }

    public function testDirectoryCacheManagerWriteTokenAbortsStaleWritesAndIsolatesUnrelatedVolumes(): void
    {
        $profile = $this->createProfile(['cache' => ['enabled' => true, 'ttl' => 3600]]);

        // 1. Tag-aware mode: volume-scoped epochs isolate Vol A from Vol B.
        $tagAdapter = new TagAwareAdapter(new ArrayAdapter());
        $tagManager = new DirectoryCacheManager($tagAdapter, $tagAdapter);

        $tokenA = $tagManager->captureWriteToken($profile, 's3::bucket-a');
        // Mutating an unrelated volume (bucket-b) must NOT invalidate bucket-a's write token!
        $tagManager->invalidateDirectory('s3::bucket-b/docs');
        $tagManager->invalidateVolumeScope('s3::bucket-b');

        $tagManager->put($profile, 's3::bucket-a/__quota__', ['bytes' => 100, 'capped' => false], 3600, 's3::bucket-a', null, $tokenA);
        $peekA = $tagManager->peek($profile, 's3::bucket-a/__quota__', 's3::bucket-a');
        self::assertTrue($peekA['hit'], 'Unrelated volume invalidation must NOT abort Volume A put()');
        self::assertSame(100, $peekA['data']['bytes']);

        // Mid-scan invalidation of Volume A MUST abort stale put() and putMany() writes!
        $staleTokenA = $tagManager->captureWriteToken($profile, 's3::bucket-a');
        $tagManager->invalidateDirectory('s3::bucket-a/photos');

        $tagManager->put($profile, 's3::bucket-a/__quota__', ['bytes' => 999, 'capped' => false], 3600, 's3::bucket-a', null, $staleTokenA);
        $peekAfterPut = $tagManager->peek($profile, 's3::bucket-a/__quota__', 's3::bucket-a');
        self::assertTrue($peekAfterPut['hit']);
        self::assertSame(100, $peekAfterPut['data']['bytes'], 'Stale writeToken must abort put() after mid-scan invalidation');

        $tagManager->putMany($profile, ['s3::bucket-a/stale-dir' => ['stale' => true]], 3600, 's3::bucket-a', null, $staleTokenA);
        $peekMany = $tagManager->peek($profile, 's3::bucket-a/stale-dir', 's3::bucket-a');
        self::assertFalse($peekMany['hit'], 'Stale writeToken must abort putMany() after mid-scan invalidation');

        // Tag-aware remember() on Volume A must also NOT be aborted when Volume B invalidates mid-loader!
        $remembered = $tagManager->remember($profile, 's3::bucket-a/live', static function () use ($tagManager): array {
            $tagManager->invalidateDirectory('s3::bucket-b/other');

            return ['ok' => true];
        }, 3600, 's3::bucket-a');
        self::assertSame(['ok' => true], $remembered['data']);
        self::assertTrue($tagManager->peek($profile, 's3::bucket-a/live', 's3::bucket-a')['hit']);

        // 2. Non-taggable (generation-keyed) mode: same isolation & stale-write abort.
        $genManager = new DirectoryCacheManager(new ArrayAdapter());
        $genTokenA = $genManager->captureWriteToken($profile, 's3::bucket-a');
        $genManager->invalidateDirectory('s3::bucket-b/other');
        $genManager->put($profile, 's3::bucket-a/__quota__', ['bytes' => 250, 'capped' => false], 3600, 's3::bucket-a', null, $genTokenA);
        self::assertTrue($genManager->peek($profile, 's3::bucket-a/__quota__', 's3::bucket-a')['hit']);

        $genStale = $genManager->captureWriteToken($profile, 's3::bucket-a');
        $genManager->invalidateDirectory('s3::bucket-a/photos');
        $genManager->putMany($profile, ['s3::bucket-a/poisoned' => ['bad' => true]], 3600, 's3::bucket-a', null, $genStale);
        self::assertFalse($genManager->peek($profile, 's3::bucket-a/poisoned', 's3::bucket-a')['hit']);
    }

    public function testFileManagerBundleRewiresPresignedUploadReplayCacheForCustomPool(): void
    {
        $bundle = new FileManagerBundle();
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.project_dir', $this->tempDir);
        $builder->setParameter('kernel.secret', 'test-secret');
        $builder->setParameter('kernel.debug', false);

        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[
            'defaults' => [
                'cache' => ['pool' => 'cache.custom_fm'],
            ],
        ]]);

        $loader = new PhpFileLoader($builder, new FileLocator(dirname(__DIR__, 3) . '/config'));
        $instanceof = [];
        $configurator = new ContainerConfigurator($builder, $loader, $instanceof, dirname(__DIR__, 3) . '/src/FileManagerBundle.php', 'FileManagerBundle.php');

        $bundle->loadExtension($config, $configurator, $builder);

        self::assertTrue($builder->hasDefinition(PresignedUploadService::class));
        $def = $builder->getDefinition(PresignedUploadService::class);
        $replayArg = $def->getArgument('$replayCache');
        self::assertInstanceOf(Reference::class, $replayArg);
        self::assertSame('cache.custom_fm', (string) $replayArg);
    }

    public function testPresignedUploadAbortConsumesJtiSoSubsequentCompleteIsRejected(): void
    {
        $uploadDir = $this->tempDir . DIRECTORY_SEPARATOR . 'presign_abort';
        mkdir($uploadDir, 0775, true);
        file_put_contents($uploadDir . DIRECTORY_SEPARATOR . 'doc.txt', 'hello');

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $uploadDir],
            volumes: ['s3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']]],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'direct_upload' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $fs = new Filesystem(new LocalFilesystemAdapter($uploadDir));
        $factory = new class($fs) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };
        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, $factory),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'r15-secret',
            replayCache: new ArrayAdapter(),
        );
        $profile = $provider->getProfile('default');
        $claims = [
            'mode' => 'single',
            'uid' => '',
            'p' => 'default',
            'v' => 's3',
            'u' => (new DynamicPathResolver())->getCurrentUserId(),
            'path' => 'doc.txt',
            'size' => 5,
            'mime' => 'text/plain',
            'exp' => time() + 600,
            'iat' => time() - 5,
            'jti' => bin2hex(random_bytes(16)),
            'ow' => false,
        ];
        $token = $this->signToken($claims, 'r15-secret');

        $service->abort($profile, $token, 's3');

        $rejected = false;
        try {
            $service->complete($profile, $token, 's3');
        } catch (FileManagerException) {
            $rejected = true;
        }
        self::assertTrue($rejected, 'complete() must reject a token whose jti was already revoked by abort()');
    }

    public function testCacheInvalidationListenerRunInBatchPreservesPrimaryExceptionWhenFlushFails(): void
    {
        $failingPool = $this->createStub(CacheItemPoolInterface::class);
        $failingPool->method('getItem')->willThrowException(new RuntimeException('Redis down during flush'));
        $failingPool->method('getItems')->willThrowException(new RuntimeException('Redis down during flush'));

        $cacheManager = new DirectoryCacheManager($failingPool);
        $listener = new CacheInvalidationListener($cacheManager, new PathNormalizer());

        $profile = $this->createProfile();
        $volume = new VolumeConfig('local', 'Local', 'local', 'LocalFileSystem', $this->tempDir);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Primary batch exception');
        $listener->runInBatch(static function () use ($listener, $profile, $volume): void {
            $listener->onMutate(new FileDeletedEvent($profile, $volume, 'a.txt', 'local::/a.txt'));

            throw new RuntimeException('Primary batch exception');
        });
    }

    public function testDownloadControllerServesExtensionlessReadmeInlineAndUnknownBinAsAttachment(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'dl';
        mkdir($root, 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'README', "Hello world plain text\n");
        file_put_contents($root . DIRECTORY_SEPARATOR . 'payload.bin', "Hello world plain text\n");

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root]],
            profiles: ['default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => false]]],
        );
        $controller = new DownloadController(
            configProvider: $config,
            volumeRegistry: new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver())),
            pathNormalizer: new PathNormalizer(),
        );

        $readmeRes = $controller(Request::create('/download', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'README',
            'inline' => '1',
        ]));
        self::assertSame('text/plain; charset=UTF-8', $readmeRes->headers->get('Content-Type'));
        self::assertStringStartsWith('inline;', (string) $readmeRes->headers->get('Content-Disposition'));

        $binRes = $controller(Request::create('/download', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'payload.bin',
            'inline' => '1',
        ]));
        self::assertSame('application/octet-stream', $binRes->headers->get('Content-Type'));
        self::assertStringStartsWith('attachment;', (string) $binRes->headers->get('Content-Disposition'));
    }

    public function testDirectoryListerSkipsEdgeSpaceFilenamesAndPrewarmsCloudSortKeys(): void
    {
        // 1. Managed-local skips leading/trailing space filenames cleanly
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'spaces';
        mkdir($root, 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'good.txt', 'ok');
        @file_put_contents($root . DIRECTORY_SEPARATOR . ' leading.txt', 'bad');

        $localConfig = new YamlConfigProvider(
            defaults: ['base_path' => $root, 'cache' => ['enabled' => false]],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root]],
            profiles: ['default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => false]]],
        );
        $localLister = new DirectoryLister(
            new VolumeRegistry($localConfig, new FlysystemStorageFactory(new DynamicPathResolver())),
            new PathNormalizer(),
            new DirectoryCacheManager(null),
            new NullMetadataStorage(),
        );
        $localProfile = $localConfig->getProfile('default');
        $listing = $localLister->list($localProfile, 'local', '', 1, 50);
        $names = array_map(static fn ($i): string => $i->name, $listing->items);
        self::assertSame(['good.txt'], $names);

        // 2. Prewarmed cloud folders attach `_sk` / `_skl` sort keys
        $cloudRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'cloud_prewarm';
        mkdir($cloudRoot . DIRECTORY_SEPARATOR . 'docs', 0775, true);
        file_put_contents($cloudRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'beta.txt', 'b');
        file_put_contents($cloudRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'alpha.txt', 'a');
        $memFs = new Filesystem(new LocalFilesystemAdapter($cloudRoot));

        $cloudConfig = new YamlConfigProvider(
            defaults: ['base_path' => $root, 'cache' => ['enabled' => true, 'ttl' => 3600]],
            volumes: ['s3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b']]],
            profiles: ['default' => ['volumes' => ['s3'], 'locale' => 'en', 'security' => ['voter_enabled' => false]]],
        );
        $cloudFactory = new class($memFs) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };
        $cloudCache = new DirectoryCacheManager(new ArrayAdapter());
        $normalizer = new PathNormalizer();
        $cloudRegistry = new VolumeRegistry($cloudConfig, $cloudFactory);
        $cloudLister = new DirectoryLister($cloudRegistry, $normalizer, $cloudCache, new NullMetadataStorage());
        $cloudProfile = $cloudConfig->getProfile('default');
        $cloudVol = $cloudRegistry->getVolumeForProfile($cloudProfile, 's3');

        $cloudLister->listFullTree($cloudProfile, 's3');

        $docsCanonical = $normalizer->buildCanonicalKey($cloudVol, 'docs', $cloudProfile->basePath);
        $volScope = $cloudCache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($cloudVol, '', $cloudProfile->basePath));
        $peeked = $cloudCache->peek($cloudProfile, $docsCanonical, $volScope);
        self::assertTrue($peeked['hit']);
        self::assertIsArray($peeked['data']);
        self::assertNotEmpty($peeked['data']);
        if (class_exists('Collator')) {
            self::assertArrayHasKey('_sk', $peeked['data'][0]);
            self::assertSame('en', $peeked['data'][0]['_skl']);
        }
    }

    public function testDetectExternalVotersPassPrunesAuditLogListenerWhenChainWrapsOnlyYaml(): void
    {
        $pass = new DetectExternalVotersPass();

        // Case 1: ChainConfigProvider with ONLY YamlConfigProvider tagged + audit disabled -> pruned!
        $container = new ContainerBuilder();
        $container->setParameter('liveux_file_manager.audit_log_enabled', false);
        $container->setParameter('liveux_file_manager.profiles', ['default' => ['security' => ['audit_log' => false]]]);
        $container->setDefinition(YamlConfigProvider::class, (new Definition(YamlConfigProvider::class))->addTag('liveux_file_manager.config_provider'));
        $container->setDefinition(ChainConfigProvider::class, new Definition(ChainConfigProvider::class));
        $container->setAlias(ConfigProviderInterface::class, ChainConfigProvider::class);
        $container->setDefinition(AuditLogListener::class, (new Definition(AuditLogListener::class))->addTag('kernel.event_subscriber'));

        $pass->process($container);
        self::assertFalse($container->getDefinition(AuditLogListener::class)->hasTag('kernel.event_subscriber'));

        // Case 2: Host app adds a second custom config_provider -> kept!
        $container2 = new ContainerBuilder();
        $container2->setParameter('liveux_file_manager.audit_log_enabled', false);
        $container2->setParameter('liveux_file_manager.profiles', ['default' => []]);
        $container2->setDefinition(YamlConfigProvider::class, (new Definition(YamlConfigProvider::class))->addTag('liveux_file_manager.config_provider'));
        $container2->setDefinition('app.db_config_provider', (new Definition(YamlConfigProvider::class))->addTag('liveux_file_manager.config_provider'));
        $container2->setDefinition(ChainConfigProvider::class, new Definition(ChainConfigProvider::class));
        $container2->setAlias(ConfigProviderInterface::class, ChainConfigProvider::class);
        $container2->setDefinition(AuditLogListener::class, (new Definition(AuditLogListener::class))->addTag('kernel.event_subscriber'));

        $pass->process($container2);
        self::assertTrue($container2->getDefinition(AuditLogListener::class)->hasTag('kernel.event_subscriber'));
    }

    public function testFileSecurityGuardIsPathIgnoredAndPathNormalizerFastCloudKeyParity(): void
    {
        $profile = $this->createProfile([
            'ignore_dot_files' => true,
            'exclude_patterns' => ['/^secret_/i'],
            'trash' => ['directory' => '.trash'],
        ]);
        $guard = new FileSecurityGuard();

        $samplePaths = [
            '',
            'docs/report.pdf',
            '.trash',
            '.trash/item.png',
            '.TRASH/nested/file.txt',
            '.env',
            'a/.hidden/file.txt',
            'docs/secret_plan.docx',
            'docs/normal/file.txt',
            'café/naïve.jpg',
        ];
        foreach ($samplePaths as $p) {
            $threw = false;
            try {
                $guard->assertAccessiblePath($p, $profile);
            } catch (InvalidPathException) {
                $threw = true;
            }
            self::assertSame($threw, $guard->isPathIgnored($p, $profile), sprintf('isPathIgnored parity mismatch for "%s"', $p));
        }

        $normalizer = new PathNormalizer();
        $cloudKeys = [
            '',
            'photos/2026/banner-01.webp',
            '.trash/item_1.png',
            'con.txt',
            'nested/AUX/file.txt',
            'dir/com1',
            'a/../b',
            'a/./b',
            'a/b.',
            'café/photo.jpg',
            'folder with spaces/a (1).png',
            str_repeat('a/', 33) . 'file.txt',
            str_repeat('x', 260) . '.txt',
        ];
        foreach ($cloudKeys as $key) {
            $normResult = null;
            $normThrew = false;
            try {
                $normResult = $normalizer->normalize($key);
            } catch (InvalidPathException) {
                $normThrew = true;
            }

            $fastResult = null;
            $fastThrew = false;
            try {
                $fastResult = $normalizer->normalizeFastCloudKey($key);
            } catch (InvalidPathException) {
                $fastThrew = true;
            }

            self::assertSame($normThrew, $fastThrew, sprintf('normalizeFastCloudKey exception parity mismatch for "%s"', $key));
            self::assertSame($normResult, $fastResult, sprintf('normalizeFastCloudKey output parity mismatch for "%s"', $key));
        }
    }

    public function testTwigRuntimeBiDiSanitizationAndPickerMaxFilesNormalizer(): void
    {
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $runtime = new FileManagerTwigRuntime($urlGen);

        // Early-rejection path (no configProvider -> returns early) must strip BiDi RLO U+202E
        $spoofed = "invoice_\u{202E}gpj.exe";
        $desc = $runtime->describeFieldItem($spoofed, 'default', 'local', true, false);
        self::assertNull($desc['href']);
        self::assertStringNotContainsString("\u{202E}", $desc['name']);
        self::assertSame('invoice_gpj.exe', $desc['name']);

        // Invalid path traversal with BiDi control character must also be sanitized
        $traversal = "../\u{202E}evil.png";
        $descTraversal = $runtime->describeFieldItem($traversal, 'default', 'local', true, false);
        self::assertNull($descTraversal['href']);
        self::assertStringNotContainsString("\u{202E}", $descTraversal['name']);

        // FileManagerPickerType normalizes non-positive max_files to null while keeping positive integers
        $pickerType = new FileManagerPickerType();
        foreach ([-5, 0] as $nonPositive) {
            $resolver = new OptionsResolver();
            $pickerType->configureOptions($resolver);
            $resolved = $resolver->resolve(['max_files' => $nonPositive]);
            self::assertNull($resolved['max_files']);
        }
        $resolverPos = new OptionsResolver();
        $pickerType->configureOptions($resolverPos);
        self::assertSame(5, $resolverPos->resolve(['max_files' => 5])['max_files']);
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

    /**
     * @param array<string, mixed> $claims
     */
    private function signToken(array $claims, string $secret): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, 'liveux_fm_presign::' . $secret);

        return $payload . '.' . $sig;
    }
}
