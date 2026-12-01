<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use Doctrine\DBAL\DriverManager;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\AI\AssetEnricherInterface;
use LiveUX\FileManagerBundle\AI\AssetEnrichmentResult;
use LiveUX\FileManagerBundle\Bridge\Doctrine\DoctrineDbalMetadataStorage;
use LiveUX\FileManagerBundle\Command\CacheClearCommand;
use LiveUX\FileManagerBundle\Command\DoctorCommand;
use LiveUX\FileManagerBundle\Command\DuplicatesCommand;
use LiveUX\FileManagerBundle\Command\OptimizeImagesCommand;
use LiveUX\FileManagerBundle\Command\ThumbnailClearCommand;
use LiveUX\FileManagerBundle\Config\ChainConfigProvider;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\Controller\ShareController;
use LiveUX\FileManagerBundle\Controller\UploadController;
use LiveUX\FileManagerBundle\DependencyInjection\Compiler\DetectExternalVotersPass;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Event\FolderCreatedEvent;
use LiveUX\FileManagerBundle\Event\ItemClonedEvent;
use LiveUX\FileManagerBundle\Event\ItemMovedEvent;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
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
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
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
use Twig\Environment;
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
            $bodyPos = strpos($src, '$request->getContent()');
            self::assertIsInt($clPos, $file . ' must check Content-Length header');
            self::assertIsInt($bodyPos, $file . ' must read request body');
            self::assertLessThan($bodyPos, $clPos, $file . ' must check Content-Length BEFORE calling $request->getContent()');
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
        self::assertStringContainsString('if ($file->isFile() && !$file->isLink() && $this->isManagedCacheFile($file))', $src);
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
        self::assertStringContainsString('($filesystem ?? $getFilesystem())->mimeType($cleanPath)', $thumbSrc);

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
        self::assertArrayHasKey('photos/banner.jpg', $snap);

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
        if (class_exists(\Aws\S3\S3Client::class)) {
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
        self::assertStringContainsString('withQuotaLock($profile, $volume->name, $extractUnderLock, true, null)', $zipSrc);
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
