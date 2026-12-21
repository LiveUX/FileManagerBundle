<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\ZipDownloadController;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;

final class Sweep132HardeningTest extends TestCase
{
    public function testZeroPaddedContentLengthAcceptedInApiAndZipControllers(): void
    {
        $api = (new ReflectionClass(ApiController::class))->newInstanceWithoutConstructor();
        $zipCtrl = (new ReflectionClass(ZipDownloadController::class))->newInstanceWithoutConstructor();

        $body = '{"action":"ping"}';
        $padded = str_repeat('0', 22) . strlen($body);
        $req = Request::create('/api', 'POST', [], [], [], ['CONTENT_LENGTH' => $padded], $body);

        $apiRead = new ReflectionMethod($api, 'readBoundedRequestBody');
        self::assertSame($body, $apiRead->invoke($api, $req, 1024));

        $zipRead = new ReflectionMethod($zipCtrl, 'readBoundedRequestBody');
        self::assertSame($body, $zipRead->invoke($zipCtrl, $req, 1024));

        $tooBig = Request::create('/api', 'POST', [], [], [], ['CONTENT_LENGTH' => str_repeat('0', 20) . '2048'], $body);
        self::assertNull($apiRead->invoke($api, $tooBig, 1024));
        self::assertNull($zipRead->invoke($zipCtrl, $tooBig, 1024));
    }

    public function testPosixRootQuotaScopeAncestorMatch(): void
    {
        $checker = (new ReflectionClass(StorageQuotaChecker::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($checker, 'isPhysicalScopeAncestorOrEqual');
        self::assertTrue((bool) $method->invoke($checker, 'local|/', 'local|/var/uploads'));
        self::assertTrue((bool) $method->invoke($checker, 'local|', 'local|/var/uploads'));
        self::assertFalse((bool) $method->invoke($checker, 'local|/var/a', 'local|/var/ab'));
        self::assertTrue((bool) $method->invoke($checker, 'local|/var/a', 'local|/var/a/sub'));
    }

    public function testDataLossRollbackGuardsCloudLeaseTtlAndTrashLocalSize(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;

        $opsSrc = (string) file_get_contents($root . 'src/Service/FileOperationsService.php');
        self::assertStringContainsString('$sourceRemovalStarted = false;', $opsSrc);
        self::assertStringNotContainsString('if ($copied && !$sourceRemovalStarted) {', $opsSrc);
        self::assertStringContainsString('$safeToRollbackTarget = $sourceFs->fileExists($sourcePath);', $opsSrc);
        self::assertStringContainsString('// Ambiguous source probe: keep destination copy intact to prevent permanent data loss.', $opsSrc);

        $uploadSrc = (string) file_get_contents($root . 'src/Service/UploadManager.php');
        self::assertStringContainsString('$reserved[CloudPathReservationStore::normalizeEntryKey($candidate)] = $now + 600;', $uploadSrc);
        self::assertStringContainsString("acquireDirectoryLease(\n                    \$canonicalParentKey,\n                    \$segment,\n                    600,", $uploadSrc);

        $trashSrc = (string) file_get_contents($root . 'src/Service/TrashManager.php');
        self::assertStringContainsString('private function calculateFolderSize(FilesystemOperator $filesystem, string $folderPath): int', $trashSrc);
        self::assertStringContainsString('if (++$count > self::MAX_TRASH_MOVE_ITEMS) {', $trashSrc);

        $zipSrc = (string) file_get_contents($root . 'src/Service/ZipArchiveService.php');
        self::assertStringContainsString('if (isset($reserved[$normKey])) {', $zipSrc);
        self::assertStringNotContainsString('if (isset($reserved[$normKey]) && $heldExactPath !== $destPath) {', $zipSrc);

        $metaSrc = (string) file_get_contents($root . 'src/EventListener/MetadataSyncListener.php');
        self::assertStringNotContainsString('$normalizer = new PathNormalizer();', $metaSrc);

        $thumbSrc = (string) file_get_contents($root . 'src/EventListener/ThumbnailCleanupListener.php');
        self::assertStringContainsString('if (!$this->isThumbnailCandidatePath($childNewPath)) {', $thumbSrc);

        self::assertTrue(class_exists(TrashManager::class));
    }
}
