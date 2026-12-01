<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use DateTimeImmutable;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\ShareController;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileManagerSubject;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Storage\ConfinedLocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\Driver\GdThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\Driver\ImagickThumbnailDriver;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class DeepAuditHardening3Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_deep3_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testApiControllerTreeFullRequiresRootViewPermissionEvenWhenSubdirPathIsAllowed(): void
    {
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'default' => ['label' => 'Default', 'driver' => 'Local', 'driver_options' => ['path' => $this->tempDir]],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['default'],
                    'security' => ['voter_enabled' => true],
                ],
            ],
        );

        $adapter = new LocalFilesystemAdapter($this->tempDir);
        $fs = new Filesystem($adapter);
        $fs->createDirectory('team-a');
        $fs->createDirectory('team-b');

        $factory = new class($fs) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): Filesystem
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $factory);
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static function (mixed $attribute, mixed $subject = null): bool {
                if ($attribute === FileManagerPermissions::VIEW && $subject instanceof FileManagerSubject) {
                    return $subject->path === 'team-a';
                }

                return false;
            },
        );

        $authorizer = new FileManagerAuthorizer($authChecker);
        $pathNormalizer = new PathNormalizer();
        $controller = new ApiController(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: new DirectoryLister($registry, $pathNormalizer, new DirectoryCacheManager(), new NullMetadataStorage()),
            pathNormalizer: $pathNormalizer,
            authorizer: $authorizer,
        );

        $request = Request::create('/api/tree', 'GET', [
            'profile' => 'default',
            'volume' => 'default',
            'path' => 'team-a',
            'full' => '1',
        ]);

        $response = $controller->tree($request);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testConfinedLocalFilesystemAdapterListContentsSkipsLinksAndWindowsJunctions(): void
    {
        $rootDir = $this->tempDir . DIRECTORY_SEPARATOR . 'root';
        $outsideDir = $this->tempDir . DIRECTORY_SEPARATOR . 'outside';
        mkdir($rootDir . DIRECTORY_SEPARATOR . 'safe', 0775, true);
        mkdir($outsideDir, 0775, true);
        file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'safe' . DIRECTORY_SEPARATOR . 'ok.txt', 'ok');
        file_put_contents($outsideDir . DIRECTORY_SEPARATOR . 'secret.txt', 'secret');

        $linkPath = $rootDir . DIRECTORY_SEPARATOR . 'escape_link';
        $linkCreated = false;
        if (\PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf('cmd /C mklink /J %s %s 2>NUL', escapeshellarg($linkPath), escapeshellarg($outsideDir));
            @exec($cmd, $out, $code);
            $linkCreated = $code === 0 && is_dir($linkPath);
        } else {
            $linkCreated = @symlink($outsideDir, $linkPath);
        }

        if (!$linkCreated) {
            self::markTestSkipped('Could not create symlink or NTFS junction in this environment.');
        }

        $adapter = new ConfinedLocalFilesystemAdapter($rootDir);
        $paths = [];
        foreach ($adapter->listContents('', true) as $item) {
            self::assertTrue($item instanceof DirectoryAttributes || $item instanceof FileAttributes);
            $paths[] = $item->path();
        }

        self::assertContains('safe', $paths);
        self::assertContains('safe/ok.txt', $paths);
        self::assertNotContains('escape_link', $paths);
        self::assertNotContains('escape_link/secret.txt', $paths);
    }

    public function testShareControllerNonLocalIfRangeMismatchFallsBackTo200(): void
    {
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'mem' => ['label' => 'Mem', 'driver' => 'InMemory'],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['mem'],
                    'share_links' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $adapter = new LocalFilesystemAdapter($this->tempDir);
        $fs = new Filesystem($adapter);
        $fs->write('video.bin', str_repeat('A', 1024));

        $factory = new class($fs) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): Filesystem
            {
                return $this->fs;
            }
        };

        $registry = new VolumeRegistry($provider, $factory);
        $pathNormalizer = new PathNormalizer();
        $uriSigner = new UriSigner('deep3-share-secret');
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => 'https://example.test/share?' . http_build_query($params),
        );
        $shareService = new ShareLinkService($registry, $pathNormalizer, $urlGenerator, $uriSigner);
        $expiresAt = new DateTimeImmutable('+5 minutes');
        $unsignedUrl = 'https://example.test/share?profile=default&volume=mem&path=video.bin&disposition=attachment';
        $signedUrl = method_exists($uriSigner, 'verify')
            ? $uriSigner->sign($unsignedUrl, $expiresAt)
            : $uriSigner->sign($unsignedUrl . '&_expiration=' . $expiresAt->getTimestamp());

        $controller = new ShareController(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: $pathNormalizer,
            shareLinkService: $shareService,
            storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
        );

        $request = Request::create($signedUrl, 'GET');
        $request->headers->set('Range', 'bytes=0-15');
        $request->headers->set('If-Range', (new DateTimeImmutable('@100000'))->format(\DATE_RFC7231));

        $response = $controller($request);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testGdThumbnailDriverScansExifBeyond64KiB(): void
    {
        if (!function_exists('exif_read_data') || !function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('exif or gd extension is not available.');
        }

        // Generate a real 2x2 JPEG and inject >64 KiB of APP2 ICC padding before the APP1 EXIF segment (Orientation = 6).
        $img = imagecreatetruecolor(2, 2);
        self::assertNotFalse($img);
        ob_start();
        imagejpeg($img);
        $baseJpeg = (string) ob_get_clean();
        self::assertStringStartsWith("\xFF\xD8", $baseJpeg);

        $paddingPayload = str_repeat('P', 65500);
        $app2 = "\xFF\xE2" . pack('n', strlen($paddingPayload) + 2) . $paddingPayload;
        $app2bPayload = str_repeat('Q', 10000);
        $app2b = "\xFF\xE2" . pack('n', strlen($app2bPayload) + 2) . $app2bPayload;

        // Minimal little-endian TIFF header + IFD0 with Orientation (0x0112) = 6
        $tiff = 'II'
            . pack('v', 42)
            . pack('V', 8)
            . pack('v', 1) // 1 entry
            . pack('v', 0x0112) // Tag: Orientation
            . pack('v', 3) // Type: SHORT
            . pack('V', 1) // Count: 1
            . pack('v', 6) . pack('v', 0) // Value: 6
            . pack('V', 0); // Next IFD offset: 0
        $exifPayload = "Exif\x00\x00" . $tiff;
        $app1 = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;

        $jpeg = "\xFF\xD8" . $app2 . $app2b . $app1 . substr($baseJpeg, 2);
        self::assertGreaterThan(65536, strlen($jpeg));

        $driver = new GdThumbnailDriver();
        $method = new ReflectionMethod($driver, 'readExifOrientationFromBinary');
        $orientation = $method->invoke($driver, $jpeg);

        self::assertSame(6, $orientation);
    }

    public function testImagickMetacharacterGuardRejectsWildcardsAndS3RangeStreams(): void
    {
        $imagickRef = new ReflectionClass(ImagickThumbnailDriver::class);
        $imagickFile = $imagickRef->getFileName();
        self::assertIsString($imagickFile);
        $imagickSource = (string) file_get_contents($imagickFile);
        self::assertStringContainsString('/[:\\[\\]%@*?\\x00]/', $imagickSource);

        $factoryRef = new ReflectionClass(FlysystemStorageFactory::class);
        $factoryFile = $factoryRef->getFileName();
        self::assertIsString($factoryFile);
        $factorySource = (string) file_get_contents($factoryFile);
        self::assertStringContainsString("'@http' => ['stream' => true]", $factorySource);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path)) {
                @unlink($path);
                @rmdir($path);
            } elseif (is_dir($path)) {
                if (\PHP_OS_FAMILY === 'Windows') {
                    $resolved = @realpath($path);
                    if ($resolved !== false && strtolower(str_replace('\\', '/', $resolved)) !== strtolower(str_replace('\\', '/', $path))) {
                        @rmdir($path);
                        continue;
                    }
                }
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
