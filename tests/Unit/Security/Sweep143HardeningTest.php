<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

final class Sweep143HardeningTest extends TestCase
{
    public function testCloudErrorClassifierAuthorizationSpacesBearerQuoteXmlAndExtendedKeys(): void
    {
        $classifier = new CloudErrorClassifier(null, true);

        $redacted = $classifier->sanitizeDiagnosticText(
            "Authorization : Bearer topSecretJwt99\nX-Goog-Credential=googCred12; passphrase: myPassphrase; x-amz-server-side-encryption-customer-key: ssecKey44; Bearer abc\"def; <ns:AWSAccessKeyId xmlns=\"x\">AKIAEXAMPLE123</ns:AWSAccessKeyId>; &lt;SecretAccessKey&gt;xmlSec99",
        );
        self::assertStringNotContainsString('topSecretJwt99', $redacted);
        self::assertStringNotContainsString('googCred12', $redacted);
        self::assertStringNotContainsString('myPassphrase', $redacted);
        self::assertStringNotContainsString('ssecKey44', $redacted);
        self::assertStringNotContainsString('abc"def', $redacted);
        self::assertStringNotContainsString('AKIAEXAMPLE123', $redacted);
        self::assertStringNotContainsString('xmlSec99', $redacted);
        self::assertSame(
            'continuation-token: nextPage123',
            $classifier->sanitizeDiagnosticText('continuation-token: nextPage123'),
        );
    }

    public function testDropzoneSafeInputAttributesSkipsNonScalarValues(): void
    {
        $ref = new ReflectionClass(DropzoneComponent::class);
        $comp = $ref->newInstanceWithoutConstructor();
        $prop = $ref->getProperty('inputAttr');
        $prop->setValue($comp, [
            'data-model' => 'logo',
            'data-bad-array' => ['x'],
            'data-bad-obj' => new stdClass(),
        ]);
        $safe = $comp->getSafeInputAttributes();
        self::assertSame(['data-model' => 'logo'], $safe);
    }

    public function testSweep143BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $presigned = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString('$expiresAt = $requestDate->getTimestamp() + $ttl;', $presigned);

        $trash = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('$copiedBytes = ($itemBytes > PHP_INT_MAX - $copiedBytes) ? PHP_INT_MAX : ($copiedBytes + $itemBytes);', $trash);
        self::assertStringContainsString("\$sourceState = \$filesystem->fileExists(\$failedDeletePath) ? 'present' : 'gone';", $trash);
        self::assertStringContainsString('$days = min(max(0, $overrideDays ?? (int) ($profile->trash[\'retention_days\'] ?? 30)), intdiv(PHP_INT_MAX, 86400));', $trash);
        self::assertStringContainsString('$this->quotaChecker?->invalidateQuotaCache($profile, $volume->name, $volume);', $trash);

        $rollback = (string) file_get_contents($root . 'Service/UploadRollbackService.php');
        self::assertStringContainsString('$this->trashManager->moveToTrash($profile, $cleanPath, $volume->name, null, $probe[\'size\'], false, null, $volume, $filesystem);', $rollback);
        self::assertStringContainsString('$this->quotaChecker->withQuotaLock($profile, $volume->name, $performDelete, true, $parentDir, $volume);', $rollback);

        $purgeCmd = (string) file_get_contents($root . 'Command/TrashPurgeCommand.php');
        self::assertStringContainsString('$days = min(max(0, $overrideDays ?? (int) ($profile->trash[\'retention_days\'] ?? 30)), intdiv(PHP_INT_MAX, 86400));', $purgeCmd);

        $uploadMgr = (string) file_get_contents($root . 'Service/UploadManager.php');
        self::assertStringContainsString('$effectiveDir = $this->resolveEffectiveUploadDir($profile, $cleanDir, $snapshotDate);', $uploadMgr);

        $warmup = (string) file_get_contents($root . 'Command/ThumbnailWarmupCommand.php');
        self::assertStringContainsString('$filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);', $warmup);

        $scanner = (string) file_get_contents($root . 'Service/ProfileFileScanner.php');
        self::assertStringContainsString('$filesystem = $this->volumeRegistry->getStorageFactory()->create($volume);', $scanner);
        self::assertStringContainsString('$bytes = ($safeSize > PHP_INT_MAX - $bytes) ? PHP_INT_MAX : ($bytes + $safeSize);', $scanner);

        $pass = (string) file_get_contents($root . 'DependencyInjection/Compiler/DetectExternalVotersPass.php');
        self::assertStringContainsString("\$auditVal = \$profileCfg['security']['audit_log'] ?? null;", $pass);

        $meta = (string) file_get_contents($root . 'Metadata/JsonFileMetadataStorage.php');
        self::assertStringContainsString('@chmod($tmpPath, 0600);', $meta);

        $cfg = (string) file_get_contents($root . 'DependencyInjection/Configuration.php');
        self::assertStringContainsString("'application/x-perl'", $cfg);
        self::assertStringContainsString("'application/x-ruby'", $cfg);
    }
}
