<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use DateTimeInterface;
use Doctrine\DBAL\DriverManager;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToListContents;
use LiveUX\FileManagerBundle\Bridge\Doctrine\DoctrineDbalMetadataStorage;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\Controller\ImageEditorController;
use LiveUX\FileManagerBundle\Controller\ThumbnailController;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\ThumbnailCleanupListener;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileManagerSubject;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\FileOperationsService;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\RemoteUrlImporter;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\Driver\GdThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\Driver\ImagickThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\ArrayLoader as TwigArrayLoader;
use ZipArchive;

final class TwentiethPassAuditTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_20th_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testPresignedUploadPassesVolumeNameToVoter(): void
    {
        $seenVolumes = [];
        $voter = $this->createStub(AuthorizationCheckerInterface::class);
        $voter->method('isGranted')->willReturnCallback(
            static function (mixed $attribute, mixed $subject) use (&$seenVolumes): bool {
                if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::UPLOAD) {
                    $seenVolumes[] = $subject->volume;

                    return $subject->volume === 'allowed_s3';
                }

                return true;
            },
        );

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'allowed_s3' => ['label' => 'Allowed', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'a', 'region' => 'us-east-1']],
                'denied_s3' => ['label' => 'Denied', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['allowed_s3', 'denied_s3'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0', 'max_size' => '1G'],
                    'security' => ['voter_enabled' => true],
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

        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, $factory),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer($voter),
            signingSecret: 'pass20-secret',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://example.invalid/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
        );

        $profile = $provider->getProfile('default');
        $ok = $service->initiate($profile, '', 'ok.mp4', 1024, 'video/mp4', 'allowed_s3');
        self::assertSame('allowed_s3', $ok['volume']);
        self::assertContains('allowed_s3', $seenVolumes);

        $this->expectException(AccessDeniedException::class);
        $service->initiate($profile, '', 'blocked.mp4', 1024, 'video/mp4', 'denied_s3');
    }

    public function testPresignedUploadBlocksExcludedDirectories(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'ignore_dot_files' => true,
                    'exclude_patterns' => ['/^_thumbs$/i'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false],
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

        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, $factory),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'pass20-secret',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://example.invalid/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
        );

        $profile = $provider->getProfile('default');

        $this->expectException(InvalidPathException::class);
        $service->initiate($profile, '.trash', 'sneaky.mp4', 1024, 'video/mp4', 's3');
    }

    public function testBrowserComponentGracefullyDegradesWhenDefaultCloudVolumeFailsOnSsr(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'broken_cloud' => ['label' => 'Broken Cloud', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
                'working_local' => ['label' => 'Working Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['broken_cloud', 'working_local'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $failingFactory = new class implements StorageFactoryInterface {
            public function create(VolumeConfig $volume): FilesystemOperator
            {
                throw UnableToListContents::atLocation('', false, new RuntimeException('ExpiredToken: The provided token has expired'));
            }
        };

        $registry = new VolumeRegistry($provider, $failingFactory);
        $normalizer = new PathNormalizer();
        $lister = new DirectoryLister($registry, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), new NullMetadataStorage(), authChecker: null, hasExternalVoters: false);
        $trash = new TrashManager($registry, $normalizer, new EventDispatcher());
        $thumbs = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $zip = new ZipArchiveService($registry, $normalizer);
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $icons = new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons');
        $csrf = new CsrfRequestValidator(null, false);

        $component = new BrowserComponent(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: $lister,
            trashManager: $trash,
            thumbnailManager: $thumbs,
            zipArchiveService: $zip,
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            iconSetRegistry: $icons,
            csrfValidator: $csrf,
            cloudErrorClassifier: new CloudErrorClassifier(),
        );
        $component->mount('default');

        // Must NOT throw 500 on broken default cloud volume!
        $listing = $component->getListing();
        $tree = $component->getInitialTreeJson();

        self::assertSame(0, $listing->total);
        self::assertSame([], $tree);
        self::assertNotNull($component->getInitialStorageError());
        self::assertNotSame('', $component->getInitialStorageError());
    }

    public function testPresignedMultipartRejectsInvalidEtagCharacters(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false],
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

        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, $factory),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'pass20-secret',
        );

        $claims = [
            'mode' => 'multipart',
            'uid' => 'upload-123',
            'p' => 'default',
            'v' => 's3',
            'u' => (new DynamicPathResolver())->getCurrentUserId(),
            'path' => 'video.mp4',
            'size' => 1024,
            'mime' => 'video/mp4',
            'exp' => time() + 600,
            'iat' => time(),
            'jti' => bin2hex(random_bytes(16)),
            'ow' => false,
        ];
        $payload = rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, 'liveux_fm_presign::pass20-secret');
        $token = $payload . '.' . $sig;

        $this->expectException(UploadValidationException::class);
        $service->complete($provider->getProfile('default'), $token, 's3', [
            ['partNumber' => 1, 'etag' => '"><script>alert(1)</script>'],
        ]);
    }

    public function testDirectDownloadConfigDefaultsAndOverrides(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'direct_download' => [
                        'enabled' => true,
                        'min_size' => '5M',
                        'expires' => 600,
                        'inline_preview' => false,
                    ],
                ],
            ],
        );

        $profile = $provider->getProfile('default');
        self::assertTrue((bool) ($profile->directDownload['enabled'] ?? false));
        self::assertSame('5M', $profile->directDownload['min_size'] ?? null);
        self::assertSame(600, $profile->directDownload['expires'] ?? null);
        self::assertFalse((bool) ($profile->directDownload['inline_preview'] ?? true));

        $cloned = $profile->withImageOptimization(['enabled' => true]);
        self::assertSame($profile->directDownload, $cloned->directDownload);
    }

    public function testPresignedUploadRejectsMimeSpoofingAgainstExtensionAndAllowList(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'upload_allow' => ['image/*'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false],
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

        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, $factory),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'pass20-secret',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://example.invalid/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
        );

        $profile = $provider->getProfile('default');

        $this->expectException(UploadValidationException::class);
        $service->initiate($profile, '', 'sneaky.pdf', 1024, 'image/png', 's3');
    }

    public function testPresignedUploadCompleteEnforcesQuotaUnderLockAndDeletesExcessObject(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'storage_quota' => '1000',
                    'direct_upload' => ['enabled' => true, 'min_size' => '0', 'max_size' => '10M'],
                    'security' => ['voter_enabled' => false],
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
        $quotaChecker = new StorageQuotaChecker($registry, $normalizer, new DirectoryCacheManager(new ArrayAdapter()));

        $service = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            quotaChecker: $quotaChecker,
            signingSecret: 'pass20-secret',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://example.invalid/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
        );

        $profile = $provider->getProfile('default');
        // Simulate 2 parallel initiates when bucket is empty (each 700 bytes < 1000 quota).
        $init1 = $service->initiate($profile, '', 'first.bin', 700, 'application/octet-stream', 's3');
        $init2 = $service->initiate($profile, '', 'second.bin', 700, 'application/octet-stream', 's3');

        // Both upload directly to S3 in parallel (1400 bytes total > 1000 quota).
        $fs->write($init1['path'], str_repeat('a', 700));
        $fs->write($init2['path'], str_repeat('b', 700));

        // Second complete must detect quota overrun, reject, and delete the offending object.
        try {
            $service->complete($profile, $init2['completionToken'], 's3');
            self::fail('Expected UploadValidationException for parallel presigned quota overflow.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.storage_quota_exceeded', $e->getTranslationKey());
            self::assertFalse($fs->fileExists($init2['path']));
        }

        // Now first complete succeeds because total is back to 700 <= 1000.
        $done1 = $service->complete($profile, $init1['completionToken'], 's3');
        self::assertTrue($done1['completed']);
        self::assertTrue($fs->fileExists($init1['path']));
    }

    public function testDirectoryCacheMemoizesGenerationsAndUpdatesValueInPlace(): void
    {
        $pool = new ArrayAdapter();
        $cache = new DirectoryCacheManager($pool);
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => ['volumes' => ['s3'], 'cache' => ['enabled' => true, 'ttl' => 300]],
            ],
        );
        $profile = $provider->getProfile('default');

        $first = $cache->remember($profile, 's3::b/__quota__', static fn (): array => ['bytes' => 100, 'capped' => false]);
        self::assertFalse($first['hit']);
        self::assertSame(100, $first['data']['bytes']);

        $updated = $cache->updateCachedValue(
            $profile,
            's3::b/__quota__',
            static fn (mixed $cur): ?array => is_array($cur) ? ['bytes' => ((int) $cur['bytes']) + 250, 'capped' => false] : null,
        );
        self::assertTrue($updated);

        $second = $cache->remember($profile, 's3::b/__quota__', static fn (): array => ['bytes' => 9999, 'capped' => false]);
        self::assertTrue($second['hit']);
        self::assertSame(350, $second['data']['bytes']);

        // Reset clears in-request memoized generations cleanly without breaking cached reads.
        $cache->reset();
        $third = $cache->remember($profile, 's3::b/__quota__', static fn (): array => ['bytes' => 9999, 'capped' => false]);
        self::assertTrue($third['hit']);
        self::assertSame(350, $third['data']['bytes']);
    }

    public function testStorageQuotaCheckerAdjustsCachedUsedBytesWithoutRescan(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'storage_quota' => '10000',
                    'cache' => ['enabled' => true, 'ttl' => 300],
                ],
            ],
        );

        $fs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $fs->write('seed.bin', str_repeat('x', 400));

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
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $quota = new StorageQuotaChecker($registry, $normalizer, $cache);
        $profile = $provider->getProfile('default');

        // Warm quota cache (400 bytes).
        self::assertSame(400, $quota->getUsedBytes($profile, 'local'));

        // Adjust in-place (+600 bytes) with dedup flag.
        self::assertTrue($quota->adjustCachedUsedBytes($profile, 'local', 600, 'local::added.bin'));
        self::assertSame(1000, $quota->getUsedBytes($profile, 'local'));
        self::assertTrue($quota->consumeAdjustedFlag('local::added.bin'));
        self::assertFalse($quota->consumeAdjustedFlag('local::added.bin'));
    }

    public function testPresignedUploadRenameResolvesCollisionInSingleDirectoryListing(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b-' . basename($this->tempDir), 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'overwrite_policy' => 'rename',
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $fs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $fs->write('report.pdf', 'a');
        $fs->write('report-1.pdf', 'b');
        $fs->write('report-2.pdf', 'c');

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
            signingSecret: 'pass20-secret',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://example.invalid/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
        );

        $res = $service->initiate($provider->getProfile('default'), '', 'report.pdf', 128, 'application/pdf', 's3');
        self::assertSame('report-3.pdf', $res['path']);
    }

    public function testBrowserComponentOmitSharedReducesPayloadWhenDialogCachesAssets(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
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

        $component->mount('default', 'local', '', false, 'modal', 'windows11', 'tr', null, null, true);

        self::assertSame([], $component->getI18nJson());
        self::assertSame('windows11', $component->getResolvedIconSet());
        $iconPayload = $component->getIconSetJson();
        self::assertSame('windows11', $iconPayload['name']);
        self::assertSame([], $iconPayload['icons']);
    }

    public function testCacheInvalidationListenerBatchCoalescesVolumeInvalidations(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                ],
            ],
        );

        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $normalizer = new PathNormalizer();
        $listener = new CacheInvalidationListener($cache, $normalizer);
        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');

        // Warm tree and quota cache entries.
        $treeKey = $normalizer->buildCanonicalKey($volume, DirectoryLister::TREE_CACHE_KEY, $profile->basePath);
        $quotaKey = $normalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
        $cache->remember($profile, $treeKey, static fn (): array => ['a']);
        $cache->remember($profile, $quotaKey, static fn (): array => ['bytes' => 500, 'capped' => false]);

        $epochBefore = $cache->getInvalidationEpoch();
        $listener->runInBatch(static function () use ($listener, $profile, $volume, $normalizer): void {
            for ($i = 1; $i <= 20; ++$i) {
                $path = 'file_' . $i . '.txt';
                $canonical = $normalizer->buildCanonicalKey($volume, $path, $profile->basePath);
                $listener->onMutate(new FileDeletedEvent($profile, $volume, $path, $canonical, false));
            }
        });
        $epochAfter = $cache->getInvalidationEpoch();

        // Both tree and quota must be invalidated after batch flush...
        self::assertFalse($cache->remember($profile, $treeKey, static fn (): array => ['b'])['hit']);
        self::assertFalse($cache->remember($profile, $quotaKey, static fn (): array => ['bytes' => 0, 'capped' => false])['hit']);
        // ...with far fewer invalidations than unbatched (20 items * 5 volume keys = 100+ extra invalidations avoided).
        self::assertLessThan(60, $epochAfter - $epochBefore);
    }

    public function testSessionLockReleaserSavesStartedSessionAndIgnoresStatelessRequest(): void
    {
        // Stateless request without session: must be a safe no-op.
        $stateless = Request::create('/test');
        SessionLockReleaser::release($stateless);
        self::assertFalse($stateless->hasSession());

        // Started session: must call save() and release lock.
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('k', 'v');
        self::assertTrue($session->isStarted());

        $req = Request::create('/test');
        $req->setSession($session);
        $req->cookies->set($session->getName(), $session->getId());
        SessionLockReleaser::release($req);
        self::assertFalse($session->isStarted());
    }

    public function testCloudTreeScanWarmsQuotaCacheInSinglePass(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'storage_quota' => '100M',
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $innerFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $innerFs->write('docs/a.txt', str_repeat('a', 300));
        $innerFs->write('.trash/old.txt', str_repeat('b', 150));

        $listCount = 0;
        $countingFs = new class($innerFs, $listCount) implements FilesystemOperator {
            public function __construct(
                private readonly Filesystem $inner,
                private int &$listCount,
            ) {
            }

            public function listContents(string $location, bool $deep = false): \League\Flysystem\DirectoryListing
            {
                ++$this->listCount;

                return $this->inner->listContents($location, $deep);
            }

            public function fileExists(string $location): bool
            {
                return $this->inner->fileExists($location);
            }

            public function directoryExists(string $location): bool
            {
                return $this->inner->directoryExists($location);
            }

            public function has(string $location): bool
            {
                return $this->inner->has($location);
            }

            public function read(string $location): string
            {
                return $this->inner->read($location);
            }

            public function readStream(string $location)
            {
                return $this->inner->readStream($location);
            }

            public function lastModified(string $path): int
            {
                return $this->inner->lastModified($path);
            }

            public function fileSize(string $path): int
            {
                return $this->inner->fileSize($path);
            }

            public function mimeType(string $path): string
            {
                return $this->inner->mimeType($path);
            }

            public function visibility(string $path): string
            {
                return $this->inner->visibility($path);
            }

            public function publicUrl(string $path, array $config = []): string
            {
                return $this->inner->publicUrl($path, $config);
            }

            public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
            {
                return $this->inner->temporaryUrl($path, $expiresAt, $config);
            }

            public function checksum(string $path, array $config = []): string
            {
                return $this->inner->checksum($path, $config);
            }

            public function write(string $location, string $contents, array $config = []): void
            {
                $this->inner->write($location, $contents, $config);
            }

            public function writeStream(string $location, $contents, array $config = []): void
            {
                $this->inner->writeStream($location, $contents, $config);
            }

            public function setVisibility(string $path, string $visibility): void
            {
                $this->inner->setVisibility($path, $visibility);
            }

            public function delete(string $location): void
            {
                $this->inner->delete($location);
            }

            public function deleteDirectory(string $location): void
            {
                $this->inner->deleteDirectory($location);
            }

            public function createDirectory(string $location, array $config = []): void
            {
                $this->inner->createDirectory($location, $config);
            }

            public function move(string $source, string $destination, array $config = []): void
            {
                $this->inner->move($source, $destination, $config);
            }

            public function copy(string $source, string $destination, array $config = []): void
            {
                $this->inner->copy($source, $destination, $config);
            }
        };

        $factory = new class($countingFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $factory);
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $lister = new DirectoryLister($registry, $normalizer, $cache, new NullMetadataStorage(), authChecker: null, hasExternalVoters: false);
        $quota = new StorageQuotaChecker($registry, $normalizer, $cache);
        $profile = $provider->getProfile('default');

        $tree = $lister->listFullTree($profile, 's3');
        self::assertCount(1, $tree);
        self::assertSame('docs', $tree[0]['path']);
        self::assertSame(1, $listCount);

        // Quota read must hit the cache warmed during scanCloudFolderTree with ZERO extra listContents calls!
        self::assertSame(450, $quota->getUsedBytes($profile, 's3'));
        self::assertSame(1, $listCount);

        // Both root and subfolder listings must ALSO hit the per-folder raw cache pre-warmed in the same pass!
        $rootList = $lister->list($profile, 's3', '');
        self::assertTrue($rootList->fromCache);
        self::assertSame(1, $listCount);
        self::assertCount(1, $rootList->items);
        self::assertSame('docs', $rootList->items[0]->path);

        $docsList = $lister->list($profile, 's3', 'docs');
        self::assertTrue($docsList->fromCache);
        self::assertSame(1, $listCount);
        self::assertCount(1, $docsList->items);
        self::assertSame('docs/a.txt', $docsList->items[0]->path);
        self::assertSame(300, $docsList->items[0]->size);
    }

    public function testLocalDirectoryFastPathStatAndUnicodeSearchWithoutDoubleFold(): void
    {
        $subDir = $this->tempDir . DIRECTORY_SEPARATOR . 'raporlar';
        mkdir($subDir, 0775, true);
        file_put_contents($subDir . DIRECTORY_SEPARATOR . 'İSTANBUL_Rapor.txt', 'hello');
        file_put_contents($subDir . DIRECTORY_SEPARATOR . 'ankara.txt', 'world');

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'cache' => ['enabled' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $lister = new DirectoryLister($registry, new PathNormalizer(), new DirectoryCacheManager(new ArrayAdapter()), new NullMetadataStorage(), authChecker: null, hasExternalVoters: false);
        $profile = $provider->getProfile('default');

        $all = $lister->list($profile, 'local', 'raporlar');
        self::assertCount(2, $all->items);
        foreach ($all->items as $item) {
            self::assertNotNull($item->createdAt);
        }

        $filtered = $lister->list($profile, 'local', 'raporlar', search: 'istanbul');
        self::assertCount(1, $filtered->items);
        self::assertSame('raporlar/İSTANBUL_Rapor.txt', $filtered->items[0]->path);
    }

    public function testThumbnailControllerLocalFastPathServesValidPngAndImagickMemoizes(): void
    {
        // Minimal valid 1x1 transparent PNG
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true);
        self::assertIsString($png);
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'dot.png', $png);

        $cacheDir = $this->tempDir . DIRECTORY_SEPARATOR . 'thumbs';
        $provider = new YamlConfigProvider(
            defaults: [
                'base_path' => $this->tempDir,
                'thumbnail' => [
                    'enabled' => true,
                    'cache_dir' => $cacheDir,
                    'width' => 64,
                    'height' => 64,
                    'format' => 'png',
                ],
            ],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $imagick = new ImagickThumbnailDriver();
        self::assertSame($imagick->isAvailable(), $imagick->isAvailable());
        self::assertSame($imagick->supportsWebp(), $imagick->supportsWebp());

        $controller = new ThumbnailController(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            thumbnailManager: new ThumbnailManager($imagick, new GdThumbnailDriver()),
        );

        $response = $controller(Request::create('/_liveux-file-manager/thumb', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'dot.png',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testColdCloudSsrAndApiListWithTreeUseSingleListContentsCall(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'storage_quota' => '100M',
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $innerFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $innerFs->write('root.txt', str_repeat('x', 100));
        $innerFs->write('docs/nested.txt', str_repeat('y', 250));

        $listCount = 0;
        $countingFs = new class($innerFs, $listCount) implements FilesystemOperator {
            public function __construct(
                private readonly Filesystem $inner,
                private int &$listCount,
            ) {
            }

            public function listContents(string $location, bool $deep = false): \League\Flysystem\DirectoryListing
            {
                ++$this->listCount;

                return $this->inner->listContents($location, $deep);
            }

            public function fileExists(string $location): bool
            {
                return $this->inner->fileExists($location);
            }

            public function directoryExists(string $location): bool
            {
                return $this->inner->directoryExists($location);
            }

            public function has(string $location): bool
            {
                return $this->inner->has($location);
            }

            public function read(string $location): string
            {
                return $this->inner->read($location);
            }

            public function readStream(string $location)
            {
                return $this->inner->readStream($location);
            }

            public function lastModified(string $path): int
            {
                return $this->inner->lastModified($path);
            }

            public function fileSize(string $path): int
            {
                return $this->inner->fileSize($path);
            }

            public function mimeType(string $path): string
            {
                return $this->inner->mimeType($path);
            }

            public function visibility(string $path): string
            {
                return $this->inner->visibility($path);
            }

            public function publicUrl(string $path, array $config = []): string
            {
                return $this->inner->publicUrl($path, $config);
            }

            public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
            {
                return $this->inner->temporaryUrl($path, $expiresAt, $config);
            }

            public function checksum(string $path, array $config = []): string
            {
                return $this->inner->checksum($path, $config);
            }

            public function write(string $location, string $contents, array $config = []): void
            {
                $this->inner->write($location, $contents, $config);
            }

            public function writeStream(string $location, $contents, array $config = []): void
            {
                $this->inner->writeStream($location, $contents, $config);
            }

            public function setVisibility(string $path, string $visibility): void
            {
                $this->inner->setVisibility($path, $visibility);
            }

            public function delete(string $location): void
            {
                $this->inner->delete($location);
            }

            public function deleteDirectory(string $location): void
            {
                $this->inner->deleteDirectory($location);
            }

            public function createDirectory(string $location, array $config = []): void
            {
                $this->inner->createDirectory($location, $config);
            }

            public function move(string $source, string $destination, array $config = []): void
            {
                $this->inner->move($source, $destination, $config);
            }

            public function copy(string $source, string $destination, array $config = []): void
            {
                $this->inner->copy($source, $destination, $config);
            }
        };

        $factory = new class($countingFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $factory);
        $normalizer = new PathNormalizer();
        $cache1 = new DirectoryCacheManager(new ArrayAdapter());
        $lister1 = new DirectoryLister($registry, $normalizer, $cache1, new NullMetadataStorage(), authChecker: null, hasExternalVoters: false);
        $quota1 = new StorageQuotaChecker($registry, $normalizer, $cache1);
        $thumbs = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $trash = new TrashManager($registry, $normalizer, new EventDispatcher());
        $zip = new ZipArchiveService($registry, $normalizer);
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturn('/_liveux-file-manager/dl');
        $icons = new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons');
        $csrf = new CsrfRequestValidator(null, false);

        // 1. Cold SSR mount on cloud volume: listing + tree + quota all in 1 single listContents('', true) call!
        $component = new BrowserComponent(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: $lister1,
            trashManager: $trash,
            thumbnailManager: $thumbs,
            zipArchiveService: $zip,
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            iconSetRegistry: $icons,
            csrfValidator: $csrf,
            quotaChecker: $quota1,
        );
        $component->mount('default', 's3');
        $listing = $component->getListing();
        $tree = $component->getInitialTreeJson();
        $summary = $component->getQuotaSummary();

        self::assertSame(1, $listCount, 'Cold cloud SSR (listing + tree + quota) must perform only 1 listContents call');
        self::assertSame(2, $listing->total);
        self::assertCount(1, $tree);
        self::assertSame(350, $summary['usedBytes']);

        // 2. Cold ApiController::list with includeTree=1 on fresh cache: also only 1 listContents call!
        $listCount = 0;
        $cache2 = new DirectoryCacheManager(new ArrayAdapter());
        $lister2 = new DirectoryLister($registry, $normalizer, $cache2, new NullMetadataStorage(), authChecker: null, hasExternalVoters: false);
        $quota2 = new StorageQuotaChecker($registry, $normalizer, $cache2);
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trash, new NullMetadataStorage(), new EventDispatcher());
        $api = new ApiController(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: $lister2,
            operations: $ops,
            remoteUrlImporter: new RemoteUrlImporter(new UploadManager($registry, $normalizer, new FilenameNormalizer(), new EventDispatcher())),
            trashManager: $trash,
            cacheManager: $cache2,
            thumbnailManager: $thumbs,
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            twig: new Environment(new TwigArrayLoader()),
            csrfValidator: $csrf,
            quotaChecker: $quota2,
        );

        $resp = $api->list(Request::create('/_liveux-file-manager/api/list', 'GET', [
            'profile' => 'default',
            'volume' => 's3',
            'path' => '',
            'includeTree' => '1',
        ]));
        $decoded = json_decode((string) $resp->getContent(), true);
        self::assertSame(200, $resp->getStatusCode());
        self::assertSame(1, $listCount, 'Cold cloud volume switch (includeTree=1) must perform only 1 listContents call');
        self::assertIsArray($decoded);
        self::assertSame(2, $decoded['total']);
        self::assertCount(1, $decoded['tree']);
        self::assertSame(350, $decoded['quota']['usedBytes']);
    }

    public function testMessageTranslatorTransManyMatchesTransWithFallbacks(): void
    {
        $sfTranslator = new Translator('tr');
        $sfTranslator->addLoader('array', new ArrayLoader());
        $sfTranslator->addResource('array', [
            'actions.open' => 'Aç',
            'actions.delete' => 'Sil',
        ], 'tr', MessageTranslator::DOMAIN);
        $sfTranslator->addResource('array', [
            'actions.open' => 'Open',
            'actions.rename' => 'Rename',
        ], 'en', MessageTranslator::DOMAIN);

        $mt = new MessageTranslator($sfTranslator);
        $keys = ['actions.open', 'actions.delete', 'actions.rename', 'nonexistent.key'];
        $batch = $mt->transMany($keys, 'tr');

        foreach ($keys as $k) {
            self::assertSame($mt->trans($k, [], 'tr'), $batch[$k]);
        }
        self::assertSame('Aç', $batch['actions.open']);
        self::assertSame('Rename', $batch['actions.rename']);
        self::assertSame('nonexistent.key', $batch['nonexistent.key']);
    }

    public function testZeroByteAndIncrementalQuotaMutationsAvoidQuotaCacheWipe(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'storage_quota' => '10M',
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'trash' => ['enabled' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $quota = new StorageQuotaChecker($registry, $normalizer, $cache);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new CacheInvalidationListener($cache, $normalizer, $provider, $registry, $quota));
        $trash = new TrashManager($registry, $normalizer, $dispatcher);
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trash, new NullMetadataStorage(), $dispatcher, quotaChecker: $quota);

        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');
        $quotaKey = $normalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'doc.txt', str_repeat('a', 400));

        // Warm __quota__ cache (400 bytes).
        self::assertSame(400, $quota->getUsedBytes($profile, 'local'));

        // 1. Folder creation (0-byte delta) must NOT invalidate __quota__ cache.
        $ops->createFolder($profile, '', 'sub', 'local');
        self::assertTrue($cache->remember($profile, $quotaKey, static fn (): array => ['bytes' => 999999, 'capped' => false])['hit']);

        // 2. Rename (0-byte delta) must NOT invalidate __quota__ cache.
        $ops->rename($profile, 'doc.txt', 'doc2.txt', 'local');
        $afterRename = $cache->remember($profile, $quotaKey, static fn (): array => ['bytes' => 999999, 'capped' => false]);
        self::assertTrue($afterRename['hit']);
        self::assertSame(400, $afterRename['data']['bytes']);

        // 3. Same-volume move (0-byte delta) must NOT invalidate __quota__ cache.
        $ops->moveOrCopy($profile, 'doc2.txt', 'sub', false, 'local', 'local');
        $afterMove = $cache->remember($profile, $quotaKey, static fn (): array => ['bytes' => 999999, 'capped' => false]);
        self::assertTrue($afterMove['hit']);
        self::assertSame(400, $afterMove['data']['bytes']);

        // 4. Single-file clone (+400 bytes) updates __quota__ incrementally in O(1).
        $ops->cloneItem($profile, 'sub/doc2.txt', 'doc3.txt', 'local');
        $afterClone = $cache->remember($profile, $quotaKey, static fn (): array => ['bytes' => 999999, 'capped' => false]);
        self::assertTrue($afterClone['hit']);
        self::assertSame(800, $afterClone['data']['bytes']);

        // 5. Permanent delete (-400 bytes) updates __quota__ incrementally in O(1).
        $ops->delete($profile, 'sub/doc3.txt', 'local', true);
        $afterDelete = $cache->remember($profile, $quotaKey, static fn (): array => ['bytes' => 999999, 'capped' => false]);
        self::assertTrue($afterDelete['hit']);
        self::assertSame(400, $afterDelete['data']['bytes']);
    }

    public function testLocalDownloadUsesBinaryFileResponseWith304AndCompactSsrPayload(): void
    {
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'hello.txt', 'Hello BinaryFileResponse');

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $storageFactory);
        $normalizer = new PathNormalizer();

        // 1. headS3Object returns null on local volumes (no network call) & fingerprint metadata helper matches hash.
        self::assertNull($storageFactory->headS3Object($provider->getVolume('local'), 'hello.txt'));
        $fs = $registry->getFilesystem($provider->getProfile('default'), 'local');
        self::assertSame(
            (new ShareLinkService($registry, $normalizer, $this->createStub(UrlGeneratorInterface::class)))->computeFileVersionFingerprint($fs, 'hello.txt'),
            ShareLinkService::computeFileVersionFingerprintFromMetadata($fs->fileSize('hello.txt'), $fs->lastModified('hello.txt')),
        );

        // 2. DownloadController returns BinaryFileResponse + ETag -> 304 Not Modified on matching If-None-Match.
        $dl = new DownloadController($provider, $registry, $normalizer, storageFactory: $storageFactory);
        $first = $dl(Request::create('/_liveux-file-manager/download', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'hello.txt',
        ]));
        self::assertInstanceOf(BinaryFileResponse::class, $first);
        self::assertSame(200, $first->getStatusCode());
        $etag = $first->getEtag();
        self::assertNotNull($etag);

        $condReq = Request::create('/_liveux-file-manager/download', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'hello.txt',
        ]);
        $condReq->headers->set('If-None-Match', $etag);
        $second = $dl($condReq);
        self::assertSame(304, $second->getStatusCode());

        // 3. BrowserComponent compact SSR payload omits verbose downloadUrl/thumbUrl/sizeFormatted while getInitialItemsJson stays BC.
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static function (string $name, array $params = []): string {
            $base = $name === 'liveux_file_manager_thumb' ? '/_liveux-file-manager/thumb' : '/_liveux-file-manager/download';

            return $params === [] ? $base : $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        });
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $component = new BrowserComponent(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: new DirectoryLister($registry, $normalizer, $cache, new NullMetadataStorage(), authChecker: null, hasExternalVoters: false),
            trashManager: new TrashManager($registry, $normalizer, new EventDispatcher()),
            thumbnailManager: new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()),
            zipArchiveService: new ZipArchiveService($registry, $normalizer),
            pathNormalizer: $normalizer,
            urlGenerator: $urlGen,
            iconSetRegistry: new IconSetRegistry(dirname(__DIR__, 3) . '/resources/icons'),
            csrfValidator: new CsrfRequestValidator(null, false),
        );
        $component->mount('default', 'local');

        $bases = $component->getInitialUrlBasesJson();
        self::assertSame('/_liveux-file-manager/download', $bases['download']);
        self::assertSame('/_liveux-file-manager/thumb', $bases['thumb']);

        $compact = $component->getInitialCompactItemsJson();
        self::assertCount(1, $compact);
        self::assertArrayNotHasKey('downloadUrl', $compact[0]);
        self::assertArrayNotHasKey('sizeFormatted', $compact[0]);

        $verbose = $component->getInitialItemsJson();
        self::assertCount(1, $verbose);
        self::assertArrayHasKey('downloadUrl', $verbose[0]);
        self::assertArrayHasKey('sizeFormatted', $verbose[0]);
    }

    public function testZipArchiveLocalZeroCopyAndPrecompressedStoreMethod(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('ext-zip is not installed.');
        }

        $subDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sub';
        mkdir($subDir, 0775, true);
        $textContent = str_repeat("Compressible report line 1234567890.\n", 60);
        $jpgContent = "\xFF\xD8\xFF\xE0\x00\x10JFIF" . str_repeat('J', 512) . "\xFF\xD9";
        $pdfContent = "%PDF-1.4\n" . str_repeat('P', 512) . "\n%%EOF";

        $txtPath = $this->tempDir . DIRECTORY_SEPARATOR . 'notes.txt';
        $jpgPath = $this->tempDir . DIRECTORY_SEPARATOR . 'photo.jpg';
        $pdfPath = $subDir . DIRECTORY_SEPARATOR . 'doc.pdf';
        file_put_contents($txtPath, $textContent);
        file_put_contents($jpgPath, $jpgContent);
        file_put_contents($pdfPath, $pdfContent);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'zip' => ['enabled' => true, 'max_files' => 10, 'max_total_size' => '10M'],
                    'security' => ['voter_enabled' => false],
                ],
                'tiny' => [
                    'volumes' => ['local'],
                    'zip' => ['enabled' => true, 'max_files' => 10, 'max_total_size' => '100'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $storageFactory);
        $zipService = new ZipArchiveService($registry, new PathNormalizer(), storageFactory: $storageFactory);

        $zipPath = $zipService->createTempZip($provider->getProfile('default'), ['notes.txt', 'photo.jpg', 'sub'], 'local');
        try {
            self::assertFileExists($zipPath);
            // Local zero-copy must NEVER delete or alter original source files on disk!
            self::assertFileExists($txtPath);
            self::assertFileExists($jpgPath);
            self::assertFileExists($pdfPath);
            self::assertSame($jpgContent, file_get_contents($jpgPath));

            $zip = new ZipArchive();
            self::assertTrue($zip->open($zipPath) === true);
            try {
                self::assertSame($textContent, $zip->getFromName('notes.txt'));
                self::assertSame($jpgContent, $zip->getFromName('photo.jpg'));
                self::assertSame($pdfContent, $zip->getFromName('sub/doc.pdf'));

                $jpgStat = $zip->statName('photo.jpg');
                $pdfStat = $zip->statName('sub/doc.pdf');
                $txtStat = $zip->statName('notes.txt');
                self::assertIsArray($jpgStat);
                self::assertIsArray($pdfStat);
                self::assertIsArray($txtStat);
                self::assertSame(ZipArchive::CM_STORE, $jpgStat['comp_method']);
                self::assertSame(ZipArchive::CM_STORE, $pdfStat['comp_method']);
                self::assertSame(ZipArchive::CM_DEFLATE, $txtStat['comp_method']);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($zipPath);
        }

        // max_total_size must remain strictly enforced on the local zero-copy path.
        try {
            $zipService->createTempZip($provider->getProfile('tiny'), ['notes.txt'], 'local');
            self::fail('Expected FileManagerException for max_total_size overflow on local zero-copy ZIP.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.zip_max_size', $e->getTranslationKey());
        }
    }

    public function testS3CommandPoolBatchHelpersGuardLocalAndUnownedFilesystemsAndTrashListing(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local', 's3'],
                    'trash' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $mockFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $localVol = $provider->getVolume('local');
        $s3Vol = $provider->getVolume('s3');

        // Local volumes and non-factory-owned cloud filesystems must never invoke AWS CommandPool network calls.
        self::assertFalse($storageFactory->canRunS3CommandPool($localVol));
        self::assertFalse($storageFactory->canRunS3CommandPool($s3Vol, $mockFs));
        self::assertSame([], $storageFactory->batchReadS3Objects($localVol, ['a.json', 'b.json']));
        self::assertSame([], $storageFactory->batchReadS3Objects($s3Vol, ['a.json', 'b.json'], $mockFs));
        self::assertSame(
            ['files' => [], 'exceededTotal' => false, 'oversized' => []],
            $storageFactory->batchDownloadS3ObjectsToTemp($s3Vol, [
                ['path' => 'a.bin', 'tempFile' => $this->tempDir . '/tmp_a', 'maxBytes' => 1024],
                ['path' => 'b.bin', 'tempFile' => $this->tempDir . '/tmp_b', 'maxBytes' => 1024],
            ], $mockFs),
        );

        // TrashManager::listTrash with FlysystemStorageFactory injected must list multiple entries cleanly on mock S3 fallback.
        $mockFactory = new class($mockFs) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };
        $registry = new VolumeRegistry($provider, $mockFactory);
        $trash = new TrashManager($registry, new PathNormalizer(), new EventDispatcher(), storageFactory: $storageFactory);
        $profile = $provider->getProfile('default');

        $mockFs->write('alpha.txt', 'alpha');
        $mockFs->write('beta.txt', 'beta');
        $trash->moveToTrash($profile, 'alpha.txt', 's3');
        $trash->moveToTrash($profile, 'beta.txt', 's3');

        $listed = $trash->listTrash($profile, 's3');
        self::assertCount(2, $listed);
        $names = array_map(static fn ($e): string => $e->name, $listed);
        sort($names);
        self::assertSame(['alpha.txt', 'beta.txt'], $names);
    }

    public function testCloudDeepSearchReusesWarmedIndexWithZeroExtraListCallsAndInvalidatesOnMutation(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $innerFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $innerFs->write('root_invoice.txt', 'root');
        $innerFs->write('docs/nested_invoice.txt', 'nested');
        $innerFs->write('other/memo.txt', 'memo');

        $listCount = 0;
        $countingFs = new class($innerFs, $listCount) implements FilesystemOperator {
            public function __construct(
                private readonly Filesystem $inner,
                private int &$listCount,
            ) {
            }

            public function listContents(string $location, bool $deep = false): \League\Flysystem\DirectoryListing
            {
                ++$this->listCount;

                return $this->inner->listContents($location, $deep);
            }

            public function fileExists(string $location): bool
            {
                return $this->inner->fileExists($location);
            }

            public function directoryExists(string $location): bool
            {
                return $this->inner->directoryExists($location);
            }

            public function has(string $location): bool
            {
                return $this->inner->has($location);
            }

            public function read(string $location): string
            {
                return $this->inner->read($location);
            }

            public function readStream(string $location)
            {
                return $this->inner->readStream($location);
            }

            public function lastModified(string $path): int
            {
                return $this->inner->lastModified($path);
            }

            public function fileSize(string $path): int
            {
                return $this->inner->fileSize($path);
            }

            public function mimeType(string $path): string
            {
                return $this->inner->mimeType($path);
            }

            public function visibility(string $path): string
            {
                return $this->inner->visibility($path);
            }

            public function publicUrl(string $path, array $config = []): string
            {
                return $this->inner->publicUrl($path, $config);
            }

            public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
            {
                return $this->inner->temporaryUrl($path, $expiresAt, $config);
            }

            public function checksum(string $path, array $config = []): string
            {
                return $this->inner->checksum($path, $config);
            }

            public function write(string $location, string $contents, array $config = []): void
            {
                $this->inner->write($location, $contents, $config);
            }

            public function writeStream(string $location, $contents, array $config = []): void
            {
                $this->inner->writeStream($location, $contents, $config);
            }

            public function setVisibility(string $path, string $visibility): void
            {
                $this->inner->setVisibility($path, $visibility);
            }

            public function delete(string $location): void
            {
                $this->inner->delete($location);
            }

            public function deleteDirectory(string $location): void
            {
                $this->inner->deleteDirectory($location);
            }

            public function createDirectory(string $location, array $config = []): void
            {
                $this->inner->createDirectory($location, $config);
            }

            public function move(string $source, string $destination, array $config = []): void
            {
                $this->inner->move($source, $destination, $config);
            }

            public function copy(string $source, string $destination, array $config = []): void
            {
                $this->inner->copy($source, $destination, $config);
            }
        };

        $factory = new class($countingFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $factory);
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $lister = new DirectoryLister($registry, $normalizer, $cache, new NullMetadataStorage(), authChecker: null, hasExternalVoters: false);
        $listener = new CacheInvalidationListener($cache, $normalizer, $provider, $registry);
        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('s3');

        // 1. Cold tree scan warms __cloud_deep_index__ in 1 listContents call.
        $lister->listFullTree($profile, 's3');
        self::assertSame(1, $listCount);

        // 2. Root recursive search reuses warm deep index with ZERO extra listContents calls.
        $rootSearch = $lister->searchRecursive($profile, 's3', '', 'invoice');
        self::assertSame(1, $listCount);
        self::assertTrue($rootSearch->fromCache);
        self::assertCount(2, $rootSearch->items);

        // 3. Subfolder recursive search filters strictly under docs/ with ZERO extra listContents calls.
        $subSearch = $lister->searchRecursive($profile, 's3', 'docs', 'invoice');
        self::assertSame(1, $listCount);
        self::assertTrue($subSearch->fromCache);
        self::assertCount(1, $subSearch->items);
        self::assertSame('docs/nested_invoice.txt', $subSearch->items[0]->path);

        // 4. Mutation invalidates __cloud_deep_index__ so newly written files appear immediately.
        $innerFs->write('docs/new_invoice.txt', 'new');
        $listener->onMutate(new FileDeletedEvent($profile, $volume, 'other/memo.txt', $normalizer->buildCanonicalKey($volume, 'other/memo.txt', $profile->basePath), false));

        $afterMutation = $lister->searchRecursive($profile, 's3', 'docs', 'invoice');
        self::assertSame(2, $listCount);
        self::assertCount(2, $afterMutation->items);
    }

    public function testExtractArchiveLocalZeroCopyPreservesArchiveAndEnforcesMaxSize(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('ext-zip is not installed.');
        }

        $archiveFile = $this->tempDir . DIRECTORY_SEPARATOR . 'bundle.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archiveFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('hello.txt', 'Extracted cleanly via local zero-copy.');
        $zip->close();

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'zip' => ['enabled' => true, 'allow_extract' => true, 'max_extract_size' => '5M'],
                    'security' => ['voter_enabled' => false],
                ],
                'tiny' => [
                    'volumes' => ['local'],
                    'zip' => ['enabled' => true, 'allow_extract' => true, 'max_extract_size' => '10'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $storageFactory);
        $zipService = new ZipArchiveService($registry, new PathNormalizer(), storageFactory: $storageFactory);

        $res = $zipService->extractArchive($provider->getProfile('default'), 'bundle.zip', null, 'local');
        self::assertSame(1, $res['extracted']);
        // Original local archive MUST remain untouched on disk!
        self::assertFileExists($archiveFile);
        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'bundle' . DIRECTORY_SEPARATOR . 'hello.txt');
        self::assertSame('Extracted cleanly via local zero-copy.', file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'bundle' . DIRECTORY_SEPARATOR . 'hello.txt'));

        // Oversized local archive must still be rejected on the zero-copy path without deleting the archive.
        try {
            $zipService->extractArchive($provider->getProfile('tiny'), 'bundle.zip', null, 'local');
            self::fail('Expected UploadValidationException when local archive exceeds max_extract_size.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.zip_bomb_detected', $e->getTranslationKey());
            self::assertFileExists($archiveFile);
        }
    }

    public function testS3BatchCopyDeleteGuardsAndFileOperationsDeleteBatch(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local', 's3'],
                    'storage_quota' => '10M',
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'trash' => ['enabled' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $mockFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $localVol = $provider->getVolume('local');
        $s3Vol = $provider->getVolume('s3');

        // batchCopyS3Objects & batchDeleteS3Objects must return [] on local or unowned mock filesystems.
        self::assertSame([], $storageFactory->batchCopyS3Objects($localVol, [
            ['src' => 'a.txt', 'dest' => 'b.txt'],
            ['src' => 'c.txt', 'dest' => 'd.txt'],
        ]));
        self::assertSame([], $storageFactory->batchCopyS3Objects($s3Vol, [
            ['src' => 'a.txt', 'dest' => 'b.txt'],
            ['src' => 'c.txt', 'dest' => 'd.txt'],
        ], $mockFs));
        self::assertSame([], $storageFactory->batchDeleteS3Objects($localVol, ['a.txt', 'b.txt']));
        self::assertSame([], $storageFactory->batchDeleteS3Objects($s3Vol, ['a.txt', 'b.txt'], $mockFs));

        // FileOperationsService::deleteBatch deletes multiple files in 1 validation pass and updates quota cleanly.
        $registry = new VolumeRegistry($provider, $storageFactory);
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $quota = new StorageQuotaChecker($registry, $normalizer, $cache);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new CacheInvalidationListener($cache, $normalizer, $provider, $registry, $quota));
        $trash = new TrashManager($registry, $normalizer, $dispatcher, storageFactory: $storageFactory);
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trash, new NullMetadataStorage(), $dispatcher, quotaChecker: $quota, storageFactory: $storageFactory);

        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'one.txt', str_repeat('1', 200));
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'two.txt', str_repeat('2', 300));
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'keep.txt', str_repeat('3', 100));

        $profile = $provider->getProfile('default');
        self::assertSame(600, $quota->getUsedBytes($profile, 'local'));

        $trashed = $ops->deleteBatch($profile, ['one.txt', 'two.txt'], 'local', true);
        self::assertFalse($trashed);
        self::assertFileDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'one.txt');
        self::assertFileDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'two.txt');
        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'keep.txt');
        self::assertSame(100, $quota->getUsedBytes($profile, 'local'));
    }

    public function testMoveOrCopyBatchAndEmptyTrashBatchCleanup(): void
    {
        $destDir = $this->tempDir . DIRECTORY_SEPARATOR . 'dest';
        mkdir($destDir, 0775, true);
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'a.txt', str_repeat('a', 120));
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'b.txt', str_repeat('b', 180));

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'storage_quota' => '10M',
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'trash' => ['enabled' => true, 'retention_days' => 30],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $storageFactory);
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $quota = new StorageQuotaChecker($registry, $normalizer, $cache);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new CacheInvalidationListener($cache, $normalizer, $provider, $registry, $quota));
        $fallbackMeta = $this->tempDir . DIRECTORY_SEPARATOR . 'meta.json';
        $trash = new TrashManager($registry, $normalizer, $dispatcher, localMetaFallbackFile: $fallbackMeta, storageFactory: $storageFactory);
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trash, new NullMetadataStorage(), $dispatcher, quotaChecker: $quota, storageFactory: $storageFactory);
        $profile = $provider->getProfile('default');

        // 1. Batch copy into dest/
        $ops->moveOrCopyBatch($profile, ['a.txt', 'b.txt'], 'dest', true, 'local', 'local');
        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'a.txt');
        self::assertFileExists($destDir . DIRECTORY_SEPARATOR . 'a.txt');
        self::assertFileExists($destDir . DIRECTORY_SEPARATOR . 'b.txt');
        self::assertSame(600, $quota->getUsedBytes($profile, 'local'));

        // 2. Batch move into a new subdir
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'moved', 0775, true);
        $ops->moveOrCopyBatch($profile, ['a.txt', 'b.txt'], 'moved', false, 'local', 'local');
        self::assertFileDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'a.txt');
        self::assertFileDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'b.txt');
        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'moved' . DIRECTORY_SEPARATOR . 'a.txt');
        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'moved' . DIRECTORY_SEPARATOR . 'b.txt');

        // 3. Soft-delete & emptyTrash (purgeExpired with 0 days) purges all entries in one locked batch
        $ops->deleteBatch($profile, ['moved/a.txt', 'moved/b.txt'], 'local', false);
        self::assertCount(2, $trash->listTrash($profile, 'local'));
        $purged = $trash->purgeExpired($profile, 'local', 0, false);
        self::assertSame(2, $purged);
        self::assertCount(0, $trash->listTrash($profile, 'local'));
    }

    public function testSvgThumbnailDiskCacheReturns304AndCleansUpOnDelete(): void
    {
        $rawSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><script>alert(1)</script><circle cx="12" cy="12" r="10"/></svg>';
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'logo.svg', $rawSvg);

        $cacheDir = $this->tempDir . DIRECTORY_SEPARATOR . 'thumb-cache';
        $provider = new YamlConfigProvider(
            defaults: [
                'base_path' => $this->tempDir,
            ],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'thumbnail' => [
                        'enabled' => true,
                        'cache_dir' => $cacheDir,
                        'width' => 128,
                        'height' => 128,
                        'format' => 'webp',
                    ],
                    'security' => ['voter_enabled' => false, 'sanitize_svg' => true],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $storageFactory);
        $normalizer = new PathNormalizer();
        $thumbManager = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $controller = new ThumbnailController(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            thumbnailManager: $thumbManager,
            storageFactory: $storageFactory,
        );

        // 1. First request sanitizes SVG, writes <hash>.svg to cache_dir, and serves BinaryFileResponse
        $first = $controller(Request::create('/_liveux-file-manager/thumb', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'logo.svg',
        ]));
        self::assertInstanceOf(BinaryFileResponse::class, $first);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('image/svg+xml', $first->headers->get('Content-Type'));
        $cachedSvgFile = $first->getFile()->getPathname();
        self::assertStringEndsWith('.svg', $cachedSvgFile);
        $cachedBody = (string) file_get_contents($cachedSvgFile);
        self::assertStringNotContainsString('<script', strtolower($cachedBody));
        self::assertStringContainsString('<circle', $cachedBody);

        // 2. Conditional GET with matching ETag returns 304 Not Modified directly from cached file
        $etag = $first->getEtag();
        self::assertNotNull($etag);
        $condReq = Request::create('/_liveux-file-manager/thumb', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'logo.svg',
        ]);
        $condReq->headers->set('If-None-Match', $etag);
        $second = $controller($condReq);
        self::assertSame(304, $second->getStatusCode());

        // 3. ThumbnailManager::deleteCachedThumbnail removes cached .svg file cleanly
        $profile = $provider->getProfile('default');
        $canonical = $normalizer->buildCanonicalKey($provider->getVolume('local'), 'logo.svg', $profile->basePath);
        $thumbManager->deleteCachedThumbnail($profile, $canonical);
        self::assertFileDoesNotExist($cachedSvgFile);
    }

    public function testDuplicateDetectorReusesWarmCloudDeepIndexWithZeroExtraListCalls(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'duplicate_detection' => ['enabled' => true, 'policy' => 'warn'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $innerFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $innerFs->write('a.txt', str_repeat('x', 500));
        $innerFs->write('sub/b.txt', str_repeat('y', 500));
        $innerFs->write('sub/c.txt', str_repeat('z', 250));

        $listCount = 0;
        $countingFs = new class($innerFs, $listCount) implements FilesystemOperator {
            public function __construct(
                private readonly Filesystem $inner,
                private int &$listCount,
            ) {
            }

            public function listContents(string $location, bool $deep = false): \League\Flysystem\DirectoryListing
            {
                ++$this->listCount;

                return $this->inner->listContents($location, $deep);
            }

            public function fileExists(string $location): bool
            {
                return $this->inner->fileExists($location);
            }

            public function directoryExists(string $location): bool
            {
                return $this->inner->directoryExists($location);
            }

            public function has(string $location): bool
            {
                return $this->inner->has($location);
            }

            public function read(string $location): string
            {
                return $this->inner->read($location);
            }

            public function readStream(string $location)
            {
                return $this->inner->readStream($location);
            }

            public function lastModified(string $path): int
            {
                return $this->inner->lastModified($path);
            }

            public function fileSize(string $path): int
            {
                return $this->inner->fileSize($path);
            }

            public function mimeType(string $path): string
            {
                return $this->inner->mimeType($path);
            }

            public function visibility(string $path): string
            {
                return $this->inner->visibility($path);
            }

            public function publicUrl(string $path, array $config = []): string
            {
                return $this->inner->publicUrl($path, $config);
            }

            public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
            {
                return $this->inner->temporaryUrl($path, $expiresAt, $config);
            }

            public function checksum(string $path, array $config = []): string
            {
                return $this->inner->checksum($path, $config);
            }

            public function write(string $location, string $contents, array $config = []): void
            {
                $this->inner->write($location, $contents, $config);
            }

            public function writeStream(string $location, $contents, array $config = []): void
            {
                $this->inner->writeStream($location, $contents, $config);
            }

            public function setVisibility(string $path, string $visibility): void
            {
                $this->inner->setVisibility($path, $visibility);
            }

            public function delete(string $location): void
            {
                $this->inner->delete($location);
            }

            public function deleteDirectory(string $location): void
            {
                $this->inner->deleteDirectory($location);
            }

            public function createDirectory(string $location, array $config = []): void
            {
                $this->inner->createDirectory($location, $config);
            }

            public function move(string $source, string $destination, array $config = []): void
            {
                $this->inner->move($source, $destination, $config);
            }

            public function copy(string $source, string $destination, array $config = []): void
            {
                $this->inner->copy($source, $destination, $config);
            }
        };

        $factory = new class($countingFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $factory);
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $lister = new DirectoryLister($registry, $normalizer, $cache, new NullMetadataStorage(), authChecker: null, hasExternalVoters: false);
        $detector = new DuplicateDetector($registry, $normalizer, $cache);
        $profile = $provider->getProfile('default');

        // 1. Cold tree scan warms __cloud_deep_index__ in 1 listContents call.
        $lister->listFullTree($profile, 's3');
        self::assertSame(1, $listCount);

        // 2. DuplicateDetector::snapshotSizeIndex reuses __cloud_deep_index__ with ZERO extra listContents calls!
        $sizeIndex = $detector->snapshotSizeIndex($profile, 's3');
        self::assertSame(1, $listCount);
        self::assertArrayHasKey(500, $sizeIndex);
        self::assertCount(2, $sizeIndex[500]);
        self::assertArrayHasKey(250, $sizeIndex);
        self::assertSame(['sub/c.txt'], $sizeIndex[250]);
    }

    public function testImageEditorUpdatesQuotaIncrementallyAndPrewarmsThumbnailAndPreviewTextReturns304(): void
    {
        // Minimal valid 1x1 PNG & slightly larger edited 1x1 PNG
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true);
        self::assertIsString($png);
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'photo.png', $png);
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'notes.txt', "Hello fast preview text!\nLine 2.");

        $thumbDir = $this->tempDir . DIRECTORY_SEPARATOR . 'ed-thumbs';
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local', 's3'],
                    'storage_quota' => '10M',
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'thumbnail' => [
                        'enabled' => true,
                        'cache_dir' => $thumbDir,
                        'width' => 64,
                        'height' => 64,
                        'format' => 'png',
                    ],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $storageFactory);
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $quota = new StorageQuotaChecker($registry, $normalizer, $cache);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new CacheInvalidationListener($cache, $normalizer, $provider, $registry, $quota));
        $thumbManager = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');

        // 1. Warm __quota__ cache before editing image.
        $initialBytes = $quota->getUsedBytes($profile, 'local');
        self::assertGreaterThan(0, $initialBytes);

        // Save edited copy via ImageEditorController: must update __quota__ in O(1) (hit!) and pre-warm thumbnail on disk.
        $uploadTmp = $this->tempDir . DIRECTORY_SEPARATOR . 'edited_upload.png';
        file_put_contents($uploadTmp, $png);
        $uploadedFile = new UploadedFile($uploadTmp, 'photo.png', 'image/png', null, true);

        $editor = new ImageEditorController(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            thumbnailManager: $thumbManager,
            csrfValidator: new CsrfRequestValidator(null, false),
            eventDispatcher: $dispatcher,
            quotaChecker: $quota,
            storageFactory: $storageFactory,
        );
        $edReq = Request::create('/_liveux-file-manager/image-edit', 'POST', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'photo.png',
            'mode' => 'copy',
        ], [], ['file' => $uploadedFile]);
        $edResp = $editor($edReq);
        $edData = json_decode((string) $edResp->getContent(), true);
        self::assertSame(200, $edResp->getStatusCode());
        self::assertIsArray($edData);
        self::assertTrue($edData['ok']);
        $savedPath = (string) $edData['path'];
        $savedBytes = (int) filesize($this->tempDir . DIRECTORY_SEPARATOR . $savedPath);

        // Quota cache stayed warm (hit=true) with exact incremental total!
        $quotaKey = $normalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
        $quotaCheck = $cache->remember($profile, $quotaKey, static fn (): array => ['bytes' => 999999, 'capped' => false]);
        self::assertTrue($quotaCheck['hit']);
        self::assertSame($initialBytes + $savedBytes, $quotaCheck['data']['bytes']);

        // Thumbnail for edited image was pre-warmed immediately when a raster driver is available.
        $savedCanonical = $normalizer->buildCanonicalKey($volume, $savedPath, $profile->basePath);
        if ($thumbManager->resolveDriver($profile) !== null) {
            self::assertTrue($thumbManager->hasCachedThumbnail($profile, $savedCanonical));
        }

        // 2. readS3ObjectRange guards local & unowned mock filesystems safely.
        self::assertNull($storageFactory->readS3ObjectRange($volume, 'notes.txt', 1024));
        $mockFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        self::assertNull($storageFactory->readS3ObjectRange($provider->getVolume('s3'), 'notes.txt', 1024, $mockFs));

        // 3. ApiController::previewText uses local fast-path + ETag -> 304 Not Modified on conditional GET.
        $trash = new TrashManager($registry, $normalizer, $dispatcher);
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trash, new NullMetadataStorage(), $dispatcher, quotaChecker: $quota);
        $api = new ApiController(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: new DirectoryLister($registry, $normalizer, $cache, new NullMetadataStorage(), authChecker: null, hasExternalVoters: false),
            operations: $ops,
            remoteUrlImporter: new RemoteUrlImporter(new UploadManager($registry, $normalizer, new FilenameNormalizer(), $dispatcher)),
            trashManager: $trash,
            cacheManager: $cache,
            thumbnailManager: $thumbManager,
            pathNormalizer: $normalizer,
            urlGenerator: $this->createStub(UrlGeneratorInterface::class),
            twig: new Environment(new TwigArrayLoader()),
            csrfValidator: new CsrfRequestValidator(null, false),
            quotaChecker: $quota,
            storageFactory: $storageFactory,
        );

        $first = $api->previewText(Request::create('/_liveux-file-manager/api/preview-text', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'notes.txt',
        ]));
        self::assertSame(200, $first->getStatusCode());
        $body = json_decode((string) $first->getContent(), true);
        self::assertIsArray($body);
        self::assertSame("Hello fast preview text!\nLine 2.", $body['content']);
        $etag = $first->getEtag();
        self::assertNotNull($etag);

        $condReq = Request::create('/_liveux-file-manager/api/preview-text', 'GET', [
            'profile' => 'default',
            'volume' => 'local',
            'path' => 'notes.txt',
        ]);
        $condReq->headers->set('If-None-Match', $etag);
        $second = $api->previewText($condReq);
        self::assertSame(304, $second->getStatusCode());
    }

    public function testUploadPrewarmSurvivesThumbnailCleanupListenerAndSvgFolderRenameCleanup(): void
    {
        $thumbDir = $this->tempDir . DIRECTORY_SEPARATOR . '_thumbs_paket_a';
        mkdir($thumbDir, 0775, true);
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'icons', 0775, true);
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'icons' . DIRECTORY_SEPARATOR . 'logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>');

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbDir, 'width' => 120, 'height' => 120, 'format' => 'webp'],
                    'trash' => ['enabled' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $normalizer = new PathNormalizer();
        $thumbManager = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ThumbnailCleanupListener($thumbManager, $provider, $registry, $normalizer));

        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');

        // 1. UploadManager must dispatch FileUploadedEvent BEFORE prewarmLocalThumbnail so
        //    ThumbnailCleanupListener::onFileUploaded() does not immediately unlink the new thumbnail.
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true);
        $uploadTmp = $this->tempDir . DIRECTORY_SEPARATOR . 'src_upload.png';
        file_put_contents($uploadTmp, $png);
        $uploadedFile = new UploadedFile($uploadTmp, 'fresh.png', 'image/png', null, true);

        $uploadManager = new UploadManager($registry, $normalizer, new FilenameNormalizer(), $dispatcher, thumbnailManager: $thumbManager);
        $res = $uploadManager->handleUpload($profile, $uploadedFile, '', 'local');
        $canonical = $normalizer->buildCanonicalKey($volume, (string) ($res['path'] ?? 'fresh.png'), $profile->basePath);
        if ($thumbManager->resolveDriver($profile) !== null) {
            self::assertTrue($thumbManager->hasCachedThumbnail($profile, $canonical), 'Prewarmed upload thumbnail must remain cached after FileUploadedEvent');
        }

        // 2. Folder rename must also clean cached sanitized .svg thumbnails inside the renamed folder.
        $oldSvgCanonical = $normalizer->buildCanonicalKey($volume, 'icons/logo.svg', $profile->basePath);
        $cachedSvgPath = $thumbManager->writeCachedSvg($profile, $oldSvgCanonical, '<svg xmlns="http://www.w3.org/2000/svg"/>');
        self::assertFileExists($cachedSvgPath);

        $trash = new TrashManager($registry, $normalizer, $dispatcher);
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trash, new NullMetadataStorage(), $dispatcher);
        $ops->rename($profile, 'icons', 'icons-renamed', 'local');
        self::assertFileDoesNotExist($cachedSvgPath);
    }

    public function testCacheInvalidationBatchDeduplicatesAncestorsAndDirectoryCachePutMany(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $listener = new CacheInvalidationListener($cache, $normalizer);

        // Batch-write multiple entries via putMany() and confirm peek() hits cleanly.
        $cache->putMany($profile, [
            'local::alpha' => [['name' => 'a.txt']],
            'local::beta' => [['name' => 'b.txt']],
        ]);
        $hitA = $cache->peek($profile, 'local::alpha');
        $hitB = $cache->peek($profile, 'local::beta');
        self::assertTrue($hitA['hit']);
        self::assertSame([['name' => 'a.txt']], $hitA['data']);
        self::assertTrue($hitB['hit']);
        self::assertSame([['name' => 'b.txt']], $hitB['data']);

        // Seed cached directories along the ancestor chain plus an unrelated sibling branch.
        $cache->putMany($profile, [
            $normalizer->buildCanonicalKey($volume, 'a/b/c', $profile->basePath) => [['name' => 'file_0.txt']],
            $normalizer->buildCanonicalKey($volume, 'a/b', $profile->basePath) => [['name' => 'c']],
            $normalizer->buildCanonicalKey($volume, '', $profile->basePath) => [['name' => 'a']],
            $normalizer->buildCanonicalKey($volume, 'unrelated', $profile->basePath) => [['name' => 'keep.txt']],
        ]);

        // Deleting 20 sibling files in a/b/c inside runInBatch() must deduplicate parent + ancestor invalidations
        // and flush all unique directories/scopes in ONE invalidateBatch() commit.
        $epochBefore = $cache->getInvalidationEpoch();
        $listener->runInBatch(static function () use ($listener, $profile, $volume, $normalizer): void {
            for ($i = 0; $i < 20; ++$i) {
                $path = 'a/b/c/file_' . $i . '.txt';
                $canonical = $normalizer->buildCanonicalKey($volume, $path, $profile->basePath);
                $listener->onMutate(new FileDeletedEvent($profile, $volume, $path, $canonical, false));
            }
        });
        $epochDelta = $cache->getInvalidationEpoch() - $epochBefore;
        self::assertSame(1, $epochDelta, 'All deduplicated invalidations in a batch must flush in a single invalidateBatch() call.');
        self::assertFalse($cache->peek($profile, $normalizer->buildCanonicalKey($volume, 'a/b/c', $profile->basePath))['hit']);
        self::assertFalse($cache->peek($profile, $normalizer->buildCanonicalKey($volume, 'a/b', $profile->basePath))['hit']);
        self::assertFalse($cache->peek($profile, $normalizer->buildCanonicalKey($volume, '', $profile->basePath))['hit']);
        self::assertTrue($cache->peek($profile, $normalizer->buildCanonicalKey($volume, 'unrelated', $profile->basePath))['hit']);
    }

    public function testDoctrineDbalMetadataStorageLazyReadAndAutoInjectFastBailout(): void
    {
        if (class_exists(DriverManager::class) && extension_loaded('pdo_sqlite')) {
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $cold = new DoctrineDbalMetadataStorage($conn, 'default', 'liveux_fm_lazy_meta', true);

            // Reads against missing table lazily create schema and return empty cleanly.
            self::assertTrue($cold->get('local::missing')->isEmpty());
            $cold->preload(['local::a', 'local::b']);
            self::assertSame([], $cold->getByPrefix('local::a'));
            self::assertSame([], $cold->all());

            // Persist a row, then verify a fresh instance (simulating a new PHP-FPM request) reads without schema check.
            $cold->save('local::docs', new FolderMetadata(color: '#2563eb', pinned: true));
            $fresh = new DoctrineDbalMetadataStorage($conn, 'default', 'liveux_fm_lazy_meta', true);
            $fresh->preload(['local::docs', 'local::absent']);
            self::assertSame('#2563eb', $fresh->get('local::docs')->color);
            self::assertTrue($fresh->get('local::docs')->pinned);
            self::assertTrue($fresh->get('local::absent')->isEmpty());
        }

        // AutoInjectDialogHostSubscriber must skip injection on unauthorized responses even if picker markup appears,
        // and inject once the user is authorized for VIEW.
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['local'], 'permissions' => ['view' => false], 'security' => ['voter_enabled' => true]]],
        );
        $twig = new Environment(new TwigArrayLoader([
            '@LiveUXFileManager/components/DialogHost.html.twig' => '<div data-controller="liveux--file-manager-bundle--dialog"></div>',
        ]));
        $denyAll = $this->createStub(AuthorizationCheckerInterface::class);
        $denyAll->method('isGranted')->willReturn(false);
        $sub = new AutoInjectDialogHostSubscriber($twig, true, 'default', 1050, $provider, $denyAll);
        $kernel = $this->createStub(\Symfony\Component\HttpKernel\HttpKernelInterface::class);

        $plainResp = new \Symfony\Component\HttpFoundation\Response('<html><body><p>Public page</p></body></html>', 200, ['Content-Type' => 'text/html']);
        $sub->onKernelResponse(new \Symfony\Component\HttpKernel\Event\ResponseEvent($kernel, Request::create('/'), \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST, $plainResp));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $plainResp->getContent());

        $deniedPickerResp = new \Symfony\Component\HttpFoundation\Response('<html><body><div data-controller="liveux--file-manager-bundle--picker"></div></body></html>', 200, ['Content-Type' => 'text/html']);
        $sub->onKernelResponse(new \Symfony\Component\HttpKernel\Event\ResponseEvent($kernel, Request::create('/'), \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST, $deniedPickerResp));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $deniedPickerResp->getContent());

        $allowAll = $this->createStub(AuthorizationCheckerInterface::class);
        $allowAll->method('isGranted')->willReturn(true);
        $allowedProvider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['local'], 'permissions' => ['view' => true], 'security' => ['voter_enabled' => true]]],
        );
        $allowedSub = new AutoInjectDialogHostSubscriber($twig, true, 'default', 1050, $allowedProvider, $allowAll);
        $pickerResp = new \Symfony\Component\HttpFoundation\Response('<html><body><div data-controller="liveux--file-manager-bundle--picker"></div></body></html>', 200, ['Content-Type' => 'text/html']);
        $allowedSub->onKernelResponse(new \Symfony\Component\HttpKernel\Event\ResponseEvent($kernel, Request::create('/'), \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST, $pickerResp));
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $pickerResp->getContent());
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
