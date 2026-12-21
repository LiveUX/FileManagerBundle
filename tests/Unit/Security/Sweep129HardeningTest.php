<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\UploadController;
use LiveUX\FileManagerBundle\DataCollector\LiveUXHubDataCollector;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Model\TrashEntry;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Service\UploadRollbackService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Forms;

final class Sweep129HardeningTest extends TestCase
{
    public function testRollbackFingerprintCheckFailsClosedWhenActualProbeIsMissing(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep129_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = $this->createProvider($workDir, '');
            $resolver = new DynamicPathResolver();
            $factory = new FlysystemStorageFactory($resolver);
            $registry = new VolumeRegistry($provider, $factory, $resolver);
            $service = new UploadRollbackService(
                configProvider: $provider,
                volumeRegistry: $registry,
                pathNormalizer: new PathNormalizer(),
                eventDispatcher: new EventDispatcher(),
                signingSecret: 'rollback-secret-1234567890',
            );
            $method = new ReflectionMethod($service, 'assertFingerprintMatches');

            $cases = [
                [['size' => 10, 'etag' => null, 'lastModified' => null], ['exists' => true, 'size' => null, 'etag' => null, 'lastModified' => null]],
                [['size' => null, 'etag' => 'abc', 'lastModified' => null], ['exists' => true, 'size' => null, 'etag' => null, 'lastModified' => null]],
                [['size' => null, 'etag' => 'abc', 'lastModified' => null], ['exists' => true, 'size' => null, 'etag' => '', 'lastModified' => null]],
                [['size' => null, 'etag' => null, 'lastModified' => 1700], ['exists' => true, 'size' => null, 'etag' => null, 'lastModified' => null]],
            ];
            foreach ($cases as [$expected, $actual]) {
                try {
                    $method->invoke($service, $expected, $actual);
                    self::fail('Expected AccessDeniedException when live probe omits expected fingerprint claim.');
                } catch (AccessDeniedException $e) {
                    self::assertSame('errors.access_denied', $e->getTranslationKey());
                }
            }

            $method->invoke($service, ['size' => 10, 'etag' => 'abc', 'lastModified' => 1700], ['exists' => true, 'size' => 10, 'etag' => 'abc', 'lastModified' => 1700]);
            self::assertTrue(true);
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testPickerBlocksDoubleEncodedExcludedPathsAndRejectsNonStringJsonItems(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep129_pick_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    'default' => ['driver' => 'LocalFileSystem', 'path' => $workDir, 'url_prefix' => '/uploads'],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['default'],
                        'exclude_patterns' => ['/^secret$/i'],
                        'trash' => ['directory' => 'recycle'],
                    ],
                ],
            );
            $profile = $provider->getProfile('default');
            $method = new ReflectionMethod(FileManagerPickerType::class, 'isUrlAccessibleForProfile');
            $norm = new PathNormalizer();
            $guard = new FileSecurityGuard();

            self::assertFalse($method->invoke(null, '/uploads/%2573ecret/file.jpg', $profile, $norm, $guard, ['/uploads']));
            self::assertFalse($method->invoke(null, '/fm/download?path=%2573ecret/file.jpg', $profile, $norm, $guard, ['/uploads']));
            self::assertFalse($method->invoke(null, '/uploads/%2572ecycle/file.jpg', $profile, $norm, $guard, ['/uploads']));
            self::assertTrue($method->invoke(null, '/uploads/public/logo.png', $profile, $norm, $guard, ['/uploads']));

            $factory = Forms::createFormFactoryBuilder()
                ->addType(new FileManagerPickerType($provider))
                ->getFormFactory();
            $form = $factory->create(FileManagerPickerType::class, null, ['multiple' => true, 'profile' => 'default']);
            $form->submit('[123, true]');
            self::assertFalse($form->isValid());
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testConfigUploadControllerIconRegistryCollectorsTrashEntryAndClassifier(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep129_misc_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = $this->createProvider($workDir, '');
            self::assertSame('', $provider->getProfile('default')->uploadMaxSize);

            $resolver = new DynamicPathResolver();
            $factory = new FlysystemStorageFactory($resolver);
            $registry = new VolumeRegistry($provider, $factory, $resolver);
            $guard = new FileSecurityGuard();
            $uploadManager = new UploadManager($registry, new PathNormalizer(), new FilenameNormalizer($guard), new EventDispatcher(), fileSecurityGuard: $guard);
            $uploadController = new UploadController($provider, $uploadManager, new CsrfRequestValidator());

            $scalarPost = new ReflectionMethod($uploadController, 'scalarPostString');
            foreach ([true, false, 123, 1.5, []] as $bad) {
                try {
                    $scalarPost->invoke($uploadController, ['profile' => $bad], 'profile', 'default');
                    self::fail('Expected FileManagerException for non-string scalarPostString value.');
                } catch (FileManagerException $e) {
                    self::assertSame('errors.invalid_json', $e->getTranslationKey());
                }
            }

            $extractTokens = new ReflectionMethod($uploadController, 'extractRollbackTokens');
            try {
                $extractTokens->invoke($uploadController, ['rollbackTokens' => null, 'rollbackToken' => 'abc']);
                self::fail('Expected FileManagerException when rollbackTokens key is present with null.');
            } catch (FileManagerException $e) {
                self::assertSame('errors.invalid_json', $e->getTranslationKey());
            }

            $parseInt = new ReflectionMethod($uploadController, 'parseNonNegativePostInt');
            self::assertNull($parseInt->invoke($uploadController, ['chunkIndex' => 1_000_000_000], 'chunkIndex', 0));
            self::assertSame(5, $parseInt->invoke($uploadController, ['chunkIndex' => 5], 'chunkIndex', 0));

            $iconRegistry = new IconSetRegistry(dirname(__DIR__, 3) . '/assets/icons');
            $applyAttrs = new ReflectionMethod($iconRegistry, 'applySvgAttributes');
            $rendered = $applyAttrs->invoke($iconRegistry, '<svg width = "24" height = "24" viewBox="0 0 24 24"><path d="M0 0h1"/></svg>', 16, 'ico');
            self::assertSame(1, substr_count((string) $rendered, 'width='));
            self::assertSame(1, substr_count((string) $rendered, 'height='));

            $hubCollector = new LiveUXHubDataCollector();
            $normMetrics = new ReflectionMethod($hubCollector, 'normalizeMetrics');
            $metrics = $normMetrics->invoke($hubCollector, [
                ['label' => 'A', 'value' => '1', 'status' => 'evil" onclick="x'],
                ['label' => 'B', 'value' => '2', 'status' => 'warning'],
                ['label' => 'C', 'value' => '3', 'status' => 'red'],
            ]);
            self::assertArrayNotHasKey('status', $metrics[0]);
            self::assertSame('warning', $metrics[1]['status']);
            self::assertSame('red', $metrics[2]['status']);

            $entry = TrashEntry::fromArray(['id' => 't1', 'is_folder' => 'false', 'size' => -50, 'deleted_at' => -10]);
            self::assertFalse($entry->isFolder);
            self::assertSame(0, $entry->size);
            self::assertSame(0, $entry->deletedAt);

            $classifier = new CloudErrorClassifier();
            $sanitizeVol = new ReflectionMethod($classifier, 'sanitizeVolumeLabel');
            self::assertSame('vol-abc', $sanitizeVol->invoke($classifier, "vol\n\r\t-abc"));
            self::assertSame(64, strlen((string) $sanitizeVol->invoke($classifier, str_repeat('v', 100))));
            self::assertSame('default', $sanitizeVol->invoke($classifier, "\r\n"));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    private function createProvider(string $root, string $uploadMaxSize): YamlConfigProvider
    {
        return new YamlConfigProvider(
            defaults: [],
            volumes: [
                'default' => ['driver' => 'LocalFileSystem', 'path' => $root],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['default'],
                    'upload_max_size' => $uploadMaxSize,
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
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
