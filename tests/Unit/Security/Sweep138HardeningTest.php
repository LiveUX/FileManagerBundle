<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use PHPUnit\Framework\TestCase;

final class Sweep138HardeningTest extends TestCase
{
    public function testTrashAndReservationUnicodeFoldingParityWithFoldCaseInsensitivePath(): void
    {
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [],
            profiles: [
                'tr_trash' => [
                    'trash' => ['enabled' => true, 'directory' => 'İps'],
                ],
            ],
        );
        $guard = new FileSecurityGuard();
        $profile = $provider->getProfile('tr_trash');

        // `İ` (U+0130) folds to `i` via MB_CASE_LOWER_SIMPLE consistently with StorageQuotaChecker & DirectoryLister.
        foreach (['ips/secret.json', 'İps/secret.json'] as $trashPath) {
            $blocked = false;
            try {
                $guard->assertAccessiblePath($trashPath, $profile);
            } catch (InvalidPathException) {
                $blocked = true;
            }
            self::assertTrue($blocked, sprintf('Expected "%s" to be blocked as trash path.', $trashPath));
        }
        self::assertSame(
            PathNormalizer::foldCaseInsensitivePath('İmage.jpg'),
            CloudPathReservationStore::normalizeEntryKey('İmage.jpg'),
        );
    }

    public function testSweep138BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $presignSvc = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString('$filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $requestDate);', $presignSvc);

        $trashMgr = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertGreaterThanOrEqual(
            3,
            substr_count($trashMgr, 'JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE'),
        );
        self::assertStringContainsString("throw new FileManagerException('Unable to serialize trash metadata.', 'errors.action_failed');", $trashMgr);

        $downloadCtrl = (string) file_get_contents($root . 'Controller/DownloadController.php');
        self::assertStringContainsString('$volume = $this->volumeRegistry->resolveRawVolume($rawVolume, $profile, $requestDate);', $downloadCtrl);
        self::assertStringContainsString('$this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $requestDate);', $downloadCtrl);

        $remoteImporter = (string) file_get_contents($root . 'Service/RemoteUrlImporter.php');
        self::assertStringContainsString('$this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $requestDate)', $remoteImporter);
        self::assertStringContainsString('$this->uploadManager->assertCanImportInto($profile, $cleanDir, $resolvedVolName, $requestDate);', $remoteImporter);
        self::assertStringContainsString('$this->uploadManager->handleImportedTempFile($profile, $tempFile, $filename, $cleanDir, $resolvedVolName, $requestDate);', $remoteImporter);

        $quotaChecker = (string) file_get_contents($root . 'Service/StorageQuotaChecker.php');
        self::assertStringContainsString('max(0, (int) ($attr->fileSize() ?? 0))', $quotaChecker);

        $apiCtrl = (string) file_get_contents($root . 'Controller/ApiController.php');
        self::assertStringContainsString('JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE', $apiCtrl);
        self::assertStringContainsString('$this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName !== \'\' ? $volumeName : null, $requestDate)', $apiCtrl);
        self::assertStringContainsString("'code' => \$exception->getTranslationKey(),", $apiCtrl);
        self::assertStringContainsString('if ($rawTtl < 0) {', $apiCtrl);
        self::assertStringContainsString("\$response->headers->set('Referrer-Policy', 'no-referrer');", $apiCtrl);

        $uploadCtrl = (string) file_get_contents($root . 'Controller/UploadController.php');
        self::assertStringContainsString("'code' => 'errors.php_upload_max_filesize',", $uploadCtrl);
        self::assertStringNotContainsString("'errors.php_upload_max_filesize',\n                    ['%limit%' => \$iniMax !== '' ? \$iniMax : 'upload_max_filesize'],\n                    \$locale,\n                    'Upload chunk exceeds PHP upload_max_filesize (%limit%).',\n                ),\n            ], Response::HTTP_UNPROCESSABLE_ENTITY);", $uploadCtrl);

        $imgCtrl = (string) file_get_contents($root . 'Controller/ImageEditorController.php');
        self::assertStringContainsString("'code' => 'errors.php_upload_max_filesize',", $imgCtrl);
        self::assertStringContainsString('PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($candidate))', $imgCtrl);

        $zipCtrl = (string) file_get_contents($root . 'Controller/ZipDownloadController.php');
        self::assertStringContainsString("'code' => 'errors.zip_no_selection',", $zipCtrl);
        self::assertStringContainsString("'code' => 'errors.zip_max_files',", $zipCtrl);

        $thumbCtrl = (string) file_get_contents($root . 'Controller/ThumbnailController.php');
        self::assertGreaterThanOrEqual(2, substr_count($thumbCtrl, "set('Content-Security-Policy', \"default-src 'none'\")"));

        $dirCache = (string) file_get_contents($root . 'Service/DirectoryCacheManager.php');
        self::assertStringContainsString('JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE', $dirCache);

        $storageFactory = (string) file_get_contents($root . 'Storage/FlysystemStorageFactory.php');
        self::assertGreaterThanOrEqual(2, substr_count($storageFactory, 'json_encode($normalized, JSON_INVALID_UTF8_SUBSTITUTE)'));

        $browserComp = (string) file_get_contents($root . 'Twig/Components/BrowserComponent.php');
        self::assertStringContainsString('$safePerPage = max(1, min(500, $this->perPage));', $browserComp);
        self::assertStringContainsString('$this->getActiveVolume()->name', $browserComp);
    }
}
