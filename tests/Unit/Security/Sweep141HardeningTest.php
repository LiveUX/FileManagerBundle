<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class Sweep141HardeningTest extends TestCase
{
    public function testCloudErrorClassifierRedactsQuotedCompoundEscapedSecretsAndSanitizesAwsCode(): void
    {
        $classifier = new CloudErrorClassifier(null, true);

        $redacted = $classifier->sanitizeDiagnosticText(
            'secret: "my secret\\"123", client_secret: "superHidden", api_key="k1 k2", SecretAccessKey: awsSec99, SessionToken: tok88, signature: sig77, Bearer "eyJhbGciOiJIUzI1NiJ9.payload.sig", {"client_secret":"json\\"Hidden"}',
        );
        self::assertStringNotContainsString('my secret', $redacted);
        self::assertStringNotContainsString('123', $redacted);
        self::assertStringNotContainsString('superHidden', $redacted);
        self::assertStringNotContainsString('k1 k2', $redacted);
        self::assertStringNotContainsString('awsSec99', $redacted);
        self::assertStringNotContainsString('tok88', $redacted);
        self::assertStringNotContainsString('sig77', $redacted);
        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $redacted);
        self::assertStringNotContainsString('json\\', $redacted);
        self::assertStringNotContainsString('Hidden', $redacted);

        $badCodeException = new class('Boom') extends RuntimeException {
            public function getAwsErrorCode(): string
            {
                return "BadCode<script>\n";
            }
        };
        $classified = $classifier->classify($badCodeException);
        self::assertNull($classified['providerCode']);
        self::assertStringNotContainsString('<script>', (string) $classified['debugHint']);
        self::assertStringNotContainsString("\n", (string) $classified['debugHint']);
    }

    public function testFileSecurityGuardTrashDirFallbackForEmptyAndParentTraversal(): void
    {
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [],
            profiles: [
                'empty_trash' => ['trash' => ['enabled' => true, 'directory' => '   / / . ']],
                'traversal_trash' => ['trash' => ['enabled' => true, 'directory' => '../secret']],
            ],
        );
        $guard = new FileSecurityGuard();

        self::assertTrue($guard->isPathIgnored('.trash/file.txt', $provider->getProfile('empty_trash')));
        self::assertFalse($guard->isPathIgnored('normal.txt', $provider->getProfile('empty_trash')));
        self::assertTrue($guard->isPathIgnored('.trash/file.txt', $provider->getProfile('traversal_trash')));
        self::assertFalse($guard->isPathIgnored('secret/file.txt', $provider->getProfile('traversal_trash')));
    }

    public function testSweep141BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $trashMgr = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('private function orderBatchDeletedFirst(', $trashMgr);
        self::assertStringContainsString('private function resetAfterFailedEviction(', $trashMgr);
        self::assertStringContainsString('private function listTrashForPlanning(ProfileConfig $profile, VolumeConfig $volume, ?FilesystemOperator $resolvedFilesystem = null): array', $trashMgr);
        self::assertStringContainsString('$this->listTrash($profile, $volume->name, $enforceVoter, $volume, $filesystem)', $trashMgr);

        $classifier = (string) file_get_contents($root . 'Service/CloudErrorClassifier.php');
        self::assertStringNotContainsString('collectCombinedMessage(', $classifier);
        self::assertStringContainsString('private function classifyFromSignals(array $signals): array', $classifier);

        $installCmd = (string) file_get_contents($root . 'Command/InstallSkillsCommand.php');
        self::assertStringContainsString('backup kept at', $installCmd);
        self::assertStringContainsString('if (!@unlink($path)) {', $installCmd);

        $statsCmd = (string) file_get_contents($root . 'Command/StorageStatsCommand.php');
        self::assertStringContainsString('catch (Throwable $e)', $statsCmd);

        $browserComp = (string) file_get_contents($root . 'Twig/Components/BrowserComponent.php');
        self::assertStringContainsString('$this->cachedActiveVolume = $activeVol;', $browserComp);

        $presigned = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString('$this->prepareSafeFilename($profile, $filename, $folderName, $requestDate)', $presigned);

        $uploadMgr = (string) file_get_contents($root . 'Service/UploadManager.php');
        self::assertStringContainsString('$this->filenameNormalizer->normalizeForUpload($clientName, $profile, PathNormalizer::basenameUtf8($effectiveDir), $fixedDate)', $uploadMgr);

        $quota = (string) file_get_contents($root . 'Service/StorageQuotaChecker.php');
        self::assertStringContainsString("if (\$normalized === '') {\n                return '.trash';\n            }", $quota);

        $lister = (string) file_get_contents($root . 'Service/DirectoryLister.php');
        self::assertStringContainsString("if (\$normalized === '') {\n                return '.trash';\n            }", $lister);

        $optimize = (string) file_get_contents($root . 'Command/OptimizeImagesCommand.php');
        self::assertStringContainsString('volumeUsesDateTokens($profile, $volume->name)', $optimize);
        self::assertStringContainsString('VolumeConfig $volume,', $optimize);

        $thumbClear = (string) file_get_contents($root . 'Command/ThumbnailClearCommand.php');
        self::assertStringContainsString('volumeUsesDateTokens($profile, $volume->name)', $thumbClear);
        self::assertStringContainsString("trim(str_replace('\\\\', '/', \$profile->basePath), '/')", $thumbClear);
    }
}
