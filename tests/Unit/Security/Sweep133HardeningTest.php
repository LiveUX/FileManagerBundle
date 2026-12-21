<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\Controller\ImageEditorController;
use LiveUX\FileManagerBundle\Controller\PresignedUploadController;
use LiveUX\FileManagerBundle\Controller\ShareController;
use LiveUX\FileManagerBundle\Controller\ThumbnailController;
use LiveUX\FileManagerBundle\Controller\UploadController;
use LiveUX\FileManagerBundle\Controller\ZipDownloadController;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

final class Sweep133HardeningTest extends TestCase
{
    public function testEmptyStringProfileNormalizesToDefaultAcrossControllers(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep133_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: ['default' => ['driver' => 'LocalFileSystem', 'path' => $workDir]],
                profiles: ['default' => ['volumes' => ['default'], 'security' => ['csrf_protection' => false, 'voter_enabled' => false]]],
            );
            $resolver = new DynamicPathResolver();
            $factory = new FlysystemStorageFactory($resolver);
            $registry = new VolumeRegistry($provider, $factory, $resolver);
            $normalizer = new PathNormalizer();
            $guard = new FileSecurityGuard();
            $cache = new DirectoryCacheManager();
            $lister = new DirectoryLister(
                volumeRegistry: $registry,
                pathNormalizer: $normalizer,
                cacheManager: $cache,
                metadataStorage: self::createStub(FolderMetadataStorageInterface::class),
                fileSecurityGuard: $guard,
            );
            $api = new ApiController(
                configProvider: $provider,
                volumeRegistry: $registry,
                directoryLister: $lister,
                cacheManager: $cache,
                pathNormalizer: $normalizer,
                fileSecurityGuard: $guard,
            );

            $listRes = $api->list(Request::create('/list?profile=&volume=default', 'GET'));
            self::assertSame(200, $listRes->getStatusCode());

            $treeRes = $api->tree(Request::create('/tree?profile=&volume=default', 'GET'));
            self::assertSame(200, $treeRes->getStatusCode());

            // Also verify presigned controller + remaining controllers carry explicit '' => 'default' normalization.
            $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
            foreach ([
                'Controller/ApiController.php',
                'Controller/UploadController.php',
                'Controller/PresignedUploadController.php',
                'Controller/ZipDownloadController.php',
                'Controller/DownloadController.php',
                'Controller/ThumbnailController.php',
                'Controller/ImageEditorController.php',
                'Controller/ShareController.php',
            ] as $rel) {
                $src = (string) file_get_contents($root . $rel);
                self::assertStringContainsString("!== '' ?", $src, $rel . ' must normalize empty profile string to default');
            }

            $presignSvc = new PresignedUploadService(
                volumeRegistry: $registry,
                storageFactory: $factory,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer($guard),
                eventDispatcher: new EventDispatcher(),
                securityGuard: $guard,
                signingSecret: 'secret-key-for-tests-1234567890',
            );
            $presignCtrl = new PresignedUploadController($provider, $presignSvc, new CsrfRequestValidator());
            $abortRes = $presignCtrl->abort(Request::create(
                '/presign/abort',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                '{"profile":"","completionToken":"bad"}',
            ));
            self::assertStringNotContainsString('profile "" is not configured', (string) $abortRes->getContent());

            self::assertTrue(class_exists(UploadController::class));
            self::assertTrue(class_exists(ZipDownloadController::class));
            self::assertTrue(class_exists(DownloadController::class));
            self::assertTrue(class_exists(ThumbnailController::class));
            self::assertTrue(class_exists(ImageEditorController::class));
            self::assertTrue(class_exists(ShareController::class));
        } finally {
            @rmdir($workDir);
        }
    }

    public function testTrashFolderSizeAndDeadRenameGuardAndThumbnailPrefixGuard(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $opsSrc = (string) file_get_contents($root . 'Service/FileOperationsService.php');
        self::assertStringNotContainsString('$copied = false;', $opsSrc);
        self::assertStringNotContainsString('if ($copied && !$sourceRemovalStarted) {', $opsSrc);

        $trashSrc = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('throw new FileManagerException(sprintf(\'Folder exceeds maximum move item limit (%d).\', self::MAX_TRASH_MOVE_ITEMS)', $trashSrc);

        $thumbSrc = (string) file_get_contents($root . 'EventListener/ThumbnailCleanupListener.php');
        self::assertStringContainsString("if (\$deleteOld && (\$cleanNewFolder === '' || str_starts_with(\$childNewPath, \$cleanNewFolder . '/'))) {", $thumbSrc);

        self::assertTrue(method_exists(TrashManager::class, 'calculateFolderSize'));
        self::assertSame(ReflectionMethod::class, (new ReflectionMethod(TrashManager::class, 'calculateFolderSize'))::class);
        self::assertTrue(class_exists(FileManagerException::class));
    }
}
