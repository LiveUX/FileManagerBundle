<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\Controller\PresignedUploadController;
use LiveUX\FileManagerBundle\Controller\ShareController;
use LiveUX\FileManagerBundle\Controller\UploadController;
use LiveUX\FileManagerBundle\Controller\ZipDownloadController;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\ImageOptimizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class Sweep128HardeningTest extends TestCase
{
    public function testJsonEndpointsRejectOversizedBodiesWithSpoofedContentLength(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep128_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = $this->createProvider($workDir);
            $resolver = new DynamicPathResolver();
            $storageFactory = new FlysystemStorageFactory($resolver);
            $registry = new VolumeRegistry($provider, $storageFactory, $resolver);
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $csrf = new CsrfRequestValidator();
            $dispatcher = new EventDispatcher();
            $uploadManager = new UploadManager($registry, $normalizer, new FilenameNormalizer($guard), $dispatcher, fileSecurityGuard: $guard);
            $zipService = new ZipArchiveService(volumeRegistry: $registry, pathNormalizer: $normalizer, fileSecurityGuard: $guard, eventDispatcher: $dispatcher);

            $oversizedApiBody = '{"a":"' . str_repeat('x', 1_048_580) . '"}';
            $apiReq = Request::create('/api/action', 'POST', [], [], [], ['CONTENT_LENGTH' => '10'], $oversizedApiBody);
            $apiController = new ApiController($provider, $registry);
            self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $apiController->action($apiReq)->getStatusCode());

            $zipReq = Request::create('/zip', 'POST', [], [], [], ['CONTENT_LENGTH' => '10'], $oversizedApiBody);
            $zipController = new ZipDownloadController($provider, $zipService, $csrf, volumeRegistry: $registry, pathNormalizer: $normalizer, fileSecurityGuard: $guard);
            self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, ($zipController)($zipReq)->getStatusCode());

            $presignService = new PresignedUploadService(
                volumeRegistry: $registry,
                storageFactory: $storageFactory,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer($guard),
                eventDispatcher: $dispatcher,
                securityGuard: $guard,
                signingSecret: 'secret-key-for-tests-1234567890',
            );
            $presignController = new PresignedUploadController($provider, $presignService, $csrf);
            $presignDecode = new ReflectionMethod($presignController, 'decodeJsonBody');
            $oversizedPresignBody = '{"a":"' . str_repeat('x', 2_097_160) . '"}';
            $presignReq = Request::create('/presign', 'POST', [], [], [], ['CONTENT_LENGTH' => '10'], $oversizedPresignBody);
            $this->assertInvalidJson(fn () => $presignDecode->invoke($presignController, $presignReq));

            $oversizedRollbackBody = '{"tokens":["' . str_repeat('x', 262_150) . '"]}';
            $uploadController = new UploadController($provider, $uploadManager, $csrf);
            $rollbackDecode = new ReflectionMethod($uploadController, 'decodeRollbackJsonBody');
            $rollbackReq = Request::create('/rollback', 'POST', [], [], [], ['CONTENT_LENGTH' => '10'], $oversizedRollbackBody);
            $this->assertInvalidJson(fn () => $rollbackDecode->invoke($uploadController, $rollbackReq));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testStrictApiAndPresignedTypeValidationAndImageOptimizerWebpCheck(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep128_types_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = $this->createProvider($workDir);
            $resolver = new DynamicPathResolver();
            $registry = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver), $resolver);
            $api = new ApiController($provider, $registry);

            $scalarBool = new ReflectionMethod($api, 'scalarBool');
            self::assertTrue($scalarBool->invoke($api, ['refresh' => '1'], 'refresh', false));
            self::assertFalse($scalarBool->invoke($api, ['refresh' => ''], 'refresh', false));
            $this->assertInvalidJson(fn () => $scalarBool->invoke($api, ['refresh' => 'maybe'], 'refresh', false));
            $this->assertInvalidJson(fn () => $scalarBool->invoke($api, ['refresh' => ['1']], 'refresh', false));

            $strictInt = new ReflectionMethod($api, 'parseStrictBoundedIntQuery');
            self::assertSame(2, $strictInt->invoke($api, '2', 1, 100, 'page'));
            self::assertNull($strictInt->invoke($api, '', 1, 100, 'page'));
            $this->assertInvalidJson(fn () => $strictInt->invoke($api, 'abc', 1, 100, 'page'));
            $this->assertInvalidJson(fn () => $strictInt->invoke($api, ['1'], 1, 100, 'page'));

            $reqStr = new ReflectionMethod($api, 'requireString');
            self::assertSame('ok', $reqStr->invoke($api, ['path' => 'ok'], 'path'));
            $this->assertInvalidJson(fn () => $reqStr->invoke($api, ['path' => 123], 'path'));
            $this->assertInvalidJson(fn () => $reqStr->invoke($api, ['path' => 1.5], 'path'));

            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $storageFactory = new FlysystemStorageFactory($resolver);
            $registry = new VolumeRegistry($provider, $storageFactory, $resolver);
            $presignService = new PresignedUploadService(
                volumeRegistry: $registry,
                storageFactory: $storageFactory,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer($guard),
                eventDispatcher: new EventDispatcher(),
                securityGuard: $guard,
                signingSecret: 'secret-key-for-tests-1234567890',
            );
            $presign = new PresignedUploadController($provider, $presignService, new CsrfRequestValidator());
            $optStr = new ReflectionMethod($presign, 'optionalNonEmptyString');
            self::assertNull($optStr->invoke($presign, ['volume' => ''], 'volume'));
            self::assertNull($optStr->invoke($presign, ['volume' => null], 'volume'));
            self::assertSame('v1', $optStr->invoke($presign, ['volume' => 'v1'], 'volume'));
            $this->assertInvalidJson(fn () => $optStr->invoke($presign, ['volume' => 12], 'volume'));
            $this->assertInvalidJson(fn () => $optStr->invoke($presign, ['mime' => ['image/png']], 'mime'));

            $optimizer = new ImageOptimizer();
            $supportsGdWebp = new ReflectionMethod($optimizer, 'supportsGdWebp');
            $expected = extension_loaded('gd') && function_exists('imagecreatetruecolor') && function_exists('imagewebp') && ((imagetypes() & \IMG_WEBP) !== 0);
            self::assertSame($expected, $supportsGdWebp->invoke($optimizer));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testStrictIfRangeAndTrashMetaIdVerification(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep128_misc_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = $this->createProvider($workDir);
            $resolver = new DynamicPathResolver();
            $registry = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver), $resolver);
            $normalizer = new PathNormalizer();
            $download = new DownloadController($provider, $registry, $normalizer);
            $urlGen = $this->createStub(UrlGeneratorInterface::class);
            $shareService = new ShareLinkService($registry, $normalizer, $urlGen);
            $share = new ShareController($provider, $registry, $normalizer, $shareService);

            $mtime = 1_700_000_000;
            $validDate = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

            $dlMatch = new ReflectionMethod($download, 'matchesIfRange');
            self::assertTrue($dlMatch->invoke($download, Request::create('/d', 'GET', [], [], [], ['HTTP_IF_RANGE' => $validDate]), 'abc', $mtime));
            self::assertFalse($dlMatch->invoke($download, Request::create('/d', 'GET', [], [], [], ['HTTP_IF_RANGE' => 'now']), 'abc', $mtime));
            self::assertFalse($dlMatch->invoke($download, Request::create('/d', 'GET', [], [], [], ['HTTP_IF_RANGE' => '+1 day']), 'abc', $mtime));

            $shMatch = new ReflectionMethod($share, 'matchesShareIfRange');
            self::assertTrue($shMatch->invoke($share, Request::create('/s', 'GET', [], [], [], ['HTTP_IF_RANGE' => $validDate]), $mtime));
            self::assertFalse($shMatch->invoke($share, Request::create('/s', 'GET', [], [], [], ['HTTP_IF_RANGE' => 'yesterday']), $mtime));

            file_put_contents($workDir . DIRECTORY_SEPARATOR . '.meta.json', json_encode([
                'id' => 'spoofed-id',
                'originalPath' => 'file.txt',
                'deletedAt' => $mtime,
                'size' => 10,
                'isDirectory' => false,
                'volume' => 'default',
            ], JSON_THROW_ON_ERROR));
            $fs = new Filesystem(new LocalFilesystemAdapter($workDir));
            $trashManager = new TrashManager($registry, new PathNormalizer(), new EventDispatcher());
            $readMeta = new ReflectionMethod($trashManager, 'readMetaEntry');
            self::assertNull($readMeta->invoke($trashManager, $fs, '.meta.json', 'real-id'));
            self::assertNotNull($readMeta->invoke($trashManager, $fs, '.meta.json', 'spoofed-id'));
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    private function assertInvalidJson(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected FileManagerException with errors.invalid_json.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.invalid_json', $e->getTranslationKey());
        }
    }

    private function createProvider(string $root): YamlConfigProvider
    {
        return new YamlConfigProvider(
            defaults: [],
            volumes: [
                'default' => [
                    'driver' => 'LocalFileSystem',
                    'path' => $root,
                    'cache_ttl' => 60,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['default'],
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
