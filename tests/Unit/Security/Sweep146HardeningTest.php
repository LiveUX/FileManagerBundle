<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class Sweep146HardeningTest extends TestCase
{
    public function testCloudErrorClassifierEscapedHeadersMultipartEmailPrefixesAndDoubleEncoding(): void
    {
        $classifier = new CloudErrorClassifier();

        $escapedHeader = '{"error":"Authorization: \\"Basic dXNlcjpwYXNz\\""}';
        $cleanEscHeader = $classifier->sanitizeDiagnosticText($escapedHeader);
        self::assertStringNotContainsString('dXNlcjpwYXNz', $cleanEscHeader);

        $multiCookie = 'Cookie: a="b"; session=SUPERSECRET123';
        $cleanCookie = $classifier->sanitizeDiagnosticText($multiCookie);
        self::assertStringNotContainsString('SUPERSECRET123', $cleanCookie);

        $digestAuth = 'Authorization: Digest username="alice", response="DEADBEEF99"';
        $cleanDigest = $classifier->sanitizeDiagnosticText($digestAuth);
        self::assertStringNotContainsString('DEADBEEF99', $cleanDigest);

        $doublePct = 'next=https%253A%252F%252Fexample.com%253FX-Amz-Signature%253Dsecret_sig_777%2526ok%253D1';
        $cleanDoublePct = $classifier->sanitizeDiagnosticText($doublePct);
        self::assertStringNotContainsString('secret_sig_777', $cleanDoublePct);
        self::assertStringContainsString('ok%253D1', $cleanDoublePct);

        $benignEmail = 'mailto:admin@example.com owner:alice@acme.io contact:ops@example.com';
        $cleanEmail = $classifier->sanitizeDiagnosticText($benignEmail);
        self::assertStringContainsString('admin@example.com', $cleanEmail);
        self::assertStringContainsString('alice@acme.io', $cleanEmail);
        self::assertStringContainsString('ops@example.com', $cleanEmail);
    }

    public function testAutoInjectDialogHostForeignObjectHtmlModeAndTemplateSvg(): void
    {
        $subscriber = new AutoInjectDialogHostSubscriber();
        $mask = new ReflectionMethod(AutoInjectDialogHostSubscriber::class, 'maskIgnoredHtmlRegions');

        // Inside <svg><foreignObject>, HTML <script/> is NOT self-closing; fake </body> inside must be masked!
        $htmlForeign = '<svg><foreignObject><script/>const x = "</body>";</script></foreignObject></svg></body>';
        $maskedForeign = (string) $mask->invoke($subscriber, $htmlForeign, true);
        self::assertSame(1, substr_count(strtolower($maskedForeign), '</body>'));
        self::assertStringEndsWith('</body>', $maskedForeign);

        // Inside <template><svg><title/>, XML self-closing <title/> must NOT swallow </template></body>!
        $htmlTemplateSvg = '<template><svg><title/></svg></template></body>';
        $maskedTemplateSvg = (string) $mask->invoke($subscriber, $htmlTemplateSvg, true);
        self::assertStringEndsWith('</body>', $maskedTemplateSvg);
    }

    public function testJsonFileMetadataStorageEvict(): void
    {
        $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_evict_' . bin2hex(random_bytes(4)) . '.json';
        try {
            $storage = new JsonFileMetadataStorage($tmpFile);
            $storage->save('k1', FolderMetadata::fromArray(['alt' => 'first']));
            self::assertSame('first', $storage->get('k1')->alt);

            // External overwrite simulating concurrent edit during AI enrichment.
            $raw = json_decode((string) file_get_contents($tmpFile), true);
            $raw['k1']['alt'] = 'external-update';
            file_put_contents($tmpFile, json_encode($raw));

            $storage->evict('k1');
            self::assertSame('external-update', $storage->get('k1')->alt);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testSweep146BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $trash = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('?VolumeConfig $resolvedVolume = null,', $trash);
        self::assertStringContainsString('$this->resetAfterFailedEviction($profile, $volume);', $trash);
        self::assertStringContainsString('try {' . "\n" . '                        try {' . "\n" . '                            $deletedOriginals = count($copiedSources) >= 2', $trash);

        $ops = (string) file_get_contents($root . 'Service/FileOperationsService.php');
        self::assertStringContainsString('$this->trashManager->moveBatchToTrash($profile, $batchPayload, $volume->name, $deletedBy, $completedEntries, $volume, $filesystem);', $ops);
        self::assertStringContainsString('$probeMap = $this->storageFactory->batchHeadS3Objects($sourceVolume, $remainingSources, $sourceFs);', $ops);
        self::assertStringContainsString('// Best-effort post-commit cache invalidation.', $ops);

        $cache = (string) file_get_contents($root . 'Service/DirectoryCacheManager.php');
        self::assertStringContainsString("if (isset(\$writeToken['values']['__read_error__'])) {", $cache);

        $presign = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString("throw new UploadValidationException('Unable to reserve a unique destination filename. Please retry.', 'errors.upload_failed');", $presign);

        $enrich = (string) file_get_contents($root . 'Service/AssetEnrichmentService.php');
        self::assertStringContainsString("if (method_exists(\$this->metadataStorage, 'evict')) {", $enrich);

        $dbal = (string) file_get_contents($root . 'Bridge/Doctrine/DoctrineDbalMetadataStorage.php');
        self::assertStringContainsString('public function evict(string $canonicalKey): void', $dbal);
        self::assertStringContainsString('$nfc = \\LiveUX\\FileManagerBundle\\Util\\UnicodeHelper::toNfc($canonicalKey);', $dbal);

        $dzComp = (string) file_get_contents($root . 'Twig/Components/DropzoneComponent.php');
        self::assertStringContainsString("(\$key === 'data-model' || str_starts_with(\$key, 'data-model:')) ? '' : \$key", $dzComp);
    }
}
