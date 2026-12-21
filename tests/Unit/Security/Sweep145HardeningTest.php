<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class Sweep145HardeningTest extends TestCase
{
    public function testCloudErrorClassifierNestedJsonNumericPercentEncodedAndXml(): void
    {
        $classifier = new CloudErrorClassifier();

        $escapedJson = '{"meta":"{\\"secret\\":\\"supersecret123\\"}"}';
        $cleanEscaped = $classifier->sanitizeDiagnosticText($escapedJson);
        self::assertStringNotContainsString('supersecret123', $cleanEscaped);

        $numericJson = '{"otp": 987654, "token": 42, "ok": true}';
        $cleanNumeric = $classifier->sanitizeDiagnosticText($numericJson);
        self::assertStringNotContainsString('987654', $cleanNumeric);
        self::assertStringNotContainsString(': 42', $cleanNumeric);

        $pctEncoded = 'next=https%3A%2F%2Fexample.com%2Fa%3FX-Amz-Signature%3Ddeadbeef1234%26foo%3Dbar';
        $cleanPct = $classifier->sanitizeDiagnosticText($pctEncoded);
        self::assertStringNotContainsString('deadbeef1234', $cleanPct);
        self::assertStringContainsString('foo%3Dbar', $cleanPct);

        $schemeless = 'connect failed for admin:mysecretpass@sftp.example.com';
        $cleanSchemeless = $classifier->sanitizeDiagnosticText($schemeless);
        self::assertStringNotContainsString('mysecretpass', $cleanSchemeless);

        $xmlEscaped = '&lt;SecretKey attr=&quot;1&quot;&gt;hidden-xml-val&lt;/SecretKey&gt; ok';
        $cleanXmlEscaped = $classifier->sanitizeDiagnosticText($xmlEscaped);
        self::assertStringNotContainsString('hidden-xml-val', $cleanXmlEscaped);

        $xmlSelfClosing = '<Secret/> trailing-visible-detail';
        $cleanSelfClosing = $classifier->sanitizeDiagnosticText($xmlSelfClosing);
        self::assertStringContainsString('trailing-visible-detail', $cleanSelfClosing);

        $myAuth = 'MyAuthorization: benign-header-value';
        $cleanMyAuth = $classifier->sanitizeDiagnosticText($myAuth);
        self::assertStringContainsString('benign-header-value', $cleanMyAuth);

        $benignToken = 'cursor=1 resumptiontoken=page_cursor_abc';
        $cleanBenign = $classifier->sanitizeDiagnosticText($benignToken);
        self::assertStringContainsString('page_cursor_abc', $cleanBenign);
    }

    public function testFileManagerPickerTypeBlocksPlusEncodedDangerousFilenames(): void
    {
        $guard = new FileSecurityGuard();
        $normalizer = new PathNormalizer();
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => '/tmp/fm'],
            volumes: [],
            profiles: ['default' => ['base_path' => '/tmp/fm']],
        );
        $profile = $provider->getProfile('default');

        $isSafeQuery = new ReflectionMethod(FileManagerPickerType::class, 'isSafeUrlQueryCandidate');
        $isAccessible = new ReflectionMethod(FileManagerPickerType::class, 'isUrlAccessibleForProfile');

        foreach (['?path=shell.php+', '?path=+.htaccess', '?path=+..', '?path=con+'] as $badUrl) {
            $query = ltrim($badUrl, '?');
            self::assertFalse($isSafeQuery->invoke(null, $query, $guard), $badUrl . ' must be rejected by isSafeUrlQueryCandidate');
            self::assertFalse($isAccessible->invoke(null, $badUrl, $profile, $normalizer, $guard, []), $badUrl . ' must be rejected by isUrlAccessibleForProfile');
        }

        // Valid space-as-plus filename remains accepted.
        self::assertTrue($isSafeQuery->invoke(null, 'path=my+photo.jpg', $guard));
        self::assertTrue($isAccessible->invoke(null, '?path=my+photo.jpg', $profile, $normalizer, $guard, []));
    }

    public function testSweep145BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $trash = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('$probeMap = count($copiedSources) >= 2', $trash);
        self::assertStringContainsString('$this->evictPlannedTrashEntriesLocked($profile, $volume, $filesystem, $effectiveEvictions, $protectedOrigPaths + $ambiguousRetainedPaths, $pendingPurgedEvents);', $trash);
        self::assertStringContainsString('$this->quotaChecker->withQuotaLock($profile, $volume->name, $executeRestoreMove, true, $restoreParentDir, $volume)', $trash);

        $cache = (string) file_get_contents($root . 'Service/DirectoryCacheManager.php');
        self::assertStringContainsString("return ['__read_error__' => bin2hex(random_bytes(8))];", $cache);
        self::assertStringContainsString("if (isset(\$expected['__read_error__'])) {", $cache);

        $sub = (string) file_get_contents($root . 'EventListener/AutoInjectDialogHostSubscriber.php');
        self::assertStringContainsString('$modeStack = [];', $sub);
        self::assertStringContainsString('if (!($inForeign && $isSelfClosing)) {', $sub);

        $zip = (string) file_get_contents($root . 'Service/ZipArchiveService.php');
        self::assertStringContainsString('if (($heldCloudReservations[$canonicalDirKey][$normKey] ?? null) === $destPath) {', $zip);

        $presign = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString('if (isset($dirLeases[$candidateKey])) {', $presign);
        self::assertStringContainsString('!isset($dirLeases[$nextKey])', $presign);

        $quota = (string) file_get_contents($root . 'Service/StorageQuotaChecker.php');
        self::assertStringContainsString('$safeIncoming > ($maxBytes - $usage[\'bytes\'])', $quota);

        $doctor = (string) file_get_contents($root . 'Command/DoctorCommand.php');
        self::assertStringContainsString('while ($cursor !== \'\') {', $doctor);
        self::assertStringContainsString('$volume->isLocalFilesystem()', $doctor);

        $thumb = (string) file_get_contents($root . 'Thumbnail/ThumbnailManager.php');
        self::assertStringContainsString('if (!$file->isLink() && $file->isFile() && $this->isManagedCacheFile($file)) {', $thumb);

        $ops = (string) file_get_contents($root . 'Service/FileOperationsService.php');
        self::assertStringContainsString("\$deletedMap = count(\$sourcesToBatchDelete) >= 2\n                ? \$this->storageFactory->batchDeleteS3Objects", $ops);

        $comp = (string) file_get_contents($root . 'Twig/Components/BrowserComponent.php');
        self::assertStringContainsString('$this->cachedFullListingVolume !== $targetVolumeName', $comp);

        $lister = (string) file_get_contents($root . 'Service/DirectoryLister.php');
        self::assertStringContainsString('$quotaBytes = ($fileBytes > PHP_INT_MAX - $quotaBytes) ? PHP_INT_MAX : ($quotaBytes + $fileBytes);', $lister);

        $registry = (string) file_get_contents($root . 'Storage/VolumeRegistry.php');
        self::assertStringContainsString('public function getAllResolvedVolumes(?DateTimeImmutable $fixedDate = null): array', $registry);
    }
}
