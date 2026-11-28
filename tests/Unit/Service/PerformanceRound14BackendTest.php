<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use FilesystemIterator;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Config\ChainConfigProvider;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class PerformanceRound14BackendTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_r14_' . bin2hex(random_bytes(4));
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

    public function testAuthorizerMemoizesVoterDecisionsPerRequestAndResets(): void
    {
        $profile = $this->createProfile(['security' => ['voter_enabled' => true]]);
        $calls = 0;
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(static function () use (&$calls): bool {
            ++$calls;

            return true;
        });

        $authorizer = new FileManagerAuthorizer($authChecker, true);
        self::assertTrue($authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, 'a/b/c.jpg', 'local'));
        $afterFirst = $calls;
        self::assertGreaterThan(0, $afterFirst);

        // Repeating the same ancestor check or a sibling sharing 'a' and 'a/b' reuses cached VIEW decisions.
        self::assertTrue($authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, 'a/b/c.jpg', 'local'));
        self::assertSame($afterFirst, $calls, 'Repeated isPathAndAncestorsGranted must reuse memoized voter decisions');

        // reset() clears the per-request WeakMap memo cleanly.
        $authorizer->reset();
        self::assertTrue($authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, 'a/b/c.jpg', 'local'));
        self::assertSame($afterFirst * 2, $calls, 'reset() must clear FileManagerAuthorizer memo');
    }

    public function testVolumeRegistryAndFlysystemFactoryMemoizeAndResolveRawVolume(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'vols';
        mkdir($root, 0775, true);
        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root],
            volumes: [
                'dyn' => [
                    'label' => 'Dynamic',
                    'driver' => 'LocalFileSystem',
                    'path' => $root . '/{Y}/{m}/{d}',
                    'url_prefix' => '/uploads/{Y}',
                ],
            ],
            profiles: [
                'implicit_p' => [
                    'driver' => 'LocalFileSystem',
                    'path' => $root,
                    'url_prefix' => '/uploads',
                ],
                'dyn_p' => [
                    'volumes' => ['dyn'],
                ],
            ],
        );

        $resolver = new DynamicPathResolver();
        $factory = new FlysystemStorageFactory($resolver);
        $registry = new VolumeRegistry($config, $factory, $resolver);

        $implicitProfile = $config->getProfile('implicit_p');
        $v1 = $registry->getVolumeForProfile($implicitProfile);
        $v2 = $registry->getVolumeForProfile($implicitProfile);
        self::assertSame($v1, $v2, 'Implicit profile volume must be memoized per ProfileConfig instance');

        $dynProfile = $config->getProfile('dyn_p');
        $rawDyn = $registry->getRawVolumeForProfile($dynProfile, 'dyn');
        $res1 = $registry->resolveRawVolume($rawDyn);
        $res2 = $registry->getVolumeForProfile($dynProfile, 'dyn');
        self::assertSame($res1, $res2, 'Dynamic volume resolution must be memoized for same user/day');
        self::assertStringNotContainsString('{Y}', (string) $res1->path);

        // FlysystemStorageFactory::buildCacheKey memoizes static VolumeConfig instances.
        $buildKey = new ReflectionMethod($factory, 'buildCacheKey');
        $k1 = $buildKey->invoke($factory, $res1);
        $k2 = $buildKey->invoke($factory, $res1);
        self::assertSame($k1, $k2);
        $registry->reset();
        $res3 = $registry->resolveRawVolume($rawDyn);
        self::assertNotSame($res1, $res3, 'VolumeRegistry::reset() must clear dynamic memo');
    }

    public function testJsonFileMetadataStorageWritesCompactJsonAndReadsLegacyPrettyFiles(): void
    {
        $metaPath = $this->tempDir . DIRECTORY_SEPARATOR . 'metadata.json';
        // Write a legacy pretty-printed file with a decomposed UTF-8 key first.
        $decomposed = "local::/caf\u{0065}\u{0301}.png";
        $nfc = "local::/caf\u{00E9}.png";
        file_put_contents($metaPath, json_encode([
            $decomposed => ['alt' => 'Legacy Pretty'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $storage = new JsonFileMetadataStorage($metaPath);
        self::assertSame('Legacy Pretty', $storage->get($nfc)->alt, 'Legacy pretty-printed JSON with NFD keys must read cleanly');

        $storage->save('local::/photo.jpg', new FolderMetadata(alt: 'Compact Alt', color: '#2563eb'));
        $raw = (string) file_get_contents($metaPath);
        self::assertStringNotContainsString("\n    ", $raw, 'JsonFileMetadataStorage must write compact single-line JSON without JSON_PRETTY_PRINT');

        $storage->reset();
        self::assertSame('Compact Alt', $storage->get('local::/photo.jpg')->alt);
        self::assertSame('Legacy Pretty', $storage->get($nfc)->alt);
    }

    public function testChainConfigProviderIteratesLazilyWithoutEagerConstructorMaterialization(): void
    {
        $materialized = false;
        $lazyGen = (static function () use (&$materialized): iterable {
            $materialized = true;
            yield new YamlConfigProvider([], [], ['default' => ['driver' => 'LocalFileSystem']]);
        })();

        $chain = new ChainConfigProvider($lazyGen);
        self::assertFalse($materialized, 'ChainConfigProvider constructor must NOT eagerly materialize tagged providers');
        self::assertTrue($chain->hasProfile('default'));
        self::assertTrue($materialized);
    }

    public function testMetadataSyncListenerPreservesPrimaryExceptionWhenFlushBatchThrows(): void
    {
        $failingStorage = $this->createStub(FolderMetadataStorageInterface::class);
        $failingStorage->method('delete')->willThrowException(new RuntimeException('Flush storage failure'));

        $listener = new MetadataSyncListener($failingStorage);
        $caught = null;
        try {
            $listener->runInBatch(static function () use ($listener): void {
                // Queue a delete so flushBatch() triggers $failingStorage->delete() inside finally
                $vol = new VolumeConfig('local', 'Local', 'local', 'LocalFileSystem', '/tmp');
                $profile = (new YamlConfigProvider([], [], ['default' => ['driver' => 'LocalFileSystem']]))->getProfile('default');
                $listener->onFileDeleted(new FileDeletedEvent($profile, $vol, 'a.txt', 'local::/a.txt'));
                throw new RuntimeException('Primary operation exception');
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        self::assertNotNull($caught);
        self::assertSame('Primary operation exception', $caught->getMessage(), 'MetadataSyncListener::runInBatch() must not let flushBatch() mask the primary exception');
    }

    public function testPresignedUploadRejectsReplayAndProtectsPreExistingObjectOnSizeMismatch(): void
    {
        $uploadDir = $this->tempDir . DIRECTORY_SEPARATOR . 'presign';
        mkdir($uploadDir, 0775, true);
        // Existing file created earlier by another user
        $existingFile = $uploadDir . DIRECTORY_SEPARATOR . 'existing.txt';
        file_put_contents($existingFile, 'pre-existing-content-from-other-user');
        $oldTime = time() - 3600;
        @touch($existingFile, $oldTime);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $uploadDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'overwrite_policy' => 'deny',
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
        $replayCache = new ArrayAdapter();
        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, $factory),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'r14-secret',
            replayCache: $replayCache,
        );
        $profile = $provider->getProfile('default');
        $userId = (new DynamicPathResolver())->getCurrentUserId();

        // 1. Size mismatch against pre-existing file (mtime < iat) must reject WITHOUT deleting existing file!
        $claimsMismatch = [
            'mode' => 'single',
            'uid' => '',
            'p' => 'default',
            'v' => 's3',
            'u' => $userId,
            'path' => 'existing.txt',
            'size' => 99999,
            'mime' => 'text/plain',
            'exp' => time() + 600,
            'iat' => time(),
            'jti' => bin2hex(random_bytes(16)),
            'ow' => false,
        ];
        $tokenMismatch = $this->signToken($claimsMismatch, 'r14-secret');
        $mismatchThrown = false;
        try {
            $service->complete($profile, $tokenMismatch, 's3');
        } catch (FileManagerException) {
            $mismatchThrown = true;
        }
        self::assertTrue($mismatchThrown, 'Size mismatch must throw FileManagerException');
        self::assertFileExists($existingFile, 'Presigned complete() must NOT delete an older object (mtime < iat) on size mismatch');

        // 2. Successful complete() consumes jti; replaying the exact same token must be rejected!
        $freshFile = $uploadDir . DIRECTORY_SEPARATOR . 'fresh.txt';
        file_put_contents($freshFile, 'hello');
        $claimsReplay = [
            'mode' => 'single',
            'uid' => '',
            'p' => 'default',
            'v' => 's3',
            'u' => $userId,
            'path' => 'fresh.txt',
            'size' => 5,
            'mime' => 'text/plain',
            'exp' => time() + 600,
            'iat' => time() - 5,
            'jti' => bin2hex(random_bytes(16)),
            'ow' => false,
        ];
        $tokenReplay = $this->signToken($claimsReplay, 'r14-secret');
        $first = $service->complete($profile, $tokenReplay, 's3');
        self::assertTrue($first['completed']);

        $replayThrown = false;
        try {
            $service->complete($profile, $tokenReplay, 's3');
        } catch (FileManagerException) {
            $replayThrown = true;
        }
        self::assertTrue($replayThrown, 'Replaying a consumed presigned completion token (same jti) must be rejected');
    }

    public function testDirectoryListerPrecomputesSortKeysAndFastProbesManagedLocalFallback(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'lister';
        mkdir($root . DIRECTORY_SEPARATOR . 'docs', 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'b.txt', 'b');
        file_put_contents($root . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'a.txt', 'a');

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root, 'cache' => ['enabled' => true, 'ttl' => 3600]],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root, 'url_prefix' => '/uploads'],
            ],
            profiles: [
                'default' => ['volumes' => ['local'], 'locale' => 'en', 'security' => ['voter_enabled' => false]],
            ],
        );
        $normalizer = new PathNormalizer();
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()));
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $lister = new DirectoryLister($registry, $normalizer, $cache, new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'lister_meta.json'));
        $profile = $config->getProfile('default');

        $localVol = $registry->getVolumeForProfile($profile, 'local');
        $fallback = $lister->resolveExistingPath($profile, $localVol, 'docs/missing/deep');
        self::assertSame('docs', $fallback['path']);
        self::assertTrue($fallback['fallbackApplied']);

        $listing = $lister->list($profile, 'local', 'docs', 1, 24);
        self::assertSame(['a.txt', 'b.txt'], array_map(static fn ($i): string => $i->name, $listing->items));

        // Second call serves from cache and reuses precomputed `_sk` sort keys
        $listing2 = $lister->list($profile, 'local', 'docs', 1, 24);
        self::assertTrue($listing2->fromCache);
        self::assertSame(['a.txt', 'b.txt'], array_map(static fn ($i): string => $i->name, $listing2->items));
    }

    public function testBrowserComponentRound14ChromeLabelsMemoizationAndCoreI18nEmptyPruning(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'ssr_r14';
        mkdir($root, 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'doc.pdf', '%PDF-1.4');

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root, 'url_prefix' => '/uploads'],
            ],
            profiles: [
                'default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => false]],
            ],
        );
        $normalizer = new PathNormalizer();
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($config, $factory);
        $lister = new DirectoryLister($registry, $normalizer, new DirectoryCacheManager(null), new JsonFileMetadataStorage($this->tempDir . DIRECTORY_SEPARATOR . 'ssr_meta.json'));
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturn('/_liveux-file-manager/download');

        $comp = new BrowserComponent(
            configProvider: $config,
            volumeRegistry: $registry,
            directoryLister: $lister,
            trashManager: null,
            thumbnailManager: null,
            zipArchiveService: null,
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            iconSetRegistry: new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons'),
            csrfValidator: new CsrfRequestValidator(null, false),
            messageTranslator: new MessageTranslator(),
            authorizer: new FileManagerAuthorizer(null, false),
        );
        $comp->mount('default', 'local', '', false, 'inline', 'classic', 'en');

        $chrome1 = $comp->getChromeLabels();
        $chrome2 = $comp->getChromeLabels();
        self::assertSame($chrome1, $chrome2);
        self::assertArrayHasKey('actions.refresh', $chrome1);
        self::assertArrayHasKey('sidebar.title', $chrome1);
        self::assertArrayHasKey('footer.hint', $chrome1);

        // Round 15: empty.folder and empty.drop_hint stay in coreI18nJson so navigating into an empty subfolder before /api/i18n never renders raw keys
        $coreI18n = $comp->getCoreI18nJson();
        self::assertArrayHasKey('empty.folder', $coreI18n);
        self::assertArrayHasKey('empty.drop_hint', $coreI18n);
        self::assertArrayHasKey('empty.folder', $comp->getI18nJson());
    }

    public function testStorageQuotaAdjustCachedUsedBytesWorksSafelyUnderActiveQuota(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'quota_r14';
        mkdir($root, 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'seed.bin', str_repeat('a', 100));

        $config = new YamlConfigProvider(
            defaults: ['base_path' => $root, 'cache' => ['enabled' => true, 'ttl' => 3600]],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $root],
            ],
            profiles: [
                'default' => ['volumes' => ['local'], 'storage_quota' => '10M', 'security' => ['voter_enabled' => false]],
            ],
        );
        $normalizer = new PathNormalizer();
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()));
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $quota = new StorageQuotaChecker($registry, $normalizer, $cache);
        $profile = $config->getProfile('default');

        self::assertSame(100, $quota->getUsedBytes($profile, 'local'));
        self::assertTrue($quota->adjustCachedUsedBytes($profile, 'local', 50, 'local::/added.bin'));
        self::assertSame(150, $quota->getUsedBytes($profile, 'local'));
        self::assertTrue($quota->consumeAdjustedFlag('local::/added.bin'));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createProfile(array $overrides = []): ProfileConfig
    {
        $cfg = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => array_merge(['volumes' => ['local']], $overrides),
            ],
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
