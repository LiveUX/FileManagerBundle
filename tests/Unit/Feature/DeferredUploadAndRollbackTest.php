<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Feature;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\PresignedUploadController;
use LiveUX\FileManagerBundle\Controller\UploadController;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetUsageGuardService;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\FileOperationsService;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Service\UploadRollbackService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use LiveUX\FileManagerBundle\Usage\AssetUsageCheckerInterface;
use LiveUX\FileManagerBundle\Usage\AssetUsageReference;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Runtime\EscaperRuntime;

final class DeferredUploadAndRollbackTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_deferred_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $item */
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($this->tempDir);
    }

    public function testDropzoneComponentAutoUploadPropEndpointsAndI18n(): void
    {
        $provider = $this->createProvider();
        $resolver = new DynamicPathResolver($this->createFakeSecurity($this->createFakeUser(42, 'uye42@firma.com'), ['ROLE_USER']));
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver), $resolver);
        $routesPhp = (string) file_get_contents(dirname(__DIR__, 3) . '/config/routes.php');

        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static function (string $name) use ($routesPhp): string {
            self::assertStringContainsString("'" . $name . "'", $routesPhp, sprintf('Route "%s" must exist in config/routes.php', $name));

            return '/_fm/' . $name;
        });

        $dz = new DropzoneComponent(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            csrfValidator: new CsrfRequestValidator(null),
            urlGenerator: $urlGen,
            messageTranslator: new MessageTranslator(null, 'en'),
            authorizer: new FileManagerAuthorizer(null),
        );
        $dz->profile = 'uye_dekont';

        self::assertTrue($dz->autoUpload, 'autoUpload must default to true for backwards compatibility');
        $endpoints = $dz->getEndpoints();
        self::assertSame('/_fm/liveux_file_manager_upload_rollback', $endpoints['rollbackUrl']);

        $i18nEn = $dz->getI18nMap();
        self::assertArrayHasKey('dropzone_widget.queued', $i18nEn);
        self::assertArrayHasKey('dropzone_widget.uploaded_pending_submit', $i18nEn);
        self::assertArrayHasKey('dropzone_widget.upload_partial_error', $i18nEn);
        self::assertArrayHasKey('dropzone_widget.uploading_before_submit', $i18nEn);

        $dz->autoUpload = false;
        $twig = new Environment(new FilesystemLoader([dirname(__DIR__, 3) . '/templates']));
        $escaper = $twig->getRuntime(EscaperRuntime::class);
        $escaper->addSafeClass(ComponentAttributes::class, ['html']);
        $html = $twig->render('components/Dropzone.html.twig', [
            'this' => $dz,
            'attributes' => new ComponentAttributes([], $escaper),
        ]);
        self::assertStringContainsString('data-liveux--file-manager-bundle--dropzone-auto-upload-value="false"', $html);
        self::assertStringContainsString('liveux_file_manager_upload_rollback', $html);
    }

    public function testRollbackTokenLifecycleSecurityAndUserIsolation(): void
    {
        $provider = $this->createProvider();
        $replayCache = new ArrayAdapter();
        $secret = 'test-rollback-signing-secret-0123456789';

        $user42 = $this->createFakeUser(42, 'uye42@firma.com');
        $user99 = $this->createFakeUser(99, 'uye99@firma.com');
        $resolver42 = new DynamicPathResolver($this->createFakeSecurity($user42, ['ROLE_USER']));
        $resolver99 = new DynamicPathResolver($this->createFakeSecurity($user99, ['ROLE_USER']));

        $registry42 = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver42), $resolver42);
        $registry99 = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver99), $resolver99);

        $dispatched = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(FileDeletedEvent::class, static function (FileDeletedEvent $event) use (&$dispatched): void {
            $dispatched[] = $event;
        });

        $service42 = new UploadRollbackService(
            configProvider: $provider,
            volumeRegistry: $registry42,
            pathNormalizer: new PathNormalizer(),
            eventDispatcher: $dispatcher,
            securityGuard: new FileSecurityGuard(),
            authorizer: new FileManagerAuthorizer(null),
            pathResolver: $resolver42,
            quotaChecker: new StorageQuotaChecker($registry42, new PathNormalizer(), new DirectoryCacheManager()),
            signingSecret: $secret,
            replayCache: $replayCache,
        );
        $service99 = new UploadRollbackService(
            configProvider: $provider,
            volumeRegistry: $registry99,
            pathNormalizer: new PathNormalizer(),
            eventDispatcher: $dispatcher,
            securityGuard: new FileSecurityGuard(),
            authorizer: new FileManagerAuthorizer(null),
            pathResolver: $resolver99,
            quotaChecker: new StorageQuotaChecker($registry99, new PathNormalizer(), new DirectoryCacheManager()),
            signingSecret: $secret,
            replayCache: $replayCache,
        );

        $profile = $provider->getProfile('uye_dekont');
        $vol42 = $registry42->getVolumeForProfile($profile);
        $fs42 = $registry42->getFilesystem($profile, $vol42->name);
        $fs42->write('dekont-1.pdf', '%PDF-1.4 receipt');
        self::assertTrue($fs42->fileExists('dekont-1.pdf'));

        $token = $service42->issueToken($profile, $vol42, 'dekont-1.pdf', 300);

        // 1. Different user (user 99) MUST be rejected with AccessDeniedException
        try {
            $service99->rollbackByToken($token, 'uye_dekont');
            self::fail('Another user must not be allowed to consume user 42 rollback token.');
        } catch (AccessDeniedException) {
            self::assertTrue($fs42->fileExists('dekont-1.pdf'));
        }

        // 2. Profile mismatch MUST be rejected
        try {
            $service42->rollbackByToken($token, 'other_profile');
            self::fail('Profile mismatch must throw AccessDeniedException.');
        } catch (AccessDeniedException) {
            self::assertTrue($fs42->fileExists('dekont-1.pdf'));
        }

        // 3. Tampered payload/path MUST be rejected
        $parts = explode('.', $token);
        $tamperedClaims = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        self::assertIsArray($tamperedClaims);
        $tamperedClaims['path'] = 'other.pdf';
        $tamperedPayload = rtrim(strtr(base64_encode((string) json_encode($tamperedClaims)), '+/', '-_'), '=');
        try {
            $service42->rollbackByToken($tamperedPayload . '.' . $parts[1], 'uye_dekont');
            self::fail('Tampered token must fail HMAC verification.');
        } catch (AccessDeniedException) {
            self::assertTrue($fs42->fileExists('dekont-1.pdf'));
        }

        // 4. Expired token MUST fail with errors.rollback_token_expired
        $expiredClaims = $tamperedClaims;
        $expiredClaims['path'] = 'dekont-1.pdf';
        $expiredClaims['exp'] = time() - 10;
        $expiredClaims['iat'] = $expiredClaims['exp'] - 60;
        $expiredPayload = rtrim(strtr(base64_encode((string) json_encode($expiredClaims)), '+/', '-_'), '=');
        $expiredSig = hash_hmac('sha256', $expiredPayload, 'liveux_fm_rollback::' . $secret);
        try {
            $service42->rollbackByToken($expiredPayload . '.' . $expiredSig, 'uye_dekont');
            self::fail('Expired rollback token must be rejected.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.rollback_token_expired', $e->getTranslationKey());
        }

        // 5. Valid owner rollback succeeds even though uye_dekont has permissions.delete = false (and bypasses trash!)
        $outcome = $service42->rollbackByToken($token, 'uye_dekont');
        self::assertTrue($outcome['deleted']);
        self::assertSame('dekont-1.pdf', $outcome['path']);
        self::assertFalse($fs42->fileExists('dekont-1.pdf'));
        self::assertCount(1, $dispatched);
        self::assertFalse($dispatched[0]->movedToTrash);

        // 6. Single-use replay MUST be rejected
        try {
            $service42->rollbackByToken($token, 'uye_dekont');
            self::fail('Replayed rollback token must be rejected.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        // 7. Profile with upload permission disabled MUST deny rollback
        $readonlyProfile = $provider->getProfile('readonly_profile');
        $volRo = $registry42->getVolumeForProfile($readonlyProfile);
        $registry42->getFilesystem($readonlyProfile)->write('x.pdf', 'ro-content');
        $roToken = $service42->issueToken($readonlyProfile, $volRo, 'x.pdf', 300);
        try {
            $service42->rollbackByToken($roToken, 'readonly_profile');
            self::fail('Rollback must be denied when profile upload permission is false.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testUploadControllerIssuesRollbackTokenAndExecutesRollbackEndpointWithCsrf(): void
    {
        $provider = $this->createProvider();
        $replayCache = new ArrayAdapter();
        $secret = 'ctrl-rollback-secret-987654321';
        $user42 = $this->createFakeUser(42, 'uye42@firma.com');
        $resolver = new DynamicPathResolver($this->createFakeSecurity($user42, ['ROLE_USER']));
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver), $resolver);
        $dispatcher = new EventDispatcher();
        $normalizer = new PathNormalizer();
        $guard = new FileSecurityGuard();
        $authorizer = new FileManagerAuthorizer(null);

        $rollbackService = new UploadRollbackService(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            eventDispatcher: $dispatcher,
            securityGuard: $guard,
            authorizer: $authorizer,
            pathResolver: $resolver,
            signingSecret: $secret,
            replayCache: $replayCache,
        );

        $uploadManager = new UploadManager(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            fileSecurityGuard: $guard,
            eventDispatcher: $dispatcher,
            authorizer: $authorizer,
            duplicateDetector: new DuplicateDetector($registry, $normalizer, new DirectoryCacheManager()),
        );

        $csrfManager = $this->createStub(CsrfTokenManagerInterface::class);
        $csrfManager->method('isTokenValid')->willReturnCallback(
            static fn (CsrfToken $t): bool => $t->getValue() === 'valid-csrf',
        );
        $csrfValidator = new CsrfRequestValidator($csrfManager, true);

        $controller = new UploadController(
            configProvider: $provider,
            uploadManager: $uploadManager,
            csrfValidator: $csrfValidator,
            rollbackService: $rollbackService,
            volumeRegistry: $registry,
        );

        // 1. Upload a PDF file via UploadController -> receives rollbackToken
        $tmpPdf = $this->tempDir . DIRECTORY_SEPARATOR . 'src_dekont.pdf';
        file_put_contents($tmpPdf, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $uploadedFile = new UploadedFile($tmpPdf, 'dekont.pdf', 'application/pdf', null, true);

        $uploadReq = Request::create('/_liveux-file-manager/upload', 'POST', [
            'profile' => 'uye_dekont',
            'path' => '',
        ], [], ['file' => $uploadedFile], [
            'HTTP_X_LIVEUX_FM_CSRF' => 'valid-csrf',
        ]);
        $uploadRes = $controller($uploadReq);
        self::assertSame(200, $uploadRes->getStatusCode());
        $uploadData = json_decode((string) $uploadRes->getContent(), true);
        self::assertIsArray($uploadData);
        self::assertTrue($uploadData['ok']);
        self::assertIsString($uploadData['rollbackToken'] ?? null);
        self::assertNotEmpty($uploadData['rollbackToken']);

        $uploadedPath = (string) $uploadData['path'];
        $profile = $provider->getProfile('uye_dekont');
        $fs = $registry->getFilesystem($profile, $registry->getVolumeForProfile($profile)->name);
        self::assertTrue($fs->fileExists($uploadedPath));

        // 2. Rollback endpoint with invalid CSRF MUST fail (403)
        $badCsrfReq = Request::create(
            '/_liveux-file-manager/upload/rollback',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LIVEUX_FM_CSRF' => 'wrong'],
            (string) json_encode(['profile' => 'uye_dekont', 'rollbackToken' => $uploadData['rollbackToken']]),
        );
        $badCsrfRes = $controller->rollback($badCsrfReq);
        self::assertSame(403, $badCsrfRes->getStatusCode());
        self::assertTrue($fs->fileExists($uploadedPath));

        // 3. Rollback endpoint with valid CSRF physically deletes the file
        $rbReq = Request::create(
            '/_liveux-file-manager/upload/rollback',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LIVEUX_FM_CSRF' => 'valid-csrf'],
            (string) json_encode(['profile' => 'uye_dekont', 'rollbackTokens' => [$uploadData['rollbackToken']]]),
        );
        $rbRes = $controller->rollback($rbReq);
        self::assertSame(200, $rbRes->getStatusCode());
        $rbData = json_decode((string) $rbRes->getContent(), true);
        self::assertIsArray($rbData);
        self::assertTrue($rbData['ok']);
        self::assertSame(1, $rbData['deleted']);
        self::assertFalse($fs->fileExists($uploadedPath));
    }

    public function testPresignedUploadControllerCompleteReturnsRollbackToken(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[
            'volumes' => [
                'r2_dekont' => [
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'dekont-bucket', 'region' => 'auto', 'endpoint' => 'https://r2.example.test'],
                    'private' => true,
                ],
            ],
            'profiles' => [
                'uye_dekont_r2' => [
                    'volumes' => ['r2_dekont'],
                    'upload_allow' => ['application/pdf'],
                    'upload_max_size' => '10M',
                    'direct_upload' => ['enabled' => true, 'min_size' => '1B', 'max_size' => '50M', 'expires' => 300],
                    'permissions' => ['upload' => true, 'delete' => false],
                    'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                ],
            ],
        ]]);
        $provider = new YamlConfigProvider($config['defaults'], $config['volumes'], $config['profiles']);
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
        $resolver = new DynamicPathResolver($this->createFakeSecurity($this->createFakeUser(42, 'uye42@firma.com'), ['ROLE_USER']));
        $registry = new VolumeRegistry($provider, $factory, $resolver);
        $normalizer = new PathNormalizer();
        $dispatcher = new EventDispatcher();
        $replayCache = new ArrayAdapter();

        $presignedService = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory($resolver),
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: $dispatcher,
            authorizer: new FileManagerAuthorizer(null),
            pathResolver: $resolver,
            signingSecret: 'presign-secret-123456',
            presigner: static fn (VolumeConfig $v, string $path, int $size, string $mime): array => [
                'url' => 'https://r2.example.test/' . $path,
                'headers' => ['Content-Type' => $mime],
            ],
            replayCache: $replayCache,
        );
        $rollbackService = new UploadRollbackService(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            eventDispatcher: $dispatcher,
            pathResolver: $resolver,
            signingSecret: 'presign-rb-secret-123456',
            replayCache: $replayCache,
        );

        $ctrl = new PresignedUploadController(
            configProvider: $provider,
            presignedUploadService: $presignedService,
            csrfValidator: new CsrfRequestValidator(null, false),
            rollbackService: $rollbackService,
            volumeRegistry: $registry,
        );

        $pdfBytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
        $init = $presignedService->initiate(
            $provider->getProfile('uye_dekont_r2'),
            '',
            'r2_dekont.pdf',
            strlen($pdfBytes),
            'application/pdf',
            'r2_dekont',
        );
        // Simulate browser PUT directly into R2 bucket
        $fs->write($init['path'], $pdfBytes);

        $req = Request::create(
            '/_liveux-file-manager/upload/presign/complete',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'profile' => 'uye_dekont_r2',
                'volume' => 'r2_dekont',
                'completionToken' => $init['completionToken'],
            ]),
        );
        $res = $ctrl->complete($req);
        self::assertSame(200, $res->getStatusCode());
        $data = json_decode((string) $res->getContent(), true);
        self::assertIsArray($data);
        self::assertTrue($data['ok']);
        self::assertIsString($data['rollbackToken'] ?? null);
        self::assertNotEmpty($data['rollbackToken']);

        // End-to-end rollback deletes the R2 object even though permissions.delete is false
        $outcome = $rollbackService->rollbackByToken($data['rollbackToken'], 'uye_dekont_r2');
        self::assertTrue($outcome['deleted']);
        self::assertFalse($fs->fileExists($init['path']));
    }

    public function testDeleteByProfilePathOnServiceAndFileOperationsRespectsUserScopeAndTraversalGuard(): void
    {
        $provider = $this->createProvider();
        $user42 = $this->createFakeUser(42, 'uye42@firma.com');
        $user99 = $this->createFakeUser(99, 'uye99@firma.com');
        $resolver42 = new DynamicPathResolver($this->createFakeSecurity($user42, ['ROLE_USER']));
        $resolver99 = new DynamicPathResolver($this->createFakeSecurity($user99, ['ROLE_USER']));
        $registry42 = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver42), $resolver42);
        $registry99 = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver99), $resolver99);

        $dispatched = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(FileDeletedEvent::class, static function (FileDeletedEvent $e) use (&$dispatched): void {
            $dispatched[] = $e;
        });

        $rollback42 = new UploadRollbackService(
            configProvider: $provider,
            volumeRegistry: $registry42,
            pathNormalizer: new PathNormalizer(),
            eventDispatcher: $dispatcher,
            pathResolver: $resolver42,
            signingSecret: 'del-secret-123',
        );
        $ops42 = new FileOperationsService(
            volumeRegistry: $registry42,
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            trashManager: new TrashManager($registry42, new PathNormalizer(), $dispatcher),
            metadataStorage: new NullMetadataStorage(),
            eventDispatcher: $dispatcher,
            rollbackService: $rollback42,
        );

        $profile = $provider->getProfile('uye_dekont');
        $fs42 = $registry42->getFilesystem($profile, $registry42->getVolumeForProfile($profile)->name);
        $fs99 = $registry99->getFilesystem($profile, $registry99->getVolumeForProfile($profile)->name);
        $fs42->write('siparis-101/dekont.pdf', 'pdf-42');
        $fs42->write('siparis-102/dekont.pdf', 'pdf-42-b');
        $fs99->write('siparis-101/dekont.pdf', 'pdf-99');

        // 1. Direct deleteByProfilePath deletes ONLY user 42's file and leaves user 99 untouched
        self::assertTrue($rollback42->deleteByProfilePath('uye_dekont', 'siparis-101/dekont.pdf'));
        self::assertFalse($fs42->fileExists('siparis-101/dekont.pdf'));
        self::assertTrue($fs99->fileExists('siparis-101/dekont.pdf'), 'Tenant 99 file must never be touched');

        // 2. Idempotent when already deleted -> returns false without throwing
        self::assertFalse($rollback42->deleteByProfilePath('uye_dekont', 'siparis-101/dekont.pdf'));

        // 3. FileOperationsService::deleteByProfilePath facade works identically
        self::assertTrue($ops42->deleteByProfilePath('uye_dekont', 'siparis-102/dekont.pdf'));
        self::assertFalse($fs42->fileExists('siparis-102/dekont.pdf'));
        self::assertCount(2, $dispatched);

        // 4. Path traversal is strictly rejected
        $this->expectException(InvalidPathException::class);
        $rollback42->deleteByProfilePath('uye_dekont', '../uye-99/siparis-101/dekont.pdf');
    }

    public function testSweep108RollbackRedTeamSecurityAndBatchHardening(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[
            'volumes' => [
                'dekontlar' => [
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                    'private' => true,
                ],
            ],
            'profiles' => [
                'overwrite_prof' => [
                    'volumes' => ['dekontlar'],
                    'upload_allow' => ['application/pdf'],
                    'overwrite_policy' => 'overwrite',
                    'usage_guard' => ['enabled' => true, 'policy' => 'block'],
                    'permissions' => ['upload' => true, 'delete' => true],
                    'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                ],
            ],
        ]]);
        $provider = new YamlConfigProvider($config['defaults'], $config['volumes'], $config['profiles']);
        $resolver = new DynamicPathResolver($this->createFakeSecurity($this->createFakeUser(42, 'uye42@firma.com'), ['ROLE_USER']));
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver), $resolver);
        $normalizer = new PathNormalizer();
        $guard = new FileSecurityGuard();
        $authorizer = new FileManagerAuthorizer(null);
        $dispatcher = new EventDispatcher();
        $replayCache = new ArrayAdapter();

        $inUsePaths = [];
        $usageChecker = new class($inUsePaths) implements AssetUsageCheckerInterface {
            /**
             * @param array<string, bool> $inUsePaths
             */
            public function __construct(public array &$inUsePaths)
            {
            }

            public function findUsages(
                ProfileConfig $profile,
                VolumeConfig $volume,
                string $path,
                bool $isFolder = false,
                int $limit = 10,
            ): array {
                if (($this->inUsePaths[$path] ?? false) !== true) {
                    return [];
                }

                return [new AssetUsageReference('OrderReceipt', '1001', 'Order #1001')];
            }
        };
        $usageGuard = new AssetUsageGuardService($registry, $normalizer, $guard, [$usageChecker]);

        $rollbackService = new UploadRollbackService(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            eventDispatcher: $dispatcher,
            securityGuard: $guard,
            authorizer: $authorizer,
            pathResolver: $resolver,
            signingSecret: 'sweep108-secret-123456',
            replayCache: $replayCache,
            usageGuard: $usageGuard,
        );
        $uploadManager = new UploadManager(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer(),
            fileSecurityGuard: $guard,
            eventDispatcher: $dispatcher,
            authorizer: $authorizer,
            usageGuard: $usageGuard,
        );
        $controller = new UploadController(
            configProvider: $provider,
            uploadManager: $uploadManager,
            csrfValidator: new CsrfRequestValidator(null, false),
            rollbackService: $rollbackService,
            volumeRegistry: $registry,
        );

        $profile = $provider->getProfile('overwrite_prof');
        $vol = $registry->getVolumeForProfile($profile);
        $fs = $registry->getFilesystem($profile, $vol->name);

        // 1. Overwriting an existing file MUST NOT mint a rollbackToken (prevents Trash-Purge bypass)
        $fs->write('existing.pdf', "%PDF-1.4\n%%EOF");
        $tmpPdf = $this->tempDir . DIRECTORY_SEPARATOR . 'upload_overwrite.pdf';
        file_put_contents($tmpPdf, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $reqOverwrite = Request::create('/_liveux-file-manager/upload', 'POST', [
            'profile' => 'overwrite_prof',
            'path' => '',
        ], [], ['file' => new UploadedFile($tmpPdf, 'existing.pdf', 'application/pdf', null, true)]);
        $resOverwrite = $controller($reqOverwrite);
        self::assertSame(200, $resOverwrite->getStatusCode());
        $owData = json_decode((string) $resOverwrite->getContent(), true);
        self::assertIsArray($owData);
        self::assertTrue($owData['overwritten'] ?? false);
        self::assertArrayNotHasKey('rollbackToken', $owData, 'Overwritten pre-existing file must never receive a permanent-delete rollbackToken');

        // 2. AssetUsageGuardService blocks rollback of an already-committed DB-referenced file
        $fs->write('committed.pdf', "%PDF-1.4\ncommitted\n%%EOF");
        $committedTok = $rollbackService->issueToken($profile, $vol, 'committed.pdf', 300);
        $inUsePaths['committed.pdf'] = true;
        try {
            $rollbackService->rollbackByToken($committedTok, 'overwrite_prof');
            self::fail('AssetUsageGuardService must block rollback of an in-use committed file.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.delete_blocked_in_use', $e->getTranslationKey());
            self::assertTrue($fs->fileExists('committed.pdf'));
        }

        // 3. Object fingerprint mismatch (modified file size/mtime after issuance) blocks rollback
        $fs->write('tampered.pdf', "%PDF-1.4\nv1\n%%EOF");
        $tamperedTok = $rollbackService->issueToken($profile, $vol, 'tampered.pdf', 300);
        $fs->write('tampered.pdf', "%PDF-1.4\nreplaced-by-admin-with-much-larger-content\n%%EOF");
        try {
            $rollbackService->rollbackByToken($tamperedTok, 'overwrite_prof');
            self::fail('Rollback must fail when file content/size changed after token issuance.');
        } catch (AccessDeniedException) {
            self::assertTrue($fs->fileExists('tampered.pdf'));
        }

        // 4. All-AccessDenied batch rollback returns HTTP 403
        $forgedBatchReq = Request::create(
            '/_liveux-file-manager/upload/rollback',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['profile' => 'overwrite_prof', 'rollbackTokens' => ['bad.sig', 'bad2.sig']]),
        );
        $forgedBatchRes = $controller->rollback($forgedBatchReq);
        self::assertSame(403, $forgedBatchRes->getStatusCode());

        // 5. Throwing FileDeletedEvent listener MUST NOT release the consumed JTI after irreversible physical delete
        $fs->write('irrev.pdf', "%PDF-1.4\nirrev\n%%EOF");
        $irrevTok = $rollbackService->issueToken($profile, $vol, 'irrev.pdf', 300);
        $throwOnce = true;
        $dispatcher->addListener(FileDeletedEvent::class, static function () use (&$throwOnce): void {
            if ($throwOnce) {
                $throwOnce = false;
                throw new RuntimeException('Downstream listener failure');
            }
        });
        try {
            $rollbackService->rollbackByToken($irrevTok, 'overwrite_prof');
            self::fail('Expected listener exception to bubble.');
        } catch (RuntimeException) {
            self::assertFalse($fs->fileExists('irrev.pdf'));
        }
        $fs->write('irrev.pdf', "%PDF-1.4\nirrev\n%%EOF");
        try {
            $rollbackService->rollbackByToken($irrevTok, 'overwrite_prof');
            self::fail('Single-use JTI must remain consumed after irreversible delete even if listener threw.');
        } catch (AccessDeniedException) {
            self::assertTrue($fs->fileExists('irrev.pdf'));
        }
    }

    private function createProvider(): YamlConfigProvider
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[
            'volumes' => [
                'dekontlar' => [
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                    'private' => true,
                ],
            ],
            'profiles' => [
                'uye_dekont' => [
                    'volumes' => ['dekontlar'],
                    'upload_allow' => ['application/pdf', 'image/png', 'image/jpeg'],
                    'upload_max_size' => '10M',
                    'trash' => ['enabled' => true],
                    'permissions' => [
                        'upload' => true,
                        'delete' => false,
                    ],
                    'user_scope' => [
                        'enabled' => true,
                        'prefix' => 'dekontlar',
                        'segment_prefix' => 'uye-',
                        'strategy' => 'id',
                    ],
                    'security' => [
                        'csrf_protection' => true,
                        'voter_enabled' => false,
                    ],
                ],
                'other_profile' => [
                    'volumes' => ['dekontlar'],
                    'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                ],
                'readonly_profile' => [
                    'volumes' => ['dekontlar'],
                    'permissions' => ['upload' => false, 'delete' => false],
                    'security' => ['csrf_protection' => false, 'voter_enabled' => false],
                ],
            ],
        ]]);

        return new YamlConfigProvider($config['defaults'], $config['volumes'], $config['profiles']);
    }

    private function createFakeUser(int $id, string $identifier): UserInterface
    {
        return new class($id, $identifier) implements UserInterface {
            public function __construct(
                private readonly int $id,
                private readonly string $identifier,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }

            public function getRoles(): array
            {
                return ['ROLE_USER'];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return $this->identifier;
            }
        };
    }

    /**
     * @param list<string> $roles
     */
    private function createFakeSecurity(?UserInterface $user, array $roles): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            static fn (mixed $attr): bool => is_string($attr) && in_array($attr, $roles, true),
        );

        return $security;
    }
}
