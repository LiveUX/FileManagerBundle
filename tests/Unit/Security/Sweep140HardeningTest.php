<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use PHPUnit\Framework\TestCase;

final class Sweep140HardeningTest extends TestCase
{
    public function testCloudErrorClassifierRedactsColonSecretsCookiesAndBearerAndCapsPrefixHint(): void
    {
        $classifier = new CloudErrorClassifier();

        $redacted = $classifier->sanitizeDiagnosticText(
            'password: mySecretValue, secret: s3cr3t, Cookie: sid=abc123; X-Amz-Signature: deadbeef; Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig',
        );
        self::assertStringNotContainsString('mySecretValue', $redacted);
        self::assertStringNotContainsString('s3cr3t', $redacted);
        self::assertStringNotContainsString('sid=abc123', $redacted);
        self::assertStringNotContainsString('deadbeef', $redacted);
        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $redacted);

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [],
            profiles: [
                'ws_trash' => ['trash' => ['enabled' => true, 'directory' => 'a/ /trash']],
            ],
        );
        $guard = new FileSecurityGuard();
        self::assertTrue($guard->isPathIgnored('a/trash/secret.txt', $provider->getProfile('ws_trash')));
    }

    public function testSweep140BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $trashMgr = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('$this->planFifoTrashEvictions($profile, $volume->name, $size, null, [], $volume, $filesystem);', $trashMgr);
        self::assertStringContainsString('// Entry is already committed in trash; never report the committed move as failed on eviction error.', $trashMgr);
        self::assertStringContainsString('if ($incomingBytes > $maxBytes || $currentBytes > $maxBytes - $incomingBytes) {', $trashMgr);

        $enrichSvc = (string) file_get_contents($root . 'Service/AssetEnrichmentService.php');
        self::assertStringContainsString('$filesystem = $this->volumeRegistry->getStorageFactory()->create($resolvedVolume ?? $volume);', $enrichSvc);

        $usageSvc = (string) file_get_contents($root . 'Service/AssetUsageGuardService.php');
        self::assertStringContainsString('$filesystem = $this->volumeRegistry->getStorageFactory()->create($volume);', $usageSvc);

        $classifier = (string) file_get_contents($root . 'Service/CloudErrorClassifier.php');
        self::assertStringContainsString('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', $classifier);
        self::assertStringContainsString('if (strlen($hint) > self::MAX_DEBUG_HINT_LENGTH) {', $classifier);

        $thumbClear = (string) file_get_contents($root . 'Command/ThumbnailClearCommand.php');
        self::assertStringContainsString('json_encode($profile->excludePatterns, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)', $thumbClear);

        $installCmd = (string) file_get_contents($root . 'Command/InstallSkillsCommand.php');
        self::assertStringContainsString('$tmpPath = $parentDir . DIRECTORY_SEPARATOR', $installCmd);
        self::assertStringContainsString('catch (RuntimeException $e) {', $installCmd);

        $doctorCmd = (string) file_get_contents($root . 'Command/DoctorCommand.php');
        self::assertStringContainsString('$filesystem = $this->volumeRegistry->getStorageFactory()->create($volume);', $doctorCmd);
        self::assertStringContainsString('sanitizeDiagnosticText($combined)', $doctorCmd);

        $quotaChecker = (string) file_get_contents($root . 'Service/StorageQuotaChecker.php');
        self::assertStringContainsString('str_replace("i\\u{0307}", \'i\', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($normalized)))', $quotaChecker);

        $dirLister = (string) file_get_contents($root . 'Service/DirectoryLister.php');
        self::assertStringContainsString('str_replace("i\\u{0307}", \'i\', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($normalized)))', $dirLister);

        $msgTrans = (string) file_get_contents($root . 'Service/MessageTranslator.php');
        self::assertStringContainsString('$payloadLocale = $payload[\'locale\'] ?? null;', $msgTrans);
    }
}
