<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use AllowDynamicProperties;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\DriverManager;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToReadFile;
use LiveUX\FileManagerBundle\AI\AssetEnricherInterface;
use LiveUX\FileManagerBundle\AI\AssetEnrichmentResult;
use LiveUX\FileManagerBundle\Bridge\Doctrine\DoctrineDbalMetadataStorage;
use LiveUX\FileManagerBundle\Bridge\SymfonyAI\SymfonyAiAssetEnricher;
use LiveUX\FileManagerBundle\Command\CacheClearCommand;
use LiveUX\FileManagerBundle\Command\DoctorCommand;
use LiveUX\FileManagerBundle\Command\DuplicatesCommand;
use LiveUX\FileManagerBundle\Command\EnrichMetadataCommand;
use LiveUX\FileManagerBundle\Command\InstallSkillsCommand;
use LiveUX\FileManagerBundle\Command\OptimizeImagesCommand;
use LiveUX\FileManagerBundle\Command\ThumbnailClearCommand;
use LiveUX\FileManagerBundle\Command\TrashPurgeCommand;
use LiveUX\FileManagerBundle\Config\ChainConfigProvider;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\Controller\ImageEditorController;
use LiveUX\FileManagerBundle\Controller\ShareController;
use LiveUX\FileManagerBundle\Controller\ThumbnailController;
use LiveUX\FileManagerBundle\Controller\UploadController;
use LiveUX\FileManagerBundle\DependencyInjection\Compiler\DetectExternalVotersPass;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Event\FolderCreatedEvent;
use LiveUX\FileManagerBundle\Event\ItemClonedEvent;
use LiveUX\FileManagerBundle\Event\ItemMovedEvent;
use LiveUX\FileManagerBundle\Event\ItemRenamedEvent;
use LiveUX\FileManagerBundle\Event\TrashPurgedEvent;
use LiveUX\FileManagerBundle\Event\TrashRestoredEvent;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\EventListener\ThumbnailCleanupListener;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Model\TrashEntry;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileManagerSubject;
use LiveUX\FileManagerBundle\Security\FileManagerVoter;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\FileOperationsService;
use LiveUX\FileManagerBundle\Service\ImageOptimizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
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
use LiveUX\FileManagerBundle\Twig\Extension\FileManagerTwigExtension;
use LiveUX\FileManagerBundle\Twig\Extension\FileManagerTwigRuntime;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use LiveUX\FileManagerBundle\Util\HttpByteRangeParser;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SplFileInfo;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use ZipArchive;

final class DeepAuditHardening7Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_deep7_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testCloudMoveOrCopyBlocksNonExistentTargetDirectoryWhenCreateFolderDenied(): void
    {
        $localFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $localFs->write('doc.txt', 'hello');

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'bucket' => 'unit-bucket',
                    'region' => 'us-east-1',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3_vol'],
                    'security' => ['voter_enabled' => false],
                    'permissions' => [
                        'view' => true,
                        'move' => true,
                        'copy' => true,
                        'upload' => true,
                        'create_folder' => false,
                    ],
                ],
            ],
        );

        $storageFactory = new class($localFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $storageFactory);
        $normalizer = new PathNormalizer();
        $dispatcher = new EventDispatcher();
        $ops = new FileOperationsService(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            trashManager: new TrashManager($registry, $normalizer, $dispatcher),
            metadataStorage: new NullMetadataStorage(),
            eventDispatcher: $dispatcher,
            fileSecurityGuard: new FileSecurityGuard(),
            authorizer: new FileManagerAuthorizer(null),
        );

        $profile = $provider->getProfile('default');
        $this->expectException(AccessDeniedException::class);
        $ops->moveOrCopy($profile, 'doc.txt', 'unauthorized/new/folder', false, 's3_vol', 's3_vol');
    }

    public function testPresignedUploadAllowsConfiguredUploadSubfolderWhenCreateFolderDenied(): void
    {
        $localFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'bucket' => 'unit-bucket',
                    'region' => 'us-east-1',
                    'url_prefix' => 'https://cdn.example.test',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3_vol'],
                    'upload_subfolder' => 'auto/{Y}',
                    'direct_upload' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                    'permissions' => [
                        'view' => true,
                        'upload' => true,
                        'create_folder' => false,
                    ],
                ],
            ],
        );

        $storageFactory = new class($localFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $storageFactory);
        $service = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'deep7-secret-key-0123456789',
            presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
        );

        $profile = $provider->getProfile('default');
        $year = date('Y');
        $uniqueName = 'photo-' . bin2hex(random_bytes(4)) . '.jpg';

        // Root upload into admin-configured upload_subfolder must succeed even when create_folder is false
        $initiated = $service->initiate($profile, '', $uniqueName, 128, 'image/jpeg', 's3_vol');
        self::assertSame('auto/' . $year . '/' . $uniqueName, $initiated['path']);

        // User-supplied non-existent targetDirectory must still be blocked when create_folder is false
        $this->expectException(AccessDeniedException::class);
        $service->initiate($profile, 'user-created-dir', 'photo.jpg', 128, 'image/jpeg', 's3_vol');
    }

    public function testPermanentFolderDeleteFailureInvalidatesQuotaCache(): void
    {
        $failingFs = $this->createStub(FilesystemOperator::class);
        $failingFs->method('directoryExists')->willReturn(true);
        $failingFs->method('fileExists')->willReturn(false);
        $failingFs->method('listContents')->willReturn(new DirectoryListing([
            new FileAttributes('album/a.jpg', 500),
        ]));
        $failingFs->method('deleteDirectory')->willThrowException(new RuntimeException('S3 partial failure'));

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'bucket' => 'unit-bucket',
                    'region' => 'us-east-1',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3_vol'],
                    'storage_quota' => '10M',
                    'trash' => ['enabled' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new class($failingFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $storageFactory);
        $normalizer = new PathNormalizer();
        $cachePool = new ArrayAdapter();
        $cacheManager = new DirectoryCacheManager($cachePool);
        $quotaChecker = new StorageQuotaChecker($registry, $normalizer, $cacheManager);
        $dispatcher = new EventDispatcher();
        $ops = new FileOperationsService(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            trashManager: new TrashManager($registry, $normalizer, $dispatcher),
            metadataStorage: new NullMetadataStorage(),
            eventDispatcher: $dispatcher,
            fileSecurityGuard: new FileSecurityGuard(),
            authorizer: new FileManagerAuthorizer(null),
            quotaChecker: $quotaChecker,
        );

        $profile = $provider->getProfile('default');
        $volume = $registry->getVolumeForProfile($profile, 's3_vol');
        $quotaScope = $normalizer->buildCanonicalKey($volume, '__quota__', $profile->basePath);
        $cacheManager->put($profile, $quotaScope, 5000);
        self::assertSame(['hit' => true, 'data' => 5000], $cacheManager->peek($profile, $quotaScope));

        try {
            $ops->delete($profile, 'album', 's3_vol', true);
            self::fail('Expected RuntimeException from failing deleteDirectory.');
        } catch (RuntimeException) {
            self::assertFalse($cacheManager->peek($profile, $quotaScope)['hit'], 'Quota cache must be invalidated on partial folder delete failure.');
        }
    }

    public function testPresignedSizeMismatchDoesNotDeletePreExistingOverwriteTarget(): void
    {
        $fs = $this->createMock(FilesystemOperator::class);
        $fs->expects(self::never())->method('delete');

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: ['s3_vol' => ['label' => 'S3', 'driver' => 'AwsS3', 'bucket' => 'b', 'region' => 'us-east-1']],
            profiles: ['default' => ['volumes' => ['s3_vol']]],
        );
        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver())),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            signingSecret: 'deep7-secret-key-0123456789',
        );

        $method = new ReflectionMethod($service, 'assertUploadedObjectSizeMatches');
        $now = time();

        $this->expectException(UploadValidationException::class);
        $method->invoke($service, $fs, 'existing.png', 2048, 1024, 10485760, $now, $now, true);
    }

    public function testDoctorCommandRedactsSecretsInRemoteErrorDiagnostics(): void
    {
        $method = new ReflectionMethod(DoctorCommand::class, 'diagnoseRemoteError');
        $command = (new ReflectionClass(DoctorCommand::class))->newInstanceWithoutConstructor();

        $rawException = new RuntimeException('Connection failed for https://admin:SuperSecret99@s3.example.test/?token=abc123 key AKIAIOSFODNN7EXAMPLE');
        /** @var string $diag */
        $diag = $method->invoke($command, $rawException);

        self::assertStringNotContainsString('SuperSecret99', $diag);
        self::assertStringNotContainsString('abc123', $diag);
        self::assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $diag);
        self::assertStringContainsString('[REDACTED]', $diag);
    }

    public function testUploadControllerFailureResponseHandlesArrayVolumeWithoutBadRequestException(): void
    {
        $method = new ReflectionMethod(UploadController::class, 'buildUploadFailureResponse');
        $controller = (new ReflectionClass(UploadController::class))->newInstanceWithoutConstructor();
        $translatorProp = new ReflectionProperty(UploadController::class, 'messageTranslator');
        $translatorProp->setValue($controller, new MessageTranslator());
        $classifierProp = new ReflectionProperty(UploadController::class, 'cloudErrorClassifier');
        $classifierProp->setValue($controller, new CloudErrorClassifier());

        $request = Request::create('/_liveux-file-manager/upload', 'POST', ['volume' => ['bad', 'array']]);
        /** @var JsonResponse $response */
        $response = $method->invoke($controller, new RuntimeException('Storage offline'), $request, null);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertGreaterThanOrEqual(400, $response->getStatusCode());
    }

    public function testSvgSanitizerRejectsNamespacePrefixedSvgRoot(): void
    {
        $sanitizer = new SvgSanitizer();
        $prefixed = '<a:svg xmlns:a="http://www.w3.org/2000/svg" width="16" height="16"><a:rect width="16" height="16"/></a:svg>';
        self::assertSame('', $sanitizer->sanitize($prefixed));

        $valid = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16"/></svg>';
        self::assertStringContainsString('<rect', $sanitizer->sanitize($valid));
    }

    public function testUntrustedJsonEndpointsEnforceBoundedDecodeDepth(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        self::assertStringContainsString('json_decode($rawBody, true, 16)', (string) file_get_contents($root . 'Controller/ApiController.php'));
        self::assertStringContainsString('json_decode($rawBody, true, 16)', (string) file_get_contents($root . 'Controller/PresignedUploadController.php'));
        self::assertStringContainsString('json_decode($rawBody, true, 16)', (string) file_get_contents($root . 'Controller/ZipDownloadController.php'));
        self::assertStringContainsString('json_decode($value, true, 8)', (string) file_get_contents($root . 'Form/FileManagerPickerType.php'));
        self::assertStringContainsString('json_decode($trimmed, true, 8)', (string) file_get_contents($root . 'Twig/Extension/FileManagerTwigRuntime.php'));
        self::assertStringContainsString('json_decode($candidate, true, 8)', (string) file_get_contents($root . 'Bridge/SymfonyAI/SymfonyAiAssetEnricher.php'));
    }

    public function testShareControllerRejectsArrayExpirationAndHashParamsCleanly(): void
    {
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'uploads' => [
                    'driver' => 'Local',
                    'path' => $this->tempDir,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['uploads'],
                ],
            ],
        );
        $registry = new VolumeRegistry($config, $this->createStub(StorageFactoryInterface::class), new DynamicPathResolver());
        $shareService = (new ReflectionClass(ShareLinkService::class))->newInstanceWithoutConstructor();
        $controller = new ShareController($config, $registry, new PathNormalizer(), $shareService);

        $request = Request::create('/_file-manager/share', 'GET', [
            '_expiration' => ['9999999999'],
            '_hash' => 'abc',
            'path' => 'doc.pdf',
        ]);

        $this->expectException(BadRequestHttpException::class);
        $controller($request);
    }

    public function testShareControllerPresignedRedirectNeverOutlivesShareExpiration(): void
    {
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'cloud' => [
                    'driver' => 'AwsS3',
                    'bucket' => 'b',
                    'region' => 'us-east-1',
                ],
            ],
            profiles: [
                'default' => [
                    'direct_download' => [
                        'enabled' => true,
                        'expires' => 300,
                        'min_size' => '0',
                    ],
                    'volumes' => ['cloud'],
                ],
            ],
        );
        $profile = $config->getProfile('default');
        $volume = $config->getVolume('cloud');
        $registry = new VolumeRegistry($config, $this->createStub(StorageFactoryInterface::class), new DynamicPathResolver());
        $shareService = (new ReflectionClass(ShareLinkService::class))->newInstanceWithoutConstructor();
        $factory = (new ReflectionClass(FlysystemStorageFactory::class))->newInstanceWithoutConstructor();
        $controller = new ShareController(
            $config,
            $registry,
            new PathNormalizer(),
            $shareService,
            storageFactory: $factory,
        );

        $method = new ReflectionMethod($controller, 'tryBuildPresignedRedirect');
        // When fewer than 60s remain on the share link, presigned redirect must fall back to null (stream proxy)
        // so it can never mint an S3 presigned URL (min 60s) that outlives _expiration.
        $result = $method->invoke(
            $controller,
            $profile,
            $volume,
            'file.pdf',
            1024,
            'attachment',
            'attachment; filename="file.pdf"',
            'application/pdf',
            time() + 25,
        );

        self::assertNull($result);
    }

    public function testImageOptimizerRejectsImagickGlobCharsAndCapsBlobFallback(): void
    {
        $optimizer = new ImageOptimizer();
        $method = new ReflectionMethod($optimizer, 'hasUnsafeImagickPathChars');

        self::assertTrue($method->invoke($optimizer, '/tmp/dir*glob/image.jpg'));
        self::assertTrue($method->invoke($optimizer, '/tmp/dir?glob/image.jpg'));
        self::assertTrue($method->invoke($optimizer, '/tmp/file[0].jpg'));
        self::assertFalse($method->invoke($optimizer, '/tmp/safe_image_123.jpg'));

        $src = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src/Service/ImageOptimizer.php');
        self::assertStringContainsString('MAX_IN_MEMORY_FALLBACK_BYTES = 52_428_800', $src);
    }

    public function testNoRawInputBagGetCallsRemainInSourceTree(): void
    {
        $srcDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        $matches = [];
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            if (preg_match('/->(?:query|request)->get\(/', $content) === 1) {
                $matches[] = $file->getFilename();
            }
        }

        self::assertSame([], $matches);
    }

    public function testRemoteUrlImporterEnforcesEarlyContentLengthAndNetrcGuards(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src/Service/RemoteUrlImporter.php');
        self::assertStringContainsString('CURLOPT_NETRC => false', $src);
        self::assertStringContainsString("stripos(\$trimmed, 'content-length:') === 0", $src);
    }

    public function testCliCommandsSanitizeExternalExceptionOutput(): void
    {
        $cmdDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Command' . DIRECTORY_SEPARATOR;
        self::assertStringContainsString('sanitizeDiagnosticText($e->getMessage())', (string) file_get_contents($cmdDir . 'EnrichMetadataCommand.php'));
        self::assertStringContainsString('sanitizeDiagnosticText($e->getMessage())', (string) file_get_contents($cmdDir . 'TrashPurgeCommand.php'));
        self::assertStringContainsString('sanitizeDiagnosticText($e->getMessage())', (string) file_get_contents($cmdDir . 'DoctorCommand.php'));
        self::assertStringContainsString('sanitizeDiagnosticText($e->getMessage())', (string) file_get_contents($cmdDir . 'ThumbnailClearCommand.php'));
        self::assertStringContainsString('sanitizeDiagnosticText($e->getMessage())', (string) file_get_contents($cmdDir . 'StorageStatsCommand.php'));
        self::assertStringContainsString('sanitizeDiagnosticText($e->getMessage())', (string) file_get_contents($cmdDir . 'DuplicatesCommand.php'));
        self::assertStringContainsString('sanitizeDiagnosticText($e->getMessage())', (string) file_get_contents($cmdDir . 'ThumbnailWarmupCommand.php'));
        self::assertStringContainsString('sanitizeDiagnosticText($e->getMessage())', (string) file_get_contents($cmdDir . 'OptimizeImagesCommand.php'));
    }

    public function testJsonPostControllersRejectOversizedContentLengthBeforeReadingBody(): void
    {
        $ctrlDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Controller' . DIRECTORY_SEPARATOR;
        foreach (['ApiController.php', 'PresignedUploadController.php', 'ZipDownloadController.php'] as $file) {
            $src = (string) file_get_contents($ctrlDir . $file);
            $clPos = strpos($src, "get('Content-Length')");
            $bodyPos = strpos($src, '$request->getContent(true)');
            self::assertIsInt($clPos, $file . ' must check Content-Length header');
            self::assertIsInt($bodyPos, $file . ' must read request body as bounded stream');
            self::assertLessThan($bodyPos, $clPos, $file . ' must check Content-Length BEFORE calling $request->getContent(true)');
        }
    }

    public function testFileSecurityGuardBlocksWindowsScriptHostAndShortcutExtensions(): void
    {
        $guard = new FileSecurityGuard();
        foreach (['invoice.lnk', 'shortcut.url', 'payload.wsf', 'dropper.wsh', 'script.jse', 'keys.reg', 'legacy.pif', 'app.war', 'page.cfm'] as $dangerous) {
            $blocked = false;
            try {
                $guard->assertSafeFilename($dangerous);
            } catch (UploadValidationException) {
                $blocked = true;
            }
            self::assertTrue($blocked, sprintf('Expected "%s" to be blocked by FileSecurityGuard.', $dangerous));
        }
    }

    public function testFileManagerPickerPreSubmitRejectsOversizedArrayFlood(): void
    {
        $factory = Forms::createFormFactoryBuilder()
            ->addType(new FileManagerPickerType())
            ->getFormFactory();

        $form = $factory->create(FileManagerPickerType::class, null, ['multiple' => true]);
        $form->submit(array_fill(0, 505, '/uploads/a.jpg'));
        self::assertFalse($form->isValid());

        $bigForm = $factory->create(FileManagerPickerType::class, null, ['multiple' => true]);
        $bigForm->submit([str_repeat('/uploads/long-segment-', 12_000) . '.jpg']);
        self::assertFalse($bigForm->isValid());
    }

    public function testZipArchiveServiceBlocksSpecialUnixNodeTypes(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('ext-zip is required.');
        }

        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'special_nodes.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('regular.txt', 'hello');
        $zip->setExternalAttributesIndex(0, ZipArchive::OPSYS_UNIX, 0x81A4 << 16);
        $zip->addEmptyDir('dir');
        $zip->setExternalAttributesIndex(1, ZipArchive::OPSYS_UNIX, 0x41ED << 16);
        $zip->addFromString('fifo_node', '');
        $zip->setExternalAttributesIndex(2, ZipArchive::OPSYS_UNIX, 0x1180 << 16);
        $zip->addFromString('socket_node', '');
        $zip->setExternalAttributesIndex(3, ZipArchive::OPSYS_UNIX, 0xC1FF << 16);
        $zip->close();

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'Local', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads']]],
        );
        $registry = new VolumeRegistry($config, $this->createStub(StorageFactoryInterface::class), new DynamicPathResolver());
        $service = new ZipArchiveService($registry, new PathNormalizer());
        $assertNotSymlink = new ReflectionMethod($service, 'assertNotSymlink');

        $readZip = new ZipArchive();
        self::assertTrue($readZip->open($zipPath, ZipArchive::RDONLY));
        try {
            $assertNotSymlink->invoke($service, $readZip, 0);
            $assertNotSymlink->invoke($service, $readZip, 1);

            $fifoBlocked = false;
            try {
                $assertNotSymlink->invoke($service, $readZip, 2);
            } catch (UploadValidationException) {
                $fifoBlocked = true;
            }
            self::assertTrue($fifoBlocked, 'Unix FIFO entry inside ZIP must be blocked.');

            $socketBlocked = false;
            try {
                $assertNotSymlink->invoke($service, $readZip, 3);
            } catch (UploadValidationException) {
                $socketBlocked = true;
            }
            self::assertTrue($socketBlocked, 'Unix socket entry inside ZIP must be blocked.');
        } finally {
            $readZip->close();
        }
    }

    public function testCrossVolumeSingleMoveAdjustsSourceVolumeQuotaCache(): void
    {
        $dirA = $this->tempDir . DIRECTORY_SEPARATOR . 'vol_a';
        $dirB = $this->tempDir . DIRECTORY_SEPARATOR . 'vol_b';
        mkdir($dirA, 0775, true);
        mkdir($dirB, 0775, true);
        file_put_contents($dirA . DIRECTORY_SEPARATOR . 'note.txt', 'hello world!'); // 12 bytes

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'vol_a' => ['driver' => 'LocalFileSystem', 'path' => $dirA],
                'vol_b' => ['driver' => 'LocalFileSystem', 'path' => $dirB],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['vol_a', 'vol_b'],
                    'storage_quota' => '10M',
                    'security' => ['voter_enabled' => false],
                    'permissions' => [
                        'view' => true,
                        'move' => true,
                        'upload' => true,
                    ],
                ],
            ],
        );

        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $normalizer = new PathNormalizer();
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $quotaChecker = new StorageQuotaChecker($registry, $normalizer, $cacheManager);
        $dispatcher = new EventDispatcher();
        $ops = new FileOperationsService(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            trashManager: new TrashManager($registry, $normalizer, $dispatcher),
            metadataStorage: new NullMetadataStorage(),
            eventDispatcher: $dispatcher,
            fileSecurityGuard: new FileSecurityGuard(),
            authorizer: new FileManagerAuthorizer(null),
            quotaChecker: $quotaChecker,
        );

        $profile = $config->getProfile('default');
        $volA = $registry->getVolumeForProfile($profile, 'vol_a');
        $volB = $registry->getVolumeForProfile($profile, 'vol_b');
        $scopeA = $normalizer->buildCanonicalKey($volA, '__quota__', $profile->basePath);
        $scopeB = $normalizer->buildCanonicalKey($volB, '__quota__', $profile->basePath);
        $cacheManager->put($profile, $scopeA, ['bytes' => 5000, 'capped' => false]);
        $cacheManager->put($profile, $scopeB, ['bytes' => 1000, 'capped' => false]);

        $ops->moveOrCopy($profile, 'note.txt', '', false, 'vol_a', 'vol_b');

        self::assertSame(['hit' => true, 'data' => ['bytes' => 4988, 'capped' => false]], $cacheManager->peek($profile, $scopeA));
        self::assertSame(['hit' => true, 'data' => ['bytes' => 1012, 'capped' => false]], $cacheManager->peek($profile, $scopeB));
    }

    public function testApiI18nInvalidQueryReturnsNoSniffAndNoStoreHeaders(): void
    {
        $controller = (new ReflectionClass(ApiController::class))->newInstanceWithoutConstructor();
        $response = $controller->i18n(Request::create('/_liveux-file-manager/api/i18n', 'GET', ['locale' => ['en']]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testMetadataSyncListenerEnforcesDeferredEnrichmentCapWithoutSynchronousFallthrough(): void
    {
        $spyEnricher = new class implements AssetEnricherInterface {
            public int $enrichCalls = 0;

            public function supports(string $mimeType): bool
            {
                return true;
            }

            public function enrich(string $localFilePath, string $mimeType, string $locale = 'en', array $context = []): AssetEnrichmentResult
            {
                ++$this->enrichCalls;

                return new AssetEnrichmentResult();
            }
        };

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['uploads'],
                    'ai' => ['enabled' => true, 'auto_enrich_on_upload' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $normalizer = new PathNormalizer();
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $enrichmentService = new AssetEnrichmentService(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            metadataStorage: new NullMetadataStorage(),
            cacheManager: $cacheManager,
            enricher: $spyEnricher,
        );

        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/'));
        $listener = new MetadataSyncListener(
            metadataStorage: new NullMetadataStorage(),
            enrichmentService: $enrichmentService,
            volumeRegistry: $registry,
            requestStack: $requestStack,
        );

        $profile = $config->getProfile('default');
        $volume = $registry->getVolumeForProfile($profile, 'uploads');
        for ($i = 0; $i < 205; ++$i) {
            $path = sprintf('photo-%d.jpg', $i);
            $listener->onFileUploaded(new FileUploadedEvent(
                $profile,
                $volume,
                $path,
                $normalizer->buildCanonicalKey($volume, $path, $profile->basePath),
                128,
                'image/jpeg',
            ));
        }

        $prop = new ReflectionProperty(MetadataSyncListener::class, 'pendingEnrichments');
        $pending = $prop->getValue($listener);
        self::assertIsArray($pending);
        self::assertCount(200, $pending);
        self::assertSame(0, $spyEnricher->enrichCalls);
    }

    public function testFolderMetadataSanitizeFocalPointRejectsNonFiniteNumbers(): void
    {
        self::assertNull(FolderMetadata::sanitizeFocalPoint(['x' => NAN, 'y' => 0.5]));
        self::assertNull(FolderMetadata::sanitizeFocalPoint(['x' => 0.5, 'y' => INF]));
        self::assertNull(FolderMetadata::sanitizeFocalPoint(['x' => -INF, 'y' => 0.5]));
        self::assertNull(FolderMetadata::sanitizeFocalPoint(['x' => '1e500', 'y' => '0.5']));
        self::assertSame(['x' => 0.25, 'y' => 0.75], FolderMetadata::sanitizeFocalPoint(['x' => 0.25, 'y' => 0.75]));
    }

    public function testCacheInvalidationListenerInvalidatesQuotaDetailOnFolderCreateWhileKeepingQuotaWarm(): void
    {
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['uploads'],
                    'storage_quota' => '10M',
                    'ui' => [
                        'show_quota' => true,
                        'show_quota_details' => true,
                    ],
                ],
            ],
        );

        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $normalizer = new PathNormalizer();
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $quotaChecker = new StorageQuotaChecker($registry, $normalizer, $cacheManager);
        $listener = new CacheInvalidationListener($cacheManager, $normalizer, $config, $registry, $quotaChecker);

        $profile = $config->getProfile('default');
        $volume = $registry->getVolumeForProfile($profile, 'uploads');
        $volumeScope = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volume, '', $profile->basePath));
        $quotaKey = $normalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
        $detailKey = $normalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_DETAIL_CACHE_KEY, $profile->basePath);

        $cacheManager->put($profile, $quotaKey, ['bytes' => 4096, 'capped' => false], $volume->cacheTtl, $volumeScope);
        $cacheManager->put($profile, $detailKey, ['totalBytes' => 4096, 'folderCount' => 1], $volume->cacheTtl, $volumeScope);

        $listener->onMutate(new FolderCreatedEvent(
            $profile,
            $volume,
            'empty-dir',
            $normalizer->buildCanonicalKey($volume, 'empty-dir', $profile->basePath),
        ));

        self::assertFalse($cacheManager->peek($profile, $detailKey, $volumeScope)['hit'], 'FolderCreatedEvent must invalidate __quota_detail__ so folder counts stay fresh.');
        self::assertSame(['hit' => true, 'data' => ['bytes' => 4096, 'capped' => false]], $cacheManager->peek($profile, $quotaKey, $volumeScope));
    }

    public function testCacheClearCommandPathOptionCoalescesIntoSingleBatchEpoch(): void
    {
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['uploads'],
                ],
            ],
        );

        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $normalizer = new PathNormalizer();
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $profile = $config->getProfile('default');
        $volume = $registry->getVolumeForProfile($profile, 'uploads');
        $volumeScope = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volume, '', $profile->basePath));

        $docsKey = $normalizer->buildCanonicalKey($volume, 'docs', $profile->basePath);
        $quotaKey = $normalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
        $cacheManager->put($profile, $docsKey, ['items' => []], $volume->cacheTtl, $volumeScope);
        $cacheManager->put($profile, $quotaKey, ['bytes' => 0, 'capped' => false], $volume->cacheTtl, $volumeScope);

        $beforeEpoch = $cacheManager->getInvalidationEpoch();
        $command = new CacheClearCommand($cacheManager, $config, $registry, $normalizer);
        $output = new BufferedOutput();
        $exitCode = $command->run(new ArrayInput(['profile' => 'default', '--volume' => 'uploads', '--path' => 'docs']), $output);

        self::assertSame(0, $exitCode);
        self::assertSame($beforeEpoch + 1, $cacheManager->getInvalidationEpoch());
        self::assertFalse($cacheManager->peek($profile, $docsKey, $volumeScope)['hit']);
        self::assertFalse($cacheManager->peek($profile, $quotaKey, $volumeScope)['hit']);
    }

    public function testGdThumbnailDriverUsesByteSizeParserAndChecksImgWebp(): void
    {
        $driver = new GdThumbnailDriver();
        $method = new ReflectionMethod(GdThumbnailDriver::class, 'hasEnoughMemoryForPixels');
        self::assertIsBool($method->invoke($driver, 100, 100));

        $expectedWebp = function_exists('imagewebp') && ((imagetypes() & \IMG_WEBP) !== 0);
        self::assertSame($expectedWebp, $driver->supportsWebp());

        $src = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Thumbnail' . DIRECTORY_SEPARATOR . 'Driver' . DIRECTORY_SEPARATOR . 'GdThumbnailDriver.php');
        self::assertStringContainsString('ByteSizeParser::parse(', $src);
        self::assertStringNotContainsString('parseIniBytes', $src);
    }

    public function testThumbnailManagerSkipsSymlinksInCacheMaintenance(): void
    {
        $cacheDir = $this->tempDir . DIRECTORY_SEPARATOR . 'thumbs';
        $outsideDir = $this->tempDir . DIRECTORY_SEPARATOR . 'outside';
        mkdir($cacheDir, 0775, true);
        mkdir($outsideDir, 0775, true);

        $realFile = $cacheDir . DIRECTORY_SEPARATOR . str_repeat('a', 64) . '.webp';
        file_put_contents($realFile, 'real-thumb-12');

        $outsideFile = $outsideDir . DIRECTORY_SEPARATOR . str_repeat('b', 64) . '.webp';
        file_put_contents($outsideFile, 'outside-secret');

        $manager = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $linkFile = $cacheDir . DIRECTORY_SEPARATOR . str_repeat('c', 64) . '.webp';
        $symlinkCreated = @symlink($outsideFile, $linkFile);

        $stats = $manager->collectCacheStats($cacheDir);
        self::assertSame(1, $stats['files']);
        self::assertSame(strlen('real-thumb-12'), $stats['bytes']);

        $collected = $manager->collectManagedCacheFiles($cacheDir);
        self::assertCount(1, $collected);

        $deleted = $manager->clearCacheDir($cacheDir);
        self::assertSame(1, $deleted);
        self::assertFileDoesNotExist($realFile);
        self::assertFileExists($outsideFile);
        if ($symlinkCreated) {
            self::assertTrue(is_link($linkFile));
        }

        $src = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Thumbnail' . DIRECTORY_SEPARATOR . 'ThumbnailManager.php');
        self::assertSame(2, substr_count($src, '$file->isLink() || !$file->isFile()'));
        self::assertStringContainsString('if (!$file->isLink() && $file->isFile() && $this->isManagedCacheFile($file))', $src);
    }

    public function testTrashManagerFailsClosedOnOrphanEntriesWhenVoterEnabled(): void
    {
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'voter_on' => [
                    'volumes' => ['uploads'],
                    'trash' => ['enabled' => true],
                    'security' => ['voter_enabled' => true],
                ],
                'voter_off' => [
                    'volumes' => ['uploads'],
                    'trash' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $trashId = '20261201_120000_abcdef01';
        $orphanDir = $this->tempDir . DIRECTORY_SEPARATOR . '.trash' . DIRECTORY_SEPARATOR . $trashId;
        mkdir($orphanDir, 0775, true);
        file_put_contents($orphanDir . DIRECTORY_SEPARATOR . 'secret.pdf', '%PDF-1.4');

        $allowAll = $this->createStub(AuthorizationCheckerInterface::class);
        $allowAll->method('isGranted')->willReturn(true);

        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $manager = new TrashManager($registry, new PathNormalizer(), new EventDispatcher(), authChecker: $allowAll);

        $voterOn = $config->getProfile('voter_on');
        $voterOff = $config->getProfile('voter_off');

        self::assertSame([], $manager->listTrash($voterOn, 'uploads', true));
        self::assertNull($manager->findEntry($voterOn, $trashId, 'uploads', false));

        try {
            $manager->restore($voterOn, $trashId, 'uploads', true);
            self::fail('Orphan restore must fail closed on voter-enabled profile.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.trash_entry_not_found', $e->getTranslationKey());
        }

        try {
            $manager->deletePermanently($voterOn, $trashId, 'uploads', true);
            self::fail('Orphan purge must fail closed on voter-enabled profile.');
        } catch (AccessDeniedException $e) {
            self::assertSame('errors.access_denied', $e->getTranslationKey());
        }

        $recovered = $manager->listTrash($voterOff, 'uploads', true);
        self::assertCount(1, $recovered);
        self::assertTrue($recovered[0]->isOrphan);
        self::assertSame($trashId, $recovered[0]->id);
    }

    public function testPresignedUploadCompleteReChecksDeleteAndBlocksMultipartOverwriteAndCapsSize(): void
    {
        $localFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $localFs->write('existing.bin', 'already-here');

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'bucket' => 'unit-bucket',
                    'region' => 'us-east-1',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3_vol'],
                    'overwrite_policy' => 'overwrite',
                    'security' => ['voter_enabled' => true],
                    'direct_upload' => [
                        'enabled' => true,
                        'max_size' => '100T',
                    ],
                ],
            ],
        );

        $storageFactory = new class($localFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $allowDelete = true;
        $allowRootCreateFolder = false;
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(static function (string $attribute, mixed $subject) use (&$allowDelete, &$allowRootCreateFolder): bool {
            if ($attribute === FileManagerPermissions::DELETE) {
                return $allowDelete;
            }
            if ($attribute === FileManagerPermissions::CREATE_FOLDER && $subject instanceof FileManagerSubject) {
                return $subject->path === '' ? $allowRootCreateFolder : true;
            }

            return true;
        });

        $registry = new VolumeRegistry($provider, $storageFactory);
        $authorizer = new FileManagerAuthorizer($authChecker);
        $service = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: $authorizer,
            signingSecret: 'deep7-presign-secret-key-0123456789',
            presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
        );

        $profile = $provider->getProfile('default');
        self::assertLessThanOrEqual(PresignedUploadService::MAX_SINGLE_PUT_BYTES, $service->resolveEffectivePartSize($profile, 60_000_000_000_000));

        // 1. > 5 TiB multipart request rejected cleanly
        $tooBigThrown = false;
        try {
            $service->initiate($profile, '', 'huge.bin', 6_000_000_000_000, 'application/octet-stream', 's3_vol');
        } catch (UploadValidationException $e) {
            $tooBigThrown = $e->getTranslationKey() === 'errors.file_too_large';
        }
        self::assertTrue($tooBigThrown);

        // 2. Missing root CREATE_FOLDER denies creating top-level prefix even if leaf returns true
        $createDenied = false;
        try {
            $service->initiate($profile, 'top-level-new', 'a.bin', 1024, 'application/octet-stream', 's3_vol');
        } catch (AccessDeniedException) {
            $createDenied = true;
        }
        self::assertTrue($createDenied);

        // 3. Initiating overwrite when DELETE is allowed, then revoking DELETE before complete()
        $init = $service->initiate($profile, '', 'existing.bin', 12, 'application/octet-stream', 's3_vol');
        $allowDelete = false;
        $authorizer->reset();
        $completeDenied = false;
        try {
            $service->complete($profile, (string) $init['completionToken'], 's3_vol');
        } catch (AccessDeniedException) {
            $completeDenied = true;
        }
        self::assertTrue($completeDenied);

        // 4. Multipart complete() refuses to overwrite an existing object when claims['ow'] === false
        $signMethod = new ReflectionMethod(PresignedUploadService::class, 'signCompletionToken');
        $buildClaims = new ReflectionMethod(PresignedUploadService::class, 'buildCompletionClaims');
        $volume = $registry->getVolumeForProfile($profile, 's3_vol');
        $claims = $buildClaims->invoke($service, 'multipart', 'upload-123', $profile, $volume, 'guest', 'existing.bin', 12, 'application/octet-stream', time() + 300, false);
        /** @var string $mpToken */
        $mpToken = $signMethod->invoke($service, $claims);

        $mpBlocked = false;
        try {
            $service->complete($profile, $mpToken, 's3_vol', [['partNumber' => 1, 'etag' => 'etag1']]);
        } catch (UploadValidationException $e) {
            $mpBlocked = $e->getTranslationKey() === 'errors.file_exists';
        }
        self::assertTrue($mpBlocked);
    }

    public function testUploadManagerChunkOverwriteTargetSizeEnforcesAuthAndClientNameBinding(): void
    {
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'secret.bin', str_repeat('X', 2048));
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'other.bin', str_repeat('Y', 256));

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'overwrite_policy' => 'overwrite',
                    'storage_quota' => '10M',
                    'security' => ['voter_enabled' => true],
                ],
            ],
        );

        $allowSecret = false;
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(static function (string $attribute, mixed $subject) use (&$allowSecret): bool {
            if ($subject instanceof FileManagerSubject && $subject->path === 'secret.bin' && in_array($attribute, [FileManagerPermissions::VIEW, FileManagerPermissions::DELETE], true)) {
                return $allowSecret;
            }

            return true;
        });

        $normalizer = new PathNormalizer();
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $quotaChecker = new StorageQuotaChecker($registry, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), authChecker: $authChecker);
        $authorizer = new FileManagerAuthorizer($authChecker);
        $manager = new UploadManager(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authChecker: $authChecker,
            quotaChecker: $quotaChecker,
            authorizer: $authorizer,
        );

        $profile = $provider->getProfile('default');
        $resolveMethod = new ReflectionMethod(UploadManager::class, 'resolveOverwriteTargetSize');
        self::assertSame(0, $resolveMethod->invoke($manager, $profile, 'local', '', 'secret.bin'));

        $allowSecret = true;
        $authorizer->reset();
        self::assertSame(2048, $resolveMethod->invoke($manager, $profile, 'local', '', 'secret.bin'));

        $chunkDir = $this->tempDir . DIRECTORY_SEPARATOR . '_chunks';
        mkdir($chunkDir, 0775, true);
        $chunkSrc = $this->tempDir . DIRECTORY_SEPARATOR . 'part0.tmp';
        file_put_contents($chunkSrc, 'abcd');
        $uploaded = new UploadedFile($chunkSrc, 'secret.bin', 'application/octet-stream', null, true);

        $persistMethod = new ReflectionMethod(UploadManager::class, 'persistChunkLocked');
        $persistMethod->invoke($manager, $chunkDir, $uploaded, 0, 4, 10_000_000, $profile, 'local', 'secret.bin', '');

        $readState = new ReflectionMethod(UploadManager::class, 'readChunkState');
        /** @var array{parts: array<int, int>, totalBytes: int, overwriteTargetSize: ?int, clientName: ?string} $state1 */
        $state1 = $readState->invoke($manager, $chunkDir);
        self::assertSame('secret.bin', $state1['clientName']);
        self::assertSame(2048, $state1['overwriteTargetSize']);

        $chunkSrc2 = $this->tempDir . DIRECTORY_SEPARATOR . 'part1.tmp';
        file_put_contents($chunkSrc2, 'efgh');
        $uploaded2 = new UploadedFile($chunkSrc2, 'other.bin', 'application/octet-stream', null, true);
        $persistMethod->invoke($manager, $chunkDir, $uploaded2, 1, 4, 10_000_000, $profile, 'local', 'other.bin', '');

        /** @var array{parts: array<int, int>, totalBytes: int, overwriteTargetSize: ?int, clientName: ?string} $state2 */
        $state2 = $readState->invoke($manager, $chunkDir);
        self::assertSame('other.bin', $state2['clientName']);
        self::assertSame(256, $state2['overwriteTargetSize']);
    }

    public function testCloudErrorClassifierSanitizeDiagnosticTextIsUtf8SafeAndRedactsBroadSecrets(): void
    {
        $classifier = new CloudErrorClassifier();

        $longUtf8 = 'Hata özeti: ' . str_repeat('ğ', 160);
        $cleanUtf8 = $classifier->sanitizeDiagnosticText($longUtf8);
        self::assertTrue(mb_check_encoding($cleanUtf8, 'UTF-8'));
        $encoded = json_encode(['debugHint' => $cleanUtf8], JSON_THROW_ON_ERROR);
        self::assertIsString($encoded);

        $leaky = 'GET https://ghp_secretToken123@api.github.com/items?sig=topsecret&ok=1 {"aws_secret_access_key":"abc","client_secret":"def","api_key":"ghi"}';
        $redacted = $classifier->sanitizeDiagnosticText($leaky);
        self::assertStringNotContainsString('ghp_secretToken123', $redacted);
        self::assertStringNotContainsString('topsecret', $redacted);
        self::assertStringNotContainsString('"abc"', $redacted);
        self::assertStringNotContainsString('"def"', $redacted);
        self::assertStringNotContainsString('"ghi"', $redacted);
    }

    public function testFileSecurityGuardLooksLikeSvgDocumentCloses256KbBoundaryBypass(): void
    {
        $spacesOnly = $this->tempDir . DIRECTORY_SEPARATOR . 'spaces.txt';
        file_put_contents($spacesOnly, str_repeat(' ', 262_200) . 'plain text tail');
        self::assertTrue(FileSecurityGuard::looksLikeSvgDocument($spacesOnly));

        $straddleSvg = $this->tempDir . DIRECTORY_SEPARATOR . 'straddle.txt';
        file_put_contents($straddleSvg, str_repeat(' ', 262_142) . '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        self::assertTrue(FileSecurityGuard::looksLikeSvgDocument($straddleSvg));

        $normalTxt = $this->tempDir . DIRECTORY_SEPARATOR . 'normal.txt';
        file_put_contents($normalTxt, 'Hello plain text document');
        self::assertFalse(FileSecurityGuard::looksLikeSvgDocument($normalTxt));
    }

    public function testBrowserComponentDirectUploadOmitsVoterDeniedVolumesAndContextKeyIncludesHost(): void
    {
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local_pub' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir],
                's3_secret' => [
                    'driver' => 'AwsS3',
                    'bucket' => 'secret-bucket',
                    'region' => 'us-east-1',
                    'upload_max_size' => '2G',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local_pub', 's3_secret'],
                    'direct_upload' => ['enabled' => true],
                    'security' => ['voter_enabled' => true],
                ],
            ],
        );

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(static function (string $attribute, mixed $subject): bool {
            if ($subject instanceof FileManagerSubject && $subject->volume === 's3_secret') {
                return false;
            }

            return true;
        });

        $ctx = new RequestContext('/app', 'GET', 'tenant-a.test', 'https', 80, 443);
        $urlGenerator = new class($ctx) implements UrlGeneratorInterface {
            public function __construct(public RequestContext $ctx)
            {
            }

            public function setContext(RequestContext $context): void
            {
                $this->ctx = $context;
            }

            public function getContext(): RequestContext
            {
                return $this->ctx;
            }

            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return $this->ctx->getScheme() . '://' . $this->ctx->getHost() . '/' . $name;
            }
        };

        $normalizer = new PathNormalizer();
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $iconsDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'icons';
        $component = new BrowserComponent(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: new DirectoryLister($registry, $normalizer, new DirectoryCacheManager(), new NullMetadataStorage()),
            trashManager: null,
            thumbnailManager: null,
            zipArchiveService: null,
            pathNormalizer: $normalizer,
            urlGenerator: $urlGenerator,
            iconSetRegistry: new IconSetRegistry($iconsDir),
            csrfValidator: new CsrfRequestValidator(),
            authChecker: $authChecker,
        );
        $component->profile = 'default';
        $component->volume = 'local_pub';

        $directCfg = $component->getDirectUploadConfig();
        self::assertSame(['local_pub' => 'LocalFileSystem'], $directCfg['volumeDrivers']);
        self::assertArrayNotHasKey('s3_secret', $directCfg['volumeMaxSizes']);
        self::assertNull($component->getEffectiveDirectUploadPayload());

        $keyMethod = new ReflectionMethod(BrowserComponent::class, 'buildUrlGeneratorContextKey');
        $keyA = $keyMethod->invoke($component);
        $urlGenerator->ctx->setHost('tenant-b.test');
        $keyB = $keyMethod->invoke($component);
        $urlGenerator->ctx->setParameter('_tenant', 'acme');
        $keyC = $keyMethod->invoke($component);

        self::assertNotSame($keyA, $keyB);
        self::assertNotSame($keyB, $keyC);
    }

    public function testDetectExternalVotersPassDoesNotPruneWhenConfigProviderIsDecorated(): void
    {
        $pass = new DetectExternalVotersPass();
        $method = new ReflectionMethod(DetectExternalVotersPass::class, 'usesOnlyStaticYamlConfigProvider');

        // Decorated ChainConfigProvider: ChainConfigProvider becomes an alias to the decorator
        $container = new ContainerBuilder();
        $yamlDef = (new Definition(YamlConfigProvider::class))->addTag('liveux_file_manager.config_provider');
        $container->setDefinition(YamlConfigProvider::class, $yamlDef);
        $container->setDefinition('app.decorator', new Definition(YamlConfigProvider::class));
        $container->setAlias(ChainConfigProvider::class, 'app.decorator');
        $container->setAlias(ConfigProviderInterface::class, ChainConfigProvider::class);
        self::assertFalse($method->invoke($pass, $container));

        // Plain undecorated ChainConfigProvider + YamlConfigProvider -> true
        $plainContainer = new ContainerBuilder();
        $plainContainer->setDefinition(YamlConfigProvider::class, (new Definition(YamlConfigProvider::class))->addTag('liveux_file_manager.config_provider'));
        $plainContainer->setDefinition(ChainConfigProvider::class, new Definition(ChainConfigProvider::class));
        $plainContainer->setAlias(ConfigProviderInterface::class, ChainConfigProvider::class);
        self::assertTrue($method->invoke($pass, $plainContainer));

        // Decorated YamlConfigProvider via factory -> false
        $factoryContainer = new ContainerBuilder();
        $factoryContainer->setDefinition(YamlConfigProvider::class, (new Definition(YamlConfigProvider::class))->setFactory(['AppFactory', 'create']));
        $factoryContainer->setAlias(ConfigProviderInterface::class, YamlConfigProvider::class);
        self::assertFalse($method->invoke($pass, $factoryContainer));
    }

    public function testAutoInjectDialogHostSubscriberIsolatesHostCacheKeysAndHandlesIframeInBalancedTemplates(): void
    {
        $renderCalls = 0;
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback(static function () use (&$renderCalls): string {
            ++$renderCalls;

            return '<dialog data-render="' . $renderCalls . '"></dialog>';
        });

        $subscriber = new AutoInjectDialogHostSubscriber($twig, true, 'default', 1050);
        $renderMethod = new ReflectionMethod(AutoInjectDialogHostSubscriber::class, 'renderDialogHost');

        $reqA = Request::create('https://tenant-a.example.com/admin');
        $reqA->setLocale('en');
        $reqA->attributes->set('_route_params', ['tenant' => 'a']);

        $reqB = Request::create('https://tenant-b.example.com/admin');
        $reqB->setLocale('en');
        $reqB->attributes->set('_route_params', ['tenant' => 'b']);

        $reqA2 = Request::create('https://tenant-a.example.com/admin');
        $reqA2->setLocale('en');
        $reqA2->attributes->set('_route_params', ['tenant' => 'a']);

        $htmlA = $renderMethod->invoke($subscriber, $reqA, 'default', false);
        $htmlB = $renderMethod->invoke($subscriber, $reqB, 'default', false);
        $htmlA2 = $renderMethod->invoke($subscriber, $reqA2, 'default', false);

        self::assertSame('<dialog data-render="1"></dialog>', $htmlA);
        self::assertSame('<dialog data-render="2"></dialog>', $htmlB);
        self::assertSame($htmlA, $htmlA2);
        self::assertSame(2, $renderCalls);

        $balancedMethod = new ReflectionMethod(AutoInjectDialogHostSubscriber::class, 'hasBalancedTemplates');
        $html = '<template><div>ok</div></template><iframe></template></iframe>';
        self::assertFalse($balancedMethod->invoke($subscriber, $html, 0));
    }

    public function testCacheInvalidationListenerHandlesInSegmentDynamicTemplatesAndAliasedVolumeBatchCopy(): void
    {
        $uploadsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'uploads';
        $user42Dir = $uploadsDir . DIRECTORY_SEPARATOR . 'user_42';
        $other42Dir = $uploadsDir . DIRECTORY_SEPARATOR . 'other_42';
        mkdir($user42Dir, 0775, true);
        mkdir($other42Dir, 0775, true);

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'vol_a' => ['driver' => 'LocalFileSystem', 'path' => $user42Dir],
                'vol_b' => ['driver' => 'LocalFileSystem', 'path' => $user42Dir],
                'dyn_local_vol' => ['driver' => 'LocalFileSystem', 'path' => $uploadsDir . '/user_{user_id}'],
                's3_static' => [
                    'driver' => 'AwsS3',
                    'driver_options' => [
                        'bucket' => 'media-bkt',
                        'region' => 'us-east-1',
                        'prefix' => 'tenants/org-42',
                    ],
                ],
                'dyn_s3_vol' => [
                    'driver' => 'AwsS3',
                    'driver_options' => [
                        'bucket' => 'media-bkt',
                        'region' => 'us-east-1',
                        'prefix' => 'tenants/org-{user_id}',
                    ],
                ],
            ],
            profiles: [
                'static_p' => ['volumes' => ['vol_a', 'vol_b'], 'storage_quota' => '10M'],
                'dyn_local_p' => ['volumes' => ['dyn_local_vol']],
                'dyn_s3_p' => ['volumes' => ['dyn_s3_vol']],
            ],
        );

        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $normalizer = new PathNormalizer();
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $quotaChecker = new StorageQuotaChecker($registry, $normalizer, $cacheManager);
        $listener = new CacheInvalidationListener($cacheManager, $normalizer, $config, $registry, $quotaChecker);

        $matchLocal = new ReflectionMethod(CacheInvalidationListener::class, 'matchesLocalDynamicTemplate');
        self::assertTrue($matchLocal->invoke($listener, $config->getProfile('dyn_local_p'), $user42Dir));
        self::assertFalse($matchLocal->invoke($listener, $config->getProfile('dyn_local_p'), $other42Dir));

        $matchS3 = new ReflectionMethod(CacheInvalidationListener::class, 'matchesS3DynamicTemplate');
        self::assertTrue($matchS3->invoke($listener, $config->getProfile('dyn_s3_p'), $config->getVolume('s3_static')));

        // Batched copy between two aliased volumes pointing to the same physical dir must invalidate __quota__
        $staticP = $config->getProfile('static_p');
        $volA = $config->getVolume('vol_a');
        $volB = $config->getVolume('vol_b');
        $scope = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volA, '', $staticP->basePath));
        $quotaKey = $normalizer->buildCanonicalKey($volA, StorageQuotaChecker::QUOTA_CACHE_KEY, $staticP->basePath);
        $cacheManager->put($staticP, $quotaKey, ['bytes' => 100, 'capped' => false], $volA->cacheTtl, $scope);

        $listener->runInBatch(static function () use ($listener, $staticP, $volA, $volB, $normalizer): void {
            $listener->onMove(new ItemMovedEvent(
                profile: $staticP,
                sourceVolume: $volA,
                sourcePath: 'a.txt',
                sourceCanonicalPath: $normalizer->buildCanonicalKey($volA, 'a.txt', $staticP->basePath),
                targetVolume: $volB,
                targetPath: 'b.txt',
                targetCanonicalPath: $normalizer->buildCanonicalKey($volB, 'b.txt', $staticP->basePath),
                isFolder: false,
                isCopy: true,
            ));
        });

        self::assertFalse($cacheManager->peek($staticP, $quotaKey, $scope)['hit']);
    }

    public function testStorageQuotaCheckerBoundsLockStripesAndPickerDetectsNestedDynamicPrefixAndImageOptimizerUsesByteSizeParser(): void
    {
        $resolver = new DynamicPathResolver();
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'root_pub' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir, 'url_prefix' => '/uploads/{user_id}'],
                'sub_pub' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir, 'url_prefix' => '/uploads/{user_id}/avatars'],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['root_pub', 'sub_pub'],
                    'storage_quota' => '10M',
                ],
            ],
        );

        $registry = new VolumeRegistry($config, new FlysystemStorageFactory($resolver), $resolver);
        $normalizer = new PathNormalizer();
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $quotaChecker = new StorageQuotaChecker($registry, $normalizer, $cacheManager);
        $quotaChecker->reset();

        $quotaSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'StorageQuotaChecker.php');
        self::assertStringContainsString("substr(hash('sha256', \$lockScope), 0, 3)", $quotaSrc);
        self::assertStringContainsString('$this->authorizer->reset();', $quotaSrc);

        $pickerType = new FileManagerPickerType($config, null, $registry);
        $resolvePrefixMethod = new ReflectionMethod(FileManagerPickerType::class, 'resolvePreviewUrlPrefix');
        self::assertSame('', $resolvePrefixMethod->invoke($pickerType, 'default', null, $config->getProfile('default')));

        $optimizer = new ImageOptimizer();
        $gdMemMethod = new ReflectionMethod(ImageOptimizer::class, 'hasEnoughMemoryForGd');
        self::assertIsBool($gdMemMethod->invoke($optimizer, 100, 100));

        $optSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'ImageOptimizer.php');
        self::assertStringContainsString('ByteSizeParser::parse(', $optSrc);
        self::assertStringContainsString('$imagick->setFormat($coder);', $optSrc);
    }

    public function testFileSecurityGuardSharesFindSegmentViolationBetweenAssertAndBooleanChecks(): void
    {
        $guardSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Security' . DIRECTORY_SEPARATOR . 'FileSecurityGuard.php');
        self::assertStringContainsString('private function findSegmentViolation(', $guardSrc);
        self::assertStringContainsString('$this->findSegmentViolation($segment, $profile, $knownAscii) === null', $guardSrc);
    }

    public function testThumbnailControllerLazyFilesystemOnLocalFallbackAndAssetEnrichmentSingleSanitization(): void
    {
        $thumbSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Controller' . DIRECTORY_SEPARATOR . 'ThumbnailController.php');
        self::assertStringContainsString('MimeTypes::getDefault()->guessMimeType($localFilePath)', $thumbSrc);
        self::assertStringNotContainsString('->mimeType($cleanPath)', $thumbSrc);

        $enrichSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'AssetEnrichmentService.php');
        self::assertStringContainsString('$this->suggestMetadataForResolvedTarget(', $enrichSrc);

        $resultSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'AI' . DIRECTORY_SEPARATOR . 'AssetEnrichmentResult.php');
        self::assertStringContainsString('FolderMetadata::sanitizeText($value, $maxLen)', $resultSrc);
    }

    public function testZipArchiveServiceCollisionRejectsOverlongExtensionExceeding255Bytes(): void
    {
        $localFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $longExt = str_repeat('a', 248);
        $name = 'x.' . $longExt;
        $localFs->write($name, 'existing');

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads'], 'overwrite_policy' => 'rename']],
        );
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $zipService = new ZipArchiveService($registry, new PathNormalizer());

        $method = new ReflectionMethod(ZipArchiveService::class, 'resolveExtractFileCollision');
        $this->expectException(UploadValidationException::class);
        $method->invoke($zipService, $localFs, $name, 'rename', null);
    }

    public function testFileOperationsServiceDeduplicateAndPruneBatchPathsSupportsCaseInsensitiveMode(): void
    {
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads']]],
        );
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $normalizer = new PathNormalizer();
        $dispatcher = new EventDispatcher();
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), new TrashManager($registry, $normalizer, $dispatcher), new NullMetadataStorage(), $dispatcher);

        $method = new ReflectionMethod(FileOperationsService::class, 'deduplicateAndPruneBatchPaths');
        self::assertSame(['Folder'], $method->invoke($ops, ['Folder', 'folder', 'folder/sub.txt', 'FOLDER/nested/a.jpg'], true));
        self::assertSame(['Folder', 'folder'], $method->invoke($ops, ['Folder', 'folder', 'folder/sub.txt'], false));
    }

    public function testUnicodeHelperConvertBomEncodedBytesHandlesFailureAndRemoteUrlImporterUsesAllIps(): void
    {
        $method = new ReflectionMethod(UnicodeHelper::class, 'convertBomEncodedBytes');
        self::assertSame('hi', $method->invoke(null, "\xFE\xFF\x00h\x00i"));

        $unicodeSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Util' . DIRECTORY_SEPARATOR . 'UnicodeHelper.php');
        self::assertStringContainsString('is_string($converted) ? $converted : \'\'', $unicodeSrc);

        $importerSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'RemoteUrlImporter.php');
        self::assertStringContainsString("implode(',', \$formattedIps)", $importerSrc);
    }

    public function testSvgSanitizerBlocksUtf7PrologAndSvg2ExternalUrlAttributes(): void
    {
        self::assertTrue(SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype('<?xml version="1.0" encoding="UTF-7"?><svg xmlns="http://www.w3.org/2000/svg"/>'));
        self::assertTrue(SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype('+ADw-svg+AD4-+ADw-script+AD4-alert(1)+ADw-/script+AD4-'));
        self::assertTrue(SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype("<!DOCTYPE svg [<!ENTITY xxe 'x'>]><svg/>"));
        self::assertFalse(SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype('<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg"/>'));

        $sanitizer = new SvgSanitizer();
        self::assertSame('', $sanitizer->sanitize('<?xml version="1.0" encoding="UTF-7"?><svg xmlns="http://www.w3.org/2000/svg"/>'));

        $cleaned = $sanitizer->sanitize(
            '<svg xmlns="http://www.w3.org/2000/svg">'
            . '<rect width="10" height="10" mask-image="url(https://evil.example/track.svg#m)" offset-path="url(//evil.example/p)" shape-outside="url(#ok)"/>'
            . '</svg>',
        );
        self::assertNotSame('', $cleaned);
        self::assertStringNotContainsString('evil.example', $cleaned);
        self::assertStringContainsString('shape-outside="url(#ok)"', $cleaned);
    }

    public function testHttpByteRangeParserClampsHugeIntegersWithoutFloatOverflowOrWarning(): void
    {
        $clamped = HttpByteRangeParser::parseSingleByteRange('bytes=0-99999999999999999999999999999', 1024);
        self::assertSame(['status' => 'ok', 'start' => 0, 'end' => 1023], $clamped);

        $inverted = HttpByteRangeParser::parseSingleByteRange('bytes=99999999999999999999999-99999999999999999999998', 1024);
        self::assertSame(['status' => 'invalid'], $inverted);

        $unsat = HttpByteRangeParser::parseSingleByteRange('bytes=99999999999999999999999-', 1024);
        self::assertSame(['status' => 'invalid'], $unsat);

        $suffix = HttpByteRangeParser::parseSingleByteRange('bytes=-99999999999999999999999', 1024);
        self::assertSame(['status' => 'ok', 'start' => 0, 'end' => 1023], $suffix);
    }

    public function testCloudPathReservationStoreAndSuffixedFilename255ByteGuard(): void
    {
        $canonicalDir = 's3://bucket::tenant-a/photos';
        CloudPathReservationStore::withLockedReservations($canonicalDir, static function (array &$reserved, int $now): void {
            $reserved['photos/banner.jpg'] = $now + 120;
        });

        $snap = CloudPathReservationStore::snapshot($canonicalDir);
        self::assertArrayHasKey('banner.jpg', $snap);
        self::assertTrue(CloudPathReservationStore::isReserved($canonicalDir, 'photos/banner.jpg'));
        self::assertTrue(CloudPathReservationStore::isReserved($canonicalDir, 'banner.jpg'));

        CloudPathReservationStore::release($canonicalDir, 'photos/banner.jpg');
        self::assertSame([], CloudPathReservationStore::snapshot($canonicalDir));

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['s3' => ['driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']]],
            profiles: ['default' => ['volumes' => ['s3'], 'direct_upload' => ['enabled' => true]]],
        );
        $resolver = new DynamicPathResolver();
        $factory = new FlysystemStorageFactory($resolver);
        $registry = new VolumeRegistry($config, $factory, $resolver);
        $presigned = new PresignedUploadService(
            $registry,
            $factory,
            new PathNormalizer(),
            new FilenameNormalizer(),
            new EventDispatcher(),
            signingSecret: 'test-signing-secret-0123456789abcdef',
        );

        $buildMethod = new ReflectionMethod(PresignedUploadService::class, 'buildSuffixedFilename');
        $shortTailName = $buildMethod->invoke($presigned, 'ğğğ', str_repeat('a', 250), '1');
        self::assertIsString($shortTailName);
        self::assertLessThanOrEqual(255, strlen($shortTailName));

        $this->expectException(UploadValidationException::class);
        $buildMethod->invoke($presigned, 'x', str_repeat('a', 253), '1');
    }

    public function testCustomVoterEnforcesTargetDestinationAndTokenSwitchInvalidatesMemo(): void
    {
        $tokenStorage = new TokenStorage();
        $userA = new InMemoryUser('alice', 'x', ['ROLE_USER']);
        $userB = new InMemoryUser('bob', 'x', ['ROLE_USER']);
        $tokenStorage->setToken(new UsernamePasswordToken($userA, 'main', ['ROLE_USER']));

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static function (mixed $attribute, mixed $subject = null) use ($tokenStorage): bool {
                unset($attribute);
                if (!$subject instanceof FileManagerSubject) {
                    return true;
                }
                $username = $tokenStorage->getToken()?->getUserIdentifier() ?? '';
                if ($username === 'bob') {
                    return false;
                }
                if ($subject->path === 'restricted' || $subject->targetPath === 'restricted') {
                    return false;
                }

                return true;
            },
        );

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads'], 'security' => ['voter' => true]]],
        );
        $profile = $config->getProfile('default');
        $authorizer = new FileManagerAuthorizer($authChecker, true, $tokenStorage);
        self::assertTrue($authorizer->isGranted($profile, FileManagerPermissions::VIEW, 'allowed', 'uploads'));

        $tokenStorage->setToken(new UsernamePasswordToken($userB, 'main', ['ROLE_USER']));
        self::assertFalse($authorizer->isGranted($profile, FileManagerPermissions::VIEW, 'allowed', 'uploads'));

        $tokenStorage->setToken(new UsernamePasswordToken($userA, 'main', ['ROLE_USER']));
        $resolver = new DynamicPathResolver();
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory($resolver), $resolver);
        $normalizer = new PathNormalizer();
        $dispatcher = new EventDispatcher();
        $ops = new FileOperationsService(
            $registry,
            $normalizer,
            new FilenameNormalizer(),
            new TrashManager($registry, $normalizer, $dispatcher),
            new NullMetadataStorage(),
            $dispatcher,
            $authChecker,
            authorizer: $authorizer,
        );

        $this->expectException(AccessDeniedException::class);
        $ops->createFolder($profile, '', 'restricted');
    }

    public function testLegacyMysqlVersionDetectionAndDirectoryCachePutManyReturnBool(): void
    {
        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('5.7.44'));
        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.0.15'));
        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.0.18-google'));
        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('10.11.8-MariaDB-0ubuntu0.24.04.1'));
        self::assertFalse(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.0.19'));
        self::assertFalse(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.0.36-0ubuntu0.22.04.1'));
        self::assertFalse(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.4.2'));
        self::assertSame('1.50 MB', ByteSizeParser::format(1572864));
        self::assertSame('1.5 MB', ByteSizeParser::format(1572864, 1));
        self::assertSame(['a%2Fb'], PathNormalizer::extractQueryPathValues('profile=default&path=a%2Fb'));
        self::assertNull(PathNormalizer::extractQueryPathValues('path[]=a'));

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads'], 'cache' => ['enabled' => true, 'ttl' => 300]]],
        );
        $profile = $config->getProfile('default');
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $token = $cacheManager->captureWriteToken($profile, 'local::');
        $cacheManager->invalidateAll();

        self::assertFalse($cacheManager->putMany($profile, ['local::' => []], 300, 'local::', null, $token));
        self::assertTrue($cacheManager->putMany($profile, ['local::' => []], 300, 'local::'));
    }

    public function testLeadingDotBlockedExtensionsAndSvgHelpersRejectDangerousDotfilesWhileAllowingBenignOnes(): void
    {
        $guard = new FileSecurityGuard();

        foreach (['.php', '.phtml', '.phar', '.js', '.html', '.svgz', '..php'] as $dangerous) {
            $blocked = false;
            try {
                $guard->assertSafeFilename($dangerous);
            } catch (UploadValidationException) {
                $blocked = true;
            }
            self::assertTrue($blocked, sprintf('Expected leading-dot filename "%s" to be rejected.', $dangerous));
        }

        $guard->assertSafeFilename('.gitignore');
        $guard->assertSafeFilename('.editorconfig');

        self::assertTrue(FileSecurityGuard::isSvgFilename('.svg'));
        self::assertTrue(FileSecurityGuard::isSvgFilename('.SVG'));
        self::assertTrue(FileSecurityGuard::isSvgFilename('logo.svg'));
        self::assertFalse(FileSecurityGuard::isSvgFilename('.gitignore'));
        self::assertTrue(FileSecurityGuard::hasDoubleActiveExtension('shell.php.jpg'));
        self::assertTrue(FileSecurityGuard::hasDoubleActiveExtension('xss.svg.png'));
        self::assertFalse(FileSecurityGuard::hasDoubleActiveExtension('logo.svg'));

        $normalizer = new FilenameNormalizer($guard);
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads'], 'naming' => ['allow_extension_change' => false, 'apply_on_rename' => false]]],
        );
        $profile = $config->getProfile('default');

        $renameBlocked = false;
        try {
            $normalizer->normalizeForRename('README', '.svg', $profile);
        } catch (UploadValidationException) {
            $renameBlocked = true;
        }
        self::assertTrue($renameBlocked, 'Renaming extensionless file to .svg must be blocked when allow_extension_change is false.');
    }

    public function testPathNormalizerBlocksNulByteHppAndSessionLockReleaserPreservesNewSessions(): void
    {
        self::assertNull(PathNormalizer::extractQueryPathValues('path=safe.jpg&path%00=evil.php'));
        self::assertNull(PathNormalizer::extractQueryPathValues('path=safe.jpg&path%00x=evil.php'));
        self::assertNull(PathNormalizer::extractQueryPathValues('path=safe.jpg&path%2500=evil.php'));
        self::assertSame(['safe%20file.jpg'], PathNormalizer::extractQueryPathValues('path=safe%20file.jpg'));

        // New session without matching request cookie must stay open so AbstractSessionListener emits Set-Cookie.
        $newSession = new Session(new MockArraySessionStorage());
        $newSession->start();
        $newReq = Request::create('/download');
        $newReq->setSession($newSession);
        SessionLockReleaser::release($newReq);
        self::assertTrue($newSession->isStarted());

        // Existing session with matching cookie is released early.
        $newReq->cookies->set($newSession->getName(), $newSession->getId());
        SessionLockReleaser::release($newReq);
        self::assertFalse($newSession->isStarted());

        // PrivateTempDirectory creates files strictly inside its confined subdirectory.
        $tmp = PrivateTempDirectory::createTempFile('sweep27_');
        self::assertIsString($tmp);
        $dir = PrivateTempDirectory::resolve('liveux_fm_work', false);
        self::assertNotNull($dir);
        self::assertSame(
            strtolower(str_replace('\\', '/', realpath($dir) ?: $dir)),
            strtolower(str_replace('\\', '/', realpath(dirname($tmp)) ?: dirname($tmp))),
        );
        @unlink($tmp);
    }

    public function testDirectoryListerTreeCacheIsolatesSecurityTokens(): void
    {
        @mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'alpha', 0755, true);
        @mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'secret', 0755, true);

        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads'], 'security' => ['voter_enabled' => true]]],
        );
        $profile = $config->getProfile('default');
        $tokenStorage = new TokenStorage();
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static function (mixed $attribute, mixed $subject) use ($tokenStorage): bool {
                $user = $tokenStorage->getToken()?->getUserIdentifier();
                if ($subject instanceof FileManagerSubject && $subject->path === 'secret') {
                    return $user === 'admin';
                }

                return true;
            },
        );
        $authorizer = new FileManagerAuthorizer($authChecker, true, $tokenStorage);
        $resolver = new DynamicPathResolver();
        $registry = new VolumeRegistry($config, new FlysystemStorageFactory($resolver), $resolver);
        $lister = new DirectoryLister(
            $registry,
            new PathNormalizer(),
            new DirectoryCacheManager(new ArrayAdapter()),
            new NullMetadataStorage(),
            new FileSecurityGuard(),
            $authChecker,
            hasExternalVoters: true,
            authorizer: $authorizer,
        );

        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']));
        $adminTree = $lister->listFullTree($profile, 'uploads');
        $adminPaths = array_column($adminTree, 'path');
        self::assertContains('secret', $adminPaths);

        // Switch security token in the same worker/request without resetting DirectoryLister.
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('guest', null, ['ROLE_USER']), 'main', ['ROLE_USER']));
        $guestTree = $lister->listFullTree($profile, 'uploads');
        $guestPaths = array_column($guestTree, 'path');
        self::assertContains('alpha', $guestPaths);
        self::assertNotContains('secret', $guestPaths);
    }

    public function testTwigRuntimeParityAndDriverNoneHelpersAndIconRegistryBounds(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/_liveux-file-manager/download');
        $runtime = new FileManagerTwigRuntime($urlGenerator);

        foreach (['/uploads/evil.html%3F.jpg', '/uploads/shell.php.jpg', '/uploads/xss.svg.png', '/uploads/web.config'] as $unsafe) {
            $desc = $runtime->describeFieldItem($unsafe, 'default', null, true);
            self::assertNull($desc['href'], sprintf('Expected unsafe URL "%s" to have null href.', $unsafe));
            self::assertNull($desc['imgSrc'], sprintf('Expected unsafe URL "%s" to have null imgSrc.', $unsafe));
        }

        $safeLogo = $runtime->describeFieldItem('/uploads/logo.svg', 'default', null, true);
        self::assertNull($safeLogo['href']);
        self::assertSame('/uploads/logo.svg', $safeLogo['imgSrc']);

        $noMetaConfig = new YamlConfigProvider(
            defaults: ['metadata' => ['enabled' => true, 'driver' => 'none']],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['no_meta' => ['volumes' => ['uploads']]],
        );
        $noThumbConfig = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['no_thumb' => ['volumes' => ['uploads'], 'thumbnail' => ['enabled' => true, 'driver' => 'none']]],
        );
        self::assertFalse($noMetaConfig->getProfile('no_meta')->isMetadataEnabled());
        self::assertTrue($noMetaConfig->getProfile('no_meta')->isThumbnailEnabled());
        self::assertFalse($noThumbConfig->getProfile('no_thumb')->isThumbnailEnabled());
        self::assertTrue($noThumbConfig->getProfile('no_thumb')->isMetadataEnabled());

        // Unknown icon keys must not pollute IconSetRegistry::$builtinSingleIconCache.
        $iconsDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'icons';
        $registry = new IconSetRegistry($iconsDir);
        self::assertSame('', $registry->renderInlineIcon('nonexistent_icon_key_999', 'classic'));
        $singleCacheProp = new ReflectionProperty(IconSetRegistry::class, 'builtinSingleIconCache');
        /** @var array<string, array<string, string>> $singleCache */
        $singleCache = $singleCacheProp->getValue($registry);
        self::assertArrayNotHasKey('nonexistent_icon_key_999', $singleCache['ui'] ?? []);

        // FileManagerBundle::prependAssetMapper honors boolean shorthand `asset_mapper: false`.
        $bundle = new FileManagerBundle();
        $builder = new ContainerBuilder();
        $builder->prependExtensionConfig('framework', ['asset_mapper' => false]);
        $prependMethod = new ReflectionMethod($bundle, 'prependAssetMapper');
        $prependMethod->invoke($bundle, $builder);
        self::assertSame([['asset_mapper' => false]], $builder->getExtensionConfig('framework'));
    }

    public function testSweep28ActiveXmlAndShellExtensionsAndPlusXmlMimeBlocked(): void
    {
        $guard = new FileSecurityGuard();
        foreach (['feed.atom', 'news.rss', 'eq.mml', 'eq.mathml', 'ui.xul', 'bind.xbl', 'onto.owl', 'anim.smil', 'anim.smi', 'play.xspf', 'voice.vxml', 'scene.x3d', 'run.csh', 'tool.tcl'] as $dangerous) {
            $blocked = false;
            try {
                $guard->assertSafeFilename($dangerous);
            } catch (UploadValidationException) {
                $blocked = true;
            }
            self::assertTrue($blocked, sprintf('Expected "%s" to be blocked by FileSecurityGuard.', $dangerous));
        }

        foreach ([
            ['feed.txt', 'application/atom+xml'],
            ['doc.kml', 'text/plain'],
            ['doc.kml', 'application/octet-stream'],
            ['doc.kml', ''],
        ] as [$filename, $mime]) {
            $blocked = false;
            try {
                $guard->assertMimeMatchesExtension($filename, $mime);
            } catch (UploadValidationException) {
                $blocked = true;
            }
            self::assertTrue($blocked, sprintf('Expected "%s" with MIME "%s" to be blocked.', $filename, $mime));
        }

        $guard->assertMimeMatchesExtension('notes.txt', 'text/plain');
        $guard->assertMimeMatchesExtension('data.json', 'application/json');
        $guard->assertMimeMatchesExtension('logo.svg', 'image/svg+xml');
    }

    public function testSweep28PcreDModifierBlocksTrailingNewlineInFastCloudKey(): void
    {
        $normalizer = new PathNormalizer();
        foreach (["foo.txt\n", "folder/sub/file.jpg\n", "con\n"] as $unsafe) {
            $rejected = false;
            try {
                $normalizer->normalizeFastCloudKey($unsafe);
            } catch (InvalidPathException) {
                $rejected = true;
            }
            self::assertTrue($rejected, sprintf('Expected trailing-newline key "%s" to throw InvalidPathException.', addcslashes($unsafe, "\n")));
        }

        self::assertSame('folder/safe-file_01.jpg', $normalizer->normalizeFastCloudKey('folder/safe-file_01.jpg'));
    }

    public function testSweep28PickerTypeClosesParseUrlFailOpenUnicodeWhitespaceAndTrailingDotConfig(): void
    {
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir, 'url_prefix' => '/uploads']],
            profiles: [
                'default' => [
                    'volumes' => ['uploads'],
                    'url_prefix' => '/uploads',
                    'exclude_patterns' => ['/^secrets$/i'],
                ],
            ],
        );
        $profile = $config->getProfile('default');
        $isSafeForProfile = new ReflectionMethod(FileManagerPickerType::class, 'isSafePickerValueForProfile');
        $isSafeValue = new ReflectionMethod(FileManagerPickerType::class, 'isSafePickerValue');

        self::assertFalse($isSafeForProfile->invoke(null, '/uploads/secrets/:99999/flag.jpg', 'url', $profile, ['uploads']));
        self::assertTrue($isSafeForProfile->invoke(null, '/uploads/safe/photo.jpg', 'url', $profile, ['uploads']));

        foreach ([
            "\u{00A0}javascript:alert(1)/foo.jpg",
            '%C2%A0javascript:alert(1)/foo.jpg',
            "\u{FEFF}http://127.0.0.1/a.jpg",
            '/web.config./photo.jpg',
        ] as $unsafe) {
            self::assertFalse($isSafeValue->invoke(null, $unsafe, 'url'), sprintf('Expected unsafe picker value "%s" to be rejected.', $unsafe));
        }

        self::assertTrue($isSafeValue->invoke(null, '/uploads/hero.webp', 'url'));
    }

    public function testSweep28BundlePreservesEnvZIndexAndResolvesParamLocales(): void
    {
        $bundle = new FileManagerBundle();
        $builder = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'kernel.environment' => 'test',
            'kernel.debug' => false,
            'kernel.build_dir' => sys_get_temp_dir(),
            'kernel.cache_dir' => sys_get_temp_dir(),
            'kernel.project_dir' => sys_get_temp_dir(),
        ]));
        $builder->setParameter('app.locale', 'tr');
        $builder->setParameter('kernel.default_locale', '%app.locale%');
        $builder->setParameter('kernel.enabled_locales', ['%app.locale%', 'de']);

        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $builder->registerExtension($extension);
        $builder->loadFromExtension($extension->getAlias(), [
            'defaults' => [
                'z_index' => '%env(int:FM_Z_INDEX)%',
            ],
        ]);
        (new MergeExtensionConfigurationPass([$extension->getAlias()]))->process($builder);

        $zIndexParam = $builder->getParameter('liveux_file_manager.default_z_index');
        self::assertIsString($zIndexParam);
        self::assertStringContainsString('FM_Z_INDEX', $zIndexParam);

        $collectLocales = new ReflectionMethod($bundle, 'collectAllowedCatalogLocales');
        /** @var list<string> $resolvedLocales */
        $resolvedLocales = $collectLocales->invoke($bundle, ['defaults' => [], 'profiles' => []], $builder);
        self::assertContains('tr', $resolvedLocales);
        self::assertContains('de', $resolvedLocales);
    }

    public function testSweep28AuthorizerWeakMapIsolatesRecreatedTokensAndBrowserComponentHonorsStaticFalse(): void
    {
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'default' => [
                    'volumes' => ['uploads'],
                    'security' => ['voter_enabled' => true],
                    'permissions' => [
                        'view' => true,
                        'upload' => false,
                        'delete' => false,
                        'download' => true,
                    ],
                ],
            ],
        );
        $profile = $config->getProfile('default');

        $tokenStorage = new TokenStorage();
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static function () use ($tokenStorage): bool {
                $token = $tokenStorage->getToken();

                return $token !== null && in_array('ROLE_ADMIN', $token->getRoleNames(), true);
            },
        );
        $authorizer = new FileManagerAuthorizer($authChecker, true, $tokenStorage);

        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']));
        self::assertTrue($authorizer->isGranted($profile, FileManagerPermissions::DOWNLOAD, 'a.txt', 'uploads'));

        // Drop previous token and create a brand-new token for the same user identifier with lower privileges.
        $tokenStorage->setToken(null);
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null, ['ROLE_USER']), 'main', ['ROLE_USER']));
        self::assertFalse($authorizer->isGranted($profile, FileManagerPermissions::DOWNLOAD, 'a.txt', 'uploads'));

        // BrowserComponent::resolveI18nCapabilities must honor static `false` permission keys under voter_enabled=true.
        $component = (new ReflectionClass(BrowserComponent::class))->newInstanceWithoutConstructor();
        $setProp = static function (string $name, mixed $value) use ($component): void {
            $prop = new ReflectionProperty(BrowserComponent::class, $name);
            $prop->setValue($component, $value);
        };
        $setProp('configProvider', $config);
        $setProp('authorizer', new FileManagerAuthorizer($authChecker, true, $tokenStorage));
        $setProp('volumeRegistry', new VolumeRegistry($config, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver()));
        $setProp('trashManager', null);
        $setProp('thumbnailManager', null);
        $setProp('zipArchiveService', null);
        $setProp('aiEnrichmentService', null);
        $setProp('shareLinkService', null);
        $setProp('usageGuardService', null);
        $setProp('lazyServices', null);

        $resolveI18nCaps = new ReflectionMethod(BrowserComponent::class, 'resolveI18nCapabilities');
        /** @var array<string, mixed> $caps */
        $caps = $resolveI18nCaps->invoke($component, ['upload' => false, 'delete' => false, 'download' => false]);
        self::assertFalse($caps['upload']);
        self::assertFalse($caps['delete']);
        self::assertTrue($caps['download']);
    }

    public function testSweep28DownloadHeadSkipsPresignedConditional304PrecedesRangeAndStrictIntParsing(): void
    {
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'hello.txt', 'hello world');

        $localConfig = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads'], 'security' => ['voter_enabled' => false]]],
        );
        $localRegistry = new VolumeRegistry($localConfig, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $localController = new DownloadController($localConfig, $localRegistry, new PathNormalizer(), authorizer: new FileManagerAuthorizer(null));

        $headResp = $localController(Request::create('/_liveux-file-manager/download', 'HEAD', ['profile' => 'default', 'volume' => 'uploads', 'path' => 'hello.txt']));
        self::assertSame(200, $headResp->getStatusCode());
        $etag = $headResp->headers->get('ETag');
        self::assertNotNull($etag);

        // Conditional GET with matching ETag + unsatisfiable Range must return 304 Not Modified (RFC 9110 §13.2.2), not 416.
        $condReq = Request::create('/_liveux-file-manager/download', 'GET', ['profile' => 'default', 'volume' => 'uploads', 'path' => 'hello.txt']);
        $condReq->headers->set('If-None-Match', $etag);
        $condReq->headers->set('Range', 'bytes=9999-10000');
        $condResp = $localController($condReq);
        self::assertSame(304, $condResp->getStatusCode());

        // HEAD on an S3 volume with direct_download enabled must NOT return a 302 presigned redirect and must ignore Range.
        $s3Fs = $this->createStub(FilesystemOperator::class);
        $s3Fs->method('fileExists')->willReturn(true);
        $s3Fs->method('fileSize')->willReturn(1024);
        $s3Fs->method('lastModified')->willReturn(1700000000);
        $s3Fs->method('mimeType')->willReturn('application/pdf');
        $s3Config = new YamlConfigProvider(
            defaults: [],
            volumes: ['cloud' => ['driver' => 'AwsS3', 'bucket' => 'b', 'region' => 'us-east-1']],
            profiles: [
                'default' => [
                    'volumes' => ['cloud'],
                    'direct_download' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $s3Factory = new class($s3Fs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };
        $s3Registry = new VolumeRegistry($s3Config, $s3Factory, new DynamicPathResolver());
        $s3Controller = new DownloadController(
            $s3Config,
            $s3Registry,
            new PathNormalizer(),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            authorizer: new FileManagerAuthorizer(null),
        );
        $s3HeadReq = Request::create('/_liveux-file-manager/download', 'HEAD', ['profile' => 'default', 'volume' => 'cloud', 'path' => 'report.pdf']);
        $s3HeadReq->headers->set('Range', 'bytes=0-10');
        $s3HeadResp = $s3Controller($s3HeadReq);
        self::assertSame(200, $s3HeadResp->getStatusCode());
        self::assertSame('1024', $s3HeadResp->headers->get('Content-Length'));

        // Strict bounded integer parsing in ApiController and UploadController rejects scientific notation & clamps huge digits safely.
        $apiCtrl = (new ReflectionClass(ApiController::class))->newInstanceWithoutConstructor();
        $parseQueryInt = new ReflectionMethod(ApiController::class, 'parseBoundedIntQuery');
        self::assertNull($parseQueryInt->invoke($apiCtrl, '1e309', 1, 500));
        self::assertSame(500, $parseQueryInt->invoke($apiCtrl, '9999999999999999999999', 1, 500));
        self::assertSame(1, $parseQueryInt->invoke($apiCtrl, '-9999999999999999999999', 1, 500));
        self::assertSame(24, $parseQueryInt->invoke($apiCtrl, '24', 1, 500));

        $uploadCtrl = (new ReflectionClass(UploadController::class))->newInstanceWithoutConstructor();
        $parsePostInt = new ReflectionMethod(UploadController::class, 'parseNonNegativePostInt');
        self::assertNull($parsePostInt->invoke($uploadCtrl, ['totalChunks' => 'abc'], 'totalChunks', 1));
        self::assertNull($parsePostInt->invoke($uploadCtrl, ['totalChunks' => '1e5'], 'totalChunks', 1));
        self::assertSame(3, $parsePostInt->invoke($uploadCtrl, ['totalChunks' => '3'], 'totalChunks', 1));
    }

    public function testSweep28PresignedOverwriteAbortPreservesConcurrentReservation(): void
    {
        $localFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $uniqueName = 'hero-' . bin2hex(random_bytes(4)) . '.jpg';
        $localFs->write($uniqueName, 'existing');

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'bucket' => 'unit-bucket-sw28',
                    'region' => 'us-east-1',
                    'url_prefix' => 'https://cdn.example.test',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3_vol'],
                    'overwrite_policy' => 'overwrite',
                    'direct_upload' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new class($localFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $normalizer = new PathNormalizer();
        $registry = new VolumeRegistry($provider, $storageFactory);
        $service = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'deep7-sweep28-secret-key-0123456789',
            presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
        );

        $profile = $provider->getProfile('default');
        $volume = $registry->getVolumeForProfile($profile, 's3_vol');
        $scopeKey = $normalizer->buildCanonicalKey($volume, '', $profile->basePath);
        $lowerKey = strtolower($uniqueName);

        try {
            // Simulate a concurrent non-overwrite upload holding a reservation on the exact path.
            CloudPathReservationStore::withLockedReservations($scopeKey, static function (array &$reserved, int $now) use ($lowerKey): void {
                $reserved[$lowerKey] = $now + 300;
            });

            $init = $service->initiate($profile, '', $uniqueName, 128, 'image/jpeg', 's3_vol');
            $service->abort($profile, $init['completionToken'], 's3_vol');

            $stillReserved = CloudPathReservationStore::withLockedReservations($scopeKey, static fn (array &$reserved): bool => isset($reserved[$lowerKey]));
            self::assertTrue($stillReserved, 'Aborting an overwrite presigned upload (ow=true) must not delete another upload\'s active reservation.');
        } finally {
            CloudPathReservationStore::release($scopeKey, $uniqueName);
        }
    }

    public function testSweep29SvgSanitizerBlocksTabAndNewlineUseCycleBypass(): void
    {
        $sanitizer = new SvgSanitizer();

        $cyclicSvg = '<svg xmlns="http://www.w3.org/2000/svg"><defs><g id="cyc"><use href="#c&#x09;yc"/></g></defs><use href="#c&#x0a;yc"/></svg>';
        $cleanedCycle = $sanitizer->sanitize($cyclicSvg);
        self::assertStringNotContainsString('#c', $cleanedCycle, 'Embedded tab/newline XML char refs in <use href> must be stripped.');

        $validSvg = '<svg xmlns="http://www.w3.org/2000/svg"><defs><rect id="ok" width="10" height="10"/></defs><use href="#ok"/></svg>';
        self::assertStringContainsString('#ok', $sanitizer->sanitize($validSvg));
    }

    public function testSweep29PresignedUploadVerifiesStoredMimeDisablesAclAndGuardsClaimNonce(): void
    {
        $localFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $localFs->write('banner.jpg', '<html><script>alert(1)</script></html>');

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'bucket' => 'unit-bucket-sw29',
                    'region' => 'us-east-1',
                    'driver_options' => [
                        'bucket' => 'unit-bucket-sw29',
                        'region' => 'us-east-1',
                        'acl' => 'public-read',
                        'disable_acl' => true,
                    ],
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3_vol'],
                    'direct_upload' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $factorySrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src/Storage/FlysystemStorageFactory.php');
        self::assertStringContainsString("'acl' => (!\$disableAcl && \$hasExplicitAcl) ? \$options['acl'] : null", $factorySrc);
        if (class_exists(S3Client::class)) {
            $volume = $provider->getVolume('s3_vol');
            $ctx = $storageFactory->createS3PresignContext($volume);
            self::assertNull($ctx['acl'], 'disable_acl: true must suppress explicit acl in S3 presign context.');
        }

        $replayCache = new ArrayAdapter();
        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, $storageFactory),
            storageFactory: $storageFactory,
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            signingSecret: 'deep7-sweep29-secret-key-0123456789',
            replayCache: $replayCache,
        );

        $profile = $provider->getProfile('default');
        $assertMime = new ReflectionMethod($service, 'assertUploadedObjectMimeMatches');
        $now = time();
        $irreversible = false;

        $rejected = false;
        try {
            $assertMime->invokeArgs($service, [$profile, $localFs, 'banner.jpg', 'text/html; charset=UTF-8', 'image/jpeg', $now, $now, false, true, &$irreversible]);
        } catch (UploadValidationException) {
            $rejected = true;
        }
        self::assertTrue($rejected, 'Spoofed text/html Content-Type on S3 presigned upload must be rejected.');
        self::assertTrue($irreversible);
        self::assertFalse($localFs->fileExists('banner.jpg'), 'Newly uploaded object with spoofed MIME must be rolled back.');

        // Claim nonce ownership: releasing with a stale nonce must NOT delete a newer active claim in PSR-6 cache.
        $claimMethod = new ReflectionMethod($service, 'claimCompletionTokenId');
        $releaseMethod = new ReflectionMethod($service, 'releaseCompletionTokenId');
        $claims = ['exp' => $now + 300, 'jti' => bin2hex(random_bytes(16))];
        /** @var string $activeNonce */
        $activeNonce = $claimMethod->invoke($service, $claims);
        $releaseMethod->invoke($service, $claims, 'stale_other_nonce');
        self::assertTrue($replayCache->getItem('liveux_fm_presign_jti_' . $claims['jti'])->isHit());
        $releaseMethod->invoke($service, $claims, $activeNonce);
        self::assertFalse($replayCache->getItem('liveux_fm_presign_jti_' . $claims['jti'])->isHit());
    }

    public function testSweep29AutoInjectDialogHostEnforcesAuthWithPickerAndClearsCacheOnReset(): void
    {
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<div id="liveux-fm-dialog-host"></div>');

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads'], 'security' => ['voter_enabled' => true]]],
        );

        $denyAll = $this->createStub(AuthorizationCheckerInterface::class);
        $denyAll->method('isGranted')->willReturn(false);

        $subscriber = new AutoInjectDialogHostSubscriber(
            twig: $twig,
            enabled: true,
            defaultProfile: 'default',
            defaultZIndex: 1050,
            configProvider: $provider,
            authChecker: $denyAll,
        );

        $htmlWithPicker = '<html><body><div data-controller="liveux--file-manager-bundle--picker"></div></body></html>';
        $response = new Response($htmlWithPicker, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ResponseEvent($kernel, Request::create('/page'), HttpKernelInterface::MAIN_REQUEST, $response);
        $subscriber->onKernelResponse($event);

        self::assertStringNotContainsString('liveux-fm-dialog-host', (string) $response->getContent(), 'Picker markup must not bypass VIEW authorization for DialogHost auto-injection.');

        // reset() must clear renderedHostCache so worker processes never leak stale HTML across requests.
        $cacheProp = new ReflectionProperty(AutoInjectDialogHostSubscriber::class, 'renderedHostCache');
        $cacheProp->setValue($subscriber, ['k' => '<div>stale</div>']);
        $subscriber->reset();
        self::assertSame([], $cacheProp->getValue($subscriber));
    }

    public function testSweep29PathNormalizerIsolatesFlysystemServiceAndConfigPreservesEnvZipExtract(): void
    {
        $normalizer = new PathNormalizer();
        $volA = new VolumeConfig(name: 'media', label: 'Media', group: 'network', driver: 'FlysystemService', driverOptions: ['service' => 'tenant_a.storage']);
        $volB = new VolumeConfig(name: 'media', label: 'Media', group: 'network', driver: 'FlysystemService', driverOptions: ['service' => 'tenant_b.storage']);

        $keyA = $normalizer->buildCanonicalKey($volA, 'invoice.pdf');
        $keyB = $normalizer->buildCanonicalKey($volB, 'invoice.pdf');
        self::assertNotSame($keyA, $keyB, 'Distinct FlysystemService IDs sharing a volume name must produce distinct canonical keys.');

        $bundle = new FileManagerBundle();
        $builder = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'kernel.environment' => 'test',
            'kernel.debug' => false,
            'kernel.build_dir' => sys_get_temp_dir(),
            'kernel.cache_dir' => sys_get_temp_dir(),
            'kernel.project_dir' => sys_get_temp_dir(),
        ]));
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $builder->registerExtension($extension);
        $builder->loadFromExtension($extension->getAlias(), [
            'profiles' => [
                'default' => [
                    'zip' => ['allow_extract' => '%env(bool:FM_ZIP_EXTRACT)%'],
                    'permissions' => ['extract_zip' => true],
                ],
            ],
        ]);
        (new MergeExtensionConfigurationPass([$extension->getAlias()]))->process($builder);

        /** @var array<string, array<string, mixed>> $profiles */
        $profiles = $builder->getParameter('liveux_file_manager.profiles');
        self::assertTrue($profiles['default']['permissions']['extract_zip'] ?? false, 'Compile-time validation must not overwrite extract_zip to false when zip.allow_extract is an env placeholder.');
    }

    public function testSweep29ReservationShardingCacheWriteTokenAndTrashScanDenial(): void
    {
        $dirA = 's3::sw29-bucket-' . bin2hex(random_bytes(4)) . '/dir-a';
        $dirB = 's3::sw29-bucket-' . bin2hex(random_bytes(4)) . '/dir-b';

        try {
            CloudPathReservationStore::withLockedReservations($dirA, static function (array &$reserved, int $now): void {
                $reserved['file.jpg'] = $now + 300;
            });
            CloudPathReservationStore::withLockedReservations($dirB, static function (array &$reserved, int $now): void {
                $reserved['other.jpg'] = $now + 300;
            });

            self::assertArrayHasKey('file.jpg', CloudPathReservationStore::snapshot($dirA));
            self::assertArrayNotHasKey('other.jpg', CloudPathReservationStore::snapshot($dirA));
            self::assertArrayHasKey('other.jpg', CloudPathReservationStore::snapshot($dirB));
        } finally {
            CloudPathReservationStore::release($dirA, 'file.jpg');
            CloudPathReservationStore::release($dirB, 'other.jpg');
        }

        // DirectoryCacheManager::updateCachedValue must abort when a concurrent invalidation occurs mid-update.
        $config = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['uploads'], 'security' => ['voter_enabled' => true]]],
        );
        $profile = $config->getProfile('default');
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $cacheManager->put($profile, 'local::__sha256__', ['sizes' => [10 => ['a.txt']]], 60, 'local::');
        $updated = $cacheManager->updateCachedValue(
            $profile,
            'local::__sha256__',
            static function (mixed $cached) use ($cacheManager, $profile): array {
                $cacheManager->invalidateVolumeScope('local::', $profile->name);

                return is_array($cached) ? $cached : [];
            },
            60,
            'local::',
        );
        self::assertFalse($updated, 'updateCachedValue must return false when invalidated mid-update.');

        // ApiController::canAttemptTrashScan must return false when no external voters exist.
        $apiCtrl = (new ReflectionClass(ApiController::class))->newInstanceWithoutConstructor();
        $authProp = new ReflectionProperty(ApiController::class, 'authorizer');
        $authProp->setValue($apiCtrl, new FileManagerAuthorizer(null, false));
        $canScan = new ReflectionMethod(ApiController::class, 'canAttemptTrashScan');
        self::assertFalse($canScan->invoke($apiCtrl, $profile));
    }

    public function testSweep29AnimatedWebpRiffParserAndLosslessMetadataStripping(): void
    {
        $optimizer = new ImageOptimizer();
        $isAnimWebp = new ReflectionMethod($optimizer, 'isAnimatedWebp');
        $stripWebp = new ReflectionMethod($optimizer, 'stripWebpMetadataChunks');
        $stripPng = new ReflectionMethod($optimizer, 'stripPngMetadataChunks');

        // 1. Static VP8X WebP whose EXIF payload contains ASCII "ANIM" must NOT be flagged as animated.
        $vp8xStatic = 'VP8X' . pack('V', 10) . "\x08" . str_repeat("\x00", 9); // EXIF bit set, ANIM bit (0x02) NOT set
        $exifChunk = 'EXIF' . pack('V', 8) . 'GPS_ANIM';
        $vp8Payload = 'VP8 ' . pack('V', 4) . "\x00\x00\x00\x00";
        $staticBody = $vp8xStatic . $exifChunk . $vp8Payload;
        $staticWebp = $this->tempDir . DIRECTORY_SEPARATOR . 'static_exif_anim.webp';
        file_put_contents($staticWebp, 'RIFF' . pack('V', strlen($staticBody) + 4) . 'WEBP' . $staticBody);
        self::assertFalse($isAnimWebp->invoke($optimizer, $staticWebp, 'image/webp'));

        // 2. Animated VP8X WebP with EXIF chunk: detected as animated and EXIF stripped losslessly while ANIM kept.
        $vp8xAnim = 'VP8X' . pack('V', 10) . "\x0A" . str_repeat("\x00", 9); // ANIM (0x02) + EXIF (0x08)
        $animChunk = 'ANIM' . pack('V', 6) . str_repeat("\x00", 6);
        $animBody = $vp8xAnim . $exifChunk . $animChunk;
        $animWebp = $this->tempDir . DIRECTORY_SEPARATOR . 'animated.webp';
        file_put_contents($animWebp, 'RIFF' . pack('V', strlen($animBody) + 4) . 'WEBP' . $animBody);
        self::assertTrue($isAnimWebp->invoke($optimizer, $animWebp, 'image/webp'));
        self::assertTrue($stripWebp->invoke($optimizer, $animWebp));
        $strippedWebpBytes = (string) file_get_contents($animWebp);
        self::assertStringNotContainsString('GPS_ANIM', $strippedWebpBytes);
        self::assertStringContainsString('ANIM', $strippedWebpBytes);
        self::assertSame(0x02, ord($strippedWebpBytes[20]));

        // 3. APNG with tEXt chunk: tEXt stripped losslessly while acTL and IEND remain intact.
        $makePngChunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $apngPath = $this->tempDir . DIRECTORY_SEPARATOR . 'anim.png';
        $apngBytes = "\x89PNG\r\n\x1A\n"
            . $makePngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            . $makePngChunk('acTL', pack('NN', 2, 0))
            . $makePngChunk('tEXt', "Comment\x00SecretGPSData")
            . $makePngChunk('IEND', '');
        file_put_contents($apngPath, $apngBytes);
        self::assertTrue($optimizer->isAnimatedPng($apngPath, 'image/png'));
        self::assertTrue($stripPng->invoke($optimizer, $apngPath));
        $strippedPngBytes = (string) file_get_contents($apngPath);
        self::assertStringNotContainsString('SecretGPSData', $strippedPngBytes);
        self::assertStringContainsString('acTL', $strippedPngBytes);
        self::assertStringContainsString('IEND', $strippedPngBytes);
    }

    public function testSweep29TwigRuntimeContextScopingThumbnailDisabledSkipAndDuplicatesJsonError(): void
    {
        $ctx = new RequestContext('', 'GET', 'a.example.test', 'https');
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('getContext')->willReturnCallback(static fn (): RequestContext => $ctx);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = [], int $refType = UrlGeneratorInterface::ABSOLUTE_PATH): string => $refType === UrlGeneratorInterface::ABSOLUTE_URL
                ? sprintf('%s://%s/_liveux-file-manager/download', $ctx->getScheme(), $ctx->getHost())
                : '/_liveux-file-manager/download',
        );

        $runtime = new FileManagerTwigRuntime($urlGenerator);
        $matchOrigin = new ReflectionMethod($runtime, 'matchesBundleEndpointOrigin');
        self::assertTrue($matchOrigin->invoke($runtime, 'liveux_file_manager_download', 'https://a.example.test/_liveux-file-manager/download', false));
        $ctx->setHost('b.example.test');
        self::assertFalse($matchOrigin->invoke($runtime, 'liveux_file_manager_download', 'https://a.example.test/_liveux-file-manager/download', false));
        self::assertTrue($matchOrigin->invoke($runtime, 'liveux_file_manager_download', 'https://b.example.test/_liveux-file-manager/download', false));

        // ThumbnailClearCommand::countCacheDirUsage ignores profiles with thumbnail.enabled=false or driver=none.
        $sharedCacheDir = $this->tempDir . DIRECTORY_SEPARATOR . 'shared_thumbs';
        $cfg = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'active' => ['volumes' => ['uploads'], 'thumbnail' => ['enabled' => true, 'cache_dir' => $sharedCacheDir]],
                'disabled' => ['volumes' => ['uploads'], 'thumbnail' => ['enabled' => false, 'cache_dir' => $sharedCacheDir]],
                'driver_none' => ['volumes' => ['uploads'], 'thumbnail' => ['enabled' => true, 'driver' => 'none', 'cache_dir' => $sharedCacheDir]],
            ],
        );
        $resolver = new DynamicPathResolver();
        $registry = new VolumeRegistry($cfg, new FlysystemStorageFactory($resolver), $resolver);
        $scanner = new ProfileFileScanner($cfg, $registry, new PathNormalizer(), new FileSecurityGuard());
        $clearCmd = new ThumbnailClearCommand($cfg, new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()), $scanner);
        $countMethod = new ReflectionMethod($clearCmd, 'countCacheDirUsage');
        /** @var array<string, int> $counts */
        $counts = $countMethod->invoke($clearCmd);
        self::assertCount(1, $counts);
        self::assertSame(1, array_values($counts)[0]);

        // DuplicatesCommand --json emits valid JSON on input errors instead of plain text banners.
        $dupCmd = new DuplicatesCommand($scanner, new DuplicateDetector($registry, new PathNormalizer(), new DirectoryCacheManager(new ArrayAdapter())));
        $output = new BufferedOutput();
        $exit = $dupCmd->run(new ArrayInput(['--json' => true, '--min-size' => 'abc']), $output);
        self::assertSame(1, $exit);
        $decoded = json_decode($output->fetch(), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('error', $decoded);
    }

    public function testSweep30TrashBatchFifoAncestorCollisionMoveBatchLeafExtractWebpTrailingAndCloneMetadata(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 's30_ops';
        mkdir($root . '/docs', 0775, true);
        mkdir($root . '/dirA', 0775, true);
        mkdir($root . '/dest', 0775, true);
        file_put_contents($root . '/docs/report.pdf', 'pdf-bytes');
        file_put_contents($root . '/a.txt', 'alpha');
        file_put_contents($root . '/dirA/child.txt', 'child-bytes');

        $cfg = new YamlConfigProvider(
            defaults: [],
            volumes: ['uploads' => ['driver' => 'LocalFileSystem', 'path' => $root]],
            profiles: [
                'default' => [
                    'volumes' => ['uploads'],
                    'trash' => ['enabled' => true, 'max_size' => '10K'],
                    'zip' => ['enabled' => true, 'allow_extract' => true],
                    'security' => ['voter_enabled' => false],
                    'image_optimization' => ['enabled' => true, 'strip_exif' => true],
                ],
                'voter_zip' => [
                    'volumes' => ['uploads'],
                    'zip' => ['enabled' => true, 'allow_extract' => true],
                    'security' => ['voter_enabled' => true],
                ],
            ],
        );
        $resolver = new DynamicPathResolver();
        $registry = new VolumeRegistry($cfg, new FlysystemStorageFactory($resolver), $resolver);
        $normalizer = new PathNormalizer();
        $dispatcher = new EventDispatcher();
        $profile = $cfg->getProfile('default');

        // 1. TrashManager::planFifoTrashEvictions excludes pre-scanned / newly planned batch trash IDs (no self-eviction)
        $trashManager = new TrashManager($registry, $normalizer, $dispatcher);
        $planMethod = new ReflectionMethod($trashManager, 'planFifoTrashEvictions');
        $newEntryA = new TrashEntry('20261201_120000_aaaaaaaaaa', 'a.bin', 'a.bin', 'uploads', false, 4096, time(), null);
        $newEntryB = new TrashEntry('20261201_120000_bbbbbbbbbb', 'b.bin', 'b.bin', 'uploads', false, 4096, time(), null);
        $evictions = $planMethod->invoke(
            $trashManager,
            $profile,
            'uploads',
            8192,
            [$newEntryA, $newEntryB],
            ['20261201_120000_aaaaaaaaaa' => true, '20261201_120000_bbbbbbbbbb' => true],
        );
        self::assertSame([], $evictions, 'Newly planned batch trash IDs must never be double-counted or self-evicted');

        // 2. UploadManager blocks uploading beneath an existing file ancestor (docs/report.pdf)
        $uploadManager = new UploadManager($registry, $normalizer, new FilenameNormalizer(), $dispatcher);
        $tmpUpload = $this->tempDir . DIRECTORY_SEPARATOR . 'logo.txt';
        file_put_contents($tmpUpload, 'hello');
        $uploadedFile = new UploadedFile($tmpUpload, 'logo.txt', 'text/plain', null, true);
        try {
            $uploadManager->handleUpload($profile, $uploadedFile, 'docs/report.pdf', 'uploads');
            self::fail('Expected UploadValidationException for existing file ancestor collision.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.target_exists', $e->getTranslationKey());
        }

        // 3. FileOperationsService::assertTargetDirectoryAccessible blocks cloud file ancestor collision
        $cloudFs = $this->createStub(FilesystemOperator::class);
        $cloudFs->method('fileExists')->willReturnCallback(static fn (string $p): bool => $p === 'docs/report.pdf');
        $cloudVol = new VolumeConfig('s3', 'S3', 's3', 'AwsS3', null, '/cdn', false, ['bucket' => 'b']);
        $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trashManager, new NullMetadataStorage(), $dispatcher);
        $assertTargetMethod = new ReflectionMethod($ops, 'assertTargetDirectoryAccessible');
        try {
            $assertTargetMethod->invoke($ops, $profile, $cloudVol, $cloudFs, 'docs/report.pdf/nested');
            self::fail('Expected FileManagerException when cloud ancestor is an existing file.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.target_exists', $e->getTranslationKey());
        }

        // 4. FileOperationsService::moveOrCopyBatch deduplicates duplicate paths & prunes nested descendants cleanly
        $ops->moveOrCopyBatch($profile, ['a.txt', 'a.txt', 'dirA', 'dirA/child.txt'], 'dest', false, 'uploads', 'uploads');
        self::assertFileExists($root . '/dest/a.txt');
        self::assertFileExists($root . '/dest/dirA/child.txt');
        self::assertFileDoesNotExist($root . '/dirA/child.txt');

        // 5. ZipArchiveService::extractArchive enforces EXTRACT_ZIP on leaf files (not only parent directory)
        $zipPath = $root . '/sample.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('blocked.txt', 'secret');
        $zip->close();
        $leafDenyAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $leafDenyAuth->method('isGranted')->willReturnCallback(
            static function (string $attribute, mixed $subject): bool {
                if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::EXTRACT_ZIP && str_ends_with($subject->path, 'blocked.txt')) {
                    return false;
                }

                return true;
            },
        );
        $zipService = new ZipArchiveService($registry, $normalizer, authChecker: $leafDenyAuth, eventDispatcher: $dispatcher);
        $voterZipProfile = $cfg->getProfile('voter_zip');
        try {
            $zipService->extractArchive($voterZipProfile, 'sample.zip', 'dest', 'uploads');
            self::fail('Expected AccessDeniedException when EXTRACT_ZIP is denied on leaf target file.');
        } catch (AccessDeniedException) {
            self::assertFileDoesNotExist($root . '/dest/blocked.txt');
        }

        // 6. ImageOptimizer strips EXIF + trailing polyglot bytes past RIFF length on animated WebP and marks metadataStripped
        $vp8xPayload = chr(0x02 | 0x08) . str_repeat("\0", 9); // ANIM (0x02) + EXIF (0x08)
        $animPayload = str_repeat("\0", 6);
        $exifPayload = 'ExifGPS';
        $riffBody = 'WEBP'
            . 'VP8X' . pack('V', strlen($vp8xPayload)) . $vp8xPayload
            . 'ANIM' . pack('V', strlen($animPayload)) . $animPayload
            . 'EXIF' . pack('V', strlen($exifPayload)) . $exifPayload . "\0";
        $webpPath = $this->tempDir . DIRECTORY_SEPARATOR . 'anim_trailing.webp';
        file_put_contents($webpPath, 'RIFF' . pack('V', strlen($riffBody)) . $riffBody . 'TRAILING_POLYGLOT_JUNK');

        $optimizer = new ImageOptimizer();
        $optResult = $optimizer->optimizeIfEnabled($webpPath, 'anim_trailing.webp', 'image/webp', $profile);
        self::assertFalse($optResult['optimized'], 'Chunk-stripped animated WebP must keep optimized=false so ImageEditor still requires full pixel re-encode');
        self::assertTrue($optResult['metadataStripped'] ?? false, 'Chunk-stripped animated WebP must set metadataStripped=true for OptimizeImagesCommand');
        $cleanedWebp = (string) file_get_contents($webpPath);
        self::assertStringNotContainsString('ExifGPS', $cleanedWebp);
        self::assertStringNotContainsString('TRAILING_POLYGLOT_JUNK', $cleanedWebp);

        // 7. MetadataSyncListener clears stale pre-existing target metadata on single-file clone and filtered folder copy
        $metaFile = $this->tempDir . DIRECTORY_SEPARATOR . 'meta.json';
        $metaStorage = new JsonFileMetadataStorage($metaFile);
        $vol = $cfg->getVolume('uploads');
        $srcFileCanon = $normalizer->buildCanonicalKey($vol, 'dest/a.txt', $profile->basePath);
        $dstFileCanon = $normalizer->buildCanonicalKey($vol, 'dest/a-copy.txt', $profile->basePath);
        $metaStorage->save($dstFileCanon, new FolderMetadata(alt: 'Stale Orphan Alt'));

        $syncListener = new MetadataSyncListener($metaStorage, null, $registry);
        $syncListener->onItemCloned(new ItemClonedEvent($profile, $vol, 'dest/a.txt', $srcFileCanon, 'dest/a-copy.txt', $dstFileCanon, false));
        self::assertTrue($metaStorage->get($dstFileCanon)->isEmpty(), 'Cloning a metadata-free file must clear stale target metadata');

        $srcDirCanon = $normalizer->buildCanonicalKey($vol, 'dest/dirA', $profile->basePath);
        $dstDirCanon = $normalizer->buildCanonicalKey($vol, 'dest/dirA-copy', $profile->basePath);
        $metaStorage->save($dstDirCanon . '/ghost.txt', new FolderMetadata(title: 'Orphan Child'));
        $syncListener->onItemCloned(new ItemClonedEvent($profile, $vol, 'dest/dirA', $srcDirCanon, 'dest/dirA-copy', $dstDirCanon, true, ['dest/dirA-copy/child.txt']));
        self::assertTrue($metaStorage->get($dstDirCanon . '/ghost.txt')->isEmpty(), 'Filtered folder clone must purge stale target prefix metadata');
    }

    public function testSweep30DirectoryListerNoCacheVoterFileCountsFlysystemServiceOverlapDbalAndThumbnailStats(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 's30_lister';
        mkdir($root . '/hr', 0775, true);
        file_put_contents($root . '/hr/handbook.pdf', 'public');
        file_put_contents($root . '/hr/salary-1.pdf', 'secret1');
        file_put_contents($root . '/hr/salary-2.pdf', 'secret2');

        $cfg = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => ['driver' => 'LocalFileSystem', 'path' => $root],
                'sftp_a' => ['driver' => 'FlysystemService', 'driver_options' => ['service' => 'app.shared_sftp']],
                'sftp_b' => ['driver' => 'FlysystemService', 'driver_options' => ['service' => 'app.shared_sftp']],
            ],
            profiles: [
                'nocache' => [
                    'volumes' => ['local'],
                    'cache' => ['enabled' => false, 'ttl' => 3600],
                    'security' => ['voter_enabled' => true],
                    'ui' => ['show_folder_item_count' => true, 'folder_count_mode' => 'recursive_files'],
                ],
                'shared_sftp' => [
                    'volumes' => ['sftp_a', 'sftp_b'],
                ],
            ],
        );
        $resolver = new DynamicPathResolver();
        $registry = new VolumeRegistry($cfg, new FlysystemStorageFactory($resolver), $resolver);
        $normalizer = new PathNormalizer();
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $noCacheProfile = $cfg->getProfile('nocache');

        // 1. DirectoryLister with external voter filters denied files inside visible folders from folder count badges
        $salaryDenyAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $salaryDenyAuth->method('isGranted')->willReturnCallback(
            static function (string $attribute, mixed $subject): bool {
                if ($subject instanceof FileManagerSubject && str_contains($subject->path, 'salary-')) {
                    return false;
                }

                return true;
            },
        );
        $lister = new DirectoryLister($registry, $normalizer, $cacheManager, new NullMetadataStorage(), new FileSecurityGuard(), $salaryDenyAuth, true);
        $tree1 = $lister->listFullTree($noCacheProfile, 'local');
        self::assertCount(1, $tree1);
        self::assertSame('hr', $tree1[0]['path']);
        self::assertSame(1, $tree1[0]['itemCount'], 'Visible folder badge must exclude voter-denied files inside it');

        // 2. DirectoryLister with cache.enabled: false never serves stale in-request tree after mutations
        mkdir($root . '/finance', 0775, true);
        file_put_contents($root . '/hr/policy.pdf', 'public-2');
        $tree2 = $lister->listFullTree($noCacheProfile, 'local');
        $byPath = [];
        foreach ($tree2 as $node) {
            $byPath[$node['path']] = $node['itemCount'];
        }
        self::assertArrayHasKey('finance', $byPath, 'cache.enabled=false must reflect new folders in same request');
        self::assertSame(2, $byPath['hr'], 'cache.enabled=false must reflect updated file count in same request');

        // 3. Shared FlysystemService volumes share lock scopes & overlap in CacheInvalidationListener + OptimizeImagesCommand
        $sftpProfile = $cfg->getProfile('shared_sftp');
        $volA = $cfg->getVolume('sftp_a');
        $volB = $cfg->getVolume('sftp_b');

        $quotaChecker = new StorageQuotaChecker($registry, $normalizer, $cacheManager);
        $quotaScopeMethod = new ReflectionMethod($quotaChecker, 'resolvePhysicalLockScope');
        self::assertSame(
            $quotaScopeMethod->invoke($quotaChecker, $sftpProfile, $volA),
            $quotaScopeMethod->invoke($quotaChecker, $sftpProfile, $volB),
        );

        $trashManager = new TrashManager($registry, $normalizer, new EventDispatcher());
        $trashScopeMethod = new ReflectionMethod($trashManager, 'resolveTrashLockScope');
        self::assertSame(
            $trashScopeMethod->invoke($trashManager, $sftpProfile, $volA),
            $trashScopeMethod->invoke($trashManager, $sftpProfile, $volB),
        );

        $cacheListener = new CacheInvalidationListener($cacheManager, $normalizer, $cfg);
        $overlapMethod = new ReflectionMethod($cacheListener, 'flysystemServiceVolumesOverlap');
        self::assertTrue($overlapMethod->invoke($cacheListener, $volA, $volB));

        $thumbManager = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
        $scanner = new ProfileFileScanner($cfg, $registry, $normalizer, new FileSecurityGuard());
        $optCmd = new OptimizeImagesCommand($registry, new ImageOptimizer(), $thumbManager, $cacheManager, $scanner);
        $optOverlapMethod = new ReflectionMethod($optCmd, 'volumesOverlap');
        self::assertTrue($optOverlapMethod->invoke($optCmd, $volA, $volB));

        // 4. DoctrineDbalMetadataStorage throws RuntimeException on unencodable payload and never poisons cache
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbalStorage = new DoctrineDbalMetadataStorage($conn, 'default', 'liveux_fm_metadata_s30', true);
        $badMeta = new FolderMetadata(alt: "\xB1\x31");
        try {
            $dbalStorage->save('local::bad.jpg', $badMeta);
            self::fail('Expected RuntimeException on invalid UTF-8 payload in save().');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('encode metadata JSON', $e->getMessage());
        }
        try {
            $dbalStorage->saveMany(['local::bad2.jpg' => $badMeta]);
            self::fail('Expected RuntimeException on invalid UTF-8 payload in saveMany().');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('encode metadata JSON', $e->getMessage());
        }
        self::assertTrue($dbalStorage->get('local::bad2.jpg')->isEmpty(), 'Failed saveMany() must not poison in-memory cache');

        // 5. ThumbnailManager::collectCacheStats ignores unmanaged files in cache_dir
        $cacheDir = $this->tempDir . DIRECTORY_SEPARATOR . 'thumb_stats_s30';
        mkdir($cacheDir . '/ab', 0775, true);
        file_put_contents($cacheDir . '/.gitignore', "*\n");
        file_put_contents($cacheDir . '/notes.txt', 'unrelated');
        file_put_contents($cacheDir . '/ab/in_flight.tmp', 'partial');
        $managedPath = $cacheDir . '/ab/' . str_repeat('a', 64) . '.webp';
        file_put_contents($managedPath, '1234567890');

        $stats = $thumbManager->collectCacheStats($cacheDir);
        self::assertSame(1, $stats['files']);
        self::assertSame(10, $stats['bytes']);

        // 6. TrashPurgeCommand::normalizePhysicalPath matches Darwin case-insensitive path folding
        $trashPurgeSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Command' . DIRECTORY_SEPARATOR . 'TrashPurgeCommand.php');
        self::assertStringContainsString("DIRECTORY_SEPARATOR === '\\\\' || PHP_OS_FAMILY === 'Darwin'", $trashPurgeSrc);
    }

    public function testSweep32DirectoryListerCachedKindFolderPresignedActiveMimeUnicodeAndCloudReservations(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 's32_lister';
        mkdir($root . '/photos/sub1', 0775, true);
        mkdir($root . '/photos/sub2', 0775, true);
        file_put_contents($root . '/photos/a.jpg', 'img1');
        file_put_contents($root . '/photos/secret.jpg', 'img2');

        $cfg = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => ['driver' => 'LocalFileSystem', 'path' => $root],
                's3' => ['driver' => 'AwsS3', 'driver_options' => ['bucket' => 's32-bucket', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local', 's3'],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'security' => ['voter_enabled' => true],
                    'ui' => ['show_folder_item_count' => true, 'folder_count_mode' => 'files'],
                    'upload_allow' => [],
                    'upload_deny' => [],
                ],
            ],
        );
        $resolver = new DynamicPathResolver();
        $registry = new VolumeRegistry($cfg, new FlysystemStorageFactory($resolver), $resolver);
        $normalizer = new PathNormalizer();
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $profile = $cfg->getProfile('default');
        $localVol = $cfg->getVolume('local');
        $s3Vol = $cfg->getVolume('s3');

        // 1. DirectoryLister::resolveVoterFilteredDirectFileCount ignores 'kind' => 'folder' entries in cached listings
        $denySecretAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $denySecretAuth->method('isGranted')->willReturnCallback(
            static fn (string $attr, mixed $subj): bool => !($subj instanceof FileManagerSubject && str_contains($subj->path, 'secret')),
        );
        $lister = new DirectoryLister($registry, $normalizer, $cacheManager, new NullMetadataStorage(), new FileSecurityGuard(), $denySecretAuth, true);
        $dirCanonical = $normalizer->buildCanonicalKey($localVol, 'photos', $profile->basePath);
        $cacheManager->remember($profile, $dirCanonical, static fn (): array => [
            ['kind' => 'folder', 'path' => 'photos/sub1', 'name' => 'sub1'],
            ['kind' => 'folder', 'path' => 'photos/sub2', 'name' => 'sub2'],
            ['kind' => 'file', 'path' => 'photos/a.jpg', 'name' => 'a.jpg'],
            ['kind' => 'file', 'path' => 'photos/secret.jpg', 'name' => 'secret.jpg'],
        ], $localVol->cacheTtl);
        $resolveCount = new ReflectionMethod($lister, 'resolveVoterFilteredDirectFileCount');
        $count = $resolveCount->invoke($lister, $profile, $localVol, 'photos', 2, null, $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($localVol, '', $profile->basePath)));
        self::assertSame(1, $count, 'Warm-cache fallback must ignore kind=folder entries and count only visible files');

        // 2. PresignedUploadService::assertUploadedObjectMimeMatches blocks full BLOCKED_ACTIVE_MIMES on fallback path
        $presigned = new PresignedUploadService($registry, new FlysystemStorageFactory($resolver), $normalizer, new FilenameNormalizer(), new EventDispatcher());
        $mimeMethod = new ReflectionMethod($presigned, 'assertUploadedObjectMimeMatches');
        $stubFs = $this->createStub(FilesystemOperator::class);
        try {
            $mimeMethod->invoke($presigned, $profile, $stubFs, 'payload.dat', 'application/x-httpd-php', 'application/octet-stream', time(), null, false, false);
            self::fail('Expected UploadValidationException for application/x-httpd-php on fallback path.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_mime_denied', $e->getTranslationKey());
        }

        // 3. PresignedUploadService::buildSuffixedFilename uses UnicodeHelper::truncateStemBytes (never splits combining marks)
        $buildSuffix = new ReflectionMethod($presigned, 'buildSuffixedFilename');
        $longStem = str_repeat("e\u{0301}", 100); // 300 bytes of e + combining acute
        $suffixed = (string) $buildSuffix->invoke($presigned, $longStem, 'txt', '1');
        self::assertLessThanOrEqual(255, strlen($suffixed));
        self::assertTrue(mb_check_encoding($suffixed, 'UTF-8'));

        // 4. FileOperationsService::isCloudPathReserved & TrashManager::resolveUniqueRestorePath honor CloudPathReservationStore
        $dirKey = $normalizer->buildCanonicalKey($s3Vol, 'docs', $profile->basePath);
        CloudPathReservationStore::withLockedReservations($dirKey, static function (array &$reserved, int $now): void {
            $reserved['docs/report.pdf'] = $now + 120;
        });
        try {
            $trashManager = new TrashManager($registry, $normalizer, new EventDispatcher());
            $ops = new FileOperationsService($registry, $normalizer, new FilenameNormalizer(), $trashManager, new NullMetadataStorage(), new EventDispatcher());
            $isReservedMethod = new ReflectionMethod($ops, 'isCloudPathReserved');
            self::assertTrue($isReservedMethod->invoke($ops, $profile, $s3Vol, 'docs/report.pdf'));
            self::assertFalse($isReservedMethod->invoke($ops, $profile, $s3Vol, 'docs/other.pdf'));

            $emptyCloudFs = $this->createStub(FilesystemOperator::class);
            $emptyCloudFs->method('fileExists')->willReturn(false);
            $emptyCloudFs->method('directoryExists')->willReturn(false);
            $emptyCloudFs->method('listContents')->willReturn(new DirectoryListing([]));
            $resolveRestore = new ReflectionMethod($trashManager, 'resolveUniqueRestorePath');
            $restoredTarget = (string) $resolveRestore->invoke($trashManager, $emptyCloudFs, 'docs/report.pdf', $profile, false, false, $s3Vol);
            self::assertNotSame('docs/report.pdf', $restoredTarget, 'Cloud trash restore must avoid in-flight reserved upload paths');
            self::assertStringContainsString('_restored_', $restoredTarget);
        } finally {
            CloudPathReservationStore::release($dirKey, 'docs/report.pdf');
        }

        // 5. ZipArchiveService::extractArchive passes null (volume-wide) collision scope to withQuotaLock
        $zipSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'ZipArchiveService.php');
        self::assertStringContainsString('withQuotaLock($profile, $volume->name, $extractUnderLock, true, null, $volume)', $zipSrc);
    }

    public function testCacheableVoterDetectionRoleMemoizationAndScopedDirectoryCounts(): void
    {
        // 1. DetectExternalVotersPass excludes unrelated CacheableVoterInterface voters while staying fail-closed
        $unrelatedTypeVoter = new class extends Voter {
            public function supportsType(string $subjectType): bool
            {
                return $subjectType === 'App\\Entity\\Order';
            }

            protected function supports(string $attribute, mixed $subject): bool
            {
                return false;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };

        $unrelatedAttrVoter = new class extends Voter {
            public function supportsAttribute(string $attribute): bool
            {
                return $attribute === 'ORDER_EDIT';
            }

            protected function supports(string $attribute, mixed $subject): bool
            {
                return false;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };

        $defaultPropVoter = new class extends Voter {
            private bool $enabled = false;

            public function supportsType(string $subjectType): bool
            {
                return $this->enabled && $subjectType === FileManagerSubject::class;
            }

            protected function supports(string $attribute, mixed $subject): bool
            {
                return false;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };

        $customFmVoter = new class extends Voter {
            public function supportsType(string $subjectType): bool
            {
                return $subjectType === FileManagerSubject::class;
            }

            public function supportsAttribute(string $attribute): bool
            {
                return $attribute === FileManagerPermissions::VIEW;
            }

            protected function supports(string $attribute, mixed $subject): bool
            {
                return $subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::VIEW;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return true;
            }
        };

        $runPass = static function (string $voterClass): bool {
            $container = new ContainerBuilder();
            $container->setDefinition(DirectoryLister::class, new Definition(DirectoryLister::class));
            $container->setDefinition(FileManagerAuthorizer::class, new Definition(FileManagerAuthorizer::class));
            $container->setDefinition('app.test_voter', (new Definition($voterClass))->addTag('security.voter'));
            (new DetectExternalVotersPass())->process($container);

            return (bool) $container->getDefinition(DirectoryLister::class)->getArgument('hasExternalVoters');
        };

        self::assertFalse($runPass($unrelatedTypeVoter::class), 'Unrelated supportsType() voter must not trigger external voter mode');
        self::assertFalse($runPass($unrelatedAttrVoter::class), 'Unrelated supportsAttribute() voter must not trigger external voter mode');
        self::assertTrue($runPass($defaultPropVoter::class), 'Voter with default-valued property must fail closed');
        self::assertTrue($runPass($customFmVoter::class), 'Custom FileManagerSubject voter must trigger external voter mode');

        // 2. FileManagerVoter memoizes role checks per token and clears on reset()
        $decideCalls = 0;
        $adm = new class($decideCalls) implements AccessDecisionManagerInterface {
            public function __construct(private int &$calls)
            {
            }

            public function decide(TokenInterface $token, array $attributes, mixed $object = null, ?AccessDecision $accessDecision = null): bool
            {
                ++$this->calls;

                return in_array('ROLE_ADMIN', $token->getRoleNames(), true);
            }
        };

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local_vol' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => sys_get_temp_dir(),
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local_vol'],
                    'permissions' => ['view' => 'ROLE_ADMIN'],
                    'security' => ['voter_enabled' => true],
                    'ui' => ['show_folder_item_count' => true, 'folder_count_mode' => 'recursive_files'],
                ],
            ],
        );
        $profile = $provider->getProfile('default');
        $token = new UsernamePasswordToken(new InMemoryUser('admin', 'x', ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']);
        $voter = new FileManagerVoter($adm);

        self::assertSame(Voter::ACCESS_GRANTED, $voter->vote($token, new FileManagerSubject($profile, 'a/1.jpg', 'local_vol'), [FileManagerPermissions::VIEW]));
        self::assertSame(Voter::ACCESS_GRANTED, $voter->vote($token, new FileManagerSubject($profile, 'a/2.jpg', 'local_vol'), [FileManagerPermissions::VIEW]));
        self::assertSame(Voter::ACCESS_GRANTED, $voter->vote($token, new FileManagerSubject($profile, 'b/3.jpg', 'local_vol'), [FileManagerPermissions::VIEW]));
        self::assertSame(1, $decideCalls, 'FileManagerVoter must memoize identical (token, role) decisions');

        $voter->reset();
        self::assertSame(Voter::ACCESS_GRANTED, $voter->vote($token, new FileManagerSubject($profile, 'a/1.jpg', 'local_vol'), [FileManagerPermissions::VIEW]));
        self::assertSame(2, $decideCalls, 'FileManagerVoter::reset() must clear memoized role decisions');

        // 3. DirectoryLister::list() scopes folder counting to the current subdirectory slice when external voters are active
        $tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_scoped_counts_' . bin2hex(random_bytes(4));
        mkdir($tmpRoot . '/alpha/sub', 0755, true);
        mkdir($tmpRoot . '/beta/deep', 0755, true);
        file_put_contents($tmpRoot . '/alpha/sub/a1.txt', 'a1');
        file_put_contents($tmpRoot . '/beta/deep/b1.txt', 'b1');
        file_put_contents($tmpRoot . '/beta/deep/b2.txt', 'b2');

        try {
            $localProvider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    'local_vol' => [
                        'label' => 'Local',
                        'driver' => 'LocalFileSystem',
                        'path' => $tmpRoot,
                    ],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['local_vol'],
                        'permissions' => ['view' => true],
                        'security' => ['voter_enabled' => true],
                        'ui' => ['show_folder_item_count' => true, 'folder_count_mode' => 'recursive_files'],
                    ],
                ],
            );
            $localProfile = $localProvider->getProfile('default');
            $checkedPaths = [];
            $trackingChecker = new class($checkedPaths) implements AuthorizationCheckerInterface {
                /** @param list<string> $checkedPaths */
                public function __construct(private array &$checkedPaths)
                {
                }

                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject) {
                        $this->checkedPaths[] = $subject->path;
                    }

                    return true;
                }
            };

            $lister = new DirectoryLister(
                volumeRegistry: new VolumeRegistry($localProvider, new FlysystemStorageFactory(new DynamicPathResolver())),
                pathNormalizer: new PathNormalizer(),
                cacheManager: new DirectoryCacheManager(new ArrayAdapter()),
                metadataStorage: new NullMetadataStorage(),
                fileSecurityGuard: new FileSecurityGuard(),
                authChecker: $trackingChecker,
                hasExternalVoters: true,
                authorizer: new FileManagerAuthorizer($trackingChecker, true),
            );

            $listing = $lister->list($localProfile, 'local_vol', 'alpha');
            self::assertCount(1, $listing->items);
            self::assertSame('alpha/sub', $listing->items[0]->path);
            self::assertSame(1, $listing->items[0]->itemCount);
            foreach ($checkedPaths as $checked) {
                self::assertFalse(str_starts_with($checked, 'beta'), sprintf('Scoped directory listing must not invoke voters on sibling subtree "%s".', $checked));
            }
        } finally {
            $this->removeDirectory($tmpRoot);
        }
    }

    public function testSweep33FileSecurityGuardCompiledExcludesAsciiFastPathAndLazyTwigExtension(): void
    {
        $guard = new FileSecurityGuard();
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local_vol' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => sys_get_temp_dir(),
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local_vol'],
                    'ignore_dot_files' => true,
                    'exclude_patterns' => ['/^_thumbs$/i', '/^\.DS_Store$/i', '/^secret-[0-9]+$/i'],
                ],
                'invalid_regex' => [
                    'volumes' => ['local_vol'],
                    'exclude_patterns' => ['/[unclosed/'],
                ],
            ],
        );

        $profile = $provider->getProfile('default');
        $invalidProfile = $provider->getProfile('invalid_regex');

        // 1. Compiled exact-literal excludes + non-ASCII ancestor with ASCII leaf
        self::assertFalse($guard->isChildSegmentIgnored('ürünler/kalem.jpg', 'kalem.jpg', $profile));
        self::assertTrue($guard->isChildSegmentIgnored('ürünler/_thumbs', '_thumbs', $profile));
        self::assertTrue($guard->isChildSegmentIgnored('ürünler/_THUMBS', '_THUMBS', $profile));
        self::assertTrue($guard->isChildSegmentIgnored('ürünler/.DS_Store', '.DS_Store', $profile));
        self::assertTrue($guard->isChildSegmentIgnored('ürünler/secret-42', 'secret-42', $profile));
        self::assertFalse($guard->isChildSegmentIgnored('ürünler/secret-abc', 'secret-abc', $profile));
        self::assertTrue($guard->isChildSegmentIgnored('.trash', '.trash', $profile));
        self::assertTrue($guard->isChildSegmentIgnored('docs/any.jpg', 'any.jpg', $invalidProfile), 'Invalid exclude regex must fail closed');

        // 2. Printable-ASCII fast path in assertSafeFilename()
        $guard->assertSafeFilename('product-123_v2.webp');
        $guard->assertSafeFilename('valid name.jpg');
        foreach (['shell.php', 'a.php.jpg', 'CON.txt', 'trailing.', 'trailing ', ' leading.txt', ' .hidden', '.htaccess', 'bad.ext!'] as $badName) {
            try {
                $guard->assertSafeFilename($badName);
                self::fail(sprintf('Expected UploadValidationException for "%s".', $badName));
            } catch (UploadValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // 2b. StorageQuotaChecker prunes hidden sibling directories under a hidden nested trash ancestor
        $quotaRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_sw34_quota_' . bin2hex(random_bytes(4));
        mkdir($quotaRoot . '/.system/trash/entry1', 0755, true);
        mkdir($quotaRoot . '/.system/logs', 0755, true);
        file_put_contents($quotaRoot . '/.system/trash/entry1/trashed.bin', str_repeat('a', 100));
        file_put_contents($quotaRoot . '/.system/logs/ignored.bin', str_repeat('b', 2000));
        file_put_contents($quotaRoot . '/visible.bin', str_repeat('c', 50));
        try {
            $qProvider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    'q_vol' => [
                        'label' => 'Local',
                        'driver' => 'LocalFileSystem',
                        'path' => $quotaRoot,
                    ],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['q_vol'],
                        'ignore_dot_files' => true,
                        'trash' => ['enabled' => true, 'directory' => '.system/trash'],
                    ],
                ],
            );
            $qProfile = $qProvider->getProfile('default');
            $qRegistry = new VolumeRegistry($qProvider, new FlysystemStorageFactory(new DynamicPathResolver()));
            $quotaChecker = new StorageQuotaChecker($qRegistry, new PathNormalizer(), new DirectoryCacheManager(new ArrayAdapter()));
            // Visible (50 B) + Trash (100 B) = 150 B; hidden sibling `.system/logs/ignored.bin` (2000 B) MUST be excluded
            self::assertSame(150, $quotaChecker->getUsedBytes($qProfile, 'q_vol'));
        } finally {
            $this->removeDirectory($quotaRoot);
        }

        // 3. FileManagerTwigExtension accepts null PathNormalizer without instantiating runtime
        $ext = new FileManagerTwigExtension(null, null, null, null, null, null);
        self::assertNotEmpty($ext->getFunctions());

        // 4. FlysystemStorageFactory::batchReadS3Objects() filters empty paths & bails on < 2 unique paths
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $s3Vol = new VolumeConfig(
            name: 's3_vol',
            label: 'S3',
            group: 'cloud',
            driver: 'AwsS3',
            driverOptions: ['bucket' => 'unit-bucket', 'region' => 'us-east-1'],
        );
        self::assertSame([], $factory->batchReadS3Objects($s3Vol, ['', '/', 'only-one.txt', 'only-one.txt']));
    }

    public function testSweep36SvgPrologPaddingUnicodeFailClosedAndScopedFilesModeZeroIo(): void
    {
        // 1. SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype() blocks 4 KB whitespace-padded XML declarations (UTF-7 bypass)
        $paddedUtf7 = '<?xml version="1.0"' . str_repeat(' ', 4200) . 'encoding="UTF-7"?>+ADw-svg+AD4-+ADw-/svg+AD4-';
        self::assertTrue(SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype($paddedUtf7));

        // 2. UnicodeHelper::hasForbiddenControls() & hasEdgeInvisibleOrTrailingDot() fail closed on invalid UTF-8
        self::assertTrue(UnicodeHelper::hasForbiddenControls("http://example.com/\r\n\xFF"));
        self::assertTrue(UnicodeHelper::hasEdgeInvisibleOrTrailingDot("foo.\xFF"));
        self::assertTrue(UnicodeHelper::hasEdgeInvisibleOrTrailingDot(" foo\xFF"));

        // 3. DirectoryLister scoped `files` & `items` modes with external voters perform 0 live FS scans on warm cache
        $listCalls = 0;
        $countingFs = new class($listCalls) implements FilesystemOperator {
            public function __construct(private int &$calls)
            {
            }

            public function fileExists(string $location): bool
            {
                return false;
            }

            public function directoryExists(string $location): bool
            {
                return true;
            }

            public function has(string $location): bool
            {
                return true;
            }

            public function read(string $location): string
            {
                return '';
            }

            public function readStream(string $location)
            {
                throw new RuntimeException('unused');
            }

            public function listContents(string $location, bool $deep = false): DirectoryListing
            {
                ++$this->calls;
                if ($location === '' && $deep) {
                    return new DirectoryListing([
                        new \League\Flysystem\DirectoryAttributes('alpha'),
                        new \League\Flysystem\DirectoryAttributes('alpha/sub'),
                        new \League\Flysystem\DirectoryAttributes('alpha/sub/leaf'),
                        new FileAttributes('alpha/sub/a1.txt', 10),
                        new FileAttributes('alpha/sub/leaf/a2.txt', 10),
                        new \League\Flysystem\DirectoryAttributes('beta'),
                    ]);
                }
                if ($location === 'alpha' && !$deep) {
                    return new DirectoryListing([
                        new \League\Flysystem\DirectoryAttributes('alpha/sub'),
                    ]);
                }

                return new DirectoryListing([]);
            }

            public function lastModified(string $path): int
            {
                return 0;
            }

            public function fileSize(string $path): int
            {
                return 0;
            }

            public function mimeType(string $path): string
            {
                return 'text/plain';
            }

            public function visibility(string $path): string
            {
                return 'public';
            }

            public function write(string $location, string $contents, array $config = []): void
            {
            }

            public function writeStream(string $location, $contents, array $config = []): void
            {
            }

            public function setVisibility(string $path, string $visibility): void
            {
            }

            public function delete(string $location): void
            {
            }

            public function deleteDirectory(string $location): void
            {
            }

            public function createDirectory(string $location, array $config = []): void
            {
            }

            public function move(string $source, string $destination, array $config = []): void
            {
            }

            public function copy(string $source, string $destination, array $config = []): void
            {
            }

            public function publicUrl(string $path, array $config = []): string
            {
                return '';
            }

            public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
            {
                return '';
            }

            public function checksum(string $path, array $config = []): string
            {
                return '';
            }
        };

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'bucket' => 'sw36-bucket',
                    'region' => 'us-east-1',
                ],
            ],
            profiles: [
                'files_mode' => [
                    'volumes' => ['s3_vol'],
                    'permissions' => ['view' => true],
                    'security' => ['voter_enabled' => true],
                    'ui' => ['show_folder_item_count' => true, 'folder_count_mode' => 'files'],
                ],
                'items_mode' => [
                    'volumes' => ['s3_vol'],
                    'permissions' => ['view' => true],
                    'security' => ['voter_enabled' => true],
                    'ui' => ['show_folder_item_count' => true, 'folder_count_mode' => 'items'],
                ],
            ],
        );

        $storageFactory = new class($countingFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };
        $allowAllChecker = new class implements AuthorizationCheckerInterface {
            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                return true;
            }
        };
        $cachePool = new ArrayAdapter();
        $lister = new DirectoryLister(
            volumeRegistry: new VolumeRegistry($provider, $storageFactory),
            pathNormalizer: new PathNormalizer(),
            cacheManager: new DirectoryCacheManager($cachePool),
            metadataStorage: new NullMetadataStorage(),
            fileSecurityGuard: new FileSecurityGuard(),
            authChecker: $allowAllChecker,
            hasExternalVoters: true,
            authorizer: new FileManagerAuthorizer($allowAllChecker, true),
        );

        $filesProfile = $provider->getProfile('files_mode');
        $itemsProfile = $provider->getProfile('items_mode');

        // Warm caches once
        $lister->list($filesProfile, 's3_vol', 'alpha');
        $lister->reset();
        $listCalls = 0;

        // Warm-cache `files` mode must NOT trigger live countDeepSubtreeVoterAware() listContents calls
        $warmFiles = $lister->list($filesProfile, 's3_vol', 'alpha');
        self::assertSame(0, $listCalls, 'Warm-cache scoped files mode must perform 0 live listContents calls');
        self::assertSame(1, $warmFiles->items[0]->itemCount);

        // Warm-cache `items` mode must also perform 0 live listContents calls (1 direct file + 1 direct child folder = 2)
        $lister->list($itemsProfile, 's3_vol', 'alpha');
        $lister->reset();
        $listCalls = 0;
        $warmItems = $lister->list($itemsProfile, 's3_vol', 'alpha');
        self::assertSame(0, $listCalls, 'Warm-cache scoped items mode must perform 0 live listContents calls');
        self::assertSame(2, $warmItems->items[0]->itemCount);
    }

    public function testSweep37SvgBoundaryPaddingPickerUtf8FailClosedAndCacheInvalidation(): void
    {
        // 1. FileSecurityGuard::looksLikeSvgDocument() detects 262 KB boundary-split prolog & 60-char namespace prefix
        $tmpSplit = tempnam(sys_get_temp_dir(), 'liveux_sw37_svg1_');
        $tmpNs = tempnam(sys_get_temp_dir(), 'liveux_sw37_svg2_');
        self::assertIsString($tmpSplit);
        self::assertIsString($tmpNs);
        try {
            file_put_contents($tmpSplit, str_repeat(' ', 262_143) . '<!--x--><svg xmlns="http://www.w3.org/2000/svg"></svg>');
            self::assertTrue(FileSecurityGuard::looksLikeSvgDocument($tmpSplit), '262 KB boundary-split SVG prolog must fail closed');

            $ns = str_repeat('a', 60);
            file_put_contents($tmpNs, sprintf('<%s:svg xmlns:%s="http://www.w3.org/2000/svg"></%s:svg>', $ns, $ns, $ns));
            self::assertTrue(FileSecurityGuard::looksLikeSvgDocument($tmpNs), '60-char XML namespace prefix SVG must be detected');

            // Sweep 38: DTD internal subset comments/PIs containing ]> must not terminate DOCTYPE early
            file_put_contents($tmpNs, '<!DOCTYPE x [<!-- ]> -->]><svg xmlns="http://www.w3.org/2000/svg"></svg>');
            self::assertTrue(FileSecurityGuard::looksLikeSvgDocument($tmpNs), 'DTD internal subset comment with ]> must not bypass SVG detection');
            file_put_contents($tmpNs, '<!DOCTYPE x [<?pi ]> ?>]><svg xmlns="http://www.w3.org/2000/svg"></svg>');
            self::assertTrue(FileSecurityGuard::looksLikeSvgDocument($tmpNs), 'DTD internal subset PI with ]> must not bypass SVG detection');
        } finally {
            @unlink($tmpSplit);
            @unlink($tmpNs);
        }

        // 2. SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype() blocks 4 KB leading whitespace & post-xml-decl whitespace before UTF-7
        self::assertTrue(SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype(str_repeat(' ', 4096) . '+ADw-svg+AD4-'));
        self::assertTrue(SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype('<?xml version="1.0" encoding="UTF-8"?>' . str_repeat(' ', 4096) . '+ADw-svg+AD4-'));

        // 3. FileManagerPickerType::areUrlPathSegmentsSafe() fails closed on invalid UTF-8
        $pickerType = new FileManagerPickerType();
        $checkSegs = new ReflectionMethod($pickerType, 'areUrlPathSegmentsSafe');
        self::assertFalse($checkSegs->invoke($pickerType, "foo\xFF\xEF\xBC\x8Fbar/image.jpg"));

        // 4. CacheInvalidationListener treats upload_subfolder FileUploadedEvent as folder-touching
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local_vol' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => sys_get_temp_dir(),
                ],
            ],
            profiles: [
                'sub_profile' => [
                    'volumes' => ['local_vol'],
                    'upload_subfolder' => '{Y}/{m}',
                    'ui' => ['show_folder_item_count' => false],
                ],
                'plain' => [
                    'volumes' => ['local_vol'],
                    'ui' => ['show_folder_item_count' => false],
                ],
            ],
        );
        $subProfile = $provider->getProfile('sub_profile');
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $vol = $registry->getVolumeForProfile($subProfile, 'local_vol');
        $listener = new CacheInvalidationListener(
            new DirectoryCacheManager(new ArrayAdapter()),
            new PathNormalizer(),
        );
        $touchesFolder = new ReflectionMethod($listener, 'eventTouchesFolder');
        self::assertTrue($touchesFolder->invoke($listener, new FileUploadedEvent($subProfile, $vol, '2026/12/a.jpg', 'local_vol::2026/12/a.jpg', 10, 'image/jpeg')));
        $plainProfile = $provider->getProfile('plain');
        self::assertTrue($touchesFolder->invoke($listener, new FileUploadedEvent($plainProfile, $vol, 'new-dir/a.jpg', 'local_vol::new-dir/a.jpg', 10, 'image/jpeg', false, null, true)));
        self::assertTrue($touchesFolder->invoke($listener, new TrashRestoredEvent($plainProfile, $vol, 'recreated/a.jpg', 'local_vol::recreated/a.jpg', 't1', false)));
    }

    public function testSweep41SecurityAndPerformanceRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep41_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        $fs = new Filesystem(new LocalFilesystemAdapter($workDir));
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $workDir],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1'],
                ],
                'local_vol' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $workDir,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3_vol', 'local_vol'],
                    'upload_allow' => ['image/jpeg', 'image/png', 'video/mp4'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'trash' => ['directory' => 'system/trash'],
                    'exclude_patterns' => ['/^secret$/i', '/bad/i'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
            ],
        );

        $mockFactory = new class($fs) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $mockFactory);
        $guard = new FileSecurityGuard();
        $normalizer = new PathNormalizer();
        $profile = $provider->getProfile('default');

        $presigned = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            securityGuard: $guard,
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'sweep41-secret',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://example.invalid/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
        );

        // 1. PresignedUploadService::complete() sniffs uploaded object bytes and rejects spoofed SVG/PHP + rolls back
        $svgPayload = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $initSvg = $presigned->initiate($profile, '', 'spoofed.jpg', strlen($svgPayload), 'image/jpeg', 's3_vol');
        $fs->write($initSvg['path'], $svgPayload);
        try {
            $presigned->complete($profile, $initSvg['completionToken'], 's3_vol');
            self::fail('Expected spoofed SVG uploaded as .jpg to be rejected at complete().');
        } catch (UploadValidationException) {
            self::assertFalse($fs->fileExists($initSvg['path']));
        }

        $phpPayload = '<?php echo 1;';
        $initPhp = $presigned->initiate($profile, '', 'shell_disguised.jpg', strlen($phpPayload), 'image/jpeg', 's3_vol');
        $fs->write($initPhp['path'], $phpPayload);
        try {
            $presigned->complete($profile, $initPhp['completionToken'], 's3_vol');
            self::fail('Expected spoofed PHP uploaded as .jpg to be rejected at complete().');
        } catch (UploadValidationException) {
            self::assertFalse($fs->fileExists($initPhp['path']));
        }

        // 2. Multipart completion claims bind expected part count and reject duplicate or incomplete parts
        $buildClaims = new ReflectionMethod(PresignedUploadService::class, 'buildCompletionClaims');
        $signToken = new ReflectionMethod(PresignedUploadService::class, 'signCompletionToken');
        $volume = $registry->getVolumeForProfile($profile, 's3_vol');
        $userId = (new DynamicPathResolver())->getCurrentUserId();

        $dupClaims = $buildClaims->invoke($presigned, 'multipart', 'up-1', $profile, $volume, $userId, 'clip.mp4', 1000, 'video/mp4', time() + 300, false, 2);
        /** @var string $dupToken */
        $dupToken = $signToken->invoke($presigned, $dupClaims);
        try {
            $presigned->complete($profile, $dupToken, 's3_vol', [
                ['partNumber' => 1, 'etag' => 'aa'],
                ['partNumber' => 1, 'etag' => 'bb'],
            ]);
            self::fail('Expected duplicate multipart partNumber to be rejected.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_failed', $e->getTranslationKey());
        }

        $shortClaims = $buildClaims->invoke($presigned, 'multipart', 'up-2', $profile, $volume, $userId, 'clip2.mp4', 1000, 'video/mp4', time() + 300, false, 2);
        /** @var string $shortToken */
        $shortToken = $signToken->invoke($presigned, $shortClaims);
        try {
            $presigned->complete($profile, $shortToken, 's3_vol', [
                ['partNumber' => 1, 'etag' => 'aa'],
            ]);
            self::fail('Expected incomplete multipart part count to be rejected.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_failed', $e->getTranslationKey());
        }

        // 3. Unicode XML namespace SVG detection + octet-stream SVG canonicalization
        self::assertTrue(FileSecurityGuard::looksLikeSvgBuffer('<ü:svg xmlns:ü="http://www.w3.org/2000/svg"></ü:svg>'));
        self::assertFalse(FileSecurityGuard::looksLikeSvgBuffer("\xFF\xFE\x00\x01binary-payload"));

        $tmpBinSvg = $workDir . DIRECTORY_SEPARATOR . 'ctrl.bin';
        file_put_contents($tmpBinSvg, "<svg xmlns=\"http://www.w3.org/2000/svg\"><desc>\x01\x02</desc></svg>");
        $uploadManager = new UploadManager(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            svgSanitizer: new SvgSanitizer(),
            fileSecurityGuard: $guard,
            authorizer: new FileManagerAuthorizer(null),
        );
        $canonicalize = new ReflectionMethod(UploadManager::class, 'canonicalizeSvgMime');
        self::assertSame('image/svg+xml', $canonicalize->invoke($uploadManager, $tmpBinSvg, 'bin', 'application/octet-stream'));

        // 4. Blocked folder names cannot be passed as implicit target directories
        foreach (['web.config', 'uploads/.git/hooks', '.htaccess'] as $badDir) {
            $rejected = false;
            try {
                $guard->assertSafeDirectoryPath($badDir, $profile);
            } catch (UploadValidationException|InvalidPathException) {
                $rejected = true;
            }
            self::assertTrue($rejected, sprintf('Expected assertSafeDirectoryPath() to reject "%s".', $badDir));
        }
        try {
            $presigned->initiate($profile, 'web.config', 'photo.jpg', 128, 'image/jpeg', 's3_vol');
            self::fail('Expected PresignedUploadService::initiate() to reject target directory web.config.');
        } catch (UploadValidationException) {
            $this->addToAssertionCount(1);
        }

        // 5. ThumbnailController fallback rejects HTML even with .jpg filename using local magic-byte sniffing
        $fakeHtmlImg = $workDir . DIRECTORY_SEPARATOR . 'fake.jpg';
        file_put_contents($fakeHtmlImg, '<!DOCTYPE html><html><script>alert(1)</script></html>');
        $thumbCtrl = new ThumbnailController($provider, $registry, $normalizer, new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()));
        $fallbackMethod = new ReflectionMethod(ThumbnailController::class, 'serveValidatedOriginalFileFallback');
        try {
            $fallbackMethod->invoke($thumbCtrl, Request::create('/_liveux-file-manager/thumb'), $profile, 'local_vol', 'fake.jpg', $fakeHtmlImg, 'en', false, 0, false, true);
            self::fail('Expected HTML file in fallback to be rejected with NotFoundHttpException.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }

        // 6. UnicodeHelper precomposed fast path & FolderMetadata::empty() & FileSecurityGuard helpers
        self::assertTrue(UnicodeHelper::isSafePrecomposedUtf8('Ürünler-2026_Çanta/Файл'));
        self::assertFalse(UnicodeHelper::isSafePrecomposedUtf8("cafe\u{0301}"));
        self::assertFalse(UnicodeHelper::isSafePrecomposedUtf8("file\u{FF0E}php"));
        self::assertFalse(UnicodeHelper::isSafePrecomposedUtf8("a\u{200B}b"));
        self::assertFalse(UnicodeHelper::isSafePrecomposedUtf8("a\u{202E}b"));
        self::assertSame(FolderMetadata::empty(), FolderMetadata::empty());
        self::assertTrue(FileSecurityGuard::isBlockedExtension('php'));
        self::assertFalse(FileSecurityGuard::isBlockedExtension('jpg'));

        // 7. isChildSegmentIgnoredWithVerifiedParent respects nested trash depth & exclude rules
        self::assertTrue($guard->isChildSegmentIgnoredWithVerifiedParent('system/trash', 'system', 'trash', $profile));
        self::assertFalse($guard->isChildSegmentIgnoredWithVerifiedParent('uploads/2026/trash', 'uploads/2026', 'trash', $profile));
        self::assertTrue($guard->isChildSegmentIgnoredWithVerifiedParent('uploads/2026/secret', 'uploads/2026', 'secret', $profile));
        self::assertTrue($guard->isChildSegmentIgnoredWithVerifiedParent('uploads/2026/Ürünler_bad', 'uploads/2026', 'Ürünler_bad', $profile));
        self::assertTrue($guard->isChildSegmentIgnoredWithVerifiedParent('uploads/2026/.hidden', 'uploads/2026', '.hidden', $profile));
        self::assertFalse($guard->isChildSegmentIgnoredWithVerifiedParent('uploads/2026/Çanta', 'uploads/2026', 'Çanta', $profile));

        // 8. AutoInjectDialogHostSubscriber single-pass prefix container guard accuracy
        $sub = new AutoInjectDialogHostSubscriber();
        $prefixSafe = new ReflectionMethod(AutoInjectDialogHostSubscriber::class, 'isPrefixSafeFromIgnoredContainers');
        self::assertTrue($prefixSafe->invoke($sub, '<div><!-- ok --><script>var a=1;</script><template><span>x</span></template>'));
        self::assertFalse($prefixSafe->invoke($sub, '<div><!-- unclosed '));
        self::assertFalse($prefixSafe->invoke($sub, '<div><![CDATA[ unclosed '));
        self::assertFalse($prefixSafe->invoke($sub, '<div><script>const x = 1; '));
        self::assertFalse($prefixSafe->invoke($sub, '<div><template><span>unclosed'));
        self::assertFalse($prefixSafe->invoke($sub, '<div title="a<b" '));
    }

    public function testSweep42SecurityReliabilityAndMetadataRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep42_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        $fs = new Filesystem(new LocalFilesystemAdapter($workDir));
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $workDir],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1'],
                ],
                'local_vol' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $workDir,
                ],
            ],
            profiles: [
                'docx_allow' => [
                    'volumes' => ['s3_vol'],
                    'upload_allow' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
                    'upload_deny' => [],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
                'docx_deny_zip' => [
                    'volumes' => ['s3_vol'],
                    'upload_allow' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
                    'upload_deny' => ['application/zip'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
                'video_allow' => [
                    'volumes' => ['s3_vol'],
                    'upload_allow' => ['video/mp4', 'application/mp4'],
                    'upload_deny' => [],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
                'trash_voter' => [
                    'volumes' => ['local_vol'],
                    'trash' => ['enabled' => true, 'directory' => '.trash'],
                    'security' => ['voter_enabled' => true, 'csrf_protection' => false],
                ],
            ],
        );

        $activeFs = $fs;
        $mockFactory = new class($activeFs) implements StorageFactoryInterface {
            public function __construct(public FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $mockFactory);
        $guard = new FileSecurityGuard();
        $normalizer = new PathNormalizer();
        $replayCache = new ArrayAdapter();

        $presigned = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            securityGuard: $guard,
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'sweep42-secret',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://example.invalid/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
            replayCache: $replayCache,
        );

        // 1. Valid minimal ZIP OOXML .docx container succeeds when upload_allow omits application/zip,
        //    but is still denied if application/zip is explicitly listed in upload_deny.
        $docxTmp = $workDir . DIRECTORY_SEPARATOR . 'sample.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($docxTmp, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('docProps/note.txt', 'plain zip entry first');
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->close();
        $docxBytes = (string) file_get_contents($docxTmp);

        $docxProfile = $provider->getProfile('docx_allow');
        $docxInit = $presigned->initiate($docxProfile, '', 'report.docx', strlen($docxBytes), null, 's3_vol');
        $fs->write($docxInit['path'], $docxBytes);
        $docxDone = $presigned->complete($docxProfile, $docxInit['completionToken'], 's3_vol');
        self::assertTrue($docxDone['completed']);

        $denyZipProfile = $provider->getProfile('docx_deny_zip');
        $denyZipInit = $presigned->initiate($denyZipProfile, '', 'blocked.docx', strlen($docxBytes), null, 's3_vol');
        $fs->write($denyZipInit['path'], $docxBytes);
        try {
            $presigned->complete($denyZipProfile, $denyZipInit['completionToken'], 's3_vol');
            self::fail('Expected .docx ZIP container to be denied when application/zip is in upload_deny.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_mime_denied', $e->getTranslationKey());
            self::assertFalse($fs->fileExists($denyZipInit['path']));
        }

        // 2. Arbitrary binary application/octet-stream payload disguised as .mp4 must fail upload_allow
        $binPayload = "\x00\x01\x02\x03\xFF\xFE\xFD\xFC" . str_repeat("\x11\x22", 64);
        $videoProfile = $provider->getProfile('video_allow');
        $binInit = $presigned->initiate($videoProfile, '', 'payload.mp4', strlen($binPayload), 'video/mp4', 's3_vol');
        $fs->write($binInit['path'], $binPayload);
        try {
            $presigned->complete($videoProfile, $binInit['completionToken'], 's3_vol');
            self::fail('Expected application/octet-stream bytes under video/mp4 claim to be rejected by upload_allow.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_mime_not_allowed', $e->getTranslationKey());
            self::assertFalse($fs->fileExists($binInit['path']));
        }

        // 3. Transient readStream() failure does NOT delete uploaded object and keeps completion token retryable
        $goodMp4Init = $presigned->initiate($videoProfile, '', 'retryable.mp4', strlen($docxBytes), 'video/mp4', 's3_vol');
        $glitchFs = $this->createStub(FilesystemOperator::class);
        $glitchFs->method('fileExists')->willReturn(true);
        $glitchFs->method('lastModified')->willReturn(time());
        $glitchFs->method('fileSize')->willReturn(strlen($docxBytes));
        $glitchFs->method('mimeType')->willReturn('video/mp4');
        $glitchFs->method('readStream')->willThrowException(new RuntimeException('Transient S3 read glitch.'));
        $deleteCalled = false;
        $glitchFs->method('delete')->willReturnCallback(static function () use (&$deleteCalled): void {
            $deleteCalled = true;
        });
        $mockFactory->fs = $glitchFs;
        try {
            $presigned->complete($videoProfile, $goodMp4Init['completionToken'], 's3_vol');
            self::fail('Expected RuntimeException on transient readStream glitch.');
        } catch (RuntimeException) {
            self::assertFalse($deleteCalled, 'Transient read error must NOT delete the uploaded object.');
        }

        // Switch back to real fs, upload real file, and verify completion token is still usable (not burned as replay).
        $mockFactory->fs = $fs;
        $fs->write($goodMp4Init['path'], $docxBytes);
        // Re-check retryability with a matching allow rule on docxProfile
        $retryInit = $presigned->initiate($docxProfile, '', 'retry_ok.docx', strlen($docxBytes), null, 's3_vol');
        $mockFactory->fs = $glitchFs;
        $glitchFs2 = $this->createStub(FilesystemOperator::class);
        $glitchFs2->method('fileExists')->willReturn(true);
        $glitchFs2->method('lastModified')->willReturn(time());
        $glitchFs2->method('fileSize')->willReturn(strlen($docxBytes));
        $glitchFs2->method('mimeType')->willReturn((string) $retryInit['mime']);
        $glitchFs2->method('readStream')->willThrowException(new RuntimeException('Transient S3 read glitch 2.'));
        $mockFactory->fs = $glitchFs2;
        try {
            $presigned->complete($docxProfile, $retryInit['completionToken'], 's3_vol');
            self::fail('Expected RuntimeException on transient readStream glitch.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $mockFactory->fs = $fs;
        $fs->write($retryInit['path'], $docxBytes);
        $retried = $presigned->complete($docxProfile, $retryInit['completionToken'], 's3_vol');
        self::assertTrue($retried['completed']);

        // 4. JsonFileMetadataStorage updates rawHasNonAsciiKeys on in-process writes so NFD lookups succeed immediately
        $metaPath = $workDir . DIRECTORY_SEPARATOR . 'meta.json';
        $metaStorage = new JsonFileMetadataStorage($metaPath);
        $metaStorage->save("local_vol::caf\u{00E9}.jpg", new FolderMetadata(alt: 'Test Cafe'));
        self::assertSame('Test Cafe', $metaStorage->get("local_vol::cafe\u{0301}.jpg")->alt);

        // 5. looksLikeSvgBuffer preserves Unicode namespace matching on malformed UTF-8 + case-insensitive isBlockedExtension
        self::assertTrue(FileSecurityGuard::looksLikeSvgBuffer("<ü:svg xmlns:ü=\"http://www.w3.org/2000/svg\">\xFF</ü:svg>"));
        self::assertTrue(FileSecurityGuard::isBlockedExtension('PHP'));
        self::assertTrue(FileSecurityGuard::isBlockedExtension(' php '));

        // 6. TrashManager::purgeExpired throws AccessDeniedException when requireAnyCandidate=true and every candidate fails child auth
        $fs->createDirectory('vault/sub');
        $fs->write('vault/sub/secret.txt', 'top secret');
        $allowAllChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $allowAllChecker->method('isGranted')->willReturn(true);
        $trashSetup = new TrashManager(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            eventDispatcher: new EventDispatcher(),
            fileSecurityGuard: $guard,
            authorizer: new FileManagerAuthorizer($allowAllChecker),
        );
        $trashProfile = $provider->getProfile('trash_voter');
        $trashSetup->moveToTrash($trashProfile, 'vault', 'local_vol');

        $denyNestedChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $denyNestedChecker->method('isGranted')->willReturnCallback(
            static function (string $attribute, mixed $subject): bool {
                if (!$subject instanceof FileManagerSubject) {
                    return false;
                }
                if ($attribute === FileManagerPermissions::TRASH_PURGE && $subject->path === 'vault') {
                    return true;
                }
                if ($attribute === FileManagerPermissions::VIEW && $subject->path === 'vault') {
                    return true;
                }

                return false;
            },
        );
        $trashRestricted = new TrashManager(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            eventDispatcher: new EventDispatcher(),
            fileSecurityGuard: $guard,
            authorizer: new FileManagerAuthorizer($denyNestedChecker),
        );
        try {
            $trashRestricted->purgeExpired($trashProfile, 'local_vol', 0, true, true);
            self::fail('Expected AccessDeniedException when all purge candidates are denied by child permissions.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testSweep43CloudStreamsPresignedParityAndBridgeRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep43_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        $fs = new Filesystem(new LocalFilesystemAdapter($workDir));
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $workDir],
            volumes: [
                's3_vol' => [
                    'label' => 'S3',
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1'],
                ],
            ],
            profiles: [
                'mp4_only' => [
                    'volumes' => ['s3_vol'],
                    'upload_allow' => ['video/mp4'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
                'img_star' => [
                    'volumes' => ['s3_vol'],
                    'upload_allow' => ['image/*'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
                'font_star' => [
                    'volumes' => ['s3_vol'],
                    'upload_allow' => ['font/*'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
                'json_only' => [
                    'volumes' => ['s3_vol'],
                    'upload_allow' => ['application/json'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
                'mp3_only' => [
                    'volumes' => ['s3_vol'],
                    'upload_allow' => ['audio/mpeg'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
            ],
        );

        $mockFactory = new class($fs) implements StorageFactoryInterface {
            public function __construct(public FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $mockFactory);
        $guard = new FileSecurityGuard();
        $normalizer = new PathNormalizer();

        $presigned = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            securityGuard: $guard,
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'sweep43-secret',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://example.invalid/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
            replayCache: new ArrayAdapter(),
        );

        // 1. initiate() accepts canonical IANA MIME types when Symfony MimeTypes[0] is a non-canonical alias
        $mp4Init = $presigned->initiate($provider->getProfile('mp4_only'), '', 'movie.mp4', 1024, null, 's3_vol');
        self::assertSame('video/mp4', $mp4Init['mime']);
        $icoInit = $presigned->initiate($provider->getProfile('img_star'), '', 'favicon.ico', 256, 'image/x-icon', 's3_vol');
        self::assertSame('image/x-icon', $icoInit['mime']);
        $ttfInit = $presigned->initiate($provider->getProfile('font_star'), '', 'sans.ttf', 512, null, 's3_vol');
        self::assertSame('font/ttf', $ttfInit['mime']);

        // 2a. Valid >256 KiB .json passes complete() via json_validate() follow-up sniff
        $largeJson = '{"rows":[' . implode(',', array_fill(0, 22000, '"abcdefghij"')) . ']}';
        self::assertGreaterThan(262_144, strlen($largeJson));
        $jsonProfile = $provider->getProfile('json_only');
        $jsonInit = $presigned->initiate($jsonProfile, '', 'big.json', strlen($largeJson), 'application/json', 's3_vol');
        $fs->write($jsonInit['path'], $largeJson);
        $jsonDone = $presigned->complete($jsonProfile, $jsonInit['completionToken'], 's3_vol');
        self::assertTrue($jsonDone['completed']);

        // 2b. Valid .mp3 with >256 KiB ID3v2 header passes complete() via ID3v2 offset range sniff
        $largeMp3 = "ID3\x04\x00\x00\x00\x10\x00\x00" . str_repeat("\x00", 262_144) . str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x55", 413), 10);
        self::assertGreaterThan(262_144, strlen($largeMp3));
        $mp3Profile = $provider->getProfile('mp3_only');
        $mp3Init = $presigned->initiate($mp3Profile, '', 'track.mp3', strlen($largeMp3), 'audio/mpeg', 's3_vol');
        $fs->write($mp3Init['path'], $largeMp3);
        $mp3Done = $presigned->complete($mp3Profile, $mp3Init['completionToken'], 's3_vol');
        self::assertTrue($mp3Done['completed']);

        // 3. UnableToReadFile maps to UploadValidationException (errors.upload_failed) ONLY on concurrent 404 deletion,
        //    while genuine transient read failures still propagate (preserving retryability)
        $jsonMissingInit = $presigned->initiate($jsonProfile, '', 'vanished.json', 16, 'application/json', 's3_vol');
        $concurrentVanishFs = $this->createStub(FilesystemOperator::class);
        $concurrentVanishFs->method('fileExists')->willReturnOnConsecutiveCalls(true, false);
        $concurrentVanishFs->method('lastModified')->willReturn(time());
        $concurrentVanishFs->method('fileSize')->willReturn(16);
        $concurrentVanishFs->method('mimeType')->willReturn('application/json');
        $concurrentVanishFs->method('readStream')->willThrowException(UnableToReadFile::fromLocation('vanished.json', '404 NoSuchKey'));
        $mockFactory->fs = $concurrentVanishFs;
        try {
            $presigned->complete($jsonProfile, $jsonMissingInit['completionToken'], 's3_vol');
            self::fail('Expected UploadValidationException for concurrently deleted object.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_failed', $e->getTranslationKey());
        }

        $mockFactory->fs = $fs;
        $jsonTransientInit = $presigned->initiate($jsonProfile, '', 'flaky.json', 16, 'application/json', 's3_vol');
        $transientReadFs = $this->createStub(FilesystemOperator::class);
        $transientReadFs->method('fileExists')->willReturn(true);
        $transientReadFs->method('lastModified')->willReturn(time());
        $transientReadFs->method('fileSize')->willReturn(16);
        $transientReadFs->method('mimeType')->willReturn('application/json');
        $transientReadFs->method('readStream')->willThrowException(UnableToReadFile::fromLocation('flaky.json', '503 SlowDown'));
        $mockFactory->fs = $transientReadFs;
        try {
            $presigned->complete($jsonProfile, $jsonTransientInit['completionToken'], 's3_vol');
            self::fail('Expected UnableToReadFile to propagate on transient read failure.');
        } catch (UnableToReadFile) {
            $this->addToAssertionCount(1);
        }
        $mockFactory->fs = $fs;

        // 4. JsonFileMetadataStorage keeps rawHasNonAsciiKeys intact when readCurrentRawUnderLock fails on corrupt file
        $metaPath = $workDir . DIRECTORY_SEPARATOR . 'meta_corrupt.json';
        $metaStorage = new JsonFileMetadataStorage($metaPath);
        $metaStorage->save("local::caf\u{00E9}.jpg", new FolderMetadata(alt: 'Initial Cafe'));
        file_put_contents($metaPath, '{corrupt json');
        try {
            $metaStorage->save('local::other.jpg', new FolderMetadata(alt: 'Other'));
            self::fail('Expected RuntimeException on corrupt metadata.json.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame('Initial Cafe', $metaStorage->get("local::cafe\u{0301}.jpg")->alt);

        // 5. SymfonyAiAssetEnricher::parseJsonResponse sanitizes/deduplicates tags before slicing to $maxTags
        $enricher = new SymfonyAiAssetEnricher();
        $parseMethod = new ReflectionMethod(SymfonyAiAssetEnricher::class, 'parseJsonResponse');
        /** @var AssetEnrichmentResult $parsedAi */
        $parsedAi = $parseMethod->invoke($enricher, '{"alt":"Desk","tags":["", 123, "cat", "cat", "dog", "bird"]}', 2, 'mock', 'mock-model');
        self::assertSame(['cat', 'dog'], $parsedAi->tags);

        // 6. FlysystemStorageFactory::closeStreamIfInitialized closes initialized stream objects safely
        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $closeMethod = new ReflectionMethod(FlysystemStorageFactory::class, 'closeStreamIfInitialized');
        $closed = false;
        $mockStream = new class($closed) {
            public function __construct(private bool &$closedFlag)
            {
            }

            public function close(): void
            {
                $this->closedFlag = true;
            }
        };
        $closeMethod->invoke($storageFactory, $mockStream);
        self::assertTrue($closed);
        $closeMethod->invoke($storageFactory, null);

        // 7. OptimizeImagesCommand only records $writtenPaths on renamed targets
        $optSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Command' . DIRECTORY_SEPARATOR . 'OptimizeImagesCommand.php');
        self::assertStringContainsString("if (\$allowRename && \$prepared['renamed'] && \$prepared['targetPath'] !== \$img['path'])", $optSrc);
    }

    public function testSweep44CloudRangeFallbackAndEventHardeningRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_s44_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        try {
            // 1. FlysystemStorageFactory::readBoundedPsrBody skips offset, bounds length & always closes stream
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $readBounded = new ReflectionMethod(FlysystemStorageFactory::class, 'readBoundedPsrBody');
            self::assertSame('cdef', $readBounded->invoke($storageFactory, 'abcdefgh', 4, 2));

            $throwingStreamClosed = false;
            $throwingStream = new class($throwingStreamClosed) {
                private int $calls = 0;

                public function __construct(private bool &$closed)
                {
                }

                public function eof(): bool
                {
                    return false;
                }

                public function read(int $length): string
                {
                    ++$this->calls;
                    if ($this->calls === 1) {
                        return 'skip';
                    }

                    throw new RuntimeException('mid-read network error');
                }

                public function close(): void
                {
                    $this->closed = true;
                }
            };
            try {
                $readBounded->invoke($storageFactory, $throwingStream, 10, 4);
                self::fail('Expected RuntimeException from mid-read failure.');
            } catch (RuntimeException) {
                self::assertTrue($throwingStreamClosed);
            }

            $dlCtrlSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Controller' . DIRECTORY_SEPARATOR . 'DownloadController.php');
            $shCtrlSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Controller' . DIRECTORY_SEPARATOR . 'ShareController.php');
            self::assertStringNotContainsString('fpassthru($rangeStream)', $dlCtrlSrc);
            self::assertStringNotContainsString('fpassthru($rangeStream)', $shCtrlSrc);
            self::assertStringContainsString('HttpByteRangeParser::echoStreamRange($rangeStream, 0, $length)', $dlCtrlSrc);
            self::assertStringContainsString('HttpByteRangeParser::echoStreamRange($rangeStream, 0, $length)', $shCtrlSrc);

            // 2. PresignedUploadService: pickDefaultMimeForExtension skips +xml active MIMEs & refineTruncatedPrefixMime
            //    handles ID3v2.4 footer (0x10), boundary-split MPEG sync, tail-only JSON, and concurrent 404 rollback
            $adapter = new LocalFilesystemAdapter($workDir);
            $fs = new Filesystem($adapter);
            $provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir],
                volumes: [
                    's3_vol' => [
                        'label' => 'S3',
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1'],
                    ],
                ],
                profiles: [
                    'media_any' => [
                        'volumes' => ['s3_vol'],
                        'upload_allow' => ['audio/*', 'application/*'],
                        'upload_deny' => [],
                        'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                    'mp3_only' => [
                        'volumes' => ['s3_vol'],
                        'upload_allow' => ['audio/mpeg'],
                        'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                    'json_only' => [
                        'volumes' => ['s3_vol'],
                        'upload_allow' => ['application/json'],
                        'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                ],
            );

            $mockFactory = new class($fs) implements StorageFactoryInterface {
                public function __construct(public FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };

            $dispatchedEvents = 0;
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(FileUploadedEvent::class, static function () use (&$dispatchedEvents): void {
                ++$dispatchedEvents;
            });

            $presigned = new PresignedUploadService(
                volumeRegistry: new VolumeRegistry($provider, $mockFactory),
                storageFactory: $storageFactory,
                pathNormalizer: new PathNormalizer(),
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                securityGuard: new FileSecurityGuard(),
                authorizer: new FileManagerAuthorizer(null),
                signingSecret: 'sweep44-secret',
                presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                    'url' => 'https://example.invalid/' . $p,
                    'headers' => ['Content-Type' => $m],
                ],
                replayCache: new ArrayAdapter(),
            );

            $pickMimeMethod = new ReflectionMethod(PresignedUploadService::class, 'pickDefaultMimeForExtension');
            $mediaProfile = $provider->getProfile('media_any');
            $pickedSpx = $pickMimeMethod->invoke($presigned, ['application/x-apple-systemprofiler+xml', 'audio/ogg'], $mediaProfile);
            self::assertSame('audio/ogg', $pickedSpx);

            // ID3v2.4 footer flag (0x10) + body + 10-byte "3DI" footer + MPEG frames
            $syncSafeSize = static function (int $len): string {
                return chr(($len >> 21) & 0x7F)
                    . chr(($len >> 14) & 0x7F)
                    . chr(($len >> 7) & 0x7F)
                    . chr($len & 0x7F);
            };
            $tagBodyLen = 262_144;
            $id3v24WithFooter = "ID3\x04\x00\x10" . $syncSafeSize($tagBodyLen)
                . str_repeat("\x00", $tagBodyLen)
                . "3DI\x04\x00\x10" . $syncSafeSize($tagBodyLen)
                . str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x55", 413), 8);
            $mp3Profile = $provider->getProfile('mp3_only');
            $mp3v24Init = $presigned->initiate($mp3Profile, '', 'footer24.mp3', strlen($id3v24WithFooter), 'audio/mpeg', 's3_vol');
            $fs->write($mp3v24Init['path'], $id3v24WithFooter);
            self::assertTrue($presigned->complete($mp3Profile, $mp3v24Init['completionToken'], 's3_vol')['completed']);

            // Boundary-split MPEG frame header ($id3Size = 262142 < 262144)
            $boundaryTagLen = 262_132;
            $boundaryMp3 = "ID3\x03\x00\x00" . $syncSafeSize($boundaryTagLen)
                . str_repeat("\x00", $boundaryTagLen)
                . str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x55", 413), 8);
            $mp3BoundaryInit = $presigned->initiate($mp3Profile, '', 'boundary.mp3', strlen($boundaryMp3), 'audio/mpeg', 's3_vol');
            $fs->write($mp3BoundaryInit['path'], $boundaryMp3);
            self::assertTrue($presigned->complete($mp3Profile, $mp3BoundaryInit['completionToken'], 's3_vol')['completed']);

            // Concurrent 404 during refineTruncatedPrefixMime follow-up tail read must throw UploadValidationException
            $largeJson = '{"rows":[' . implode(',', array_fill(0, 22000, '"abcdefghij"')) . ']}';
            $jsonProfile = $provider->getProfile('json_only');
            $jsonVanishInit = $presigned->initiate($jsonProfile, '', 'vanish_tail.json', strlen($largeJson), 'application/json', 's3_vol');
            $vanishStream = fopen('php://temp', 'w+b');
            self::assertIsResource($vanishStream);
            fwrite($vanishStream, substr($largeJson, 0, 262_144));
            rewind($vanishStream);

            $readCalls = 0;
            $vanishTailFs = $this->createStub(FilesystemOperator::class);
            $vanishTailFs->method('fileExists')->willReturnCallback(static function () use (&$readCalls): bool {
                return $readCalls < 2;
            });
            $vanishTailFs->method('lastModified')->willReturn(time());
            $vanishTailFs->method('fileSize')->willReturn(strlen($largeJson));
            $vanishTailFs->method('mimeType')->willReturn('text/plain');
            $vanishTailFs->method('readStream')->willReturnCallback(static function () use (&$readCalls, $vanishStream, $jsonVanishInit) {
                ++$readCalls;
                if ($readCalls === 1) {
                    return $vanishStream;
                }

                throw UnableToReadFile::fromLocation($jsonVanishInit['path'], '404 NoSuchKey');
            });
            $mockFactory->fs = $vanishTailFs;
            $eventsBeforeVanish = $dispatchedEvents;
            try {
                $presigned->complete($jsonProfile, $jsonVanishInit['completionToken'], 's3_vol');
                self::fail('Expected UploadValidationException when object vanishes during follow-up sniff.');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.upload_failed', $e->getTranslationKey());
                self::assertSame($eventsBeforeVanish, $dispatchedEvents);
            }
            $mockFactory->fs = $fs;

            // 3. TrashManager::saveLocalFallbackEntriesBatch throws on corrupt fallback JSON while delete ignores it
            $corruptFallbackDir = $workDir . DIRECTORY_SEPARATOR . 'corrupt_fallback';
            mkdir($corruptFallbackDir, 0775, true);
            $fallbackFile = $corruptFallbackDir . DIRECTORY_SEPARATOR . 'trash-meta.json';
            file_put_contents($fallbackFile, '{not-valid-json');
            $tm = new TrashManager(
                volumeRegistry: new VolumeRegistry($provider, $mockFactory),
                pathNormalizer: new PathNormalizer(),
                eventDispatcher: new EventDispatcher(),
                fileSecurityGuard: new FileSecurityGuard(),
                localMetaFallbackFile: $fallbackFile,
                authorizer: new FileManagerAuthorizer(null),
            );
            $s3Vol = $provider->getVolume('s3_vol');
            $entry = new TrashEntry(
                id: 't1',
                name: 'f.txt',
                originalPath: 'f.txt',
                volume: 's3_vol',
                isFolder: false,
                size: 10,
                deletedAt: 1700000000,
                deletedBy: 'tester',
            );
            $saveFallbackBatch = new ReflectionMethod(TrashManager::class, 'saveLocalFallbackEntriesBatch');
            $delFallbackBatch = new ReflectionMethod(TrashManager::class, 'deleteLocalFallbackEntriesBatch');
            try {
                $saveFallbackBatch->invoke($tm, $s3Vol, [$entry], '');
                self::fail('Expected FileManagerException when local fallback JSON is corrupt.');
            } catch (FileManagerException $e) {
                self::assertSame('errors.operation_failed', $e->getTranslationKey());
            }
            $delFallbackBatch->invoke($tm, $s3Vol, ['t1'], '');

            // 4. JsonFileMetadataStorage::saveMany with all-empty entries skips creating dir/.lock on fresh path
            $freshMetaFile = $workDir . DIRECTORY_SEPARATOR . 'never_created' . DIRECTORY_SEPARATOR . 'metadata.json';
            $freshMeta = new JsonFileMetadataStorage($freshMetaFile);
            $freshMeta->saveMany(['local::a.jpg' => FolderMetadata::empty(), 'local::b.jpg' => FolderMetadata::empty()]);
            self::assertFalse(is_dir(dirname($freshMetaFile)));
            self::assertFileDoesNotExist($freshMetaFile . '.lock');

            // 5. ThumbnailCleanupListener distinguishes thumbnail width/format in cache & skips rescan when childPathsScanned=true
            $thumbProvider = new class($workDir) implements ConfigProviderInterface {
                public int $width = 160;
                public string $format = 'webp';

                public function __construct(private string $workDir)
                {
                }

                public function getProfileNames(): array
                {
                    return ['dyn'];
                }

                public function getProfile(string $name): ProfileConfig
                {
                    return $this->buildYml()->getProfile($name);
                }

                public function hasProfile(string $name): bool
                {
                    return $name === 'dyn';
                }

                public function hasVolume(string $name): bool
                {
                    return $name === 'v';
                }

                public function getVolume(string $name): VolumeConfig
                {
                    return $this->buildYml()->getVolume($name);
                }

                /**
                 * @return array<string, VolumeConfig>
                 */
                public function getVolumes(): array
                {
                    return $this->buildYml()->getVolumes();
                }

                private function buildYml(): YamlConfigProvider
                {
                    return new YamlConfigProvider(
                        defaults: ['base_path' => $this->workDir],
                        volumes: ['v' => ['label' => 'V', 'driver' => 'local', 'root' => $this->workDir]],
                        profiles: [
                            'dyn' => [
                                'volumes' => ['v'],
                                'thumbnail' => [
                                    'enabled' => true,
                                    'driver' => 'gd',
                                    'cache_dir' => $this->workDir . DIRECTORY_SEPARATOR . 'thumbs',
                                    'width' => $this->width,
                                    'height' => 120,
                                    'format' => $this->format,
                                ],
                            ],
                        ],
                    );
                }
            };
            $thumbManager = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
            $listCalls = 0;
            $spyFs = $this->createStub(FilesystemOperator::class);
            $spyFs->method('directoryExists')->willReturn(true);
            $spyFs->method('fileExists')->willReturn(false);
            $spyFs->method('listContents')->willReturnCallback(static function () use (&$listCalls): DirectoryListing {
                ++$listCalls;

                return new DirectoryListing([]);
            });
            $spyFactory = new class($spyFs) implements StorageFactoryInterface {
                public function __construct(private FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };
            $cleanupListener = new ThumbnailCleanupListener(
                thumbnailManager: $thumbManager,
                configProvider: $thumbProvider,
                volumeRegistry: new VolumeRegistry($thumbProvider, $spyFactory),
                pathNormalizer: new PathNormalizer(),
            );
            $resolveProfiles = new ReflectionMethod(ThumbnailCleanupListener::class, 'resolveUniqueThumbnailProfiles');
            $p160 = $thumbProvider->getProfile('dyn');
            $res160 = $resolveProfiles->invoke($cleanupListener, $p160);
            self::assertSame(160, $res160[0]->thumbnail['width']);
            $thumbProvider->width = 320;
            $thumbProvider->format = 'avif';
            $p320 = $thumbProvider->getProfile('dyn');
            $res320 = $resolveProfiles->invoke($cleanupListener, $p320);
            self::assertSame(320, $res320[0]->thumbnail['width']);
            self::assertSame('avif', $res320[0]->thumbnail['format']);

            $v = $thumbProvider->getVolume('v');
            $cleanupListener->onItemRenamed(new ItemRenamedEvent($p160, $v, 'empty_a', 'v::empty_a', 'empty_b', 'v::empty_b', true, [], true));
            $cleanupListener->onTrashRestored(new TrashRestoredEvent($p160, $v, 'empty_b', 'v::empty_b', null, true, [], true));
            self::assertSame(0, $listCalls);

            // 6. dispatchEventsPreservingPrimary preserves primary exception and runs all subsequent events
            $localProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir],
                volumes: ['v' => ['label' => 'V', 'driver' => 'local', 'root' => $workDir]],
                profiles: ['p' => ['volumes' => ['v']]],
            );
            $eventLog = [];
            $testDispatcher = new EventDispatcher();
            $testDispatcher->addListener(FileUploadedEvent::class, static function () use (&$eventLog): void {
                $eventLog[] = 'upload_throws';

                throw new RuntimeException('secondary listener boom');
            });
            $testDispatcher->addListener(FolderCreatedEvent::class, static function () use (&$eventLog): void {
                $eventLog[] = 'folder_created_ran';
            });
            $zipSvc = new ZipArchiveService(
                volumeRegistry: new VolumeRegistry($localProvider, $storageFactory),
                pathNormalizer: new PathNormalizer(),
                fileSecurityGuard: new FileSecurityGuard(),
                eventDispatcher: $testDispatcher,
                authorizer: new FileManagerAuthorizer(null),
            );
            $dispatchHelper = new ReflectionMethod(ZipArchiveService::class, 'dispatchEventsPreservingPrimary');
            $localP = $localProvider->getProfile('p');
            $localV = $localProvider->getVolume('v');
            $events = [
                new FileUploadedEvent($localP, $localV, 'a.txt', 'v::a.txt', 1, 'text/plain'),
                new FolderCreatedEvent($localP, $localV, 'dir', 'v::dir', true),
            ];
            $dispatchHelper->invoke($zipSvc, $events, new RuntimeException('primary failure'));
            self::assertSame(['upload_throws', 'folder_created_ran'], $eventLog);

            // 7. OptimizeImagesCommand::prepareOptimizedTempFile checks prefetched dir probes and falls back cleanly on miss
            $optCmdSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Command' . DIRECTORY_SEPARATOR . 'OptimizeImagesCommand.php');
            self::assertStringContainsString("if (\$prefetchedHead['exists'] || (\$prefetchedDir ?? \$filesystem->directoryExists(\$targetPath)))", $optCmdSrc);
            self::assertStringContainsString('flushLocalMetadataRelocations($pendingLocalRelocations)', $optCmdSrc);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep45DbalRollbackCacheAiAndCliRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_s45_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        try {
            // 1. DoctrineDbalMetadataStorage::ensureTable quotes mixed-case table names cleanly (SQLite parity)
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbalStorage = new DoctrineDbalMetadataStorage($conn, tableName: 'AppFmMetadata');
            $dbalStorage->save('v::Mixed.jpg', new FolderMetadata(alt: 'MixedCase'));
            self::assertSame('MixedCase', $dbalStorage->get('v::Mixed.jpg')->alt);

            $dbalSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Bridge' . DIRECTORY_SEPARATOR . 'Doctrine' . DIRECTORY_SEPARATOR . 'DoctrineDbalMetadataStorage.php');
            self::assertStringContainsString('new Table($this->quoteIdentifier($conn, $this->tableName))', $dbalSrc);
            self::assertStringContainsString('$registry->getManager(null)', $dbalSrc);
            self::assertStringContainsString('$registry->getConnection(null)', $dbalSrc);

            // 2. SymfonyAiAssetEnricher::isAvailable() & AssetEnrichmentService::hasActiveEnricher() treat missing platform as inactive
            $localProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['v' => ['label' => 'V', 'driver' => 'LocalFileSystem', 'path' => $workDir]],
                profiles: ['p' => ['volumes' => ['v'], 'security' => ['voter_enabled' => false, 'csrf_protection' => false]]],
            );
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $localRegistry = new VolumeRegistry($localProvider, $storageFactory);
            $cacheManager = new DirectoryCacheManager(new ArrayAdapter());

            $aiEnricher = new SymfonyAiAssetEnricher();
            self::assertFalse($aiEnricher->isAvailable());
            $unavailableSvc = new AssetEnrichmentService(
                volumeRegistry: $localRegistry,
                pathNormalizer: new PathNormalizer(),
                metadataStorage: new NullMetadataStorage(),
                cacheManager: $cacheManager,
                enricher: $aiEnricher,
            );
            self::assertFalse($unavailableSvc->hasActiveEnricher());

            $unavailableCustomEnricher = new class implements AssetEnricherInterface {
                public function isAvailable(): bool
                {
                    return false;
                }

                public function supports(string $mimeType): bool
                {
                    return true;
                }

                public function enrich(string $localFilePath, string $mimeType, string $locale = 'en', array $context = []): AssetEnrichmentResult
                {
                    throw new RuntimeException('unavailable');
                }
            };
            $unavailableCustomSvc = new AssetEnrichmentService(
                volumeRegistry: $localRegistry,
                pathNormalizer: new PathNormalizer(),
                metadataStorage: new NullMetadataStorage(),
                cacheManager: $cacheManager,
                enricher: $unavailableCustomEnricher,
            );
            self::assertFalse($unavailableCustomSvc->hasActiveEnricher());

            // 3. TrashManager::writeFallbackAtomically(..., false) does not throw when rename & copy both fail
            $trashMgr = new TrashManager(
                volumeRegistry: $localRegistry,
                pathNormalizer: new PathNormalizer(),
                eventDispatcher: new EventDispatcher(),
                fileSecurityGuard: new FileSecurityGuard(),
                authorizer: new FileManagerAuthorizer(null),
            );
            $writeAtomically = new ReflectionMethod(TrashManager::class, 'writeFallbackAtomically');
            $targetDirTarget = $workDir . DIRECTORY_SEPARATOR . 'dir_as_file';
            mkdir($targetDirTarget, 0775, true);
            // Writing over an existing directory path fails both rename() and copy(); best-effort ($throwOnFailure=false) must swallow it.
            $writeAtomically->invoke($trashMgr, $targetDirTarget, $workDir, '{}', false);
            $this->addToAssertionCount(1);
            try {
                $writeAtomically->invoke($trashMgr, $targetDirTarget, $workDir, '{}', true);
                self::fail('Expected FileManagerException when throwOnFailure=true.');
            } catch (FileManagerException $e) {
                self::assertSame('errors.operation_failed', $e->getTranslationKey());
            }

            // 4. DirectoryLister::buildRequestDirMemoKey scopes in-request cloud memo caches by profile, policy fingerprint, and invalidation epoch
            $s3LikeProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'cache' => ['enabled' => true]],
                volumes: [
                    'v' => ['label' => 'V', 'driver' => 'LocalFileSystem', 'path' => $workDir],
                ],
                profiles: [
                    'profA' => ['volumes' => ['v'], 'ignore_dot_files' => true],
                    'profB' => ['volumes' => ['v'], 'ignore_dot_files' => false],
                ],
            );
            $dirLister = new DirectoryLister(
                volumeRegistry: new VolumeRegistry($s3LikeProvider, $storageFactory),
                pathNormalizer: new PathNormalizer(),
                cacheManager: $cacheManager,
                metadataStorage: new NullMetadataStorage(),
            );
            $buildMemoKey = new ReflectionMethod(DirectoryLister::class, 'buildRequestDirMemoKey');
            $pA = $s3LikeProvider->getProfile('profA');
            $pB = $s3LikeProvider->getProfile('profB');
            $vCfg = $s3LikeProvider->getVolume('v');
            $canonicalSub = (new PathNormalizer())->buildCanonicalKey($vCfg, 'sub', $pA->basePath);
            $keyA = $buildMemoKey->invoke($dirLister, $pA, $canonicalSub);
            $keyB = $buildMemoKey->invoke($dirLister, $pB, $canonicalSub);
            self::assertNotSame($keyA, $keyB);

            $prewarmedProp = new ReflectionProperty(DirectoryLister::class, 'requestPrewarmedDirCanonicals');
            $prewarmedProp->setValue($dirLister, [$keyA => true]);
            self::assertTrue($dirLister->wasDirectoryPrewarmedInRequest($pA, $vCfg, 'sub'));
            self::assertFalse($dirLister->wasDirectoryPrewarmedInRequest($pB, $vCfg, 'sub'));

            $cacheManager->invalidateDirectory($canonicalSub);
            self::assertFalse($dirLister->wasDirectoryPrewarmedInRequest($pA, $vCfg, 'sub'));

            // 5. FileOperationsService dispatches childPathsScanned=true for empty local folder rename/move
            $dispatcher = new EventDispatcher();
            $scannedFlags = [];
            $dispatcher->addListener(ItemRenamedEvent::class, static function (ItemRenamedEvent $ev) use (&$scannedFlags): void {
                $scannedFlags['rename'] = $ev->childPathsScanned;
            });
            $dispatcher->addListener(ItemMovedEvent::class, static function (ItemMovedEvent $ev) use (&$scannedFlags): void {
                $scannedFlags['move'] = $ev->childPathsScanned;
            });
            $localFs = $localRegistry->getFilesystem($localProvider->getProfile('p'), 'v');
            $localFs->createDirectory('empty_dir');
            $localFs->createDirectory('dest_parent');
            $fileOps = new FileOperationsService(
                volumeRegistry: $localRegistry,
                pathNormalizer: new PathNormalizer(),
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: $trashMgr,
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $dispatcher,
                fileSecurityGuard: new FileSecurityGuard(),
                authorizer: new FileManagerAuthorizer(null),
            );
            $localP = $localProvider->getProfile('p');
            $renamedDir = $fileOps->rename($localP, 'empty_dir', 'renamed_dir', 'v');
            $fileOps->moveOrCopy($localP, $renamedDir, 'dest_parent', false, 'v', 'v');
            self::assertTrue($scannedFlags['rename'] ?? false);
            self::assertTrue($scannedFlags['move'] ?? false);

            // 6. Source checks for Sweep 45 CLI, FileManagerBundle, TrashManager partial-delete rollback & FileOperationsService cleanup
            $optCmdSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Command' . DIRECTORY_SEPARATOR . 'OptimizeImagesCommand.php');
            self::assertStringContainsString('} catch (Throwable $flushError) {', $optCmdSrc);
            self::assertStringContainsString('} catch (Throwable $e) {', $optCmdSrc);
            $bundleSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'FileManagerBundle.php');
            self::assertStringContainsString('$resolvedTransPath = $builder->getParameterBag()->resolveValue($rawTransPath);', $bundleSrc);
            $trashSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'TrashManager.php');
            self::assertStringContainsString('rollbackBatchTrashCopies(', $trashSrc);
            $opsSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'FileOperationsService.php');
            self::assertStringContainsString('rollbackOrphanedBatchTargets(', $opsSrc);
            self::assertStringNotContainsString('$usedCloudBatchDelete', $opsSrc);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep46ZipFallbackCacheCoherenceUploadAndDbalRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_s46_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        try {
            $volADir = $workDir . DIRECTORY_SEPARATOR . 'vol_a';
            $volBDir = $workDir . DIRECTORY_SEPARATOR . 'vol_b';
            mkdir($volADir, 0775, true);
            mkdir($volBDir, 0775, true);

            $provider = new YamlConfigProvider(
                defaults: [
                    'base_path' => $workDir,
                    'metadata' => ['driver' => 'null'],
                    'upload_allow' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
                ],
                volumes: [
                    'vol_a' => ['label' => 'Vol A', 'driver' => 'LocalFileSystem', 'path' => $volADir, 'cache_ttl' => 60],
                    'vol_b' => ['label' => 'Vol B', 'driver' => 'LocalFileSystem', 'path' => $volBDir, 'cache_ttl' => 60],
                ],
                profiles: [
                    'p' => [
                        'volumes' => ['vol_a', 'vol_b'],
                        'storage_quota' => '10M',
                        'ai' => ['enabled' => true],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                        'cache' => ['enabled' => true],
                    ],
                ],
            );
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $registry = new VolumeRegistry($provider, $storageFactory);
            $normalizer = new PathNormalizer();
            $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
            $profile = $provider->getProfile('p');
            $volA = $registry->getVolumeForProfile($profile, 'vol_a');
            $volB = $registry->getVolumeForProfile($profile, 'vol_b');

            // 1. ZipArchiveService post-optimization uploadAllow check honors isZipContainerFallbackAllowed() for .docx entries
            $docxTemp = $workDir . DIRECTORY_SEPARATOR . 'sample.docx';
            $innerZip = new ZipArchive();
            self::assertTrue($innerZip->open($docxTemp, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            $innerZip->addFromString('[Content_Types].xml', '<Types/>');
            $innerZip->addFromString('word/document.xml', '<w:document/>');
            $innerZip->close();

            $zipSvc = new ZipArchiveService(
                volumeRegistry: $registry,
                pathNormalizer: $normalizer,
                fileSecurityGuard: new FileSecurityGuard(),
                eventDispatcher: new EventDispatcher(),
                authorizer: new FileManagerAuthorizer(null),
            );
            $validateEntry = new ReflectionMethod(ZipArchiveService::class, 'validateOptimizeAndConstrainExtractedFile');
            $seenHashes = [];
            $pathHashes = [];
            [$mime, $destPath] = $validateEntry->invokeArgs($zipSvc, [$docxTemp, 'report.docx', 'report.docx', $profile, 'vol_a', &$seenHashes, [], &$pathHashes]);
            self::assertSame('report.docx', $destPath);
            self::assertSame('application/zip', $mime);

            $zipSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'ZipArchiveService.php');
            self::assertStringContainsString('$zip->unchangeAll();', $zipSrc);

            // 2. DoctrineDbalMetadataStorage sanitizes non-alphanumeric index name characters in ensureTable()
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbalStorage = new DoctrineDbalMetadataStorage($conn, tableName: 'liveux_fm_s46_meta');
            $dbalStorage->save('vol_a::doc.pdf', new FolderMetadata(alt: 'SanitizedIdx'));
            self::assertSame('SanitizedIdx', $dbalStorage->get('vol_a::doc.pdf')->alt);
            $dbalSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Bridge' . DIRECTORY_SEPARATOR . 'Doctrine' . DIRECTORY_SEPARATOR . 'DoctrineDbalMetadataStorage.php');
            self::assertStringContainsString("preg_replace('/[^a-zA-Z0-9_]/', '_', \$this->tableName)", $dbalSrc);

            // 3. CacheInvalidationListener::processMove() preserves source volume scoped dir cache & quotaDetail on cross-volume
            // folder copy, while invalidating both on folder moves
            $listener = new CacheInvalidationListener($cacheManager, $normalizer, $provider, $registry);
            $unrelatedDirA = $normalizer->buildCanonicalKey($volA, 'unrelated_folder', $profile->basePath);
            $quotaDetailKeyA = $normalizer->buildCanonicalKey($volA, StorageQuotaChecker::QUOTA_DETAIL_CACHE_KEY, $profile->basePath);
            $treeKeyA = $normalizer->buildCanonicalKey($volA, DirectoryLister::TREE_CACHE_KEY, $profile->basePath);
            $treeKeyB = $normalizer->buildCanonicalKey($volB, DirectoryLister::TREE_CACHE_KEY, $profile->basePath);
            $scopeA = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volA, '', $profile->basePath));
            $scopeB = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volB, '', $profile->basePath));
            $cacheManager->put($profile, $unrelatedDirA, [['name' => 'keep.txt']], 60, $scopeA);
            $cacheManager->put($profile, $quotaDetailKeyA, ['folders' => []], 60, $scopeA);
            $cacheManager->put($profile, $treeKeyB, [['path' => 'dst_dir']], 60, $scopeB);

            $listener->onMove(new ItemMovedEvent(
                profile: $profile,
                sourceVolume: $volA,
                sourcePath: 'src_dir',
                sourceCanonicalPath: $normalizer->buildCanonicalKey($volA, 'src_dir', $profile->basePath),
                targetVolume: $volB,
                targetPath: 'copied_dir',
                targetCanonicalPath: $normalizer->buildCanonicalKey($volB, 'copied_dir', $profile->basePath),
                isFolder: true,
                isCopy: true,
            ));
            self::assertTrue($cacheManager->peek($profile, $unrelatedDirA, $scopeA)['hit'], 'Cross-volume folder copy must preserve unrelated source volume dir cache');
            self::assertTrue($cacheManager->peek($profile, $quotaDetailKeyA, $scopeA)['hit'], 'Cross-volume folder copy must preserve source quota detail cache');
            self::assertFalse($cacheManager->peek($profile, $treeKeyB, $scopeB)['hit'], 'Cross-volume folder copy must invalidate target volume cache');

            $cacheManager->put($profile, $treeKeyA, [['path' => 'src_dir']], 60, $scopeA);
            $cacheManager->put($profile, $treeKeyB, [['path' => 'dst_dir']], 60, $scopeB);
            $listener->onMove(new ItemMovedEvent(
                profile: $profile,
                sourceVolume: $volA,
                sourcePath: 'src_dir',
                sourceCanonicalPath: $normalizer->buildCanonicalKey($volA, 'src_dir', $profile->basePath),
                targetVolume: $volB,
                targetPath: 'moved_dir',
                targetCanonicalPath: $normalizer->buildCanonicalKey($volB, 'moved_dir', $profile->basePath),
                isFolder: true,
                isCopy: false,
            ));
            self::assertFalse($cacheManager->peek($profile, $unrelatedDirA, $scopeA)['hit'], 'Cross-volume folder move must invalidate source scoped dir cache');
            self::assertFalse($cacheManager->peek($profile, $treeKeyA, $scopeA)['hit'], 'Cross-volume folder move must invalidate source tree cache');
            self::assertFalse($cacheManager->peek($profile, $treeKeyB, $scopeB)['hit'], 'Cross-volume folder move must invalidate target volume cache');

            // 4. MetadataSyncListener::copyFilteredFolderMetadata() enforces directory prefix boundary (foo vs foo_bar)
            $dbalStorage->save($normalizer->buildCanonicalKey($volA, 'foo/inside.txt', $profile->basePath), new FolderMetadata(alt: 'InsideFoo'));
            $dbalStorage->save($normalizer->buildCanonicalKey($volA, 'foo_bar/inside.txt', $profile->basePath), new FolderMetadata(alt: 'SiblingFooBar'));
            $syncListener = new MetadataSyncListener(metadataStorage: $dbalStorage, volumeRegistry: $registry);
            $syncListener->onItemCloned(new ItemClonedEvent(
                profile: $profile,
                volume: $volA,
                sourcePath: 'foo',
                sourceCanonicalPath: $normalizer->buildCanonicalKey($volA, 'foo', $profile->basePath),
                clonedPath: 'foo_clone',
                clonedCanonicalPath: $normalizer->buildCanonicalKey($volA, 'foo_clone', $profile->basePath),
                isFolder: true,
                childPaths: ['foo_clone/inside.txt'],
            ));
            self::assertSame('InsideFoo', $dbalStorage->get($normalizer->buildCanonicalKey($volA, 'foo_clone/inside.txt', $profile->basePath))->alt);
            self::assertNull($dbalStorage->get($normalizer->buildCanonicalKey($volA, 'foo_clone/_bar/inside.txt', $profile->basePath))->alt);

            // 5. AssetEnrichmentService::enrichAndSave() saves AI metadata without evicting cached parent directory listing
            $tinyPng = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
            file_put_contents($volADir . DIRECTORY_SEPARATOR . 'photo.png', $tinyPng);
            $parentCanonical = $normalizer->buildCanonicalKey($volA, '', $profile->basePath);
            $cacheManager->put($profile, $parentCanonical, [['name' => 'photo.png']], 60, $scopeA);
            $enricher = new class implements AssetEnricherInterface {
                public function supports(string $mimeType): bool
                {
                    unset($mimeType);

                    return true;
                }

                /**
                 * @param array<string, mixed> $context
                 */
                public function enrich(string $localFilePath, string $mimeType, string $locale = 'en', array $context = []): AssetEnrichmentResult
                {
                    unset($localFilePath, $mimeType, $locale, $context);

                    return new AssetEnrichmentResult(alt: 'EnrichedAlt');
                }
            };
            $enrichmentSvc = new AssetEnrichmentService(
                volumeRegistry: $registry,
                pathNormalizer: $normalizer,
                metadataStorage: $dbalStorage,
                cacheManager: $cacheManager,
                enricher: $enricher,
                authorizer: new FileManagerAuthorizer(null),
            );
            $enrichmentSvc->enrichAndSave($profile, 'photo.png', 'vol_a', false, skipVoter: true);
            self::assertSame('EnrichedAlt', $dbalStorage->get($normalizer->buildCanonicalKey($volA, 'photo.png', $profile->basePath))->alt);
            self::assertTrue($cacheManager->peek($profile, $parentCanonical, $scopeA)['hit'], 'Metadata enrichment must not evict raw directory listing cache');

            // 6. StorageQuotaChecker trims adjustedEventCanonicals via array_slice past 512 instead of wiping all entries
            $quotaKeyA = $normalizer->buildCanonicalKey($volA, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
            $cacheManager->put($profile, $quotaKeyA, ['bytes' => 1000, 'capped' => false], 60, $scopeA);
            $quotaChecker = new StorageQuotaChecker($registry, $normalizer, $cacheManager);
            for ($i = 0; $i < 520; ++$i) {
                self::assertTrue($quotaChecker->adjustCachedUsedBytes($profile, 'vol_a', 1, 'vol_a::f' . $i . '.bin'));
            }
            self::assertTrue($quotaChecker->consumeAdjustedFlag('vol_a::f519.bin'));
            self::assertTrue($quotaChecker->consumeAdjustedFlag('vol_a::f511.bin'));

            // 7. FlysystemStorageFactory::batchCheckS3DirectoriesExist() returns [] on non-S3 local volumes
            self::assertSame([], $storageFactory->batchCheckS3DirectoriesExist($volA, ['a', 'b'], $registry->getFilesystem($profile, 'vol_a')));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep47SecurityUploadDenyCacheCoherenceSsrAndCloneRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_s47_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        try {
            $volADir = $workDir . DIRECTORY_SEPARATOR . 'vol_a';
            $volBDir = $workDir . DIRECTORY_SEPARATOR . 'vol_b';
            mkdir($volADir . DIRECTORY_SEPARATOR . 'empty_sub', 0775, true);
            mkdir($volBDir, 0775, true);

            // 1. FileSecurityGuard blocks modern PE extensions, modern finfo active MIMEs, and extension-fallback upload_deny bypasses
            $guard = new FileSecurityGuard();
            foreach (['evil.ocx', 'evil.sys', 'evil.efi', 'App.class', 'evil.tk', 'script.awk'] as $blockedName) {
                $threw = false;
                try {
                    $guard->assertSafeFilename($blockedName);
                } catch (UploadValidationException) {
                    $threw = true;
                }
                self::assertTrue($threw, sprintf('Expected blocked extension for "%s"', $blockedName));
            }
            foreach ([
                ['evil.txt', 'application/vnd.microsoft.portable-executable'],
                ['script.txt', 'text/x-msdos-batch'],
                ['evil.tk', 'text/x-tcl'],
                ['script.txt', 'text/x-awk'],
                ['App.class', 'application/x-java-applet'],
            ] as [$name, $mime]) {
                $threw = false;
                try {
                    $guard->assertMimeMatchesExtension($name, $mime);
                } catch (UploadValidationException) {
                    $threw = true;
                }
                self::assertTrue($threw, sprintf('Expected blocked active MIME "%s"', $mime));
            }
            foreach ([
                'application/vnd.microsoft.portable-executable',
                'text/x-msdos-batch',
                'text/x-tcl',
                'text/x-awk',
                'application/x-java-applet',
                'application/x-ms-shortcut',
                'application/x-elf',
                'application/x-msi',
            ] as $defaultDeniedMime) {
                self::assertContains($defaultDeniedMime, Configuration::DEFAULT_UPLOAD_DENY);
            }

            $provider = new YamlConfigProvider(
                defaults: [
                    'base_path' => $workDir,
                    'metadata' => ['driver' => 'null'],
                ],
                volumes: [
                    'vol_a' => ['label' => 'Vol A', 'driver' => 'LocalFileSystem', 'path' => $volADir, 'cache_ttl' => 60],
                    'vol_a_alias' => ['label' => 'Vol A Alias', 'driver' => 'LocalFileSystem', 'path' => $volADir, 'cache_ttl' => 60],
                    'vol_b' => ['label' => 'Vol B', 'driver' => 'LocalFileSystem', 'path' => $volBDir, 'cache_ttl' => 60],
                    'fs_a' => ['label' => 'FS A', 'driver' => 'FlysystemService', 'driver_options' => ['service' => 'app.shared_fs'], 'cache_ttl' => 60],
                    'fs_b' => ['label' => 'FS B', 'driver' => 'FlysystemService', 'driver_options' => ['service' => 'app.shared_fs'], 'cache_ttl' => 60],
                ],
                profiles: [
                    'p' => [
                        'volumes' => ['vol_a', 'vol_a_alias', 'vol_b'],
                        'storage_quota' => '10M',
                        'upload_deny' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'text/csv'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                        'cache' => ['enabled' => true],
                    ],
                    'p_nocache' => [
                        'volumes' => ['fs_a'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                        'cache' => ['enabled' => false],
                    ],
                    'p_fs_cached' => [
                        'volumes' => ['fs_b'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                        'cache' => ['enabled' => true],
                    ],
                ],
            );
            $profile = $provider->getProfile('p');
            $docxDenied = false;
            try {
                $guard->assertNotDeniedByExtensionFallback('secret.docx', 'application/zip', $profile);
            } catch (UploadValidationException) {
                $docxDenied = true;
            }
            self::assertTrue($docxDenied, 'Generic application/zip MIME for .docx must be denied when docx MIME is in upload_deny');
            $guard->assertNotDeniedByExtensionFallback('archive.zip', 'application/zip', $profile);
            $csvDenied = false;
            try {
                $guard->assertNotDeniedByExtensionFallback('report.csv', 'text/plain', $profile);
            } catch (UploadValidationException) {
                $csvDenied = true;
            }
            self::assertTrue($csvDenied, 'Generic text/plain MIME for .csv must be denied when text/csv is in upload_deny');
            $guard->assertNotDeniedByExtensionFallback('notes.txt', 'text/plain', $profile);

            // 2. ZipArchiveService::createTempZip() fast-fails when selection expands to no files
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $registry = new VolumeRegistry($provider, $storageFactory);
            $normalizer = new PathNormalizer();
            $zipSvc = new ZipArchiveService(
                volumeRegistry: $registry,
                pathNormalizer: $normalizer,
                fileSecurityGuard: $guard,
                eventDispatcher: new EventDispatcher(),
                authorizer: new FileManagerAuthorizer(null),
            );
            $zipNoFiles = false;
            try {
                $zipSvc->createTempZip($profile, ['empty_sub'], 'vol_a');
            } catch (FileManagerException) {
                $zipNoFiles = true;
            }
            self::assertTrue($zipNoFiles);

            // 3. CacheInvalidationListener: cross-volume copy skips unmodified source volume, same-root copy skips double-consume,
            //    single-file TrashRestoredEvent preserves unrelated cached folders, and FlysystemService overlap invalidates across profiles
            $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
            $quotaChecker = new StorageQuotaChecker($registry, $normalizer, $cacheManager);
            $listener = new CacheInvalidationListener($cacheManager, $normalizer, $provider, $registry, $quotaChecker);
            $volA = $registry->getVolumeForProfile($profile, 'vol_a');
            $volAAlias = $registry->getVolumeForProfile($profile, 'vol_a_alias');
            $volB = $registry->getVolumeForProfile($profile, 'vol_b');
            $scopeA = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volA, '', $profile->basePath));
            $scopeB = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volB, '', $profile->basePath));
            $treeKeyA = $normalizer->buildCanonicalKey($volA, DirectoryLister::TREE_CACHE_KEY, $profile->basePath);
            $treeKeyB = $normalizer->buildCanonicalKey($volB, DirectoryLister::TREE_CACHE_KEY, $profile->basePath);
            $unrelatedDirA = $normalizer->buildCanonicalKey($volA, 'keep_me', $profile->basePath);
            $quotaKeyA = $normalizer->buildCanonicalKey($volA, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
            $quotaDetailKeyA = $normalizer->buildCanonicalKey($volA, StorageQuotaChecker::QUOTA_DETAIL_CACHE_KEY, $profile->basePath);

            $cacheManager->put($profile, $treeKeyA, [['path' => 'src_dir']], 60, $scopeA);
            $cacheManager->put($profile, $unrelatedDirA, [['name' => 'keep.txt']], 60, $scopeA);
            $cacheManager->put($profile, $quotaKeyA, ['bytes' => 500, 'capped' => false], 60, $scopeA);
            $cacheManager->put($profile, $quotaDetailKeyA, ['folders' => []], 60, $scopeA);
            $cacheManager->put($profile, $treeKeyB, [['path' => 'dst_dir']], 60, $scopeB);

            // 3a. Cross-volume folder copy keeps source __tree_v2__, unrelated dir & quota detail intact
            $listener->onMove(new ItemMovedEvent(
                profile: $profile,
                sourceVolume: $volA,
                sourcePath: 'src_dir',
                sourceCanonicalPath: $normalizer->buildCanonicalKey($volA, 'src_dir', $profile->basePath),
                targetVolume: $volB,
                targetPath: 'copied_dir',
                targetCanonicalPath: $normalizer->buildCanonicalKey($volB, 'copied_dir', $profile->basePath),
                isFolder: true,
                isCopy: true,
            ));
            self::assertTrue($cacheManager->peek($profile, $treeKeyA, $scopeA)['hit'], 'Cross-volume copy must preserve unmodified source tree cache');
            self::assertTrue($cacheManager->peek($profile, $unrelatedDirA, $scopeA)['hit']);
            self::assertTrue($cacheManager->peek($profile, $quotaDetailKeyA, $scopeA)['hit']);
            self::assertFalse($cacheManager->peek($profile, $treeKeyB, $scopeB)['hit']);

            // 3b. Differently-named volume with same physical root does not double-consume adjusted quota flag on file copy
            $dstCanonicalSameRoot = $normalizer->buildCanonicalKey($volAAlias, 'sub/copy.txt', $profile->basePath);
            self::assertTrue($quotaChecker->adjustCachedUsedBytes($profile, 'vol_a_alias', 10, $dstCanonicalSameRoot));
            $listener->onMove(new ItemMovedEvent(
                profile: $profile,
                sourceVolume: $volA,
                sourcePath: 'orig.txt',
                sourceCanonicalPath: $normalizer->buildCanonicalKey($volA, 'orig.txt', $profile->basePath),
                targetVolume: $volAAlias,
                targetPath: 'sub/copy.txt',
                targetCanonicalPath: $dstCanonicalSameRoot,
                isFolder: false,
                isCopy: true,
            ));
            self::assertTrue($cacheManager->peek($profile, $quotaKeyA, $scopeA)['hit'], 'Same-physical-root copy must not double-consume quota adjusted flag');

            // 3c. Single-file TrashRestoredEvent preserves unrelated directory cache
            $listener->onMutate(new TrashRestoredEvent(
                profile: $profile,
                volume: $volA,
                path: 'restored.txt',
                canonicalPath: $normalizer->buildCanonicalKey($volA, 'restored.txt', $profile->basePath),
                isFolder: false,
            ));
            self::assertTrue($cacheManager->peek($profile, $unrelatedDirA, $scopeA)['hit'], 'Single-file trash restore must not wipe unrelated directory cache');

            // 3d. Shared FlysystemService backend triggers cache invalidation across profiles even when mutating profile has cache disabled
            $pNoCache = $provider->getProfile('p_nocache');
            $pFsCached = $provider->getProfile('p_fs_cached');
            $fsVolA = $registry->getVolumeForProfile($pNoCache, 'fs_a');
            $fsVolB = $registry->getVolumeForProfile($pFsCached, 'fs_b');
            $fsScopeB = $cacheManager->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($fsVolB, '', $pFsCached->basePath));
            $fsRootKeyB = $normalizer->buildCanonicalKey($fsVolB, '', $pFsCached->basePath);
            $cacheManager->put($pFsCached, $fsRootKeyB, [['name' => 'cached.txt']], 60, $fsScopeB);
            $listener->onMutate(new FileUploadedEvent($pNoCache, $fsVolA, 'new.txt', $normalizer->buildCanonicalKey($fsVolA, 'new.txt', $pNoCache->basePath), 5, 'text/plain'));
            self::assertFalse($cacheManager->peek($pFsCached, $fsRootKeyB, $fsScopeB)['hit'], 'Shared FlysystemService mutation from uncached profile must invalidate cached sibling profile');

            // 4. DirectoryLister::list() consumes request-scoped prewarmed cloud listings without a duplicate S3 listContents scan
            file_put_contents($volADir . DIRECTORY_SEPARATOR . 'cloud_item.txt', 'ok');
            $listCalls = 0;
            $countingFactory = new class($volADir, $listCalls) implements StorageFactoryInterface {
                public function __construct(
                    private string $root,
                    private int &$calls,
                ) {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    $inner = new Filesystem(new LocalFilesystemAdapter($this->root));

                    return new class($inner, $this->calls) implements FilesystemOperator {
                        public function __construct(
                            private FilesystemOperator $inner,
                            private int &$calls,
                        ) {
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

                        public function listContents(string $location, bool $deep = false): DirectoryListing
                        {
                            ++$this->calls;

                            return $this->inner->listContents($location, $deep);
                        }

                        public function lastModified(string $location): int
                        {
                            return $this->inner->lastModified($location);
                        }

                        public function fileSize(string $location): int
                        {
                            return $this->inner->fileSize($location);
                        }

                        public function mimeType(string $location): string
                        {
                            return $this->inner->mimeType($location);
                        }

                        public function visibility(string $location): string
                        {
                            return $this->inner->visibility($location);
                        }

                        public function checksum(string $location, array $config = []): string
                        {
                            return $this->inner->checksum($location, $config);
                        }

                        public function publicUrl(string $location, array $config = []): string
                        {
                            return $this->inner->publicUrl($location, $config);
                        }

                        public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                        {
                            return $this->inner->temporaryUrl($location, $expiresAt, $config);
                        }

                        public function write(string $location, string $contents, array $config = []): void
                        {
                            $this->inner->write($location, $contents, $config);
                        }

                        public function writeStream(string $location, $contents, array $config = []): void
                        {
                            $this->inner->writeStream($location, $contents, $config);
                        }

                        public function setVisibility(string $location, string $visibility): void
                        {
                            $this->inner->setVisibility($location, $visibility);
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
                }
            };
            $cloudProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['s3sim' => ['label' => 'S3 Sim', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']]],
                profiles: ['p_cloud_nc' => ['volumes' => ['s3sim'], 'cache' => ['enabled' => false], 'security' => ['voter_enabled' => false]]],
            );
            $cloudRegistry = new VolumeRegistry($cloudProvider, $countingFactory);
            $cloudLister = new DirectoryLister($cloudRegistry, $normalizer, new DirectoryCacheManager(null), new NullMetadataStorage(), $guard, authorizer: new FileManagerAuthorizer(null));
            $cloudP = $cloudProvider->getProfile('p_cloud_nc');
            $cloudV = $cloudRegistry->getVolumeForProfile($cloudP, 's3sim');
            $cloudLister->listFullTree($cloudP, 's3sim');
            self::assertSame(1, $listCalls);
            self::assertTrue($cloudLister->wasDirectoryPrewarmedInRequest($cloudP, $cloudV, ''));
            $listingFromMemo = $cloudLister->list($cloudP, 's3sim', '');
            self::assertSame(1, $listCalls, 'list() must consume requestCloudDirEntries without issuing a 2nd cloud listContents scan');
            self::assertSame(2, $listingFromMemo->total);

            // 5. BrowserComponent SSR & ThumbnailController fallback exception guard source checks
            $browserCompSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Twig' . DIRECTORY_SEPARATOR . 'Components' . DIRECTORY_SEPARATOR . 'BrowserComponent.php');
            self::assertStringContainsString('typeFilter: $this->typeFilter,', $browserCompSrc);
            self::assertStringContainsString('if (!$full->serverPaginated)', $browserCompSrc);
            $thumbCtrlSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Controller' . DIRECTORY_SEPARATOR . 'ThumbnailController.php');
            self::assertMatchesRegularExpression(
                '/if \(\$fallbackFile === null\) \{\s*try \{\s*\$resolvedFallback = \$this->resolveOrStreamBoundedSourceFile\([\s\S]*?\} catch \(FileManagerException \$e\) \{[\s\S]*?\} catch \(FilesystemException\|RuntimeException \$e\) \{/',
                $thumbCtrlSrc,
                'ThumbnailController fallbackFile===null path must classify storage/cloud exceptions into 503',
            );
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep48SecurityEpochCloudReuseCliAndVoterCountRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_s48_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        try {
            $guard = new FileSecurityGuard();
            $normalizer = new PathNormalizer();

            // 1. Active-MIME extension bypasses under 0-byte, unmapped finfo, and unknown client MIMEs must be rejected
            foreach (['app.jsm', 'mod.es', 'mod.ecma', 'schema.xsd', 'schema.rng', 'onto.rdfs', 'app.wsgi', 'lib.pm', 'script.perl', 'ext.so', 'flash.spl', 'track.gpx'] as $activeFile) {
                foreach (['application/x-empty', 'inode/x-empty', 'text/x-c++', 'application/x-madeup', ''] as $sniffed) {
                    $denied = false;
                    try {
                        $guard->assertMimeMatchesExtension($activeFile, $sniffed);
                    } catch (UploadValidationException) {
                        $denied = true;
                    }
                    self::assertTrue($denied, sprintf('Expected active extension "%s" to be denied with sniffed MIME "%s"', $activeFile, $sniffed));
                }
            }
            // Legitimate double extension with .es language tag stays allowed
            $guard->assertMimeMatchesExtension('brochure.es.pdf', 'application/pdf');

            $mediaProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $workDir . DIRECTORY_SEPARATOR . 'local']],
                profiles: [
                    'deny_multi' => [
                        'volumes' => ['local'],
                        'upload_deny' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'video/mp4', 'application/gzip', 'text/x-sql'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                        'cache' => ['enabled' => false],
                    ],
                ],
            );
            $denyProfile = $mediaProvider->getProfile('deny_multi');

            // 2. assertNotDeniedByExtensionFallback blocks empty/unknown fallback MIMEs and multi-MIME siblings
            foreach ([
                ['doc.docx', 'application/x-empty'],
                ['doc.docx', 'application/x-madeup'],
                ['clip.mp4', 'application/octet-stream'],
                ['dump.gz', 'application/octet-stream'],
                ['query.sql', 'text/plain'],
            ] as [$name, $mime]) {
                $threw = false;
                try {
                    $guard->assertNotDeniedByExtensionFallback($name, $mime, $denyProfile);
                } catch (UploadValidationException) {
                    $threw = true;
                }
                self::assertTrue($threw, sprintf('Expected assertNotDeniedByExtensionFallback to reject "%s" ("%s")', $name, $mime));
            }

            // 3. PresignedUploadService::resolveAndValidateMime rejects denied multi-MIME siblings under null or sibling clientMime
            $presignRef = new ReflectionMethod(PresignedUploadService::class, 'resolveAndValidateMime');
            $presignSvc = (new ReflectionClass(PresignedUploadService::class))->newInstanceWithoutConstructor();
            $secProp = new ReflectionProperty(PresignedUploadService::class, 'securityGuard');
            $secProp->setValue($presignSvc, $guard);
            foreach ([
                ['clip.mp4', null],
                ['clip.mp4', 'application/mp4'],
                ['dump.gz', 'application/x-gzip'],
            ] as [$name, $clientMime]) {
                $threw = false;
                try {
                    $presignRef->invoke($presignSvc, $denyProfile, $name, $clientMime);
                } catch (UploadValidationException) {
                    $threw = true;
                }
                self::assertTrue($threw, sprintf('Expected PresignedUploadService to deny "%s" (clientMime=%s)', $name, $clientMime ?? 'null'));
            }

            // 4. FileOperationsService::validateExtensionChangeSecurity & cloud assertTargetDirectoryAccessible guards
            $cloudProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['s3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']]],
                profiles: [
                    'cloud_sec' => [
                        'volumes' => ['s3'],
                        'ignore_dot_files' => false,
                        'upload_deny' => ['video/mp4'],
                        'naming' => ['allow_extension_change' => true],
                        'security' => ['voter_enabled' => true, 'csrf_protection' => false],
                        'cache' => ['enabled' => false],
                    ],
                ],
            );
            $cloudSecProfile = $cloudProvider->getProfile('cloud_sec');
            $cloudVol = $cloudProvider->getVolume('s3');
            $s3BackDir = $workDir . DIRECTORY_SEPARATOR . 's3_sec_back';
            mkdir($s3BackDir . DIRECTORY_SEPARATOR . 'allowed_sub', 0775, true);
            file_put_contents($s3BackDir . DIRECTORY_SEPARATOR . 'empty.bin', '');
            $s3Fs = new Filesystem(new LocalFilesystemAdapter($s3BackDir));
            $denyRootAuthorizer = new FileManagerAuthorizer(new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::CREATE_FOLDER) {
                        return $subject->path === 'allowed_sub' || str_starts_with($subject->path, 'allowed_sub/');
                    }

                    return true;
                }
            }, true);
            $defaultStorageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $cloudReg = new VolumeRegistry($cloudProvider, $defaultStorageFactory);
            $cloudDisp = new EventDispatcher();
            $fileOps = new FileOperationsService(
                volumeRegistry: $cloudReg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: new TrashManager($cloudReg, $normalizer, $cloudDisp),
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $cloudDisp,
                fileSecurityGuard: $guard,
                authorizer: $denyRootAuthorizer,
            );
            $valExtRef = new ReflectionMethod(FileOperationsService::class, 'validateExtensionChangeSecurity');
            foreach (['empty.jsm', 'clip.mp4'] as $badRenameTarget) {
                $threw = false;
                try {
                    $valExtRef->invoke($fileOps, $s3Fs, $cloudSecProfile, 'empty.bin', $badRenameTarget);
                } catch (UploadValidationException) {
                    $threw = true;
                }
                self::assertTrue($threw, sprintf('Expected validateExtensionChangeSecurity to reject rename to "%s"', $badRenameTarget));
            }
            $targetDirRef = new ReflectionMethod(FileOperationsService::class, 'assertTargetDirectoryAccessible');
            foreach (['.git', 'new_top_dir'] as $blockedTargetDir) {
                $threw = false;
                try {
                    $targetDirRef->invoke($fileOps, $cloudSecProfile, $cloudVol, $s3Fs, $blockedTargetDir);
                } catch (FileManagerException|AccessDeniedException) {
                    $threw = true;
                }
                self::assertTrue($threw, sprintf('Expected cloud assertTargetDirectoryAccessible to reject "%s"', $blockedTargetDir));
            }
            // Existing allowed subfolder permits nested implicit folder creation even when root denies CREATE_FOLDER
            $targetDirRef->invoke($fileOps, $cloudSecProfile, $cloudVol, $s3Fs, 'allowed_sub/nested');

            // 5. Cloud cache.enabled=false still bumps in-request invalidationEpoch across same-request mutations
            $cloudLiveDir = $workDir . DIRECTORY_SEPARATOR . 's3_live';
            mkdir($cloudLiveDir . DIRECTORY_SEPARATOR . 'sub', 0775, true);
            file_put_contents($cloudLiveDir . DIRECTORY_SEPARATOR . 'initial.txt', 'a');
            $listCalls = 0;
            $countingFactory = new class($cloudLiveDir, $listCalls) implements StorageFactoryInterface {
                public function __construct(
                    private string $root,
                    private int &$calls,
                ) {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    $inner = new Filesystem(new LocalFilesystemAdapter($this->root));

                    return new class($inner, $this->calls) implements FilesystemOperator {
                        public function __construct(
                            private FilesystemOperator $inner,
                            private int &$calls,
                        ) {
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

                        public function listContents(string $location, bool $deep = false): DirectoryListing
                        {
                            ++$this->calls;

                            return $this->inner->listContents($location, $deep);
                        }

                        public function lastModified(string $location): int
                        {
                            return $this->inner->lastModified($location);
                        }

                        public function fileSize(string $location): int
                        {
                            return $this->inner->fileSize($location);
                        }

                        public function mimeType(string $location): string
                        {
                            return $this->inner->mimeType($location);
                        }

                        public function visibility(string $location): string
                        {
                            return $this->inner->visibility($location);
                        }

                        public function checksum(string $location, array $config = []): string
                        {
                            return $this->inner->checksum($location, $config);
                        }

                        public function publicUrl(string $location, array $config = []): string
                        {
                            return $this->inner->publicUrl($location, $config);
                        }

                        public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                        {
                            return $this->inner->temporaryUrl($location, $expiresAt, $config);
                        }

                        public function write(string $location, string $contents, array $config = []): void
                        {
                            $this->inner->write($location, $contents, $config);
                        }

                        public function writeStream(string $location, $contents, array $config = []): void
                        {
                            $this->inner->writeStream($location, $contents, $config);
                        }

                        public function setVisibility(string $location, string $visibility): void
                        {
                            $this->inner->setVisibility($location, $visibility);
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
                }
            };
            $ncProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['s3live' => ['label' => 'S3 Live', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']]],
                profiles: ['nc' => ['volumes' => ['s3live'], 'cache' => ['enabled' => false], 'security' => ['voter_enabled' => false]]],
            );
            $ncRegistry = new VolumeRegistry($ncProvider, $countingFactory);
            $ncCache = new DirectoryCacheManager(null);
            $ncLister = new DirectoryLister($ncRegistry, $normalizer, $ncCache, new NullMetadataStorage(), $guard, authorizer: new FileManagerAuthorizer(null));
            $ncListener = new CacheInvalidationListener($ncCache, $normalizer, $ncProvider, $ncRegistry);
            $ncP = $ncProvider->getProfile('nc');
            $ncV = $ncRegistry->getVolumeForProfile($ncP, 's3live');
            $ncLister->listFullTree($ncP, 's3live');
            self::assertSame(1, $listCalls);
            // Force refresh list with treeAlreadyRefreshed=true preserves refreshed tree across dir invalidation (1 dir list + 0 extra full-tree scan!)
            $ncLister->list($ncP, 's3live', '', forceRefresh: true, treeAlreadyRefreshed: true);
            self::assertSame(2, $listCalls, '?refresh=1&includeTree=1 must reuse freshly scanned cloud tree without a 2nd full-tree S3 scan');

            // Mutation in same request bumps requestMemoEpoch (not cache-pool invalidationEpoch) even when cache.enabled=false
            file_put_contents($cloudLiveDir . DIRECTORY_SEPARATOR . 'added_later.txt', 'b');
            $epochBeforeMutate = $ncCache->getInvalidationEpoch();
            $ncListener->onMutate(new FileUploadedEvent($ncP, $ncV, 'added_later.txt', $normalizer->buildCanonicalKey($ncV, 'added_later.txt', $ncP->basePath), 1, 'text/plain'));
            self::assertSame($epochBeforeMutate, $ncCache->getInvalidationEpoch(), 'Disabled-cache mutation must perform 0 cache-pool invalidations');
            $afterUpload = $ncLister->list($ncP, 's3live', '');
            self::assertGreaterThan(2, $listCalls, 'Same-request mutation with cache.enabled=false must bump request memo epoch and re-scan');
            $names = array_map(static fn ($item): string => $item->name, $afterUpload->items);
            self::assertContains('added_later.txt', $names);

            // 6. DetectExternalVotersPass keeps CacheInvalidationListener for cloud cache.enabled=false & wires $hasExternalVoters
            $container = new ContainerBuilder(new EnvPlaceholderParameterBag());
            $container->setParameter('liveux_file_manager.defaults', ['cache' => ['enabled' => false]]);
            $container->setParameter('liveux_file_manager.volumes', ['s3live' => ['driver' => 'AwsS3']]);
            $container->setParameter('liveux_file_manager.profiles', ['nc' => ['volumes' => ['s3live'], 'cache' => ['enabled' => false]]]);
            $container->setParameter('liveux_file_manager.audit_log_enabled', false);
            $container->setAlias(ConfigProviderInterface::class, YamlConfigProvider::class);
            $container->setDefinition(YamlConfigProvider::class, new Definition(YamlConfigProvider::class));
            $container->setDefinition(CacheInvalidationListener::class, (new Definition(CacheInvalidationListener::class))->addTag('kernel.event_subscriber'));
            (new DetectExternalVotersPass())->process($container);
            self::assertTrue($container->getDefinition(CacheInvalidationListener::class)->hasTag('kernel.event_subscriber'));

            // 7. File-only rename invalidates __tree_v2__ when hasExternalVoters=true & show_folder_item_count=true
            $extVoterDir = $workDir . DIRECTORY_SEPARATOR . 'ext_voter';
            mkdir($extVoterDir, 0775, true);
            $vProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['ev' => ['label' => 'EV', 'driver' => 'LocalFileSystem', 'path' => $extVoterDir, 'cache_ttl' => 60]],
                profiles: ['evp' => ['volumes' => ['ev'], 'cache' => ['enabled' => true], 'ui' => ['show_folder_item_count' => true]]],
            );
            $evRegistry = new VolumeRegistry($vProvider, $defaultStorageFactory);
            $evCache = new DirectoryCacheManager(new ArrayAdapter());
            $evListener = new CacheInvalidationListener($evCache, $normalizer, $vProvider, $evRegistry, hasExternalVoters: true);
            $evP = $vProvider->getProfile('evp');
            $evV = $evRegistry->getVolumeForProfile($evP, 'ev');
            $evScope = $evCache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($evV, '', $evP->basePath));
            $evTreeKey = $normalizer->buildCanonicalKey($evV, DirectoryLister::TREE_CACHE_KEY, $evP->basePath);
            $evCache->put($evP, $evTreeKey, [['path' => 'docs']], 60, $evScope);
            $evListener->onMutate(new ItemRenamedEvent(
                profile: $evP,
                volume: $evV,
                oldPath: 'docs/old.pdf',
                newPath: 'docs/new.pdf',
                oldCanonicalPath: $normalizer->buildCanonicalKey($evV, 'docs/old.pdf', $evP->basePath),
                newCanonicalPath: $normalizer->buildCanonicalKey($evV, 'docs/new.pdf', $evP->basePath),
                isFolder: false,
            ));
            self::assertFalse($evCache->peek($evP, $evTreeKey, $evScope)['hit'], 'File-only rename must invalidate __tree_v2__ when external voters filter directFileNames');

            // 8. EnrichMetadataCommand deduplicates shared physical volumes across profiles
            $sharedAiDir = $workDir . DIRECTORY_SEPARATOR . 'shared_ai';
            mkdir($sharedAiDir, 0775, true);
            file_put_contents($sharedAiDir . DIRECTORY_SEPARATOR . 'hello.txt', 'hello world');
            $aiProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'json']],
                volumes: ['shared' => ['label' => 'Shared', 'driver' => 'LocalFileSystem', 'path' => $sharedAiDir, 'private' => false]],
                profiles: [
                    'ai_one' => ['volumes' => ['shared'], 'ai' => ['enabled' => true, 'block_private_volumes' => false]],
                    'ai_two' => ['volumes' => ['shared'], 'ai' => ['enabled' => true, 'block_private_volumes' => false]],
                ],
            );
            $aiCalls = 0;
            $enricher = new class($aiCalls) implements AssetEnricherInterface {
                public function __construct(private int &$calls)
                {
                }

                public function supports(string $mimeType): bool
                {
                    return $mimeType === 'text/plain';
                }

                /**
                 * @param array<string, mixed> $context
                 */
                public function enrich(
                    string $localFilePath,
                    string $mimeType,
                    string $locale = 'en',
                    array $context = [],
                ): AssetEnrichmentResult {
                    ++$this->calls;

                    return new AssetEnrichmentResult(alt: 'Alt', title: 'Title', caption: 'Cap', tags: ['tag1']);
                }
            };
            $aiRegistry = new VolumeRegistry($aiProvider, $defaultStorageFactory);
            $aiMeta = new JsonFileMetadataStorage($workDir . DIRECTORY_SEPARATOR . 'ai_meta.json');
            $aiScanner = new ProfileFileScanner($aiProvider, $aiRegistry, $normalizer, $guard);
            $aiEnrichSvc = new AssetEnrichmentService(
                volumeRegistry: $aiRegistry,
                pathNormalizer: $normalizer,
                metadataStorage: $aiMeta,
                cacheManager: new DirectoryCacheManager(null),
                enricher: $enricher,
                fileSecurityGuard: $guard,
                authorizer: new FileManagerAuthorizer(null),
            );
            $aiCmd = new EnrichMetadataCommand($aiScanner, $aiEnrichSvc, $aiMeta);
            $aiExit = $aiCmd->run(new ArrayInput(['--force' => true]), new BufferedOutput());
            self::assertSame(0, $aiExit);
            self::assertSame(1, $aiCalls, 'file-manager:ai:enrich must process shared physical volume once across all profiles');
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep49SecurityMultiMimeLeadingDotTrashMetadataAndClearCacheRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_s49_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);

        try {
            $guard = new FileSecurityGuard();
            $normalizer = new PathNormalizer();
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());

            // 1. Multi-MIME exact upload_deny aliases & cross-type wildcard safety + leading-dot active-MIME blocking
            $localDir = $workDir . DIRECTORY_SEPARATOR . 'local';
            mkdir($localDir, 0775, true);
            $provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'json']],
                volumes: [
                    'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir, 'cache_ttl' => 60],
                    's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
                ],
                profiles: [
                    'multi_deny' => [
                        'volumes' => ['local'],
                        'ignore_dot_files' => false,
                        'upload_allow' => ['image/*', 'application/pdf', 'video/*'],
                        'upload_deny' => ['image/bmp', 'audio/wav', 'application/x-zip-compressed', 'image/gif'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                    'wildcard_image_deny' => [
                        'volumes' => ['local'],
                        'ignore_dot_files' => false,
                        'upload_allow' => ['application/pdf', 'video/*'],
                        'upload_deny' => ['image/*'],
                        'naming' => ['allow_extension_change' => true],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                    'cloud_sub_create' => [
                        'volumes' => ['s3'],
                        'security' => ['voter_enabled' => true, 'csrf_protection' => false],
                    ],
                ],
            );

            $multiDenyProfile = $provider->getProfile('multi_deny');
            $wildcardImgProfile = $provider->getProfile('wildcard_image_deny');

            // Exact sibling aliases blocked under wildcard upload_allow + exact upload_deny
            foreach ([
                ['sample.bmp', 'image/x-ms-bmp'],
                ['sound.wav', 'audio/x-wav'],
                ['pack.zip', 'application/zip'],
                ['.bmp', 'image/x-ms-bmp'],
            ] as [$name, $mime]) {
                $denied = false;
                try {
                    $guard->assertNotDeniedByExtensionFallback($name, $mime, $multiDenyProfile);
                } catch (UploadValidationException) {
                    $denied = true;
                }
                self::assertTrue($denied, sprintf('Expected exact multi-MIME alias "%s" ("%s") to be denied', $name, $mime));
            }
            // Cross-type wildcard upload_deny:['image/*'] must NOT block report.pdf (application/pdf)
            $guard->assertNotDeniedByExtensionFallback('report.pdf', 'application/pdf', $wildcardImgProfile);

            // Leading-dot active-MIME filenames blocked when ignore_dot_files=false
            foreach (['.jsm', '.es', '..wsgi', '.pm', '.spl'] as $dotActive) {
                $denied = false;
                try {
                    $guard->assertMimeMatchesExtension($dotActive, 'text/plain');
                } catch (UploadValidationException) {
                    $denied = true;
                }
                self::assertTrue($denied, sprintf('Expected leading-dot active filename "%s" to be denied', $dotActive));
            }

            // PresignedUploadService::resolveAndValidateMime rejects exact multi-MIME deny even with wildcard upload_allow
            $presignRef = new ReflectionMethod(PresignedUploadService::class, 'resolveAndValidateMime');
            $presignSvc = (new ReflectionClass(PresignedUploadService::class))->newInstanceWithoutConstructor();
            $secProp = new ReflectionProperty(PresignedUploadService::class, 'securityGuard');
            $secProp->setValue($presignSvc, $guard);
            foreach ([null, 'image/x-ms-bmp'] as $clientMime) {
                $denied = false;
                try {
                    $presignRef->invoke($presignSvc, $multiDenyProfile, 'photo.bmp', $clientMime);
                } catch (UploadValidationException) {
                    $denied = true;
                }
                self::assertTrue($denied, 'PresignedUploadService must reject .bmp when image/bmp is in upload_deny even under image/* upload_allow');
            }

            // 2. Cloud assertTargetDirectoryAccessible rejects intermediate denied ancestor & validateExtensionChangeSecurity allows valid video/pdf renames
            $cloudCreateProfile = $provider->getProfile('cloud_sub_create');
            $s3Vol = $provider->getVolume('s3');
            $s3RootDir = $workDir . DIRECTORY_SEPARATOR . 's3_back';
            mkdir($s3RootDir . DIRECTORY_SEPARATOR . 'a', 0775, true);
            $s3Fs = new Filesystem(new LocalFilesystemAdapter($s3RootDir));
            $intermediateDenyAuth = new FileManagerAuthorizer(new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::CREATE_FOLDER) {
                        return $subject->path !== 'a/locked';
                    }

                    return true;
                }
            }, true);
            $cloudReg = new VolumeRegistry($provider, $storageFactory);
            $disp = new EventDispatcher();
            $ops = new FileOperationsService(
                volumeRegistry: $cloudReg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: new TrashManager($cloudReg, $normalizer, $disp),
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $disp,
                fileSecurityGuard: $guard,
                authorizer: $intermediateDenyAuth,
            );
            $targetDirRef = new ReflectionMethod(FileOperationsService::class, 'assertTargetDirectoryAccessible');
            $blockedIntermediate = false;
            try {
                $targetDirRef->invoke($ops, $cloudCreateProfile, $s3Vol, $s3Fs, 'a/locked/child/leaf');
            } catch (AccessDeniedException) {
                $blockedIntermediate = true;
            }
            self::assertTrue($blockedIntermediate, 'Cloud assertTargetDirectoryAccessible must check CREATE_FOLDER across intermediate ancestors');

            file_put_contents($s3RootDir . DIRECTORY_SEPARATOR . 'raw.bin', '%PDF-1.4');
            $valExtRef = new ReflectionMethod(FileOperationsService::class, 'validateExtensionChangeSecurity');
            // Empty/stream sniff -> .pdf allowed under upload_allow:['application/pdf'] & upload_deny:['image/*']
            $valExtRef->invoke($ops, $s3Fs, $wildcardImgProfile, 'raw.bin', 'doc.pdf');

            // 3. ShareLinkService throws errors.file_not_found on empty path & ImageEditorController rejects mismatch BEFORE decode
            $signer = new UriSigner('test-secret-key-49');
            $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
            $shareSvc = new ShareLinkService(
                volumeRegistry: $cloudReg,
                pathNormalizer: $normalizer,
                urlGenerator: $urlGenerator,
                uriSigner: $signer,
                fileSecurityGuard: $guard,
                authorizer: new FileManagerAuthorizer(null),
            );
            $shareProfile = (new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir]],
                profiles: ['sp' => ['volumes' => ['local'], 'share' => ['enabled' => true], 'security' => ['voter_enabled' => false]]],
            ))->getProfile('sp');
            $shareErrKey = null;
            try {
                $shareSvc->createSignedUrl($shareProfile, '');
            } catch (FileManagerException $e) {
                $shareErrKey = $e->getTranslationKey();
            }
            self::assertSame('errors.file_not_found', $shareErrKey);

            $imgCtrl = (new ReflectionClass(ImageEditorController::class))->newInstanceWithoutConstructor();
            $beforeDecodeRef = new ReflectionMethod(ImageEditorController::class, 'assertOverwriteAllowedBeforeDecode');
            $localVol = $cloudReg->getVolumeForProfile($multiDenyProfile, 'local');
            $mismatchRejected = false;
            try {
                $beforeDecodeRef->invoke($imgCtrl, $multiDenyProfile, $localVol, 'photo.jpg', 'image/png');
            } catch (FileManagerException $e) {
                $mismatchRejected = $e->getTranslationKey() === 'errors.overwrite_format_mismatch';
            }
            self::assertTrue($mismatchRejected);

            // 4. DirectoryLister::loadCachedRawTree refuses __tree_v2__ refresh without root CLEAR_CACHE & ApiController gates fallback root tree
            mkdir($localDir . DIRECTORY_SEPARATOR . 'sub', 0775, true);
            $cachePool = new ArrayAdapter();
            $cacheMgr = new DirectoryCacheManager($cachePool);
            $subClearAuth = new FileManagerAuthorizer(new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::CLEAR_CACHE) {
                        return $subject->path === 'sub';
                    }

                    return true;
                }
            }, true);
            $voterCacheProv = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir, 'cache_ttl' => 60]],
                profiles: ['vp' => ['volumes' => ['local'], 'cache' => ['enabled' => true], 'security' => ['voter_enabled' => true]]],
            );
            $vp = $voterCacheProv->getProfile('vp');
            $vReg = new VolumeRegistry($voterCacheProv, $storageFactory);
            $vl = $vReg->getVolumeForProfile($vp, 'local');
            $vScope = $cacheMgr->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($vl, '', $vp->basePath));
            $treeKey = $normalizer->buildCanonicalKey($vl, DirectoryLister::TREE_CACHE_KEY, $vp->basePath);
            $sentinelTree = [[
                'name' => 'sub',
                'path' => 'sub',
                'parent' => '',
                'canonicalPath' => $normalizer->buildCanonicalKey($vl, 'sub', $vp->basePath),
                'depth' => 1,
                'directFileCount' => 0,
                'directItemCount' => 0,
                'recursiveFileCount' => 0,
            ]];
            $cacheMgr->put($vp, $treeKey, $sentinelTree, 60, $vScope);
            $lister = new DirectoryLister($vReg, $normalizer, $cacheMgr, new NullMetadataStorage(), $guard, authorizer: $subClearAuth);
            $loadTreeRef = new ReflectionMethod(DirectoryLister::class, 'loadCachedRawTree');
            $loadTreeRef->invoke($lister, $vp, $vl, true);
            self::assertTrue($cacheMgr->peek($vp, $treeKey, $vScope)['hit'], 'Subfolder CLEAR_CACHE must NOT invalidate root __tree_v2__ when root CLEAR_CACHE is denied');

            // 5. TrashManager protects orphans on FIFO eviction + preserves metadata of earlier batch items during FIFO eviction
            $trashMetaFile = $workDir . DIRECTORY_SEPARATOR . 'trash_meta.json';
            $trashMeta = new JsonFileMetadataStorage($trashMetaFile);
            $trashVolDir = $workDir . DIRECTORY_SEPARATOR . 'tvol';
            mkdir($trashVolDir, 0775, true);
            file_put_contents($trashVolDir . DIRECTORY_SEPARATOR . 'a.txt', 'aaaaaa');
            file_put_contents($trashVolDir . DIRECTORY_SEPARATOR . 'b.txt', 'bbbbbb');
            $trashProv = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'json']],
                volumes: ['tvol' => ['label' => 'TVol', 'driver' => 'LocalFileSystem', 'path' => $trashVolDir]],
                profiles: [
                    'tp' => ['volumes' => ['tvol'], 'trash' => ['enabled' => true, 'max_size' => '12B'], 'security' => ['voter_enabled' => false]],
                    'tp_v' => ['volumes' => ['tvol'], 'trash' => ['enabled' => true, 'max_size' => '12B'], 'security' => ['voter_enabled' => true]],
                ],
            );
            $tp = $trashProv->getProfile('tp');
            $tpVoter = $trashProv->getProfile('tp_v');
            $tReg = new VolumeRegistry($trashProv, $storageFactory);
            $tDisp = new EventDispatcher();
            $tMetaListener = new MetadataSyncListener(metadataStorage: $trashMeta, volumeRegistry: $tReg);
            $tDisp->addSubscriber($tMetaListener);
            $tMgr = new TrashManager($tReg, $normalizer, $tDisp, $guard, null, null, null, $storageFactory, $trashMeta, authorizer: new FileManagerAuthorizer(null));
            $canEvictRef = new ReflectionMethod(TrashManager::class, 'canEvictTrashEntry');
            $localTVolFs = $tReg->getFilesystem($tp, 'tvol');
            self::assertFalse(
                $canEvictRef->invoke($tMgr, $localTVolFs, '.trash', $tpVoter, 'tvol', new TrashEntry('old_o', 'x.txt', 'x.txt', 'tvol', false, 6, time(), null, true)),
                'canEvictTrashEntry must return false for orphan entries when voter is enabled',
            );

            // Seed old trash entry sharing originalPath 'a.txt' so item b.txt triggers FIFO eviction of old_a
            mkdir($trashVolDir . DIRECTORY_SEPARATOR . '.trash' . DIRECTORY_SEPARATOR . '20260101000000_aaaaaa', 0775, true);
            file_put_contents($trashVolDir . DIRECTORY_SEPARATOR . '.trash' . DIRECTORY_SEPARATOR . '20260101000000_aaaaaa' . DIRECTORY_SEPARATOR . 'a.txt', '123456');
            file_put_contents($trashVolDir . DIRECTORY_SEPARATOR . '.trash' . DIRECTORY_SEPARATOR . '20260101000000_aaaaaa' . DIRECTORY_SEPARATOR . '.meta.json', json_encode([
                'id' => '20260101000000_aaaaaa',
                'name' => 'a.txt',
                'original_path' => 'a.txt',
                'volume' => 'tvol',
                'is_folder' => false,
                'size' => 6,
                'deleted_at' => 1000,
            ], JSON_THROW_ON_ERROR));
            $tVol = $tReg->getVolumeForProfile($tp, 'tvol');
            $trashMeta->save($normalizer->buildCanonicalKey($tVol, 'a.txt', $tp->basePath), new FolderMetadata(title: 'Keep A Meta'));
            $tOps = new FileOperationsService($tReg, $normalizer, new FilenameNormalizer(), $tMgr, $trashMeta, $tDisp, null, $guard, authorizer: new FileManagerAuthorizer(null));
            $tOps->deleteBatch($tp, ['a.txt', 'b.txt'], 'tvol');
            $newATrash = array_values(array_filter($tMgr->listTrash($tp, 'tvol'), static fn (TrashEntry $e): bool => $e->originalPath === 'a.txt'));
            self::assertCount(1, $newATrash);
            self::assertSame('Keep A Meta', $trashMeta->get($normalizer->buildCanonicalKey($tVol, '__trash_meta__/' . $newATrash[0]->id, $tp->basePath))->title);

            // 6. MetadataSyncListener skips collectExistingTargetPaths when childPathsScanned=true & childPaths=[]
            $copyDir = $workDir . DIRECTORY_SEPARATOR . 'copy_scan';
            mkdir($copyDir . DIRECTORY_SEPARATOR . 'dst_empty', 0775, true);
            $metaSpy = new JsonFileMetadataStorage($workDir . DIRECTORY_SEPARATOR . 'copy_meta.json');
            $metaSpy->save('s3::src_f', new FolderMetadata(color: '#112233'));
            $metaSpy->save('s3::src_f/secret.txt', new FolderMetadata(title: 'Hidden'));
            $cListener = new MetadataSyncListener(metadataStorage: $metaSpy, volumeRegistry: $cloudReg);
            $cListener->onItemMoved(new ItemMovedEvent(
                profile: $multiDenyProfile,
                sourceVolume: $s3Vol,
                sourcePath: 'src_f',
                sourceCanonicalPath: 's3::src_f',
                targetVolume: $s3Vol,
                targetPath: 'dst_empty',
                targetCanonicalPath: 's3::dst_empty',
                isFolder: true,
                isCopy: true,
                childPaths: [],
                childPathsScanned: true,
            ));
            self::assertSame('#112233', $metaSpy->get('s3::dst_empty')->color);
            self::assertTrue($metaSpy->get('s3::dst_empty/secret.txt')->isEmpty());
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep50SvgExtensionChangePolicyBypassSniffingAndDeadKeyRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep50';
        $volDir = $workDir . DIRECTORY_SEPARATOR . 'vol';
        mkdir($volDir, 0775, true);

        try {
            $localFs = new Filesystem(new LocalFilesystemAdapter($volDir));
            $storageFactory = new class($localFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };

            $provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $volDir],
                ],
                profiles: [
                    'deny_img_raw_svg' => [
                        'volumes' => ['local'],
                        'naming' => ['allow_extension_change' => true],
                        'upload_deny' => ['image/*'],
                        'security' => ['voter_enabled' => false, 'sanitize_svg' => false],
                    ],
                    'allow_text_only' => [
                        'volumes' => ['local'],
                        'naming' => ['allow_extension_change' => true],
                        'upload_allow' => ['text/plain', 'text/xml'],
                        'security' => ['voter_enabled' => false, 'sanitize_svg' => false],
                    ],
                    'allow_svg_and_text' => [
                        'volumes' => ['local'],
                        'naming' => ['allow_extension_change' => true],
                        'upload_allow' => ['image/svg+xml', 'text/plain', 'text/xml'],
                        'security' => ['voter_enabled' => false, 'sanitize_svg' => true],
                    ],
                    'allow_svg_only' => [
                        'volumes' => ['local'],
                        'naming' => ['allow_extension_change' => true],
                        'upload_allow' => ['image/svg+xml'],
                        'security' => ['voter_enabled' => false, 'sanitize_svg' => true],
                    ],
                ],
            );

            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $registry = new VolumeRegistry($provider, $storageFactory);
            $disp = new EventDispatcher();
            $ops = new FileOperationsService(
                volumeRegistry: $registry,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: new TrashManager($registry, $normalizer, $disp),
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $disp,
                fileSecurityGuard: $guard,
                authorizer: new FileManagerAuthorizer(null),
            );

            // 1. Wildcard upload_deny: ['image/*'] blocks .xml -> .svg rename and clone even with >64 KiB leading whitespace before <svg>
            file_put_contents($volDir . DIRECTORY_SEPARATOR . 'doc.xml', '<?xml version="1.0"?><root/>');
            file_put_contents(
                $volDir . DIRECTORY_SEPARATOR . 'padded.xml',
                '<?xml version="1.0"?>' . str_repeat(' ', 70000) . '<svg xmlns="http://www.w3.org/2000/svg"/>',
            );
            $denyImgProfile = $provider->getProfile('deny_img_raw_svg');

            $renameDenied = null;
            try {
                $ops->rename($denyImgProfile, 'doc.xml', 'doc.svg', 'local');
            } catch (UploadValidationException $e) {
                $renameDenied = $e->getTranslationKey();
            }
            self::assertSame('errors.upload_mime_denied', $renameDenied);

            $cloneDenied = null;
            try {
                $ops->cloneItem($denyImgProfile, 'padded.xml', 'padded.svg', 'local');
            } catch (UploadValidationException $e) {
                $cloneDenied = $e->getTranslationKey();
            }
            self::assertSame('errors.upload_mime_denied', $cloneDenied);

            // 2. upload_allow: ['text/plain', 'text/xml'] blocks .txt / .xml -> .svg rename
            file_put_contents($volDir . DIRECTORY_SEPARATOR . 'note.txt', 'hello plain text');
            $allowTextProfile = $provider->getProfile('allow_text_only');
            foreach (['note.txt' => 'note.svg', 'doc.xml' => 'doc2.svg'] as $src => $dst) {
                $notAllowedKey = null;
                try {
                    $ops->rename($allowTextProfile, $src, $dst, 'local');
                } catch (UploadValidationException $e) {
                    $notAllowedKey = $e->getTranslationKey();
                }
                self::assertSame('errors.upload_mime_not_allowed', $notAllowedKey, sprintf('Renaming %s -> %s must require image/svg+xml in upload_allow', $src, $dst));
            }

            // 3. >64 KiB padded SVG cannot be disguised by renaming .svg -> .txt or .dat
            file_put_contents(
                $volDir . DIRECTORY_SEPARATOR . 'icon.svg',
                str_repeat(' ', 70000) . '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>',
            );
            $allowSvgTextProfile = $provider->getProfile('allow_svg_and_text');
            foreach (['icon.txt', 'icon.dat'] as $disguiseTarget) {
                $mismatchKey = null;
                try {
                    $ops->rename($allowSvgTextProfile, 'icon.svg', $disguiseTarget, 'local');
                } catch (UploadValidationException $e) {
                    $mismatchKey = $e->getTranslationKey();
                }
                self::assertSame('errors.extension_mime_mismatch', $mismatchKey, sprintf('Padded SVG must not rename to %s', $disguiseTarget));
            }

            // 4. Valid SVG stored as .xml CAN still be renamed to .svg when image/svg+xml is allowed, while binary application/octet-stream cannot
            file_put_contents($volDir . DIRECTORY_SEPARATOR . 'vec.xml', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>');
            file_put_contents($volDir . DIRECTORY_SEPARATOR . 'bin.dat', "\x00\x01\x02\x03\x04\x05\x06\x07");
            $allowSvgOnlyProfile = $provider->getProfile('allow_svg_only');
            $renamed = $ops->rename($allowSvgOnlyProfile, 'vec.xml', 'vec.svg', 'local');
            self::assertSame('vec.svg', $renamed);
            self::assertFileExists($volDir . DIRECTORY_SEPARATOR . 'vec.svg');

            $binMismatch = null;
            try {
                $ops->rename($allowSvgOnlyProfile, 'bin.dat', 'bin.svg', 'local');
            } catch (UploadValidationException $e) {
                $binMismatch = $e->getTranslationKey();
            }
            self::assertSame('errors.extension_mime_mismatch', $binMismatch);

            // 5. Dead trashIsAscii key removed from FileSecurityGuard
            $guardSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Security' . DIRECTORY_SEPARATOR . 'FileSecurityGuard.php');
            self::assertStringNotContainsString('trashIsAscii', $guardSrc);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep51LeadingDotSecurityAndParentChildProfileCacheThumbnailRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep51';
        $uploadsDir = $workDir . DIRECTORY_SEPARATOR . 'uploads';
        $productsDir = $uploadsDir . DIRECTORY_SEPARATOR . 'products';
        $chairsDir = $productsDir . DIRECTORY_SEPARATOR . 'chairs';
        $extRootDir = $workDir . DIRECTORY_SEPARATOR . 'ext_root';
        $extSubDir = $extRootDir . DIRECTORY_SEPARATOR . 'sub';
        $thumbCacheDir = $workDir . DIRECTORY_SEPARATOR . 'thumbs';
        mkdir($chairsDir, 0775, true);
        mkdir($extSubDir, 0775, true);
        mkdir($thumbCacheDir, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $filenameNormalizer = new FilenameNormalizer();

            // 1. Leading-dot non-SVG targets cannot bypass FileOperationsService::validateExtensionChangeSecurity()
            $opsProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['uploads' => ['label' => 'Uploads', 'driver' => 'LocalFileSystem', 'path' => $uploadsDir]],
                profiles: [
                    'dot_ext_allow' => [
                        'volumes' => ['uploads'],
                        'ignore_dot_files' => false,
                        'naming' => ['slugger' => false, 'apply_on_rename' => false, 'allow_extension_change' => true],
                        'upload_deny' => ['application/pdf'],
                        'security' => ['voter_enabled' => false],
                    ],
                    'dot_ext_forbid' => [
                        'volumes' => ['uploads'],
                        'ignore_dot_files' => false,
                        'naming' => ['slugger' => false, 'apply_on_rename' => false, 'allow_extension_change' => false],
                        'security' => ['voter_enabled' => false],
                    ],
                ],
            );
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $opsRegistry = new VolumeRegistry($opsProvider, $storageFactory);
            $disp = new EventDispatcher();
            $ops = new FileOperationsService(
                volumeRegistry: $opsRegistry,
                pathNormalizer: $normalizer,
                filenameNormalizer: $filenameNormalizer,
                trashManager: new TrashManager($opsRegistry, $normalizer, $disp),
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $disp,
                fileSecurityGuard: $guard,
                authorizer: new FileManagerAuthorizer(null),
            );
            file_put_contents($uploadsDir . DIRECTORY_SEPARATOR . 'notes', 'plain note');
            $dotExtAllow = $opsProvider->getProfile('dot_ext_allow');

            $kmlDenied = null;
            try {
                $ops->rename($dotExtAllow, 'notes', '.kml', 'uploads');
            } catch (UploadValidationException $e) {
                $kmlDenied = $e->getTranslationKey();
            }
            self::assertSame('errors.upload_mime_denied', $kmlDenied, 'Leading-dot .kml rename must be blocked by active-MIME policy');

            $pdfCloneDenied = null;
            try {
                $ops->cloneItem($dotExtAllow, 'notes', '.pdf', 'uploads');
            } catch (UploadValidationException $e) {
                $pdfCloneDenied = $e->getTranslationKey();
            }
            self::assertSame('errors.extension_mime_mismatch', $pdfCloneDenied, 'Leading-dot .pdf clone must enforce mime/extension matching');

            // 2. Existing dotfiles cannot bypass naming.allow_extension_change: false
            $dotExtForbid = $opsProvider->getProfile('dot_ext_forbid');
            foreach ([
                ['.notes', '.svg'],
                ['.notes', '.kml'],
                ['.notes', '.pdf'],
                ['.svg', '.txt'],
                ['.pdf', 'notes'],
            ] as [$srcDot, $dstDot]) {
                $forbidKey = null;
                try {
                    $filenameNormalizer->normalizeForRename($srcDot, $dstDot, $dotExtForbid);
                } catch (UploadValidationException $e) {
                    $forbidKey = $e->getTranslationKey();
                }
                self::assertSame('errors.extension_change_forbidden', $forbidKey, sprintf('Renaming %s -> %s must be blocked when allow_extension_change=false', $srcDot, $dstDot));
            }
            self::assertSame('.readme', $filenameNormalizer->normalizeForRename('.notes', '.readme', $dotExtForbid));
            self::assertSame('.svg', $filenameNormalizer->normalizeForRename('.SVG', '.svg', $dotExtForbid));

            // 3. Leading-dot strict binary check in FileSecurityGuard::assertMimeMatchesExtension()
            foreach ([['.pdf', 'text/plain'], ['.jpg', 'application/octet-stream']] as [$dotBin, $badMime]) {
                $mismatchKey = null;
                try {
                    $guard->assertMimeMatchesExtension($dotBin, $badMime);
                } catch (UploadValidationException $e) {
                    $mismatchKey = $e->getTranslationKey();
                }
                self::assertSame('errors.extension_mime_mismatch', $mismatchKey);
            }

            // 4. Parent/child local profiles both resolving to `local::` invalidate each other in CacheInvalidationListener
            $adminProvider = new YamlConfigProvider(
                defaults: ['base_path' => $uploadsDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'admin_vol' => ['label' => 'Admin', 'driver' => 'LocalFileSystem', 'path' => $uploadsDir],
                ],
                profiles: [
                    'admin' => [
                        'volumes' => ['admin_vol'],
                        'cache' => ['enabled' => true],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                    ],
                ],
            );
            $productsProvider = new YamlConfigProvider(
                defaults: ['base_path' => $productsDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'products_vol' => ['label' => 'Products', 'driver' => 'LocalFileSystem', 'path' => $productsDir],
                ],
                profiles: [
                    'products' => [
                        'volumes' => ['products_vol'],
                        'cache' => ['enabled' => true],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                    ],
                ],
            );
            $extProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'ext_a_vol' => ['label' => 'ExtA', 'driver' => 'LocalFileSystem', 'path' => $extRootDir],
                    'ext_b_vol' => ['label' => 'ExtB', 'driver' => 'LocalFileSystem', 'path' => $extSubDir],
                ],
                profiles: [
                    'ext_a' => [
                        'volumes' => ['ext_a_vol'],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                    ],
                    'ext_b' => [
                        'volumes' => ['ext_b_vol'],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                    ],
                ],
            );
            $crossProvider = new ChainConfigProvider([$adminProvider, $productsProvider, $extProvider]);
            $crossRegistry = new VolumeRegistry($crossProvider, $storageFactory);
            $adminProfile = $crossProvider->getProfile('admin');
            $productsProfile = $crossProvider->getProfile('products');
            $adminVol = $crossRegistry->getVolumeForProfile($adminProfile, 'admin_vol');
            $productsVol = $crossRegistry->getVolumeForProfile($productsProfile, 'products_vol');
            self::assertSame('local::', $normalizer->buildCanonicalKey($adminVol, '', $adminProfile->basePath));
            self::assertSame('local::', $normalizer->buildCanonicalKey($productsVol, '', $productsProfile->basePath));
            $extAProfile = $crossProvider->getProfile('ext_a');
            $extBProfile = $crossProvider->getProfile('ext_b');
            $extAVol = $crossRegistry->getVolumeForProfile($extAProfile, 'ext_a_vol');
            $extBVol = $crossRegistry->getVolumeForProfile($extBProfile, 'ext_b_vol');

            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $cacheListener = new CacheInvalidationListener($cacheMgr, $normalizer, $crossProvider, $crossRegistry);
            $prodScope = $cacheMgr->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($productsVol, '', $productsProfile->basePath));
            $adminScope = $cacheMgr->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($adminVol, '', $adminProfile->basePath));

            $cacheMgr->put($productsProfile, 'local::chairs', ['cached' => 'products'], 60, $prodScope);
            $cacheMgr->put($adminProfile, 'local::products/chairs', ['cached' => 'admin'], 60, $adminScope);
            $cacheListener->onMutate(new FileUploadedEvent($adminProfile, $adminVol, 'products/chairs/sofa.jpg', 'local::products/chairs/sofa.jpg', 100));
            self::assertFalse($cacheMgr->peek($productsProfile, 'local::chairs', $prodScope)['hit'], 'Admin upload under child profile root must invalidate child profile cache even when both roots are local::');

            $cacheMgr->put($productsProfile, 'local::chairs', ['cached' => 'products'], 60, $prodScope);
            $cacheMgr->put($adminProfile, 'local::products/chairs', ['cached' => 'admin'], 60, $adminScope);
            $cacheListener->onMutate(new FileUploadedEvent($productsProfile, $productsVol, 'chairs/sofa.jpg', 'local::chairs/sofa.jpg', 100));
            self::assertFalse($cacheMgr->peek($adminProfile, 'local::products/chairs', $adminScope)['hit'], 'Child upload must invalidate parent profile cache even when both roots are local::');

            // 5. ThumbnailCleanupListener deletes child profile & overlapping external local thumbnails across base_paths
            $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
            $thumbListener = new ThumbnailCleanupListener($thumbMgr, $crossProvider, $crossRegistry, $normalizer);

            $childThumbFile = $thumbMgr->getCachedPath($productsProfile, 'local::chair.jpg');
            if (!is_dir(dirname($childThumbFile))) {
                mkdir(dirname($childThumbFile), 0775, true);
            }
            file_put_contents($childThumbFile, 'cached-child-thumb');
            self::assertFileExists($childThumbFile);
            $thumbListener->onFileDeleted(new FileDeletedEvent($adminProfile, $adminVol, 'products/chair.jpg', 'local::products/chair.jpg', false));
            self::assertFileDoesNotExist($childThumbFile, 'Deleting products/chair.jpg via admin must purge child profile thumbnail local::chair.jpg');

            $extBKey = $normalizer->buildCanonicalKey($extBVol, 'item.jpg', $workDir);
            $extBThumbFile = $thumbMgr->getCachedPath($extBProfile, $extBKey);
            if (!is_dir(dirname($extBThumbFile))) {
                mkdir(dirname($extBThumbFile), 0775, true);
            }
            file_put_contents($extBThumbFile, 'cached-ext-b-thumb');
            self::assertFileExists($extBThumbFile);
            $extACanonical = $normalizer->buildCanonicalKey($extAVol, 'sub/item.jpg', $workDir);
            $thumbListener->onFileDeleted(new FileDeletedEvent($extAProfile, $extAVol, 'sub/item.jpg', $extACanonical, false));
            self::assertFileDoesNotExist($extBThumbFile, 'Deleting sub/item.jpg via extA must purge extB overlapping external volume thumbnail');

            // 6. OptimizeImagesCommand::deleteThumbnailAcrossProfiles() purges child profile thumbnail too
            file_put_contents($childThumbFile, 'cached-child-thumb-opt');
            self::assertFileExists($childThumbFile);
            $scanner = new ProfileFileScanner($crossProvider, $crossRegistry, $normalizer);
            $optCmd = new OptimizeImagesCommand($crossRegistry, new ImageOptimizer(), $thumbMgr, $cacheMgr, $scanner, null, $normalizer);
            $delAcross = new ReflectionMethod(OptimizeImagesCommand::class, 'deleteThumbnailAcrossProfiles');
            $delAcross->invoke($optCmd, $adminProfile, 'local::products/chair.jpg', $adminVol, 'products/chair.jpg', [$adminProfile, $productsProfile]);
            self::assertFileDoesNotExist($childThumbFile, 'OptimizeImagesCommand must purge child profile thumbnail when optimizing via parent profile');
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep52UploadDenyGenericFallbackBatchGroupingPhysicalPathThumbCacheAndEnrichDedupRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep52';
        $uploadsDir = $workDir . DIRECTORY_SEPARATOR . 'uploads';
        $productsDir = $uploadsDir . DIRECTORY_SEPARATOR . 'products';
        $chairsDir = $productsDir . DIRECTORY_SEPARATOR . 'chairs';
        $invoicesDir = $uploadsDir . DIRECTORY_SEPARATOR . 'invoices';
        $invoices2026Dir = $invoicesDir . DIRECTORY_SEPARATOR . '2026';
        $thumbCacheDir = $workDir . DIRECTORY_SEPARATOR . 'thumbs';
        mkdir($chairsDir, 0775, true);
        mkdir($invoices2026Dir, 0775, true);
        mkdir($thumbCacheDir, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();

            // 1. assertNotDeniedByExtensionFallback() must not skip canonical text/plain, application/octet-stream, or application/zip deny rules
            $denyProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['uploads' => ['label' => 'Uploads', 'driver' => 'LocalFileSystem', 'path' => $uploadsDir]],
                profiles: [
                    'deny_txt' => ['volumes' => ['uploads'], 'upload_deny' => ['text/plain']],
                    'deny_bin' => ['volumes' => ['uploads'], 'upload_deny' => ['application/octet-stream']],
                    'deny_zip' => ['volumes' => ['uploads'], 'upload_deny' => ['application/zip']],
                ],
            );
            foreach ([
                ['deny_txt', 'notes.txt', 'application/octet-stream'],
                ['deny_txt', 'notes.txt', 'application/x-empty'],
                ['deny_bin', 'payload.bin', 'text/plain'],
                ['deny_zip', 'archive.zipx', 'text/plain'],
            ] as [$profName, $file, $sniffed]) {
                $deniedKey = null;
                try {
                    $guard->assertNotDeniedByExtensionFallback($file, $sniffed, $denyProvider->getProfile($profName));
                } catch (UploadValidationException $e) {
                    $deniedKey = $e->getTranslationKey();
                }
                self::assertSame('errors.upload_mime_denied', $deniedKey, sprintf('upload_deny on %s (%s) with sniffed %s must reject', $profName, $file, $sniffed));
            }

            // 2. CacheInvalidationListener::flushQueuedEvents() keeps distinct physical roots separate even when all resolve to local::
            $adminProv = new YamlConfigProvider(
                defaults: ['base_path' => $uploadsDir, 'metadata' => ['driver' => 'null']],
                volumes: ['admin_vol' => ['label' => 'Admin', 'driver' => 'LocalFileSystem', 'path' => $uploadsDir]],
                profiles: ['admin' => ['volumes' => ['admin_vol'], 'cache' => ['enabled' => true]]],
            );
            $prodProv = new YamlConfigProvider(
                defaults: ['base_path' => $productsDir, 'metadata' => ['driver' => 'null']],
                volumes: ['prod_vol' => ['label' => 'Products', 'driver' => 'LocalFileSystem', 'path' => $productsDir]],
                profiles: ['products' => ['volumes' => ['prod_vol'], 'cache' => ['enabled' => true]]],
            );
            $invProv = new YamlConfigProvider(
                defaults: ['base_path' => $invoicesDir, 'metadata' => ['driver' => 'null']],
                volumes: ['inv_vol' => ['label' => 'Invoices', 'driver' => 'LocalFileSystem', 'path' => $invoicesDir]],
                profiles: ['invoices' => ['volumes' => ['inv_vol'], 'cache' => ['enabled' => true]]],
            );
            $chain = new ChainConfigProvider([$adminProv, $prodProv, $invProv]);
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $registry = new VolumeRegistry($chain, $storageFactory);

            $adminProfile = $chain->getProfile('admin');
            $productsProfile = $chain->getProfile('products');
            $invoicesProfile = $chain->getProfile('invoices');
            $adminVol = $registry->getVolumeForProfile($adminProfile, 'admin_vol');
            $productsVol = $registry->getVolumeForProfile($productsProfile, 'prod_vol');
            $invoicesVol = $registry->getVolumeForProfile($invoicesProfile, 'inv_vol');

            self::assertSame('local::', $normalizer->buildCanonicalKey($adminVol, '', $adminProfile->basePath));
            self::assertSame('local::', $normalizer->buildCanonicalKey($productsVol, '', $productsProfile->basePath));
            self::assertSame('local::', $normalizer->buildCanonicalKey($invoicesVol, '', $invoicesProfile->basePath));

            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $cacheListener = new CacheInvalidationListener($cacheMgr, $normalizer, $chain, $registry);
            $invScope = $cacheMgr->resolveVolumeScopeForRoot('local::');
            $cacheMgr->put($invoicesProfile, 'local::2026', ['bill.pdf'], 60, $invScope);
            self::assertTrue($cacheMgr->peek($invoicesProfile, 'local::2026', $invScope)['hit']);

            $cacheListener->runInBatch(static function () use ($cacheListener, $productsProfile, $productsVol, $adminProfile, $adminVol): void {
                $cacheListener->onMutate(new FileUploadedEvent($productsProfile, $productsVol, 'chairs/a.jpg', 'local::chairs/a.jpg', 10));
                $cacheListener->onMutate(new FileUploadedEvent($adminProfile, $adminVol, 'invoices/2026/bill.pdf', 'local::invoices/2026/bill.pdf', 10));
            });
            self::assertFalse($cacheMgr->peek($invoicesProfile, 'local::2026', $invScope)['hit'], 'Batch grouping must distinguish physical roots colliding on local::');

            // 3. CacheInvalidationListener::normalizePhysicalPath() walks up to nearest existing ancestor when path no longer exists
            $normPhysMethod = new ReflectionMethod(CacheInvalidationListener::class, 'normalizePhysicalPath');
            $baseResolved = $normPhysMethod->invoke($cacheListener, $workDir);
            $deletedChild = $normPhysMethod->invoke($cacheListener, $workDir . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'deleted_child' . DIRECTORY_SEPARATOR . 'nested');
            self::assertSame($baseResolved . '/deleted_child/nested', $deletedChild);

            // 4. ThumbnailCleanupListener::resolveUniqueThumbnailProfiles() triggerKey includes volumes/path/driver
            $pA = (new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['vol_a' => ['label' => 'A', 'driver' => 'LocalFileSystem', 'path' => $productsDir]],
                profiles: ['dyn_p' => ['volumes' => ['vol_a'], 'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir]]],
            ))->getProfile('dyn_p');
            $pB = (new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['vol_b' => ['label' => 'B', 'driver' => 'LocalFileSystem', 'path' => $invoicesDir]],
                profiles: ['dyn_p' => ['volumes' => ['vol_b'], 'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir]]],
            ))->getProfile('dyn_p');
            $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
            $thumbListener = new ThumbnailCleanupListener($thumbMgr, $chain, $registry, $normalizer);
            $resolveThumbProfiles = new ReflectionMethod(ThumbnailCleanupListener::class, 'resolveUniqueThumbnailProfiles');
            /** @var list<ProfileConfig> $firstTargets */
            $firstTargets = $resolveThumbProfiles->invoke($thumbListener, $pA);
            /** @var list<ProfileConfig> $secondTargets */
            $secondTargets = $resolveThumbProfiles->invoke($thumbListener, $pB);
            self::assertSame(['vol_a'], $firstTargets[0]->volumes);
            self::assertSame(['vol_b'], $secondTargets[0]->volumes, 'uniqueThumbnailProfilesCache triggerKey must distinguish volumes/path/driver');

            // 5. EnrichMetadataCommand::buildVolumeDedupKey() distinguishes distinct physical volumes sharing local::
            $nullMeta = new NullMetadataStorage();
            $scanner = new ProfileFileScanner($chain, $registry, $normalizer);
            $enrichmentSvc = new AssetEnrichmentService($registry, $normalizer, $nullMeta, $cacheMgr);
            $enrichCmd = new EnrichMetadataCommand($scanner, $enrichmentSvc, $nullMeta);
            $dedupMethod = new ReflectionMethod(EnrichMetadataCommand::class, 'buildVolumeDedupKey');
            self::assertNotSame(
                $dedupMethod->invoke($enrichCmd, $productsProfile, $productsVol),
                $dedupMethod->invoke($enrichCmd, $invoicesProfile, $invoicesVol),
                'EnrichMetadataCommand must not collapse distinct physical volumes sharing local::',
            );
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep53PresignWildcardDenySameVolumeCopyUploadCliS3DedupRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep53';
        $volDir = $workDir . DIRECTORY_SEPARATOR . 'vol';
        mkdir($volDir . DIRECTORY_SEPARATOR . 'src', 0775, true);
        mkdir($volDir . DIRECTORY_SEPARATOR . 'dst', 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $localFs = new Filesystem(new LocalFilesystemAdapter($volDir));
            $storageFactory = new class($localFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };

            // 1. PresignedUploadService::resolveAndValidateMime() allows multi-MIME report.pdf under upload_deny: ['image/*'] + upload_allow: [],
            //    and validateSniffedContentPolicy() still fails closed on empty sniffed MIME when upload_deny rejects the extension.
            $presignProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'bucket' => 'b', 'region' => 'us-east-1'],
                ],
                profiles: [
                    'deny_img' => [
                        'volumes' => ['s3'],
                        'upload_allow' => [],
                        'upload_deny' => ['image/*'],
                        'security' => ['voter_enabled' => false],
                    ],
                    'deny_pdf' => [
                        'volumes' => ['s3'],
                        'upload_allow' => [],
                        'upload_deny' => ['application/pdf'],
                        'security' => ['voter_enabled' => false],
                    ],
                ],
            );
            $presignReg = new VolumeRegistry($presignProvider, $storageFactory);
            $presignSvc = new PresignedUploadService(
                volumeRegistry: $presignReg,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: new EventDispatcher(),
                authorizer: new FileManagerAuthorizer(null),
                signingSecret: 'sweep53-presign-secret-0123456789abcdef',
                securityGuard: $guard,
            );

            $resolveMime = new ReflectionMethod(PresignedUploadService::class, 'resolveAndValidateMime');
            self::assertSame('application/pdf', $resolveMime->invoke($presignSvc, $presignProvider->getProfile('deny_img'), 'report.pdf', 'application/pdf'));

            $validateSniffed = new ReflectionMethod(PresignedUploadService::class, 'validateSniffedContentPolicy');
            $emptySniffDenied = null;
            try {
                $validateSniffed->invoke($presignSvc, $presignProvider->getProfile('deny_pdf'), 'report.pdf', '');
            } catch (UploadValidationException $e) {
                $emptySniffDenied = $e->getTranslationKey();
            }
            self::assertSame('errors.upload_mime_denied', $emptySniffDenied, 'validateSniffedContentPolicy must fail closed on empty sniffed MIME when extension fallback hits upload_deny');

            // 2. FileOperationsService::validateDirectoryContentsForMove() checks UPLOAD per descendant on same-volume folder COPY
            file_put_contents($volDir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'ok.txt', 'ok');
            file_put_contents($volDir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'secret.txt', 'secret');
            $copyProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $volDir]],
                profiles: ['copy_auth' => ['volumes' => ['local'], 'security' => ['voter_enabled' => true]]],
            );
            $copyReg = new VolumeRegistry($copyProvider, $storageFactory);
            $copyAuth = new FileManagerAuthorizer(new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::UPLOAD && $subject->path === 'dst/src/secret.txt') {
                        return false;
                    }

                    return true;
                }
            }, true);
            $copyDisp = new EventDispatcher();
            $ops = new FileOperationsService(
                volumeRegistry: $copyReg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: new TrashManager($copyReg, $normalizer, $copyDisp),
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $copyDisp,
                fileSecurityGuard: $guard,
                authorizer: $copyAuth,
            );
            $ops->moveOrCopy($copyProvider->getProfile('copy_auth'), 'src', 'dst', true, 'local', 'local');
            self::assertFileExists($volDir . DIRECTORY_SEPARATOR . 'dst' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'ok.txt');
            self::assertFileDoesNotExist($volDir . DIRECTORY_SEPARATOR . 'dst' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'secret.txt', 'Same-volume folder COPY must enforce per-descendant UPLOAD permission');

            // 3. TrashPurgeCommand::buildPhysicalTrashKey() normalizes S3 prefix/bucket/service & preserves S3 case sensitivity on trash dir
            $purgeCmd = (new ReflectionClass(TrashPurgeCommand::class))->newInstanceWithoutConstructor();
            $purgeKeyRef = new ReflectionMethod(TrashPurgeCommand::class, 'buildPhysicalTrashKey');
            $s3A = new VolumeConfig('s3a', 'S3 A', 'network', 'AwsS3', null, null, false, ['bucket' => ' my-bucket ', 'prefix' => 'uploads/', 'endpoint' => 'https://s3.example.test/']);
            $s3B = new VolumeConfig('s3b', 'S3 B', 'network', 'awss3', null, null, false, ['bucket' => 'my-bucket', 'prefix' => '/uploads', 'endpoint' => 'https://s3.example.test']);
            self::assertSame($purgeKeyRef->invoke($purgeCmd, $s3A, '.trash'), $purgeKeyRef->invoke($purgeCmd, $s3B, '.trash'));
            self::assertNotSame($purgeKeyRef->invoke($purgeCmd, $s3A, '.Trash'), $purgeKeyRef->invoke($purgeCmd, $s3A, '.trash'));

            // 4. DuplicatesCommand & EnrichMetadataCommand normalize S3 prefix/bucket/service/driver in dedup keys
            $dupCmd = (new ReflectionClass(DuplicatesCommand::class))->newInstanceWithoutConstructor();
            $dupKeyRef = new ReflectionMethod(DuplicatesCommand::class, 'buildPhysicalVolumeKey');
            self::assertSame($dupKeyRef->invoke($dupCmd, $s3A), $dupKeyRef->invoke($dupCmd, $s3B));

            $enrichProv = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3a' => ['label' => 'S3 A', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'my-bucket', 'prefix' => 'media/', 'region' => 'us-east-1']],
                    's3b' => ['label' => 'S3 B', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'my-bucket', 'prefix' => '/media', 'region' => 'us-east-1']],
                ],
                profiles: [
                    'pa' => ['volumes' => ['s3a']],
                    'pb' => ['volumes' => ['s3b']],
                ],
            );
            $enrichReg = new VolumeRegistry($enrichProv, $storageFactory);
            $nullMeta = new NullMetadataStorage();
            $enrichCmd = new EnrichMetadataCommand(
                new ProfileFileScanner($enrichProv, $enrichReg, $normalizer),
                new AssetEnrichmentService($enrichReg, $normalizer, $nullMeta, new DirectoryCacheManager(new ArrayAdapter())),
                $nullMeta,
            );
            $enrichKeyRef = new ReflectionMethod(EnrichMetadataCommand::class, 'buildVolumeDedupKey');
            $profA = $enrichProv->getProfile('pa');
            $profB = $enrichProv->getProfile('pb');
            self::assertSame(
                $enrichKeyRef->invoke($enrichCmd, $profA, $enrichReg->getVolumeForProfile($profA, 's3a')),
                $enrichKeyRef->invoke($enrichCmd, $profB, $enrichReg->getVolumeForProfile($profB, 's3b')),
            );
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep54StorageTrimmingSharedFlysystemThumbsAndBrowserComponentTreeAuthRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep54';
        $volDir = $workDir . DIRECTORY_SEPARATOR . 'vol';
        $thumbCacheDir = $workDir . DIRECTORY_SEPARATOR . 'thumbs';
        mkdir($volDir . DIRECTORY_SEPARATOR . 'team-a', 0775, true);
        mkdir($volDir . DIRECTORY_SEPARATOR . 'secret-dir', 0775, true);
        mkdir($thumbCacheDir, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $localFs = new Filesystem(new LocalFilesystemAdapter($volDir));

            // 1. FlysystemStorageFactory trims service ID, endpoint, and bucket
            $locator = new ServiceLocator(['app.sftp' => static fn (): FilesystemOperator => $localFs]);
            $factory = new FlysystemStorageFactory(new DynamicPathResolver(), $locator);
            $resolveSvcRef = new ReflectionMethod(FlysystemStorageFactory::class, 'resolveFlysystemService');
            $spacedSvcVol = new VolumeConfig('sftp_a', 'SFTP A', 'network', 'FlysystemService', null, null, false, ['service' => ' app.sftp ']);
            self::assertSame($localFs, $resolveSvcRef->invoke($factory, $spacedSvcVol));

            $blankSvcThrown = false;
            try {
                $resolveSvcRef->invoke($factory, new VolumeConfig('sftp_bad', 'Bad', 'network', 'FlysystemService', null, null, false, ['service' => '   ']));
            } catch (FileManagerException) {
                $blankSvcThrown = true;
            }
            self::assertTrue($blankSvcThrown, 'Blank whitespace FlysystemService service option must fail');

            $buildCfgRef = new ReflectionMethod(FlysystemStorageFactory::class, 'buildS3ClientConfig');
            /** @var array<string, mixed> $cfgBlankEp */
            $cfgBlankEp = $buildCfgRef->invoke($factory, ['endpoint' => '   ']);
            self::assertArrayNotHasKey('endpoint', $cfgBlankEp);
            /** @var array<string, mixed> $cfgTrimEp */
            $cfgTrimEp = $buildCfgRef->invoke($factory, ['endpoint' => ' https://s3.example.test ']);
            self::assertSame('https://s3.example.test', $cfgTrimEp['endpoint']);

            $blankBucketThrown = false;
            try {
                $factory->createS3PresignContext(new VolumeConfig('s3_bad', 'S3', 'network', 'AwsS3', null, null, false, ['bucket' => '   ']));
            } catch (FileManagerException) {
                $blankBucketThrown = true;
            }
            self::assertTrue($blankBucketThrown, 'Whitespace-only S3 bucket must fail in createS3PresignContext');

            // 2. PathNormalizer::resolveVolumeRootPrefix() trims bucket and falls back to volume name on whitespace-only bucket
            self::assertSame(
                's3::media/a.jpg',
                $normalizer->buildCanonicalKey(new VolumeConfig('s3_v', 'S3', 'network', 'AwsS3', null, null, false, ['bucket' => ' media ']), 'a.jpg'),
            );
            self::assertSame(
                's3::s3_fallback/a.jpg',
                $normalizer->buildCanonicalKey(new VolumeConfig('s3_fallback', 'S3', 'network', 'AwsS3', null, null, false, ['bucket' => '   ']), 'a.jpg'),
            );

            // 3. Shared FlysystemService cross-profile thumbnail cleanup (ThumbnailCleanupListener & OptimizeImagesCommand)
            $sftpProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [],
                profiles: [
                    'sftp_a' => [
                        'driver' => 'FlysystemService',
                        'driver_options' => ['service' => 'app.sftp'],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                    ],
                    'sftp_b' => [
                        'driver' => 'FlysystemService',
                        'driver_options' => ['service' => 'app.sftp'],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                    ],
                ],
            );
            $sharedFactory = new class($localFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };
            $sftpReg = new VolumeRegistry($sftpProvider, $sharedFactory);
            $profA = $sftpProvider->getProfile('sftp_a');
            $profB = $sftpProvider->getProfile('sftp_b');
            $volA = $sftpReg->getVolumeForProfile($profA);
            $volB = $sftpReg->getVolumeForProfile($profB);

            $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
            $thumbListener = new ThumbnailCleanupListener($thumbMgr, $sftpProvider, $sftpReg, $normalizer);
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());

            $thumbBPath = $thumbMgr->getCachedPath($profB, $normalizer->buildCanonicalKey($volB, 'photo.jpg', $workDir));
            if (!is_dir(dirname($thumbBPath))) {
                mkdir(dirname($thumbBPath), 0775, true);
            }
            file_put_contents($thumbBPath, 'shared-sftp-thumb');
            self::assertFileExists($thumbBPath);
            $thumbListener->onFileDeleted(new FileDeletedEvent($profA, $volA, 'photo.jpg', $normalizer->buildCanonicalKey($volA, 'photo.jpg', $workDir), false));
            self::assertFileDoesNotExist($thumbBPath, 'Deleting via sftp_a must purge sibling FlysystemService profile sftp_b thumbnail');

            file_put_contents($thumbBPath, 'shared-sftp-thumb-opt');
            self::assertFileExists($thumbBPath);
            $optCmd = new OptimizeImagesCommand(
                $sftpReg,
                new ImageOptimizer(),
                $thumbMgr,
                $cacheMgr,
                new ProfileFileScanner($sftpProvider, $sftpReg, $normalizer),
                null,
                $normalizer,
            );
            $delAcross = new ReflectionMethod(OptimizeImagesCommand::class, 'deleteThumbnailAcrossProfiles');
            $delAcross->invoke($optCmd, $profA, $normalizer->buildCanonicalKey($volA, 'photo.jpg', $workDir), $volA, 'photo.jpg', [$profA, $profB]);
            self::assertFileDoesNotExist($thumbBPath, 'OptimizeImagesCommand must purge sibling FlysystemService profile sftp_b thumbnail');

            // 4. BrowserComponent::getInitialTreeJson() refuses full-tree enumeration when root VIEW is denied
            $bcProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $volDir]],
                profiles: ['default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => true]]],
            );
            $bcReg = new VolumeRegistry($bcProvider, $sharedFactory);
            $denyRootAuthChecker = new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::VIEW && $subject->path === '') {
                        return false;
                    }

                    return true;
                }
            };
            $bcAuth = new FileManagerAuthorizer($denyRootAuthChecker, true);
            $bcLister = new DirectoryLister($bcReg, $normalizer, $cacheMgr, new NullMetadataStorage(), $guard, authorizer: $bcAuth);
            $component = new BrowserComponent(
                configProvider: $bcProvider,
                volumeRegistry: $bcReg,
                directoryLister: $bcLister,
                trashManager: null,
                thumbnailManager: null,
                zipArchiveService: null,
                pathNormalizer: $normalizer,
                urlGenerator: $this->createStub(UrlGeneratorInterface::class),
                iconSetRegistry: new IconSetRegistry($workDir),
                csrfValidator: new CsrfRequestValidator(),
                authChecker: $denyRootAuthChecker,
                fileSecurityGuard: $guard,
                authorizer: $bcAuth,
            );
            $component->mount(profile: 'default', volume: 'local', path: 'team-a');
            self::assertSame([], $component->getInitialTreeJson(), 'BrowserComponent::getInitialTreeJson() must return [] when root FILE_MANAGER_VIEW is denied');
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep55PresignRootAuthzWithSubfolderAndFlysystemNonEmptyPathThumbCleanupRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_sweep55_' . bin2hex(random_bytes(6));
        $volDir = $workDir . DIRECTORY_SEPARATOR . 'vol';
        $thumbCacheDir = $workDir . DIRECTORY_SEPARATOR . 'thumbs';
        mkdir($volDir, 0775, true);
        mkdir($thumbCacheDir, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $localFs = new Filesystem(new LocalFilesystemAdapter($volDir));
            $sharedFactory = new class($localFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };

            // 1. PresignedUploadService::initiate() must enforce volume-root VIEW and UPLOAD even when upload_subfolder is configured
            $s3Provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_vol' => [
                        'label' => 'S3 Vol',
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => 'media-bkt', 'region' => 'us-east-1'],
                    ],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['s3_vol'],
                        'upload_subfolder' => 'uploads',
                        'direct_upload' => ['enabled' => true],
                        'security' => ['voter_enabled' => true],
                    ],
                ],
            );
            $s3Profile = $s3Provider->getProfile('default');
            $s3Reg = new VolumeRegistry($s3Provider, $sharedFactory);

            foreach ([FileManagerPermissions::UPLOAD, FileManagerPermissions::VIEW] as $deniedRootPerm) {
                $denyRootChecker = new class($deniedRootPerm) implements AuthorizationCheckerInterface {
                    public function __construct(private readonly string $deniedRootPerm)
                    {
                    }

                    public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                    {
                        if ($subject instanceof FileManagerSubject && $attribute === $this->deniedRootPerm && $subject->path === '') {
                            return false;
                        }

                        return true;
                    }
                };
                $presignService = new PresignedUploadService(
                    volumeRegistry: $s3Reg,
                    storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                    pathNormalizer: $normalizer,
                    filenameNormalizer: new FilenameNormalizer(),
                    eventDispatcher: new EventDispatcher(),
                    authorizer: new FileManagerAuthorizer($denyRootChecker, true),
                    signingSecret: 'sweep55-secret-key-0123456789',
                    presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
                );
                $denied = false;
                try {
                    $presignService->initiate($s3Profile, '', 'report.pdf', 1024, 'application/pdf', 's3_vol');
                } catch (AccessDeniedException) {
                    $denied = true;
                }
                self::assertTrue($denied, sprintf('PresignedUploadService::initiate() must deny upload when root "%s" is denied even with upload_subfolder', $deniedRootPerm));
            }

            // 2. ThumbnailCleanupListener::resolveUniqueThumbnailProfiles() preserves distinct implicit FlysystemService profiles sharing identical non-empty path
            $sftpProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [],
                profiles: [
                    'sftp_p1' => [
                        'driver' => 'FlysystemService',
                        'path' => '/shared',
                        'driver_options' => ['service' => 'app.sftp'],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                    ],
                    'sftp_p2' => [
                        'driver' => 'FlysystemService',
                        'path' => '/shared',
                        'driver_options' => ['service' => 'app.sftp'],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbCacheDir, 'format' => 'webp'],
                    ],
                ],
            );
            $sftpReg = new VolumeRegistry($sftpProvider, $sharedFactory);
            $prof1 = $sftpProvider->getProfile('sftp_p1');
            $prof2 = $sftpProvider->getProfile('sftp_p2');
            $vol1 = $sftpReg->getVolumeForProfile($prof1);
            $vol2 = $sftpReg->getVolumeForProfile($prof2);
            $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
            $thumbListener = new ThumbnailCleanupListener($thumbMgr, $sftpProvider, $sftpReg, $normalizer);

            $thumbP2Path = $thumbMgr->getCachedPath($prof2, $normalizer->buildCanonicalKey($vol2, 'photo.jpg', $workDir));
            if (!is_dir(dirname($thumbP2Path))) {
                mkdir(dirname($thumbP2Path), 0775, true);
            }
            file_put_contents($thumbP2Path, 'stale-p2-thumb');
            self::assertFileExists($thumbP2Path);

            $thumbListener->onFileDeleted(new FileDeletedEvent($prof1, $vol1, 'photo.jpg', $normalizer->buildCanonicalKey($vol1, 'photo.jpg', $workDir), false));
            self::assertFileDoesNotExist($thumbP2Path, 'Sibling implicit FlysystemService profile with identical non-empty path must still have its thumbnail purged');
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep56PresignCompleteAbortRootAuthzChunkFinalToctouZipOracleAndCliDriverDedupRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_sweep56_' . bin2hex(random_bytes(6));
        $volDir = $workDir . DIRECTORY_SEPARATOR . 'vol';
        $volDirB = $workDir . DIRECTORY_SEPARATOR . 'vol_b';
        mkdir($volDir, 0775, true);
        mkdir($volDirB, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $localFs = new Filesystem(new LocalFilesystemAdapter($volDir));
            $dispatcher = new EventDispatcher();
            $sharedFactory = new class($localFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };

            // 1. PresignedUploadService::complete() & abort() re-verify root "" authorization even when upload_subfolder is set
            $s3Provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_vol' => [
                        'label' => 'S3 Vol',
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => 'media-bkt', 'region' => 'us-east-1'],
                    ],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['s3_vol'],
                        'upload_subfolder' => 'uploads',
                        'direct_upload' => ['enabled' => true],
                        'security' => ['voter_enabled' => true],
                    ],
                ],
            );
            $s3Profile = $s3Provider->getProfile('default');
            $s3Reg = new VolumeRegistry($s3Provider, $sharedFactory);
            $authState = (object) ['denyRootPerm' => null];
            $mutableChecker = new class($authState) implements AuthorizationCheckerInterface {
                public function __construct(private readonly object $state)
                {
                }

                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject && $subject->path === '' && $attribute === $this->state->denyRootPerm) {
                        return false;
                    }

                    return true;
                }
            };
            $authorizer = new FileManagerAuthorizer($mutableChecker, true);
            $presignService = new PresignedUploadService(
                volumeRegistry: $s3Reg,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                authorizer: $authorizer,
                signingSecret: 'sweep56-secret-key-0123456789',
                presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
            );

            $init = $presignService->initiate($s3Profile, '', 'report.pdf', 1024, 'application/pdf', 's3_vol');
            $localFs->write($init['path'], str_repeat('%PDF-1.4', 128));

            foreach ([FileManagerPermissions::UPLOAD, FileManagerPermissions::VIEW] as $revokedPerm) {
                $authState->denyRootPerm = $revokedPerm;
                $authorizer->reset();

                $completeDenied = false;
                try {
                    $presignService->complete($s3Profile, $init['completionToken'], 's3_vol');
                } catch (AccessDeniedException) {
                    $completeDenied = true;
                }
                self::assertTrue($completeDenied, sprintf('complete() must enforce revoked root "%s" permission', $revokedPerm));

                $abortDenied = false;
                try {
                    $presignService->abort($s3Profile, $init['completionToken'], 's3_vol');
                } catch (AccessDeniedException) {
                    $abortDenied = true;
                }
                self::assertTrue($abortDenied, sprintf('abort() must enforce revoked root "%s" permission', $revokedPerm));
            }

            // 2. UploadManager::handleChunk() re-verifies CREATE_FOLDER on final assembly when directory was deleted after chunk 0
            $chunkProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $volDir]],
                profiles: [
                    'default' => [
                        'volumes' => ['local'],
                        'security' => ['voter_enabled' => false],
                        'permissions' => ['view' => true, 'upload' => true, 'create_folder' => false],
                    ],
                ],
            );
            $chunkReg = new VolumeRegistry($chunkProvider, $sharedFactory);
            $chunkProfile = $chunkProvider->getProfile('default');
            mkdir($volDir . DIRECTORY_SEPARATOR . 'projects', 0775, true);
            $chunk0File = $workDir . DIRECTORY_SEPARATOR . 'c0.bin';
            $chunk1File = $workDir . DIRECTORY_SEPARATOR . 'c1.bin';
            file_put_contents($chunk0File, 'hello ');
            file_put_contents($chunk1File, 'world!');

            $uploadManager = new UploadManager($chunkReg, $normalizer, new FilenameNormalizer(), $dispatcher);
            $uploadId = 'sweep56-' . bin2hex(random_bytes(4));
            $res0 = $uploadManager->handleUpload(
                $chunkProfile,
                new UploadedFile($chunk0File, 'note.txt', 'text/plain', null, true),
                'projects',
                'local',
                $uploadId,
                0,
                2,
                'note.txt',
            );
            self::assertFalse($res0['completed']);

            rmdir($volDir . DIRECTORY_SEPARATOR . 'projects');
            $finalDenied = false;
            try {
                $uploadManager->handleUpload(
                    $chunkProfile,
                    new UploadedFile($chunk1File, 'note.txt', 'text/plain', null, true),
                    'projects',
                    'local',
                    $uploadId,
                    1,
                    2,
                    'note.txt',
                );
            } catch (AccessDeniedException) {
                $finalDenied = true;
            }
            self::assertTrue($finalDenied, 'handleChunk() final assembly must deny recreating deleted folder when create_folder is false');
            self::assertDirectoryDoesNotExist($volDir . DIRECTORY_SEPARATOR . 'projects');

            // 3. ZipArchiveService::expandPathsForZip() checks VIEW/DOWNLOAD_ZIP before existence probes or skipping root ''
            $zipChecker = new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if (
                        $subject instanceof FileManagerSubject
                        && ($subject->path === '' || str_starts_with($subject->path, 'secret'))
                        && in_array($attribute, [FileManagerPermissions::VIEW, FileManagerPermissions::DOWNLOAD_ZIP], true)
                    ) {
                        return false;
                    }

                    return true;
                }
            };
            $zipProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $volDir]],
                profiles: ['default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => true]]],
            );
            $zipReg = new VolumeRegistry($zipProvider, $sharedFactory);
            $zipService = new ZipArchiveService($zipReg, $normalizer, new FileSecurityGuard(), new SvgSanitizer(), $zipChecker);
            $expandMethod = new ReflectionMethod(ZipArchiveService::class, 'expandPathsForZip');

            foreach ([['secret/does-not-exist.txt'], ['']] as $deniedZipPaths) {
                $zipDenied = false;
                try {
                    $expandMethod->invoke($zipService, $localFs, $zipProvider->getProfile('default'), 'local', $deniedZipPaths, 50);
                } catch (AccessDeniedException) {
                    $zipDenied = true;
                }
                self::assertTrue($zipDenied, 'expandPathsForZip() must throw AccessDeniedException before probing storage or skipping root');
            }

            // 4. All 4 CLI commands branch physical volume dedup strictly by driver
            $cliProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_migrated' => [
                        'label' => 'S3 Migrated',
                        'driver' => 'AwsS3',
                        'path' => '/legacy/uploads',
                        'driver_options' => ['bucket' => 'media', 'prefix' => 'shared\\sub', 'endpoint' => 'https://s3.example.test/'],
                    ],
                    's3_clean' => [
                        'label' => 'S3 Clean',
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => ' media ', 'prefix' => '/shared/sub/', 'endpoint' => ' HTTPS://S3.EXAMPLE.TEST '],
                    ],
                    'fs_migrated' => [
                        'label' => 'Flysystem Migrated',
                        'driver' => 'FlysystemService',
                        'path' => '/legacy/a',
                        'driver_options' => ['service' => 'app.sftp', 'bucket' => 'stale'],
                    ],
                    'fs_clean' => [
                        'label' => 'Flysystem Clean',
                        'driver' => 'FlysystemService',
                        'driver_options' => ['service' => ' app.sftp '],
                    ],
                    'local_leftover' => [
                        'label' => 'Local Leftover',
                        'driver' => 'LocalFileSystem',
                        'path' => $volDir,
                        'driver_options' => ['bucket' => 'old-bkt', 'prefix' => 'old-pref', 'service' => 'old.svc'],
                    ],
                    'local_clean' => [
                        'label' => 'Local Clean',
                        'driver' => 'LocalFileSystem',
                        'path' => $volDir,
                    ],
                ],
                profiles: [
                    'p_s3_a' => ['volumes' => ['s3_migrated'], 'ai' => ['enabled' => true]],
                    'p_s3_b' => ['volumes' => ['s3_clean'], 'ai' => ['enabled' => true]],
                    'p_fs_a' => ['volumes' => ['fs_migrated']],
                    'p_fs_b' => ['volumes' => ['fs_clean']],
                    'p_loc_a' => ['volumes' => ['local_leftover'], 'ai' => ['enabled' => true]],
                    'p_loc_b' => ['volumes' => ['local_clean'], 'ai' => ['enabled' => true]],
                ],
            );
            $cliReg = new VolumeRegistry($cliProvider, $sharedFactory);
            $cliScanner = new ProfileFileScanner($cliProvider, $cliReg, $normalizer);
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $nullMeta = new NullMetadataStorage();

            $trashCmd = new TrashPurgeCommand(new TrashManager($cliReg, $normalizer, $dispatcher), $cliScanner);
            $dupCmd = new DuplicatesCommand($cliScanner, new DuplicateDetector($cliReg, $normalizer, $cacheMgr));
            $optCmd = new OptimizeImagesCommand($cliReg, new ImageOptimizer(), new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()), $cacheMgr, $cliScanner, null, $normalizer);
            $enrichCmd = new EnrichMetadataCommand($cliScanner, new AssetEnrichmentService($cliReg, $normalizer, $nullMeta, $cacheMgr), $nullMeta);

            $mTrash = new ReflectionMethod(TrashPurgeCommand::class, 'buildPhysicalTrashKey');
            $mDup = new ReflectionMethod(DuplicatesCommand::class, 'buildPhysicalVolumeKey');
            $mOpt = new ReflectionMethod(OptimizeImagesCommand::class, 'buildPhysicalVolumeDedupKey');
            $mOptOverlap = new ReflectionMethod(OptimizeImagesCommand::class, 'volumesOverlap');
            $mEnrich = new ReflectionMethod(EnrichMetadataCommand::class, 'buildVolumeDedupKey');

            $vS3A = $cliProvider->getVolume('s3_migrated');
            $vS3B = $cliProvider->getVolume('s3_clean');
            self::assertSame($mTrash->invoke($trashCmd, $vS3A, '.trash'), $mTrash->invoke($trashCmd, $vS3B, '.trash'));
            self::assertSame($mDup->invoke($dupCmd, $vS3A), $mDup->invoke($dupCmd, $vS3B));
            self::assertSame($mOpt->invoke($optCmd, $vS3A), $mOpt->invoke($optCmd, $vS3B));
            self::assertTrue($mOptOverlap->invoke($optCmd, $vS3A, $vS3B));
            self::assertSame(
                $mEnrich->invoke($enrichCmd, $cliProvider->getProfile('p_s3_a'), $vS3A),
                $mEnrich->invoke($enrichCmd, $cliProvider->getProfile('p_s3_b'), $vS3B),
            );

            $vFsA = $cliProvider->getVolume('fs_migrated');
            $vFsB = $cliProvider->getVolume('fs_clean');
            self::assertSame($mTrash->invoke($trashCmd, $vFsA, '.trash'), $mTrash->invoke($trashCmd, $vFsB, '.trash'));
            self::assertSame($mDup->invoke($dupCmd, $vFsA), $mDup->invoke($dupCmd, $vFsB));
            self::assertSame($mOpt->invoke($optCmd, $vFsA), $mOpt->invoke($optCmd, $vFsB));

            $vLocA = $cliProvider->getVolume('local_leftover');
            $vLocB = $cliProvider->getVolume('local_clean');
            self::assertSame($mTrash->invoke($trashCmd, $vLocA, '.trash'), $mTrash->invoke($trashCmd, $vLocB, '.trash'));
            self::assertSame($mDup->invoke($dupCmd, $vLocA), $mDup->invoke($dupCmd, $vLocB));
            self::assertSame($mOpt->invoke($optCmd, $vLocA), $mOpt->invoke($optCmd, $vLocB));
            self::assertSame(
                $mEnrich->invoke($enrichCmd, $cliProvider->getProfile('p_loc_a'), $vLocA),
                $mEnrich->invoke($enrichCmd, $cliProvider->getProfile('p_loc_b'), $vLocB),
            );
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep57EndpointDefaultPortS3PrefixBackslashBatchAuthzPresignCompleteToctouAndCreateFolderReserveRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_sweep57_' . bin2hex(random_bytes(6));
        $volDir = $workDir . DIRECTORY_SEPARATOR . 'vol';
        $thumbCacheDir = $workDir . DIRECTORY_SEPARATOR . 'thumbs';
        mkdir($volDir, 0775, true);
        mkdir($thumbCacheDir, 0775, true);

        $reservedCleanup = null;
        try {
            $normalizer = new PathNormalizer();
            $dispatcher = new EventDispatcher();
            $guard = new FileSecurityGuard();

            // 1. PathNormalizer::normalizeS3Endpoint() strips RFC 3986 default ports (:443 / :80) & preserves non-default ports; ThumbnailClearCommand delegates to it
            self::assertSame('https://r2.example.com', PathNormalizer::normalizeS3Endpoint('HTTPS://R2.EXAMPLE.COM:443/'));
            self::assertSame('https://x.supabase.co/storage/v1/s3', PathNormalizer::normalizeS3Endpoint('https://x.supabase.co:443/storage/v1/s3/'));
            self::assertSame('http://minio.local', PathNormalizer::normalizeS3Endpoint(' http://minio.local:80/ '));
            self::assertSame('https://[::1]/s3', PathNormalizer::normalizeS3Endpoint('https://[::1]:443/s3/'));
            self::assertSame('https://minio.local:9000', PathNormalizer::normalizeS3Endpoint('https://minio.local:9000/'));
            self::assertSame('https://minio.local:80', PathNormalizer::normalizeS3Endpoint('https://minio.local:80/'));
            self::assertSame('http://minio.local:443', PathNormalizer::normalizeS3Endpoint('http://minio.local:443/'));

            $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver());
            $portProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_plain' => ['label' => 'S3 Plain', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'media', 'endpoint' => 'https://r2.example.com', 'prefix' => 'Media/Public']],
                    's3_port' => ['label' => 'S3 Port', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'media', 'endpoint' => 'https://r2.example.com:443/', 'prefix' => 'Media\\Public']],
                ],
                profiles: [
                    'pa' => ['volumes' => ['s3_plain'], 'storage_quota' => '10M', 'trash' => ['enabled' => true]],
                    'pb' => ['volumes' => ['s3_port'], 'storage_quota' => '10M', 'trash' => ['enabled' => true]],
                ],
            );
            $localFs = new Filesystem(new LocalFilesystemAdapter($volDir));
            $simpleFactory = new class($localFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };
            $portReg = new VolumeRegistry($portProvider, $simpleFactory);
            $portScanner = new ProfileFileScanner($portProvider, $portReg, $normalizer);
            $clearCmd = new ThumbnailClearCommand($portProvider, $thumbMgr, $portScanner);
            $scanKeyMethod = new ReflectionMethod(ThumbnailClearCommand::class, 'buildOrphanVolumeScanKey');
            $vPlain = $portProvider->getVolume('s3_plain');
            $vPort = $portProvider->getVolume('s3_port');
            self::assertSame(
                $normalizer->buildCanonicalKey($vPlain, 'photo.jpg', $workDir),
                $normalizer->buildCanonicalKey($vPort, 'photo.jpg', $workDir),
                'Default-port endpoint and backslash prefix must produce identical canonical keys',
            );
            self::assertStringContainsString('|https://r2.example.com|', (string) $scanKeyMethod->invoke($clearCmd, $portProvider->getProfile('pa'), $vPort));

            // 2. S3 backslash prefix normalization in CacheInvalidationListener, OptimizeImagesCommand, StorageQuotaChecker, TrashManager
            $dynProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'static_bs' => ['label' => 'Static BS', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'assets', 'endpoint' => 'https://r2.example.com:443', 'prefix' => 'tenants\\42']],
                    'static_fs' => ['label' => 'Static FS', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'assets', 'endpoint' => 'https://r2.example.com', 'prefix' => 'tenants/42']],
                    'dyn_fs' => ['label' => 'Dyn FS', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'assets', 'endpoint' => 'https://r2.example.com', 'prefix' => 'tenants/{user_id}']],
                    'dyn_bs' => ['label' => 'Dyn BS', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'assets', 'endpoint' => 'https://r2.example.com:443', 'prefix' => 'tenants\\{user_id}']],
                ],
                profiles: [
                    'p_dyn_fs' => ['volumes' => ['dyn_fs']],
                    'p_dyn_bs' => ['volumes' => ['dyn_bs']],
                ],
            );
            $dynReg = new VolumeRegistry($dynProvider, $simpleFactory);
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $listener = new CacheInvalidationListener($cacheMgr, $normalizer, $dynProvider, $dynReg);
            $matchS3Dyn = new ReflectionMethod(CacheInvalidationListener::class, 'matchesS3DynamicTemplate');
            self::assertTrue($matchS3Dyn->invoke($listener, $dynProvider->getProfile('p_dyn_fs'), $dynProvider->getVolume('static_bs')));
            self::assertTrue($matchS3Dyn->invoke($listener, $dynProvider->getProfile('p_dyn_bs'), $dynProvider->getVolume('static_fs')));

            $optCmd = new OptimizeImagesCommand($dynReg, new ImageOptimizer(), $thumbMgr, $cacheMgr, new ProfileFileScanner($dynProvider, $dynReg, $normalizer), null, $normalizer);
            $cacheMgr->put($dynProvider->getProfile('p_dyn_fs'), 's3::assets/test', ['ok' => true], 60);
            $invDyn = new ReflectionMethod(OptimizeImagesCommand::class, 'invalidateDynamicTemplatesForProfile');
            $invDyn->invoke($optCmd, $dynProvider->getProfile('p_dyn_fs'), $dynProvider->getVolume('static_bs'), ['opt' => 1]);
            self::assertFalse($cacheMgr->peek($dynProvider->getProfile('p_dyn_fs'), 's3::assets/test')['hit']);

            $quotaChecker = new StorageQuotaChecker($portReg, $normalizer, $cacheMgr);
            $trashMgr = new TrashManager($portReg, $normalizer, $dispatcher);
            $qScopeMethod = new ReflectionMethod(StorageQuotaChecker::class, 'resolvePhysicalLockScope');
            $tScopeMethod = new ReflectionMethod(TrashManager::class, 'resolveTrashLockScope');
            self::assertSame($qScopeMethod->invoke($quotaChecker, $portProvider->getProfile('pa'), $vPlain), $qScopeMethod->invoke($quotaChecker, $portProvider->getProfile('pb'), $vPort));
            self::assertSame($tScopeMethod->invoke($trashMgr, $portProvider->getProfile('pa'), $vPlain), $tScopeMethod->invoke($trashMgr, $portProvider->getProfile('pb'), $vPort));

            // 3. FileOperationsService batch AuthZ-before-probe & createFolder cloud reservation guard
            $probeCalls = 0;
            $countingFactory = new class($localFs, $probeCalls) implements StorageFactoryInterface {
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private int &$probeCalls,
                ) {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return new class($this->inner, $this->probeCalls) implements FilesystemOperator {
                        public function __construct(
                            private readonly FilesystemOperator $inner,
                            private int &$calls,
                        ) {
                        }

                        public function fileExists(string $location): bool
                        {
                            ++$this->calls;

                            return $this->inner->fileExists($location);
                        }

                        public function directoryExists(string $location): bool
                        {
                            ++$this->calls;

                            return $this->inner->directoryExists($location);
                        }

                        public function has(string $location): bool
                        {
                            ++$this->calls;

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

                        public function listContents(string $location, bool $deep = false): DirectoryListing
                        {
                            ++$this->calls;

                            return $this->inner->listContents($location, $deep);
                        }

                        public function lastModified(string $location): int
                        {
                            return $this->inner->lastModified($location);
                        }

                        public function fileSize(string $location): int
                        {
                            return $this->inner->fileSize($location);
                        }

                        public function mimeType(string $location): string
                        {
                            return $this->inner->mimeType($location);
                        }

                        public function visibility(string $location): string
                        {
                            return $this->inner->visibility($location);
                        }

                        public function checksum(string $location, array $config = []): string
                        {
                            return $this->inner->checksum($location, $config);
                        }

                        public function publicUrl(string $location, array $config = []): string
                        {
                            return $this->inner->publicUrl($location, $config);
                        }

                        public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                        {
                            return $this->inner->temporaryUrl($location, $expiresAt, $config);
                        }

                        public function write(string $location, string $contents, array $config = []): void
                        {
                            $this->inner->write($location, $contents, $config);
                        }

                        public function writeStream(string $location, $contents, array $config = []): void
                        {
                            $this->inner->writeStream($location, $contents, $config);
                        }

                        public function setVisibility(string $location, string $visibility): void
                        {
                            $this->inner->setVisibility($location, $visibility);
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
                }
            };
            $denySecretChecker = new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject && str_starts_with($subject->path, 'secret')) {
                        return false;
                    }

                    return true;
                }
            };
            $s3OpsProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_ops' => ['label' => 'S3 Ops', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'ops-bkt', 'region' => 'us-east-1']],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['s3_ops'],
                        'direct_upload' => ['enabled' => true],
                        'security' => ['voter_enabled' => true],
                    ],
                ],
            );
            $s3OpsProfile = $s3OpsProvider->getProfile('default');
            $s3OpsReg = new VolumeRegistry($s3OpsProvider, $countingFactory);
            $s3Ops = new FileOperationsService(
                volumeRegistry: $s3OpsReg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: new TrashManager($s3OpsReg, $normalizer, $dispatcher),
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $dispatcher,
                authChecker: $denySecretChecker,
                fileSecurityGuard: $guard,
                authorizer: new FileManagerAuthorizer($denySecretChecker, true),
            );
            mkdir($volDir . DIRECTORY_SEPARATOR . 'pub', 0775, true);

            $probeCalls = 0;
            $moveDenied = false;
            try {
                $s3Ops->moveOrCopyBatch($s3OpsProfile, ['secret/a.txt', 'secret/b.txt'], 'pub', false, 's3_ops');
            } catch (AccessDeniedException) {
                $moveDenied = true;
            }
            self::assertTrue($moveDenied);
            // At most 1 directoryExists('pub') on target validation, NEVER probing secret/a.txt or secret/b.txt!
            self::assertLessThanOrEqual(1, $probeCalls, 'moveOrCopyBatch() must deny unauthorized sources before probing them');

            foreach (['secret/a.txt', '.trash/hidden.txt'] as $deniedDelPath) {
                $probeCalls = 0;
                $delRejected = false;
                try {
                    $s3Ops->deleteBatch($s3OpsProfile, [$deniedDelPath, 'pub/other.txt'], 's3_ops', false);
                } catch (AccessDeniedException|InvalidPathException) {
                    $delRejected = true;
                }
                self::assertTrue($delRejected);
                self::assertSame(0, $probeCalls, 'deleteBatch() must reject denied/trash paths before any storage probe');

                $probeCalls = 0;
                $preRejected = false;
                try {
                    $s3Ops->preValidateDeleteItems($s3OpsProfile, [$deniedDelPath, 'pub/other.txt'], 's3_ops', false);
                } catch (AccessDeniedException|InvalidPathException) {
                    $preRejected = true;
                }
                self::assertTrue($preRejected);
                self::assertSame(0, $probeCalls, 'preValidateDeleteItems() must reject denied/trash paths before any storage probe');
            }

            // createFolder() respects CloudPathReservationStore active direct-upload reservations
            $s3VolOps = $s3OpsProvider->getVolume('s3_ops');
            $resDirKey = $normalizer->buildCanonicalKey($s3VolOps, 'pub', $workDir);
            CloudPathReservationStore::withLockedReservations($resDirKey, static function (array &$reserved, int $now): void {
                $reserved['pub/readme'] = $now + 60;
            });
            $reservedCleanup = [$resDirKey, 'pub/readme'];
            $createBlocked = false;
            try {
                $s3Ops->createFolder($s3OpsProfile, 'pub', 'readme', 's3_ops');
            } catch (FileManagerException) {
                $createBlocked = true;
            }
            self::assertTrue($createBlocked, 'createFolder() must block creating a folder at a cloud-reserved upload path');

            // 4. PresignedUploadService::complete() rolls back single-mode upload colliding with newly created ancestor file
            $allowAllChecker = new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    return true;
                }
            };
            $colliderState = (object) ['docsAsFile' => false, 'deletedPath' => null];
            $colliderFs = new class($localFs, $colliderState) implements FilesystemOperator {
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly object $state,
                ) {
                }

                public function fileExists(string $location): bool
                {
                    if ($location === 'docs' && $this->state->docsAsFile) {
                        return true;
                    }

                    return $this->inner->fileExists($location);
                }

                public function directoryExists(string $location): bool
                {
                    return $this->inner->directoryExists($location);
                }

                public function has(string $location): bool
                {
                    return $this->fileExists($location) || $this->directoryExists($location);
                }

                public function read(string $location): string
                {
                    return $this->inner->read($location);
                }

                public function readStream(string $location)
                {
                    return $this->inner->readStream($location);
                }

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
                }

                public function delete(string $location): void
                {
                    $this->state->deletedPath = $location;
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
            $colliderFactory = new class($colliderFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };
            $colliderReg = new VolumeRegistry($s3OpsProvider, $colliderFactory);
            $presignSvc = new PresignedUploadService(
                volumeRegistry: $colliderReg,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                authorizer: new FileManagerAuthorizer($allowAllChecker, true),
                signingSecret: 'sweep57-secret-key-0123456789',
                presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
            );
            mkdir($volDir . DIRECTORY_SEPARATOR . 'docs', 0775, true);
            $initRes = $presignSvc->initiate($s3OpsProfile, 'docs', 'report.pdf', 1024, 'application/pdf', 's3_ops');
            $colliderFs->write($initRes['path'], str_repeat('%PDF-1.4', 128));
            $colliderState->docsAsFile = true;

            $collisionRejected = false;
            try {
                $presignSvc->complete($s3OpsProfile, $initRes['completionToken'], 's3_ops');
            } catch (FileManagerException) {
                $collisionRejected = true;
            }
            self::assertTrue($collisionRejected, 'complete() must reject upload colliding beneath newly created ancestor file');
            self::assertSame('docs/report.pdf', $colliderState->deletedPath, 'Colliding single-mode upload must roll back the newly created object');
        } finally {
            if ($reservedCleanup !== null) {
                CloudPathReservationStore::release($reservedCleanup[0], $reservedCleanup[1]);
            }
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep58CloudReservationsInZipAndAncestorGuardsPresignDirCollisionAndStaleZipAncestorsRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_sweep58_' . bin2hex(random_bytes(6));
        $volDir = $workDir . DIRECTORY_SEPARATOR . 'vol';
        mkdir($volDir, 0775, true);

        /** @var list<array{0: string, 1: string}> $reservationsToRelease */
        $reservationsToRelease = [];
        try {
            $normalizer = new PathNormalizer();
            $dispatcher = new EventDispatcher();
            $guard = new FileSecurityGuard();
            $localFs = new Filesystem(new LocalFilesystemAdapter($volDir));
            $allowAllChecker = new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    return true;
                }
            };
            $s3Provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_vol' => ['label' => 'S3 Vol', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'media-bkt', 'region' => 'us-east-1']],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'reject',
                        'direct_upload' => ['enabled' => true],
                        'zip' => ['enabled' => true, 'allow_extract' => true],
                        'security' => ['voter_enabled' => true],
                    ],
                    'ren' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'rename',
                        'direct_upload' => ['enabled' => true],
                        'zip' => ['enabled' => true, 'allow_extract' => true],
                        'security' => ['voter_enabled' => true],
                    ],
                    'ov' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'overwrite',
                        'direct_upload' => ['enabled' => true],
                        'zip' => ['enabled' => true, 'allow_extract' => true],
                        'security' => ['voter_enabled' => true],
                    ],
                ],
            );
            $s3Vol = $s3Provider->getVolume('s3_vol');
            $profile = $s3Provider->getProfile('default');

            // 1. PresignedUploadService::complete() rejects & rolls back single-mode upload colliding with an existing directory at $relativePath
            $dirColliderState = (object) ['dirExists' => false, 'deletedPath' => null];
            $dirColliderFs = new class($localFs, $dirColliderState) implements FilesystemOperator {
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly object $state,
                ) {
                }

                public function fileExists(string $location): bool
                {
                    return $this->inner->fileExists($location);
                }

                public function directoryExists(string $location): bool
                {
                    if ($location === 'data' && $this->state->dirExists) {
                        return true;
                    }

                    return $this->inner->directoryExists($location);
                }

                public function has(string $location): bool
                {
                    return $this->fileExists($location) || $this->directoryExists($location);
                }

                public function read(string $location): string
                {
                    return $this->inner->read($location);
                }

                public function readStream(string $location)
                {
                    return $this->inner->readStream($location);
                }

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
                }

                public function delete(string $location): void
                {
                    $this->state->deletedPath = $location;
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
            $dirColliderFactory = new class($dirColliderFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };
            $dirColliderReg = new VolumeRegistry($s3Provider, $dirColliderFactory);
            $presignSvc = new PresignedUploadService(
                volumeRegistry: $dirColliderReg,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                authorizer: new FileManagerAuthorizer($allowAllChecker, true),
                signingSecret: 'sweep58-secret-key-0123456789',
                presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
            );
            $initData = $presignSvc->initiate($profile, '', 'data', 16, 'application/octet-stream', 's3_vol');
            $dirColliderFs->write($initData['path'], '0123456789abcdef');
            $dirColliderState->dirExists = true;

            $dirCollisionThrown = false;
            try {
                $presignSvc->complete($profile, $initData['completionToken'], 's3_vol');
            } catch (UploadValidationException) {
                $dirCollisionThrown = true;
            }
            self::assertTrue($dirCollisionThrown, 'PresignedUploadService::complete() must reject upload colliding with existing folder key');
            self::assertSame('data', $dirColliderState->deletedPath, 'Colliding single-mode upload at existing directory key must roll back object');

            // 2. All cloud ancestor-file collision guards inspect CloudPathReservationStore
            $rootCanonKey = $normalizer->buildCanonicalKey($s3Vol, '', $workDir);
            CloudPathReservationStore::withLockedReservations($rootCanonKey, static function (array &$reserved, int $now): void {
                $reserved['report.pdf'] = $now + 60;
            });
            $reservationsToRelease[] = [$rootCanonKey, 'report.pdf'];

            $trashMgr = new TrashManager($dirColliderReg, $normalizer, $dispatcher);
            $ops = new FileOperationsService(
                volumeRegistry: $dirColliderReg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: $trashMgr,
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $dispatcher,
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                authorizer: new FileManagerAuthorizer($allowAllChecker, true),
            );
            $uploadMgr = new UploadManager($dirColliderReg, $normalizer, new FilenameNormalizer(), $dispatcher, authorizer: new FileManagerAuthorizer($allowAllChecker, true));

            $opsBlocked = false;
            try {
                $ops->createFolder($profile, 'report.pdf', 'sub', 's3_vol');
            } catch (FileManagerException) {
                $opsBlocked = true;
            }
            self::assertTrue($opsBlocked, 'createFolder() must reject reserved cloud ancestor file');

            $presignAncBlocked = false;
            try {
                $presignSvc->initiate($profile, 'report.pdf', 'child.txt', 16, 'text/plain', 's3_vol');
            } catch (FileManagerException) {
                $presignAncBlocked = true;
            }
            self::assertTrue($presignAncBlocked, 'PresignedUploadService::initiate() must reject reserved cloud ancestor file');

            $upAncMethod = new ReflectionMethod(UploadManager::class, 'assertNoAncestorFileCollision');
            $upAncBlocked = false;
            try {
                $upAncMethod->invoke($uploadMgr, $profile, 'report.pdf', 's3_vol');
            } catch (UploadValidationException) {
                $upAncBlocked = true;
            }
            self::assertTrue($upAncBlocked, 'UploadManager::assertNoAncestorFileCollision() must reject reserved cloud ancestor file');

            $trashAncMethod = new ReflectionMethod(TrashManager::class, 'assertRestoreAncestorNoFileCollision');
            $trashAncBlocked = false;
            try {
                $trashAncMethod->invoke($trashMgr, $profile, $dirColliderFs, $s3Vol, 'report.pdf');
            } catch (FileManagerException) {
                $trashAncBlocked = true;
            }
            self::assertTrue($trashAncBlocked, 'TrashManager::assertRestoreAncestorNoFileCollision() must reject reserved cloud ancestor file');

            // 3. ZipArchiveService CloudPathReservationStore coordination + stale $verifiedAncestorDirs fix
            $destCanonKey = $normalizer->buildCanonicalKey($s3Vol, 'dest', $workDir);
            CloudPathReservationStore::withLockedReservations($destCanonKey, static function (array &$reserved, int $now): void {
                $reserved['dest/report.pdf'] = $now + 60;
            });
            $reservationsToRelease[] = [$destCanonKey, 'dest/report.pdf'];

            $zipSvc = new ZipArchiveService($dirColliderReg, $normalizer, $guard, new SvgSanitizer(), $allowAllChecker, $dispatcher);
            $resolveZipCol = new ReflectionMethod(ZipArchiveService::class, 'resolveExtractFileCollision');
            $zipAncMethod = new ReflectionMethod(ZipArchiveService::class, 'assertNoAncestorFileCollision');

            $zipRejectThrown = false;
            try {
                $resolveZipCol->invoke($zipSvc, $dirColliderFs, 'dest/report.pdf', 'reject', null, $profile, $s3Vol, [], []);
            } catch (UploadValidationException) {
                $zipRejectThrown = true;
            }
            self::assertTrue($zipRejectThrown);

            self::assertSame(
                ['dest/report-1.pdf', false, null],
                $resolveZipCol->invoke($zipSvc, $dirColliderFs, 'dest/report.pdf', 'rename', null, $s3Provider->getProfile('ren'), $s3Vol, [], []),
            );
            self::assertSame(
                ['dest/report.pdf', true, 0],
                $resolveZipCol->invoke($zipSvc, $dirColliderFs, 'dest/report.pdf', 'overwrite', null, $s3Provider->getProfile('ov'), $s3Vol, [], []),
            );

            $verifiedTmp = [];
            $zipAncThrown = false;
            try {
                $zipAncMethod->invokeArgs($zipSvc, [$dirColliderFs, 'dest/report.pdf/sub', &$verifiedTmp, null, $profile, $s3Vol]);
            } catch (FileManagerException) {
                $zipAncThrown = true;
            }
            self::assertTrue($zipAncThrown, 'ZipArchiveService::assertNoAncestorFileCollision() must reject reserved cloud ancestor file');

            $dirColThrown = false;
            try {
                $resolveZipCol->invoke($zipSvc, $dirColliderFs, 'dest/foo', 'rename', null, $s3Provider->getProfile('ren'), $s3Vol, ['dest/foo' => true], []);
            } catch (FileManagerException) {
                $dirColThrown = true;
            }
            self::assertTrue($dirColThrown, 'resolveExtractFileCollision() must detect $createdDirPaths even when $destSnapshot is null');

            if (class_exists(ZipArchive::class)) {
                $mimeBucketFs = new class($localFs) implements FilesystemOperator {
                    public function __construct(private readonly FilesystemOperator $inner)
                    {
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

                    public function listContents(string $location, bool $deep = false): DirectoryListing
                    {
                        throw UnableToCreateDirectory::atLocation($location, 'list failed');
                    }

                    public function lastModified(string $location): int
                    {
                        return $this->inner->lastModified($location);
                    }

                    public function fileSize(string $location): int
                    {
                        return $this->inner->fileSize($location);
                    }

                    public function mimeType(string $location): string
                    {
                        return $this->inner->mimeType($location);
                    }

                    public function visibility(string $location): string
                    {
                        return $this->inner->visibility($location);
                    }

                    public function checksum(string $location, array $config = []): string
                    {
                        return $this->inner->checksum($location, $config);
                    }

                    public function publicUrl(string $location, array $config = []): string
                    {
                        return $this->inner->publicUrl($location, $config);
                    }

                    public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                    {
                        return $this->inner->temporaryUrl($location, $expiresAt, $config);
                    }

                    public function write(string $location, string $contents, array $config = []): void
                    {
                        $this->inner->write($location, $contents, $config);
                    }

                    public function writeStream(string $location, $contents, array $config = []): void
                    {
                        $this->inner->writeStream($location, $contents, $config);
                    }

                    public function setVisibility(string $location, string $visibility): void
                    {
                        $this->inner->setVisibility($location, $visibility);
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
                        throw UnableToCreateDirectory::atLocation($location, '0-byte dir marker denied');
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
                $mimeBucketFactory = new class($mimeBucketFs) implements StorageFactoryInterface {
                    public function __construct(private readonly FilesystemOperator $fs)
                    {
                    }

                    public function create(VolumeConfig $volume): FilesystemOperator
                    {
                        return $this->fs;
                    }
                };
                $mimeBucketReg = new VolumeRegistry($s3Provider, $mimeBucketFactory);
                $mimeZipSvc = new ZipArchiveService($mimeBucketReg, $normalizer, $guard, new SvgSanitizer(), $allowAllChecker, $dispatcher);

                $zip = new ZipArchive();
                $zipRel = 'bad-order.zip';
                $zipDisk = $volDir . DIRECTORY_SEPARATOR . $zipRel;
                self::assertTrue($zip->open($zipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
                $zip->addEmptyDir('foo');
                $zip->addFromString('foo', 'plain text colliding file');
                $zip->addFromString('foo/child.txt', 'under file');
                $zip->close();

                $extractBlocked = false;
                try {
                    $mimeZipSvc->extractArchive($profile, $zipRel, 'out', 's3_vol');
                } catch (FileManagerException) {
                    $extractBlocked = true;
                }
                self::assertTrue($extractBlocked, 'extractArchive() must reject file colliding with earlier directory entry even when $destSnapshot is null and 0-byte marker fails');
            }
        } finally {
            foreach ($reservationsToRelease as [$dirKey, $relPath]) {
                CloudPathReservationStore::release($dirKey, $relPath);
            }
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep59PresignOverwriteRollbackQuotaLockHierarchyCloudReservationNormalizationZipRenameAndCloudWriteReservationsRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_sweep59_' . bin2hex(random_bytes(4));
        mkdir($workDir . DIRECTORY_SEPARATOR . 'vol' . DIRECTORY_SEPARATOR . 'sub', 0775, true);
        mkdir($workDir . DIRECTORY_SEPARATOR . 'cloud' . DIRECTORY_SEPARATOR . 'dest', 0775, true);
        $normalizer = new PathNormalizer();
        $dispatcher = new EventDispatcher();
        $guard = new FileSecurityGuard();
        $allowAllChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $allowAllChecker->method('isGranted')->willReturn(true);
        $authorizer = new FileManagerAuthorizer($allowAllChecker, true);

        $reservationsToRelease = [];
        try {
            // 1. PresignedUploadService overwrite rollback on multipart & ETag-proven single-PUT overwrites
            $cloudFs = new Filesystem(new LocalFilesystemAdapter($workDir . DIRECTORY_SEPARATOR . 'cloud'));
            $cloudFs->write('banner.png', '<html><script>alert(1)</script></html>');
            $cloudFs->write('untouched.png', 'keep-original');
            $cloudFs->write('bad-overwrite.png', '<html>bad</html>');

            $s3Provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_admin' => [
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => 'media-bkt', 'region' => 'us-east-1', 'prefix' => ''],
                    ],
                    's3_tenant' => [
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => 'media-bkt', 'region' => 'us-east-1', 'prefix' => 'tenants/42'],
                    ],
                ],
                profiles: [
                    'ov' => [
                        'volumes' => ['s3_admin', 's3_tenant'],
                        'overwrite_policy' => 'overwrite',
                        'direct_upload' => ['enabled' => true],
                        'trash' => ['enabled' => true],
                        'security' => ['voter_enabled' => false],
                    ],
                    'rej' => [
                        'volumes' => ['s3_admin', 's3_tenant'],
                        'overwrite_policy' => 'reject',
                        'direct_upload' => ['enabled' => true],
                        'security' => ['voter_enabled' => false],
                    ],
                    'ren' => [
                        'volumes' => ['s3_admin', 's3_tenant'],
                        'overwrite_policy' => 'rename',
                        'direct_upload' => ['enabled' => true],
                        'zip' => ['enabled' => true, 'allow_extract' => true],
                        'security' => ['voter_enabled' => false],
                    ],
                ],
            );
            $s3AdminVol = $s3Provider->getVolume('s3_admin');
            $s3TenantVol = $s3Provider->getVolume('s3_tenant');
            $ovProfile = $s3Provider->getProfile('ov');
            $rejProfile = $s3Provider->getProfile('rej');
            $renProfile = $s3Provider->getProfile('ren');

            $presignReg = new VolumeRegistry($s3Provider, new class($cloudFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });
            $presignSvc = new PresignedUploadService(
                volumeRegistry: $presignReg,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                authorizer: $authorizer,
                signingSecret: 'sweep59-secret-key-0123456789abc',
                presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
            );

            $verifyRef = new ReflectionMethod($presignSvc, 'verifyUploadedObject');
            $rollbackRef = new ReflectionMethod($presignSvc, 'rollbackNewlyCreatedObject');
            $now = time();
            $knownLastMod = 0;
            $irrev = false;
            $allowOvRollback = false;
            $multipartThrown = false;
            $multipartClaims = [
                'mode' => 'multipart',
                'uid' => 'up-1',
                'p' => 'ov',
                'v' => 's3_admin',
                'u' => 'anon',
                'path' => 'banner.png',
                'dir' => '',
                'size' => 38,
                'mime' => 'image/png',
                'exp' => $now + 300,
                'iat' => $now - 5,
                'jti' => str_repeat('a', 32),
                'ow' => true,
                'parts' => 2,
                'etag' => '"old-etag"',
            ];
            try {
                $verifyRef->invokeArgs($presignSvc, [$ovProfile, $s3AdminVol, $cloudFs, 'banner.png', $multipartClaims, 1024 * 1024, &$knownLastMod, &$irrev, &$allowOvRollback]);
            } catch (UploadValidationException) {
                $multipartThrown = true;
            }
            self::assertTrue($multipartThrown);
            self::assertTrue($allowOvRollback);
            self::assertFalse($cloudFs->fileExists('banner.png'), 'Multipart overwrite with active/invalid payload must delete committed object');

            $rollbackRef->invoke($presignSvc, $cloudFs, 'untouched.png', $now, $now, true, false);
            self::assertTrue($cloudFs->fileExists('untouched.png'), 'Untouched overwrite target without ETag proof must remain intact');
            $rollbackRef->invoke($presignSvc, $cloudFs, 'bad-overwrite.png', $now, $now, true, true);
            self::assertFalse($cloudFs->fileExists('bad-overwrite.png'), 'Proven overwritten invalid object must be rolled back');

            // 2. StorageQuotaChecker::withQuotaLock() hierarchy, overlapping dir keys & lock upgrade re-entrancy
            $quotaCfg = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    'root_local' => ['driver' => 'LocalFileSystem', 'path' => $workDir . DIRECTORY_SEPARATOR . 'vol'],
                    'sub_local' => ['driver' => 'LocalFileSystem', 'path' => $workDir . DIRECTORY_SEPARATOR . 'vol' . DIRECTORY_SEPARATOR . 'sub'],
                    's3_admin' => ['driver' => 'AwsS3', 'driver_options' => ['bucket' => 'media-bkt', 'region' => 'us-east-1', 'prefix' => '']],
                    's3_tenant' => ['driver' => 'AwsS3', 'driver_options' => ['bucket' => 'media-bkt', 'region' => 'us-east-1', 'prefix' => 'tenants/42']],
                ],
                profiles: [
                    'free' => ['volumes' => ['root_local', 'sub_local', 's3_admin', 's3_tenant']],
                    'capped' => ['volumes' => ['root_local'], 'storage_quota' => '10M'],
                ],
            );
            $quotaChecker = new StorageQuotaChecker(
                new VolumeRegistry($quotaCfg, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver()),
                $normalizer,
                new DirectoryCacheManager(new ArrayAdapter()),
            );
            $freeProf = $quotaCfg->getProfile('free');
            $cappedProf = $quotaCfg->getProfile('capped');
            $heldLocksProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldLocks');
            $heldSharedProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldSharedVolumeLocks');

            $dirKeyRoot = $quotaChecker->withQuotaLock($freeProf, 'root_local', static fn (): string => (string) array_key_first($heldLocksProp->getValue()), true, 'sub/leaf');
            $dirKeySub = $quotaChecker->withQuotaLock($freeProf, 'sub_local', static fn (): string => (string) array_key_first($heldLocksProp->getValue()), true, 'leaf');
            self::assertSame($dirKeyRoot, $dirKeySub, 'Overlapping local directory scopes must map to identical dir_ lock key');

            $s3DirAdmin = $quotaChecker->withQuotaLock($freeProf, 's3_admin', static fn (): string => (string) array_key_first($heldLocksProp->getValue()), true, 'tenants/42/docs');
            $s3DirTenant = $quotaChecker->withQuotaLock($freeProf, 's3_tenant', static fn (): string => (string) array_key_first($heldLocksProp->getValue()), true, 'docs');
            self::assertSame($s3DirAdmin, $s3DirTenant, 'Overlapping S3 directory scopes must map to identical dir_ lock key');

            $exclusiveThenDirOk = $quotaChecker->withQuotaLock($cappedProf, 'root_local', static function () use ($quotaChecker, $freeProf, $heldLocksProp, $heldSharedProp): bool {
                $inner = $quotaChecker->withQuotaLock($freeProf, 'root_local', static function () use ($quotaChecker, $freeProf): string {
                    return $quotaChecker->withQuotaLock($freeProf, 'root_local', static fn (): string => 'inner-dir', true, 'other');
                }, true, 'sub');

                return $inner === 'inner-dir' && $heldSharedProp->getValue() === [] && $heldLocksProp->getValue() !== [];
            });
            self::assertTrue($exclusiveThenDirOk, 'Exclusive volume -> dir-scoped -> dir-scoped lock nesting must succeed cleanly');

            $upgradeBlocked = false;
            $quotaChecker->withQuotaLock($freeProf, 'root_local', static function () use ($quotaChecker, $cappedProf, &$upgradeBlocked): void {
                try {
                    $quotaChecker->withQuotaLock($cappedProf, 'root_local', static fn (): string => 'never');
                } catch (FileManagerException) {
                    $upgradeBlocked = true;
                }
            }, true, 'sub');
            self::assertTrue($upgradeBlocked, 'Dir-scoped -> exclusive volume lock upgrade must fail closed to prevent cross-process AB-BA flock deadlocks');
            self::assertSame([], $heldLocksProp->getValue());
            self::assertSame([], $heldSharedProp->getValue());

            // 3. CloudPathReservationStore normalized basename keys across overlapping S3 prefixes
            $adminDirKey = $normalizer->buildCanonicalKey($s3AdminVol, 'tenants/42', $workDir);
            $tenantDirKey = $normalizer->buildCanonicalKey($s3TenantVol, '', $workDir);
            self::assertSame($adminDirKey, $tenantDirKey);

            CloudPathReservationStore::withLockedReservations($adminDirKey, static function (array &$reserved, int $now): void {
                $reserved['tenants/42/report.pdf'] = $now + 60;
            });
            $reservationsToRelease[] = [$adminDirKey, 'report.pdf'];
            self::assertArrayHasKey('report.pdf', CloudPathReservationStore::snapshot($tenantDirKey));
            self::assertTrue(CloudPathReservationStore::isReserved($tenantDirKey, 'report.pdf'));
            self::assertTrue(CloudPathReservationStore::isReserved($adminDirKey, 'tenants/42/report.pdf'));

            $tenantInitiateBlocked = false;
            try {
                $presignSvc->initiate($rejProfile, '', 'report.pdf', 100, 'application/pdf', 's3_tenant');
            } catch (UploadValidationException) {
                $tenantInitiateBlocked = true;
            }
            self::assertTrue($tenantInitiateBlocked, 'Tenant S3 initiate() must see Admin-prefix reservation for report.pdf');
            CloudPathReservationStore::release($tenantDirKey, 'report.pdf');
            self::assertFalse(CloudPathReservationStore::isReserved($adminDirKey, 'tenants/42/report.pdf'));

            // 4. ZipArchiveService::claimCloudExtractTarget() atomic rename checks live listing + reserves result
            $destDirKey = $normalizer->buildCanonicalKey($s3AdminVol, 'dest', $workDir);
            CloudPathReservationStore::withLockedReservations($destDirKey, static function (array &$reserved, int $now): void {
                $reserved['report.pdf'] = $now + 60;
            });
            $reservationsToRelease[] = [$destDirKey, 'report.pdf'];
            $cloudFs->write('dest/report-1.pdf', 'live-on-s3-after-stale-snapshot');

            $zipSvc = new ZipArchiveService($presignReg, $normalizer, $guard, new SvgSanitizer(), $allowAllChecker, $dispatcher);
            $claimRef = new ReflectionMethod($zipSvc, 'claimCloudExtractTarget');
            $heldZipRes = [];
            $claimResult = $claimRef->invokeArgs($zipSvc, [$cloudFs, $renProfile, $s3AdminVol, 'dest/report.pdf', [], &$heldZipRes]);
            self::assertSame(['dest/report-2.pdf', false], $claimResult);
            self::assertTrue(CloudPathReservationStore::isReserved($destDirKey, 'dest/report-2.pdf'));
            self::assertSame('dest/report-2.pdf', $heldZipRes[$destDirKey]['report-2.pdf'] ?? null);
            $reservationsToRelease[] = [$destDirKey, 'dest/report-2.pdf'];
            CloudPathReservationStore::release($destDirKey, 'dest/report-2.pdf');
            CloudPathReservationStore::release($destDirKey, 'dest/report.pdf');

            // 5. FileOperationsService & TrashManager::restore() hold cloud reservations while cloud writes run
            $cloudFs->write('old.txt', 'hello');
            $cloudFs->write('a.txt', 'alpha');
            $cloudFs->write('b.txt', 'beta');

            $rootDirKey = $normalizer->buildCanonicalKey($s3AdminVol, '', $workDir);
            $observedReservations = [];
            $spyFs = new class($cloudFs, $normalizer, $s3AdminVol, $workDir, $observedReservations) implements FilesystemOperator {
                /** @param array<string, bool> $observedReservations */
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly PathNormalizer $normalizer,
                    private readonly VolumeConfig $vol,
                    private readonly string $workDir,
                    public array &$observedReservations,
                ) {
                }

                private function record(string $op, string $path): void
                {
                    $dirKey = $this->normalizer->buildCanonicalKey($this->vol, PathNormalizer::dirnameUtf8($path), $this->workDir);
                    $this->observedReservations[$op . ':' . $path] = CloudPathReservationStore::isReserved($dirKey, $path);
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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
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
                    $this->record('createDirectory', $location);
                    $this->inner->createDirectory($location, $config);
                }

                public function move(string $source, string $destination, array $config = []): void
                {
                    $this->record('move', $destination);
                    $this->inner->move($source, $destination, $config);
                }

                public function copy(string $source, string $destination, array $config = []): void
                {
                    $this->record('copy', $destination);
                    $this->inner->copy($source, $destination, $config);
                }
            };

            $spyReg = new VolumeRegistry($s3Provider, new class($spyFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });
            $trashMgr = new TrashManager(
                volumeRegistry: $spyReg,
                pathNormalizer: $normalizer,
                eventDispatcher: $dispatcher,
                fileSecurityGuard: $guard,
                authChecker: $allowAllChecker,
                authorizer: $authorizer,
            );
            $ops = new FileOperationsService(
                volumeRegistry: $spyReg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: $trashMgr,
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $dispatcher,
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                authorizer: $authorizer,
            );

            $ops->createFolder($ovProfile, '', 'newdir', 's3_admin');
            self::assertTrue($observedReservations['createDirectory:newdir'] ?? false);
            self::assertFalse(CloudPathReservationStore::isReserved($rootDirKey, 'newdir'));

            $ops->rename($ovProfile, 'old.txt', 'renamed.txt', 's3_admin');
            self::assertTrue($observedReservations['move:renamed.txt'] ?? false);
            self::assertFalse(CloudPathReservationStore::isReserved($rootDirKey, 'renamed.txt'));

            $ops->cloneItem($ovProfile, 'renamed.txt', 'cloned.txt', 's3_admin');
            self::assertTrue($observedReservations['copy:cloned.txt'] ?? false);
            self::assertFalse(CloudPathReservationStore::isReserved($rootDirKey, 'cloned.txt'));

            $ops->moveOrCopy($ovProfile, 'renamed.txt', 'dest', true, 's3_admin', 's3_admin');
            self::assertTrue($observedReservations['copy:dest/renamed.txt'] ?? false);
            self::assertFalse(CloudPathReservationStore::isReserved($destDirKey, 'dest/renamed.txt'));

            $ops->moveOrCopyBatch($ovProfile, ['a.txt', 'b.txt'], 'dest', true, 's3_admin', 's3_admin');
            self::assertTrue($observedReservations['copy:dest/a.txt'] ?? false);
            self::assertTrue($observedReservations['copy:dest/b.txt'] ?? false);
            self::assertFalse(CloudPathReservationStore::isReserved($destDirKey, 'dest/a.txt'));
            self::assertFalse(CloudPathReservationStore::isReserved($destDirKey, 'dest/b.txt'));

            $cloudFs->write('dest/restored.txt', 'trashed-payload');
            $trashedEntry = $trashMgr->moveToTrash($ovProfile, 'dest/restored.txt', 's3_admin');
            $trashMgr->restore($ovProfile, $trashedEntry->id, 's3_admin');
            self::assertTrue($observedReservations['move:dest/restored.txt'] ?? false);
            self::assertFalse(CloudPathReservationStore::isReserved($destDirKey, 'dest/restored.txt'));
        } finally {
            foreach ($reservationsToRelease as [$dirKey, $relPath]) {
                CloudPathReservationStore::release($dirKey, $relPath);
            }
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep60PresignReservationRollbackLocalUploadLockZipLiveReserveCloudBatchLockOverlappingQuotaAndKeyEnterI18nRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_sweep60_' . bin2hex(random_bytes(4));
        mkdir($workDir . DIRECTORY_SEPARATOR . 'local_root' . DIRECTORY_SEPARATOR . 'sub', 0775, true);
        mkdir($workDir . DIRECTORY_SEPARATOR . 'cloud' . DIRECTORY_SEPARATOR . 'dest', 0775, true);

        $normalizer = new PathNormalizer();
        $dispatcher = new EventDispatcher();
        $guard = new FileSecurityGuard();
        $allowAllChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $allowAllChecker->method('isGranted')->willReturn(true);
        $authorizer = new FileManagerAuthorizer($allowAllChecker, true);

        $reservationsToRelease = [];
        try {
            // 1. PresignedUploadService reservation-only ow:true (existed:false) rollback + over-quota delete + deferred kept FileUploadedEvent
            $cloudFs = new Filesystem(new LocalFilesystemAdapter($workDir . DIRECTORY_SEPARATOR . 'cloud'));
            $s3Provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_vol' => ['driver' => 'AwsS3', 'driver_options' => ['bucket' => 'bkt60-' . substr(basename($workDir), -8), 'region' => 'us-east-1']],
                    'local_root' => ['driver' => 'LocalFileSystem', 'path' => $workDir . DIRECTORY_SEPARATOR . 'local_root'],
                    'local_sub' => ['driver' => 'LocalFileSystem', 'path' => $workDir . DIRECTORY_SEPARATOR . 'local_root' . DIRECTORY_SEPARATOR . 'sub'],
                ],
                profiles: [
                    'ov' => [
                        'volumes' => ['s3_vol', 'local_root', 'local_sub'],
                        'overwrite_policy' => 'overwrite',
                        'direct_upload' => ['enabled' => true],
                        'zip' => ['enabled' => true, 'allow_extract' => true],
                        'security' => ['voter_enabled' => false],
                    ],
                    'capped_s3' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'overwrite',
                        'storage_quota' => '100',
                        'direct_upload' => ['enabled' => true],
                        'security' => ['voter_enabled' => false],
                    ],
                    'local_free' => [
                        'volumes' => ['local_root', 'local_sub'],
                        'overwrite_policy' => 'overwrite',
                        'security' => ['voter_enabled' => false],
                    ],
                    'local_capped' => [
                        'volumes' => ['local_root', 'local_sub'],
                        'overwrite_policy' => 'overwrite',
                        'storage_quota' => '10M',
                        'security' => ['voter_enabled' => false],
                    ],
                    'nopager_keys' => [
                        'volumes' => ['local_root'],
                        'ui' => ['show_pagination' => false, 'keyboard_shortcuts' => true],
                    ],
                    'nopager_nokeys' => [
                        'volumes' => ['local_root'],
                        'ui' => ['show_pagination' => false, 'keyboard_shortcuts' => false],
                    ],
                ],
            );

            $ovProf = $s3Provider->getProfile('ov');
            $cappedS3Prof = $s3Provider->getProfile('capped_s3');
            $s3Vol = $s3Provider->getVolume('s3_vol');
            $rootCanonDir = $normalizer->buildCanonicalKey($s3Vol, '', $workDir);

            $cloudReg = new VolumeRegistry($s3Provider, new class($cloudFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });
            $quotaChecker = new StorageQuotaChecker($cloudReg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()));
            $heldLocksProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldLocks');
            $heldSharedProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldSharedVolumeLocks');

            $eventsInsideLock = [];
            $dispatchedEvents = [];
            $spyDispatcher = new EventDispatcher();
            $spyDispatcher->addListener(FileUploadedEvent::class, static function (FileUploadedEvent $ev) use (&$dispatchedEvents, &$eventsInsideLock, $heldLocksProp): void {
                $eventsInsideLock[] = $heldLocksProp->getValue();
                $dispatchedEvents[] = $ev;
            });

            $presignSvc = new PresignedUploadService(
                volumeRegistry: $cloudReg,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $spyDispatcher,
                quotaChecker: $quotaChecker,
                authorizer: $authorizer,
                signingSecret: 'sweep60-secret-key-0123456789abc',
                presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
            );

            // Token 1 reserves non-existent target -> discarded -> Token 2 gets ow:true, existed:false -> active payload must roll back!
            $t1 = $presignSvc->initiate($ovProf, '', 'evil.png', 38, 'image/png', 's3_vol');
            $reservationsToRelease[] = [$rootCanonDir, 'evil.png'];
            $t2 = $presignSvc->initiate($ovProf, '', 'evil.png', 38, 'image/png', 's3_vol');
            $cloudFs->write('evil.png', '<html><script>alert(1)</script></html>');
            $evilThrown = false;
            try {
                $presignSvc->complete($ovProf, $t2['completionToken'], 's3_vol');
            } catch (UploadValidationException) {
                $evilThrown = true;
            }
            self::assertTrue($evilThrown);
            self::assertFalse($cloudFs->fileExists('evil.png'), 'Reservation-only ow:true single-PUT must roll back disallowed content');
            CloudPathReservationStore::release($rootCanonDir, 'evil.png');

            // Over-quota on reservation-only ow:true (existed:false) must delete excess object
            $qt1 = $presignSvc->initiate($cappedS3Prof, '', 'big.txt', 25, 'text/plain', 's3_vol');
            $reservationsToRelease[] = [$rootCanonDir, 'big.txt'];
            $qt2 = $presignSvc->initiate($cappedS3Prof, '', 'big.txt', 25, 'text/plain', 's3_vol');
            $cloudFs->write('filler.txt', str_repeat('f', 80));
            $cloudFs->write('big.txt', str_repeat('a', 25));
            $quotaNewThrown = false;
            try {
                $presignSvc->complete($cappedS3Prof, $qt2['completionToken'], 's3_vol');
            } catch (UploadValidationException) {
                $quotaNewThrown = true;
            }
            self::assertTrue($quotaNewThrown);
            self::assertFalse($cloudFs->fileExists('big.txt'), 'Reservation-only ow:true over-quota upload (existed:false) must be deleted');
            CloudPathReservationStore::release($rootCanonDir, 'big.txt');

            // Over-quota on genuine pre-existing object (existed:true) keeps object & dispatches FileUploadedEvent with actualSize/mime AFTER releasing quota lock
            $cloudFs->delete('filler.txt');
            $cloudFs->write('existing.txt', str_repeat('x', 80));
            $eq = $presignSvc->initiate($cappedS3Prof, '', 'existing.txt', 90, 'text/plain', 's3_vol');
            $cloudFs->write('filler2.txt', str_repeat('z', 30));
            $cloudFs->write('existing.txt', str_repeat('y', 90));
            $dispatchedEvents = [];
            $eventsInsideLock = [];
            $quotaExistingThrown = false;
            try {
                $presignSvc->complete($cappedS3Prof, $eq['completionToken'], 's3_vol');
            } catch (UploadValidationException) {
                $quotaExistingThrown = true;
            }
            self::assertTrue($quotaExistingThrown);
            self::assertTrue($cloudFs->fileExists('existing.txt'));
            self::assertCount(1, $dispatchedEvents);
            self::assertSame(90, $dispatchedEvents[0]->size);
            self::assertSame('text/plain', $dispatchedEvents[0]->mimeType);
            self::assertSame([[]], $eventsInsideLock, 'Kept-overwrite FileUploadedEvent must dispatch strictly AFTER withQuotaLock() releases');

            // 2. UploadManager local overwrite with storage_quota=null must still acquire withQuotaLock()
            $localFs = new Filesystem(new LocalFilesystemAdapter($workDir . DIRECTORY_SEPARATOR . 'local_root'));
            $localSpyLocks = [];
            $localSpyFs = new class($localFs, $heldLocksProp, $heldSharedProp, $localSpyLocks) implements FilesystemOperator {
                /** @param list<array{held: array<string, int>, shared: array<string, int>}> $localSpyLocks */
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly ReflectionProperty $heldLocksProp,
                    private readonly ReflectionProperty $heldSharedProp,
                    public array &$localSpyLocks,
                ) {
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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    $this->localSpyLocks[] = ['held' => $this->heldLocksProp->getValue(), 'shared' => $this->heldSharedProp->getValue()];
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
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
            $localReg = new VolumeRegistry($s3Provider, new class($localSpyFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });
            $localQuotaChecker = new StorageQuotaChecker($localReg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()));
            $uploadMgr = new UploadManager($localReg, $normalizer, new FilenameNormalizer(), $dispatcher, quotaChecker: $localQuotaChecker, authorizer: $authorizer);
            $tmpUpload = $workDir . DIRECTORY_SEPARATOR . 'up.txt';
            file_put_contents($tmpUpload, 'hello local overwrite lock');
            $finalizeRef = new ReflectionMethod($uploadMgr, 'finalizeFile');
            $finalizeRef->invoke($uploadMgr, $s3Provider->getProfile('local_free'), $tmpUpload, 'up.txt', '', 'local_root');
            self::assertNotEmpty($localSpyLocks);
            self::assertCount(1, $localSpyLocks[0]['held'], 'Local overwrite upload must hold dir_XX lock');
            self::assertNotEmpty($localSpyLocks[0]['shared'], 'Local overwrite upload must hold LOCK_SH on volume lock');

            // 3. ZipArchiveService::claimCloudExtractTarget() live file probe + deferred cloud dir reservation
            $zipSvc = new ZipArchiveService($cloudReg, $normalizer, $guard, new SvgSanitizer(), $allowAllChecker, $dispatcher);
            $claimRef = new ReflectionMethod($zipSvc, 'claimCloudExtractTarget');
            $cloudFs->write('dest/late.txt', 'appeared-after-snapshot');
            $heldZipRes = [];
            // Empty/stale $destSnapshot lacks dest/late.txt, yet ov profile must see live fileExists() => isOverwriting = true!
            $claimLive = $claimRef->invokeArgs($zipSvc, [$cloudFs, $ovProf, $s3Vol, 'dest/late.txt', [], &$heldZipRes]);
            self::assertSame(['dest/late.txt', true], $claimLive);

            $reserveZipDirRef = new ReflectionMethod($zipSvc, 'reserveCloudExtractDirectory');
            $assertAncRef = new ReflectionMethod($zipSvc, 'assertNoAncestorFileCollision');
            $heldDirRes = [];
            $reserveZipDirRef->invokeArgs($zipSvc, [$cloudFs, $ovProf, $s3Vol, 'dest/deferred', &$heldDirRes]);
            $destCanonDir = $normalizer->buildCanonicalKey($s3Vol, 'dest', $workDir);
            $reservationsToRelease[] = [$destCanonDir, 'dest/late.txt'];
            self::assertTrue(CloudPathReservationStore::isReserved($destCanonDir, 'dest/deferred'));
            self::assertTrue(CloudPathReservationStore::isDirectoryReserved($destCanonDir, 'dest/deferred'));
            self::assertFalse(CloudPathReservationStore::isFileReserved($destCanonDir, 'dest/deferred'));
            $verifiedTmp = [];
            // Same archive's $createdDirPaths=['dest/deferred' => true] must not fail ancestor check on dest/deferred/child.txt
            $assertAncRef->invokeArgs($zipSvc, [$cloudFs, 'dest/deferred', &$verifiedTmp, null, $ovProf, $s3Vol, ['dest/deferred' => true]]);
            CloudPathReservationStore::releaseDirectoryLease(
                $destCanonDir,
                $heldDirRes[$destCanonDir]['deferred']['path'],
                $heldDirRes[$destCanonDir]['deferred']['leaseId'],
            );

            // 4. StorageQuotaChecker overlapping volume lock chains (sub_local acquires BOTH root + sub volume locks; root exclusive acquires BOTH in sorted order)
            $freeLocalProf = $s3Provider->getProfile('local_free');
            $cappedLocalProf = $s3Provider->getProfile('local_capped');
            $stripeFor = static function (string $dir): string {
                $norm = rtrim(str_replace('\\', '/', (string) (realpath($dir) ?: $dir)), '/');
                if (DIRECTORY_SEPARATOR === '\\') {
                    $norm = strtolower($norm);
                }

                return 'quota_' . substr(hash('sha256', 'local|' . $norm), 0, 3);
            };
            $rootStripe = $stripeFor($workDir . DIRECTORY_SEPARATOR . 'local_root');
            $subStripe = $stripeFor($workDir . DIRECTORY_SEPARATOR . 'local_root' . DIRECTORY_SEPARATOR . 'sub');
            $subSharedKeys = $localQuotaChecker->withQuotaLock($freeLocalProf, 'local_sub', static function () use ($heldSharedProp, $heldLocksProp): array {
                self::assertCount(1, $heldLocksProp->getValue());

                return array_keys($heldSharedProp->getValue());
            }, true, 'leaf');
            self::assertContains($rootStripe, $subSharedKeys, 'Dir-scoped op on local_sub must hold LOCK_SH on root_local');
            self::assertContains($subStripe, $subSharedKeys, 'Dir-scoped op on local_sub must hold LOCK_SH on local_sub');

            $rootExclKeys = $localQuotaChecker->withQuotaLock($cappedLocalProf, 'local_root', static fn (): array => array_keys($heldLocksProp->getValue()));
            self::assertContains($rootStripe, $rootExclKeys, 'Exclusive op on root_local must hold LOCK_EX on root_local');
            self::assertContains($subStripe, $rootExclKeys, 'Exclusive op on root_local must hold LOCK_EX on overlapping local_sub');
            $sortedExcl = $rootExclKeys;
            sort($sortedExcl, SORT_STRING);
            self::assertSame($sortedExcl, $rootExclKeys);

            // 5. FileOperationsService::rename() with quotaChecker=null still probes live inside reserveCloudPathIfRemote()
            $cloudFs->write('ren-src.txt', 'src');
            $cloudFs->write('ren-dst.txt', 'already-there');
            $opsNoQuota = new FileOperationsService(
                volumeRegistry: $cloudReg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: new TrashManager(
                    volumeRegistry: $cloudReg,
                    pathNormalizer: $normalizer,
                    eventDispatcher: $dispatcher,
                    fileSecurityGuard: $guard,
                    authChecker: $allowAllChecker,
                    authorizer: $authorizer,
                ),
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $dispatcher,
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                authorizer: $authorizer,
            );
            $renameCollisionThrown = false;
            try {
                $opsNoQuota->rename($ovProf, 'ren-src.txt', 'ren-dst.txt', 's3_vol');
            } catch (FileManagerException) {
                $renameCollisionThrown = true;
            }
            self::assertTrue($renameCollisionThrown);

            // 6. BrowserComponent::collectUiI18nExclusions() keeps ui.key_enter when show_pagination=false & keyboard_shortcuts=true
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $lister = new DirectoryLister($localReg, $normalizer, $cacheMgr, new NullMetadataStorage(), $guard, authorizer: $authorizer);
            $compKeysOn = new BrowserComponent(
                configProvider: $s3Provider,
                volumeRegistry: $localReg,
                directoryLister: $lister,
                trashManager: null,
                thumbnailManager: null,
                zipArchiveService: null,
                pathNormalizer: $normalizer,
                urlGenerator: $this->createStub(UrlGeneratorInterface::class),
                iconSetRegistry: new IconSetRegistry($workDir),
                csrfValidator: new CsrfRequestValidator(),
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                authorizer: $authorizer,
            );
            $compKeysOn->mount(profile: 'nopager_keys', volume: 'local_root', path: '');
            self::assertArrayHasKey('ui.key_enter', $compKeysOn->getI18nJson());

            $compKeysOff = new BrowserComponent(
                configProvider: $s3Provider,
                volumeRegistry: $localReg,
                directoryLister: $lister,
                trashManager: null,
                thumbnailManager: null,
                zipArchiveService: null,
                pathNormalizer: $normalizer,
                urlGenerator: $this->createStub(UrlGeneratorInterface::class),
                iconSetRegistry: new IconSetRegistry($workDir),
                csrfValidator: new CsrfRequestValidator(),
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                authorizer: $authorizer,
            );
            $compKeysOff->mount(profile: 'nopager_nokeys', volume: 'local_root', path: '');
            self::assertArrayNotHasKey('ui.key_enter', $compKeysOff->getI18nJson());
        } finally {
            foreach ($reservationsToRelease as [$dirKey, $relPath]) {
                CloudPathReservationStore::release($dirKey, $relPath);
            }
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep61ImplicitOverlappingQuotaLocksImageEditorOverwriteLockAndExistenceZipCloudAncestorReservationAndClearCacheAuthzRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_sweep61_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0775, true);
        $sharedUploadsDir = $workDir . DIRECTORY_SEPARATOR . 'shared_uploads';
        mkdir($sharedUploadsDir, 0775, true);
        $nonExistentNestedDir = $sharedUploadsDir . DIRECTORY_SEPARATOR . 'nonexistent_sub' . DIRECTORY_SEPARATOR . 'nested';
        $imgRootDir = $workDir . DIRECTORY_SEPARATOR . 'img_root';
        mkdir($imgRootDir, 0775, true);

        $normalizer = new PathNormalizer();
        $guard = new FileSecurityGuard();
        $dispatcher = new EventDispatcher();
        $heldLocksProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldLocks');
        $heldSharedProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldSharedVolumeLocks');
        $reservationsToRelease = [];

        try {
            // 1. Implicit overlapping volumes + name collision + non-existent nested local root
            $provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'shared' => ['driver' => 'LocalFileSystem', 'path' => $sharedUploadsDir, 'url_prefix' => '/shared'],
                    'img_vol' => ['driver' => 'LocalFileSystem', 'path' => $imgRootDir, 'url_prefix' => '/img'],
                    'cloud_vol' => [
                        'driver' => 'AwsS3',
                        'driver_options' => ['endpoint' => 'https://s3.example.test', 'bucket' => 'bkt', 'region' => 'us-east-1', 'prefix' => 'ziproot'],
                        'url_prefix' => 'https://cdn.example.test/ziproot',
                    ],
                ],
                profiles: [
                    'shared' => [
                        'volumes' => [],
                        'path' => $nonExistentNestedDir,
                        'storage_quota' => '50M',
                        'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                    ],
                    'shared_free' => [
                        'volumes' => [],
                        'path' => $nonExistentNestedDir,
                        'storage_quota' => null,
                        'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                    ],
                    'implicit_parent' => [
                        'volumes' => [],
                        'path' => $sharedUploadsDir,
                        'storage_quota' => '100M',
                        'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                    ],
                    'named_parent' => [
                        'volumes' => ['shared'],
                        'storage_quota' => '100M',
                        'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                    ],
                    'img_free' => [
                        'volumes' => ['img_vol'],
                        'storage_quota' => null,
                        'overwrite_policy' => 'overwrite',
                        'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                        'thumbnail' => ['enabled' => false],
                    ],
                    'cloud_zip' => [
                        'volumes' => ['cloud_vol'],
                        'storage_quota' => null,
                        'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                        'zip' => ['enabled' => true, 'allow_extract' => true],
                    ],
                    'cache_prof' => [
                        'volumes' => ['img_vol'],
                        'cache' => ['enabled' => true, 'ttl' => 60],
                        'security' => ['csrf_protection' => false, 'voter_enabled' => true],
                    ],
                ],
            );

            $allowAllChecker = $this->createStub(AuthorizationCheckerInterface::class);
            $allowAllChecker->method('isGranted')->willReturn(true);
            $allowAuthorizer = new FileManagerAuthorizer($allowAllChecker);

            $baseReg = new VolumeRegistry($provider, $this->createStub(StorageFactoryInterface::class));
            $overlapQuotaChecker = new StorageQuotaChecker($baseReg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()));

            $sharedImplicitProf = $provider->getProfile('shared');
            $sharedFreeImplicitProf = $provider->getProfile('shared_free');
            $implicitParentProf = $provider->getProfile('implicit_parent');
            // Implicit profile "shared" (name collides with global volume "shared" & points to non-existent child)
            // must lock BOTH physical roots hierarchically: LOCK_EX on its own child root and LOCK_SH on the
            // strict ancestor root (allowing sibling tenants to run in parallel while excluding parent LOCK_EX).
            $parentRealNorm = rtrim(str_replace('\\', '/', (string) (realpath($sharedUploadsDir) ?: $sharedUploadsDir)), '/');
            $childNorm = $parentRealNorm . '/nonexistent_sub/nested';
            if (DIRECTORY_SEPARATOR === '\\') {
                $parentRealNorm = strtolower($parentRealNorm);
                $childNorm = strtolower($childNorm);
            }
            $parentStripe = 'quota_' . substr(hash('sha256', 'local|' . $parentRealNorm), 0, 3);
            $childStripe = 'quota_' . substr(hash('sha256', 'local|' . $childNorm), 0, 3);
            $sharedHeld = $overlapQuotaChecker->withQuotaLock($sharedImplicitProf, 'shared', static fn (): array => [
                'ex' => array_keys($heldLocksProp->getValue()),
                'sh' => array_keys($heldSharedProp->getValue()),
            ]);
            self::assertContains($childStripe, $sharedHeld['ex'], 'Implicit child profile must hold LOCK_EX on its own physical root');
            self::assertContains($parentStripe, $sharedHeld['sh'], 'Implicit child profile must hold LOCK_SH on its strict ancestor physical root');

            $sharedDirHeld = $overlapQuotaChecker->withQuotaLock($sharedFreeImplicitProf, 'shared_free', static function () use ($heldLocksProp, $heldSharedProp): array {
                return [
                    'dir' => array_keys($heldLocksProp->getValue()),
                    'shared' => array_keys($heldSharedProp->getValue()),
                ];
            }, true, 'avatars');
            self::assertCount(1, $sharedDirHeld['dir']);
            self::assertContains($childStripe, $sharedDirHeld['shared'], 'Dir-scoped lock on implicit quota-free child must hold LOCK_SH on child volume lock');
            self::assertContains($parentStripe, $sharedDirHeld['shared'], 'Dir-scoped lock on implicit quota-free child must hold LOCK_SH on parent volume lock');

            $parentExclKeys = $overlapQuotaChecker->withQuotaLock($implicitParentProf, 'implicit_parent', static fn (): array => array_keys($heldLocksProp->getValue()));
            self::assertContains($parentStripe, $parentExclKeys, 'Exclusive lock on implicit parent must lock parent volume');
            self::assertContains($childStripe, $parentExclKeys, 'Exclusive lock on implicit parent must lock overlapping implicit child volume');

            // 2. ImageEditorController::save() acquires local overwrite lock (storage_quota=null) and aborts if original image disappears before write
            $imgFs = new Filesystem(new LocalFilesystemAdapter($imgRootDir));
            $gdImg = imagecreatetruecolor(2, 2);
            self::assertNotFalse($gdImg);
            ob_start();
            imagepng($gdImg);
            $pngBinary = (string) ob_get_clean();
            imagedestroy($gdImg);
            $imgFs->write('pic.png', $pngBinary);
            $imgFs->write('vanishing.png', $pngBinary);

            $imgSpyLocks = [];
            $deleteOnSecondExists = false;
            $existsCount = 0;
            $spyImgFs = new class($imgFs, $heldLocksProp, $heldSharedProp, $imgSpyLocks, $deleteOnSecondExists, $existsCount, $imgRootDir) implements FilesystemOperator {
                /** @param list<array{held: array<string, int>, shared: array<string, int>}> $imgSpyLocks */
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly ReflectionProperty $heldLocksProp,
                    private readonly ReflectionProperty $heldSharedProp,
                    public array &$imgSpyLocks,
                    public bool &$deleteOnSecondExists,
                    public int &$existsCount,
                    private readonly string $imgRootDir,
                ) {
                }

                public function fileExists(string $location): bool
                {
                    ++$this->existsCount;
                    if ($this->deleteOnSecondExists && $location === 'vanishing.png' && $this->existsCount === 2) {
                        @unlink($this->imgRootDir . DIRECTORY_SEPARATOR . 'vanishing.png');
                    }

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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    $this->imgSpyLocks[] = ['held' => $this->heldLocksProp->getValue(), 'shared' => $this->heldSharedProp->getValue()];
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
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
            $imgReg = new VolumeRegistry($provider, new class($spyImgFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });
            $imgQuota = new StorageQuotaChecker($imgReg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()));
            $editorCtrl = new ImageEditorController(
                configProvider: $provider,
                volumeRegistry: $imgReg,
                pathNormalizer: $normalizer,
                thumbnailManager: new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()),
                csrfValidator: new CsrfRequestValidator(),
                eventDispatcher: $dispatcher,
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                quotaChecker: $imgQuota,
                authorizer: $allowAuthorizer,
            );

            $uploadTmp1 = $workDir . DIRECTORY_SEPARATOR . 'edit1.png';
            file_put_contents($uploadTmp1, $pngBinary);
            $req1 = Request::create('/edit-image', 'POST', [
                'profile' => 'img_free',
                'volume' => 'img_vol',
                'path' => 'pic.png',
                'saveMode' => 'overwrite',
            ], [], [
                'file' => new UploadedFile($uploadTmp1, 'pic.png', 'image/png', null, true),
            ]);
            $res1 = ($editorCtrl)($req1);
            $body1 = json_decode((string) $res1->getContent(), true);
            self::assertIsArray($body1);
            self::assertTrue($body1['ok'] ?? false);
            self::assertNotEmpty($imgSpyLocks);
            self::assertCount(1, $imgSpyLocks[0]['held'], 'Local overwrite in ImageEditorController must acquire dir_XX lock');
            self::assertNotEmpty($imgSpyLocks[0]['shared'], 'Local overwrite in ImageEditorController must acquire LOCK_SH on volume lock');

            $uploadTmp2 = $workDir . DIRECTORY_SEPARATOR . 'edit2.png';
            file_put_contents($uploadTmp2, $pngBinary);
            $deleteOnSecondExists = true;
            $existsCount = 0;
            $req2 = Request::create('/edit-image', 'POST', [
                'profile' => 'img_free',
                'volume' => 'img_vol',
                'path' => 'vanishing.png',
                'saveMode' => 'overwrite',
            ], [], [
                'file' => new UploadedFile($uploadTmp2, 'vanishing.png', 'image/png', null, true),
            ]);
            $res2 = ($editorCtrl)($req2);
            $body2 = json_decode((string) $res2->getContent(), true);
            self::assertIsArray($body2);
            self::assertFalse($body2['ok'] ?? true, 'ImageEditorController overwrite must fail when original image vanishes before write lock');
            self::assertSame(422, $res2->getStatusCode());
            self::assertFileDoesNotExist($imgRootDir . DIRECTORY_SEPARATOR . 'vanishing.png', 'Missing original image must never be resurrected on overwrite');

            // 3. ZipArchiveService::extractArchive() reserves $destBase and implicit parent dirs on non-local volumes
            $cloudStorageRoot = $workDir . DIRECTORY_SEPARATOR . 'cloud_backing';
            mkdir($cloudStorageRoot, 0775, true);
            $backingFs = new Filesystem(new LocalFilesystemAdapter($cloudStorageRoot));
            $zipFile = $workDir . DIRECTORY_SEPARATOR . 'nested.zip';
            $za = new ZipArchive();
            self::assertTrue($za->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $za->addFromString('sub/nested/hello.txt', 'hello zip');
            $za->close();
            $streamZip = fopen($zipFile, 'rb');
            self::assertNotFalse($streamZip);
            $backingFs->writeStream('nested.zip', $streamZip);
            fclose($streamZip);

            $cloudVol = $provider->getVolume('cloud_vol');
            $cloudProfile = $provider->getProfile('cloud_zip');
            $reservedDuringExtract = [];
            $spyCloudFs = new class($backingFs, $normalizer, $cloudVol, $cloudProfile, $reservedDuringExtract) implements FilesystemOperator {
                /** @param array<string, bool> $reservedDuringExtract */
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly PathNormalizer $normalizer,
                    private readonly VolumeConfig $volume,
                    private readonly ProfileConfig $profile,
                    public array &$reservedDuringExtract,
                ) {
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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    foreach (['nested', 'nested/sub', 'nested/sub/nested', 'nested/sub/nested/hello.txt'] as $checkPath) {
                        $dirKey = $this->normalizer->buildCanonicalKey($this->volume, PathNormalizer::dirnameUtf8($checkPath), $this->profile->basePath);
                        $this->reservedDuringExtract[$checkPath] = CloudPathReservationStore::isReserved($dirKey, $checkPath);
                    }
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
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
            $cloudReg = new VolumeRegistry($provider, new class($spyCloudFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });
            $zipSvc = new ZipArchiveService($cloudReg, $normalizer, $guard, new SvgSanitizer(), $allowAllChecker, $dispatcher);
            $extractRes = $zipSvc->extractArchive($cloudProfile, 'nested.zip', null, 'cloud_vol');
            self::assertSame(1, $extractRes['extracted']);
            self::assertTrue($reservedDuringExtract['nested'] ?? false, '$destBase must be reserved in CloudPathReservationStore during cloud extraction');
            self::assertTrue($reservedDuringExtract['nested/sub'] ?? false, 'Intermediate implicit cloud directory must be reserved during extraction');
            self::assertTrue($reservedDuringExtract['nested/sub/nested'] ?? false, 'Implicit file parent cloud directory must be reserved during extraction');
            self::assertTrue($reservedDuringExtract['nested/sub/nested/hello.txt'] ?? false);
            foreach (['nested', 'nested/sub', 'nested/sub/nested', 'nested/sub/nested/hello.txt'] as $relCheck) {
                $chkDirKey = $normalizer->buildCanonicalKey($cloudVol, PathNormalizer::dirnameUtf8($relCheck), $cloudProfile->basePath);
                self::assertFalse(CloudPathReservationStore::isReserved($chkDirKey, $relCheck), 'Cloud extraction must release all reservations after completion');
            }

            // 4. ApiController::handleClearCache() requires CLEAR_CACHE on '' before invalidating TREE_CACHE_KEY
            $cachePool = new ArrayAdapter();
            $cacheMgr = new DirectoryCacheManager($cachePool);
            $imgVolCfg = $provider->getVolume('img_vol');
            $cacheProf = $provider->getProfile('cache_prof');
            $aliceDirKey = $normalizer->buildCanonicalKey($imgVolCfg, 'users/alice', $cacheProf->basePath);
            $treeKey = $normalizer->buildCanonicalKey($imgVolCfg, DirectoryLister::TREE_CACHE_KEY, $cacheProf->basePath);
            $cacheMgr->remember($cacheProf, $aliceDirKey, static fn (): array => ['alice']);
            $cacheMgr->remember($cacheProf, $treeKey, static fn (): array => ['tree']);
            self::assertTrue($cacheMgr->peek($cacheProf, $aliceDirKey)['hit']);
            self::assertTrue($cacheMgr->peek($cacheProf, $treeKey)['hit']);

            $scopedChecker = $this->createStub(AuthorizationCheckerInterface::class);
            $scopedChecker->method('isGranted')->willReturnCallback(
                static function (mixed $attribute, mixed $subject = null): bool {
                    if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::CLEAR_CACHE && $subject->path === '') {
                        return false;
                    }

                    return true;
                },
            );
            $apiRestricted = new ApiController(
                configProvider: $provider,
                volumeRegistry: $baseReg,
                cacheManager: $cacheMgr,
                pathNormalizer: $normalizer,
                authChecker: $scopedChecker,
                fileSecurityGuard: $guard,
            );
            $clearReq = Request::create('/action', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
                'action' => 'clearCache',
                'profile' => 'cache_prof',
                'volume' => 'img_vol',
                'path' => 'users/alice',
                'scope' => 'dir',
            ], JSON_THROW_ON_ERROR));
            $clearRes = $apiRestricted->action($clearReq);
            self::assertSame(200, $clearRes->getStatusCode());
            self::assertFalse($cacheMgr->peek($cacheProf, $aliceDirKey)['hit'], 'Targeted directory cache must be invalidated');
            self::assertTrue($cacheMgr->peek($cacheProf, $treeKey)['hit'], 'Shared TREE_CACHE_KEY must NOT be invalidated when root CLEAR_CACHE is denied');

            $apiFull = new ApiController(
                configProvider: $provider,
                volumeRegistry: $baseReg,
                cacheManager: $cacheMgr,
                pathNormalizer: $normalizer,
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
            );
            $clearReq2 = Request::create('/action', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
                'action' => 'clearCache',
                'profile' => 'cache_prof',
                'volume' => 'img_vol',
                'path' => 'users/alice',
                'scope' => 'dir',
            ], JSON_THROW_ON_ERROR));
            $clearRes2 = $apiFull->action($clearReq2);
            self::assertSame(200, $clearRes2->getStatusCode());
            self::assertFalse($cacheMgr->peek($cacheProf, $treeKey)['hit'], 'TREE_CACHE_KEY must be invalidated when both VIEW and CLEAR_CACHE on root are granted');
        } finally {
            foreach ($reservationsToRelease as [$dirKey, $relPath]) {
                CloudPathReservationStore::release($dirKey, $relPath);
            }
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep62TypedCloudDirLeasesZipMixedCaseSelfCollisionConcurrentUploadCompletionAndCoreI18nFolderLabelRegressions(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_sweep62_' . bin2hex(random_bytes(6));
        $cloudRoot = $workDir . DIRECTORY_SEPARATOR . 'cloud';
        $localRoot = $workDir . DIRECTORY_SEPARATOR . 'local';
        mkdir($cloudRoot . DIRECTORY_SEPARATOR . 'photos' . DIRECTORY_SEPARATOR . 'team', 0775, true);
        mkdir($localRoot, 0775, true);

        $normalizer = new PathNormalizer();
        $guard = new FileSecurityGuard();
        $dispatcher = new EventDispatcher();
        $allowAllChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $allowAllChecker->method('isGranted')->willReturn(true);
        $allowAuthorizer = new FileManagerAuthorizer($allowAllChecker, false);

        try {
            $provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    's3_vol' => [
                        'driver' => 'AwsS3',
                        'driver_options' => ['endpoint' => 'https://s3.example.test', 'bucket' => 'bkt62', 'region' => 'us-east-1'],
                        'url_prefix' => 'https://cdn.example.test',
                    ],
                    'local_vol' => [
                        'driver' => 'LocalFileSystem',
                        'path' => $localRoot,
                        'url_prefix' => '/local',
                    ],
                ],
                profiles: [
                    'cloud_ov' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'overwrite',
                        'direct_upload' => ['enabled' => true],
                        'zip' => ['enabled' => true, 'allow_extract' => true],
                        'security' => ['voter_enabled' => false],
                    ],
                    'grid_card' => [
                        'volumes' => ['local_vol'],
                        'ui' => [
                            'view_mode' => 'grid',
                            'show_view_toggle' => false,
                            'folder_style' => 'card',
                            'show_settings_button' => false,
                        ],
                    ],
                    'grid_tile_settings' => [
                        'volumes' => ['local_vol'],
                        'ui' => [
                            'view_mode' => 'grid',
                            'show_view_toggle' => false,
                            'folder_style' => 'tile',
                            'show_settings_button' => true,
                        ],
                    ],
                    'grid_tile_locked' => [
                        'volumes' => ['local_vol'],
                        'ui' => [
                            'view_mode' => 'grid',
                            'show_view_toggle' => false,
                            'folder_style' => 'tile',
                            'show_settings_button' => false,
                        ],
                    ],
                ],
            );

            $cloudVol = $provider->getVolume('s3_vol');
            $cloudProf = $provider->getProfile('cloud_ov');
            $backingFs = new Filesystem(new LocalFilesystemAdapter($cloudRoot));

            // Co-holdable directory leases check: two concurrent leases share 'photos'; releasing one preserves the other.
            $rootCanonDir = $normalizer->buildCanonicalKey($cloudVol, '', $workDir);
            $leaseA = CloudPathReservationStore::acquireDirectoryLease($rootCanonDir, 'photos');
            $leaseB = CloudPathReservationStore::acquireDirectoryLease($rootCanonDir, 'photos');
            self::assertNotNull($leaseA);
            self::assertNotNull($leaseB);
            self::assertTrue(CloudPathReservationStore::isDirectoryReserved($rootCanonDir, 'photos'));
            self::assertFalse(CloudPathReservationStore::isFileReserved($rootCanonDir, 'photos'));
            CloudPathReservationStore::releaseDirectoryLease($rootCanonDir, 'photos', $leaseA);
            self::assertTrue(CloudPathReservationStore::isDirectoryReserved($rootCanonDir, 'photos'));
            CloudPathReservationStore::releaseDirectoryLease($rootCanonDir, 'photos', $leaseB);
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($rootCanonDir, 'photos'));

            // Prepare archives on cloud backing FS
            $vacZipDisk = $workDir . DIRECTORY_SEPARATOR . 'vacation.zip';
            $za1 = new ZipArchive();
            self::assertTrue($za1->open($vacZipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $za1->addFromString('sub/item.txt', 'hello vacation');
            $za1->close();
            $s1 = fopen($vacZipDisk, 'rb');
            self::assertNotFalse($s1);
            $backingFs->writeStream('photos/vacation.zip', $s1);
            fclose($s1);

            $mixedZipDisk = $workDir . DIRECTORY_SEPARATOR . 'mixed.zip';
            $za2 = new ZipArchive();
            self::assertTrue($za2->open($mixedZipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $za2->addFromString('Images/a.txt', 'upper-case dir');
            $za2->addFromString('images/b.txt', 'lower-case dir');
            $za2->close();
            $s2 = fopen($mixedZipDisk, 'rb');
            self::assertNotFalse($s2);
            $backingFs->writeStream('mixed.zip', $s2);
            fclose($s2);

            $caseCollideZipDisk = $workDir . DIRECTORY_SEPARATOR . 'case_collide.zip';
            $za3 = new ZipArchive();
            self::assertTrue($za3->open($caseCollideZipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $za3->addFromString('Images/a.txt', 'upper-case dir');
            $za3->addFromString('images', 'file colliding with case-insensitive dir lease');
            $za3->close();
            $s3 = fopen($caseCollideZipDisk, 'rb');
            self::assertNotFalse($s3);
            $backingFs->writeStream('case_collide.zip', $s3);
            fclose($s3);

            $inFlightChecksRan = false;
            $inFlightLeaseChecksOk = false;
            $concurrentCompleteOk = false;
            $concurrentFileOntoDirBlocked = false;
            /** @var ?PresignedUploadService $presignRef */
            $presignRef = null;
            $concurrentCompletionToken = null;

            $spyCloudFs = new class($backingFs, $normalizer, $cloudVol, $cloudProf, $inFlightChecksRan, $inFlightLeaseChecksOk, $concurrentCompleteOk, $concurrentFileOntoDirBlocked, $presignRef, $concurrentCompletionToken) implements FilesystemOperator {
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly PathNormalizer $normalizer,
                    private readonly VolumeConfig $cloudVol,
                    private readonly ProfileConfig $cloudProf,
                    public bool &$inFlightChecksRan,
                    public bool &$inFlightLeaseChecksOk,
                    public bool &$concurrentCompleteOk,
                    public bool &$concurrentFileOntoDirBlocked,
                    public ?PresignedUploadService &$presignRef,
                    public ?string &$concurrentCompletionToken,
                ) {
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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    if ($location === 'photos/vacation/sub/item.txt' && !$this->inFlightChecksRan && $this->presignRef !== null && $this->concurrentCompletionToken !== null) {
                        $this->inFlightChecksRan = true;
                        $rootKey = $this->normalizer->buildCanonicalKey($this->cloudVol, '', $this->cloudProf->basePath);
                        $photosKey = $this->normalizer->buildCanonicalKey($this->cloudVol, 'photos', $this->cloudProf->basePath);
                        $this->inFlightLeaseChecksOk = CloudPathReservationStore::isDirectoryReserved($rootKey, 'photos')
                            && !CloudPathReservationStore::isFileReserved($rootKey, 'photos')
                            && CloudPathReservationStore::isDirectoryReserved($photosKey, 'photos/vacation');

                        // Concurrent presigned completion under photos/team must NOT trip on photos dir lease or delete S3 object
                        $this->inner->write('photos/team/video.txt', 'presigned-video-bytes');
                        $compRes = $this->presignRef->complete($this->cloudProf, $this->concurrentCompletionToken, 's3_vol');
                        $this->concurrentCompleteOk = ($compRes['path'] ?? '') === 'photos/team/video.txt' && $this->inner->fileExists('photos/team/video.txt');

                        // Concurrent presigned overwrite initiating a FILE named 'vacation' under photos must fail with folder_exists
                        try {
                            $this->presignRef->initiate($this->cloudProf, 'photos', 'vacation', 12, 'text/plain', 's3_vol');
                        } catch (UploadValidationException $e) {
                            $this->concurrentFileOntoDirBlocked = $e->getTranslationKey() === 'errors.folder_exists';
                        }
                    }
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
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

            $cloudReg = new VolumeRegistry($provider, new class($spyCloudFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });
            $presignRef = new PresignedUploadService(
                volumeRegistry: $cloudReg,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                authorizer: $allowAuthorizer,
                signingSecret: 'sweep62-secret-key-0123456789abc',
                presigner: static fn (): array => ['url' => 'https://s3.example.test/put', 'headers' => []],
            );
            $initTeam = $presignRef->initiate($cloudProf, 'photos/team', 'video.txt', 21, 'text/plain', 's3_vol');
            $concurrentCompletionToken = $initTeam['completionToken'];

            $zipSvc = new ZipArchiveService($cloudReg, $normalizer, $guard, new SvgSanitizer(), $allowAllChecker, $dispatcher);
            $vacRes = $zipSvc->extractArchive($cloudProf, 'photos/vacation.zip', null, 's3_vol');
            self::assertSame(1, $vacRes['extracted']);
            self::assertTrue($inFlightChecksRan);
            self::assertTrue($inFlightLeaseChecksOk, 'In-flight cloud dir leases must distinguish dir leases from file reservations');
            self::assertTrue($concurrentCompleteOk, 'Concurrent PresignedUploadService::complete() under shared dir must succeed and keep uploaded S3 object');
            self::assertTrue($concurrentFileOntoDirBlocked, 'Concurrent upload targeting active directory lease as a file must be rejected');
            self::assertTrue($backingFs->fileExists('photos/team/video.txt'));

            // Mixed-case directories (Images/a.txt & images/b.txt) must both extract without self-collision
            $mixedRes = $zipSvc->extractArchive($cloudProf, 'mixed.zip', null, 's3_vol');
            self::assertSame(2, $mixedRes['extracted']);
            self::assertTrue($backingFs->fileExists('mixed/Images/a.txt'));
            self::assertTrue($backingFs->fileExists('mixed/images/b.txt'));

            // Extracting file 'images' when directory lease 'Images' is held must fail with destination_exists
            $collideThrown = false;
            try {
                $zipSvc->extractArchive($cloudProf, 'case_collide.zip', null, 's3_vol');
            } catch (FileManagerException $e) {
                $collideThrown = $e->getTranslationKey() === 'errors.destination_exists';
            }
            self::assertTrue($collideThrown);

            // BrowserComponent::getCoreI18nJson() keeps empty.folder_label when folder card style is active or settings toggle can enable it
            $localReg = new VolumeRegistry($provider, $this->createStub(StorageFactoryInterface::class));
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $lister = new DirectoryLister($localReg, $normalizer, $cacheMgr, new NullMetadataStorage(), $guard, authorizer: $allowAuthorizer);
            $mkComp = fn (): BrowserComponent => new BrowserComponent(
                configProvider: $provider,
                volumeRegistry: $localReg,
                directoryLister: $lister,
                trashManager: null,
                thumbnailManager: null,
                zipArchiveService: null,
                pathNormalizer: $normalizer,
                urlGenerator: $this->createStub(UrlGeneratorInterface::class),
                iconSetRegistry: new IconSetRegistry($workDir),
                csrfValidator: new CsrfRequestValidator(),
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                authorizer: $allowAuthorizer,
            );

            $cCard = $mkComp();
            $cCard->mount(profile: 'grid_card', volume: 'local_vol', path: '');
            self::assertArrayHasKey('empty.folder_label', $cCard->getCoreI18nJson());

            $cLocked = $mkComp();
            $cLocked->mount(profile: 'grid_tile_locked', volume: 'local_vol', path: '');
            self::assertArrayNotHasKey('empty.folder_label', $cLocked->getCoreI18nJson());
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep63TypedCloudFolderLeasesEvictionPriorityZipCloudOverwriteAndModalFilteredEmptyI18nRegressions(): void
    {
        // 1. Finding #7: CloudPathReservationStore::withLockedReservations() normalized delta preserves existing keys touched with unnormalized casing
        $deltaCanonKey = 'sw63_delta_' . bin2hex(random_bytes(4));
        try {
            CloudPathReservationStore::withLockedReservations($deltaCanonKey, static function (array &$reserved, int $now): void {
                $reserved['photos'] = $now + 60;
            });
            CloudPathReservationStore::withLockedReservations($deltaCanonKey, static function (array &$reserved, int $now): void {
                $reserved['Photos'] = $now + 120;
                unset($reserved['photos']);
            });
            self::assertTrue(CloudPathReservationStore::isFileReserved($deltaCanonKey, 'photos'));
        } finally {
            CloudPathReservationStore::release($deltaCanonKey, 'photos');
        }

        // 2. Finding #4: writeToHandle() preserves protected new short-TTL keys and active directory leases over long-TTL presigned entries
        $shardFp = fopen('php://memory', 'r+b');
        self::assertIsResource($shardFp);
        $now = time();
        $entries = [];
        for ($i = 0; $i < 2005; ++$i) {
            $entries[$deltaCanonKey . "\0file_" . $i . '.bin'] = $now + 3600 + $i;
        }
        $activeDirLeaseKey = $deltaCanonKey . "\0\0active_dir\0a1b2c3d4e5f60708";
        $newShortFileKey = $deltaCanonKey . "\0new_short_upload.bin";
        $entries[$activeDirLeaseKey] = $now + 300;
        $entries[$newShortFileKey] = $now + 120;
        CloudPathReservationStore::writeToHandle($shardFp, $entries, 2000, [$newShortFileKey]);
        $retained = CloudPathReservationStore::readFromHandle($shardFp, $now);
        fclose($shardFp);
        self::assertCount(2000, $retained);
        self::assertArrayHasKey($newShortFileKey, $retained);
        self::assertArrayHasKey($activeDirLeaseKey, $retained);

        // 3. Findings #1, #2, #3, #5, #6, #8: Cloud folder ops + Zip cloud collisions/overwrite + Modal filtered-empty i18n
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_sw63_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0755, true);
        try {
            $backingDir = $workDir . DIRECTORY_SEPARATOR . 'backing';
            mkdir($backingDir . '/folder_src', 0755, true);
            file_put_contents($backingDir . '/folder_src/a.txt', 'hello-a');
            mkdir($backingDir . '/batch_dir', 0755, true);
            file_put_contents($backingDir . '/batch_dir/b.txt', 'hello-b');
            file_put_contents($backingDir . '/batch_file.txt', 'hello-file');
            mkdir($backingDir . '/batch_dest', 0755, true);
            mkdir($backingDir . '/move_dest', 0755, true);
            mkdir($backingDir . '/rename_dest', 0755, true);
            file_put_contents($backingDir . '/rename_dest/doc.txt', 'existing-doc');
            mkdir($backingDir . '/over_dest', 0755, true);
            file_put_contents($backingDir . '/over_dest/over.txt', 'existing-over');

            $backingFs = new Filesystem(new LocalFilesystemAdapter($backingDir));
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $dispatcher = new EventDispatcher();
            $allowAllChecker = $this->createStub(AuthorizationCheckerInterface::class);
            $allowAllChecker->method('isGranted')->willReturn(true);
            $allowAuthorizer = new FileManagerAuthorizer($allowAllChecker, false);

            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    's3_vol' => [
                        'label' => 'S3',
                        'driver' => 'AwsS3',
                        'bucket' => 'sw63-bucket',
                        'region' => 'us-east-1',
                    ],
                    'local_vol' => [
                        'label' => 'Local',
                        'driver' => 'LocalFileSystem',
                        'path' => $backingDir,
                    ],
                ],
                profiles: [
                    'cloud_rename' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'rename',
                        'trash' => ['enabled' => true],
                        'zip' => ['allow_extract' => true],
                        'permissions' => ['view' => true, 'create_folder' => true, 'rename' => true, 'clone' => true, 'move' => true, 'copy' => true, 'delete' => true, 'extract_zip' => true, 'upload' => true],
                    ],
                    'cloud_over' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'overwrite',
                        'zip' => ['allow_extract' => true],
                        'permissions' => ['view' => true, 'extract_zip' => true, 'upload' => true, 'delete' => true],
                    ],
                    'modal_minimal' => [
                        'volumes' => ['local_vol'],
                        'permissions' => ['view' => true],
                        'ui' => ['default_view' => 'grid', 'show_view_toggle' => false, 'show_search' => false, 'show_type_filter' => false],
                    ],
                ],
            );

            $cloudProf = $provider->getProfile('cloud_rename');
            $cloudVol = $provider->getVolume('s3_vol');
            $rootCanon = $normalizer->buildCanonicalKey($cloudVol, '', $cloudProf->basePath);
            $batchCanon = $normalizer->buildCanonicalKey($cloudVol, 'batch_dest', $cloudProf->basePath);
            $moveCanon = $normalizer->buildCanonicalKey($cloudVol, 'move_dest', $cloudProf->basePath);
            $mixed2Canon = $normalizer->buildCanonicalKey($cloudVol, 'mixed2', $cloudProf->basePath);
            $overCanon = $normalizer->buildCanonicalKey($cloudVol, 'over_dest', $cloudProf->basePath);

            $observedLeases = [];
            $simulateFooFile = false;
            $simulateOverDir = false;

            $spyFs = new class($backingFs, $rootCanon, $batchCanon, $moveCanon, $mixed2Canon, $overCanon, $observedLeases, $simulateFooFile, $simulateOverDir) implements FilesystemOperator {
                /**
                 * @param array<string, bool> $observedLeases
                 */
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly string $rootCanon,
                    private readonly string $batchCanon,
                    private readonly string $moveCanon,
                    private readonly string $mixed2Canon,
                    private readonly string $overCanon,
                    public array &$observedLeases,
                    public bool &$simulateFooFile,
                    public bool &$simulateOverDir,
                ) {
                }

                public function fileExists(string $location): bool
                {
                    if ($this->simulateFooFile && $location === 'mixed2/foo') {
                        return true;
                    }

                    return $this->inner->fileExists($location);
                }

                public function directoryExists(string $location): bool
                {
                    if ($this->simulateOverDir && $location === 'over_dest/over.txt') {
                        return true;
                    }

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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    if ($location === 'folder-renamed/a.txt') {
                        $this->observedLeases['rename'] = CloudPathReservationStore::isDirectoryReserved($this->rootCanon, 'folder-renamed')
                            && !CloudPathReservationStore::isFileReserved($this->rootCanon, 'folder-renamed');
                    } elseif ($location === 'folder-cloned/a.txt') {
                        $this->observedLeases['clone'] = CloudPathReservationStore::isDirectoryReserved($this->rootCanon, 'folder-cloned')
                            && !CloudPathReservationStore::isFileReserved($this->rootCanon, 'folder-cloned');
                    } elseif ($location === 'move_dest/folder-cloned/a.txt') {
                        $this->observedLeases['move'] = CloudPathReservationStore::isDirectoryReserved($this->moveCanon, 'move_dest/folder-cloned')
                            && !CloudPathReservationStore::isFileReserved($this->moveCanon, 'move_dest/folder-cloned');
                    } elseif ($location === 'batch_dest/batch_dir/b.txt') {
                        $this->observedLeases['batch_dir'] = CloudPathReservationStore::isDirectoryReserved($this->batchCanon, 'batch_dest/batch_dir')
                            && !CloudPathReservationStore::isFileReserved($this->batchCanon, 'batch_dest/batch_dir');
                    } elseif ($location === 'batch_dest/batch_file.txt') {
                        $this->observedLeases['batch_file'] = CloudPathReservationStore::isFileReserved($this->batchCanon, 'batch_dest/batch_file.txt')
                            && !CloudPathReservationStore::isDirectoryReserved($this->batchCanon, 'batch_dest/batch_file.txt');
                    } elseif ($location === 'restore-target/a.txt') {
                        $this->observedLeases['restore_dir'] = CloudPathReservationStore::isDirectoryReserved($this->rootCanon, 'restore-target')
                            && !CloudPathReservationStore::isFileReserved($this->rootCanon, 'restore-target');
                    } elseif ($location === 'mixed2/Foo/a.txt') {
                        $this->simulateFooFile = true;
                    }
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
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
                    if ($destination === 'restore-target/a.txt') {
                        $this->observedLeases['restore_dir'] = CloudPathReservationStore::isDirectoryReserved($this->rootCanon, 'restore-target')
                            && !CloudPathReservationStore::isFileReserved($this->rootCanon, 'restore-target');
                    } elseif ($destination === 'batch_dest/batch_file.txt') {
                        $this->observedLeases['batch_file'] = CloudPathReservationStore::isFileReserved($this->batchCanon, 'batch_dest/batch_file.txt')
                            && !CloudPathReservationStore::isDirectoryReserved($this->batchCanon, 'batch_dest/batch_file.txt');
                    }
                    $this->inner->move($source, $destination, $config);
                }

                public function copy(string $source, string $destination, array $config = []): void
                {
                    if ($destination === 'batch_dest/batch_file.txt') {
                        $this->observedLeases['batch_file'] = CloudPathReservationStore::isFileReserved($this->batchCanon, 'batch_dest/batch_file.txt')
                            && !CloudPathReservationStore::isDirectoryReserved($this->batchCanon, 'batch_dest/batch_file.txt');
                    } elseif ($destination === 'folder-renamed/a.txt') {
                        $this->observedLeases['rename'] = CloudPathReservationStore::isDirectoryReserved($this->rootCanon, 'folder-renamed')
                            && !CloudPathReservationStore::isFileReserved($this->rootCanon, 'folder-renamed');
                    } elseif ($destination === 'folder-cloned/a.txt') {
                        $this->observedLeases['clone'] = CloudPathReservationStore::isDirectoryReserved($this->rootCanon, 'folder-cloned')
                            && !CloudPathReservationStore::isFileReserved($this->rootCanon, 'folder-cloned');
                    } elseif ($destination === 'move_dest/folder-cloned/a.txt') {
                        $this->observedLeases['move'] = CloudPathReservationStore::isDirectoryReserved($this->moveCanon, 'move_dest/folder-cloned')
                            && !CloudPathReservationStore::isFileReserved($this->moveCanon, 'move_dest/folder-cloned');
                    } elseif ($destination === 'batch_dest/batch_dir/b.txt') {
                        $this->observedLeases['batch_dir'] = CloudPathReservationStore::isDirectoryReserved($this->batchCanon, 'batch_dest/batch_dir')
                            && !CloudPathReservationStore::isFileReserved($this->batchCanon, 'batch_dest/batch_dir');
                    } elseif ($destination === 'restore-target/a.txt') {
                        $this->observedLeases['restore_dir'] = CloudPathReservationStore::isDirectoryReserved($this->rootCanon, 'restore-target')
                            && !CloudPathReservationStore::isFileReserved($this->rootCanon, 'restore-target');
                    }
                    $this->inner->copy($source, $destination, $config);
                }
            };

            $cloudReg = new VolumeRegistry($provider, new class($spyFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });
            $trashMgr = new TrashManager($cloudReg, $normalizer, $dispatcher, $guard, null, $allowAllChecker, null, null, null, $allowAuthorizer);
            $fileOps = new FileOperationsService($cloudReg, $normalizer, new FilenameNormalizer(), $trashMgr, new NullMetadataStorage(), $dispatcher, $allowAllChecker, $guard, authorizer: $allowAuthorizer);

            $fileOps->rename($cloudProf, 'folder_src', 'folder-renamed', 's3_vol');
            self::assertTrue($observedLeases['rename'] ?? false, 'Cloud folder rename must hold directory lease');
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($rootCanon, 'folder-renamed'));

            $fileOps->cloneItem($cloudProf, 'folder-renamed', 'folder-cloned', 's3_vol');
            self::assertTrue($observedLeases['clone'] ?? false, 'Cloud folder clone must hold directory lease');
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($rootCanon, 'folder-cloned'));

            $fileOps->moveOrCopy($cloudProf, 'folder-cloned', 'move_dest', false, 's3_vol', 's3_vol');
            self::assertTrue($observedLeases['move'] ?? false, 'Cloud folder move must hold directory lease');
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($moveCanon, 'move_dest/folder-cloned'));

            $fileOps->moveOrCopyBatch($cloudProf, ['batch_dir', 'batch_file.txt'], 'batch_dest', false, 's3_vol', 's3_vol');
            self::assertTrue($observedLeases['batch_dir'] ?? false, 'Batch folder transfer must hold directory lease');
            self::assertTrue($observedLeases['batch_file'] ?? false, 'Batch file transfer must hold file reservation');
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($batchCanon, 'batch_dest/batch_dir'));
            self::assertFalse(CloudPathReservationStore::isFileReserved($batchCanon, 'batch_dest/batch_file.txt'));

            $spyFs->createDirectory('restore-target');
            $restoreStream = fopen('data://text/plain,restore-a', 'rb');
            self::assertIsResource($restoreStream);
            $spyFs->writeStream('restore-target/a.txt', $restoreStream);
            fclose($restoreStream);
            $trashEntry = $trashMgr->moveToTrash($cloudProf, 'restore-target', 's3_vol');
            $trashMgr->restore($cloudProf, $trashEntry->id, 's3_vol');
            self::assertTrue($observedLeases['restore_dir'] ?? false, 'Cloud folder restore must hold directory lease');
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($rootCanon, 'restore-target'));

            // Finding #3: ifNotExists=true creates folder even when a peer holds a directory lease
            $peerDirLease = CloudPathReservationStore::acquireDirectoryLease($rootCanon, 'peer-leased-dir');
            self::assertNotNull($peerDirLease);
            try {
                $fileOps->createFolder($cloudProf, '', 'peer-leased-dir', 's3_vol', true);
                self::assertTrue($backingFs->directoryExists('peer-leased-dir'));
            } finally {
                CloudPathReservationStore::releaseDirectoryLease($rootCanon, 'peer-leased-dir', $peerDirLease);
            }

            // Prepare archives for Findings #2, #5, #6
            $renameZipDisk = $workDir . DIRECTORY_SEPARATOR . 'rename.zip';
            $zr = new ZipArchive();
            self::assertTrue($zr->open($renameZipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $zr->addFromString('doc.txt', 'new-doc');
            $zr->close();
            $zrStream = fopen($renameZipDisk, 'rb');
            self::assertIsResource($zrStream);
            $backingFs->writeStream('rename.zip', $zrStream);
            fclose($zrStream);

            $renameCanon = $normalizer->buildCanonicalKey($cloudVol, 'rename_dest', $cloudProf->basePath);
            $doc1Lease = CloudPathReservationStore::acquireDirectoryLease($renameCanon, 'rename_dest/doc-1.txt');
            self::assertNotNull($doc1Lease);
            $zipSvc = new ZipArchiveService($cloudReg, $normalizer, $guard, new SvgSanitizer(), $allowAllChecker, $dispatcher);
            try {
                $resRename = $zipSvc->extractArchive($cloudProf, 'rename.zip', 'rename_dest', 's3_vol');
                self::assertSame(1, $resRename['extracted']);
                self::assertTrue($backingFs->fileExists('rename_dest/doc-2.txt'));
                self::assertFalse($backingFs->fileExists('rename_dest/doc-1.txt'));
            } finally {
                CloudPathReservationStore::releaseDirectoryLease($renameCanon, 'rename_dest/doc-1.txt', $doc1Lease);
            }

            // Finding #5: mixed-case Foo/ followed by foo/b.txt when live file mixed2/foo appears mid-extract
            $mixed2ZipDisk = $workDir . DIRECTORY_SEPARATOR . 'mixed2.zip';
            $zm = new ZipArchive();
            self::assertTrue($zm->open($mixed2ZipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $zm->addFromString('Foo/a.txt', 'A');
            $zm->addFromString('foo/b.txt', 'B');
            $zm->close();
            $zmStream = fopen($mixed2ZipDisk, 'rb');
            self::assertIsResource($zmStream);
            $backingFs->writeStream('mixed2.zip', $zmStream);
            fclose($zmStream);

            $fooBlocked = false;
            try {
                $zipSvc->extractArchive($cloudProf, 'mixed2.zip', null, 's3_vol');
            } catch (FileManagerException $e) {
                $fooBlocked = $e->getTranslationKey() === 'errors.folder_exists';
            }
            self::assertTrue($fooBlocked, 'Mixed-case sibling directory must re-probe live file collision on exact path');
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($mixed2Canon, 'mixed2/Foo'));

            // Finding #6: overwrite_policy=overwrite rejects directory that appeared after pre-extract snapshot
            $overZipDisk = $workDir . DIRECTORY_SEPARATOR . 'over.zip';
            $zo = new ZipArchive();
            self::assertTrue($zo->open($overZipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $zo->addFromString('over.txt', 'overwrite-bytes');
            $zo->close();
            $zoStream = fopen($overZipDisk, 'rb');
            self::assertIsResource($zoStream);
            $backingFs->writeStream('over.zip', $zoStream);
            fclose($zoStream);

            $simulateOverDir = true;
            $overBlocked = false;
            try {
                $zipSvc->extractArchive($provider->getProfile('cloud_over'), 'over.zip', 'over_dest', 's3_vol');
            } catch (FileManagerException $e) {
                $overBlocked = $e->getTranslationKey() === 'errors.destination_exists';
            }
            self::assertTrue($overBlocked, 'overwrite_policy=overwrite must reject live directory appearing after pre-extract snapshot');
            self::assertFalse(CloudPathReservationStore::isFileReserved($overCanon, 'over_dest/over.txt'));

            // Finding #8: Modal mode with show_search=false & show_type_filter=false still exposes filtered-empty keys in getI18nJson()
            $localReg = new VolumeRegistry($provider, $this->createStub(StorageFactoryInterface::class));
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $lister = new DirectoryLister($localReg, $normalizer, $cacheMgr, new NullMetadataStorage(), $guard, authorizer: $allowAuthorizer);
            $mkComp = fn (): BrowserComponent => new BrowserComponent(
                configProvider: $provider,
                volumeRegistry: $localReg,
                directoryLister: $lister,
                trashManager: null,
                thumbnailManager: null,
                zipArchiveService: null,
                pathNormalizer: $normalizer,
                urlGenerator: $this->createStub(UrlGeneratorInterface::class),
                iconSetRegistry: new IconSetRegistry($workDir),
                csrfValidator: new CsrfRequestValidator(),
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                authorizer: $allowAuthorizer,
            );

            $modalComp = $mkComp();
            $modalComp->mount(profile: 'modal_minimal', volume: 'local_vol', path: '', mode: 'modal');
            $modalCore = $modalComp->getCoreI18nJson();
            $modalFull = $modalComp->getI18nJson();
            self::assertArrayNotHasKey('empty.filtered', $modalCore);
            self::assertArrayNotHasKey('actions.clear_filters', $modalCore);
            self::assertArrayHasKey('empty.filtered', $modalFull);
            self::assertArrayHasKey('actions.clear_filters', $modalFull);

            $inlineComp = $mkComp();
            $inlineComp->mount(profile: 'modal_minimal', volume: 'local_vol', path: '', mode: 'inline');
            $inlineFull = $inlineComp->getI18nJson();
            self::assertArrayNotHasKey('empty.filtered', $inlineFull);
            self::assertArrayNotHasKey('actions.clear_filters', $inlineFull);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep64VoterTypedPropertyBypassNumericPathIntKeyCoercionMixedCaseBatchAndCloudOverwriteReservationRegressions(): void
    {
        // 1. DetectExternalVotersPass: typed instance property checked with isset() must fail closed (hasExternalVoters=true)
        $configuredVoter = new class([FileManagerPermissions::VIEW => true]) extends Voter {
            /**
             * @param array<string, bool> $supportedAttributes
             */
            public function __construct(private readonly array $supportedAttributes)
            {
            }

            public function supportsAttribute(string $attribute): bool
            {
                return isset($this->supportedAttributes[$attribute]);
            }

            protected function supports(string $attribute, mixed $subject): bool
            {
                return isset($this->supportedAttributes[$attribute]) && $subject instanceof FileManagerSubject;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };
        $statelessUnrelatedVoter = new class extends Voter {
            public function supportsType(string $subjectType): bool
            {
                return $subjectType === 'App\\Entity\\Invoice';
            }

            protected function supports(string $attribute, mixed $subject): bool
            {
                return false;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };
        $runPass = static function (string $voterClass): bool {
            $container = new ContainerBuilder();
            $container->setDefinition(DirectoryLister::class, new Definition(DirectoryLister::class));
            $container->setDefinition(FileManagerAuthorizer::class, new Definition(FileManagerAuthorizer::class));
            $container->setDefinition('app.test_voter', (new Definition($voterClass))->addTag('security.voter'));
            (new DetectExternalVotersPass())->process($container);

            return (bool) $container->getDefinition(DirectoryLister::class)->getArgument('hasExternalVoters');
        };
        self::assertTrue($runPass($configuredVoter::class), 'Voter with constructor-injected typed property must fail closed');
        self::assertFalse($runPass($statelessUnrelatedVoter::class), 'Truly stateless unrelated voter may still be skipped');

        // 2. CloudPathReservationStore: numeric basenames ('2026', '0', '123') must not trigger int-key TypeError
        $numCanon = 'sw64_num_' . bin2hex(random_bytes(4));
        $numLease = CloudPathReservationStore::acquireDirectoryLease($numCanon, 'uploads/2026');
        self::assertNotNull($numLease);
        try {
            CloudPathReservationStore::withLockedReservations($numCanon, static function (array &$reserved, int $now): void {
                $reserved['uploads/photo.jpg'] = $now + 120;
                $reserved['uploads/0'] = $now + 120;
                $reserved['123'] = $now + 120;
            });
            self::assertTrue(CloudPathReservationStore::isDirectoryReserved($numCanon, 'uploads/2026'));
            self::assertTrue(CloudPathReservationStore::isFileReserved($numCanon, 'uploads/photo.jpg'));
            self::assertTrue(CloudPathReservationStore::isFileReserved($numCanon, 'uploads/0'));
            self::assertTrue(CloudPathReservationStore::isFileReserved($numCanon, '123'));
        } finally {
            CloudPathReservationStore::releaseDirectoryLease($numCanon, 'uploads/2026', $numLease);
            CloudPathReservationStore::release($numCanon, 'uploads/photo.jpg');
            CloudPathReservationStore::release($numCanon, 'uploads/0');
            CloudPathReservationStore::release($numCanon, '123');
        }

        // 3. Services with numeric root paths ('2026', '123'), mixed-case S3 batch, and cloud overwrite reservations
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_sw64_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0755, true);
        try {
            $backingDir = $workDir . DIRECTORY_SEPARATOR . 'backing';
            mkdir($backingDir . '/2026', 0755, true);
            file_put_contents($backingDir . '/2026/report.txt', 'year-report');
            file_put_contents($backingDir . '/123', 'numeric-file');
            mkdir($backingDir . '/a/Foo', 0755, true);
            file_put_contents($backingDir . '/a/Foo/inside.txt', 'foo-dir-file');
            mkdir($backingDir . '/b', 0755, true);
            file_put_contents($backingDir . '/b/foo', 'lower-file');
            mkdir($backingDir . '/dest', 0755, true);
            file_put_contents($backingDir . '/existing.txt', 'old-bytes');
            file_put_contents($backingDir . '/zip_over.txt', 'old-zip-over');

            $backingFs = new Filesystem(new LocalFilesystemAdapter($backingDir));
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $dispatcher = new EventDispatcher();
            $allowAllChecker = $this->createStub(AuthorizationCheckerInterface::class);
            $allowAllChecker->method('isGranted')->willReturn(true);
            $allowAuthorizer = new FileManagerAuthorizer($allowAllChecker, false);

            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    's3_vol' => [
                        'label' => 'S3',
                        'driver' => 'AwsS3',
                        'bucket' => 'sw64-bucket',
                        'region' => 'us-east-1',
                    ],
                ],
                profiles: [
                    'cloud_rename' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'rename',
                        'trash' => ['enabled' => true],
                        'zip' => ['allow_extract' => true],
                        'permissions' => ['view' => true, 'create_folder' => true, 'rename' => true, 'clone' => true, 'move' => true, 'copy' => true, 'delete' => true, 'extract_zip' => true, 'upload' => true],
                        'security' => ['allow_extensionless_upload' => true],
                    ],
                    'cloud_over' => [
                        'volumes' => ['s3_vol'],
                        'overwrite_policy' => 'overwrite',
                        'zip' => ['allow_extract' => true],
                        'permissions' => ['view' => true, 'extract_zip' => true, 'upload' => true, 'delete' => true],
                    ],
                ],
            );

            $cloudProf = $provider->getProfile('cloud_rename');
            $cloudOverProf = $provider->getProfile('cloud_over');
            $cloudVol = $provider->getVolume('s3_vol');
            $destCanon = $normalizer->buildCanonicalKey($cloudVol, 'dest', $cloudProf->basePath);
            $rootCanon = $normalizer->buildCanonicalKey($cloudVol, '', $cloudOverProf->basePath);
            $zipOverDirCanon = $normalizer->buildCanonicalKey($cloudVol, 'zip_over', $cloudOverProf->basePath);

            $observed = [];
            $simulatePreExtractFile = false;

            $spyFs = new class($backingFs, $destCanon, $rootCanon, $zipOverDirCanon, $observed, $simulatePreExtractFile) implements FilesystemOperator {
                /**
                 * @param array<string, bool> $observed
                 */
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    private readonly string $destCanon,
                    private readonly string $rootCanon,
                    private readonly string $zipOverDirCanon,
                    public array &$observed,
                    public bool &$simulatePreExtractFile,
                ) {
                }

                public function fileExists(string $location): bool
                {
                    if ($this->simulatePreExtractFile && $location === 'zip_over/zip_over.txt') {
                        return true;
                    }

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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    if ($location === 'existing.txt') {
                        $this->observed['upload_overwrite_reserved'] = CloudPathReservationStore::isFileReserved($this->rootCanon, 'existing.txt');
                    } elseif ($location === 'zip_over/zip_over.txt') {
                        $this->observed['zip_overwrite_reserved'] = CloudPathReservationStore::isFileReserved($this->zipOverDirCanon, 'zip_over/zip_over.txt');
                    }
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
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
                    if ($destination === 'dest/foo') {
                        $this->observed['mixed_batch_both'] = CloudPathReservationStore::isDirectoryReserved($this->destCanon, 'dest/Foo')
                            && CloudPathReservationStore::isFileReserved($this->destCanon, 'dest/foo');
                        // S3 allows mixed-case sibling keys dest/Foo/ and dest/foo, whereas Windows NTFS backing dir does not.
                        $this->inner->delete($source);

                        return;
                    }
                    $this->inner->move($source, $destination, $config);
                }

                public function copy(string $source, string $destination, array $config = []): void
                {
                    $this->inner->copy($source, $destination, $config);
                }
            };

            $cloudReg = new VolumeRegistry($provider, new class($spyFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            });

            // 3a. DirectoryLister::listFullTree() with top-level numeric folder '2026' must not wipe tree via TypeError
            $lister = new DirectoryLister($cloudReg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), new NullMetadataStorage(), $guard, authorizer: $allowAuthorizer);
            $treeNodes = $lister->listFullTree($cloudProf, 's3_vol', 10);
            $treePaths = array_column($treeNodes, 'path');
            self::assertContains('2026', $treePaths, 'Root numeric folder 2026 must survive cloud tree prewarm without int-key TypeError');

            // 3b. UploadManager::resolveUniqueNameFromDirectoryListing() with numeric int-coerced reserved key '2026'
            $uploadMgr = new UploadManager($cloudReg, $normalizer, new FilenameNormalizer(), $dispatcher, authChecker: $allowAllChecker, fileSecurityGuard: $guard, authorizer: $allowAuthorizer);
            $resolveListingRef = new ReflectionMethod($uploadMgr, 'resolveUniqueNameFromDirectoryListing');
            $resolvedNumName = $resolveListingRef->invoke($uploadMgr, $spyFs, '', '2026', '', ['2026' => time() + 60]);
            self::assertSame('2026-1', $resolvedNumName);
            $resolvedNumName2 = $resolveListingRef->invoke($uploadMgr, $spyFs, '', '2026', '', ['2026' => time() + 60, '2026-1' => time() + 60]);
            self::assertSame('2026-2', $resolvedNumName2);

            // 3c. UploadManager::handleUpload() with overwrite_policy=overwrite holds file reservation on existing unreserved file
            $uploadTmp = $workDir . DIRECTORY_SEPARATOR . 'over_up.txt';
            file_put_contents($uploadTmp, 'updated-content');
            $uploadRes = $uploadMgr->handleUpload($cloudOverProf, new UploadedFile($uploadTmp, 'existing.txt', 'text/plain', null, true), '', 's3_vol');
            self::assertSame('existing.txt', $uploadRes['path'] ?? null);
            self::assertTrue($observed['upload_overwrite_reserved'] ?? false, 'UploadManager overwrite must hold cloud file reservation during writeStream()');
            self::assertFalse(CloudPathReservationStore::isFileReserved($rootCanon, 'existing.txt'));

            // 3d. ZipArchiveService cloud extract with root numeric destBase ('2026') + rename collision & claimCloudExtractTarget overwrite reservation
            $zipSvc = new ZipArchiveService($cloudReg, $normalizer, $guard, new SvgSanitizer(), $allowAllChecker, $dispatcher);
            $numZipDisk = $workDir . DIRECTORY_SEPARATOR . '2026.zip';
            $zn = new ZipArchive();
            self::assertTrue($zn->open($numZipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $zn->addFromString('report.txt', 'renamed-on-conflict');
            $zn->close();
            $znStream = fopen($numZipDisk, 'rb');
            self::assertIsResource($znStream);
            $backingFs->writeStream('2026.zip', $znStream);
            fclose($znStream);

            $numExtractRes = $zipSvc->extractArchive($cloudProf, '2026.zip', null, 's3_vol');
            self::assertSame(1, $numExtractRes['extracted']);
            self::assertTrue($backingFs->fileExists('2026/report-1.txt'));

            $renameTargetRef = new ReflectionMethod($zipSvc, 'reserveCloudExtractRenameTarget');
            $heldNumRename = [];
            try {
                $renamedTop = $renameTargetRef->invokeArgs($zipSvc, [$spyFs, $cloudProf, $cloudVol, '2026', ['2026' => true], &$heldNumRename]);
                self::assertSame('2026-1', $renamedTop);
            } finally {
                CloudPathReservationStore::release($rootCanon, '2026-1');
            }

            $overZipDisk = $workDir . DIRECTORY_SEPARATOR . 'zip_over.zip';
            $zo = new ZipArchive();
            self::assertTrue($zo->open($overZipDisk, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $zo->addFromString('zip_over.txt', 'fresh-zip-bytes');
            $zo->close();
            $zoStream = fopen($overZipDisk, 'rb');
            self::assertIsResource($zoStream);
            $backingFs->writeStream('zip_over.zip', $zoStream);
            fclose($zoStream);

            $backingFs->delete('zip_over.txt'); // not present in initial snapshot of zip_over/ -> claimCloudExtractTarget runs
            $simulatePreExtractFile = true; // live probe sees zip_over/zip_over.txt -> fallback overwrite branch
            $overExtractRes = $zipSvc->extractArchive($cloudOverProf, 'zip_over.zip', null, 's3_vol');
            self::assertSame(1, $overExtractRes['extracted']);
            self::assertTrue($observed['zip_overwrite_reserved'] ?? false, 'claimCloudExtractTarget overwrite fallback must reserve target file');
            self::assertFalse(CloudPathReservationStore::isFileReserved($zipOverDirCanon, 'zip_over/zip_over.txt'));

            // 3e. Mixed-case S3 batch (folder a/Foo + file b/foo -> dest/Foo & dest/foo) preserves BOTH dir lease and file reservation
            $trashMgr = new TrashManager($cloudReg, $normalizer, $dispatcher, $guard, null, $allowAllChecker, null, null, null, $allowAuthorizer);
            $fileOps = new FileOperationsService($cloudReg, $normalizer, new FilenameNormalizer(), $trashMgr, new NullMetadataStorage(), $dispatcher, $allowAllChecker, $guard, authorizer: $allowAuthorizer);
            $fileOps->moveOrCopyBatch($cloudProf, ['a/Foo', 'b/foo'], 'dest', false, 's3_vol', 's3_vol');
            self::assertTrue($observed['mixed_batch_both'] ?? false, 'Mixed-case S3 batch must preserve both dir lease and file reservation on same normKey');
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($destCanon, 'dest/Foo'));
            self::assertFalse(CloudPathReservationStore::isFileReserved($destCanon, 'dest/foo'));

            // 3f. FileOperationsService::deleteBatch() & TrashManager::resolveLegacyOrigCanonicalIfNeeded() with numeric root paths ('2026', '123')
            self::assertTrue($fileOps->deleteBatch($cloudProf, ['2026', '123'], 's3_vol'));
            self::assertFalse($backingFs->directoryExists('2026'));
            self::assertFalse($backingFs->fileExists('123'));

            $legacyRef = new ReflectionMethod($trashMgr, 'resolveLegacyOrigCanonicalIfNeeded');
            self::assertNull($legacyRef->invoke($trashMgr, $cloudProf, $cloudVol, $spyFs, '2026/report.txt', null, ['2026' => true]));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep65VoterHardeningNumericConfigMetadataDuplicateDetectorThumbClearAndZeroFilenameRegressions(): void
    {
        // 1. DetectExternalVotersPass fails closed on #[AllowDynamicProperties], static properties, ctor params, and configurator/properties
        $dynPropVoter = new #[AllowDynamicProperties] class extends Voter {
            public function __construct()
            {
                $this->subjectClass = FileManagerSubject::class;
            }

            public function supportsType(string $subjectType): bool
            {
                return isset($this->subjectClass) && $subjectType === $this->subjectClass;
            }

            protected function supports(string $attribute, mixed $subject): bool
            {
                return $subject instanceof FileManagerSubject;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };
        $staticPropVoter = new class extends Voter {
            private static ?string $subjectClass = null;

            public function __construct()
            {
                self::$subjectClass = FileManagerSubject::class;
            }

            public function supportsType(string $subjectType): bool
            {
                return self::$subjectClass === $subjectType;
            }

            protected function supports(string $attribute, mixed $subject): bool
            {
                return $subject instanceof FileManagerSubject;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };
        $checkExternal = static function (callable $configure): bool {
            $container = new ContainerBuilder();
            $container->setDefinition(DirectoryLister::class, new Definition(DirectoryLister::class));
            $container->setDefinition(FileManagerAuthorizer::class, new Definition(FileManagerAuthorizer::class));
            $configure($container);
            (new DetectExternalVotersPass())->process($container);

            return (bool) $container->getDefinition(DirectoryLister::class)->getArgument('hasExternalVoters');
        };
        self::assertTrue($checkExternal(static function (ContainerBuilder $c) use ($dynPropVoter): void {
            $c->setDefinition('app.dyn_voter', (new Definition($dynPropVoter::class))->addTag('security.voter'));
        }), '#[AllowDynamicProperties] voter must fail closed');
        self::assertTrue($checkExternal(static function (ContainerBuilder $c) use ($staticPropVoter): void {
            $c->setDefinition('app.static_voter', (new Definition($staticPropVoter::class))->addTag('security.voter'));
        }), 'Static-property voter must fail closed');
        self::assertTrue($checkExternal(static function (ContainerBuilder $c): void {
            $def = new Definition('stdClass');
            $def->setConfigurator([new Definition('stdClass'), 'configure']);
            $c->setDefinition('security.access.decision_manager', $def);
        }), 'Decision manager with configurator must fail closed');

        // 2. YamlConfigProvider, ChainConfigProvider & CacheInvalidationListener handle numeric profile/volume names ('2026', '0')
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_sw65_' . bin2hex(random_bytes(4));
        mkdir($workDir . '/vol2026', 0755, true);
        mkdir($workDir . '/vol0', 0755, true);
        try {
            $yamlProv = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    '2026' => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol2026'],
                    '0' => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol0'],
                ],
                profiles: [
                    '2026' => ['volumes' => ['2026']],
                    '0' => ['volumes' => ['0']],
                ],
            );
            self::assertSame(['2026', '0'], $yamlProv->getProfileNames());
            self::assertSame(['2026', '0'], array_map('strval', array_keys($yamlProv->getVolumes())));
            $chainProv = new ChainConfigProvider([$yamlProv]);
            self::assertSame(['2026', '0'], $chainProv->getProfileNames());

            $cachePool = new ArrayAdapter();
            $cacheMgr = new DirectoryCacheManager($cachePool);
            $invListener = new CacheInvalidationListener($cacheMgr, new PathNormalizer(), $yamlProv);
            $deferredRef = new ReflectionMethod($invListener, 'withDeferredInvalidationFlush');
            $deferredRef->invoke($invListener, static function () use ($invListener): void {
                $refProf = new ReflectionMethod($invListener, 'invalidateProfileKey');
                $refProf->invoke($invListener, '2026');
                $refProf->invoke($invListener, '0');
            });
            $this->addToAssertionCount(1);

            // 3. JsonFileMetadataStorage & DoctrineDbalMetadataStorage & MetadataSyncListener handle numeric keys ('2026', '0')
            $metaFile = $workDir . '/metadata.json';
            $jsonMeta = new JsonFileMetadataStorage($metaFile);
            $metaObj = FolderMetadata::fromArray(['title' => 'NumericTitle']);
            $jsonMeta->saveMany(['2026' => $metaObj, '0' => $metaObj]);
            $reloadedJson = new JsonFileMetadataStorage($metaFile);
            self::assertSame('NumericTitle', $reloadedJson->getByPrefix('2026')['2026']->title ?? null);
            self::assertSame('NumericTitle', $reloadedJson->getByPrefix('0')['0']->title ?? null);
            $reloadedJson->copyPrefix('2026', '0');
            $reloadedJson->relocatePrefixes([['old' => '0', 'new' => '2026']]);
            $reloadedJson->deleteMany(['2026', '0']);
            self::assertSame([], $reloadedJson->getByPrefix('2026'));

            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbalMeta = new DoctrineDbalMetadataStorage($conn);
            $dbalMeta->saveMany(['2026' => $metaObj, '0' => $metaObj]);
            $dbalMeta->all(); // warm memoryCache with int-coercible keys
            self::assertSame('NumericTitle', $dbalMeta->getByPrefix('2026')['2026']->title ?? null);
            $dbalMeta->relocatePrefixes([['old' => '2026', 'new' => '2027']]);
            $dbalMeta->deleteMany(['0', '2027']);
            self::assertSame([], $dbalMeta->getByPrefix('0'));

            $syncReg = new VolumeRegistry($yamlProv, new FlysystemStorageFactory(new DynamicPathResolver()));
            $syncListener = new MetadataSyncListener(metadataStorage: $jsonMeta, volumeRegistry: $syncReg);
            $purgeRef = new ReflectionMethod($syncListener, 'purgeStaleTargetPrefixMetadata');
            $jsonMeta->save('2026', $metaObj);
            $purgeRef->invoke($syncListener, $jsonMeta, '2026');
            self::assertSame([], $jsonMeta->getByPrefix('2026'));

            // 4. ThumbnailClearCommand handles non-existent relative numeric thumbnail.cache_dir ('2026', '0')
            $thumbProv = new YamlConfigProvider(
                defaults: [],
                volumes: ['2026' => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol2026']],
                profiles: [
                    '2026' => [
                        'volumes' => ['2026'],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => '2026'],
                    ],
                ],
            );
            $thumbNorm = new PathNormalizer();
            $thumbReg = new VolumeRegistry($thumbProv, new FlysystemStorageFactory(new DynamicPathResolver()));
            $scanner = new ProfileFileScanner($thumbProv, $thumbReg, $thumbNorm, new FileSecurityGuard());
            $clearCmd = new ThumbnailClearCommand($thumbProv, new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()), $scanner);
            $overlapRef = new ReflectionMethod($clearCmd, 'findOverlappingDirKeys');
            self::assertSame(['2026'], $overlapRef->invoke($clearCmd, '2026', ['2026' => '2026']));

            // 5. DuplicateDetector & '0' stem/filename handling in ImageEditorController, DownloadController & ShareController
            $dupProv = new YamlConfigProvider(
                defaults: [],
                volumes: ['main' => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol2026']],
                profiles: [
                    'p' => [
                        'volumes' => ['main'],
                        'permissions' => ['view' => true, 'download' => true, 'edit_image' => true, 'upload' => true, 'share' => true],
                        'security' => ['allow_extensionless_upload' => true],
                    ],
                ],
            );
            file_put_contents($workDir . '/vol2026/2026', 'identical-payload');
            file_put_contents($workDir . '/vol2026/2025', 'identical-payload');
            file_put_contents($workDir . '/vol2026/0', 'zero-download-payload');
            $gdImg = imagecreatetruecolor(2, 2);
            self::assertNotFalse($gdImg);
            ob_start();
            imagepng($gdImg);
            $pngBinary = (string) ob_get_clean();
            imagedestroy($gdImg);
            file_put_contents($workDir . '/vol2026/0.png', $pngBinary);

            $dupReg = new VolumeRegistry($dupProv, new FlysystemStorageFactory(new DynamicPathResolver()));
            $dupDetector = new DuplicateDetector($dupReg, $thumbNorm, new DirectoryCacheManager(new ArrayAdapter()));
            $dups = $dupDetector->findAllDuplicates($dupProv->getProfile('p'), 'main');
            self::assertCount(1, $dups);
            $dupEntries = array_values($dups)[0];
            $dupPaths = array_column($dupEntries, 'path');
            sort($dupPaths);
            self::assertSame(['2025', '2026'], $dupPaths);

            $allowAll = $this->createStub(AuthorizationCheckerInterface::class);
            $allowAll->method('isGranted')->willReturn(true);
            $authorizer = new FileManagerAuthorizer($allowAll, false);
            $dispatcher = new EventDispatcher();
            $guard = new FileSecurityGuard();

            $imgTmp = $workDir . '/zero_edit.png';
            file_put_contents($imgTmp, $pngBinary);
            $editorCtrl = new ImageEditorController(
                configProvider: $dupProv,
                volumeRegistry: $dupReg,
                pathNormalizer: $thumbNorm,
                thumbnailManager: new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()),
                csrfValidator: new CsrfRequestValidator(),
                eventDispatcher: $dispatcher,
                authChecker: $allowAll,
                fileSecurityGuard: $guard,
                authorizer: $authorizer,
            );
            $editResp = ($editorCtrl)(Request::create('/edit-image', 'POST', [
                'profile' => 'p',
                'volume' => 'main',
                'path' => '0.png',
                'saveMode' => 'copy',
            ], [], [
                'file' => new UploadedFile($imgTmp, '0.png', 'image/png', null, true),
            ]));
            $editData = json_decode((string) $editResp->getContent(), true);
            self::assertIsArray($editData);
            self::assertTrue($editData['ok'] ?? false);
            self::assertSame('0-edited.png', $editData['path'] ?? null, 'Image named 0.png must copy to 0-edited.png instead of image-edited.png');

            $dlCtrl = new DownloadController($dupProv, $dupReg, $thumbNorm, authorizer: $authorizer, fileSecurityGuard: $guard);
            $dlResp = ($dlCtrl)(Request::create('/download', 'GET', ['profile' => 'p', 'volume' => 'main', 'path' => '0']));
            $dlDisp = (string) $dlResp->headers->get('Content-Disposition');
            self::assertStringContainsString('filename=0', $dlDisp, 'Download of file named "0" must preserve filename=0');

            $uriSigner = new UriSigner('sweep65-share-secret');
            $urlGen = $this->createStub(UrlGeneratorInterface::class);
            $urlGen->method('generate')->willReturn('https://example.test/_liveux-file-manager/share');
            $shareSvc = new ShareLinkService($dupReg, $thumbNorm, $urlGen, $uriSigner, $allowAll, $guard, authorizer: $authorizer);
            $shareCtrl = new ShareController($dupProv, $dupReg, $thumbNorm, $shareSvc);
            $shareExpires = time() + 300;
            $baseShareUrl = 'https://example.test/_liveux-file-manager/share?profile=p&volume=main&path=0';
            $signedPath = method_exists($uriSigner, 'verify')
                ? $uriSigner->sign($baseShareUrl, $shareExpires)
                : $uriSigner->sign($baseShareUrl . '&_expiration=' . $shareExpires);
            $shareResp = ($shareCtrl)(Request::create($signedPath, 'GET'));
            $shareDisp = (string) $shareResp->headers->get('Content-Disposition');
            self::assertStringContainsString('filename=0', $shareDisp, 'Share download of file named "0" must preserve filename=0');
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep66MetadataBatchEmptyOverwriteYamlNumericVolumeListAndNumericSkillFilterRegressions(): void
    {
        $workDir = sys_get_temp_dir() . '/liveux_sweep66_' . bin2hex(random_bytes(4));
        mkdir($workDir . '/vol/folder_a', 0755, true);
        mkdir($workDir . '/vol/folder_b', 0755, true);
        mkdir($workDir . '/vol/dest', 0755, true);
        mkdir($workDir . '/vol2026', 0755, true);
        mkdir($workDir . '/skills/2026', 0755, true);
        mkdir($workDir . '/proj/.agents/skills', 0755, true);

        try {
            $norm = new PathNormalizer();

            // 1. MetadataSyncListener::flushBatch() clears target metadata when a later copy in the same batch has empty metadata
            $metaStorage = new JsonFileMetadataStorage($workDir . '/meta');
            $prov = new YamlConfigProvider(
                defaults: [],
                volumes: ['main' => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol']],
                profiles: [
                    'p' => [
                        'volumes' => ['main'],
                        'overwrite_policy' => 'overwrite',
                    ],
                ],
            );
            $prof = $prov->getProfile('p');
            $vol = $prov->getVolume('main');
            $srcKeyA = $norm->buildCanonicalKey($vol, 'folder_a/photo.jpg', '');
            $srcKeyB = $norm->buildCanonicalKey($vol, 'folder_b/photo.jpg', '');
            $dstKey = $norm->buildCanonicalKey($vol, 'dest/photo.jpg', '');

            $metaStorage->save($srcKeyA, new FolderMetadata(alt: 'Photo A'));
            $metaStorage->save($dstKey, new FolderMetadata(alt: 'Old Dest'));
            self::assertTrue($metaStorage->get($srcKeyB)->isEmpty());

            $listener = new MetadataSyncListener($metaStorage);
            $listener->runInBatch(static function () use ($listener, $prof, $vol, $srcKeyA, $srcKeyB, $dstKey): void {
                $listener->onItemMoved(new ItemMovedEvent($prof, $vol, 'folder_a/photo.jpg', $srcKeyA, $vol, 'dest/photo.jpg', $dstKey, false, true));
                $listener->onItemMoved(new ItemMovedEvent($prof, $vol, 'folder_b/photo.jpg', $srcKeyB, $vol, 'dest/photo.jpg', $dstKey, false, true));
            });

            self::assertTrue(
                $metaStorage->get($dstKey)->isEmpty(),
                'flushBatch() must clear stale metadata when a later empty-metadata copy overwrites the same destination',
            );

            // 2. YamlConfigProvider::hydrateProfile() stringifies numeric YAML scalar list items (e.g. volumes: [2026])
            $numCfgProv = new YamlConfigProvider(
                defaults: [],
                volumes: [2026 => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol2026']],
                profiles: [
                    2026 => [
                        'volumes' => [2026],
                        'exclude_patterns' => [101],
                        'upload_allow' => [202],
                        'upload_deny' => [303],
                    ],
                ],
            );
            $numProfile = $numCfgProv->getProfile('2026');
            self::assertSame(['2026'], $numProfile->volumes);
            self::assertSame(['101'], $numProfile->excludePatterns);
            self::assertSame(['202'], $numProfile->uploadAllow);
            self::assertSame(['303'], $numProfile->uploadDeny);

            $numReg = new VolumeRegistry($numCfgProv, new FlysystemStorageFactory(new DynamicPathResolver()));
            $rawVols = $numReg->getRawVolumesForProfile($numProfile);
            self::assertCount(1, $rawVols);
            self::assertSame('2026', $rawVols[0]->name);

            // 3. InstallSkillsCommand::filterSkills() handles numeric skill directory names without TypeError
            file_put_contents($workDir . '/skills/2026/SKILL.md', "---\nname: \"2026\"\n---\n# Numeric skill\n");
            $cmd = new InstallSkillsCommand($workDir . '/skills', $workDir . '/proj');
            $out = new BufferedOutput();
            $exitCode = $cmd->run(new ArrayInput([
                '--target' => 'agents',
                '--only' => '2026',
                '--dry-run' => true,
            ]), $out);
            $display = $out->fetch();
            self::assertSame(0, $exitCode);
            self::assertStringContainsString('2026', $display);
            self::assertStringContainsString('1 skill(s) would be installed', $display);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep67MetadataBatchCausalityChainedCopyAndInstallSkillsOverlapGuardRegressions(): void
    {
        $workDir = sys_get_temp_dir() . '/liveux_sweep67_' . bin2hex(random_bytes(4));
        mkdir($workDir . '/vol', 0755, true);
        mkdir($workDir . '/proj/skills/demo-skill', 0755, true);
        mkdir($workDir . '/proj/out-skills', 0755, true);

        try {
            $norm = new PathNormalizer();
            $metaStorage = new JsonFileMetadataStorage($workDir . '/meta');
            $prov = new YamlConfigProvider(
                defaults: [],
                volumes: ['main' => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol']],
                profiles: ['p' => ['volumes' => ['main'], 'overwrite_policy' => 'overwrite']],
            );
            $prof = $prov->getProfile('p');
            $vol = $prov->getVolume('main');

            $aKey = $norm->buildCanonicalKey($vol, 'a.jpg', '');
            $bKey = $norm->buildCanonicalKey($vol, 'b.jpg', '');
            $cKey = $norm->buildCanonicalKey($vol, 'c.jpg', '');
            $midKey = $norm->buildCanonicalKey($vol, 'mid.jpg', '');
            $renamedKey = $norm->buildCanonicalKey($vol, 'renamed.jpg', '');
            $trashKey1 = $norm->buildCanonicalKey($vol, '__trash_meta__/id1', '');

            // 1. Bulk soft-delete + FIFO trash eviction causality inside runInBatch():
            // relocate(a.jpg -> __trash_meta__/id1) followed by TrashPurgedEvent(__trash_meta__/id1) must leave zero orphaned metadata.
            $metaStorage->save($aKey, new FolderMetadata(alt: 'Trashed and evicted'));
            $listener = new MetadataSyncListener($metaStorage);
            $listener->runInBatch(static function () use ($listener, $prof, $vol, $aKey, $trashKey1): void {
                $listener->onFileDeleted(new FileDeletedEvent($prof, $vol, 'a.jpg', $aKey, true, $trashKey1));
                $listener->onTrashPurged(new TrashPurgedEvent($prof, $vol, 'a.jpg', $trashKey1, 1, $aKey, $trashKey1));
            });
            self::assertTrue($metaStorage->get($aKey)->isEmpty());
            self::assertTrue($metaStorage->get($trashKey1)->isEmpty(), 'Evicted trash metadata must not be resurrected by out-of-order batch relocation');

            // 2. Chained copy inside batch (a -> b -> c) and immediate handler flushing prior batch ops (copy -> mid then rename mid -> renamed)
            $metaStorage->save($aKey, new FolderMetadata(alt: 'Chained Source'));
            $listener->runInBatch(static function () use ($listener, $prof, $vol, $aKey, $bKey, $cKey, $midKey, $renamedKey): void {
                $listener->onItemMoved(new ItemMovedEvent($prof, $vol, 'a.jpg', $aKey, $vol, 'b.jpg', $bKey, false, true));
                $listener->onItemMoved(new ItemMovedEvent($prof, $vol, 'b.jpg', $bKey, $vol, 'c.jpg', $cKey, false, true));
                $listener->onItemMoved(new ItemMovedEvent($prof, $vol, 'a.jpg', $aKey, $vol, 'mid.jpg', $midKey, false, true));
                $listener->onItemRenamed(new ItemRenamedEvent($prof, $vol, 'mid.jpg', $midKey, 'renamed.jpg', $renamedKey, false));
            });
            self::assertSame('Chained Source', $metaStorage->get($bKey)->alt);
            self::assertSame('Chained Source', $metaStorage->get($cKey)->alt, 'Chained copy within a batch must propagate pending source metadata');
            self::assertTrue($metaStorage->get($midKey)->isEmpty());
            self::assertSame('Chained Source', $metaStorage->get($renamedKey)->alt, 'Immediate ItemRenamedEvent mid-batch must flush prior copies first');

            // 3. InstallSkillsCommand overlap guards prevent source wiping (--force) and infinite recursion (descendant target)
            $skillsDir = $workDir . '/proj/skills';
            $skillMd = $skillsDir . '/demo-skill/SKILL.md';
            file_put_contents($skillMd, "---\nname: demo-skill\n---\n# Intact Skill\n");

            $cmd = new InstallSkillsCommand($skillsDir, $workDir . '/proj');

            // 3a. Same directory with --force must fail before touching SKILL.md
            $outSame = new BufferedOutput();
            $codeSame = $cmd->run(new ArrayInput(['--dir' => 'skills', '--force' => true]), $outSame);
            self::assertSame(Command::FAILURE, $codeSame);
            self::assertFileExists($skillMd);
            self::assertStringContainsString('# Intact Skill', (string) file_get_contents($skillMd));

            // 3b. Descendant directory without --force must fail without recursing
            $outDesc = new BufferedOutput();
            $codeDesc = $cmd->run(new ArrayInput(['--dir' => 'skills/demo-skill']), $outDesc);
            self::assertSame(Command::FAILURE, $codeDesc);
            self::assertDirectoryDoesNotExist($skillsDir . '/demo-skill/demo-skill');

            // 3c. Non-overlapping target still succeeds
            $outOk = new BufferedOutput();
            $codeOk = $cmd->run(new ArrayInput(['--dir' => 'out-skills']), $outOk);
            self::assertSame(Command::SUCCESS, $codeOk);
            self::assertFileExists($workDir . '/proj/out-skills/demo-skill/SKILL.md');
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep68ZipReadStreamTempLeakAndInstallSkillsBundleOverlapAndPreflightRegressions(): void
    {
        $workDir = sys_get_temp_dir() . '/liveux_sweep68_' . bin2hex(random_bytes(4));
        mkdir($workDir . '/vol', 0755, true);
        mkdir($workDir . '/proj/skills/skill-a', 0755, true);
        mkdir($workDir . '/proj/skills/skill-b', 0755, true);
        mkdir($workDir . '/proj/.agents/skills', 0755, true);

        try {
            $norm = new PathNormalizer();

            // 1. ZipArchiveService stageFileToTemp() and copyArchiveToTemp() leak zero temp files when readStream() throws
            $zipProv = new YamlConfigProvider(
                defaults: [],
                volumes: ['main' => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol']],
                profiles: ['p' => ['volumes' => ['main']]],
            );
            $zipSvc = new ZipArchiveService(
                new VolumeRegistry($zipProv, new FlysystemStorageFactory(new DynamicPathResolver())),
                $norm,
            );
            $failingFs = $this->createStub(FilesystemOperator::class);
            $failingFs->method('readStream')->willThrowException(UnableToReadFile::fromLocation('missing.bin'));

            $tempRoot = PrivateTempDirectory::resolve('liveux_fm_work');
            self::assertIsString($tempRoot);
            $beforeItems = glob($tempRoot . '/liveux_fm_zipitem_*') ?: [];
            $beforeUnzips = glob($tempRoot . '/liveux_fm_unzip_*') ?: [];

            $stageRef = new ReflectionMethod($zipSvc, 'stageFileToTemp');
            try {
                $stageRef->invoke($zipSvc, $failingFs, 'missing.bin', 1024);
                self::fail('Expected UnableToReadFile from stageFileToTemp');
            } catch (UnableToReadFile) {
            }

            $copyRef = new ReflectionMethod($zipSvc, 'copyArchiveToTemp');
            try {
                $copyRef->invoke($zipSvc, $failingFs, 'missing.zip', 1024);
                self::fail('Expected UnableToReadFile from copyArchiveToTemp');
            } catch (UnableToReadFile) {
            }

            self::assertSame($beforeItems, glob($tempRoot . '/liveux_fm_zipitem_*') ?: [], 'stageFileToTemp must not leak temp files on readStream failure');
            self::assertSame($beforeUnzips, glob($tempRoot . '/liveux_fm_unzip_*') ?: [], 'copyArchiveToTemp must not leak temp files on readStream failure');

            // 2. InstallSkillsCommand rejects writing ANY skill inside $bundleSkillsDir (e.g. installing skill-b into skills/skill-a)
            $skillsDir = $workDir . '/proj/skills';
            file_put_contents($skillsDir . '/skill-a/SKILL.md', "---\nname: skill-a\n---\n# Skill A\n");
            file_put_contents($skillsDir . '/skill-b/SKILL.md', "---\nname: skill-b\n---\n# Skill B\n");
            $cmd = new InstallSkillsCommand($skillsDir, $workDir . '/proj');
            $outBundleOverlap = new BufferedOutput();
            $codeBundleOverlap = $cmd->run(new ArrayInput([
                '--dir' => 'skills/skill-a',
                '--only' => 'skill-b',
            ]), $outBundleOverlap);
            self::assertSame(Command::FAILURE, $codeBundleOverlap);
            self::assertDirectoryDoesNotExist($skillsDir . '/skill-a/skill-b');

            // 3. Upfront symlinked-ancestor preflight + resolveComparableTargetPath resolving live symlinked ancestors
            $linkPath = $workDir . '/proj/linked-skill';
            $outsideDir = $workDir . '/outside-target';
            mkdir($outsideDir, 0755, true);
            $symlinkSupported = @symlink($skillsDir . '/skill-a', $linkPath);
            if ($symlinkSupported) {
                $resolveRef = new ReflectionMethod($cmd, 'resolveComparableTargetPath');
                $resolved = $resolveRef->invoke($cmd, $linkPath . '/skill-a');
                $normRef = new ReflectionMethod($cmd, 'normalizeComparablePath');
                $expectedSource = $normRef->invoke($cmd, (realpath($skillsDir . '/skill-a') ?: $skillsDir . '/skill-a') . '/skill-a');
                self::assertSame($expectedSource, $resolved, 'resolveComparableTargetPath must resolve live symlinked ancestors');

                $outDryLink = new BufferedOutput();
                $codeDryLink = $cmd->run(new ArrayInput([
                    '--dir' => 'linked-skill',
                    '--only' => 'skill-a',
                    '--dry-run' => true,
                ]), $outDryLink);
                self::assertSame(Command::FAILURE, $codeDryLink, '--dry-run must reject symlinked ancestor destination upfront');

                $claudeSkills = $workDir . '/proj/.claude/skills';
                mkdir($workDir . '/proj/.claude', 0755, true);
                if (@symlink($outsideDir, $claudeSkills)) {
                    $outAll = new BufferedOutput();
                    $codeAll = $cmd->run(new ArrayInput(['--target' => 'all', '--only' => 'skill-a']), $outAll);
                    self::assertSame(Command::FAILURE, $codeAll);
                    self::assertDirectoryDoesNotExist($workDir . '/proj/.agents/skills/skill-a', '--target=all preflight must fail before partial writes to .agents/skills');
                }
            } else {
                // Verify upfront preflight also catches redirected destination without creating partial writes when assertNoSymlinkedAncestors rejects non-project parent
                $assertRef = new ReflectionMethod($cmd, 'assertNoSymlinkedAncestors');
                $this->expectExceptionMessageMatches('/ancestor validation/i');
                $assertRef->invoke($cmd, $outsideDir);
            }
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep69TrashLongExtRestoreOverflowAndUtf8BasenamePhysicalPathWalkRegressions(): void
    {
        $workDir = sys_get_temp_dir() . '/liveux_sweep69_' . bin2hex(random_bytes(4));
        mkdir($workDir . '/vol', 0755, true);

        try {
            $norm = new PathNormalizer();
            $longExtName = 'a.' . str_repeat('x', 245); // 247 bytes, legal single file, overflows with _restored_HHMMSS suffix
            file_put_contents($workDir . '/vol/' . $longExtName, 'collision-target');
            file_put_contents($workDir . '/vol/doc.txt', 'normal-target');

            $prov = new YamlConfigProvider(
                defaults: [],
                volumes: ['main' => ['driver' => 'LocalFileSystem', 'path' => $workDir . '/vol']],
                profiles: ['p' => ['volumes' => ['main']]],
            );
            $prof = $prov->getProfile('p');
            $vol = $prov->getVolume('main');
            $reg = new VolumeRegistry($prov, new FlysystemStorageFactory(new DynamicPathResolver()));
            $fs = $reg->getFilesystem($prof, 'main');
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $trashMgr = new TrashManager($reg, $norm, new EventDispatcher());
            $resolveUniqueRef = new ReflectionMethod($trashMgr, 'resolveUniqueRestorePath');

            try {
                $resolveUniqueRef->invoke($trashMgr, $fs, $longExtName, $prof, false, true, $vol);
                self::fail('Expected FileManagerException when long extension cannot fit restore suffix within 255 bytes');
            } catch (FileManagerException $e) {
                self::assertSame('errors.path_too_long', $e->getTranslationKey());
            }

            $normalCandidate = $resolveUniqueRef->invoke($trashMgr, $fs, 'doc.txt', $prof, false, true, $vol);
            self::assertIsString($normalCandidate);
            self::assertLessThanOrEqual(255, strlen($normalCandidate));
            self::assertStringStartsWith('doc_restored_', $normalCandidate);
            self::assertStringEndsWith('.txt', $normalCandidate);

            // 2. Non-ASCII UTF-8 leaf preservation across all 4 physical-path ancestor walkers (independent of C/POSIX locale)
            $utf8NonExistent = $workDir . '/写真/日本語';
            $quotaChecker = new StorageQuotaChecker($reg, $norm, $cacheMgr);
            $quotaPathRef = new ReflectionMethod($quotaChecker, 'resolveNearestExistingPhysicalPath');
            $quotaResolved = (string) $quotaPathRef->invoke($quotaChecker, $utf8NonExistent);
            self::assertStringEndsWith('/写真/日本語', str_replace('\\', '/', $quotaResolved));

            $cacheListener = new CacheInvalidationListener($cacheMgr, $norm, $prov, $reg);
            $cachePathRef = new ReflectionMethod($cacheListener, 'resolveNearestExistingPhysicalPath');
            $cacheResolved = (string) $cachePathRef->invoke($cacheListener, $utf8NonExistent);
            self::assertStringEndsWith('/写真/日本語', str_replace('\\', '/', $cacheResolved));

            $optCmd = new OptimizeImagesCommand(
                $reg,
                new ImageOptimizer(),
                new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()),
                $cacheMgr,
                new ProfileFileScanner($prov, $reg, $norm),
            );
            $optPathRef = new ReflectionMethod($optCmd, 'normalizeComparablePath');
            $optResolved = (string) $optPathRef->invoke($optCmd, $utf8NonExistent);
            $expectedUtf8Suffix = (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin')
                ? mb_strtolower('/写真/日本語', 'UTF-8')
                : '/写真/日本語';
            self::assertStringEndsWith($expectedUtf8Suffix, str_replace('\\', '/', $optResolved));

            mkdir($workDir . '/proj', 0755, true);
            $skillsCmd = new InstallSkillsCommand($workDir . '/proj/skills', $workDir . '/proj');
            $skillsPathRef = new ReflectionMethod($skillsCmd, 'resolveComparableTargetPath');
            $skillsResolved = (string) $skillsPathRef->invoke($skillsCmd, $workDir . '/proj/写真/日本語');
            self::assertStringEndsWith($expectedUtf8Suffix, $skillsResolved);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep70BrowserComponentShareDefaultUnicodeCaseFoldPruningAndUploadRenameExtCapRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep70_' . bin2hex(random_bytes(4));
        $localDir = $workDir . DIRECTORY_SEPARATOR . 'local';
        mkdir($localDir, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $allowAllChecker = $this->createStub(AuthorizationCheckerInterface::class);
            $allowAllChecker->method('isGranted')->willReturn(true);
            $allowAuthorizer = new FileManagerAuthorizer($allowAllChecker, false);

            // 1. BrowserComponent share['enabled'] defaults to true when omitted (matches Configuration & ShareLinkService)
            $baseProvider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir]],
                profiles: ['share_default' => ['volumes' => ['local'], 'security' => ['voter_enabled' => false]]],
            );
            $baseProfile = $baseProvider->getProfile('share_default');
            $omittedShareProfile = new ProfileConfig(
                name: 'share_omitted',
                basePath: $baseProfile->basePath,
                theme: $baseProfile->theme,
                locale: $baseProfile->locale,
                volumes: $baseProfile->volumes,
                driver: $baseProfile->driver,
                path: $baseProfile->path,
                urlPrefix: $baseProfile->urlPrefix,
                private: $baseProfile->private,
                driverOptions: $baseProfile->driverOptions,
                ignoreDotFiles: $baseProfile->ignoreDotFiles,
                excludePatterns: $baseProfile->excludePatterns,
                sortBy: $baseProfile->sortBy,
                sortDirection: $baseProfile->sortDirection,
                foldersFirst: $baseProfile->foldersFirst,
                uploadSubfolder: $baseProfile->uploadSubfolder,
                uploadAllow: $baseProfile->uploadAllow,
                uploadDeny: $baseProfile->uploadDeny,
                uploadMaxSize: $baseProfile->uploadMaxSize,
                overwritePolicy: $baseProfile->overwritePolicy,
                chunkUpload: $baseProfile->chunkUpload,
                naming: $baseProfile->naming,
                imageOptimization: $baseProfile->imageOptimization,
                thumbnail: $baseProfile->thumbnail,
                trash: $baseProfile->trash,
                zip: $baseProfile->zip,
                ui: $baseProfile->ui,
                permissions: $baseProfile->permissions,
                security: $baseProfile->security,
                cache: $baseProfile->cache,
                metadata: $baseProfile->metadata,
                storageQuota: $baseProfile->storageQuota,
                duplicateDetection: $baseProfile->duplicateDetection,
                share: [],
            );
            $disabledShareProfile = new ProfileConfig(
                name: 'share_disabled',
                basePath: $baseProfile->basePath,
                theme: $baseProfile->theme,
                locale: $baseProfile->locale,
                volumes: $baseProfile->volumes,
                driver: $baseProfile->driver,
                path: $baseProfile->path,
                urlPrefix: $baseProfile->urlPrefix,
                private: $baseProfile->private,
                driverOptions: $baseProfile->driverOptions,
                ignoreDotFiles: $baseProfile->ignoreDotFiles,
                excludePatterns: $baseProfile->excludePatterns,
                sortBy: $baseProfile->sortBy,
                sortDirection: $baseProfile->sortDirection,
                foldersFirst: $baseProfile->foldersFirst,
                uploadSubfolder: $baseProfile->uploadSubfolder,
                uploadAllow: $baseProfile->uploadAllow,
                uploadDeny: $baseProfile->uploadDeny,
                uploadMaxSize: $baseProfile->uploadMaxSize,
                overwritePolicy: $baseProfile->overwritePolicy,
                chunkUpload: $baseProfile->chunkUpload,
                naming: $baseProfile->naming,
                imageOptimization: $baseProfile->imageOptimization,
                thumbnail: $baseProfile->thumbnail,
                trash: $baseProfile->trash,
                zip: $baseProfile->zip,
                ui: $baseProfile->ui,
                permissions: $baseProfile->permissions,
                security: $baseProfile->security,
                cache: $baseProfile->cache,
                metadata: $baseProfile->metadata,
                storageQuota: $baseProfile->storageQuota,
                duplicateDetection: $baseProfile->duplicateDetection,
                share: ['enabled' => false],
            );

            $customConfigProvider = new class($baseProvider, $omittedShareProfile, $disabledShareProfile) implements ConfigProviderInterface {
                public function __construct(
                    private readonly YamlConfigProvider $inner,
                    private readonly ProfileConfig $omittedShareProfile,
                    private readonly ProfileConfig $disabledShareProfile,
                ) {
                }

                public function getProfile(string $name = 'default'): ProfileConfig
                {
                    return match ($name) {
                        'share_omitted' => $this->omittedShareProfile,
                        'share_disabled' => $this->disabledShareProfile,
                        default => $this->inner->getProfile($name),
                    };
                }

                public function getVolume(string $name): VolumeConfig
                {
                    return $this->inner->getVolume($name);
                }

                public function hasVolume(string $name): bool
                {
                    return $this->inner->hasVolume($name);
                }

                public function getVolumes(): array
                {
                    return $this->inner->getVolumes();
                }

                public function hasProfile(string $name): bool
                {
                    return $name === 'share_omitted' || $name === 'share_disabled' || $this->inner->hasProfile($name);
                }

                public function getProfileNames(): array
                {
                    return array_merge($this->inner->getProfileNames(), ['share_omitted', 'share_disabled']);
                }
            };

            $volRegistry = new VolumeRegistry($customConfigProvider, new FlysystemStorageFactory(new DynamicPathResolver()));
            $lister = new DirectoryLister($volRegistry, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), new NullMetadataStorage(), $guard, authorizer: $allowAuthorizer);
            $urlGen = $this->createStub(UrlGeneratorInterface::class);
            $shareSvc = new ShareLinkService(
                volumeRegistry: $volRegistry,
                pathNormalizer: $normalizer,
                urlGenerator: $urlGen,
                uriSigner: new UriSigner('test-secret-sweep-70-key'),
                fileSecurityGuard: $guard,
                authorizer: $allowAuthorizer,
            );
            $mkBrowser = fn (): BrowserComponent => new BrowserComponent(
                configProvider: $customConfigProvider,
                volumeRegistry: $volRegistry,
                directoryLister: $lister,
                trashManager: null,
                thumbnailManager: null,
                zipArchiveService: null,
                pathNormalizer: $normalizer,
                urlGenerator: $urlGen,
                iconSetRegistry: new IconSetRegistry($workDir),
                csrfValidator: new CsrfRequestValidator(),
                authChecker: $allowAllChecker,
                fileSecurityGuard: $guard,
                shareLinkService: $shareSvc,
                messageTranslator: new MessageTranslator(),
                authorizer: $allowAuthorizer,
            );

            $omittedComp = $mkBrowser();
            $omittedComp->mount('share_omitted', 'local', '', false, 'inline', 'classic', 'en');
            self::assertTrue($omittedComp->getCapabilities()['share'], 'BrowserComponent must default share capability to true when share.enabled is omitted');
            self::assertArrayHasKey('actions.share_link', $omittedComp->getI18nJson(), 'BrowserComponent must keep share i18n keys when share.enabled is omitted');

            $disabledComp = $mkBrowser();
            $disabledComp->mount('share_disabled', 'local', '', false, 'inline', 'classic', 'en');
            self::assertFalse($disabledComp->getCapabilities()['share'], 'BrowserComponent must respect explicit share.enabled=false');

            // 2. Unicode case-folding byte-length changes must not invert ancestor/descendant pruning order
            $apiCtrl = (new ReflectionClass(ApiController::class))->newInstanceWithoutConstructor();
            $apiNormProp = new ReflectionProperty(ApiController::class, 'pathNormalizer');
            $apiNormProp->setValue($apiCtrl, $normalizer);
            $pruneRef = new ReflectionMethod(ApiController::class, 'pruneNestedPaths');

            $opsSvc = (new ReflectionClass(FileOperationsService::class))->newInstanceWithoutConstructor();
            $opsNormProp = new ReflectionProperty(FileOperationsService::class, 'pathNormalizer');
            $opsNormProp->setValue($opsSvc, $normalizer);
            $dedupRef = new ReflectionMethod(FileOperationsService::class, 'deduplicateAndPruneBatchPaths');

            $casePairs = [
                ["\u{00DF}\u{00DF}\u{00DF}/a", "\u{1E9E}\u{1E9E}\u{1E9E}"],
                ["i\u{0307}i\u{0307}i\u{0307}/a", "\u{0130}\u{0130}\u{0130}"],
                ["\u{0130}\u{0130}\u{0130}/a", "i\u{0307}i\u{0307}i\u{0307}"],
            ];
            foreach ($casePairs as $pair) {
                $expectedRoot = $pair[1];
                $apiPruned = $pruneRef->invoke($apiCtrl, $pair, true);
                $opsPruned = $dedupRef->invoke($opsSvc, $pair, true);
                self::assertSame([$expectedRoot], $apiPruned, 'ApiController::pruneNestedPaths must prune descendant even when folded byte length expands/shrinks');
                self::assertSame([$expectedRoot], $opsPruned, 'FileOperationsService::deduplicateAndPruneBatchPaths must prune descendant even when folded byte length expands/shrinks');
            }

            // 3. UploadManager::resolveOverwritePolicy throws UploadValidationException instead of leaking InvalidPathException on >245B extension collisions
            $longExtFilename = 'a.' . str_repeat('x', 252);
            $collisionFs = $this->createStub(FilesystemOperator::class);
            $collisionFs->method('directoryExists')->willReturn(false);
            $collisionFs->method('fileExists')->willReturn(true);
            $uploadMgr = new UploadManager(
                volumeRegistry: $volRegistry,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: new EventDispatcher(),
                fileSecurityGuard: $guard,
                authorizer: $allowAuthorizer,
            );
            $resolveOverwriteRef = new ReflectionMethod(UploadManager::class, 'resolveOverwritePolicy');
            $localVol = $volRegistry->getVolumeForProfile($baseProfile, 'local');

            $thrown = null;
            try {
                $resolveOverwriteRef->invoke($uploadMgr, $collisionFs, '', $longExtFilename, 'rename', $localVol);
            } catch (FileManagerException $e) {
                $thrown = $e;
            }
            self::assertInstanceOf(UploadValidationException::class, $thrown);
            self::assertNotInstanceOf(InvalidPathException::class, $thrown);
            self::assertSame('errors.upload_failed', $thrown->getTranslationKey());
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep71NumericByteSizeConfigDirectoryListerAuthorizerOnlyAndPresignedFilenameNormalizationRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep71_' . bin2hex(random_bytes(4));
        $avatarsDir = $workDir . DIRECTORY_SEPARATOR . 'avatars';
        mkdir($avatarsDir . DIRECTORY_SEPARATOR . 'secret' . DIRECTORY_SEPARATOR . 'payroll', 0775, true);
        mkdir($avatarsDir . DIRECTORY_SEPARATOR . 'public', 0775, true);
        file_put_contents($avatarsDir . DIRECTORY_SEPARATOR . 'secret' . DIRECTORY_SEPARATOR . 'salary.pdf', 'confidential');
        file_put_contents($avatarsDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'readme.txt', 'hello');

        try {
            // 1. YamlConfigProvider & TrashManager preserve numeric byte-size YAML scalars (int/float)
            $processor = new Processor();
            $processed = $processor->processConfiguration(new Configuration(), [[
                'volumes' => [
                    'avatars' => ['driver' => 'LocalFileSystem', 'path' => $avatarsDir, 'upload_max_size' => 524288],
                ],
                'profiles' => [
                    'default' => [
                        'volumes' => ['avatars'],
                        'upload_max_size' => 1048576,
                        'storage_quota' => 52428800,
                        'trash' => ['enabled' => true, 'max_size' => 10485760],
                        'security' => ['voter_enabled' => false],
                    ],
                    'float_sizes' => [
                        'volumes' => ['avatars'],
                        'upload_max_size' => 2048.0,
                        'storage_quota' => 1048576.0,
                        'trash' => ['enabled' => true, 'max_size' => 4096.0],
                        'security' => ['voter_enabled' => false],
                    ],
                    'unlimited' => [
                        'volumes' => ['avatars'],
                        'upload_max_size' => '',
                        'security' => ['voter_enabled' => false],
                    ],
                ],
            ]]);

            $provider = new YamlConfigProvider(
                array_merge($processed['defaults'], ['base_path' => $workDir, 'metadata' => ['driver' => 'null']]),
                $processed['volumes'],
                $processed['profiles'],
            );
            $avatarVol = $provider->getVolume('avatars');
            $defaultProfile = $provider->getProfile('default');
            $floatProfile = $provider->getProfile('float_sizes');
            $unlimitedProfile = $provider->getProfile('unlimited');

            self::assertSame('524288', $avatarVol->uploadMaxSize);
            self::assertSame('1048576', $defaultProfile->uploadMaxSize);
            self::assertSame('52428800', $defaultProfile->storageQuota);
            self::assertSame('2048', $floatProfile->uploadMaxSize);
            self::assertSame('1048576', $floatProfile->storageQuota);
            self::assertSame('', $unlimitedProfile->uploadMaxSize);

            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $volReg = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
            $trashMgr = new TrashManager($volReg, $normalizer, new EventDispatcher(), $guard);
            $resolveMaxRef = new ReflectionMethod(TrashManager::class, 'resolveTrashMaxBytes');

            self::assertSame(10485760, $resolveMaxRef->invoke($trashMgr, $defaultProfile));
            self::assertSame(4096, $resolveMaxRef->invoke($trashMgr, $floatProfile));

            $tooLargeKey = null;
            try {
                $trashMgr->assertBatchCanMoveToTrash($defaultProfile, 'avatars', 10485761);
            } catch (FileManagerException $e) {
                $tooLargeKey = $e->getTranslationKey();
            }
            self::assertSame('errors.trash_item_too_large', $tooLargeKey);

            // 2. DirectoryLister enforces per-node/ancestor VIEW voters when given $authorizer without $authChecker
            $voterProfileRaw = $processed['profiles']['default'];
            $voterProfileRaw['security'] = ['voter_enabled' => true];
            $voterProvider = new YamlConfigProvider(
                ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                ['avatars' => ['label' => 'Avatars', 'driver' => 'LocalFileSystem', 'path' => $avatarsDir]],
                ['secured' => $voterProfileRaw],
            );
            $voterProfile = $voterProvider->getProfile('secured');
            $voterVolReg = new VolumeRegistry($voterProvider, new FlysystemStorageFactory(new DynamicPathResolver()));

            $pathScopedChecker = $this->createStub(AuthorizationCheckerInterface::class);
            $pathScopedChecker->method('isGranted')->willReturnCallback(
                static function (mixed $attribute, mixed $subject = null): bool {
                    if (!$subject instanceof FileManagerSubject) {
                        return false;
                    }
                    if ($attribute !== FileManagerPermissions::VIEW) {
                        return false;
                    }

                    return !in_array($subject->path, ['secret', 'secret/payroll'], true);
                },
            );

            $authorizerOnly = new FileManagerAuthorizer($pathScopedChecker, hasExternalVoters: true);
            self::assertTrue($authorizerOnly->hasAuthChecker());
            self::assertFalse((new FileManagerAuthorizer(null))->hasAuthChecker());

            $lister = new DirectoryLister(
                $voterVolReg,
                $normalizer,
                new DirectoryCacheManager(new ArrayAdapter()),
                new NullMetadataStorage(),
                $guard,
                authorizer: $authorizerOnly,
            );
            $treePaths = array_map(static fn (array $n): string => $n['path'], $lister->listFullTree($voterProfile, 'avatars'));
            self::assertContains('public', $treePaths);
            self::assertNotContains('secret', $treePaths);
            self::assertNotContains('secret/payroll', $treePaths);

            $salaryMatches = $lister->searchRecursive($voterProfile, 'avatars', '', 'salary');
            self::assertSame([], $salaryMatches->items, 'DirectoryLister must enforce ancestor VIEW check via authorizer when $authChecker constructor arg is omitted');

            $readmeMatches = $lister->searchRecursive($voterProfile, 'avatars', '', 'readme');
            self::assertCount(1, $readmeMatches->items);
            self::assertSame('public/readme.txt', $readmeMatches->items[0]->path);

            // 3. PresignedUploadService::prepareSafeFilename sanitizes macOS OS chars before strict check while blocking NTFS ADS
            $presigned = new PresignedUploadService(
                $volReg,
                new FlysystemStorageFactory(new DynamicPathResolver()),
                $normalizer,
                new FilenameNormalizer(),
                new EventDispatcher(),
            );
            $prepareSafeRef = new ReflectionMethod(PresignedUploadService::class, 'prepareSafeFilename');
            $cleanMov = (string) $prepareSafeRef->invoke($presigned, $defaultProfile, 'Screen Recording 2026-12-05 at 10:30:00.mov', '');
            self::assertStringEndsWith('.mov', $cleanMov);
            self::assertStringNotContainsString(':', $cleanMov);

            $adsRejected = null;
            try {
                $prepareSafeRef->invoke($presigned, $defaultProfile, 'evil.txt::$DATA', '');
            } catch (UploadValidationException $e) {
                $adsRejected = $e->getTranslationKey();
            }
            self::assertSame('errors.invalid_filename', $adsRejected);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep74PresignedSinglePutCompleteReEnforcesCreateFolderAndRollsBackUnauthorizedFolderCreation(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep74_' . bin2hex(random_bytes(4));
        $r2Dir = $workDir . DIRECTORY_SEPARATOR . 'r2';
        mkdir($r2Dir, 0775, true);

        try {
            $filesystem = new Filesystem(new LocalFilesystemAdapter($r2Dir));
            $provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'r2' => [
                        'label' => 'R2',
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => 'bucket', 'region' => 'auto'],
                    ],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['r2'],
                        'upload_allow' => ['application/pdf'],
                        'direct_upload' => [
                            'enabled' => true,
                            'min_size' => '0',
                            'max_size' => '5G',
                            'expires' => 600,
                            'fallback_to_server' => true,
                        ],
                        'security' => ['voter_enabled' => true, 'csrf_protection' => false],
                    ],
                ],
            );

            $mockFactory = new class($filesystem) implements StorageFactoryInterface {
                public function __construct(private readonly Filesystem $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };

            $allowCreateFolder = true;
            $checker = $this->createStub(AuthorizationCheckerInterface::class);
            $checker->method('isGranted')->willReturnCallback(
                static function (mixed $attribute, mixed $subject = null) use (&$allowCreateFolder): bool {
                    if (!$subject instanceof FileManagerSubject) {
                        return false;
                    }
                    if ($attribute === FileManagerPermissions::CREATE_FOLDER) {
                        return $allowCreateFolder;
                    }

                    return in_array($attribute, [FileManagerPermissions::VIEW, FileManagerPermissions::UPLOAD], true);
                },
            );

            $dispatcher = new EventDispatcher();
            $dispatched = [];
            $dispatcher->addListener(FileUploadedEvent::class, static function (FileUploadedEvent $event) use (&$dispatched): void {
                $dispatched[] = $event->path;
            });

            $authorizer = new FileManagerAuthorizer($checker, hasExternalVoters: true);
            $service = new PresignedUploadService(
                volumeRegistry: new VolumeRegistry($provider, $mockFactory),
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: new PathNormalizer(),
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                authorizer: $authorizer,
                signingSecret: 'sweep74-presign-secret-key',
                presigner: static fn (VolumeConfig $vol, string $path, int $size, string $mime): array => [
                    'url' => 'https://r2.example.invalid/' . $path,
                    'headers' => ['Content-Type' => $mime],
                ],
            );

            $profile = $provider->getProfile('default');
            $pdfPayload = "%PDF-1.4\n123";
            $pdfSize = strlen($pdfPayload);

            // 1. Revoked CREATE_FOLDER during single-PUT TTL rolls back unauthorized folder creation
            $init1 = $service->initiate($profile, 'new-dir', 'doc.pdf', $pdfSize, 'application/pdf', 'r2');
            self::assertSame('single', $init1['mode']);
            self::assertSame('new-dir/doc.pdf', $init1['path']);
            $filesystem->write('new-dir/doc.pdf', $pdfPayload);

            $allowCreateFolder = false;
            $authorizer->reset();
            $denied1 = false;
            try {
                $service->complete($profile, (string) $init1['completionToken'], 'r2');
            } catch (AccessDeniedException) {
                $denied1 = true;
            }
            self::assertTrue($denied1, 'Single-PUT complete() must re-enforce CREATE_FOLDER when permission was revoked mid-TTL');
            self::assertFalse($filesystem->fileExists('new-dir/doc.pdf'), 'Unauthorized single-PUT object must be rolled back');
            self::assertSame([], $dispatched);

            // 2. Folder deleted mid-TTL without CREATE_FOLDER also denies and rolls back re-materialized folder
            $filesystem->write('shared/keep.txt', 'keep');
            $init2 = $service->initiate($profile, 'shared', 'doc.pdf', $pdfSize, 'application/pdf', 'r2');
            $filesystem->deleteDirectory('shared');
            $filesystem->write('shared/doc.pdf', $pdfPayload);

            $denied2 = false;
            try {
                $service->complete($profile, (string) $init2['completionToken'], 'r2');
            } catch (AccessDeniedException) {
                $denied2 = true;
            }
            self::assertTrue($denied2, 'Single-PUT complete() must deny recreating a folder deleted between initiate() and complete()');
            self::assertFalse($filesystem->fileExists('shared/doc.pdf'));
            self::assertSame([], $dispatched);

            // 3. Legitimate single-PUT upload into existing non-empty folder succeeds without CREATE_FOLDER
            $filesystem->write('shared/keep.txt', 'keep');
            $init3 = $service->initiate($profile, 'shared', 'ok.pdf', $pdfSize, 'application/pdf', 'r2');
            $filesystem->write('shared/ok.pdf', $pdfPayload);
            $done3 = $service->complete($profile, (string) $init3['completionToken'], 'r2');
            self::assertTrue($done3['completed']);
            self::assertTrue($filesystem->fileExists('shared/ok.pdf'));
            self::assertSame(['shared/ok.pdf'], $dispatched);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep75PresignedTransientStorageErrorsRemainRetryableAndSubfolderMarkerPreservedRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep75_' . bin2hex(random_bytes(4));
        $r2Dir = $workDir . DIRECTORY_SEPARATOR . 'r2';
        mkdir($r2Dir, 0775, true);

        try {
            $innerFs = new Filesystem(new LocalFilesystemAdapter($r2Dir));
            $failListOnce = false;
            $failDirOnce = false;
            $flakyFs = new class($innerFs, $failListOnce, $failDirOnce) implements FilesystemOperator {
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    public bool &$failListOnce,
                    public bool &$failDirOnce,
                ) {
                }

                public function fileExists(string $location): bool
                {
                    return $this->inner->fileExists($location);
                }

                public function directoryExists(string $location): bool
                {
                    if ($this->failDirOnce) {
                        $this->failDirOnce = false;

                        throw new RuntimeException('S3 503 SlowDown on directoryExists');
                    }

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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    if ($this->failListOnce) {
                        $this->failListOnce = false;

                        throw new RuntimeException('S3 503 SlowDown on listContents');
                    }

                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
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

            $provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'r2' => [
                        'label' => 'R2',
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => 'bucket', 'region' => 'auto'],
                    ],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['r2'],
                        'upload_allow' => ['application/pdf'],
                        'direct_upload' => ['enabled' => true, 'min_size' => '0', 'max_size' => '5G', 'expires' => 600, 'fallback_to_server' => true],
                        'security' => ['voter_enabled' => true, 'csrf_protection' => false],
                    ],
                ],
            );

            $mockFactory = new class($flakyFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };

            $checker = $this->createStub(AuthorizationCheckerInterface::class);
            $checker->method('isGranted')->willReturnCallback(
                static function (mixed $attribute, mixed $subject = null): bool {
                    if (!$subject instanceof FileManagerSubject) {
                        return false;
                    }

                    return in_array($attribute, [FileManagerPermissions::VIEW, FileManagerPermissions::UPLOAD], true);
                },
            );

            $dispatcher = new EventDispatcher();
            $replayCache = new ArrayAdapter();
            $service = new PresignedUploadService(
                volumeRegistry: new VolumeRegistry($provider, $mockFactory),
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: new PathNormalizer(),
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                authorizer: new FileManagerAuthorizer($checker, hasExternalVoters: true),
                signingSecret: 'sweep75-presign-secret-key',
                presigner: static fn (VolumeConfig $vol, string $path, int $size, string $mime): array => [
                    'url' => 'https://r2.example.invalid/' . $path,
                    'headers' => ['Content-Type' => $mime],
                ],
                replayCache: $replayCache,
            );

            $profile = $provider->getProfile('default');
            $volReg = new VolumeRegistry($provider, $mockFactory);
            $vol = $volReg->getVolumeForProfile($profile, 'r2');
            $pdfPayload = "%PDF-1.4\n123";
            $pdfSize = strlen($pdfPayload);

            // 1. Transient listContents failure in single-PUT complete() must remain retryable (keeps file & token)
            $innerFs->write('shared/keep.txt', 'keep');
            $init = $service->initiate($profile, 'shared', 'retry.pdf', $pdfSize, 'application/pdf', 'r2');
            $innerFs->write('shared/retry.pdf', $pdfPayload);

            $failListOnce = true;
            $transientCaught = null;
            try {
                $service->complete($profile, (string) $init['completionToken'], 'r2');
            } catch (RuntimeException $e) {
                $transientCaught = $e->getMessage();
            }
            self::assertSame('S3 503 SlowDown on listContents', $transientCaught);
            self::assertTrue($innerFs->fileExists('shared/retry.pdf'), 'Transient storage error must NOT delete uploaded object');

            $retried = $service->complete($profile, (string) $init['completionToken'], 'r2');
            self::assertTrue($retried['completed'], 'Retry with SAME completion token must succeed after transient storage error');

            // 2. Transient directoryExists failure inside assertSubfolderCreationAllowed propagates cleanly
            $assertSubRef = new ReflectionMethod(PresignedUploadService::class, 'assertSubfolderCreationAllowed');
            $failDirOnce = true;
            $dirTransientCaught = null;
            try {
                $assertSubRef->invoke($service, $profile, $vol, $flakyFs, 'shared');
            } catch (RuntimeException $e) {
                $dirTransientCaught = $e->getMessage();
            }
            self::assertSame('S3 503 SlowDown on directoryExists', $dirTransientCaught);

            // 3. Virtual-only intermediate directory is ignored when no sibling or S3 marker exists, and subMarkerHead probe is present
            $dirExclRef = new ReflectionMethod(PresignedUploadService::class, 'directoryExistsExcludingUploadedFile');
            $innerFs->write('docs/2026/photo.jpg', 'img');
            self::assertFalse($dirExclRef->invoke($service, $vol, $flakyFs, 'docs', 'docs/2026/photo.jpg'));
            $presignSrc = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Service' . DIRECTORY_SEPARATOR . 'PresignedUploadService.php');
            self::assertStringContainsString("\$subMarkerHead = \$this->storageFactory->headS3Object(\$volume, \$entryPath . '/', \$filesystem);", $presignSrc);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep76SanitizedSvgRenameRollsBackOrphanTargetAndInvalidatesQuotaCacheUnderLockRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep76_' . bin2hex(random_bytes(4));
        $localDir = $workDir . DIRECTORY_SEPARATOR . 'local';
        mkdir($localDir, 0775, true);

        try {
            $innerFs = new Filesystem(new LocalFilesystemAdapter($localDir));
            $failDeleteOnce = false;
            $spyLocksOnWriteOrDelete = [];
            $heldLocksProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldLocks');

            $spyFs = new class($innerFs, $failDeleteOnce, $spyLocksOnWriteOrDelete, $heldLocksProp) implements FilesystemOperator {
                /** @param list<array<string, int>> $spyLocks */
                public function __construct(
                    private readonly FilesystemOperator $inner,
                    public bool &$failDeleteOnce,
                    public array &$spyLocks,
                    private readonly ReflectionProperty $heldLocksProp,
                ) {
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

                public function listContents(string $location, bool $deep = false): DirectoryListing
                {
                    return $this->inner->listContents($location, $deep);
                }

                public function lastModified(string $location): int
                {
                    return $this->inner->lastModified($location);
                }

                public function fileSize(string $location): int
                {
                    return $this->inner->fileSize($location);
                }

                public function mimeType(string $location): string
                {
                    return $this->inner->mimeType($location);
                }

                public function visibility(string $location): string
                {
                    return $this->inner->visibility($location);
                }

                public function checksum(string $location, array $config = []): string
                {
                    return $this->inner->checksum($location, $config);
                }

                public function publicUrl(string $location, array $config = []): string
                {
                    return $this->inner->publicUrl($location, $config);
                }

                public function temporaryUrl(string $location, DateTimeInterface $expiresAt, array $config = []): string
                {
                    return $this->inner->temporaryUrl($location, $expiresAt, $config);
                }

                public function write(string $location, string $contents, array $config = []): void
                {
                    $this->spyLocks[] = $this->heldLocksProp->getValue();
                    $this->inner->write($location, $contents, $config);
                }

                public function writeStream(string $location, $contents, array $config = []): void
                {
                    $this->inner->writeStream($location, $contents, $config);
                }

                public function setVisibility(string $location, string $visibility): void
                {
                    $this->inner->setVisibility($location, $visibility);
                }

                public function delete(string $location): void
                {
                    if ($this->failDeleteOnce) {
                        $this->failDeleteOnce = false;

                        throw new RuntimeException('Transient delete failure after SVG write');
                    }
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

            $provider = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir]],
                profiles: [
                    'default' => [
                        'volumes' => ['local'],
                        'storage_quota' => '10M',
                        'naming' => ['allow_extension_change' => true],
                        'security' => ['voter_enabled' => false, 'sanitize_svg' => true],
                    ],
                ],
            );

            $mockFactory = new class($spyFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };

            $pool = new ArrayAdapter();
            $cacheMgr = new DirectoryCacheManager($pool);
            $volReg = new VolumeRegistry($provider, $mockFactory);
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $dispatcher = new EventDispatcher();
            $quotaChecker = new StorageQuotaChecker($volReg, $normalizer, $cacheMgr);
            $trashMgr = new TrashManager($volReg, $normalizer, $dispatcher, $guard, quotaChecker: $quotaChecker);

            $ops = new FileOperationsService(
                volumeRegistry: $volReg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                trashManager: $trashMgr,
                metadataStorage: new NullMetadataStorage(),
                eventDispatcher: $dispatcher,
                fileSecurityGuard: $guard,
                quotaChecker: $quotaChecker,
                svgSanitizer: new SvgSanitizer(),
            );

            $profile = $provider->getProfile('default');
            $localVol = $volReg->getVolumeForProfile($profile, 'local');
            $quotaCacheKey = $normalizer->buildCanonicalKey($localVol, '__quota__', $workDir);
            $innerFs->write('icon.xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="10" height="10"/></svg>');

            // 1. Warm __quota__ cache, then fail delete('icon.xml') during sanitized SVG rename
            $quotaChecker->getQuotaSummary($profile, 'local');
            self::assertTrue($cacheMgr->peek($profile, $quotaCacheKey)['hit']);

            $failDeleteOnce = true;
            $errMsg = null;
            try {
                $ops->rename($profile, 'icon.xml', 'icon.svg', 'local');
            } catch (RuntimeException $e) {
                $errMsg = $e->getMessage();
            }
            self::assertSame('Transient delete failure after SVG write', $errMsg);
            self::assertFalse($innerFs->fileExists('icon.svg'), 'Orphan sanitized target icon.svg must be rolled back when source delete fails');
            self::assertTrue($innerFs->fileExists('icon.xml'));
            self::assertFalse($cacheMgr->peek($profile, $quotaCacheKey)['hit'], 'Failure path must invalidate __quota__ cache cleanly');

            // 2. Successful sanitized SVG rename invalidates __quota__ cache while holding quota lock and writes sanitized content
            $quotaChecker->getQuotaSummary($profile, 'local');
            self::assertTrue($cacheMgr->peek($profile, $quotaCacheKey)['hit']);
            $renamed = $ops->rename($profile, 'icon.xml', 'icon.svg', 'local');
            self::assertSame('icon.svg', $renamed);
            self::assertFalse($innerFs->fileExists('icon.xml'));
            $writtenSvg = $innerFs->read('icon.svg');
            self::assertStringNotContainsString('<script', $writtenSvg);
            self::assertNotEmpty($spyLocksOnWriteOrDelete[0] ?? []);
            self::assertFalse($cacheMgr->peek($profile, $quotaCacheKey)['hit'], 'Successful sanitized SVG rename must invalidate __quota__ cache');
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep80FallbackToRootDoesNotBypassClearCacheAndDirectoryListerEnforcesClearCacheRegressions(): void
    {
        $workDir = sys_get_temp_dir() . '/liveux_sweep80_' . bin2hex(random_bytes(4));
        $localDir = $workDir . '/vol';
        mkdir($localDir, 0775, true);
        file_put_contents($localDir . '/root.txt', 'root');

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard($normalizer);
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $prov = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir, 'cache_ttl' => 60]],
                profiles: [
                    'vp' => [
                        'volumes' => ['local'],
                        'cache' => ['enabled' => true],
                        'security' => ['voter_enabled' => true],
                        'ui' => ['show_folder_tree' => false],
                    ],
                ],
            );
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $reg = new VolumeRegistry($prov, $storageFactory);
            $profile = $prov->getProfile('vp');

            // Voter grants VIEW everywhere, grants CLEAR_CACHE on 'alice' ($path !== ''), DENIES CLEAR_CACHE on root ''
            $subClearChecker = new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    if ($subject instanceof FileManagerSubject && $attribute === FileManagerPermissions::CLEAR_CACHE) {
                        return $subject->path !== '';
                    }

                    return true;
                }
            };
            $subClearAuth = new FileManagerAuthorizer($subClearChecker, true);
            $lister = new DirectoryLister($reg, $normalizer, $cacheMgr, new NullMetadataStorage(), $guard, authorizer: $subClearAuth);

            // 1. Prime root '' cache, then write external.txt on disk outside FileManager
            $primed = $lister->list($profile, 'local', '');
            self::assertFalse($primed->fromCache);
            file_put_contents($localDir . '/external.txt', 'external');

            // 2. Service-level gate: DirectoryLister::list(..., forceRefresh: true) without root CLEAR_CACHE must NOT evict root cache
            $direct = $lister->list($profile, 'local', '', forceRefresh: true);
            self::assertTrue($direct->fromCache, 'DirectoryLister::list() must not evict root cache when CLEAR_CACHE on "" is denied');
            $directNames = array_map(static fn ($item): string => $item->name, $direct->items);
            self::assertNotContains('external.txt', $directNames);

            // 3. Controller fallback gate: ?path=alice&refresh=1&fallback=1 falls back to '' and must NOT bypass CLEAR_CACHE on ''
            $urlGen = $this->createStub(UrlGeneratorInterface::class);
            $urlGen->method('generate')->willReturn('/_liveux-file-manager/download');
            $api = new ApiController(
                configProvider: $prov,
                volumeRegistry: $reg,
                directoryLister: $lister,
                cacheManager: $cacheMgr,
                pathNormalizer: $normalizer,
                urlGenerator: $urlGen,
                authChecker: $subClearChecker,
                fileSecurityGuard: $guard,
            );
            $req = Request::create('/api/list', 'GET', [
                'profile' => 'vp',
                'volume' => 'local',
                'path' => 'alice',
                'refresh' => '1',
                'fallback' => '1',
            ]);
            $resp = $api->list($req);
            self::assertSame(200, $resp->getStatusCode());
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $resp->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('', $payload['path']);
            self::assertTrue($payload['fallbackApplied']);
            self::assertTrue($payload['fromCache'], 'Fallback from missing subfolder "alice" to root "" must not evict root cache without root CLEAR_CACHE');
            $payloadNames = array_map(static fn (array $item): string => (string) ($item['name'] ?? ''), $payload['items']);
            self::assertNotContains('external.txt', $payloadNames);

            // 4. Positive control: with CLEAR_CACHE granted on root '', forceRefresh evicts cache and sees external.txt
            $allowAllAuth = new FileManagerAuthorizer(new class implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
                {
                    return true;
                }
            }, true);
            $allowLister = new DirectoryLister($reg, $normalizer, $cacheMgr, new NullMetadataStorage(), $guard, authorizer: $allowAllAuth);
            $refreshed = $allowLister->list($profile, 'local', '', forceRefresh: true);
            self::assertFalse($refreshed->fromCache, 'Root CLEAR_CACHE grant must allow forceRefresh to rescan directory');
            $refreshedNames = array_map(static fn ($item): string => $item->name, $refreshed->items);
            self::assertContains('external.txt', $refreshedNames);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep84CloudReservationBatchReleaseApiDialogCsrfSkipTreeFlattenAndVoterResetTagRegressions(): void
    {
        // 1. CloudPathReservationStore::releaseBatch() removes multiple file reservations and specific dir leases atomically while preserving co-held leases
        $batchDirKey = 's3::sweep84-bucket::' . bin2hex(random_bytes(4));
        $leaseA1 = '';
        $leaseA2 = '';
        $leaseB1 = '';
        try {
            CloudPathReservationStore::withLockedTypedReservations(
                $batchDirKey,
                static function (array &$reserved, int $now, array $dirLeases, callable $acquireDirLease) use (&$leaseA1, &$leaseA2, &$leaseB1): void {
                    $reserved['alpha.jpg'] = $now + 600;
                    $reserved['beta.jpg'] = $now + 600;
                    $reserved['keep.jpg'] = $now + 600;
                    $leaseA1 = $acquireDirLease('dirA', 600);
                    $leaseA2 = $acquireDirLease('dirA', 600);
                    $leaseB1 = $acquireDirLease('dirB', 600);
                },
            );

            CloudPathReservationStore::releaseBatch(
                $batchDirKey,
                ['alpha.jpg', 'beta.jpg'],
                [
                    ['path' => 'dirA', 'leaseId' => $leaseA1],
                    ['path' => 'dirB', 'leaseId' => $leaseB1],
                ],
            );

            self::assertFalse(CloudPathReservationStore::isFileReserved($batchDirKey, 'alpha.jpg'));
            self::assertFalse(CloudPathReservationStore::isFileReserved($batchDirKey, 'beta.jpg'));
            self::assertTrue(CloudPathReservationStore::isFileReserved($batchDirKey, 'keep.jpg'));
            self::assertTrue(CloudPathReservationStore::isDirectoryReserved($batchDirKey, 'dirA'), 'Co-held second lease on dirA must survive releaseBatch');
            self::assertFalse(CloudPathReservationStore::isDirectoryReserved($batchDirKey, 'dirB'));
        } finally {
            CloudPathReservationStore::releaseBatch(
                $batchDirKey,
                ['alpha.jpg', 'beta.jpg', 'keep.jpg'],
                [
                    ['path' => 'dirA', 'leaseId' => $leaseA1],
                    ['path' => 'dirA', 'leaseId' => $leaseA2],
                    ['path' => 'dirB', 'leaseId' => $leaseB1],
                ],
            );
        }
        self::assertSame([], CloudPathReservationStore::snapshot($batchDirKey));

        // 2. ApiController::dialog() skips CsrfRequestValidator::getTokenValue() when security.csrf_protection is false
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep84_' . bin2hex(random_bytes(4));
        $localDir = $workDir . DIRECTORY_SEPARATOR . 'local';
        $cloudDir = $workDir . DIRECTORY_SEPARATOR . 'cloud';
        mkdir($localDir . '/a/a1', 0775, true);
        mkdir($localDir . '/a/a2', 0775, true);
        mkdir($localDir . '/b/b1', 0775, true);
        file_put_contents($localDir . '/a/root_a.txt', 'ra');
        file_put_contents($localDir . '/a/a1/a1.txt', 'a1');
        file_put_contents($localDir . '/b/b1/b1.txt', 'b1');

        mkdir($cloudDir . '/a/a1', 0775, true);
        mkdir($cloudDir . '/a/a2', 0775, true);
        mkdir($cloudDir . '/b/b1', 0775, true);
        file_put_contents($cloudDir . '/a/root_a.txt', 'ra');
        file_put_contents($cloudDir . '/a/a1/a1.txt', 'a1');
        file_put_contents($cloudDir . '/b/b1/b1.txt', 'b1');

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard($normalizer);
            $cacheMgr = new DirectoryCacheManager(new ArrayAdapter());
            $prov = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir],
                    'cloud_sim' => ['label' => 'Cloud', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b84']],
                ],
                profiles: [
                    'no_csrf' => [
                        'volumes' => ['local'],
                        'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                        'permissions' => ['view' => true],
                    ],
                    'with_csrf' => [
                        'volumes' => ['local'],
                        'security' => ['csrf_protection' => true, 'voter_enabled' => false],
                        'permissions' => ['view' => true],
                    ],
                    'cloud_prof' => [
                        'volumes' => ['cloud_sim'],
                        'security' => ['voter_enabled' => false],
                        'permissions' => ['view' => true],
                    ],
                ],
            );

            $cloudFs = new Filesystem(new LocalFilesystemAdapter($cloudDir));
            $storageFactory = new class($cloudFs) implements StorageFactoryInterface {
                public function __construct(private readonly FilesystemOperator $cloudFs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    if (!$volume->isLocalFilesystem()) {
                        return $this->cloudFs;
                    }

                    return new Filesystem(new LocalFilesystemAdapter((string) $volume->path));
                }
            };
            $reg = new VolumeRegistry($prov, $storageFactory);
            $lister = new DirectoryLister($reg, $normalizer, $cacheMgr, new NullMetadataStorage(), $guard);

            $csrfCalls = 0;
            $spyCsrfMgr = new class($csrfCalls) implements CsrfTokenManagerInterface {
                public function __construct(public int &$calls)
                {
                }

                public function getToken(string $tokenId): CsrfToken
                {
                    ++$this->calls;

                    return new CsrfToken($tokenId, 'tok-' . $this->calls);
                }

                public function refreshToken(string $tokenId): CsrfToken
                {
                    return new CsrfToken($tokenId, 'refreshed');
                }

                public function removeToken(string $tokenId): ?string
                {
                    return null;
                }

                public function isTokenValid(CsrfToken $token): bool
                {
                    return true;
                }
            };

            $twig = new Environment(new ArrayLoader([
                '@LiveUXFileManager/components/DialogFrame.html.twig' => '<div>dialog:{{ profile }}</div>',
            ]));
            $api = new ApiController(
                configProvider: $prov,
                volumeRegistry: $reg,
                directoryLister: $lister,
                cacheManager: $cacheMgr,
                pathNormalizer: $normalizer,
                csrfValidator: new CsrfRequestValidator($spyCsrfMgr),
                fileSecurityGuard: $guard,
                twig: $twig,
            );

            $resNoCsrf = $api->dialog(Request::create('/api/dialog', 'GET', ['profile' => 'no_csrf', 'volume' => 'local']));
            self::assertSame(200, $resNoCsrf->getStatusCode());
            self::assertSame(0, $csrfCalls, 'ApiController::dialog() must not materialize a session CSRF token when csrf_protection is false');

            $resWithCsrf = $api->dialog(Request::create('/api/dialog', 'GET', ['profile' => 'with_csrf', 'volume' => 'local']));
            self::assertSame(200, $resWithCsrf->getStatusCode());
            self::assertSame(1, $csrfCalls, 'ApiController::dialog() must materialize CSRF token before releasing session lock when csrf_protection is true');

            // 3. DirectoryLister::listFullTree() & loadCachedRawTree() O(N) direct-out pre-order & recursive counts match for both local and cloud volumes
            $localTree = $lister->listFullTree($prov->getProfile('no_csrf'), 'local');
            $cloudTree = $lister->listFullTree($prov->getProfile('cloud_prof'), 'cloud_sim');
            self::assertSame(['a', 'a/a1', 'a/a2', 'b', 'b/b1'], array_column($localTree, 'path'));
            self::assertSame(['a', 'a/a1', 'a/a2', 'b', 'b/b1'], array_column($cloudTree, 'path'));

            $rawTreeRef = new ReflectionMethod($lister, 'loadCachedRawTree');
            /** @var list<array<string, mixed>> $localRaw */
            $localRaw = $rawTreeRef->invoke($lister, $prov->getProfile('no_csrf'), $reg->getVolumeForProfile($prov->getProfile('no_csrf'), 'local'), true);
            /** @var list<array<string, mixed>> $cloudRaw */
            $cloudRaw = $rawTreeRef->invoke($lister, $prov->getProfile('cloud_prof'), $reg->getVolumeForProfile($prov->getProfile('cloud_prof'), 'cloud_sim'), true);
            $extractSummary = static fn (array $tree): array => array_map(
                static fn (array $n): array => [
                    'path' => $n['path'],
                    'depth' => $n['depth'],
                    'directFileCount' => $n['directFileCount'],
                    'directItemCount' => $n['directItemCount'],
                    'recursiveFileCount' => $n['recursiveFileCount'],
                ],
                $tree,
            );
            $expectedTree = [
                ['path' => 'a', 'depth' => 0, 'directFileCount' => 1, 'directItemCount' => 3, 'recursiveFileCount' => 2],
                ['path' => 'a/a1', 'depth' => 1, 'directFileCount' => 1, 'directItemCount' => 1, 'recursiveFileCount' => 1],
                ['path' => 'a/a2', 'depth' => 1, 'directFileCount' => 0, 'directItemCount' => 0, 'recursiveFileCount' => 0],
                ['path' => 'b', 'depth' => 0, 'directFileCount' => 0, 'directItemCount' => 1, 'recursiveFileCount' => 1],
                ['path' => 'b/b1', 'depth' => 1, 'directFileCount' => 1, 'directItemCount' => 1, 'recursiveFileCount' => 1],
            ];
            self::assertSame($expectedTree, $extractSummary($localRaw));
            self::assertSame($expectedTree, $extractSummary($cloudRaw));

            // 4. config/services.php explicitly tags FileManagerVoter with kernel.reset (method: reset)
            $container = new ContainerBuilder();
            $loader = new PhpFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/config'));
            $loader->load('services.php');
            self::assertTrue($container->hasDefinition(FileManagerVoter::class));
            $voterDef = $container->getDefinition(FileManagerVoter::class);
            self::assertTrue($voterDef->hasTag('security.voter'));
            self::assertSame([['method' => 'reset']], $voterDef->getTag('kernel.reset'));

            // 5. ZipArchiveService::preReserveCloudExtractCandidates() handles numeric directory ('2026') without int-key TypeError
            $numZipFile = $workDir . DIRECTORY_SEPARATOR . 'num_dir.zip';
            $nz = new ZipArchive();
            self::assertTrue($nz->open($numZipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
            $nz->addFromString('2026/a.txt', 'alpha');
            $nz->addFromString('2026/b.txt', 'beta');
            $nz->close();
            self::assertTrue($nz->open($numZipFile) === true);
            $zipSvc85 = new ZipArchiveService($reg, $normalizer, $guard, new SvgSanitizer(), null, new EventDispatcher());
            $preReserveRef = new ReflectionMethod($zipSvc85, 'preReserveCloudExtractCandidates');
            $cloudVol85 = $reg->getVolumeForProfile($prov->getProfile('cloud_prof'), 'cloud_sim');
            $heldPre85 = [];
            try {
                $preReserveRef->invokeArgs($zipSvc85, [
                    $nz,
                    $cloudFs,
                    new FlysystemStorageFactory(new DynamicPathResolver()),
                    $prov->getProfile('cloud_prof'),
                    $cloudVol85,
                    '',
                    200,
                    ['files' => [], 'dirs' => []],
                    &$heldPre85,
                ]);
                $canon2026 = $normalizer->buildCanonicalKey($cloudVol85, '2026', $workDir);
                self::assertTrue(CloudPathReservationStore::isFileReserved($canon2026, '2026/a.txt'));
                self::assertTrue(CloudPathReservationStore::isFileReserved($canon2026, '2026/b.txt'));
                self::assertSame('2026/a.txt', $heldPre85[$canon2026]['a.txt'] ?? null);
                self::assertSame('2026/b.txt', $heldPre85[$canon2026]['b.txt'] ?? null);
            } finally {
                $nz->close();
                $releaseHeldRef = new ReflectionMethod($zipSvc85, 'releaseHeldCloudReservations');
                $releaseHeldRef->invoke($zipSvc85, $heldPre85, []);
            }
            self::assertSame([], CloudPathReservationStore::snapshot($normalizer->buildCanonicalKey($cloudVol85, '2026', $workDir)));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep86ChunkedMetaPreloadDbalExactRelocateNumericCachePutManyAndTrashFifoMapRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep86_' . bin2hex(random_bytes(4));
        $localDir = $workDir . DIRECTORY_SEPARATOR . 'local';
        mkdir($localDir, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard($normalizer);
            $prov = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir, 'cache_ttl' => 60]],
                profiles: [
                    'p86' => [
                        'volumes' => ['local'],
                        'cache' => ['enabled' => true],
                        'security' => ['voter_enabled' => false],
                        'permissions' => ['view' => true, 'trash_purge' => true],
                        'trash' => ['enabled' => true, 'max_size' => '100B'],
                    ],
                ],
            );
            $reg = new VolumeRegistry($prov, new FlysystemStorageFactory(new DynamicPathResolver()));
            $profile = $prov->getProfile('p86');

            // 1. DirectoryLister::filterRawEntries() & MetadataSyncListener::flushCopyPhase() chunk preload() in 400-item batches
            $spyMeta = new class implements FolderMetadataStorageInterface {
                /** @var list<int> */
                public array $preloadBatchSizes = [];

                /** @var array<string, true> */
                public array $lastPreloadedKeys = [];

                public int $unpreloadedGets = 0;

                /** @var array<string, FolderMetadata> */
                public array $store = [];

                /** @param list<string> $keys */
                public function preload(array $keys): void
                {
                    $this->preloadBatchSizes[] = count($keys);
                    $this->lastPreloadedKeys = array_fill_keys($keys, true);
                }

                public function get(string $canonicalKey): FolderMetadata
                {
                    if (!isset($this->lastPreloadedKeys[$canonicalKey])) {
                        ++$this->unpreloadedGets;
                    }

                    return $this->store[$canonicalKey] ?? FolderMetadata::empty();
                }

                public function save(string $canonicalKey, FolderMetadata $metadata): void
                {
                    $this->store[$canonicalKey] = $metadata;
                }

                /** @param array<string, FolderMetadata> $items */
                public function saveMany(array $items): void
                {
                    foreach ($items as $k => $v) {
                        $this->store[(string) $k] = $v;
                    }
                }

                public function delete(string $canonicalKey): void
                {
                    unset($this->store[$canonicalKey]);
                }

                /** @return array<string, FolderMetadata> */
                public function all(): array
                {
                    return $this->store;
                }

                public function relocatePrefix(string $oldCanonicalPrefix, string $newCanonicalPrefix): void
                {
                }

                public function copyPrefix(string $sourceCanonicalPrefix, string $targetCanonicalPrefix): void
                {
                }
            };
            $spyMeta->store['local::f0.txt'] = new FolderMetadata(tags: ['needle']);
            $spyMeta->store['local::f401.txt'] = new FolderMetadata(tags: ['needle']);
            $spyMeta->store['local::f849.txt'] = new FolderMetadata(tags: ['needle']);

            $rawEntries = [];
            for ($i = 0; $i < 850; ++$i) {
                $rawEntries[] = [
                    'kind' => 'file',
                    'name' => sprintf('f%d.txt', $i),
                    'path' => sprintf('f%d.txt', $i),
                    'canonicalPath' => sprintf('local::f%d.txt', $i),
                    'size' => 10,
                    'lastModified' => 1700000000,
                    'mimeType' => 'text/plain',
                ];
            }
            $lister86 = new DirectoryLister($reg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), $spyMeta, $guard);
            $filterRef = new ReflectionMethod($lister86, 'filterRawEntries');
            /** @var list<array<string, mixed>> $matched */
            $matched = $filterRef->invoke($lister86, $profile, $reg->getVolumeForProfile($profile, 'local'), $rawEntries, 'all', 'needle');
            self::assertSame([400, 400, 50], $spyMeta->preloadBatchSizes, 'DirectoryLister must chunk metadata preload() in 400-item batches');
            self::assertSame(0, $spyMeta->unpreloadedGets, 'Every get() must hit the active preloaded 400-item chunk');
            self::assertSame(['f0.txt', 'f401.txt', 'f849.txt'], array_column($matched, 'name'));

            // MetadataSyncListener::flushCopyPhase() also chunks preload() and preserves cross-chunk chained copies
            $spyMeta->preloadBatchSizes = [];
            $spyMeta->unpreloadedGets = 0;
            $spyMeta->store = ['local::c0.txt' => new FolderMetadata(title: 'origin-title')];
            $copies = [['local::c0.txt', 'local::c410.txt']];
            for ($i = 1; $i < 449; ++$i) {
                $copies[] = [sprintf('local::src%d.txt', $i), sprintf('local::dst%d.txt', $i)];
            }
            $copies[] = ['local::c410.txt', 'local::c449.txt'];
            $syncListener = new MetadataSyncListener($spyMeta, null, $reg);
            $flushCopyRef = new ReflectionMethod($syncListener, 'flushCopyPhase');
            $flushCopyRef->invoke($syncListener, $spyMeta, $copies);
            self::assertSame([400, 49], $spyMeta->preloadBatchSizes, 'flushCopyPhase() must chunk preload() and skip already-staged chained source keys');
            self::assertSame(0, $spyMeta->unpreloadedGets);
            self::assertSame('origin-title', $spyMeta->store['local::c449.txt']->title);

            // 2. DoctrineDbalMetadataStorage::relocatePrefixes() O(1) exact fast-path preserves overwrite, chaining, target clearing, and prefix moves
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbalMeta = new DoctrineDbalMetadataStorage($conn, 'liveux_fm_meta_s86');
            $dbalMeta->save('vol::a.jpg', new FolderMetadata(title: 'from-a'));
            $dbalMeta->save('vol::b.jpg', new FolderMetadata(title: 'old-b'));
            $dbalMeta->save('vol::c.jpg', new FolderMetadata(title: 'old-c'));
            $dbalMeta->save('vol::keep.jpg', new FolderMetadata(title: 'stay'));
            $dbalMeta->save('vol::dir/sub.jpg', new FolderMetadata(title: 'sub-item'));

            $dbalMeta->relocatePrefixes([
                ['old' => 'vol::a.jpg', 'new' => 'vol::b.jpg', 'exact' => true],
                ['old' => 'vol::b.jpg', 'new' => 'vol::d.jpg', 'exact' => true],
                ['old' => 'vol::missing.jpg', 'new' => 'vol::c.jpg', 'exact' => true],
                ['old' => 'vol::dir', 'new' => 'vol::dir2', 'exact' => false],
            ]);
            self::assertTrue($dbalMeta->get('vol::a.jpg')->isEmpty());
            self::assertTrue($dbalMeta->get('vol::b.jpg')->isEmpty());
            self::assertTrue($dbalMeta->get('vol::c.jpg')->isEmpty(), 'Exact move from metadata-free source must clear overwritten destination metadata');
            self::assertSame('from-a', $dbalMeta->get('vol::d.jpg')->title, 'Chained exact moves (a -> b -> d) must preserve payload');
            self::assertSame('stay', $dbalMeta->get('vol::keep.jpg')->title);
            self::assertTrue($dbalMeta->get('vol::dir/sub.jpg')->isEmpty());
            self::assertSame('sub-item', $dbalMeta->get('vol::dir2/sub.jpg')->title);

            // 3. DirectoryCacheManager::putMany() handles numeric string keys ('0', '2026') on both taggable and generation-keyed pools
            $tagCache = new DirectoryCacheManager(new TagAwareAdapter(new ArrayAdapter()));
            $genCache = new DirectoryCacheManager(new ArrayAdapter());
            foreach ([$tagCache, $genCache] as $cm) {
                self::assertTrue($cm->putMany($profile, ['0' => ['zero'], '2026' => ['year']], 60));
                $hitZero = false;
                $valZero = $cm->remember($profile, '0', static function () use (&$hitZero): array {
                    $hitZero = true;

                    return ['miss'];
                }, 60);
                self::assertFalse($hitZero);
                self::assertSame(['data' => ['zero'], 'hit' => true], $valZero);

                $hitYear = false;
                $valYear = $cm->remember($profile, '2026', static function () use (&$hitYear): array {
                    $hitYear = true;

                    return ['miss'];
                }, 60);
                self::assertFalse($hitYear);
                self::assertSame(['data' => ['year'], 'hit' => true], $valYear);
            }

            // 4. TrashManager oldest-first O(1) $bulkBatchTrashCache preserves exact FIFO eviction order across additions and removals
            $trashMgr = new TrashManager($reg, $normalizer, new EventDispatcher(), $guard);
            $vol86 = $reg->getVolumeForProfile($profile, 'local');
            $listPlanRef = new ReflectionMethod($trashMgr, 'listTrashForPlanning');
            $addRef = new ReflectionMethod($trashMgr, 'recordBatchTrashAddition');
            $remRef = new ReflectionMethod($trashMgr, 'recordBatchTrashRemoval');
            $planRef = new ReflectionMethod($trashMgr, 'planFifoTrashEvictions');

            $trashMgr->withBulkTrashBatch(static function () use ($trashMgr, $profile, $vol86, $listPlanRef, $addRef, $remRef, $planRef): void {
                // Prime empty cache
                self::assertSame([], $listPlanRef->invoke($trashMgr, $profile, $vol86));
                $e1 = new TrashEntry('20261201_000001_11111111', 'old1.bin', 'old1.bin', 'local', false, 40, 1700000001, null);
                $e2 = new TrashEntry('20261201_000002_22222222', 'old2.bin', 'old2.bin', 'local', false, 40, 1700000002, null);
                $e3 = new TrashEntry('20261201_000003_33333333', 'new3.bin', 'new3.bin', 'local', false, 40, 1700000003, null);
                $addRef->invoke($trashMgr, $profile, $vol86, $e1);
                $addRef->invoke($trashMgr, $profile, $vol86, $e2);
                $addRef->invoke($trashMgr, $profile, $vol86, $e3);

                // Total 120B + incoming 30B = 150B > 100B => must evict oldest two (e1, e2) in FIFO order
                /** @var list<TrashEntry> $ev1 */
                $ev1 = $planRef->invoke($trashMgr, $profile, 'local', 30);
                self::assertSame(['20261201_000001_11111111', '20261201_000002_22222222'], array_map(static fn (TrashEntry $e): string => $e->id, $ev1));

                // O(1) removal of e1 leaves e2 (40B) + e3 (40B) = 80B; incoming 30B => evicts only e2
                $remRef->invoke($trashMgr, $profile, $vol86, '20261201_000001_11111111');
                /** @var list<TrashEntry> $ev2 */
                $ev2 = $planRef->invoke($trashMgr, $profile, 'local', 30);
                self::assertSame(['20261201_000002_22222222'], array_map(static fn (TrashEntry $e): string => $e->id, $ev2));
            });
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep88PeekManyDbalJsonDisjointRelocatePathPruningThumbnailSpecAndSvgMapRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep88_' . bin2hex(random_bytes(4));
        $localDir = $workDir . DIRECTORY_SEPARATOR . 'local';
        $metaDir = $workDir . DIRECTORY_SEPARATOR . 'meta';
        mkdir($localDir, 0775, true);
        mkdir($metaDir, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard($normalizer);
            $prov = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $localDir, 'cache_ttl' => 60]],
                profiles: [
                    'p88' => [
                        'volumes' => ['local'],
                        'cache' => ['enabled' => true],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $workDir . '/thumbs', 'width' => 200, 'height' => 150, 'driver' => 'gd'],
                    ],
                    'p88_lg' => [
                        'volumes' => ['local'],
                        'cache' => ['enabled' => true],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $workDir . '/thumbs', 'width' => 400, 'height' => 300, 'driver' => 'gd'],
                    ],
                ],
            );
            $profile = $prov->getProfile('p88');
            $profileLg = $prov->getProfile('p88_lg');

            // 1. DirectoryCacheManager::peekMany() matches putMany() across taggable & generation-keyed pools including numeric keys
            foreach ([new DirectoryCacheManager(new TagAwareAdapter(new ArrayAdapter())), new DirectoryCacheManager(new ArrayAdapter())] as $cm) {
                self::assertTrue($cm->putMany($profile, ['d1' => ['v1'], 'd2' => ['v2'], '0' => ['z'], '2026' => ['y']], 60));
                $hits = $cm->peekMany($profile, ['d1', 'missing', 'd2', '0', '2026']);
                self::assertSame(['d1' => ['v1'], 'd2' => ['v2'], '0' => ['z'], '2026' => ['y']], $hits);
                self::assertArrayNotHasKey('missing', $hits);
            }

            // 2. DBAL & JSON metadata storage: disjoint + overlapping/chained folder relocatePrefixes(), copyPrefix(), and deleteMany()
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbalStore = new DoctrineDbalMetadataStorage($conn, 'liveux_fm_meta_s88');
            $jsonStore = new JsonFileMetadataStorage($metaDir . '/meta.json');
            foreach ([$dbalStore, $jsonStore] as $store) {
                $store->save('vol::f1/a.txt', new FolderMetadata(title: 'from-f1'));
                $store->save('vol::f2/b.txt', new FolderMetadata(title: 'from-f2'));
                $store->save('vol::dst2/old.txt', new FolderMetadata(title: 'stale-dst2'));
                $store->save('vol::p/sub/x.txt', new FolderMetadata(title: 'from-psub'));
                $store->save('vol::p/y.txt', new FolderMetadata(title: 'from-p'));
                $store->save('vol::keep.txt', new FolderMetadata(title: 'keep'));

                $store->relocatePrefixes([
                    ['old' => 'vol::f1', 'new' => 'vol::dst1'],
                    ['old' => 'vol::f2', 'new' => 'vol::dst2'],
                    ['old' => 'vol::dst1', 'new' => 'vol::dst3'],
                    ['old' => 'vol::p/sub', 'new' => 'vol::q'],
                    ['old' => 'vol::p', 'new' => 'vol::r'],
                ]);

                self::assertTrue($store->get('vol::f1/a.txt')->isEmpty());
                self::assertTrue($store->get('vol::dst1/a.txt')->isEmpty());
                self::assertSame('from-f1', $store->get('vol::dst3/a.txt')->title);
                self::assertSame('from-f2', $store->get('vol::dst2/b.txt')->title);
                self::assertTrue($store->get('vol::dst2/old.txt')->isEmpty());
                self::assertSame('from-psub', $store->get('vol::q/x.txt')->title);
                self::assertSame('from-p', $store->get('vol::r/y.txt')->title);
                self::assertSame('keep', $store->get('vol::keep.txt')->title);

                // copyPrefix() empty bailout + populated copy clearing stale destination children
                $store->copyPrefix('vol::no_such_dir', 'vol::no_such_dst');
                $store->save('vol::cp_dst/old.txt', new FolderMetadata(title: 'old'));
                $store->copyPrefix('vol::dst2', 'vol::cp_dst');
                self::assertSame('from-f2', $store->get('vol::cp_dst/b.txt')->title);
                self::assertTrue($store->get('vol::cp_dst/old.txt')->isEmpty());

                // deleteMany() exact-only + prefix targets
                $store->deleteMany([], ['vol::keep.txt']);
                self::assertTrue($store->get('vol::keep.txt')->isEmpty());
                $store->deleteMany(['vol::cp_dst', 'vol::q'], []);
                self::assertTrue($store->get('vol::cp_dst/b.txt')->isEmpty());
                self::assertTrue($store->get('vol::q/x.txt')->isEmpty());
                self::assertSame('from-p', $store->get('vol::r/y.txt')->title);
            }

            // 3. O(N × depth) ancestor pruning in FileOperationsService & ApiController does not false-prune sibling prefixes ('ab/y.txt' vs 'a')
            $reg = new VolumeRegistry($prov, new FlysystemStorageFactory(new DynamicPathResolver()));
            $fileOps = new FileOperationsService(
                $reg,
                $normalizer,
                new FilenameNormalizer(),
                new TrashManager($reg, $normalizer, new EventDispatcher(), $guard),
                new NullMetadataStorage(),
                new EventDispatcher(),
                null,
                $guard,
            );
            $dedupRef = new ReflectionMethod($fileOps, 'deduplicateAndPruneBatchPaths');
            self::assertSame(
                ['a', 'b/x.txt', 'ab/y.txt'],
                $dedupRef->invoke($fileOps, ['a/b/c.txt', 'a', 'a/b', 'b/x.txt', 'ab/y.txt'], false),
            );
            $api = new ApiController(
                configProvider: $prov,
                volumeRegistry: $reg,
                directoryLister: new DirectoryLister($reg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), new NullMetadataStorage(), $guard),
                cacheManager: new DirectoryCacheManager(new ArrayAdapter()),
                pathNormalizer: $normalizer,
                fileSecurityGuard: $guard,
            );
            $pruneRef = new ReflectionMethod($api, 'pruneNestedPaths');
            self::assertSame(
                ['a', 'b/x.txt', 'ab/y.txt'],
                $pruneRef->invoke($api, ['a/b/c.txt', 'a', 'a/b', 'b/x.txt', 'ab/y.txt'], false),
            );

            // 4. ThumbnailManager WeakMap path spec cache & SvgSanitizer O(1) map parity
            $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver(), null, 's88-secret');
            $p1 = $thumbMgr->getCachedPath($profile, 'local::photo.jpg');
            $p1Again = $thumbMgr->getCachedPath($profile, 'local::photo.jpg');
            $pLg = $thumbMgr->getCachedPath($profileLg, 'local::photo.jpg');
            self::assertSame($p1, $p1Again);
            self::assertNotSame($p1, $pLg);
            $thumbMgr->reset();
            self::assertSame($p1, $thumbMgr->getCachedPath($profile, 'local::photo.jpg'));

            $svgSanitizer = new SvgSanitizer();
            $cleanSvg = $svgSanitizer->sanitize(
                '<svg xmlns="http://www.w3.org/2000/svg"><defs><path id="ok1" d="M0 0L5 5"/></defs><use href="#ok1"/><a href="#ok1"><rect width="5" height="5"/></a><script>alert(1)</script></svg>',
            );
            self::assertStringContainsString('href="#ok1"', $cleanSvg);
            self::assertStringNotContainsString('<script', $cleanSvg);
            self::assertStringNotContainsString('<a href="#ok1"', $cleanSvg);

            // 5. Sweep-89: ThumbnailCleanupListener & OptimizeImagesCommand volume caches respect dynamic {user_id} scope changes
            $activeUser89 = new InMemoryUser('alice', null, ['ROLE_USER']);
            $security89 = $this->createStub(Security::class);
            $security89->method('getUser')->willReturnCallback(static function () use (&$activeUser89): InMemoryUser {
                return $activeUser89;
            });
            $dynResolver89 = new DynamicPathResolver($security89);
            $dynProv89 = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['user_vol' => ['label' => 'User', 'driver' => 'LocalFileSystem', 'path' => $workDir . '/users/{user_id}']],
                profiles: ['dyn' => ['volumes' => ['user_vol'], 'thumbnail' => ['enabled' => true, 'cache_dir' => $workDir . '/thumbs']]],
            );
            $dynReg89 = new VolumeRegistry($dynProv89, new FlysystemStorageFactory($dynResolver89), $dynResolver89);
            $dynProfile89 = $dynProv89->getProfile('dyn');

            $cleanup89 = new ThumbnailCleanupListener($thumbMgr, $dynProv89, $dynReg89, $normalizer);
            $cleanupVolRef = new ReflectionMethod($cleanup89, 'resolveTargetProfileVolumes');
            /** @var list<VolumeConfig> $aliceVols */
            $aliceVols = $cleanupVolRef->invoke($cleanup89, $dynProfile89);
            self::assertStringEndsWith('/users/alice', str_replace('\\', '/', (string) $aliceVols[0]->path));

            $optCmd89 = new OptimizeImagesCommand(
                $dynReg89,
                new ImageOptimizer(),
                $thumbMgr,
                new DirectoryCacheManager(new ArrayAdapter()),
                new ProfileFileScanner($dynProv89, $dynReg89, $normalizer, $guard),
                null,
                $normalizer,
            );
            $optVolRef = new ReflectionMethod($optCmd89, 'resolveProfileVolumesSafely');
            /** @var list<VolumeConfig> $aliceOptVols */
            $aliceOptVols = $optVolRef->invoke($optCmd89, $dynProfile89);
            self::assertStringEndsWith('/users/alice', str_replace('\\', '/', (string) $aliceOptVols[0]->path));

            // Switch authenticated user without calling reset() -> same ProfileConfig instance must resolve bob's path
            $activeUser89 = new InMemoryUser('bob', null, ['ROLE_USER']);
            /** @var list<VolumeConfig> $bobVols */
            $bobVols = $cleanupVolRef->invoke($cleanup89, $dynProfile89);
            self::assertStringEndsWith('/users/bob', str_replace('\\', '/', (string) $bobVols[0]->path));
            /** @var list<VolumeConfig> $bobOptVols */
            $bobOptVols = $optVolRef->invoke($optCmd89, $dynProfile89);
            self::assertStringEndsWith('/users/bob', str_replace('\\', '/', (string) $bobOptVols[0]->path));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep90DownloadS3EtagUserIdNoStoreThumbnailIfModifiedSinceAndApiFastUrlBasesRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep90_' . bin2hex(random_bytes(4));
        $aliceDir = $workDir . DIRECTORY_SEPARATOR . 'users' . DIRECTORY_SEPARATOR . 'alice';
        $bobDir = $workDir . DIRECTORY_SEPARATOR . 'users' . DIRECTORY_SEPARATOR . 'bob';
        $dateDir = $workDir . DIRECTORY_SEPARATOR . 'dated' . DIRECTORY_SEPARATOR . date('Y') . DIRECTORY_SEPARATOR . date('m') . DIRECTORY_SEPARATOR . date('d');
        $thumbDir = $workDir . DIRECTORY_SEPARATOR . 'thumbs';
        mkdir($aliceDir, 0775, true);
        mkdir($bobDir, 0775, true);
        mkdir($dateDir, 0775, true);
        mkdir($thumbDir, 0775, true);

        file_put_contents($aliceDir . DIRECTORY_SEPARATOR . 'doc.txt', 'alice-secret');
        file_put_contents($bobDir . DIRECTORY_SEPARATOR . 'doc.txt', 'bob-secret');
        file_put_contents($dateDir . DIRECTORY_SEPARATOR . 'daily.txt', 'today-bytes');
        file_put_contents($aliceDir . DIRECTORY_SEPARATOR . 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>');
        file_put_contents($bobDir . DIRECTORY_SEPARATOR . 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"><circle r="5"/></svg>');
        @touch($aliceDir . DIRECTORY_SEPARATOR . 'doc.txt', 1700002000);
        @touch($bobDir . DIRECTORY_SEPARATOR . 'doc.txt', 1700001000);
        @touch($aliceDir . DIRECTORY_SEPARATOR . 'icon.svg', 1700002000);
        @touch($bobDir . DIRECTORY_SEPARATOR . 'icon.svg', 1700001000);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard($normalizer);
            $activeUser = new InMemoryUser('alice', null, ['ROLE_USER']);
            $security = $this->createStub(Security::class);
            $security->method('getUser')->willReturnCallback(static function () use (&$activeUser): InMemoryUser {
                return $activeUser;
            });
            $dynResolver = new DynamicPathResolver($security);
            $prov = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'user_vol' => ['label' => 'User', 'driver' => 'LocalFileSystem', 'path' => $workDir . '/users/{user_id}', 'private' => false],
                    'date_vol' => ['label' => 'Dated', 'driver' => 'LocalFileSystem', 'path' => $workDir . '/dated/{Y}/{m}/{d}', 'private' => false],
                ],
                profiles: [
                    'p90' => [
                        'volumes' => ['user_vol', 'date_vol'],
                        'security' => ['voter_enabled' => false],
                        'permissions' => ['view' => true, 'download' => true],
                        'thumbnail' => ['enabled' => true, 'cache_dir' => $thumbDir, 'driver' => 'gd'],
                    ],
                ],
            );
            $storageFactory = new FlysystemStorageFactory($dynResolver);
            $reg = new VolumeRegistry($prov, $storageFactory, $dynResolver);

            // 1a. DownloadController: {user_id} volume with private=false + inline=1 must be no-store without ETag/Last-Modified and never return cross-tenant 304
            $dl = new DownloadController(
                configProvider: $prov,
                volumeRegistry: $reg,
                pathNormalizer: $normalizer,
                fileSecurityGuard: $guard,
                security: $security,
                storageFactory: $storageFactory,
            );
            $aliceInlineReq = Request::create('/download', 'GET', ['profile' => 'p90', 'volume' => 'user_vol', 'path' => 'doc.txt', 'inline' => '1']);
            $aliceInlineResp = $dl($aliceInlineReq);
            self::assertSame(200, $aliceInlineResp->getStatusCode());
            self::assertStringContainsString('no-store', (string) $aliceInlineResp->headers->get('Cache-Control'));
            self::assertNull($aliceInlineResp->getEtag());
            self::assertFalse($aliceInlineResp->headers->has('Last-Modified'));

            $activeUser = new InMemoryUser('bob', null, ['ROLE_USER']);
            $bobImsReq = Request::create('/download', 'GET', ['profile' => 'p90', 'volume' => 'user_vol', 'path' => 'doc.txt', 'inline' => '1']);
            $bobImsReq->headers->set('If-Modified-Since', gmdate('D, d M Y H:i:s', 1700002000) . ' GMT');
            $bobImsResp = $dl($bobImsReq);
            self::assertSame(200, $bobImsResp->getStatusCode(), 'User B on {user_id} volume must never receive cross-tenant 304 via If-Modified-Since');
            self::assertFalse($bobImsResp->headers->has('Last-Modified'));

            // 1b. DownloadController: {Y}/{m}/{d} volume inline emits canonical ETag (If-None-Match 304 works) but omits Last-Modified (If-Modified-Since returns 200)
            $dateReq1 = Request::create('/download', 'GET', ['profile' => 'p90', 'volume' => 'date_vol', 'path' => 'daily.txt', 'inline' => '1']);
            $dateResp1 = $dl($dateReq1);
            self::assertSame(200, $dateResp1->getStatusCode());
            self::assertNotNull($dateResp1->getEtag());
            self::assertFalse($dateResp1->headers->has('Last-Modified'));

            $dateImsReq = Request::create('/download', 'GET', ['profile' => 'p90', 'volume' => 'date_vol', 'path' => 'daily.txt', 'inline' => '1']);
            $dateImsReq->headers->set('If-Modified-Since', gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT');
            self::assertSame(200, $dl($dateImsReq)->getStatusCode());

            $dateInmReq = Request::create('/download', 'GET', ['profile' => 'p90', 'volume' => 'date_vol', 'path' => 'daily.txt', 'inline' => '1']);
            $dateInmReq->headers->set('If-None-Match', (string) $dateResp1->getEtag());
            self::assertSame(304, $dl($dateInmReq)->getStatusCode());

            // 1c. DownloadController: S3 same-second same-size overwrite with new S3 ETag produces new HTTP ETag (no stale 304 / no corrupted If-Range 206)
            if (class_exists(S3Client::class)) {
                $s3Prov = new YamlConfigProvider(
                    defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                    volumes: ['s3v' => ['label' => 'S3', 'driver' => 'AwsS3', 'private' => false, 'driver_options' => ['bucket' => 'b90', 'prefix' => 'p']]],
                    profiles: ['s3p' => ['volumes' => ['s3v'], 'security' => ['voter_enabled' => false], 'permissions' => ['view' => true, 'download' => true]]],
                );
                $s3Vol = $s3Prov->getVolume('s3v');
                $s3Fs = $this->createStub(FilesystemOperator::class);
                $s3Fs->method('readStream')->willReturnCallback(static function () {
                    $h = fopen('php://temp', 'r+b');
                    self::assertIsResource($h);
                    fwrite($h, '0123456789ab');
                    rewind($h);

                    return $h;
                });
                $mockHandler = new MockHandler([
                    new Result(['ContentLength' => 12, 'ContentType' => 'text/plain', 'LastModified' => new DateTimeImmutable('@1700000000'), 'ETag' => '"etag-v1"']),
                    new Result(['ContentLength' => 12, 'ContentType' => 'text/plain', 'LastModified' => new DateTimeImmutable('@1700000000'), 'ETag' => '"etag-v2"']),
                    new Result(['ContentLength' => 12, 'ContentType' => 'text/plain', 'LastModified' => new DateTimeImmutable('@1700000000'), 'ETag' => '"etag-v2"']),
                ]);
                $s3Client = new S3Client([
                    'version' => 'latest',
                    'region' => 'us-east-1',
                    'credentials' => ['key' => 'test', 'secret' => 'test'],
                    'handler' => $mockHandler,
                ]);
                $s3Factory = new FlysystemStorageFactory(new DynamicPathResolver());
                $buildCacheKeyRef = new ReflectionMethod(FlysystemStorageFactory::class, 'buildCacheKey');
                /** @var string $s3CacheKey */
                $s3CacheKey = $buildCacheKeyRef->invoke($s3Factory, $s3Vol);
                (new ReflectionProperty(FlysystemStorageFactory::class, 'instances'))->setValue($s3Factory, [$s3CacheKey => $s3Fs]);
                (new ReflectionProperty(FlysystemStorageFactory::class, 's3PresignContexts'))->setValue($s3Factory, [
                    $s3CacheKey => ['client' => $s3Client, 'bucket' => 'b90', 'prefix' => 'p', 'acl' => null],
                ]);
                $s3Reg = new VolumeRegistry($s3Prov, $s3Factory);
                $s3Dl = new DownloadController(
                    configProvider: $s3Prov,
                    volumeRegistry: $s3Reg,
                    pathNormalizer: $normalizer,
                    fileSecurityGuard: $guard,
                    storageFactory: $s3Factory,
                );
                $s3Resp1 = $s3Dl(Request::create('/download', 'GET', ['profile' => 's3p', 'volume' => 's3v', 'path' => 'same.txt']));
                $etagV1 = (string) $s3Resp1->getEtag();
                self::assertNotSame('', $etagV1);

                $s3InmReq = Request::create('/download', 'GET', ['profile' => 's3p', 'volume' => 's3v', 'path' => 'same.txt']);
                $s3InmReq->headers->set('If-None-Match', $etagV1);
                $s3InmResp = $s3Dl($s3InmReq);
                self::assertSame(200, $s3InmResp->getStatusCode(), 'Same-second S3 overwrite with different S3 ETag must not return stale 304');
                self::assertNotSame($etagV1, (string) $s3InmResp->getEtag());

                $s3IfRangeReq = Request::create('/download', 'GET', ['profile' => 's3p', 'volume' => 's3v', 'path' => 'same.txt']);
                $s3IfRangeReq->headers->set('Range', 'bytes=0-3');
                $s3IfRangeReq->headers->set('If-Range', $etagV1);
                self::assertSame(200, $s3Dl($s3IfRangeReq)->getStatusCode(), 'Stale S3 ETag in If-Range after same-second overwrite must return 200 full content');
            }

            // 2. ThumbnailController: {user_id} volume omits Last-Modified so If-Modified-Since cannot cause cross-tenant 304, while ETag If-None-Match 304 still works
            $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver(), null, 's90-secret');
            $thumbCtrl = new ThumbnailController(
                configProvider: $prov,
                volumeRegistry: $reg,
                pathNormalizer: $normalizer,
                thumbnailManager: $thumbMgr,
                fileSecurityGuard: $guard,
                svgSanitizer: new SvgSanitizer(),
                storageFactory: $storageFactory,
            );
            $activeUser = new InMemoryUser('alice', null, ['ROLE_USER']);
            $aliceSvgResp = $thumbCtrl(Request::create('/thumb', 'GET', ['profile' => 'p90', 'volume' => 'user_vol', 'path' => 'icon.svg']));
            self::assertSame(200, $aliceSvgResp->getStatusCode());
            self::assertFalse($aliceSvgResp->headers->has('Last-Modified'), 'Private/{user_id} thumbnail response must not emit Last-Modified');
            self::assertNotNull($aliceSvgResp->getEtag());

            $activeUser = new InMemoryUser('bob', null, ['ROLE_USER']);
            $bobSvgImsReq = Request::create('/thumb', 'GET', ['profile' => 'p90', 'volume' => 'user_vol', 'path' => 'icon.svg']);
            $bobSvgImsReq->headers->set('If-Modified-Since', gmdate('D, d M Y H:i:s', 1700002500) . ' GMT');
            $bobSvgResp = $thumbCtrl($bobSvgImsReq);
            self::assertSame(200, $bobSvgResp->getStatusCode(), 'User B thumbnail must never receive cross-tenant 304 via If-Modified-Since');
            self::assertFalse($bobSvgResp->headers->has('Last-Modified'));

            $bobSvgInmReq = Request::create('/thumb', 'GET', ['profile' => 'p90', 'volume' => 'user_vol', 'path' => 'icon.svg']);
            $bobSvgInmReq->headers->set('If-None-Match', (string) $bobSvgResp->getEtag());
            self::assertSame(304, $thumbCtrl($bobSvgInmReq)->getStatusCode(), 'User B own ETag must still revalidate with 304 Not Modified');

            // 3. ApiController::resolveFastItemUrlBases() differentiates parameterized RequestContext (_locale) on same service instance
            $reqCtx = new RequestContext('');
            $reqCtx->setParameter('_locale', 'en');
            $paramUrlGen = $this->createStub(UrlGeneratorInterface::class);
            $paramUrlGen->method('getContext')->willReturn($reqCtx);
            $paramUrlGen->method('generate')->willReturnCallback(static function (string $route, array $params = []) use ($reqCtx): string {
                $loc = (string) ($reqCtx->getParameter('_locale') ?? 'en');
                $path = $route === 'liveux_file_manager_thumb' ? "/{$loc}/_fm/thumb" : "/{$loc}/_fm/download";

                return $params === [] ? $path : $path . '?' . http_build_query($params);
            });
            $api90 = new ApiController(
                configProvider: $prov,
                volumeRegistry: $reg,
                directoryLister: new DirectoryLister($reg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), new NullMetadataStorage(), $guard),
                cacheManager: new DirectoryCacheManager(new ArrayAdapter()),
                pathNormalizer: $normalizer,
                urlGenerator: $paramUrlGen,
                fileSecurityGuard: $guard,
            );
            $basesRef = new ReflectionMethod($api90, 'resolveFastItemUrlBases');
            self::assertSame(['download' => '/en/_fm/download', 'thumb' => '/en/_fm/thumb'], $basesRef->invoke($api90));
            $reqCtx->setParameter('_locale', 'tr');
            self::assertSame(['download' => '/tr/_fm/download', 'thumb' => '/tr/_fm/thumb'], $basesRef->invoke($api90));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep91ThumbnailTempFallbackLastModifiedAndDualPortUrlContextCacheRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep91_' . bin2hex(random_bytes(4));
        mkdir($workDir, 0775, true);
        // Valid 1x1 PNG bytes
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK5cAAAAASUVORK5CYII=', true);
        self::assertIsString($pngBytes);
        $tempPng = $workDir . DIRECTORY_SEPARATOR . 'streamed_tmp.png';
        $localPng = $workDir . DIRECTORY_SEPARATOR . 'local.png';
        file_put_contents($tempPng, $pngBytes);
        file_put_contents($localPng, $pngBytes);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard($normalizer);
            $prov = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: ['pub' => ['label' => 'Public', 'driver' => 'LocalFileSystem', 'path' => $workDir, 'private' => false]],
                profiles: ['p91' => ['volumes' => ['pub'], 'security' => ['voter_enabled' => false], 'permissions' => ['view' => true, 'download' => true]]],
            );
            $profile = $prov->getProfile('p91');
            $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
            $reg = new VolumeRegistry($prov, $storageFactory);
            $thumbCtrl = new ThumbnailController(
                configProvider: $prov,
                volumeRegistry: $reg,
                pathNormalizer: $normalizer,
                thumbnailManager: new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver(), null, 's91-secret'),
                fileSecurityGuard: $guard,
                svgSanitizer: new SvgSanitizer(),
                storageFactory: $storageFactory,
            );
            $fallbackRef = new ReflectionMethod($thumbCtrl, 'serveValidatedOriginalFileFallback');

            // 1. Remote/streamed temp file ($deleteAfterSend=true) must NOT emit Last-Modified even when $emitLastModified=true
            $req = Request::create('/thumb', 'GET', ['profile' => 'p91', 'volume' => 'pub', 'path' => 'streamed_tmp.png']);
            /** @var Response $tempResp */
            $tempResp = $fallbackRef->invoke($thumbCtrl, $req, $profile, 'pub', 'streamed_tmp.png', $tempPng, 'en', false, 0, true, true, true);
            self::assertSame(200, $tempResp->getStatusCode());
            self::assertFalse($tempResp->headers->has('Last-Modified'), 'Streamed remote temp fallback must not emit synthetic temp-file Last-Modified');
            self::assertNotNull($tempResp->getEtag());

            // Local persistent file ($deleteAfterSend=false) with $emitLastModified=true continues to emit Last-Modified
            /** @var Response $localResp */
            $localResp = $fallbackRef->invoke($thumbCtrl, $req, $profile, 'pub', 'local.png', $localPng, 'en', false, 0, false, true, true);
            self::assertSame(200, $localResp->getStatusCode());
            self::assertTrue($localResp->headers->has('Last-Modified'));

            // 2. ApiController & BrowserComponent URL context cache keys differentiate httpsPort under http scheme and bypass cache on unencodable params
            $ctx = new RequestContext('', 'GET', 'example.com', 'http', 80, 8443);
            $urlGen = $this->createStub(UrlGeneratorInterface::class);
            $urlGen->method('getContext')->willReturn($ctx);
            $urlGen->method('generate')->willReturnCallback(static function (string $route, array $params = []) use ($ctx): string {
                $prefix = 'https://example.com:' . $ctx->getHttpsPort();
                $suffix = match ($route) {
                    'liveux_file_manager_thumb' => '/_fm/thumb',
                    'liveux_file_manager_api_list' => '/_fm/api/list',
                    default => '/_fm/download',
                };
                $tag = $ctx->getParameter('raw') === null ? '' : '/raw';

                return $params === [] ? $prefix . $tag . $suffix : $prefix . $tag . $suffix . '?' . http_build_query($params);
            });

            $api91 = new ApiController(
                configProvider: $prov,
                volumeRegistry: $reg,
                directoryLister: new DirectoryLister($reg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), new NullMetadataStorage(), $guard),
                cacheManager: new DirectoryCacheManager(new ArrayAdapter()),
                pathNormalizer: $normalizer,
                urlGenerator: $urlGen,
                fileSecurityGuard: $guard,
            );
            $apiBasesRef = new ReflectionMethod($api91, 'resolveFastItemUrlBases');
            self::assertSame(
                ['download' => 'https://example.com:8443/_fm/download', 'thumb' => 'https://example.com:8443/_fm/thumb'],
                $apiBasesRef->invoke($api91),
            );
            $ctx->setHttpsPort(9443);
            self::assertSame(
                ['download' => 'https://example.com:9443/_fm/download', 'thumb' => 'https://example.com:9443/_fm/thumb'],
                $apiBasesRef->invoke($api91),
                'ApiController must not serve stale :8443 base when httpsPort changes under http scheme',
            );
            // Invalid UTF-8 param causes json_encode() === false -> must bypass cache instead of colliding with empty params
            $ctx->setParameter('raw', "\xB1\x31");
            self::assertSame(
                ['download' => 'https://example.com:9443/raw/_fm/download', 'thumb' => 'https://example.com:9443/raw/_fm/thumb'],
                $apiBasesRef->invoke($api91),
            );

            // BrowserComponent parity: resolveBundleRouteUrl() and probeStaticQueryRouteBase()
            $ctx->setParameters([]);
            $ctx->setHttpsPort(8443);
            $browser = (new ReflectionClass(BrowserComponent::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty(BrowserComponent::class, 'urlGenerator'))->setValue($browser, $urlGen);
            $resolveRouteRef = new ReflectionMethod($browser, 'resolveBundleRouteUrl');
            $probeBaseRef = new ReflectionMethod($browser, 'probeStaticQueryRouteBase');
            self::assertSame('https://example.com:8443/_fm/api/list', $resolveRouteRef->invoke($browser, 'liveux_file_manager_api_list'));
            self::assertSame('https://example.com:8443/_fm/thumb', $probeBaseRef->invoke($browser, 'liveux_file_manager_thumb'));
            $ctx->setHttpsPort(9443);
            self::assertSame('https://example.com:9443/_fm/api/list', $resolveRouteRef->invoke($browser, 'liveux_file_manager_api_list'));
            self::assertSame('https://example.com:9443/_fm/thumb', $probeBaseRef->invoke($browser, 'liveux_file_manager_thumb'));
            $ctx->setParameter('raw', "\xB1\x31");
            self::assertSame('https://example.com:9443/raw/_fm/api/list', $resolveRouteRef->invoke($browser, 'liveux_file_manager_api_list'));
            self::assertSame('https://example.com:9443/raw/_fm/thumb', $probeBaseRef->invoke($browser, 'liveux_file_manager_thumb'));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep94PresignedPolicyBypassImageEditorCloudOverwriteLockUploadChunkStateAndReplayNonceRegressions(): void
    {
        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'sweep94_' . bin2hex(random_bytes(4));
        $cloudBackingDir = $workDir . DIRECTORY_SEPARATOR . 'cloud';
        mkdir($cloudBackingDir, 0775, true);

        $normalizer = new PathNormalizer();
        $guard = new FileSecurityGuard($normalizer);
        $dispatcher = new EventDispatcher();
        $gdImg = imagecreatetruecolor(2, 2);
        self::assertNotFalse($gdImg);
        ob_start();
        imagepng($gdImg);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($gdImg);

        try {
            $cloudFs = new Filesystem(new LocalFilesystemAdapter($cloudBackingDir));
            $mockFactory = new class($cloudFs) implements StorageFactoryInterface {
                public function __construct(private readonly Filesystem $fs)
                {
                }

                public function create(VolumeConfig $volume): FilesystemOperator
                {
                    return $this->fs;
                }
            };
            $prov = new YamlConfigProvider(
                defaults: ['base_path' => $workDir, 'metadata' => ['driver' => 'null']],
                volumes: [
                    'r2' => [
                        'label' => 'R2',
                        'driver' => 'AwsS3',
                        'driver_options' => ['bucket' => 'b94', 'region' => 'auto', 'prefix' => 'p94'],
                    ],
                ],
                profiles: [
                    'img_opt' => [
                        'volumes' => ['r2'],
                        'upload_max_size' => '20M',
                        'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                        'image_optimization' => ['enabled' => true, 'strip_exif' => true],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                    'img_const' => [
                        'volumes' => ['r2'],
                        'upload_max_size' => '20M',
                        'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                        'image_constraints' => ['max_width' => 1920],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                    'dedup_reject' => [
                        'volumes' => ['r2'],
                        'upload_max_size' => '20M',
                        'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                        'duplicate_detection' => ['enabled' => true, 'policy' => 'reject'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                    'img_only_opt' => [
                        'volumes' => ['r2'],
                        'upload_max_size' => '20M',
                        'upload_allow' => ['image/*'],
                        'direct_upload' => ['enabled' => true, 'min_size' => '0'],
                        'image_optimization' => ['enabled' => true],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                    'cloud_edit' => [
                        'volumes' => ['r2'],
                        'upload_max_size' => '20M',
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                ],
            );
            $reg = new VolumeRegistry($prov, $mockFactory);
            $presigner = static fn (VolumeConfig $vol, string $path, int $size, string $mime): array => [
                'url' => 'https://r2.example.test/b94/' . $path . '?sig=ok',
                'headers' => ['Content-Type' => $mime],
            ];
            $presigned = new PresignedUploadService(
                volumeRegistry: $reg,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                securityGuard: $guard,
                signingSecret: 'sweep94-secret-key',
                presigner: $presigner,
                replayCache: null,
            );

            // 1a. image_optimization.enabled=true rejects raster images on direct S3 upload but still allows non-image files (video/mp4)
            $imgOptProfile = $prov->getProfile('img_opt');
            try {
                $presigned->initiate($imgOptProfile, '', 'camera.jpg', 2048, 'image/jpeg', 'r2');
                self::fail('Direct S3 upload must reject raster image when image_optimization.enabled is true');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.direct_upload_unsupported', $e->getTranslationKey());
            }
            $videoInit = $presigned->initiate($imgOptProfile, '', 'clip.mp4', 4096, 'video/mp4', 'r2');
            self::assertSame('single', $videoInit['mode']);
            $presigned->abort($imgOptProfile, $videoInit['completionToken'], 'r2');

            // 1b. Sniffed raster content on complete() under image_optimization.enabled=true is rejected
            $validateSniffedRef = new ReflectionMethod($presigned, 'validateSniffedContentPolicy');
            try {
                $validateSniffedRef->invoke($presigned, $imgOptProfile, 'camera.png', 'image/png');
                self::fail('validateSniffedContentPolicy must reject sniffed raster image when image_optimization is enabled');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.direct_upload_unsupported', $e->getTranslationKey());
            }

            // 1c. image_constraints rejects raster direct S3 upload; duplicate_detection (reject) rejects ALL direct S3 uploads
            try {
                $presigned->initiate($prov->getProfile('img_const'), '', 'hero.png', 2048, 'image/png', 'r2');
                self::fail('Direct S3 upload must reject raster image when image_constraints are active');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.direct_upload_unsupported', $e->getTranslationKey());
            }
            try {
                $presigned->initiate($prov->getProfile('dedup_reject'), '', 'clip.mp4', 4096, 'video/mp4', 'r2');
                self::fail('Direct S3 upload must reject uploads when strict duplicate_detection (reject) is active');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.direct_upload_unsupported', $e->getTranslationKey());
            }

            // 1d. BrowserComponent::getDirectUploadConfig() sets serverSideImages=true for image_optimization and disables direct upload for strict duplicate_detection or image-only upload_allow
            $makeBrowserFor = static function (string $profileName) use ($prov, $reg): BrowserComponent {
                $b = (new ReflectionClass(BrowserComponent::class))->newInstanceWithoutConstructor();
                (new ReflectionProperty(BrowserComponent::class, 'configProvider'))->setValue($b, $prov);
                (new ReflectionProperty(BrowserComponent::class, 'volumeRegistry'))->setValue($b, $reg);
                (new ReflectionProperty(BrowserComponent::class, 'authorizer'))->setValue($b, new FileManagerAuthorizer());
                $b->profile = $profileName;

                return $b;
            };
            $imgOptCfg = $makeBrowserFor('img_opt')->getDirectUploadConfig();
            self::assertTrue($imgOptCfg['enabled']);
            self::assertTrue($imgOptCfg['serverSideImages'] ?? false);
            self::assertFalse($makeBrowserFor('dedup_reject')->getDirectUploadConfig()['enabled']);
            self::assertFalse($makeBrowserFor('img_only_opt')->getDirectUploadConfig()['enabled']);

            // 2. PresignedUploadService file-fallback replay claim verifies $claimNonce on release
            $jti = bin2hex(random_bytes(16));
            $claims = ['jti' => $jti, 'exp' => time() + 300];
            $claimRef = new ReflectionMethod($presigned, 'claimCompletionTokenId');
            $releaseRef = new ReflectionMethod($presigned, 'releaseCompletionTokenId');
            /** @var string $nonce1 */
            $nonce1 = $claimRef->invoke($presigned, $claims);
            // Wrong nonce must NOT release active claim
            $releaseRef->invoke($presigned, $claims, '0000000000000000');
            $replayBlocked = false;
            try {
                $claimRef->invoke($presigned, $claims);
            } catch (FileManagerException) {
                $replayBlocked = true;
            }
            self::assertTrue($replayBlocked, 'Mismatched claimNonce must not release active file-fallback replay claim');
            // Matching nonce releases cleanly so legitimate retry succeeds
            $releaseRef->invoke($presigned, $claims, $nonce1);
            /** @var string $nonce2 */
            $nonce2 = $claimRef->invoke($presigned, $claims);
            self::assertNotSame('', $nonce2);
            $releaseRef->invoke($presigned, $claims, $nonce2);

            // 3. ImageEditorController cloud overwrite acquires quota/collision lock (even with storage_quota=null) and honors CloudPathReservationStore directory leases
            $cloudFs->write('banner.png', $pngBytes);
            $uploadTmp = $workDir . DIRECTORY_SEPARATOR . 'edited.png';
            file_put_contents($uploadTmp, $pngBytes);
            $quotaChecker = new StorageQuotaChecker($reg, $normalizer, new DirectoryCacheManager(new ArrayAdapter()), $guard);
            $heldSharedProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldSharedVolumeLocks');
            $heldLocksProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldLocks');
            $cloudEditProfile = $prov->getProfile('cloud_edit');
            $r2Vol = $prov->getVolume('r2');
            $canonRootKey = $normalizer->buildCanonicalKey($r2Vol, '', $cloudEditProfile->basePath);

            // Active directory lease on 'banner.png' must block cloud overwrite
            $leaseId = CloudPathReservationStore::acquireDirectoryLease($canonRootKey, 'banner.png', 120);
            try {
                $imgEditor = new ImageEditorController(
                    configProvider: $prov,
                    volumeRegistry: $reg,
                    pathNormalizer: $normalizer,
                    thumbnailManager: new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver(), null, 's94-thumb'),
                    csrfValidator: new CsrfRequestValidator(null),
                    eventDispatcher: $dispatcher,
                    fileSecurityGuard: $guard,
                    quotaChecker: $quotaChecker,
                );
                $reqBlocked = Request::create('/image-edit', 'POST', [
                    'profile' => 'cloud_edit',
                    'volume' => 'r2',
                    'path' => 'banner.png',
                    'saveMode' => 'overwrite',
                ], [], [
                    'file' => new UploadedFile($uploadTmp, 'banner.png', 'image/png', null, true),
                ]);
                $respBlocked = $imgEditor($reqBlocked);
                self::assertSame(422, $respBlocked->getStatusCode(), 'Cloud overwrite must reject path with active CloudPathReservationStore directory lease');
            } finally {
                if ($leaseId !== null) {
                    CloudPathReservationStore::releaseDirectoryLease($canonRootKey, 'banner.png', $leaseId);
                }
            }

            // Without directory lease, cloud overwrite succeeds and releases temporary file reservation in finally
            file_put_contents($uploadTmp, $pngBytes);
            $lockObservedOnWrite = false;
            $dispatcher->addListener(FileUploadedEvent::class, static function () use (&$lockObservedOnWrite, $heldLocksProp, $heldSharedProp): void {
                // Event fires after withQuotaLock releases all locks
                $lockObservedOnWrite = ($heldLocksProp->getValue() === [] && $heldSharedProp->getValue() === []);
            });
            $reqOk = Request::create('/image-edit', 'POST', [
                'profile' => 'cloud_edit',
                'volume' => 'r2',
                'path' => 'banner.png',
                'saveMode' => 'overwrite',
            ], [], [
                'file' => new UploadedFile($uploadTmp, 'banner.png', 'image/png', null, true),
            ]);
            $respOk = $imgEditor($reqOk);
            self::assertSame(200, $respOk->getStatusCode());
            self::assertTrue($lockObservedOnWrite);
            self::assertFalse(CloudPathReservationStore::isFileReserved($canonRootKey, 'banner.png'), 'Cloud overwrite must release its file reservation in finally');

            // 4. UploadManager::writeChunkState writes exact byte length atomically without leaving .tmp remnants
            $uploadMgr = new UploadManager(
                volumeRegistry: $reg,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
            );
            $chunkDir = $workDir . DIRECTORY_SEPARATOR . 'chunks';
            mkdir($chunkDir, 0775, true);
            $writeStateRef = new ReflectionMethod($uploadMgr, 'writeChunkState');
            $writeStateRef->invoke($uploadMgr, $chunkDir, ['parts' => [0 => 512], 'totalBytes' => 512, 'overwriteTargetSize' => null, 'clientName' => 'test.bin']);
            $chunkEntries = array_values(array_diff(scandir($chunkDir) ?: [], ['.', '..']));
            self::assertSame(['.state.json'], $chunkEntries);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testSweep96CrossCuttingUnicodeDatedCacheEnrichmentIconJsonQuotaDrainAndSiblingMetadata(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_s96_' . bin2hex(random_bytes(5));
        $yearDir = $workDir . DIRECTORY_SEPARATOR . date('Y');
        $localCaseDir = $workDir . DIRECTORY_SEPARATOR . 'case_vol';
        $customIconsDir = $workDir . DIRECTORY_SEPARATOR . 'custom_icons';
        $metaDir = $workDir . DIRECTORY_SEPARATOR . 'meta';
        mkdir($yearDir, 0775, true);
        mkdir($localCaseDir, 0775, true);
        mkdir($customIconsDir . DIRECTORY_SEPARATOR . 'ui', 0775, true);
        mkdir($customIconsDir . DIRECTORY_SEPARATOR . 'badges', 0775, true);
        mkdir($metaDir, 0775, true);

        try {
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();

            // 1. Turkish İ/i simple case folding (1-to-1 codepoint fold without U+0307 combining dot)
            $foldedTurkish = PathNormalizer::foldCaseInsensitivePath('İLAN/ŞİRKET.TXT');
            self::assertSame('ilan/şirket.txt', $foldedTurkish);
            self::assertFalse(str_contains($foldedTurkish, "\u{0307}"), 'Simple case folding must not emit U+0307 combining dot');

            $gdImg = imagecreatetruecolor(4, 4);
            self::assertNotFalse($gdImg);
            ob_start();
            imagepng($gdImg);
            $pngBytes = (string) ob_get_clean();
            imagedestroy($gdImg);
            file_put_contents($yearDir . DIRECTORY_SEPARATOR . 'dated.png', $pngBytes);

            $sharedFlyFs = new Filesystem(new LocalFilesystemAdapter($localCaseDir));
            $flyLocator = new ServiceLocator([
                'shared.fly' => static fn (): FilesystemOperator => $sharedFlyFs,
            ]);
            $pathResolver = new DynamicPathResolver();
            $storageFactory = new FlysystemStorageFactory($pathResolver, $flyLocator);

            $prov = new YamlConfigProvider(
                defaults: [
                    'base_path' => $workDir,
                    'security' => ['voter_enabled' => false],
                    'permissions' => ['view' => true, 'download' => true],
                ],
                volumes: [
                    'case_local' => [
                        'label' => 'Case Local',
                        'driver' => 'LocalFileSystem',
                        'path' => $localCaseDir,
                    ],
                    'dated_public' => [
                        'label' => 'Dated Public',
                        'driver' => 'LocalFileSystem',
                        'path' => $workDir . '/{Y}',
                        'visibility' => 'public',
                    ],
                    'fly_a' => [
                        'label' => 'Fly A',
                        'driver' => 'FlysystemService',
                        'driver_options' => ['service' => 'shared.fly'],
                    ],
                    'fly_b' => [
                        'label' => 'Fly B',
                        'driver' => 'FlysystemService',
                        'driver_options' => ['service' => 'shared.fly'],
                    ],
                ],
                profiles: [
                    'case_prof' => [
                        'volumes' => ['case_local'],
                    ],
                    'dated_prof' => [
                        'volumes' => ['dated_public'],
                        'security' => ['voter_enabled' => false],
                        'permissions' => ['view' => true, 'download' => true],
                    ],
                    'custom_icons_prof' => [
                        'volumes' => ['case_local'],
                        'ui' => ['icon_set' => $customIconsDir],
                        'security' => ['allow_custom_icon_dir' => true],
                    ],
                    'uncached_quota' => [
                        'volumes' => ['case_local'],
                        'storage_quota' => '10M',
                        'cache' => ['enabled' => false],
                    ],
                    'cached_quota' => [
                        'volumes' => ['case_local'],
                        'storage_quota' => '10M',
                        'cache' => ['enabled' => true],
                    ],
                    'fly_prof_a' => [
                        'volumes' => ['fly_a'],
                        'image_optimization' => [
                            'enabled' => true,
                            'convert_to_webp' => true,
                        ],
                    ],
                    'fly_prof_b' => [
                        'volumes' => ['fly_b'],
                    ],
                ],
            );

            $reg = new VolumeRegistry($prov, $storageFactory);
            $caseFs = $reg->getFilesystem($prov->getProfile('case_prof'), 'case_local');
            $caseFs->write('İLAN.txt', 'turkish-ok');
            $caseFs->write('Şirket.txt', 'turkish-cedilla');
            if (\PHP_OS_FAMILY === 'Windows') {
                self::assertSame('turkish-ok', $caseFs->read('İlan.txt'));
                self::assertSame('turkish-cedilla', $caseFs->read('şirket.txt'));
                self::assertNotNull(PathNormalizer::resolveConfinedLocalFile($localCaseDir, 'şirket.txt'));
            } elseif (\PHP_OS_FAMILY === 'Darwin') {
                self::assertSame('turkish-ok', $caseFs->read('ilan.txt'));
                self::assertNotNull(PathNormalizer::resolveConfinedLocalFile($localCaseDir, 'ilan.txt'));
            }

            // 2. {Y}/{m}/{d} dynamic date-token volumes force no-cache, must-revalidate on DownloadController & ThumbnailController
            $downloadCtrl = new DownloadController(
                configProvider: $prov,
                volumeRegistry: $reg,
                pathNormalizer: $normalizer,
                fileSecurityGuard: $guard,
                storageFactory: $storageFactory,
            );
            $dlResp = $downloadCtrl(Request::create('/download', 'GET', [
                'profile' => 'dated_prof',
                'volume' => 'dated_public',
                'path' => 'dated.png',
                'inline' => '1',
            ]));
            self::assertSame(200, $dlResp->getStatusCode());
            $dlCc = (string) $dlResp->headers->get('Cache-Control');
            self::assertStringContainsString('no-cache', $dlCc);
            self::assertStringContainsString('must-revalidate', $dlCc);
            self::assertStringNotContainsString('max-age=3600', $dlCc);

            $thumbMgr = new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver(), null, 's96-secret');
            $thumbCtrl = new ThumbnailController(
                configProvider: $prov,
                volumeRegistry: $reg,
                pathNormalizer: $normalizer,
                thumbnailManager: $thumbMgr,
                fileSecurityGuard: $guard,
                storageFactory: $storageFactory,
            );
            $thResp = $thumbCtrl(Request::create('/thumb', 'GET', [
                'profile' => 'dated_prof',
                'volume' => 'dated_public',
                'path' => 'dated.png',
                'preset' => 'grid',
            ]));
            self::assertSame(200, $thResp->getStatusCode());
            $thCc = (string) $thResp->headers->get('Cache-Control');
            self::assertStringContainsString('no-cache', $thCc);
            self::assertStringContainsString('must-revalidate', $thCc);
            self::assertStringNotContainsString('immutable', $thCc);

            // 3. AssetEnrichmentService rejects streams exceeding MAX_SOURCE_BYTES (20 MiB + 1) even when fileSize() reported smaller
            $oversizedFs = $this->createStub(FilesystemOperator::class);
            $oversizedFs->method('fileExists')->willReturn(true);
            $oversizedFs->method('fileSize')->willReturn(1024);
            $oversizedFs->method('mimeType')->willReturn('image/png');
            $oversizedFs->method('readStream')->willReturnCallback(static function () {
                $stream = fopen('php://temp', 'w+b');
                \assert(\is_resource($stream));
                $chunk = str_repeat('A', 1_048_576);
                for ($i = 0; $i < 20; ++$i) {
                    fwrite($stream, $chunk);
                }
                fwrite($stream, 'X'); // 20 MiB + 1 byte
                rewind($stream);

                return $stream;
            });
            $oversizedProv = new YamlConfigProvider(
                defaults: [
                    'security' => ['voter_enabled' => false],
                    'permissions' => ['view' => true, 'ai_enrich' => true, 'edit_metadata' => true],
                ],
                volumes: [
                    'raced_cloud' => [
                        'label' => 'Raced Cloud',
                        'driver' => 'FlysystemService',
                        'driver_options' => ['service' => 'raced.fs'],
                    ],
                ],
                profiles: [
                    'ai_prof' => [
                        'volumes' => ['raced_cloud'],
                        'security' => ['voter_enabled' => false],
                        'permissions' => ['view' => true, 'ai_enrich' => true, 'edit_metadata' => true],
                        'ai' => ['enabled' => true, 'allow_private_volumes' => true],
                    ],
                ],
            );
            $oversizedReg = new VolumeRegistry(
                $oversizedProv,
                new FlysystemStorageFactory($pathResolver, new ServiceLocator([
                    'raced.fs' => static fn (): FilesystemOperator => $oversizedFs,
                ])),
            );
            $enricherCalled = false;
            $spyEnricher = new class($enricherCalled) implements AssetEnricherInterface {
                public function __construct(private bool &$called)
                {
                }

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
                    $this->called = true;

                    return new AssetEnrichmentResult('alt', 'title', 'caption', ['tag']);
                }
            };
            $cachePool = new TagAwareAdapter(new ArrayAdapter());
            $cacheMgr = new DirectoryCacheManager($cachePool);
            $metaStorage = new JsonFileMetadataStorage($metaDir . DIRECTORY_SEPARATOR . 'metadata.json');
            $aiSvc = new AssetEnrichmentService(
                volumeRegistry: $oversizedReg,
                pathNormalizer: $normalizer,
                metadataStorage: $metaStorage,
                cacheManager: $cacheMgr,
                enricher: $spyEnricher,
                fileSecurityGuard: $guard,
            );
            try {
                $aiSvc->suggestMetadata($oversizedProv->getProfile('ai_prof'), 'huge.png', 'raced_cloud');
                self::fail('AssetEnrichmentService must reject stream exceeding 20 MiB when file grew after fileSize()');
            } catch (FileManagerException $e) {
                self::assertSame('errors.ai_file_too_large', $e->getTranslationKey());
            }
            self::assertFalse($enricherCalled, 'Oversized stream must never reach AI enricher');

            // 4. BrowserComponent::getIconSetAttributeJson() preserves numeric SVG stems ("0.svg") as JSON objects {}
            $minSvg = '<svg viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/></svg>';
            file_put_contents($customIconsDir . DIRECTORY_SEPARATOR . '0.svg', $minSvg);
            file_put_contents($customIconsDir . DIRECTORY_SEPARATOR . 'ui' . DIRECTORY_SEPARATOR . '0.svg', $minSvg);
            file_put_contents($customIconsDir . DIRECTORY_SEPARATOR . 'badges' . DIRECTORY_SEPARATOR . '0.svg', $minSvg);
            $iconRegistry = new IconSetRegistry(
                dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'icons',
                new SvgSanitizer(),
            );
            $browser = (new ReflectionClass(BrowserComponent::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty(BrowserComponent::class, 'configProvider'))->setValue($browser, $prov);
            (new ReflectionProperty(BrowserComponent::class, 'volumeRegistry'))->setValue($browser, $reg);
            (new ReflectionProperty(BrowserComponent::class, 'iconSetRegistry'))->setValue($browser, $iconRegistry);
            (new ReflectionProperty(BrowserComponent::class, 'authorizer'))->setValue($browser, new FileManagerAuthorizer());
            $browser->profile = 'custom_icons_prof';
            $iconJson = json_encode($browser->getIconSetAttributeJson(), \JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('"icons":[', $iconJson);
            self::assertStringNotContainsString('"badges":[', $iconJson);
            $decodedIcons = json_decode($iconJson, false, 512, \JSON_THROW_ON_ERROR);
            self::assertIsObject($decodedIcons->icons);
            self::assertIsObject($decodedIcons->ui);
            self::assertIsObject($decodedIcons->badges);
            self::assertTrue(property_exists($decodedIcons->ui, '0'));
            self::assertTrue(property_exists($decodedIcons->badges, '0'));

            // 5. StorageQuotaChecker::markQuotaAdjusted($canonical, $profile) & CacheInvalidationListener stale-flag drain
            $quotaChecker = new StorageQuotaChecker($reg, $normalizer, $cacheMgr, $guard);
            $uncachedProf = $prov->getProfile('uncached_quota');
            $caseVol = $prov->getVolume('case_local');
            $canonCaseFile = $normalizer->buildCanonicalKey($caseVol, 'a.txt', $workDir);

            $quotaChecker->markQuotaAdjusted($canonCaseFile, $uncachedProf);
            self::assertFalse($quotaChecker->consumeAdjustedFlag($canonCaseFile), 'markQuotaAdjusted must ignore profiles with cache.enabled=false');

            $uncachedOnlyProv = new YamlConfigProvider(
                defaults: ['base_path' => $workDir],
                volumes: [
                    'case_local' => [
                        'label' => 'Case Local',
                        'driver' => 'LocalFileSystem',
                        'path' => $localCaseDir,
                    ],
                    'fly_dst' => [
                        'label' => 'Fly Dst',
                        'driver' => 'FlysystemService',
                        'driver_options' => ['service' => 'shared.fly'],
                    ],
                ],
                profiles: [
                    'uncached_quota' => [
                        'volumes' => ['case_local', 'fly_dst'],
                        'storage_quota' => '10M',
                        'cache' => ['enabled' => false],
                    ],
                ],
            );
            $quotaChecker->markQuotaAdjusted($canonCaseFile);
            $cacheListener = new CacheInvalidationListener(
                cacheManager: $cacheMgr,
                pathNormalizer: $normalizer,
                configProvider: $uncachedOnlyProv,
                volumeRegistry: $reg,
                quotaChecker: $quotaChecker,
            );
            $cacheListener->onMutate(new FileUploadedEvent($uncachedOnlyProv->getProfile('uncached_quota'), $caseVol, 'a.txt', $canonCaseFile, 10, 'text/plain'));
            self::assertFalse($quotaChecker->consumeAdjustedFlag($canonCaseFile), 'CacheInvalidationListener must drain adjusted flag even when all profiles on volume have cache disabled');

            $canonDstMove = 'flysystem://fly_dst::a.txt';
            $quotaChecker->markQuotaAdjusted($canonCaseFile);
            $quotaChecker->markQuotaAdjusted($canonDstMove);
            $cacheListener->onMove(new ItemMovedEvent(
                $uncachedOnlyProv->getProfile('uncached_quota'),
                $caseVol,
                'a.txt',
                $canonCaseFile,
                $uncachedOnlyProv->getVolume('fly_dst'),
                'a.txt',
                $canonDstMove,
                false,
                false,
            ));
            self::assertFalse($quotaChecker->consumeAdjustedFlag($canonCaseFile));
            self::assertFalse($quotaChecker->consumeAdjustedFlag($canonDstMove), 'Cross-volume ItemMovedEvent must drain targetCanonicalPath adjusted flag too');

            // 6. Sibling FlysystemService metadata relocation in MetadataSyncListener & OptimizeImagesCommand
            $flyVolA = $prov->getVolume('fly_a');
            $flyVolB = $prov->getVolume('fly_b');
            $keyBannerA = $normalizer->buildCanonicalKey($flyVolA, 'banner.png', $workDir);
            $keyBannerB = $normalizer->buildCanonicalKey($flyVolB, 'banner.png', $workDir);
            $keyHeroA = $normalizer->buildCanonicalKey($flyVolA, 'hero.png', $workDir);
            $keyHeroB = $normalizer->buildCanonicalKey($flyVolB, 'hero.png', $workDir);
            $keyPromoA = $normalizer->buildCanonicalKey($flyVolA, 'promo.png', $workDir);
            $keyPromoB = $normalizer->buildCanonicalKey($flyVolB, 'promo.png', $workDir);
            $keyPromoWebpA = $normalizer->buildCanonicalKey($flyVolA, 'promo.webp', $workDir);
            $keyPromoWebpB = $normalizer->buildCanonicalKey($flyVolB, 'promo.webp', $workDir);

            $sharedFlyFs->write('banner.png', $pngBytes);
            $sharedFlyFs->write('promo.png', $pngBytes);
            $metaStorage->save($keyBannerA, new FolderMetadata(alt: 'Banner A'));
            $metaStorage->save($keyBannerB, new FolderMetadata(alt: 'Banner B'));
            $metaStorage->save($keyPromoA, new FolderMetadata(alt: 'Promo A'));
            $metaStorage->save($keyPromoB, new FolderMetadata(alt: 'Promo B'));

            $metaListener = new MetadataSyncListener(
                metadataStorage: $metaStorage,
                enrichmentService: null,
                volumeRegistry: $reg,
                configProvider: $prov,
            );
            $metaListener->onItemRenamed(new ItemRenamedEvent(
                $prov->getProfile('fly_prof_a'),
                $flyVolA,
                'banner.png',
                $keyBannerA,
                'hero.png',
                $keyHeroA,
                false,
            ));
            self::assertTrue($metaStorage->get($keyBannerA)->isEmpty());
            self::assertTrue($metaStorage->get($keyBannerB)->isEmpty());
            self::assertSame('Banner A', $metaStorage->get($keyHeroA)->alt);
            self::assertSame('Banner B', $metaStorage->get($keyHeroB)->alt);

            if (\function_exists('imagewebp')) {
                $optCmd = new OptimizeImagesCommand(
                    volumeRegistry: $reg,
                    imageOptimizer: new ImageOptimizer(),
                    thumbnailManager: $thumbMgr,
                    cacheManager: $cacheMgr,
                    scanner: new ProfileFileScanner($prov, $reg, $normalizer, $guard),
                    metadataStorage: $metaStorage,
                    pathNormalizer: $normalizer,
                );
                $cmdIn = new ArrayInput([
                    'profile' => 'fly_prof_a',
                    '--volume' => 'fly_a',
                    '--allow-webp-rename' => true,
                ]);
                $cmdIn->setInteractive(false);
                $cmdOut = new BufferedOutput();
                $exitCode = $optCmd->run($cmdIn, $cmdOut);
                self::assertSame(Command::SUCCESS, $exitCode);
                if ($sharedFlyFs->fileExists('promo.webp')) {
                    self::assertSame('Promo A', $metaStorage->get($keyPromoWebpA)->alt);
                    self::assertSame('Promo B', $metaStorage->get($keyPromoWebpB)->alt);
                }
            }
        } finally {
            $this->removeDirectory($workDir);
        }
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
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
