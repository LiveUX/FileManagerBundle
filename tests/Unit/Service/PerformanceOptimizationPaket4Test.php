<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use League\Flysystem\PathTraversalDetected;
use League\Flysystem\SymbolicLinkEncountered;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Storage\ConfinedLocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PerformanceOptimizationPaket4Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_p4_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testJsonFileMetadataStorageHydratesLazilyPerKeyAndMutatesRawEntries(): void
    {
        $jsonPath = $this->tempDir . DIRECTORY_SEPARATOR . 'meta.json';
        $seed = [
            'local::folder-a' => ['color' => '#2563eb', 'pinned' => true],
            'local::folder-b' => ['color' => '#16a34a', 'description' => 'Untouched'],
            'local::folder-c/sub' => ['tags' => ['alpha', 'beta']],
        ];
        file_put_contents($jsonPath, (string) json_encode($seed, JSON_THROW_ON_ERROR));

        $storage = new JsonFileMetadataStorage($jsonPath);
        $hydratedProp = new ReflectionProperty(JsonFileMetadataStorage::class, 'hydratedCache');

        $metaA = $storage->get('local::folder-a');
        self::assertSame('#2563eb', $metaA->color);
        self::assertTrue($metaA->pinned);

        /** @var array<string, FolderMetadata> $hydrated */
        $hydrated = $hydratedProp->getValue($storage);
        self::assertSame(['local::folder-a'], array_keys($hydrated));

        $storage->save('local::folder-d', new FolderMetadata(color: '#ef4444'));
        $storage->relocatePrefix('local::folder-c', 'local::folder-moved');
        $storage->deleteMany(['local::folder-a']);

        $fresh = new JsonFileMetadataStorage($jsonPath);
        $all = $fresh->all();
        self::assertArrayNotHasKey('local::folder-a', $all);
        self::assertSame('#16a34a', $all['local::folder-b']->color);
        self::assertSame(['alpha', 'beta'], $all['local::folder-moved/sub']->tags);
        self::assertSame('#ef4444', $all['local::folder-d']->color);
    }

    public function testIconSetRegistryUnifiesBuiltinCacheKeyAndMemoizesInlineRender(): void
    {
        $iconsDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'icons';
        $registry = new IconSetRegistry($iconsDir);
        $cacheProp = new ReflectionProperty(IconSetRegistry::class, 'cache');
        $inlineProp = new ReflectionProperty(IconSetRegistry::class, 'inlineRenderCache');

        $payloadA = $registry->getIconSetPayload('classic', false);
        $payloadB = $registry->getIconSetPayload('classic', true);
        self::assertSame($payloadA, $payloadB);

        /** @var array<string, mixed> $cache */
        $cache = $cacheProp->getValue($registry);
        self::assertSame(['builtin:classic'], array_keys($cache));

        $svg1 = $registry->renderInlineIcon('upload', 'classic', 16, 'ui', 'demo-cls', true);
        $svg2 = $registry->renderInlineIcon('upload', 'classic', 16, 'ui', 'demo-cls', false);
        self::assertSame($svg1, $svg2);
        self::assertStringContainsString('<svg', $svg1);

        /** @var array<string, string> $inlineCache */
        $inlineCache = $inlineProp->getValue($registry);
        self::assertCount(1, $inlineCache);

        // Round 11: reset() retains immutable built-in SVG caches across FrankenPHP/RoadRunner requests,
        // while evicting any custom:* icon set entries so on-disk brand icon edits take effect immediately.
        $cacheProp->setValue($registry, [...$cache, 'custom:brand' => $payloadA]);
        $inlineProp->setValue($registry, [...$inlineCache, 'custom:brand|ui|upload||16|' => '<svg/>']);
        $registry->reset();
        /** @var array<string, mixed> $postResetCache */
        $postResetCache = $cacheProp->getValue($registry);
        /** @var array<string, string> $postResetInline */
        $postResetInline = $inlineProp->getValue($registry);
        self::assertSame(['builtin:classic'], array_keys($postResetCache));
        self::assertCount(1, $postResetInline);
        self::assertArrayNotHasKey('custom:brand|ui|upload||16|', $postResetInline);
    }

    public function testApiControllerConditionalJsonSingleEncodeSplicesVolatileMetaAndHandles304(): void
    {
        $controller = (new ReflectionClass(ApiController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ApiController::class, 'privateConditionalJsonResponse');

        $payload1 = [
            'ok' => true,
            'items' => [['name' => 'a.txt', 'size' => 12]],
            'fromCache' => false,
            'durationMs' => 42.5,
        ];
        /** @var JsonResponse $res1 */
        $res1 = $method->invoke($controller, Request::create('/api/list'), $payload1);
        self::assertSame(Response::HTTP_OK, $res1->getStatusCode());
        $etag1 = $res1->getEtag();
        self::assertNotNull($etag1);

        $decoded1 = json_decode((string) $res1->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded1);
        self::assertSame(true, $decoded1['ok']);
        self::assertSame([['name' => 'a.txt', 'size' => 12]], $decoded1['items']);
        self::assertSame(false, $decoded1['fromCache']);
        self::assertSame(42.5, $decoded1['durationMs']);

        // Same stable data with different volatile fields must produce an identical weak ETag and 304 Not Modified
        $payload2 = [
            'ok' => true,
            'items' => [['name' => 'a.txt', 'size' => 12]],
            'fromCache' => true,
            'durationMs' => 1.2,
        ];
        $req304 = Request::create('/api/list');
        $req304->headers->set('If-None-Match', $etag1);
        /** @var JsonResponse $res2 */
        $res2 = $method->invoke($controller, $req304, $payload2);
        self::assertSame(Response::HTTP_NOT_MODIFIED, $res2->getStatusCode());
        self::assertSame($etag1, $res2->getEtag());
    }

    public function testUploadManagerChunkStateManifestAssemblesAndEnforcesMaxSize(): void
    {
        $volRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'uploads';
        mkdir($volRoot, 0775, true);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $volRoot],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $volRoot,
                    'public_url' => '/uploads',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                    'upload_max_size' => '32',
                    'upload_allow' => ['text/plain'],
                    'upload_deny' => [],
                    'chunk_upload' => ['enabled' => true],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );
        $profile = $provider->getProfile('default');

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $volumeRegistry = new VolumeRegistry($provider, $storageFactory);
        $uploadManager = new UploadManager(
            volumeRegistry: $volumeRegistry,
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            fileSecurityGuard: new FileSecurityGuard(),
            storageFactory: $storageFactory,
        );

        $uploadId = 'p4_chunk_' . bin2hex(random_bytes(4));
        $c0Path = $this->tempDir . DIRECTORY_SEPARATOR . 'chunk0.tmp';
        $c1Path = $this->tempDir . DIRECTORY_SEPARATOR . 'chunk1.tmp';
        file_put_contents($c0Path, 'Hello ');
        file_put_contents($c1Path, 'Paket4!');

        $r0 = $uploadManager->handleUpload(
            $profile,
            new UploadedFile($c0Path, 'note.txt', 'text/plain', null, true),
            '',
            'local',
            $uploadId,
            0,
            2,
            'note.txt',
        );
        self::assertFalse($r0['completed']);

        $r1 = $uploadManager->handleUpload(
            $profile,
            new UploadedFile($c1Path, 'note.txt', 'text/plain', null, true),
            '',
            'local',
            $uploadId,
            1,
            2,
            'note.txt',
        );
        self::assertTrue($r1['completed']);
        self::assertSame('note.txt', $r1['path'] ?? null);
        self::assertSame('Hello Paket4!', file_get_contents($volRoot . DIRECTORY_SEPARATOR . 'note.txt'));

        // Oversize second chunk must be rejected via .state.json accumulated byte tracking
        $overId = 'p4_over_' . bin2hex(random_bytes(4));
        $o0Path = $this->tempDir . DIRECTORY_SEPARATOR . 'over0.tmp';
        $o1Path = $this->tempDir . DIRECTORY_SEPARATOR . 'over1.tmp';
        file_put_contents($o0Path, str_repeat('a', 20));
        file_put_contents($o1Path, str_repeat('b', 20));

        try {
            $uploadManager->handleUpload(
                $profile,
                new UploadedFile($o0Path, 'big.txt', 'text/plain', null, true),
                '',
                'local',
                $overId,
                0,
                2,
                'big.txt',
            );

            try {
                $uploadManager->handleUpload(
                    $profile,
                    new UploadedFile($o1Path, 'big.txt', 'text/plain', null, true),
                    '',
                    'local',
                    $overId,
                    1,
                    2,
                    'big.txt',
                );
                self::fail('Expected UploadValidationException for oversized chunked upload.');
            } catch (UploadValidationException) {
                self::addToAssertionCount(1);
            }
        } finally {
            $uploadManager->abortChunkedUpload($profile, $overId, 'local');
        }
    }

    public function testConfinedLocalFilesystemAdapterBlocksTraversalAndSymlinksWithSingleRealpath(): void
    {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'confined';
        $outside = $this->tempDir . DIRECTORY_SEPARATOR . 'outside';
        mkdir($root . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b', 0775, true);
        mkdir($outside, 0775, true);
        file_put_contents($root . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b' . DIRECTORY_SEPARATOR . 'ok.txt', 'ok');
        file_put_contents($outside . DIRECTORY_SEPARATOR . 'secret.txt', 'secret');

        $adapter = new ConfinedLocalFilesystemAdapter($root);
        self::assertTrue($adapter->fileExists('a/b/ok.txt'));
        self::assertFalse($adapter->fileExists('a/b/missing/deep/new.txt'));

        $traversalCaught = false;
        try {
            $adapter->fileExists('../outside/secret.txt');
        } catch (PathTraversalDetected) {
            $traversalCaught = true;
        }
        self::assertTrue($traversalCaught, 'Path traversal must be blocked');

        $linkPath = $root . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'escape';
        if (@symlink($outside, $linkPath)) {
            $symlinkCaught = false;
            try {
                $adapter->fileExists('a/escape/secret.txt');
            } catch (SymbolicLinkEncountered) {
                $symlinkCaught = true;
            }
            @unlink($linkPath);
            self::assertTrue($symlinkCaught, 'Intermediate symlink segment must still be blocked');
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
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        @rmdir($dir);
    }
}
