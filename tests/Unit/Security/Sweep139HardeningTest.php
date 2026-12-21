<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use PHPUnit\Framework\TestCase;

final class Sweep139HardeningTest extends TestCase
{
    public function testFileSecurityGuardSkeletonAndDottedIRegressions(): void
    {
        $guard = new FileSecurityGuard();
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [],
            profiles: [
                'spaced_trash' => ['trash' => ['enabled' => true, 'directory' => 'my trash/sub']],
                'zw_trash' => ['trash' => ['enabled' => true, 'directory' => "s\u{200B}ecret/trash"]],
                'tr_trash' => ['trash' => ['enabled' => true, 'directory' => "S\u{0130}stem/Trash"]],
            ],
        );

        self::assertTrue($guard->isPathIgnored('mytrash/sub/file.txt', $provider->getProfile('spaced_trash')));
        self::assertTrue($guard->isPathIgnored('secret/trash/file.txt', $provider->getProfile('zw_trash')));
        self::assertTrue($guard->isPathIgnored("si\u{0307}stem/trash/file.txt", $provider->getProfile('tr_trash')));

        self::assertSame(
            CloudPathReservationStore::normalizeEntryKey("S\u{0130}stem.txt"),
            CloudPathReservationStore::normalizeEntryKey("si\u{0307}stem.txt"),
        );

        $blocked = false;
        try {
            $guard->assertSafeFilename("shell.\u{0130}ni");
        } catch (UploadValidationException) {
            $blocked = true;
        }
        self::assertTrue($blocked, 'Expected shell.İni to be blocked via simple lowercase folding.');
    }

    public function testSweep139BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $trashMgr = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('$this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);', $trashMgr);
        self::assertStringContainsString('$this->moveItem($filesystem, $volume, $payloadPath, $cleanPath, $isFolder, null, $rollbackStarted);', $trashMgr);
        self::assertStringContainsString('if ($filesystem->fileExists($candidate) || $filesystem->directoryExists($candidate)) {', $trashMgr);

        $opsSvc = (string) file_get_contents($root . 'Service/FileOperationsService.php');
        self::assertStringContainsString('$sourceVolume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $sourceVolumeName, $snapshotDate);', $opsSvc);
        self::assertStringContainsString("'sourceFs' => \$this->volumeRegistry->getFilesystemWithContext(\$profile, \$sourceVolume->name, \$snapshotDate),", $opsSvc);

        $zipSvc = (string) file_get_contents($root . 'Service/ZipArchiveService.php');
        self::assertStringContainsString('$volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);', $zipSvc);
        self::assertStringContainsString('$filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);', $zipSvc);

        $rollbackSvc = (string) file_get_contents($root . 'Service/UploadRollbackService.php');
        self::assertStringContainsString('$volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);', $rollbackSvc);

        $jsonMeta = (string) file_get_contents($root . 'Metadata/JsonFileMetadataStorage.php');
        self::assertStringContainsString('JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE', $jsonMeta);

        $thumbMgr = (string) file_get_contents($root . 'Thumbnail/ThumbnailManager.php');
        self::assertStringContainsString("PathNormalizer::foldCaseInsensitivePath(rtrim(str_replace('\\\\', '/', \$profile->basePath), '/'))", $thumbMgr);
    }
}
