<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use Doctrine\DBAL\DriverManager;
use LiveUX\FileManagerBundle\Bridge\Doctrine\DoctrineDbalMetadataStorage;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Event\ItemMovedEvent;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

final class PerformanceOptimizationPaket2Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_p2_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testDirectoryCacheManagerInvalidateBatchAndStampedeSafeRemember(): void
    {
        $provider = $this->createConfigProvider();
        $profile = $provider->getProfile('default');

        // 1. Tag-aware pool: invalidateBatch invalidates all dirs/scopes/profiles in one flush
        $tagAdapter = new TagAwareAdapter(new ArrayAdapter());
        $tagCache = new DirectoryCacheManager($tagAdapter);
        $tagCache->putMany($profile, [
            'local::dirA' => [['name' => 'a.txt']],
            'local::dirB' => [['name' => 'b.txt']],
            'local::dirC' => [['name' => 'c.txt']],
        ]);

        $epochBefore = $tagCache->getInvalidationEpoch();
        $tagCache->invalidateBatch(['local::dirA', 'local::dirB', 'local::dirA']);
        self::assertSame($epochBefore + 1, $tagCache->getInvalidationEpoch());
        self::assertFalse($tagCache->peek($profile, 'local::dirA')['hit']);
        self::assertFalse($tagCache->peek($profile, 'local::dirB')['hit']);
        self::assertTrue($tagCache->peek($profile, 'local::dirC')['hit']);

        // 2. Generation-based pool (ArrayAdapter implements CacheInterface): stampede-safe remember + batch bump
        $genPool = new ArrayAdapter();
        $genCache = new DirectoryCacheManager($genPool);
        $calls = 0;
        $first = $genCache->remember($profile, 'local::alpha', static function () use (&$calls): array {
            ++$calls;

            return ['v' => 1];
        });
        $second = $genCache->remember($profile, 'local::alpha', static function () use (&$calls): array {
            ++$calls;

            return ['v' => 2];
        });
        self::assertSame(['v' => 1], $first['data']);
        self::assertFalse($first['hit']);
        self::assertSame(['v' => 1], $second['data']);
        self::assertTrue($second['hit']);
        self::assertSame(1, $calls);

        $genCache->put($profile, 'local::beta', ['v' => 10]);
        $genCache->put($profile, 'local::gamma', ['v' => 20]);
        $genCache->invalidateBatch(['local::alpha', 'local::beta']);
        self::assertFalse($genCache->peek($profile, 'local::alpha')['hit']);
        self::assertFalse($genCache->peek($profile, 'local::beta')['hit']);
        self::assertTrue($genCache->peek($profile, 'local::gamma')['hit']);
    }

    public function testStorageQuotaCheckerUsesDirectoryCollisionScopeOnlyWhenQuotaDisabled(): void
    {
        $normalizer = new PathNormalizer();
        $heldLocksProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldLocks');

        $captureLockPath = static function () use ($heldLocksProp): string {
            /** @var array<string, int> $held */
            $held = $heldLocksProp->getValue();
            $keys = array_keys($held);
            self::assertCount(1, $keys);

            return (string) $keys[0];
        };

        // Quota disabled + forceLock + collisionScope -> distinct per-directory OS lock files
        $unlimitedProvider = $this->createConfigProvider(null);
        $unlimitedProfile = $unlimitedProvider->getProfile('default');
        $unlimitedRegistry = new VolumeRegistry($unlimitedProvider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $unlimitedChecker = new StorageQuotaChecker($unlimitedRegistry, $normalizer, new DirectoryCacheManager(new ArrayAdapter()));

        $dirLocks = [];
        foreach (['folder/a', 'folder/b', 'folder/c', 'folder/d'] as $dirScope) {
            $dirLocks[] = $unlimitedChecker->withQuotaLock($unlimitedProfile, 'local', $captureLockPath, true, $dirScope);
        }
        self::assertStringStartsWith('dir_', $dirLocks[0]);
        self::assertGreaterThan(1, count(array_unique($dirLocks)), 'Distinct directories should lock independently when quota is disabled.');

        // Quota enabled + collisionScope -> still uses whole-volume OS lock file for TOCTOU safety
        $quotaProvider = $this->createConfigProvider('10M');
        $quotaProfile = $quotaProvider->getProfile('default');
        $quotaRegistry = new VolumeRegistry($quotaProvider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $quotaChecker = new StorageQuotaChecker($quotaRegistry, $normalizer, new DirectoryCacheManager(new ArrayAdapter()));

        $quotaLockA = $quotaChecker->withQuotaLock($quotaProfile, 'local', $captureLockPath, true, 'folder/a');
        $quotaLockB = $quotaChecker->withQuotaLock($quotaProfile, 'local', $captureLockPath, true, 'folder/b');
        self::assertSame($quotaLockA, $quotaLockB, 'Volume-wide quota enforcement must serialize across directories on the same volume.');
    }

    public function testMetadataStorageDeleteManyInJsonAndDoctrineDbal(): void
    {
        // JSON storage deleteMany removes exact keys + nested children in one save
        $jsonPath = $this->tempDir . DIRECTORY_SEPARATOR . 'meta.json';
        $jsonStorage = new JsonFileMetadataStorage($jsonPath);
        $jsonStorage->save('local::a', new FolderMetadata(color: '#111111'));
        $jsonStorage->save('local::a/child.jpg', new FolderMetadata(alt: 'child'));
        $jsonStorage->save('local::b.jpg', new FolderMetadata(alt: 'b'));
        $jsonStorage->save('local::keep.jpg', new FolderMetadata(alt: 'keep'));

        $jsonStorage->deleteMany(['local::a', 'local::b.jpg']);

        $reloadedJson = new JsonFileMetadataStorage($jsonPath);
        self::assertTrue($reloadedJson->get('local::a')->isEmpty());
        self::assertTrue($reloadedJson->get('local::a/child.jpg')->isEmpty());
        self::assertTrue($reloadedJson->get('local::b.jpg')->isEmpty());
        self::assertSame('keep', $reloadedJson->get('local::keep.jpg')->alt);

        // DBAL storage deleteMany removes exact keys + nested children in one transaction
        if (class_exists(DriverManager::class) && extension_loaded('pdo_sqlite')) {
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbalStorage = new DoctrineDbalMetadataStorage($conn, 'default', 'liveux_fm_p2_meta');
            $dbalStorage->save('local::a', new FolderMetadata(color: '#222222'));
            $dbalStorage->save('local::a/child.jpg', new FolderMetadata(alt: 'child'));
            $dbalStorage->save('local::b.jpg', new FolderMetadata(alt: 'b'));
            $dbalStorage->save('local::keep.jpg', new FolderMetadata(alt: 'keep'));

            $dbalStorage->deleteMany(['local::a', 'local::b.jpg']);

            $reloadedDbal = new DoctrineDbalMetadataStorage($conn, 'default', 'liveux_fm_p2_meta');
            self::assertTrue($reloadedDbal->get('local::a')->isEmpty());
            self::assertTrue($reloadedDbal->get('local::a/child.jpg')->isEmpty());
            self::assertTrue($reloadedDbal->get('local::b.jpg')->isEmpty());
            self::assertSame('keep', $reloadedDbal->get('local::keep.jpg')->alt);
        }
    }

    public function testDirectoryListerPreloadsMetadataOnlyForSlicedPage(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            file_put_contents(
                $this->tempDir . DIRECTORY_SEPARATOR . sprintf('file_%02d.txt', $i),
                'content-' . $i,
            );
        }

        /** @var list<list<string>> $preloadedBatches */
        $preloadedBatches = [];
        $spyMetadata = new class($preloadedBatches) implements FolderMetadataStorageInterface {
            /** @var list<list<string>> */
            private array $batches;

            /** @param list<list<string>> $batches */
            public function __construct(array &$batches)
            {
                $this->batches = &$batches;
            }

            public function get(string $canonicalKey): FolderMetadata
            {
                return new FolderMetadata();
            }

            public function save(string $canonicalKey, FolderMetadata $metadata): void
            {
            }

            public function delete(string $canonicalKey): void
            {
            }

            public function relocatePrefix(string $oldPrefix, string $newPrefix): void
            {
            }

            public function copyPrefix(string $sourcePrefix, string $targetPrefix): void
            {
            }

            public function getByPrefix(string $prefix): array
            {
                return [];
            }

            public function all(): array
            {
                return [];
            }

            public function preload(array $canonicalKeys): void
            {
                $this->batches[] = array_values($canonicalKeys);
            }
        };

        $provider = $this->createConfigProvider();
        $profile = $provider->getProfile('default');
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
        $lister = new DirectoryLister(
            $registry,
            new PathNormalizer(),
            new DirectoryCacheManager(new ArrayAdapter()),
            $spyMetadata,
            new FileSecurityGuard(),
        );

        $result = $lister->list($profile, 'local', '', 2, 5, 'all', '', 'name', 'asc');
        self::assertSame(25, $result->total);
        self::assertCount(5, $result->items);
        self::assertSame('file_06.txt', $result->items[0]->name);
        self::assertSame('file_10.txt', $result->items[4]->name);
        self::assertCount(1, $preloadedBatches);
        self::assertCount(5, $preloadedBatches[0], 'Metadata preload must only request keys for the sliced page (5), not all 25 directory entries.');
    }

    public function testMetadataSyncListenerUsesPreScannedChildPathsWithoutRescanning(): void
    {
        $provider = $this->createConfigProvider();
        $profile = $provider->getProfile('default');
        $volume = $provider->getVolume('local');
        $normalizer = new PathNormalizer();

        $jsonPath = $this->tempDir . DIRECTORY_SEPARATOR . 'sync_meta.json';
        $storage = new JsonFileMetadataStorage($jsonPath);
        $srcFolderKey = $normalizer->buildCanonicalKey($volume, 'src_dir', $profile->basePath);
        $srcAllowedFileKey = $normalizer->buildCanonicalKey($volume, 'src_dir/ok.txt', $profile->basePath);
        $srcSkippedFileKey = $normalizer->buildCanonicalKey($volume, 'src_dir/skipped.txt', $profile->basePath);

        $storage->save($srcFolderKey, new FolderMetadata(color: '#2563eb'));
        $storage->save($srcAllowedFileKey, new FolderMetadata(alt: 'copied-alt'));
        $storage->save($srcSkippedFileKey, new FolderMetadata(alt: 'skipped-alt'));

        // Notice: `dst_dir` does NOT even exist on disk and VolumeRegistry is null!
        // Because `$childPaths` is provided on the event, MetadataSyncListener filters purely from it.
        $listener = new MetadataSyncListener($storage, null, null);
        $dstFolderKey = $normalizer->buildCanonicalKey($volume, 'dst_dir', $profile->basePath);
        $listener->onItemMoved(new ItemMovedEvent(
            $profile,
            $volume,
            'src_dir',
            $srcFolderKey,
            $volume,
            'dst_dir',
            $dstFolderKey,
            true,
            true,
            ['dst_dir/ok.txt'],
        ));

        self::assertSame('#2563eb', $storage->get($dstFolderKey)->color);
        self::assertSame('copied-alt', $storage->get($normalizer->buildCanonicalKey($volume, 'dst_dir/ok.txt', $profile->basePath))->alt);
        self::assertTrue($storage->get($normalizer->buildCanonicalKey($volume, 'dst_dir/skipped.txt', $profile->basePath))->isEmpty());
    }

    public function testAsciiFastPathSecurityAndUnicodeHelperParity(): void
    {
        self::assertTrue(UnicodeHelper::isPrintableAscii('simple/path/photo_01.jpg'));
        self::assertFalse(UnicodeHelper::isPrintableAscii("bad\x00null.txt"));
        self::assertFalse(UnicodeHelper::isPrintableAscii("tab\tchar.txt"));
        self::assertFalse(UnicodeHelper::isPrintableAscii('türkçe_dosya.pdf'));

        $k1 = UnicodeHelper::getSortKey('alpha', 'en');
        $k2 = UnicodeHelper::getSortKey('beta', 'en');
        self::assertLessThan(0, strcmp($k1, $k2));

        $normalizer = new PathNormalizer();
        self::assertSame('docs/2026/report.pdf', $normalizer->normalize('docs/2026/report.pdf'));

        $provider = $this->createConfigProvider();
        $profile = $provider->getProfile('default');
        $guard = new FileSecurityGuard();

        // Valid ASCII path passes fast-path
        $guard->assertAccessiblePath('docs/2026/report.pdf', $profile);

        // Windows reserved device name blocked on ASCII fast-path
        try {
            $normalizer->normalize('docs/CON.txt');
            self::fail('Expected InvalidPathException for Windows reserved name CON.txt');
        } catch (InvalidPathException) {
            $this->addToAssertionCount(1);
        }

        // ASCII space-spoofed trash directory `. trash` MUST still be blocked
        try {
            $guard->assertAccessiblePath('. trash/secret.txt', $profile);
            self::fail('Expected InvalidPathException for space-spoofed . trash path');
        } catch (InvalidPathException) {
            $this->addToAssertionCount(1);
        }

        // Leading dotfile blocked
        try {
            $guard->assertAccessiblePath('docs/.env', $profile);
            self::fail('Expected InvalidPathException for dotfile');
        } catch (InvalidPathException) {
            $this->addToAssertionCount(1);
        }
    }

    private function createConfigProvider(?string $storageQuota = null): YamlConfigProvider
    {
        $profileDef = [
            'volumes' => ['local'],
            'cache' => ['enabled' => true, 'ttl' => 300],
            'security' => ['voter_enabled' => false],
        ];
        if ($storageQuota !== null) {
            $profileDef['storage_quota'] = $storageQuota;
        }

        return new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local' => ['label' => 'Local', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: ['default' => $profileDef],
        );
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
            $full = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }
}
