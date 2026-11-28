<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\PresignedUploadController;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class PresignedUploadServiceTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_presign_' . bin2hex(random_bytes(5));
        mkdir($this->tempDir, 0775, true);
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
        /** @var SplFileInfo $file */
        foreach ($it as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($this->tempDir);
    }

    public function testConfigurationDefaultsForDirectUpload(): void
    {
        $processor = new Processor();
        $processed = $processor->processConfiguration(new Configuration(), [[
            'profiles' => [
                'cloud' => [
                    'direct_upload' => [
                        'enabled' => true,
                        'min_size' => '10M',
                        'max_size' => '2G',
                        'expires' => 600,
                        'fallback_to_server' => false,
                    ],
                ],
                'default' => [],
            ],
        ]]);

        self::assertFalse($processed['profiles']['default']['direct_upload']['enabled']);
        self::assertSame('5M', $processed['profiles']['default']['direct_upload']['min_size']);
        self::assertSame('5G', $processed['profiles']['default']['direct_upload']['max_size']);
        self::assertSame(900, $processed['profiles']['default']['direct_upload']['expires']);
        self::assertTrue($processed['profiles']['default']['direct_upload']['fallback_to_server']);

        self::assertTrue($processed['profiles']['cloud']['direct_upload']['enabled']);
        self::assertSame('10M', $processed['profiles']['cloud']['direct_upload']['min_size']);
        self::assertSame('2G', $processed['profiles']['cloud']['direct_upload']['max_size']);
        self::assertSame(600, $processed['profiles']['cloud']['direct_upload']['expires']);
        self::assertFalse($processed['profiles']['cloud']['direct_upload']['fallback_to_server']);
    }

    public function testInitiateAndCompletePresignedUploadDispatchesEventAndVerifiesSize(): void
    {
        $dispatched = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(FileUploadedEvent::class, static function (FileUploadedEvent $event) use (&$dispatched): void {
            $dispatched[] = $event;
        });

        [$provider, $service, $filesystem] = $this->createStack($dispatcher);
        $profile = $provider->getProfile('default');

        $initiated = $service->initiate($profile, 'videos', 'Lesson 01.mp4', 1024, 'video/mp4', 'r2');

        self::assertSame('PUT', $initiated['method']);
        self::assertStringStartsWith('https://r2.example.test/bucket/videos/lesson-01.mp4?', $initiated['uploadUrl']);
        self::assertSame('videos/lesson-01.mp4', $initiated['path']);
        self::assertSame('lesson-01.mp4', $initiated['name']);
        self::assertSame('r2', $initiated['volume']);
        self::assertSame(1024, $initiated['size']);
        self::assertSame('video/mp4', $initiated['mime']);
        self::assertNotEmpty($initiated['completionToken']);

        // Simulate the browser completing the direct PUT to S3/R2
        $filesystem->write('videos/lesson-01.mp4', str_repeat('X', 1024));

        $completed = $service->complete($profile, $initiated['completionToken'], 'r2');
        self::assertTrue($completed['completed']);
        self::assertSame('videos/lesson-01.mp4', $completed['path']);
        self::assertSame(1024, $completed['size']);
        self::assertCount(1, $dispatched);
        self::assertSame('videos/lesson-01.mp4', $dispatched[0]->path);
        self::assertSame(1024, $dispatched[0]->size);
    }

    public function testCompleteDeletesTamperedSizeObjectAndThrows(): void
    {
        [$provider, $service, $filesystem] = $this->createStack(new EventDispatcher());
        $profile = $provider->getProfile('default');

        $initiated = $service->initiate($profile, '', 'movie.mp4', 512, 'video/mp4', 'r2');
        // Attacker uploaded 2048 bytes instead of authorized 512 bytes
        $filesystem->write('movie.mp4', str_repeat('Z', 2048));

        try {
            $service->complete($profile, $initiated['completionToken'], 'r2');
            self::fail('Expected UploadValidationException for size mismatch.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_failed', $e->getTranslationKey());
        }

        // Tampered object must be purged from remote storage
        self::assertFalse($filesystem->fileExists('movie.mp4'));
    }

    public function testTamperedCompletionTokenIsRejected(): void
    {
        [$provider, $service] = $this->createStack(new EventDispatcher());
        $profile = $provider->getProfile('default');

        $initiated = $service->initiate($profile, '', 'clip.mp4', 256, 'video/mp4', 'r2');
        $tampered = $initiated['completionToken'] . 'a';

        $this->expectException(AccessDeniedException::class);
        $service->complete($profile, $tampered, 'r2');
    }

    public function testSecurityBlocksDangerousExtensionsSvgAndNonS3Volumes(): void
    {
        [$provider, $service] = $this->createStack(new EventDispatcher());
        $profile = $provider->getProfile('default');

        // 1. Non-S3 volume rejected
        try {
            $service->initiate($profile, '', 'video.mp4', 1024, 'video/mp4', 'local');
            self::fail('Expected direct_upload_unsupported on LocalFileSystem volume.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.direct_upload_unsupported', $e->getTranslationKey());
        }

        // 2. Dangerous PHP extension rejected
        try {
            $service->initiate($profile, '', 'shell.php', 128, 'application/x-php', 'r2');
            self::fail('Expected UploadValidationException for .php file.');
        } catch (UploadValidationException) {
            $this->addToAssertionCount(1);
        }

        // 3. SVG rejected from direct S3 upload so SvgSanitizer always runs server-side
        try {
            $service->initiate($profile, '', 'vector.svg', 256, 'image/svg+xml', 'r2');
            self::fail('Expected SVG to be rejected from direct upload.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.direct_upload_unsupported', $e->getTranslationKey());
        }

        // 4. Exceeding max_size rejected
        try {
            $service->initiate($profile, '', 'huge.mp4', 6000000000, 'video/mp4', 'r2');
            self::fail('Expected file_too_large.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.file_too_large', $e->getTranslationKey());
        }
    }

    public function testVoterDenialBlocksPresignedUpload(): void
    {
        $denyAll = $this->createStub(AuthorizationCheckerInterface::class);
        $denyAll->method('isGranted')->willReturn(false);

        [$provider, $service] = $this->createStack(
            new EventDispatcher(),
            authorizer: new FileManagerAuthorizer($denyAll),
            voterEnabled: true,
        );
        $profile = $provider->getProfile('default');

        $this->expectException(AccessDeniedException::class);
        $service->initiate($profile, '', 'video.mp4', 1024, 'video/mp4', 'r2');
    }

    public function testControllerEndpointsWorkEndToEnd(): void
    {
        [$provider, $service, $filesystem] = $this->createStack(new EventDispatcher());
        $csrf = new CsrfRequestValidator(null, false);
        $controller = new PresignedUploadController($provider, $service, $csrf);

        $initReq = Request::create('/_liveux-file-manager/upload/presign', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'profile' => 'default',
            'volume' => 'r2',
            'path' => 'clips',
            'filename' => 'demo.mp4',
            'size' => 128,
            'mime' => 'video/mp4',
        ]));
        $initResp = $controller->initiate($initReq);
        self::assertSame(200, $initResp->getStatusCode());
        $initData = json_decode((string) $initResp->getContent(), true);
        self::assertIsArray($initData);
        self::assertTrue($initData['ok']);

        $filesystem->write('clips/demo.mp4', str_repeat('D', 128));

        $completeReq = Request::create('/_liveux-file-manager/upload/presign/complete', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'profile' => 'default',
            'volume' => 'r2',
            'completionToken' => $initData['completionToken'],
        ]));
        $completeResp = $controller->complete($completeReq);
        self::assertSame(200, $completeResp->getStatusCode());
        $completeData = json_decode((string) $completeResp->getContent(), true);
        self::assertIsArray($completeData);
        self::assertTrue($completeData['ok']);
        self::assertTrue($completeData['completed']);
    }

    public function testMultipartToggleAndPerVolumeUploadMaxSize(): void
    {
        [$provider, $service] = $this->createStack(new EventDispatcher());
        $defaultProfile = $provider->getProfile('default');
        self::assertTrue($service->isMultipartEnabled($defaultProfile));

        $supabaseProvider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'supabase_free' => [
                    'label' => 'Supabase Free',
                    'driver' => 'AwsS3',
                    'upload_max_size' => '50M',
                    'driver_options' => ['bucket' => 'media', 'region' => 'eu-central-1'],
                ],
                'b2' => [
                    'label' => 'Backblaze B2',
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'archive', 'region' => 'eu-central-003'],
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['supabase_free', 'b2'],
                    'upload_max_size' => '10M',
                    'direct_upload' => [
                        'enabled' => true,
                        'multipart_enabled' => false,
                        'max_size' => '10G',
                    ],
                    'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                ],
            ],
        );

        $profile = $supabaseProvider->getProfile('default');
        $supabaseVol = $supabaseProvider->getVolume('supabase_free');
        $b2Vol = $supabaseProvider->getVolume('b2');

        self::assertFalse($service->isMultipartEnabled($profile));
        self::assertSame(50 * 1024 * 1024, $service->resolveMaxSizeBytes($profile, $supabaseVol));
        self::assertSame(10 * 1024 * 1024 * 1024, $service->resolveMaxSizeBytes($profile, $b2Vol));

        // 51 MB exceeds per-volume 50M cap on supabase_free even though profile direct_upload.max_size is 10G
        $filesystem = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $mockFactory = new class($filesystem) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };
        $restrictedService = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($supabaseProvider, $mockFactory),
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'unit-test-secret',
            presigner: static fn (VolumeConfig $vol, string $path, int $size, string $mime): array => [
                'url' => 'https://example.invalid/' . $path,
                'headers' => ['Content-Type' => $mime],
            ],
        );

        try {
            $restrictedService->initiate($profile, '', 'too_big.mp4', 51 * 1024 * 1024, 'video/mp4', 'supabase_free');
            self::fail('Expected per-volume 50M cap to reject 51 MB file.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.file_too_large', $e->getTranslationKey());
        }

        // > 5 GiB rejected when multipart_enabled is false (S3 single PUT ceiling)
        try {
            $restrictedService->initiate($profile, '', 'huge.mkv', 6 * 1024 * 1024 * 1024, 'video/x-matroska', 'b2');
            self::fail('Expected >5 GiB file to be rejected when multipart_enabled is false.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.file_too_large', $e->getTranslationKey());
        }
    }

    /**
     * @return array{0: YamlConfigProvider, 1: PresignedUploadService, 2: Filesystem}
     */
    private function createStack(
        EventDispatcher $dispatcher,
        ?FileManagerAuthorizer $authorizer = null,
        bool $voterEnabled = false,
    ): array {
        $filesystem = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'r2' => [
                    'label' => 'Cloudflare R2',
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'bucket', 'region' => 'auto'],
                ],
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['r2', 'local'],
                    'upload_max_size' => '10M',
                    'direct_upload' => [
                        'enabled' => true,
                        'min_size' => '0',
                        'max_size' => '5G',
                        'expires' => 600,
                        'fallback_to_server' => true,
                    ],
                    'security' => ['voter_enabled' => $voterEnabled, 'csrf_protection' => false],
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

        $registry = new VolumeRegistry($provider, $mockFactory);
        $presigner = static fn (VolumeConfig $vol, string $path, int $size, string $mime): array => [
            'url' => 'https://r2.example.test/bucket/' . $path . '?X-Amz-Signature=deadbeef&len=' . $size,
            'headers' => ['Content-Type' => $mime],
        ];

        $service = new PresignedUploadService(
            volumeRegistry: $registry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: $dispatcher,
            securityGuard: new FileSecurityGuard(),
            authorizer: $authorizer ?? new FileManagerAuthorizer(),
            signingSecret: 'test-secret-key-2026',
            presigner: $presigner,
        );

        return [$provider, $service, $filesystem];
    }
}
