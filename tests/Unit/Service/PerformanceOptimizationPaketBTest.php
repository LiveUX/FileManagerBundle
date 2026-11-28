<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use Doctrine\DBAL\DriverManager;
use LiveUX\FileManagerBundle\Bridge\Doctrine\DoctrineDbalMetadataStorage;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use LiveUX\FileManagerBundle\Service\AssetUsageGuardService;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Usage\AssetUsageCheckerInterface;
use LiveUX\FileManagerBundle\Usage\AssetUsageReference;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class PerformanceOptimizationPaketBTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_pb_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testDuplicateDetectorIncrementalSizeIndexAvoidsFullRescanOnSequentialUploads(): void
    {
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'existing.txt', 'hello world');
        $provider = $this->createConfigProvider();
        $profile = $provider->getProfile('default');
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $volume = $registry->getVolumeForProfile($profile, 'local');
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());
        $detector = new DuplicateDetector($registry, $normalizer, $cache);
        $listener = new CacheInvalidationListener($cache, $normalizer, $provider, $registry, null, $detector);

        // Warm initial __sha256__ size index
        $snap1 = $detector->snapshotSizeIndex($profile, 'local');
        self::assertArrayHasKey(11, $snap1);

        // Simulate upload of a new 7-byte file + incremental update + FileUploadedEvent
        $canonical = $normalizer->buildCanonicalKey($volume, 'second.txt', $profile->basePath);
        $detector->recordUploadedFile($profile, 'local', 'second.txt', 7, $canonical);
        $listener->onMutate(new FileUploadedEvent($profile, $volume, 'second.txt', $canonical, 7, 'text/plain'));

        // Warm __sha256__ cache MUST still be hit and include both 11-byte and 7-byte entries without rescanning
        $indexKey = $normalizer->buildCanonicalKey($volume, '__sha256__', $profile->basePath);
        $scope = $cache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volume, '', $profile->basePath));
        $peeked = $cache->peek($profile, $indexKey, $scope);
        self::assertTrue($peeked['hit']);
        self::assertSame(['existing.txt'], $peeked['data']['sizes'][11] ?? null);
        self::assertSame(['second.txt'], $peeked['data']['sizes'][7] ?? null);
    }

    public function testAssetUsageGuardUsesKnownIsFolderMapAndBreaksImmediatelyWhenTruncated(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'usage_guard' => ['enabled' => true, 'policy' => 'warn', 'max_references' => 2],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $profile = $provider->getProfile('default');
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));

        $calls = 0;
        $checker = new class($calls) implements AssetUsageCheckerInterface {
            public function __construct(private int &$calls)
            {
            }

            /**
             * @return list<AssetUsageReference>
             */
            public function findUsages(ProfileConfig $profile, VolumeConfig $volume, string $path, bool $isFolder = false): array
            {
                ++$this->calls;

                return [
                    new AssetUsageReference('Ref A ' . $path, 'Product', '/edit/1', '1'),
                    new AssetUsageReference('Ref B ' . $path, 'Product', '/edit/2', '2'),
                    new AssetUsageReference('Ref C ' . $path, 'Product', '/edit/3', '3'),
                ];
            }
        };

        $guard = new AssetUsageGuardService($registry, new PathNormalizer(), new FileSecurityGuard(), [$checker]);
        $report = $guard->inspectPaths(
            $profile,
            ['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg'],
            'local',
            ['a.jpg' => false, 'b.jpg' => false, 'c.jpg' => false, 'd.jpg' => false],
        );

        self::assertTrue($report['truncated']);
        self::assertSame(2, $report['totalUsages']);
        self::assertSame(1, $calls, 'Usage guard must break immediately after reaching max_references truncation');
    }

    public function testQuotaDetailedBreakdownShortCircuitsVotersAndWarmsQuotaCache(): void
    {
        for ($i = 1; $i <= 20; ++$i) {
            file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . sprintf('file_%02d.bin', $i), str_repeat('x', $i * 100));
        }

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'storage_quota' => '10M',
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'security' => ['voter_enabled' => true],
                ],
            ],
        );
        $profile = $provider->getProfile('default');
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $volume = $registry->getVolumeForProfile($profile, 'local');
        $normalizer = new PathNormalizer();
        $cache = new DirectoryCacheManager(new ArrayAdapter());

        $voterCalls = 0;
        $auth = $this->createStub(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->willReturnCallback(static function () use (&$voterCalls): bool {
            ++$voterCalls;

            return true;
        });

        $checker = new StorageQuotaChecker($registry, $normalizer, $cache, new FileSecurityGuard(), $auth);
        $breakdown = $checker->getDetailedBreakdown($profile, 'local');

        self::assertCount(6, $breakdown['largestFiles']);
        // 1 folder ("") + 6 files = 7 voter checks (well under 20+ full filter scans)
        self::assertLessThanOrEqual(8, $voterCalls);

        // `__quota__` cache must also be warm immediately after detailed breakdown
        $quotaKey = $normalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
        $scope = $cache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($volume, '', $profile->basePath));
        $peek = $cache->peek($profile, $quotaKey, $scope);
        self::assertTrue($peek['hit']);
        self::assertSame(21000, $peek['data']['bytes'] ?? null);
    }

    public function testSvgSanitizerFastPathPreservesSecurityBlocksAndAllowsPlainPresentationValues(): void
    {
        $sanitizer = new SvgSanitizer();
        $safeSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">'
            . '<path fill="#2563eb" stroke="currentColor" stroke-linecap="round" d="M2 2h20v20H2z"/>'
            . '</svg>';
        $cleaned = $sanitizer->sanitize($safeSvg);
        self::assertStringContainsString('fill="#2563eb"', $cleaned);
        self::assertStringContainsString('stroke="currentColor"', $cleaned);

        $hostileSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">'
            . '<path fill="url(https://evil.example/x.svg#p)" style="background: \\75 rl(https://evil.example/y)" d="M0 0h10v10H0z"/>'
            . '</svg>';
        $cleanedHostile = $sanitizer->sanitize($hostileSvg);
        self::assertStringNotContainsString('evil.example', $cleanedHostile);
    }

    public function testDoctrineDbalMetadataStorageBatchedSaveManyAndDeleteManyAndTrashReset(): void
    {
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalMetadataStorage($conn, 'default', 'liveux_fm_meta_pb', true);

        $batch = [];
        for ($i = 1; $i <= 35; ++$i) {
            $batch['local::dir/item_' . $i] = new FolderMetadata(color: '#2563eb', title: 'Item ' . $i);
        }
        $storage->saveMany($batch);
        self::assertCount(35, $storage->all());

        // Overwrite existing via batched ON CONFLICT DO UPDATE + delete 30 keys in chunked OR query
        $storage->saveMany([
            'local::dir/item_1' => new FolderMetadata(color: '#16a34a', title: 'Updated 1'),
            'local::dir/item_2' => new FolderMetadata(), // empty deletes row
        ]);
        self::assertSame('#16a34a', $storage->get('local::dir/item_1')->color);
        self::assertTrue($storage->get('local::dir/item_2')->isEmpty());

        $toDelete = [];
        for ($i = 3; $i <= 32; ++$i) {
            $toDelete[] = 'local::dir/item_' . $i;
        }
        $storage->deleteMany($toDelete);
        self::assertCount(4, $storage->all());

        // TrashManager implements ResetInterface cleanly
        $provider = $this->createConfigProvider();
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $trash = new TrashManager($registry, new PathNormalizer(), new EventDispatcher());
        $trash->reset();
        self::assertTrue(true);
    }

    private function createConfigProvider(): YamlConfigProvider
    {
        return new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'duplicate_detection' => ['enabled' => true, 'policy' => 'warn'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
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
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        @rmdir($dir);
    }
}
