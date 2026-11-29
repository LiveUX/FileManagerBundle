<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use DateTimeImmutable;
use DateTimeInterface;
use League\Flysystem\DirectoryListing;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\SymbolicLinkEncountered;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ShareController;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\FileOperationsService;
use LiveUX\FileManagerBundle\Service\ImageOptimizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class DeepAuditHardeningTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_deep_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testPresignedUploadAtomicReplayClaimAndIrreversibleFailureDoesNotReleaseJti(): void
    {
        $uploadDir = $this->tempDir . DIRECTORY_SEPARATOR . 'presign';
        mkdir($uploadDir, 0775, true);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $uploadDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'overwrite_policy' => 'deny',
                    'storage_quota' => '1B',
                    'direct_upload' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
                'unbounded' => [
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

        $volumeRegistry = new VolumeRegistry($provider, $factory);
        $pathNormalizer = new PathNormalizer();
        $replayCache = new ArrayAdapter();
        $quotaChecker = new StorageQuotaChecker(
            $volumeRegistry,
            $pathNormalizer,
            new DirectoryCacheManager(null),
        );

        $service = new PresignedUploadService(
            volumeRegistry: $volumeRegistry,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
            pathNormalizer: $pathNormalizer,
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            authorizer: new FileManagerAuthorizer(null),
            signingSecret: 'deep-audit-secret',
            quotaChecker: $quotaChecker,
            replayCache: $replayCache,
        );

        $userId = (new DynamicPathResolver())->getCurrentUserId();

        // 1. Pre-irreversible failure (object not yet uploaded) MUST release JTI so client can retry.
        $unboundedProfile = $provider->getProfile('unbounded');
        $retryJti = bin2hex(random_bytes(16));
        $retryToken = $this->signToken([
            'mode' => 'single',
            'uid' => '',
            'p' => 'unbounded',
            'v' => 's3',
            'u' => $userId,
            'path' => 'retry.txt',
            'size' => 5,
            'mime' => 'text/plain',
            'exp' => time() + 600,
            'iat' => time() - 5,
            'jti' => $retryJti,
            'ow' => false,
        ], 'deep-audit-secret');

        $missingThrown = false;
        try {
            $service->complete($unboundedProfile, $retryToken, 's3');
        } catch (UploadValidationException) {
            $missingThrown = true;
        }
        self::assertTrue($missingThrown, 'Missing object must throw UploadValidationException');

        // Bounded 64-stripe lock file must have been created in the private temp directory.
        $lockDir = PrivateTempDirectory::resolve('liveux_fm_presign', false);
        self::assertIsString($lockDir);
        $stripe = sprintf('%02x', ord(hash('sha256', $retryJti, true)[0]) & 0x3F);
        self::assertFileExists($lockDir . DIRECTORY_SEPARATOR . 'jti_' . $stripe . '.lock');

        // Upload object and retry same token: must succeed because previous failure was pre-irreversible.
        file_put_contents($uploadDir . DIRECTORY_SEPARATOR . 'retry.txt', 'hello');
        $completed = $service->complete($unboundedProfile, $retryToken, 's3');
        self::assertTrue($completed['completed']);

        // Replaying after success must be rejected.
        $replayAfterSuccess = false;
        try {
            $service->complete($unboundedProfile, $retryToken, 's3');
        } catch (FileManagerException $e) {
            $replayAfterSuccess = str_contains($e->getMessage(), 'already used');
        }
        self::assertTrue($replayAfterSuccess, 'Replaying a consumed token must be rejected');

        // 2. Irreversible failure (object verified, then post-upload quota fails) MUST NOT release JTI.
        $quotaProfile = $provider->getProfile('default');
        file_put_contents($uploadDir . DIRECTORY_SEPARATOR . 'over_quota.txt', '0123456789');
        $quotaToken = $this->signToken([
            'mode' => 'single',
            'uid' => '',
            'p' => 'default',
            'v' => 's3',
            'u' => $userId,
            'path' => 'over_quota.txt',
            'size' => 10,
            'mime' => 'text/plain',
            'exp' => time() + 600,
            'iat' => time() - 5,
            'jti' => bin2hex(random_bytes(16)),
            'ow' => false,
        ], 'deep-audit-secret');

        $quotaThrown = false;
        try {
            $service->complete($quotaProfile, $quotaToken, 's3');
        } catch (FileManagerException $e) {
            $quotaThrown = !str_contains($e->getMessage(), 'already used');
        }
        self::assertTrue($quotaThrown, 'Post-upload quota enforcement must reject oversized upload');

        // Replaying the token after an irreversible post-verification failure must still be rejected as already used!
        $replayAfterIrreversible = false;
        try {
            $service->complete($quotaProfile, $quotaToken, 's3');
        } catch (FileManagerException $e) {
            $replayAfterIrreversible = str_contains($e->getMessage(), 'already used');
        }
        self::assertTrue($replayAfterIrreversible, 'JTI must NOT be released once object verification succeeded');
    }

    public function testImageOptimizerUsesPrivateTempDirectoryAndPreserves0600Permissions(): void
    {
        if (!extension_loaded('gd') && !extension_loaded('imagick')) {
            self::markTestSkipped('Neither GD nor Imagick is installed.');
        }

        $workDir = $this->tempDir . DIRECTORY_SEPARATOR . 'img';
        mkdir($workDir, 0775, true);
        $sourcePath = $workDir . DIRECTORY_SEPARATOR . 'sample.png';

        if (extension_loaded('gd') && function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor(240, 160);
            self::assertNotFalse($img);
            $color = imagecolorallocate($img, 40, 120, 200);
            self::assertNotFalse($color);
            imagefilledrectangle($img, 0, 0, 239, 159, $color);
            imagepng($img, $sourcePath);
            imagedestroy($img);
        } else {
            self::markTestSkipped('GD imagecreatetruecolor is required to synthesize test PNG.');
        }

        @chmod($sourcePath, 0600);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $workDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'Local', 'path' => $workDir]],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'image_optimization' => [
                        'enabled' => true,
                        'max_width' => 120,
                        'max_height' => 120,
                        'quality' => 80,
                        'convert_to_webp' => false,
                    ],
                ],
            ],
        );

        $optimizer = new ImageOptimizer();
        $result = $optimizer->optimizeIfEnabled($sourcePath, 'sample.png', 'image/png', $provider->getProfile('default'));

        self::assertTrue($result['optimized']);
        self::assertSame($sourcePath, $result['path']);
        self::assertLessThanOrEqual(120, $result['width'] ?? 999);
        self::assertLessThanOrEqual(120, $result['height'] ?? 999);
        self::assertGreaterThan(0, $result['size']);

        // No sibling `.opt.*` temp files may remain next to the target file.
        $entries = scandir($workDir);
        self::assertIsArray($entries);
        foreach ($entries as $entry) {
            self::assertStringNotContainsString('.opt.', $entry);
        }

        // Private temp directory for optimization must exist.
        $privateDir = PrivateTempDirectory::resolve('liveux_fm_work', false);
        self::assertIsString($privateDir);
        self::assertDirectoryExists($privateDir);

        if (DIRECTORY_SEPARATOR !== '\\') {
            clearstatcache(true, $sourcePath);
            $perms = @fileperms($sourcePath);
            self::assertIsInt($perms);
            self::assertSame(0600, $perms & 0777, 'Optimized temp file must retain 0600 permissions on POSIX');
        }
    }

    public function testPrivateTempDirectoryCacheKeyIncludesSysGetTempDir(): void
    {
        $prefix = 'liveux_fm_key_' . bin2hex(random_bytes(4));
        $resolved = PrivateTempDirectory::resolve($prefix, true);
        self::assertIsString($resolved);
        self::assertDirectoryExists($resolved);

        $prop = new ReflectionProperty(PrivateTempDirectory::class, 'verifiedDirs');
        /** @var array<string, string> $cache */
        $cache = $prop->getValue();
        $expectedKey = rtrim(sys_get_temp_dir(), '/\\') . '|' . $prefix;

        self::assertArrayHasKey($expectedKey, $cache);
        self::assertSame($resolved, $cache[$expectedKey]);
        self::assertArrayNotHasKey($prefix, $cache);

        @rmdir($resolved);
    }

    public function testShareControllerTranslatesSymbolicLinkEncounteredToNotFound404(): void
    {
        $volDir = $this->tempDir . DIRECTORY_SEPARATOR . 'share_vol';
        mkdir($volDir, 0775, true);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $volDir],
            volumes: [
                's3' => ['label' => 'S3', 'driver' => 'AwsS3', 'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1']],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3'],
                    'share' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $symlinkFs = new class implements FilesystemOperator {
            public function fileExists(string $location): bool
            {
                throw SymbolicLinkEncountered::atLocation($location);
            }

            public function directoryExists(string $location): bool
            {
                return false;
            }

            public function has(string $location): bool
            {
                return false;
            }

            public function read(string $location): string
            {
                return '';
            }

            public function readStream(string $location)
            {
                throw SymbolicLinkEncountered::atLocation($location);
            }

            public function listContents(string $location, bool $deep = self::LIST_SHALLOW): DirectoryListing
            {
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
                return 'application/octet-stream';
            }

            public function visibility(string $path): string
            {
                return 'public';
            }

            /** @param array<string, mixed> $config */
            public function write(string $location, string $contents, array $config = []): void
            {
            }

            /** @param array<string, mixed> $config */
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

            /** @param array<string, mixed> $config */
            public function createDirectory(string $location, array $config = []): void
            {
            }

            /** @param array<string, mixed> $config */
            public function move(string $source, string $destination, array $config = []): void
            {
            }

            /** @param array<string, mixed> $config */
            public function copy(string $source, string $destination, array $config = []): void
            {
            }

            /** @param array<string, mixed> $config */
            public function publicUrl(string $path, array $config = []): string
            {
                return '';
            }

            /** @param array<string, mixed> $config */
            public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
            {
                return '';
            }

            /** @param array<string, mixed> $config */
            public function checksum(string $path, array $config = []): string
            {
                return '';
            }
        };

        $factory = new class($symlinkFs) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $urlGen = new class implements UrlGeneratorInterface {
            public function setContext(\Symfony\Component\Routing\RequestContext $context): void
            {
            }

            public function getContext(): \Symfony\Component\Routing\RequestContext
            {
                return new \Symfony\Component\Routing\RequestContext();
            }

            /** @param array<string, mixed> $parameters */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return 'https://example.test/share?' . http_build_query($parameters);
            }
        };

        $volumeRegistry = new VolumeRegistry($provider, $factory);
        $pathNormalizer = new PathNormalizer();
        $uriSigner = new UriSigner('share-audit-secret');
        $shareLinkService = new ShareLinkService($volumeRegistry, $pathNormalizer, $urlGen, $uriSigner);
        $expiresAt = new DateTimeImmutable('+5 minutes');
        $unsignedUrl = 'https://example.test/share?profile=default&volume=s3&path=escape.txt';
        // Symfony 6.4 UriSigner::sign() only accepts 1 arg; Symfony 7.1+ accepts optional $expiration
        $signedUrl = method_exists($uriSigner, 'verify')
            ? $uriSigner->sign($unsignedUrl, $expiresAt)
            : $uriSigner->sign($unsignedUrl . '&_expiration=' . $expiresAt->getTimestamp());

        $controller = new ShareController(
            configProvider: $provider,
            volumeRegistry: $volumeRegistry,
            pathNormalizer: $pathNormalizer,
            shareLinkService: $shareLinkService,
        );

        $request = Request::create($signedUrl, 'GET');

        $this->expectException(NotFoundHttpException::class);
        $controller($request);
    }

    public function testFileOperationsServiceCaseOnlySvgRenameUpdatesCasingAndSanitizesSvg(): void
    {
        $volDir = $this->tempDir . DIRECTORY_SEPARATOR . 'svg_vol';
        mkdir($volDir, 0775, true);
        $unsanitizedSvg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="10" height="10"/></svg>';
        file_put_contents($volDir . DIRECTORY_SEPARATOR . 'logo.SVG', $unsanitizedSvg);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $volDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $volDir]],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'upload_allow' => ['image/svg+xml'],
                    'naming' => [
                        'allow_extension_change' => true,
                        'apply_on_rename' => false,
                    ],
                    'security' => [
                        'voter_enabled' => false,
                        'sanitize_svg' => true,
                    ],
                ],
            ],
        );

        $volumeRegistry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $pathNormalizer = new PathNormalizer();
        $eventDispatcher = new EventDispatcher();
        $ops = new FileOperationsService(
            volumeRegistry: $volumeRegistry,
            pathNormalizer: $pathNormalizer,
            filenameNormalizer: new FilenameNormalizer(),
            trashManager: new TrashManager($volumeRegistry, $pathNormalizer, $eventDispatcher),
            metadataStorage: new NullMetadataStorage(),
            eventDispatcher: $eventDispatcher,
            fileSecurityGuard: new FileSecurityGuard(),
            authorizer: new FileManagerAuthorizer(null),
            svgSanitizer: new SvgSanitizer(),
        );

        $profile = $provider->getProfile('default');
        $renamed = $ops->rename($profile, 'logo.SVG', 'logo.svg', 'local');

        self::assertSame('logo.svg', $renamed);

        $entries = scandir($volDir);
        self::assertIsArray($entries);
        self::assertContains('logo.svg', $entries, 'Case-only SVG rename must update on-disk filename casing');
        self::assertNotContains('logo.SVG', $entries);

        $content = file_get_contents($volDir . DIRECTORY_SEPARATOR . 'logo.svg');
        self::assertIsString($content);
        self::assertStringNotContainsString('<script', $content, 'Case-only SVG rename must sanitize SVG payload');
        self::assertStringContainsString('<rect', $content);
    }

    public function testDeadCodeMethodsAreRemoved(): void
    {
        self::assertFalse((new ReflectionClass(StorageQuotaChecker::class))->hasMethod('peekCachedUsedBytesState'));
        self::assertFalse((new ReflectionClass(ThumbnailManager::class))->hasMethod('regenerate'));
        self::assertFalse((new ReflectionClass(ThumbnailManager::class))->hasMethod('purgeOrphans'));
        self::assertFalse((new ReflectionClass(UnicodeHelper::class))->hasMethod('compareNatural'));
        self::assertFalse((new ReflectionClass(FileOperationsService::class))->hasMethod('updateFolderMetadata'));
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

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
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
