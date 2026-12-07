<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use DateTimeImmutable;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Command\InstallSkillsCommand;
use LiveUX\FileManagerBundle\Command\TrashPurgeCommand;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\DependencyInjection\Compiler\DetectExternalVotersPass;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\EventListener\AuditLogListener;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\EventListener\ThumbnailCleanupListener;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

final class DeepAuditHardening2Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_deep2_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testDownloadControllerS3IfRangeMismatchFallsBackTo200Ok(): void
    {
        if (!class_exists(S3Client::class) || !class_exists(MockHandler::class) || !class_exists(Result::class)) {
            self::markTestSkipped('aws/aws-sdk-php is not installed.');
        }

        $s3BackingDir = $this->tempDir . DIRECTORY_SEPARATOR . 's3_backing';
        mkdir($s3BackingDir, 0775, true);
        file_put_contents($s3BackingDir . DIRECTORY_SEPARATOR . 'sample.txt', 'hello-world!');
        $fs = new Filesystem(new LocalFilesystemAdapter($s3BackingDir));

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $s3BackingDir],
            volumes: [
                's3vol' => [
                    'label' => 'S3 Volume',
                    'driver' => 'AwsS3',
                    'driver_options' => [
                        'bucket' => 'test-bucket',
                        'region' => 'us-east-1',
                        'prefix' => '',
                    ],
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['s3vol'],
                    'direct_download' => ['enabled' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('s3vol');

        $lastModifiedTs = 1700000000;
        $mockHandler = new MockHandler([
            new Result([
                'ContentLength' => 12,
                'ContentType' => 'text/plain',
                'LastModified' => (new DateTimeImmutable('@' . $lastModifiedTs)),
            ]),
            new Result([
                'ContentLength' => 12,
                'ContentType' => 'text/plain',
                'LastModified' => (new DateTimeImmutable('@' . $lastModifiedTs)),
            ]),
            new Result([
                'ContentLength' => 12,
                'ContentType' => 'text/plain',
                'LastModified' => (new DateTimeImmutable('@' . $lastModifiedTs)),
            ]),
        ]);

        $s3Client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $mockHandler,
        ]);

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $buildCacheKey = new ReflectionMethod(FlysystemStorageFactory::class, 'buildCacheKey');
        /** @var string $cacheKey */
        $cacheKey = $buildCacheKey->invoke($storageFactory, $volume);

        $instancesProp = new ReflectionProperty(FlysystemStorageFactory::class, 'instances');
        $instancesProp->setValue($storageFactory, [$cacheKey => $fs]);

        $contextsProp = new ReflectionProperty(FlysystemStorageFactory::class, 's3PresignContexts');
        $contextsProp->setValue($storageFactory, [
            $cacheKey => [
                'client' => $s3Client,
                'bucket' => 'test-bucket',
                'prefix' => '',
                'acl' => null,
            ],
        ]);

        $registry = new VolumeRegistry($provider, $storageFactory);
        $controller = new DownloadController(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            storageFactory: $storageFactory,
        );

        // 1) Stale ETag in If-Range must fall back to 200 OK (not 206 Partial Content).
        $staleEtagReq = Request::create('/download', 'GET', [
            'profile' => $profile->name,
            'volume' => 's3vol',
            'path' => 'sample.txt',
        ]);
        $staleEtagReq->headers->set('Range', 'bytes=0-3');
        $staleEtagReq->headers->set('If-Range', '"stale-etag-value"');

        $staleEtagResp = $controller($staleEtagReq);
        self::assertSame(Response::HTTP_OK, $staleEtagResp->getStatusCode());
        self::assertFalse($staleEtagResp->headers->has('Content-Range'));

        // 2) Stale HTTP-date in If-Range must fall back to 200 OK (not 206 Partial Content).
        $staleDateReq = Request::create('/download', 'GET', [
            'profile' => $profile->name,
            'volume' => 's3vol',
            'path' => 'sample.txt',
        ]);
        $staleDateReq->headers->set('Range', 'bytes=0-3');
        $staleDateReq->headers->set('If-Range', 'Wed, 01 Jan 2020 00:00:00 GMT');

        $staleDateResp = $controller($staleDateReq);
        self::assertSame(Response::HTTP_OK, $staleDateResp->getStatusCode());
        self::assertFalse($staleDateResp->headers->has('Content-Range'));

        // 3) Matching ETag in If-Range must honor the byte range with 206 Partial Content.
        $expectedEtag = trim((string) $staleEtagResp->getEtag(), '"');
        self::assertNotSame('', $expectedEtag);
        $matchingReq = Request::create('/download', 'GET', [
            'profile' => $profile->name,
            'volume' => 's3vol',
            'path' => 'sample.txt',
        ]);
        $matchingReq->headers->set('Range', 'bytes=0-3');
        $matchingReq->headers->set('If-Range', '"' . $expectedEtag . '"');

        $matchingResp = $controller($matchingReq);
        self::assertSame(Response::HTTP_PARTIAL_CONTENT, $matchingResp->getStatusCode());
        self::assertSame('bytes 0-3/12', $matchingResp->headers->get('Content-Range'));
    }

    public function testTrashPurgeCommandSharedTrashRetentionZeroVsOnePicksOne(): void
    {
        $sharedDir = $this->tempDir . DIRECTORY_SEPARATOR . 'shared_trash_vol';
        mkdir($sharedDir, 0775, true);
        file_put_contents($sharedDir . DIRECTORY_SEPARATOR . 'keepme.txt', 'important');

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $sharedDir],
            volumes: [
                'shared' => ['label' => 'Shared', 'driver' => 'LocalFileSystem', 'path' => $sharedDir],
            ],
            profiles: [
                'zero_retention' => [
                    'volumes' => ['shared'],
                    'trash' => ['enabled' => true, 'directory' => '.trash', 'retention_days' => 0],
                    'security' => ['voter_enabled' => false],
                ],
                'one_day_retention' => [
                    'volumes' => ['shared'],
                    'trash' => ['enabled' => true, 'directory' => '.trash', 'retention_days' => 1],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $pathNormalizer = new PathNormalizer();
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $trashManager = new TrashManager($registry, $pathNormalizer, new EventDispatcher());
        $scanner = new ProfileFileScanner($provider, $registry, $pathNormalizer);

        $trashManager->moveToTrash($provider->getProfile('one_day_retention'), 'keepme.txt', 'shared');
        self::assertCount(1, $trashManager->listTrash($provider->getProfile('one_day_retention'), 'shared'));

        $command = new TrashPurgeCommand($trashManager, $scanner);
        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Purged 0 expired item(s)', $tester->getDisplay());
        self::assertCount(1, $trashManager->listTrash($provider->getProfile('one_day_retention'), 'shared'));
    }

    public function testTrashManagerWithTrashLockUsesBoundedTwoHexCharStripedLockFile(): void
    {
        $volDir = $this->tempDir . DIRECTORY_SEPARATOR . 'lock_vol';
        mkdir($volDir, 0775, true);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $volDir],
            volumes: [
                'main' => ['label' => 'Main', 'driver' => 'LocalFileSystem', 'path' => $volDir],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['main'],
                    'trash' => ['enabled' => true, 'directory' => '.trash'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('main');
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $trashManager = new TrashManager($registry, new PathNormalizer(), new EventDispatcher());

        $scopeMethod = new ReflectionMethod(TrashManager::class, 'resolveTrashLockScope');
        /** @var string $lockScope */
        $lockScope = $scopeMethod->invoke($trashManager, $profile, $volume);
        $fullHash = hash('sha256', $lockScope);
        $expectedBucket = substr($fullHash, 0, 2);

        $lockDir = PrivateTempDirectory::resolve('liveux_fm_locks', true);
        self::assertNotNull($lockDir);

        $stripedLockPath = $lockDir . DIRECTORY_SEPARATOR . 'trash_' . $expectedBucket . '.lock';
        $unboundedLockPath = $lockDir . DIRECTORY_SEPARATOR . 'trash_' . $fullHash . '.lock';
        @unlink($unboundedLockPath);

        $withLockMethod = new ReflectionMethod(TrashManager::class, 'withTrashLock');
        $executed = $withLockMethod->invoke($trashManager, $profile, $volume, static fn (): bool => true);

        self::assertTrue($executed);
        self::assertFileExists($stripedLockPath);
        self::assertFileDoesNotExist($unboundedLockPath);
        self::assertMatchesRegularExpression('/^trash_[0-9a-f]{2}\.lock$/', basename($stripedLockPath));
    }

    public function testZipArchiveServiceExtractClosesHandleAndUnlinksTempArchiveWhenListenerThrows(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('ext-zip is not available.');
        }

        $volDir = $this->tempDir . DIRECTORY_SEPARATOR . 'zip_vol';
        mkdir($volDir, 0775, true);

        $zipPath = $volDir . DIRECTORY_SEPARATOR . 'bundle.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('hello.txt', 'hello from archive');
        $zip->close();

        $fs = new Filesystem(new LocalFilesystemAdapter($volDir));
        // Custom StorageFactoryInterface returning a non-Local driver volume forces ZipArchiveService
        // to stage the archive into a PrivateTempDirectory work file ($cleanupArchiveTemp = true).
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $volDir],
            volumes: [
                'remote' => [
                    'label' => 'Remote',
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'b', 'region' => 'us-east-1'],
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['remote'],
                    'allowed_extensions' => ['txt', 'zip'],
                    'zip' => ['enabled' => true, 'allow_extract' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $customFactory = new class($fs) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(FileUploadedEvent::class, static function (): void {
            throw new RuntimeException('Listener failure during extract');
        });

        $registry = new VolumeRegistry($provider, $customFactory);
        $zipService = new ZipArchiveService(
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            eventDispatcher: $dispatcher,
        );

        $workDir = PrivateTempDirectory::resolve('liveux_fm_work', true);
        self::assertNotNull($workDir);
        $beforeFiles = glob($workDir . DIRECTORY_SEPARATOR . 'liveux_fm_unzip_*') ?: [];

        $caught = false;
        try {
            $zipService->extractArchive($provider->getProfile('default'), 'bundle.zip', 'out', 'remote');
        } catch (RuntimeException $e) {
            $caught = $e->getMessage() === 'Listener failure during extract';
        }

        self::assertTrue($caught, 'Expected throwing event listener exception to propagate.');

        $afterFiles = glob($workDir . DIRECTORY_SEPARATOR . 'liveux_fm_unzip_*') ?: [];
        $leaked = array_diff($afterFiles, $beforeFiles);
        self::assertSame([], $leaked, 'Temp archive file must be closed and unlinked before dispatching events.');
    }

    public function testInstallSkillsCommandRejectsSymlinkedOrEscapedTargets(): void
    {
        $projectDir = $this->tempDir . DIRECTORY_SEPARATOR . 'project';
        $externalDir = $this->tempDir . DIRECTORY_SEPARATOR . 'external_target';
        mkdir($projectDir, 0775, true);
        mkdir($externalDir, 0775, true);
        file_put_contents($externalDir . DIRECTORY_SEPARATOR . 'sentinel.txt', 'do-not-delete');

        $skillsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'bundle_skills';
        mkdir($skillsDir . DIRECTORY_SEPARATOR . 'demo-skill', 0775, true);
        file_put_contents($skillsDir . DIRECTORY_SEPARATOR . 'demo-skill' . DIRECTORY_SEPARATOR . 'SKILL.md', '# Demo');

        $command = new InstallSkillsCommand($skillsDir, $projectDir);

        // 1) Traversal outside project root via --dir is rejected.
        $tester = new CommandTester($command);
        $exitCode = $tester->execute([
            '--dir' => '../external_target',
        ]);
        self::assertSame(Command::FAILURE, $exitCode);

        // 2) Redirected ancestor (NTFS directory junction on Windows or symlink on POSIX) is rejected.
        $linkPath = $projectDir . DIRECTORY_SEPARATOR . '.agents';
        $linkCreated = false;
        if (\PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf('cmd /c mklink /J %s %s >NUL 2>&1', escapeshellarg($linkPath), escapeshellarg($externalDir));
            exec($cmd, $out, $rc);
            $linkCreated = $rc === 0 && (file_exists($linkPath) || is_dir($linkPath));
        } else {
            $linkCreated = @symlink($externalDir, $linkPath);
        }

        if ($linkCreated) {
            try {
                $assertMethod = new ReflectionMethod(InstallSkillsCommand::class, 'assertNoSymlinkedAncestors');
                $rejected = false;
                try {
                    $assertMethod->invoke($command, $linkPath . DIRECTORY_SEPARATOR . 'skills');
                } catch (RuntimeException) {
                    $rejected = true;
                }
                self::assertTrue($rejected, 'Redirected/symlinked ancestor must be rejected.');

                // 3) removePath() on a junction/symlink must remove ONLY the link, never its external target contents.
                $removeMethod = new ReflectionMethod(InstallSkillsCommand::class, 'removePath');
                $removeMethod->invoke($command, $linkPath);

                clearstatcache(true, $linkPath);
                self::assertFalse(file_exists($linkPath) || is_link($linkPath));
                self::assertFileExists($externalDir . DIRECTORY_SEPARATOR . 'sentinel.txt');
            } finally {
                if (is_link($linkPath)) {
                    @unlink($linkPath);
                } elseif (is_dir($linkPath)) {
                    @rmdir($linkPath);
                }
            }
        }
    }

    public function testDeadMethodsAreRemoved(): void
    {
        // @phpstan-ignore function.impossibleType
        self::assertFalse(method_exists(ProfileFileScanner::class, 'scanRasterImages'));
        // @phpstan-ignore function.impossibleType
        self::assertFalse(method_exists(ProfileFileScanner::class, 'scanStorageSummaryWithImages'));
    }

    public function testDetectExternalVotersPassNullPreservingCacheAndEnvPlaceholders(): void
    {
        $pass = new DetectExternalVotersPass();

        // 1) defaults.cache.enabled=false with profile cache.enabled=null MUST prune CacheInvalidationListener
        $cb1 = new ContainerBuilder();
        $cb1->setDefinition(YamlConfigProvider::class, new Definition(YamlConfigProvider::class));
        $cb1->setAlias(ConfigProviderInterface::class, YamlConfigProvider::class);
        $cb1->setParameter('liveux_file_manager.defaults', ['cache' => ['enabled' => false]]);
        $cb1->setParameter('liveux_file_manager.profiles', ['default' => ['cache' => ['enabled' => null]]]);
        $cb1->setDefinition(CacheInvalidationListener::class, (new Definition(CacheInvalidationListener::class))->addTag('kernel.event_subscriber'));
        $pass->process($cb1);
        self::assertFalse($cb1->getDefinition(CacheInvalidationListener::class)->hasTag('kernel.event_subscriber'));

        // 2) %env(bool:...)% placeholder strings MUST NOT prune subscribers at compile time
        $cb2 = new ContainerBuilder();
        $cb2->setDefinition(YamlConfigProvider::class, new Definition(YamlConfigProvider::class));
        $cb2->setAlias(ConfigProviderInterface::class, YamlConfigProvider::class);
        $cb2->setParameter('liveux_file_manager.audit_log_enabled', 'env_abc123_AUDIT');
        $cb2->setParameter('liveux_file_manager.defaults', [
            'metadata' => ['enabled' => 'env_abc123_META', 'driver' => 'json_file'],
            'thumbnail' => ['enabled' => 'env_abc123_THUMB', 'driver' => 'auto'],
            'cache' => ['enabled' => 'env_abc123_CACHE'],
        ]);
        $cb2->setParameter('liveux_file_manager.profiles', ['default' => []]);
        foreach ([AuditLogListener::class, MetadataSyncListener::class, ThumbnailCleanupListener::class, CacheInvalidationListener::class] as $cls) {
            $cb2->setDefinition($cls, (new Definition($cls))->addTag('kernel.event_subscriber'));
        }
        $pass->process($cb2);
        foreach ([AuditLogListener::class, MetadataSyncListener::class, ThumbnailCleanupListener::class, CacheInvalidationListener::class] as $cls) {
            self::assertTrue($cb2->getDefinition($cls)->hasTag('kernel.event_subscriber'), $cls . ' must not be pruned when configured via %env(...)%');
        }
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
                if (!@unlink($path) && is_dir($path)) {
                    @rmdir($path);
                }
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
