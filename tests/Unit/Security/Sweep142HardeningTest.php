<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class Sweep142HardeningTest extends TestCase
{
    public function testCloudErrorClassifierLinearRedactionUrlAtPasswordCamelCaseAndNoFalsePositives(): void
    {
        $classifier = new CloudErrorClassifier(null, true);

        $redacted = $classifier->sanitizeDiagnosticText(
            'https://user:p@ss@s3.example.com/bucket?key=uploads/photo.jpg&max_tokens=512&accessKey=myAccKey99 {"SecretAccessKey":"awsJsonSec","apiKey":"k99"} tokenizer: fast Bearer token Bearer "eyJabc.def.ghi"',
        );
        self::assertStringNotContainsString('p@ss', $redacted);
        self::assertStringNotContainsString('ss@s3', $redacted);
        self::assertStringNotContainsString('myAccKey99', $redacted);
        self::assertStringNotContainsString('awsJsonSec', $redacted);
        self::assertStringNotContainsString('k99', $redacted);
        self::assertStringNotContainsString('eyJabc', $redacted);
        self::assertStringContainsString('key=uploads/photo.jpg', $redacted);
        self::assertStringContainsString('max_tokens=512', $redacted);
        self::assertStringContainsString('tokenizer: fast', $redacted);

        // Long repeating keyword input must stay fast and never backtrack catastrophically or fail open.
        $longInput = str_repeat('secret', 500) . '=verySecretTailValue';
        $longOut = $classifier->sanitizeDiagnosticText($longInput);
        self::assertStringNotContainsString('verySecretTailValue', $longOut);
    }

    public function testDropzoneSafeInputAttributesBlocksStimulusControlInjection(): void
    {
        $comp = (new ReflectionClass(DropzoneComponent::class))->newInstanceWithoutConstructor();
        $comp->inputAttr = [
            'data-controller' => 'evil',
            'data-action' => 'click->evil#run',
            'data-live-action-param' => 'foo',
            'data-liveux--file-manager-bundle--dropzone-endpoints-value' => '{}',
            'data-liveux--file-manager-bundle--dropzone-target' => 'input',
            'data-fm-readonly' => '1',
            'data-model' => 'logo',
            'aria-describedby' => 'help-1',
        ];
        $safe = $comp->getSafeInputAttributes();
        self::assertArrayNotHasKey('data-controller', $safe);
        self::assertArrayNotHasKey('data-action', $safe);
        self::assertArrayNotHasKey('data-live-action-param', $safe);
        self::assertArrayNotHasKey('data-liveux--file-manager-bundle--dropzone-endpoints-value', $safe);
        self::assertArrayNotHasKey('data-liveux--file-manager-bundle--dropzone-target', $safe);
        self::assertArrayNotHasKey('data-fm-readonly', $safe);
        self::assertSame('logo', $safe['data-model']);
        self::assertSame('help-1', $safe['aria-describedby']);
    }

    public function testRemoteUrlImporterRejectsHttpsToHttpDowngrade(): void
    {
        $method = new ReflectionMethod(\LiveUX\FileManagerBundle\Service\RemoteUrlImporter::class, 'resolveRedirectUrl');
        $ref = (new ReflectionClass(\LiveUX\FileManagerBundle\Service\RemoteUrlImporter::class))->newInstanceWithoutConstructor();
        $this->expectException(\LiveUX\FileManagerBundle\Exception\UploadValidationException::class);
        $method->invoke($ref, 'https://example.com/start.png', 'http://example.com/next.png');
    }

    public function testSweep142BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $trash = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('$failedDeletePath = $cleanPath;', $trash);
        self::assertStringContainsString('$this->batchDeleteS3SingleFileTrashEntries($profile, $volume, $filesystem, $candidates, $enforceVoter);', $trash);
        self::assertStringContainsString('$safeKey = $this->validateTrashId($entry->id);', $trash);
        self::assertStringContainsString('$this->planFifoTrashEvictions($profile, $volume->name, $copiedBytes, $preCopyTrashEntries, $plannedTrashIds, $volume, $filesystem);', $trash);

        $ops = (string) file_get_contents($root . 'Service/FileOperationsService.php');
        self::assertStringContainsString("\$sourceState = \$filesystem->fileExists(\$cleanPath) ? 'present' : 'gone';", $ops);
        self::assertStringContainsString('private function assertFolderExists(ProfileConfig $profile, string $volumeName, string $cleanPath, ?DateTimeImmutable $snapshotDate = null): void', $ops);

        $classifier = (string) file_get_contents($root . 'Service/CloudErrorClassifier.php');
        self::assertStringContainsString("return '[DIAGNOSTIC REDACTED]';", $classifier);
        self::assertStringContainsString('private function isSensitiveKey(string $key): bool', $classifier);

        $presigned = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString('if ((!$multipartEnabled || $hasCustomPresigner) && $fileSize > self::MAX_SINGLE_PUT_BYTES)', $presigned);
        self::assertStringContainsString("'iat' => \$requestDate?->getTimestamp() ?? time(),", $presigned);

        $install = (string) file_get_contents($root . 'Command/InstallSkillsCommand.php');
        self::assertStringContainsString("throw new RuntimeException(sprintf('Unable to read directory \"%s\".', \$source));", $install);

        $dup = (string) file_get_contents($root . 'Service/DuplicateDetector.php');
        self::assertStringContainsString('if (count($bucketCandidates) >= 2)', $dup);

        $adapter = (string) file_get_contents($root . 'Storage/ConfinedLocalFilesystemAdapter.php');
        self::assertStringContainsString("PHP_OS_FAMILY === 'Darwin'", $adapter);

        $editor = (string) file_get_contents($root . 'Controller/ImageEditorController.php');
        self::assertStringContainsString('$this->filenameNormalizer->normalizeForUpload($base . \'.\' . $ext, $profile, PathNormalizer::basenameUtf8($dir), $requestDate);', $editor);

        $zip = (string) file_get_contents($root . 'Service/ZipArchiveService.php');
        self::assertStringContainsString('$totalBytes > $maxBytes - $actualBytes', $zip);
        self::assertStringContainsString('$cumulativeFinalBytes = ($finalBytes > PHP_INT_MAX - $cumulativeFinalBytes)', $zip);
    }
}
