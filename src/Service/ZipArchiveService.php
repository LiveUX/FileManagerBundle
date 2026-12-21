<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use DateTimeImmutable;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Event\FolderCreatedEvent;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\ManagedLocalScanner;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;
use ZipArchive;

/**
 * Handles ZIP creation (multi-file download) and opt-in hardened ZIP extraction
 * (immune to Zip-Slip, Zip-Bomb, Unix symlinks, and CVE-2026-81891 MIME/extension bypasses).
 * Gracefully degrades when PHP ext-zip is not installed.
 */
final readonly class ZipArchiveService
{
    private const array PRECOMPRESSED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'webp', 'avif', 'gif', 'heic', 'heif',
        'mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi',
        'mp3', 'aac', 'm4a', 'ogg', 'flac', 'opus',
        'zip', 'gz', 'bz2', 'xz', '7z', 'rar', 'zst', 'br',
        'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'woff2',
    ];

    private FileManagerAuthorizer $authorizer;

    public function __construct(
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private SvgSanitizer $svgSanitizer = new SvgSanitizer(),
        ?AuthorizationCheckerInterface $authChecker = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?StorageQuotaChecker $quotaChecker = null,
        private ImageOptimizer $imageOptimizer = new ImageOptimizer(),
        private ?DuplicateDetector $duplicateDetector = null,
        private ?AssetUsageGuardService $usageGuard = null,
        private ?FlysystemStorageFactory $storageFactory = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function isZipArchiveAvailable(): bool
    {
        return class_exists(ZipArchive::class);
    }

    public function isAvailableForProfile(ProfileConfig $profile): bool
    {
        if (($profile->zip['enabled'] ?? true) !== true) {
            return false;
        }

        return $this->isZipArchiveAvailable();
    }

    public function isExtractAvailableForProfile(ProfileConfig $profile): bool
    {
        if (($profile->zip['allow_extract'] ?? false) !== true) {
            return false;
        }

        return $this->isZipArchiveAvailable();
    }

    /**
     * @param list<string> $paths
     */
    public function createTempZip(ProfileConfig $profile, array $paths, ?string $volumeName = null, ?DateTimeImmutable $fixedDate = null): string
    {
        if (!$this->isAvailableForProfile($profile)) {
            throw new FileManagerException('ZIP download is disabled or PHP ext-zip is not available on this server.', 'errors.zip_unavailable');
        }

        $maxFiles = max(1, (int) ($profile->zip['max_files'] ?? 100));
        $maxBytes = ByteSizeParser::parse((string) ($profile->zip['max_total_size'] ?? '250M'));
        $snapshotDate = $fixedDate ?? new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);

        $entriesToZip = $this->expandPathsForZip($filesystem, $profile, $volume->name, $paths, $maxFiles, $volume);
        if ($entriesToZip === []) {
            throw new FileManagerException('No valid files found to include in ZIP archive.', 'errors.zip_no_files');
        }

        $tempFile = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_');
        if ($tempFile === false) {
            throw new FileManagerException('Unable to allocate temporary file for ZIP archive.', 'errors.zip_create_failed');
        }

        $zip = new ZipArchive();
        if ($zip->open($tempFile, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tempFile);
            throw new FileManagerException('Unable to open temporary ZIP archive.', 'errors.zip_create_failed');
        }

        $totalBytes = 0;
        $usedNames = [];
        $stagedTemps = [];
        $closed = false;
        $isManagedLocal = $this->volumeRegistry->isManagedLocalFilesystem($volume, $filesystem);
        $resolvedLocalRoot = $isManagedLocal && $volume->path !== null
            ? PathNormalizer::resolveConfinedLocalDirectory($volume->path, '')
            : null;

        try {
            $prefetchedCloud = $this->prefetchCloudZipEntries(
                $volume,
                $filesystem,
                $entriesToZip,
                $maxBytes,
                $stagedTemps,
            );

            foreach ($entriesToZip as $item) {
                $cleanPath = $item['storagePath'];
                $entryName = $this->deduplicateName($item['zipPath'], $usedNames);
                $preResolvedLocal = $item['localFile'] ?? null;
                $localFile = $preResolvedLocal ?? ($isManagedLocal
                    ? $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $cleanPath, $resolvedLocalRoot)
                    : null);

                if ($localFile !== null && is_readable($localFile)) {
                    $fileBytes = @filesize($localFile);
                    $actualBytes = is_int($fileBytes) ? $fileBytes : ($item['size'] ?? $filesystem->fileSize($cleanPath));
                    if ($maxBytes > 0 && ($actualBytes > $maxBytes || $totalBytes > $maxBytes - $actualBytes)) {
                        throw new FileManagerException('Selected files exceed the maximum allowed ZIP archive size.', 'errors.zip_max_size');
                    }
                    $totalBytes = ($actualBytes > PHP_INT_MAX - $totalBytes) ? PHP_INT_MAX : ($totalBytes + $actualBytes);
                    $this->addArchiveEntry($zip, $localFile, $entryName);
                    continue;
                }

                if (isset($prefetchedCloud[$cleanPath])) {
                    $pre = $prefetchedCloud[$cleanPath];
                    if ($maxBytes > 0 && ($pre['bytes'] > $maxBytes || $totalBytes > $maxBytes - $pre['bytes'])) {
                        throw new FileManagerException('Selected files exceed the maximum allowed ZIP archive size.', 'errors.zip_max_size');
                    }
                    $totalBytes = ($pre['bytes'] > PHP_INT_MAX - $totalBytes) ? PHP_INT_MAX : ($totalBytes + $pre['bytes']);
                    $this->addArchiveEntry($zip, $pre['path'], $entryName);
                    continue;
                }

                $declaredSize = $item['size'] ?? $filesystem->fileSize($cleanPath);
                if ($maxBytes > 0 && ($declaredSize > $maxBytes || $totalBytes > $maxBytes - $declaredSize)) {
                    throw new FileManagerException('Selected files exceed the maximum allowed ZIP archive size.', 'errors.zip_max_size');
                }

                $remainingBudget = $maxBytes > 0 ? max(1, $maxBytes - $totalBytes) : 262144000;
                $staged = $this->stageFileToTemp($filesystem, $cleanPath, $remainingBudget);
                $entryTemp = $staged['path'];
                $stagedTemps[] = $entryTemp;
                $totalBytes = ($staged['bytes'] > PHP_INT_MAX - $totalBytes) ? PHP_INT_MAX : ($totalBytes + $staged['bytes']);
                if ($maxBytes > 0 && $totalBytes > $maxBytes) {
                    throw new FileManagerException('Selected files exceed the maximum allowed ZIP archive size.', 'errors.zip_max_size');
                }
                $this->addArchiveEntry($zip, $entryTemp, $entryName);
            }
            $closedOk = $zip->close();
            $closed = true;
            if (!$closedOk) {
                throw new FileManagerException('Unable to finalize temporary ZIP archive.', 'errors.zip_create_failed');
            }
        } catch (Throwable $e) {
            if (!$closed) {
                try {
                    $zip->unchangeAll();
                    @$zip->close();
                } catch (Throwable) {
                    // Ignore secondary close errors during cleanup.
                }
            }
            @unlink($tempFile);
            throw $e;
        } finally {
            foreach ($stagedTemps as $staged) {
                @unlink($staged);
            }
        }

        return $tempFile;
    }

    private function addArchiveEntry(ZipArchive $zip, string $sourceFilePath, string $entryName): void
    {
        if (!$zip->addFile($sourceFilePath, $entryName)) {
            throw new FileManagerException('Unable to add file to ZIP archive.', 'errors.zip_create_failed');
        }
        if (in_array(PathNormalizer::extensionUtf8($entryName), self::PRECOMPRESSED_EXTENSIONS, true)) {
            $zip->setCompressionName($entryName, ZipArchive::CM_STORE);
        }
    }

    /**
     * Pre-downloads cloud S3 entries concurrently via `Aws\CommandPool` (concurrency 6) so multi-file
     * cloud ZIP builds avoid sequential GetObject latency while honoring max_total_size bounds.
     *
     * @param list<array{storagePath: string, zipPath: string, size: ?int}> $entries
     * @param list<string>                                                  $stagedTemps
     *
     * @return array<string, array{path: string, bytes: int}>
     */
    private function prefetchCloudZipEntries(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        array $entries,
        int $maxBytes,
        array &$stagedTemps,
    ): array {
        if (
            $this->storageFactory === null
            || count($entries) < 2
            || !$this->storageFactory->canRunS3CommandPool($volume, $filesystem)
        ) {
            return [];
        }

        $targets = [];
        $tempMap = [];
        $plannedTotal = 0;
        $perFileBudget = $maxBytes > 0 ? $maxBytes : 262144000;

        foreach ($entries as $item) {
            $path = $item['storagePath'];
            if (isset($tempMap[$path])) {
                continue;
            }
            if ($item['size'] !== null) {
                $plannedTotal += $item['size'];
                if ($maxBytes > 0 && $plannedTotal > $maxBytes) {
                    throw new FileManagerException('Selected files exceed the maximum allowed ZIP archive size.', 'errors.zip_max_size');
                }
            }
            $entryTemp = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_zipitem_');
            if ($entryTemp === false) {
                return [];
            }
            $stagedTemps[] = $entryTemp;
            $tempMap[$path] = $entryTemp;
            $targets[] = [
                'path' => $path,
                'tempFile' => $entryTemp,
                'maxBytes' => $perFileBudget,
            ];
        }

        if (count($targets) < 2) {
            return [];
        }

        $batch = $this->storageFactory->batchDownloadS3ObjectsToTemp($volume, $targets, $filesystem, 6, $maxBytes);
        if ($batch['exceededTotal'] || $batch['oversized'] !== []) {
            throw new FileManagerException('Selected files exceed the maximum allowed ZIP archive size.', 'errors.zip_max_size');
        }

        $prefetched = [];
        foreach ($batch['files'] as $path => $bytes) {
            if (isset($tempMap[$path]) && is_file($tempMap[$path])) {
                $prefetched[$path] = ['path' => $tempMap[$path], 'bytes' => $bytes];
            }
        }

        return $prefetched;
    }

    /**
     * @return array{path: string, bytes: int}
     */
    private function stageFileToTemp(FilesystemOperator $filesystem, string $cleanPath, int $maxBytes): array
    {
        $in = $filesystem->readStream($cleanPath);
        if (!is_resource($in)) {
            throw new FileManagerException('Unable to read file for ZIP archive.', 'errors.zip_create_failed');
        }

        $entryTemp = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_zipitem_');
        if ($entryTemp === false) {
            fclose($in);

            throw new FileManagerException('Unable to allocate temporary file for ZIP archive.', 'errors.zip_create_failed');
        }

        $out = fopen($entryTemp, 'wb');
        if ($out === false) {
            fclose($in);
            @unlink($entryTemp);

            throw new FileManagerException('Unable to read file for ZIP archive.', 'errors.zip_create_failed');
        }

        $copied = 0;
        try {
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    throw new FileManagerException('Unable to read file stream for ZIP archive.', 'errors.zip_create_failed');
                }
                if ($chunk === '') {
                    if (feof($in)) {
                        break;
                    }
                    throw new FileManagerException('Unexpected empty read while building ZIP archive.', 'errors.zip_create_failed');
                }
                $copied += strlen($chunk);
                if ($maxBytes > 0 && $copied > $maxBytes) {
                    throw new FileManagerException('Selected files exceed the maximum allowed ZIP archive size.', 'errors.zip_max_size');
                }
                $written = fwrite($out, $chunk);
                if ($written === false || $written !== strlen($chunk)) {
                    throw new FileManagerException('Unable to write temporary ZIP archive.', 'errors.zip_create_failed');
                }
            }
        } catch (Throwable $e) {
            fclose($in);
            fclose($out);
            @unlink($entryTemp);
            throw $e;
        }

        fclose($in);
        fclose($out);

        return ['path' => $entryTemp, 'bytes' => $copied];
    }

    private const int MAX_SCAN_ITERATIONS = 50000;

    /**
     * Expands selected files and folders (recursively) into validated ZIP entries, honoring ignore rules,
     * safe filename rules, per-child voter permissions, and max_files.
     *
     * @param list<string> $paths
     *
     * @return list<array{storagePath: string, zipPath: string, size: ?int}>
     */
    private function expandPathsForZip(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        string $volumeName,
        array $paths,
        int $maxFiles,
        ?VolumeConfig $resolvedVolume = null,
    ): array {
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $isRemote = !$volume->isLocalFilesystem();
        $entries = [];
        $seenStorage = [];
        $iterations = 0;

        $normalizedPaths = [];
        foreach ($paths as $rawPath) {
            $cleanPath = $this->pathNormalizer->normalize($rawPath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volumeName);
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::DOWNLOAD_ZIP, $cleanPath, $volumeName);
            if ($cleanPath !== '') {
                $normalizedPaths[] = $cleanPath;
            }
        }

        $prefetchedHeads = ($isRemote && count($normalizedPaths) >= 2 && $this->storageFactory !== null)
            ? $this->storageFactory->batchHeadS3Objects($volume, $normalizedPaths, $filesystem, 6)
            : [];

        foreach ($normalizedPaths as $cleanPath) {
            $s3Head = $prefetchedHeads[$cleanPath] ?? ($isRemote ? $this->storageFactory?->headS3Object($volume, $cleanPath, $filesystem) : null);
            $isFile = $s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($cleanPath);
            if ($isFile) {
                $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($cleanPath));
                if (isset($seenStorage[$cleanPath])) {
                    continue;
                }
                $seenStorage[$cleanPath] = true;
                $entries[] = [
                    'storagePath' => $cleanPath,
                    'zipPath' => $this->sanitizeZipSegment(PathNormalizer::basenameUtf8($cleanPath)),
                    'size' => $s3Head !== null ? $s3Head['size'] : null,
                ];
                if (count($entries) > $maxFiles) {
                    throw new FileManagerException(sprintf('Maximum %d files can be zipped at once.', $maxFiles), 'errors.zip_max_files', ['%max%' => $maxFiles]);
                }
                continue;
            }

            if ($s3Head === null && !$filesystem->directoryExists($cleanPath)) {
                continue;
            }

            $rootSeg = $this->sanitizeZipSegment(PathNormalizer::basenameUtf8($cleanPath));
            $capHit = false;
            $handledLocal = ManagedLocalScanner::walk(
                $this->volumeRegistry,
                $this->pathNormalizer,
                $volume,
                $filesystem,
                $cleanPath,
                fn (string $relPath, string $name): bool => $this->fileSecurityGuard->isChildSegmentIgnored($relPath, $name, $profile),
                function (string $childPath, string $name, bool $isDir, int $size, int $mtime, string $childAbs) use (
                    &$iterations,
                    &$seenStorage,
                    &$entries,
                    &$capHit,
                    $profile,
                    $volumeName,
                    $cleanPath,
                    $rootSeg,
                    $maxFiles,
                ): bool {
                    unset($mtime);
                    if (++$iterations > self::MAX_SCAN_ITERATIONS) {
                        $capHit = true;

                        return false;
                    }
                    if ($isDir) {
                        return true;
                    }
                    try {
                        $this->fileSecurityGuard->assertSafeFilename($name);
                    } catch (FileManagerException) {
                        return true;
                    }
                    if (
                        !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $childPath, $volumeName)
                        || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DOWNLOAD_ZIP, $childPath, $volumeName)
                    ) {
                        return true;
                    }
                    if (isset($seenStorage[$childPath])) {
                        return true;
                    }
                    $rel = ltrim(substr($childPath, strlen($cleanPath)), '/');
                    if ($rel === '') {
                        return true;
                    }
                    $safeParts = array_map($this->sanitizeZipSegment(...), explode('/', $rel));
                    $seenStorage[$childPath] = true;
                    $entries[] = [
                        'storagePath' => $childPath,
                        'zipPath' => $rootSeg . '/' . implode('/', $safeParts),
                        'size' => $size,
                        'localFile' => $childAbs,
                    ];
                    if (count($entries) > $maxFiles) {
                        throw new FileManagerException(sprintf('Maximum %d files can be zipped at once.', $maxFiles), 'errors.zip_max_files', ['%max%' => $maxFiles]);
                    }

                    return true;
                },
                self::MAX_SCAN_ITERATIONS * 2,
                $capHit,
            );
            if ($handledLocal) {
                if ($capHit) {
                    break;
                }
                continue;
            }

            foreach ($filesystem->listContents($cleanPath, true) as $attr) {
                if (++$iterations > self::MAX_SCAN_ITERATIONS) {
                    break 2;
                }
                if (!$attr instanceof FileAttributes) {
                    continue;
                }

                try {
                    $childPath = $this->pathNormalizer->normalize($attr->path());
                    $this->fileSecurityGuard->assertAccessiblePath($childPath, $profile);
                    $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($childPath));
                } catch (FileManagerException) {
                    continue;
                }

                if (
                    !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $childPath, $volumeName)
                    || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DOWNLOAD_ZIP, $childPath, $volumeName)
                ) {
                    continue;
                }

                if (isset($seenStorage[$childPath])) {
                    continue;
                }

                $rel = ltrim(substr($childPath, strlen($cleanPath)), '/');
                if ($rel === '') {
                    continue;
                }

                $safeParts = array_map($this->sanitizeZipSegment(...), explode('/', $rel));
                $seenStorage[$childPath] = true;
                $entries[] = [
                    'storagePath' => $childPath,
                    'zipPath' => $rootSeg . '/' . implode('/', $safeParts),
                    'size' => $attr->fileSize(),
                ];

                if (count($entries) > $maxFiles) {
                    throw new FileManagerException(sprintf('Maximum %d files can be zipped at once.', $maxFiles), 'errors.zip_max_files', ['%max%' => $maxFiles]);
                }
            }
        }

        return $entries;
    }

    private function sanitizeZipSegment(string $segment): string
    {
        $nfc = UnicodeHelper::toNfc($segment);
        $clean = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\/\\\\]+/u', '_', $nfc) ?? 'file';
        $clean = UnicodeHelper::trimEdgeInvisiblesAndDots(ltrim($clean, ".\u{FF0E}\u{3002}\u{FF61}\u{FE52}\u{2024}"));

        return $clean !== '' ? $clean : 'file';
    }

    /**
     * Hardened opt-in ZIP extraction with 7-layer security defense:
     * 1. Opt-in profile toggle + ext-zip check + EXTRACT_ZIP voter check.
     * 2. Entry count cap.
     * 3. Unix symlink rejection.
     * 4. Zip-Slip path normalization & boundary check.
     * 5. CVE-2026-81891 / RCE guard: FileSecurityGuard + magic-bytes MIME + SVG sanitization.
     * 6. Zip-Bomb defense: streamed byte cap + compression ratio cap.
     * 7. Storage quota enforcement + cache invalidation events.
     *
     * @return array{extracted: int, skipped: int, targetDir: string}
     */
    public function extractArchive(
        ProfileConfig $profile,
        string $archivePath,
        ?string $targetDir = null,
        ?string $volumeName = null,
    ): array {
        if (!$this->isExtractAvailableForProfile($profile)) {
            throw new FileManagerException('ZIP extraction is disabled or PHP ext-zip is not available on this server.', 'errors.zip_extract_disabled');
        }

        $cleanArchive = $this->pathNormalizer->normalize($archivePath);
        $this->fileSecurityGuard->assertAccessiblePath($cleanArchive, $profile);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $this->assertExtractGranted($profile, $cleanArchive, $volume->name);

        if ($cleanArchive === '' || PathNormalizer::extensionUtf8($cleanArchive) !== 'zip') {
            throw new FileManagerException('Only .zip archives can be extracted.', 'errors.zip_invalid_archive');
        }

        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        if (!$filesystem->fileExists($cleanArchive)) {
            throw new FileManagerException('Archive file not found.', 'errors.file_not_found');
        }

        $destBase = $this->resolveExtractDestination($cleanArchive, $targetDir, $profile);
        $this->assertExtractGranted($profile, $destBase, $volume->name);
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $destBase, $volume->name);
        /** @var array<string, true> $verifiedAncestorDirs */
        $verifiedAncestorDirs = [];
        /** @var array<string, true> $verifiedCreatableSubdirs */
        $verifiedCreatableSubdirs = [];
        $this->assertNoAncestorFileCollision($filesystem, $destBase, $verifiedAncestorDirs, null, $profile, $volume);
        $this->assertArchiveSubdirCreationAllowed($filesystem, $profile, $destBase, $volume->name, $verifiedCreatableSubdirs);
        $maxExtractTotal = ByteSizeParser::parse((string) ($profile->zip['max_extract_size'] ?? '100M'));
        $maxArchiveBytes = $maxExtractTotal > 0 ? $maxExtractTotal : 104857600;
        [$archivePathOnDisk, $cleanupArchiveTemp] = $this->resolveArchiveForExtraction($volume, $filesystem, $cleanArchive, $maxArchiveBytes);

        $zip = new ZipArchive();
        if ($zip->open($archivePathOnDisk, ZipArchive::RDONLY) !== true) {
            if ($cleanupArchiveTemp) {
                @unlink($archivePathOnDisk);
            }
            throw new FileManagerException('Unable to open ZIP archive.', 'errors.zip_invalid_archive');
        }

        $extracted = 0;
        $createdDirs = 0;
        /** @var list<FileUploadedEvent> $pendingUploadEvents */
        $pendingUploadEvents = [];
        $primaryException = null;
        try {
            $maxFiles = max(1, (int) ($profile->zip['max_extract_files'] ?? 200));
            if ($zip->numFiles > $maxFiles) {
                throw new FileManagerException(sprintf('Archive contains too many entries (maximum %d allowed).', $maxFiles), 'errors.zip_extract_too_many', ['%max%' => $maxFiles]);
            }

            // Fail closed on volumes whose quota scan hit MAX_SCANNED_ITEMS (`capped: true`)
            // and serialize the extraction under the per-volume quota lock to prevent parallel TOCTOU bypasses.
            $extractUnderLock = function () use (
                $zip,
                $profile,
                $volume,
                $filesystem,
                $destBase,
                $maxFiles,
                $maxExtractTotal,
                &$extracted,
                &$createdDirs,
                &$pendingUploadEvents,
                &$verifiedAncestorDirs,
                &$verifiedCreatableSubdirs,
            ): array {
                /** @var list<array{path: string, tempFile: string, contentType: string, canonical: string, finalBytes: int}> $pendingCloudWrites */
                $pendingCloudWrites = [];
                /** @var array<string, true> $pendingCloudPaths */
                $pendingCloudPaths = [];
                /** @var list<string> $deferredCloudDirs */
                $deferredCloudDirs = [];
                /** @var array<string, true> $nonEmptyCloudDirs */
                $nonEmptyCloudDirs = [];
                /** @var array<string, true> $createdDirPaths */
                $createdDirPaths = [];
                /** @var array<string, array<string, string>> $heldCloudReservations */
                $heldCloudReservations = [];
                /** @var array<string, array<string, array{path: string, leaseId: string, verifiedPaths: array<string, true>}>> $heldCloudDirLeases */
                $heldCloudDirLeases = [];

                try {
                    // Re-verify ancestor collision & creation permissions inside the lock so concurrent
                    // file creation between pre-check and lock acquisition cannot bypass confinement.
                    $verifiedAncestorDirs = [];
                    $verifiedCreatableSubdirs = [];
                    $this->assertNoAncestorFileCollision($filesystem, $destBase, $verifiedAncestorDirs, null, $profile, $volume);
                    $this->assertArchiveSubdirCreationAllowed($filesystem, $profile, $destBase, $volume->name, $verifiedCreatableSubdirs);
                    if (!$volume->isLocalFilesystem() && $destBase !== '') {
                        $this->reserveCloudExtractDirectoryChain($filesystem, $profile, $volume, $destBase, $heldCloudDirLeases);
                    }

                    $maxTotalBytes = $maxExtractTotal;
                    $effectiveMaxLabel = ($volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '')
                        ? trim($volume->uploadMaxSize)
                        : $profile->uploadMaxSize;
                    $maxSingleFileBytes = ByteSizeParser::parse($effectiveMaxLabel);
                    $maxRatio = max(1, (int) ($profile->zip['max_compression_ratio'] ?? 100));

                    // Fail closed on capped quota scans (MAX_SCANNED_ITEMS) and already-exceeded volumes in a single scan.
                    $quotaSummary = $this->quotaChecker?->assertAndGetQuotaSummary($profile, $volume->name, 0, $volume);
                    $quotaEnabled = ($quotaSummary['enabled'] ?? false) === true;
                    $initialUsedBytes = (int) ($quotaSummary['usedBytes'] ?? 0);
                    $maxQuotaBytes = (int) ($quotaSummary['maxBytes'] ?? 0);

                    $skipped = 0;
                    $cumulativeBytes = 0;
                    $cumulativeFinalBytes = 0;
                    $cumulativeNetDelta = 0;
                    $seenArchiveHashes = [];
                    $dupCheckEnabled = $this->duplicateDetector !== null
                        && $this->duplicateDetector->isEnabled($profile)
                        && $this->duplicateDetector->getPolicy($profile) === 'reject';
                    $volumeSizeIndex = $dupCheckEnabled ? $this->duplicateDetector->snapshotSizeIndex($profile, $volume->name) : [];
                    $volumePathHashes = [];
                    $destSnapshot = !$volume->isLocalFilesystem()
                        ? $this->snapshotExtractDestination($filesystem, $destBase)
                        : null;
                    $storageFactory = $this->storageFactory;
                    // Only buffer cloud writes in batches when we hold a complete destination snapshot so same-batch
                    // overwrite/ancestor/DELETE-voter/UsageGuard checks are guaranteed never to miss buffered paths.
                    $canBatchCloudWrites = $destSnapshot !== null
                        && !$volume->isLocalFilesystem()
                        && $storageFactory !== null
                        && $storageFactory->canRunS3CommandPool($volume, $filesystem);

                    $reserveInMemoryIndexes = static function (string $reservedPath, int $reservedBytes, ?string $reservedHash) use (
                        &$destSnapshot,
                        &$verifiedAncestorDirs,
                        &$createdDirPaths,
                        &$seenArchiveHashes,
                        &$volumeSizeIndex,
                        &$volumePathHashes,
                        $destBase,
                        $dupCheckEnabled,
                    ): void {
                        unset($verifiedAncestorDirs[$reservedPath]);
                        if ($destSnapshot !== null) {
                            $destSnapshot['files'][$reservedPath] = $reservedBytes;
                        }
                        $ancestorCursor = PathNormalizer::dirnameUtf8($reservedPath);
                        while ($ancestorCursor !== '' && $ancestorCursor !== $destBase && !isset($createdDirPaths[$ancestorCursor])) {
                            $createdDirPaths[$ancestorCursor] = true;
                            if ($destSnapshot !== null) {
                                $destSnapshot['dirs'][$ancestorCursor] = true;
                            }
                            $nextAnc = PathNormalizer::dirnameUtf8($ancestorCursor);
                            if ($nextAnc === $ancestorCursor) {
                                break;
                            }
                            $ancestorCursor = $nextAnc;
                        }
                        if ($dupCheckEnabled && $reservedHash !== null) {
                            $seenArchiveHashes[$reservedHash] = $reservedPath;
                            $volumeSizeIndex[$reservedBytes][] = $reservedPath;
                            $volumePathHashes[$reservedPath] = $reservedHash;
                        }
                    };

                    $recordPersistedEntry = static function (string $persistedPath, string $canonical, int $persistedBytes, string $persistedMime) use (
                        &$pendingUploadEvents,
                        &$extracted,
                        $profile,
                        $volume,
                    ): void {
                        $pendingUploadEvents[] = new FileUploadedEvent($profile, $volume, $persistedPath, $canonical, $persistedBytes, $persistedMime, true);
                        ++$extracted;
                    };

                    $flushPendingCloudWrites = static function () use (
                        &$pendingCloudWrites,
                        &$pendingCloudPaths,
                        $storageFactory,
                        $volume,
                        $filesystem,
                        $recordPersistedEntry,
                    ): void {
                        if ($pendingCloudWrites === []) {
                            return;
                        }
                        $batch = $pendingCloudWrites;
                        $pendingCloudWrites = [];
                        $pendingCloudPaths = [];
                        try {
                            $written = [];
                            if ($storageFactory !== null && count($batch) >= 2) {
                                $objects = [];
                                foreach ($batch as $entry) {
                                    $objects[] = [
                                        'path' => $entry['path'],
                                        'sourceFile' => $entry['tempFile'],
                                        'contentType' => $entry['contentType'],
                                    ];
                                }
                                $written = $storageFactory->batchWriteS3Objects($volume, $objects, $filesystem, 6);
                            }
                            // Record EVERY entry already persisted by batchWriteS3Objects() BEFORE running sequential
                            // fallbacks so a fallback exception never drops events/cache invalidation for written objects.
                            foreach ($batch as $entry) {
                                if (isset($written[$entry['path']])) {
                                    $recordPersistedEntry($entry['path'], $entry['canonical'], $entry['finalBytes'], $entry['contentType']);
                                }
                            }
                            foreach ($batch as $entry) {
                                if (isset($written[$entry['path']])) {
                                    continue;
                                }
                                $stream = fopen($entry['tempFile'], 'rb');
                                if ($stream === false) {
                                    throw new FileManagerException('Unable to read extracted entry.', 'errors.upload_stream_unreadable');
                                }
                                try {
                                    $filesystem->writeStream($entry['path'], $stream);
                                } finally {
                                    if (is_resource($stream)) {
                                        fclose($stream);
                                    }
                                }
                                $recordPersistedEntry($entry['path'], $entry['canonical'], $entry['finalBytes'], $entry['contentType']);
                            }
                        } finally {
                            foreach ($batch as $entry) {
                                @unlink($entry['tempFile']);
                            }
                        }
                    };
                    if ($canBatchCloudWrites) {
                        $this->preReserveCloudExtractCandidates(
                            $zip,
                            $filesystem,
                            $storageFactory,
                            $profile,
                            $volume,
                            $destBase,
                            $maxFiles,
                            $destSnapshot,
                            $heldCloudReservations,
                        );
                    }
                    for ($i = 0; $i < $zip->numFiles; ++$i) {
                        $stat = $zip->statIndex($i);
                        if (!is_array($stat)) {
                            ++$skipped;
                            continue;
                        }

                        $rawEntry = $stat['name'];
                        if ($this->isJunkArchiveEntry($rawEntry)) {
                            ++$skipped;
                            continue;
                        }

                        $this->assertNotSymlink($zip, $i);

                        if (str_ends_with($rawEntry, '/') || str_ends_with($rawEntry, '\\')) {
                            $cleanRelDir = $this->normalizeAndValidateArchivePath(rtrim($rawEntry, '/\\'), $profile, true);
                            if ($cleanRelDir !== '') {
                                $dirTarget = $this->pathNormalizer->join($destBase, $cleanRelDir);
                                $this->fileSecurityGuard->assertAccessiblePath($dirTarget, $profile);
                                $this->assertExtractGranted($profile, $dirTarget, $volume->name);
                                $this->assertNoAncestorFileCollision($filesystem, $dirTarget, $verifiedAncestorDirs, $destSnapshot, $profile, $volume, $createdDirPaths);
                                $this->assertArchiveSubdirCreationAllowed($filesystem, $profile, $dirTarget, $volume->name, $verifiedCreatableSubdirs, $destSnapshot);
                                if (!$volume->isLocalFilesystem()) {
                                    $this->reserveCloudExtractDirectoryChain($filesystem, $profile, $volume, $dirTarget, $heldCloudDirLeases);
                                }
                                if ($volume->isLocalFilesystem()) {
                                    $filesystem->createDirectory($dirTarget);
                                } elseif ($canBatchCloudWrites) {
                                    $deferredCloudDirs[] = $dirTarget;
                                } else {
                                    try {
                                        $filesystem->createDirectory($dirTarget);
                                    } catch (FilesystemException) {
                                        // Best-effort directory marker on MIME-restricted cloud buckets.
                                    }
                                }
                                $createdDirPaths[$dirTarget] = true;
                                if ($destSnapshot !== null) {
                                    $destSnapshot['dirs'][$dirTarget] = true;
                                }
                                ++$createdDirs;
                            }
                            continue;
                        }

                        $cleanRelFile = $this->normalizeAndValidateArchivePath($rawEntry, $profile, false);
                        $rawDestPath = $this->pathNormalizer->join($destBase, $cleanRelFile);
                        $this->fileSecurityGuard->assertAccessiblePath($rawDestPath, $profile);
                        $fileParentDir = PathNormalizer::dirnameUtf8($rawDestPath);
                        if ($fileParentDir !== $destBase) {
                            $this->assertExtractGranted($profile, $fileParentDir, $volume->name);
                            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $fileParentDir, $volume->name);
                            $this->assertNoAncestorFileCollision($filesystem, $fileParentDir, $verifiedAncestorDirs, $destSnapshot, $profile, $volume, $createdDirPaths);
                            $this->assertArchiveSubdirCreationAllowed($filesystem, $profile, $fileParentDir, $volume->name, $verifiedCreatableSubdirs, $destSnapshot);
                            if (!$volume->isLocalFilesystem() && $fileParentDir !== '') {
                                $this->reserveCloudExtractDirectoryChain($filesystem, $profile, $volume, $fileParentDir, $heldCloudDirLeases);
                            }
                        }
                        [$destPath, $isOverwriting, $preKnownExistingSize] = $this->resolveExtractFileCollision($filesystem, $rawDestPath, $profile->overwritePolicy, $destSnapshot, $profile, $volume, $createdDirPaths, $heldCloudReservations);
                        $this->fileSecurityGuard->assertAccessiblePath($destPath, $profile);
                        $this->assertExtractGranted($profile, $destPath, $volume->name);
                        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $destPath, $volume->name);
                        if ($isOverwriting) {
                            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $destPath, $volume->name);
                            $this->usageGuard?->assertAllowed($profile, $volume, $destPath, false, 'overwrite');
                        }

                        $compSize = $stat['comp_size'];
                        [$entryTemp] = $this->streamEntryWithBombGuard(
                            $zip,
                            $i,
                            $compSize,
                            $maxRatio,
                            $maxSingleFileBytes,
                            $maxTotalBytes,
                            $cumulativeBytes,
                        );

                        $handedToBatch = false;
                        try {
                            $preOptDestPath = $destPath;
                            $entryBase = PathNormalizer::basenameUtf8($destPath);
                            [$mime, $postOptDestPath, $entryHash] = $this->validateOptimizeAndConstrainExtractedFile($entryTemp, $entryBase, $destPath, $profile, $volume->name, $seenArchiveHashes, $volumeSizeIndex, $volumePathHashes);
                            if ($postOptDestPath !== $preOptDestPath) {
                                [$destPath, $isOverwriting, $preKnownExistingSize] = $this->resolveExtractFileCollision($filesystem, $postOptDestPath, $profile->overwritePolicy, $destSnapshot, $profile, $volume, $createdDirPaths, $heldCloudReservations);
                                $this->fileSecurityGuard->assertAccessiblePath($destPath, $profile);
                                $this->assertExtractGranted($profile, $destPath, $volume->name);
                                $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $destPath, $volume->name);
                                if ($isOverwriting) {
                                    $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $destPath, $volume->name);
                                    $this->usageGuard?->assertAllowed($profile, $volume, $destPath, false, 'overwrite');
                                }
                            } else {
                                $destPath = $postOptDestPath;
                            }
                            clearstatcache(true, $entryTemp);
                            $finalBytes = (int) filesize($entryTemp);
                            if ($maxSingleFileBytes > 0 && $finalBytes > $maxSingleFileBytes) {
                                $errName = PathNormalizer::basenameUtf8($destPath);
                                throw new UploadValidationException(sprintf('File "%s" exceeds maximum allowed size (%s).', $errName, $effectiveMaxLabel), 'errors.upload_too_large', ['%name%' => $errName, '%max%' => $effectiveMaxLabel]);
                            }
                            $cumulativeFinalBytes = ($finalBytes > PHP_INT_MAX - $cumulativeFinalBytes) ? PHP_INT_MAX : ($cumulativeFinalBytes + $finalBytes);
                            if ($maxTotalBytes > 0 && $cumulativeFinalBytes > $maxTotalBytes) {
                                throw new FileManagerException('Extracted archive exceeds maximum allowed size.', 'errors.zip_extract_too_large');
                            }
                            $existingBytes = 0;
                            if ($isOverwriting) {
                                if ($preKnownExistingSize !== null) {
                                    $existingBytes = $preKnownExistingSize;
                                } elseif ($filesystem->fileExists($destPath)) {
                                    $existingBytes = $filesystem->fileSize($destPath);
                                }
                            }
                            $netDelta = $finalBytes - $existingBytes;
                            $cumulativeNetDelta = ($netDelta > 0 && $cumulativeNetDelta > PHP_INT_MAX - $netDelta)
                                ? PHP_INT_MAX
                                : ($cumulativeNetDelta + $netDelta);
                            if ($quotaEnabled && $maxQuotaBytes > 0 && $netDelta > 0 && ($initialUsedBytes + $cumulativeNetDelta) > $maxQuotaBytes) {
                                $limitLabel = $profile->storageQuota ?? (string) $maxQuotaBytes;
                                throw new UploadValidationException(sprintf('Storage quota exceeded (limit: %s).', $limitLabel), 'errors.storage_quota_exceeded', ['%limit%' => $limitLabel]);
                            }

                            if (!$volume->isLocalFilesystem() && !$isOverwriting) {
                                [$destPath, $isOverwriting] = $this->claimCloudExtractTarget(
                                    $filesystem,
                                    $profile,
                                    $volume,
                                    $destPath,
                                    $createdDirPaths,
                                    $heldCloudReservations,
                                );
                            } elseif (!$volume->isLocalFilesystem()) {
                                $this->verifyAndReserveCloudOverwriteTarget(
                                    $filesystem,
                                    $profile,
                                    $volume,
                                    $destPath,
                                    $heldCloudReservations,
                                );
                            }

                            $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $destPath, $profile->basePath);
                            if ($canBatchCloudWrites) {
                                if (isset($pendingCloudPaths[$destPath])) {
                                    $flushPendingCloudWrites();
                                }
                                $pendingCloudWrites[] = [
                                    'path' => $destPath,
                                    'tempFile' => $entryTemp,
                                    'contentType' => $mime,
                                    'canonical' => $canonical,
                                    'finalBytes' => $finalBytes,
                                ];
                                $pendingCloudPaths[$destPath] = true;
                                $handedToBatch = true;
                                // Update in-memory collision, ancestor, and duplicate-hash indexes immediately so
                                // subsequent entries inside the same 12-item cloud batch honor overwrite/duplicate rules.
                                $reserveInMemoryIndexes($destPath, $finalBytes, $entryHash);
                                if (count($pendingCloudWrites) >= 12) {
                                    $flushPendingCloudWrites();
                                }
                                $dirMark = PathNormalizer::dirnameUtf8($destPath);
                                while ($dirMark !== '' && !isset($nonEmptyCloudDirs[$dirMark])) {
                                    $nonEmptyCloudDirs[$dirMark] = true;
                                    $nextMark = PathNormalizer::dirnameUtf8($dirMark);
                                    if ($nextMark === $dirMark) {
                                        break;
                                    }
                                    $dirMark = $nextMark;
                                }
                            } else {
                                $stream = fopen($entryTemp, 'rb');
                                if ($stream === false) {
                                    throw new FileManagerException('Unable to read extracted entry.', 'errors.upload_stream_unreadable');
                                }
                                try {
                                    $filesystem->writeStream($destPath, $stream);
                                } finally {
                                    if (is_resource($stream)) {
                                        fclose($stream);
                                    }
                                }
                                $reserveInMemoryIndexes($destPath, $finalBytes, $entryHash);
                                $recordPersistedEntry($destPath, $canonical, $finalBytes, $mime);
                            }
                        } finally {
                            if (!$handedToBatch) {
                                @unlink($entryTemp);
                            }
                        }
                    }

                    $flushPendingCloudWrites();
                    foreach ($deferredCloudDirs as $dirTarget) {
                        if (isset($nonEmptyCloudDirs[$dirTarget])) {
                            continue;
                        }
                        try {
                            $filesystem->createDirectory($dirTarget);
                        } catch (FilesystemException) {
                            // Best-effort directory marker on MIME-restricted cloud buckets.
                        }
                    }

                    return [
                        'extracted' => $extracted,
                        'skipped' => $skipped,
                        'targetDir' => $destBase,
                    ];
                } finally {
                    foreach ($pendingCloudWrites as $staged) {
                        @unlink($staged['tempFile']);
                    }
                    $this->releaseHeldCloudReservations($heldCloudReservations, $heldCloudDirLeases);
                    if ($extracted > 0 || $createdDirs > 0) {
                        $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name, $volume);
                    }
                }
            };

            // Always use volume-wide lock (null scope) because archives can extract into arbitrary nested subdirectories
            // and enforce volume-wide duplicate_detection.policy=reject against concurrent uploads.
            return $this->quotaChecker !== null
                ? $this->quotaChecker->withQuotaLock($profile, $volume->name, $extractUnderLock, true, null, $volume)
                : $extractUnderLock();
        } catch (Throwable $e) {
            $primaryException = $e;

            throw $e;
        } finally {
            $zip->close();
            if ($cleanupArchiveTemp) {
                @unlink($archivePathOnDisk);
            }
            // Dispatch file/folder events AFTER releasing the exclusive quota lock and cleaning up archive handles/temp files
            // so a throwing listener can neither deadlock the lock nor leak handles or temp archives.
            if ($this->eventDispatcher !== null) {
                $eventsToDispatch = $pendingUploadEvents;
                if ($extracted > 0 || $createdDirs > 0) {
                    $destCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $destBase, $profile->basePath);
                    $eventsToDispatch[] = new FolderCreatedEvent($profile, $volume, $destBase, $destCanonical, true);
                }
                $this->dispatchEventsPreservingPrimary($eventsToDispatch, $primaryException);
            }
        }
    }

    /**
     * @param list<object> $events
     */
    private function dispatchEventsPreservingPrimary(array $events, ?Throwable $primary): void
    {
        $secondary = null;
        foreach ($events as $event) {
            try {
                $this->eventDispatcher?->dispatch($event);
            } catch (Throwable $e) {
                if ($primary === null && $secondary === null) {
                    $secondary = $e;
                }
            }
        }

        if ($primary === null && $secondary !== null) {
            throw $secondary;
        }
    }

    /**
     * Snapshots existing files/sizes/dirs under `$destBase` in a single recursive listing on remote volumes
     * to collapse 4–200×N per-entry S3 existence/size/collision probes into 0–1 `ListObjectsV2` call.
     *
     * @return array{files: array<string, int>, dirs: array<string, true>}|null
     */
    private function snapshotExtractDestination(FilesystemOperator $filesystem, string $destBase): ?array
    {
        try {
            $files = [];
            $dirs = [];
            $count = 0;
            foreach ($filesystem->listContents($destBase, true) as $attr) {
                if (++$count > 10000) {
                    return null;
                }
                try {
                    $norm = $this->pathNormalizer->normalize($attr->path());
                } catch (Throwable) {
                    continue;
                }
                if ($norm === '') {
                    continue;
                }
                if ($attr instanceof FileAttributes) {
                    $files[$norm] = max(0, (int) ($attr->fileSize() ?? 0));
                    $anc = PathNormalizer::dirnameUtf8($norm);
                    while ($anc !== '' && $anc !== $destBase && !isset($dirs[$anc])) {
                        $dirs[$anc] = true;
                        $nextAnc = PathNormalizer::dirnameUtf8($anc);
                        if ($nextAnc === $anc) {
                            break;
                        }
                        $anc = $nextAnc;
                    }
                } else {
                    $dirs[$norm] = true;
                }
            }

            return ['files' => $files, 'dirs' => $dirs];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array{files: array<string, int>, dirs: array<string, true>}|null $destSnapshot
     * @param array<string, true>                                              $createdDirPaths
     * @param array<string, array<string, string>>                             $heldCloudReservations
     *
     * @return array{0: string, 1: bool, 2: ?int} [resolvedPath, isOverwriting, knownExistingSize]
     */
    private function resolveExtractFileCollision(
        FilesystemOperator $filesystem,
        string $candidate,
        string $policy,
        ?array $destSnapshot = null,
        ?ProfileConfig $profile = null,
        ?VolumeConfig $volume = null,
        array $createdDirPaths = [],
        array $heldCloudReservations = [],
    ): array {
        $candidateDirKey = ($profile !== null && $volume !== null && !$volume->isLocalFilesystem())
            ? $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($candidate), $profile->basePath)
            : null;
        $cloudSplit = $candidateDirKey !== null ? CloudPathReservationStore::snapshotSplit($candidateDirKey) : null;
        $candidateNormKey = CloudPathReservationStore::normalizeEntryKey($candidate);
        $dirExists = isset($createdDirPaths[$candidate])
            || ($cloudSplit !== null && isset($cloudSplit['dirs'][$candidateNormKey]))
            || ($destSnapshot !== null ? isset($destSnapshot['dirs'][$candidate]) : $filesystem->directoryExists($candidate));
        if ($dirExists) {
            throw new FileManagerException(sprintf('Cannot overwrite existing folder "%s" with extracted file.', $candidate), 'errors.destination_exists', ['%name%' => PathNormalizer::basenameUtf8($candidate)]);
        }

        $isExternallyReserved = static function (string $path, bool $includeDirs = false) use ($candidateDirKey, $cloudSplit, $heldCloudReservations): bool {
            if ($candidateDirKey === null || $cloudSplit === null) {
                return false;
            }
            $normKey = CloudPathReservationStore::normalizeEntryKey($path);
            if ($includeDirs && isset($cloudSplit['dirs'][$normKey])) {
                return true;
            }
            if (($heldCloudReservations[$candidateDirKey][$normKey] ?? null) === $path) {
                return false;
            }

            return isset($cloudSplit['files'][$normKey]);
        };

        $reservedAtCandidate = $isExternallyReserved($candidate, false);
        $fileExists = $reservedAtCandidate
            || ($destSnapshot !== null ? array_key_exists($candidate, $destSnapshot['files']) : $filesystem->fileExists($candidate));
        if (!$fileExists) {
            return [$candidate, false, null];
        }

        if ($policy === 'overwrite') {
            $knownSize = ($destSnapshot !== null && array_key_exists($candidate, $destSnapshot['files']))
                ? $destSnapshot['files'][$candidate]
                : ($reservedAtCandidate ? 0 : null);

            return [$candidate, true, $knownSize];
        }

        $filename = PathNormalizer::basenameUtf8($candidate);
        if ($policy === 'reject') {
            throw new UploadValidationException(sprintf('File "%s" already exists (overwrite_policy: reject).', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
        }

        $dir = PathNormalizer::dirnameUtf8($candidate);
        $ext = PathNormalizer::extensionUtf8($filename);
        $extTailBytes = $ext !== '' ? strlen($ext) + 1 : 0;
        if ($extTailBytes >= 246) {
            throw new UploadValidationException(sprintf('Filename "%s" is too long to rename safely.', $filename), 'errors.upload_failed');
        }
        $maxBaseBytes = max(1, min(200, 255 - $extTailBytes - 9));
        $base = UnicodeHelper::truncateStemBytes(PathNormalizer::stemUtf8($filename), $maxBaseBytes);
        if ($base === '') {
            $base = substr('file', 0, $maxBaseBytes);
        }
        $counter = 1;

        $existsCheck = static fn (string $path): bool => isset($createdDirPaths[$path])
            || $isExternallyReserved($path, true)
            || ($destSnapshot !== null
                ? (array_key_exists($path, $destSnapshot['files']) || isset($destSnapshot['dirs'][$path]))
                : ($filesystem->fileExists($path) || $filesystem->directoryExists($path)));

        $finalName = '';
        do {
            $nextName = $ext !== '' ? sprintf('%s-%d.%s', $base, $counter, $ext) : sprintf('%s-%d', $base, $counter);
            $finalName = $nextName;
            $next = $this->pathNormalizer->join($dir, $nextName);
            ++$counter;
        } while ($counter <= 100 && $existsCheck($next));

        if ($existsCheck($next)) {
            $suffix = bin2hex(random_bytes(4));
            $fallbackName = $ext !== '' ? sprintf('%s-%s.%s', $base, $suffix, $ext) : sprintf('%s-%s', $base, $suffix);
            $finalName = $fallbackName;
            $next = $this->pathNormalizer->join($dir, $fallbackName);
            if ($existsCheck($next)) {
                throw new UploadValidationException(sprintf('File "%s" already exists.', $finalName), 'errors.upload_file_exists', ['%name%' => $finalName]);
            }
        }

        $this->fileSecurityGuard->assertSafeFilename($finalName);

        return [$next, false, null];
    }

    /**
     * Atomically reserves `$destPath` in CloudPathReservationStore before cloud extraction writes,
     * falling back to profile overwrite_policy if a concurrent upload reserved it mid-flight.
     *
     * @param array<string, true>                  $createdDirPaths
     * @param array<string, array<string, string>> $heldCloudReservations
     *
     * @return array{0: string, 1: bool} [finalPath, isOverwriting]
     */
    private function claimCloudExtractTarget(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $destPath,
        array $createdDirPaths,
        array &$heldCloudReservations,
    ): array {
        if ($this->reserveCloudExtractPath($filesystem, $profile, $volume, $destPath, $heldCloudReservations)) {
            return [$destPath, false];
        }

        if ($profile->overwritePolicy === 'overwrite') {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $destPath, $volume->name);
            $this->usageGuard?->assertAllowed($profile, $volume, $destPath, false, 'overwrite');
            $this->verifyAndReserveCloudOverwriteTarget($filesystem, $profile, $volume, $destPath, $heldCloudReservations);

            return [$destPath, true];
        }

        $filename = PathNormalizer::basenameUtf8($destPath);
        if ($profile->overwritePolicy === 'reject') {
            throw new UploadValidationException(sprintf('File "%s" already exists (overwrite_policy: reject).', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
        }

        $renamedPath = $this->reserveCloudExtractRenameTarget($filesystem, $profile, $volume, $destPath, $createdDirPaths, $heldCloudReservations);

        return [$renamedPath, false];
    }

    /**
     * Atomically resolves and reserves the next available `<stem>-<n>.<ext>` path inside
     * `CloudPathReservationStore::withLockedReservations()`, checking live storage entries
     * and active reservations so concurrent uploads or stale pre-extraction snapshots cannot collide.
     *
     * @param array<string, true>                  $createdDirPaths
     * @param array<string, array<string, string>> $heldCloudReservations
     */
    private function reserveCloudExtractRenameTarget(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $destPath,
        array $createdDirPaths,
        array &$heldCloudReservations,
    ): string {
        $filename = PathNormalizer::basenameUtf8($destPath);
        $dir = PathNormalizer::dirnameUtf8($destPath);
        $ext = PathNormalizer::extensionUtf8($filename);
        $extTailBytes = $ext !== '' ? strlen($ext) + 1 : 0;
        if ($extTailBytes >= 246) {
            throw new UploadValidationException(sprintf('Filename "%s" is too long to rename safely.', $filename), 'errors.upload_failed');
        }
        $maxBaseBytes = max(1, min(200, 255 - $extTailBytes - 9));
        $base = UnicodeHelper::truncateStemBytes(PathNormalizer::stemUtf8($filename), $maxBaseBytes);
        if ($base === '') {
            $base = substr('file', 0, $maxBaseBytes);
        }

        $createdInDir = [];
        foreach (array_keys($createdDirPaths) as $dirPath) {
            $dirPathStr = (string) $dirPath;
            if (PathNormalizer::dirnameUtf8($dirPathStr) === $dir) {
                $createdInDir[CloudPathReservationStore::normalizeEntryKey($dirPathStr)] = true;
            }
        }

        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $dir, $profile->basePath);

        $chosenPath = CloudPathReservationStore::withLockedReservations(
            $canonicalDirKey,
            function (array &$reserved, int $now) use ($filesystem, $dir, $base, $ext, $createdInDir, $profile, $volume): string {
                $liveListing = $this->snapshotDirectoryBasenames($filesystem, $dir);
                $isTaken = static function (string $candidatePath, string $entryName) use ($filesystem, $createdInDir, $liveListing, &$reserved): bool {
                    $normKey = CloudPathReservationStore::normalizeEntryKey($entryName);
                    if (isset($reserved[$normKey]) || isset($createdInDir[$normKey])) {
                        return true;
                    }
                    if ($liveListing !== null) {
                        return isset($liveListing[$normKey]);
                    }

                    return $filesystem->fileExists($candidatePath) || $filesystem->directoryExists($candidatePath);
                };

                $chosenName = '';
                $chosenCandidate = '';
                for ($counter = 1; $counter <= 500; ++$counter) {
                    $nextName = $ext !== '' ? sprintf('%s-%d.%s', $base, $counter, $ext) : sprintf('%s-%d', $base, $counter);
                    $nextPath = $this->pathNormalizer->join($dir, $nextName);
                    if (!$isTaken($nextPath, $nextName)) {
                        $chosenName = $nextName;
                        $chosenCandidate = $nextPath;
                        break;
                    }
                }

                if ($chosenCandidate === '') {
                    $suffix = bin2hex(random_bytes(4));
                    $chosenName = $ext !== '' ? sprintf('%s-%s.%s', $base, $suffix, $ext) : sprintf('%s-%s', $base, $suffix);
                    $chosenCandidate = $this->pathNormalizer->join($dir, $chosenName);
                    if ($isTaken($chosenCandidate, $chosenName)) {
                        throw new UploadValidationException(sprintf('File "%s" already exists.', $chosenName), 'errors.upload_file_exists', ['%name%' => $chosenName]);
                    }
                }

                $this->fileSecurityGuard->assertSafeFilename($chosenName);
                $this->fileSecurityGuard->assertAccessiblePath($chosenCandidate, $profile);
                $this->assertExtractGranted($profile, $chosenCandidate, $volume->name);
                $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $chosenCandidate, $volume->name);

                $normKey = CloudPathReservationStore::normalizeEntryKey($chosenCandidate);
                $reserved[$normKey] = $now + 600;

                return $chosenCandidate;
            },
        );

        $heldCloudReservations[$canonicalDirKey][CloudPathReservationStore::normalizeEntryKey($chosenPath)] = $chosenPath;

        return $chosenPath;
    }

    /**
     * @return array<string, true>|null
     */
    private function snapshotDirectoryBasenames(FilesystemOperator $filesystem, string $dir): ?array
    {
        try {
            $entries = [];
            $count = 0;
            foreach ($filesystem->listContents($dir, false) as $attr) {
                $entries[CloudPathReservationStore::normalizeEntryKey($attr->path())] = true;
                if (++$count >= 5000) {
                    return null;
                }
            }

            return $entries;
        } catch (Throwable) {
            return null;
        }
    }

    private function isCloudPathReserved(ProfileConfig $profile, VolumeConfig $volume, string $path): bool
    {
        if ($volume->isLocalFilesystem()) {
            return false;
        }

        return CloudPathReservationStore::isFileReserved(
            $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($path), $profile->basePath),
            $path,
        );
    }

    /**
     * @param array<string, array<string, array{path: string, leaseId: string, verifiedPaths: array<string, true>}>> $heldCloudDirLeases
     */
    private function reserveCloudExtractDirectoryChain(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $dirTarget,
        array &$heldCloudDirLeases,
    ): void {
        if ($volume->isLocalFilesystem() || $dirTarget === '') {
            return;
        }

        $segments = [];
        $cursor = $dirTarget;
        while ($cursor !== '') {
            $segments[] = $cursor;
            $next = PathNormalizer::dirnameUtf8($cursor);
            if ($next === $cursor) {
                break;
            }
            $cursor = $next;
        }

        foreach (array_reverse($segments) as $segment) {
            $this->reserveCloudExtractDirectory($filesystem, $profile, $volume, $segment, $heldCloudDirLeases);
        }
    }

    /**
     * @param array<string, array<string, array{path: string, leaseId: string, verifiedPaths: array<string, true>}>> $heldCloudDirLeases
     */
    private function reserveCloudExtractDirectory(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $dirTarget,
        array &$heldCloudDirLeases,
    ): void {
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($dirTarget), $profile->basePath);
        $normKey = CloudPathReservationStore::normalizeEntryKey($dirTarget);
        if (isset($heldCloudDirLeases[$canonicalDirKey][$normKey])) {
            if (isset($heldCloudDirLeases[$canonicalDirKey][$normKey]['verifiedPaths'][$dirTarget])) {
                return;
            }

            $s3Head = $this->storageFactory?->headS3Object($volume, $dirTarget, $filesystem);
            $liveFileExists = $s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($dirTarget);
            if ($liveFileExists) {
                $dirBase = PathNormalizer::basenameUtf8($dirTarget);

                throw new FileManagerException(sprintf('Folder "%s" already exists.', $dirBase), 'errors.folder_exists', ['%name%' => $dirBase]);
            }

            $heldCloudDirLeases[$canonicalDirKey][$normKey]['verifiedPaths'][$dirTarget] = true;

            return;
        }

        $leaseId = CloudPathReservationStore::acquireDirectoryLease(
            $canonicalDirKey,
            $dirTarget,
            600,
            function (array $fileReserved) use ($filesystem, $volume, $dirTarget, $normKey): bool {
                $s3Head = $this->storageFactory?->headS3Object($volume, $dirTarget, $filesystem);
                $liveFileExists = $s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($dirTarget);
                if (isset($fileReserved[$normKey]) || $liveFileExists) {
                    $dirBase = PathNormalizer::basenameUtf8($dirTarget);

                    throw new FileManagerException(sprintf('Folder "%s" already exists.', $dirBase), 'errors.folder_exists', ['%name%' => $dirBase]);
                }

                return true;
            },
        );
        if ($leaseId !== null) {
            $heldCloudDirLeases[$canonicalDirKey][$normKey] = [
                'path' => $dirTarget,
                'leaseId' => $leaseId,
                'verifiedPaths' => [$dirTarget => true],
            ];
        }
    }

    /**
     * Verifies and claims an active cloud reservation for pre-existing file overwrite targets
     * under `overwrite_policy: overwrite`, rejecting concurrent in-flight folder creations or
     * live directories that appeared after the initial directory snapshot.
     *
     * @param array<string, array<string, string>> $heldCloudReservations
     */
    private function verifyAndReserveCloudOverwriteTarget(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $destPath,
        array &$heldCloudReservations,
    ): void {
        if ($volume->isLocalFilesystem()) {
            return;
        }

        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($destPath), $profile->basePath);
        $normKey = CloudPathReservationStore::normalizeEntryKey($destPath);
        if (($heldCloudReservations[$canonicalDirKey][$normKey] ?? null) === $destPath) {
            return;
        }

        $status = CloudPathReservationStore::withLockedReservations(
            $canonicalDirKey,
            static function (array &$reserved, int $now, array $dirLeases = []) use ($filesystem, $destPath, $normKey): string {
                if (isset($dirLeases[$normKey]) || $filesystem->directoryExists($destPath)) {
                    return 'dir_exists';
                }

                if (!isset($reserved[$normKey])) {
                    $reserved[$normKey] = $now + 600;

                    return 'reserved';
                }

                return 'busy';
            },
        );

        if ($status === 'dir_exists') {
            throw new FileManagerException(sprintf('Cannot overwrite existing folder "%s" with extracted file.', $destPath), 'errors.destination_exists', ['%name%' => PathNormalizer::basenameUtf8($destPath)]);
        }
        if ($status === 'busy') {
            throw new FileManagerException(sprintf('Target "%s" is currently locked by another operation. Please retry.', $destPath), 'errors.destination_exists', ['%name%' => PathNormalizer::basenameUtf8($destPath)]);
        }

        if ($status === 'reserved') {
            $heldCloudReservations[$canonicalDirKey][$normKey] = $destPath;
        }
    }

    /**
     * @param array<string, array<string, string>> $heldCloudReservations
     */
    private function reserveCloudExtractPath(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $destPath,
        array &$heldCloudReservations,
    ): bool {
        if ($volume->isLocalFilesystem()) {
            return true;
        }

        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($destPath), $profile->basePath);
        $normKey = CloudPathReservationStore::normalizeEntryKey($destPath);
        $heldExactPath = $heldCloudReservations[$canonicalDirKey][$normKey] ?? null;
        if ($heldExactPath === $destPath) {
            return true;
        }

        $status = CloudPathReservationStore::withLockedReservations(
            $canonicalDirKey,
            function (array &$reserved, int $now, array $dirLeases = []) use ($filesystem, $volume, $destPath, $normKey): string {
                if (isset($dirLeases[$normKey])) {
                    return 'dir_exists';
                }

                if (isset($reserved[$normKey])) {
                    return 'reserved';
                }

                $s3Head = $this->storageFactory?->headS3Object($volume, $destPath, $filesystem);
                $liveFileExists = $s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($destPath);
                if ($liveFileExists) {
                    return 'file_exists';
                }

                if ($filesystem->directoryExists($destPath)) {
                    return 'dir_exists';
                }

                $reserved[$normKey] = $now + 600;

                return 'ok';
            },
        );

        if ($status === 'dir_exists') {
            throw new FileManagerException(sprintf('Cannot overwrite existing folder "%s" with extracted file.', $destPath), 'errors.destination_exists', ['%name%' => PathNormalizer::basenameUtf8($destPath)]);
        }

        if ($status === 'ok') {
            $heldCloudReservations[$canonicalDirKey][$normKey] = $destPath;

            return true;
        }

        return false;
    }

    /**
     * Pre-reserves non-colliding cloud extraction candidates in a single locked shard check per directory
     * (1 ListObjectsV2 or concurrent S3 CommandPool batch instead of 2×N sequential S3 probes inside flock).
     *
     * @param array{files: array<string, int>, dirs: array<string, true>} $destSnapshot
     * @param array<string, array<string, string>>                        $heldCloudReservations
     */
    private function preReserveCloudExtractCandidates(
        ZipArchive $zip,
        FilesystemOperator $filesystem,
        FlysystemStorageFactory $storageFactory,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $destBase,
        int $maxFiles,
        array $destSnapshot,
        array &$heldCloudReservations,
    ): void {
        $candidatesByDir = $this->collectCloudExtractCandidatesByDir($zip, $profile, $destBase, $maxFiles, $destSnapshot);
        foreach ($candidatesByDir as $dir => $candidatesByNormKey) {
            if (count($candidatesByNormKey) < 2) {
                continue;
            }

            $dirPath = (string) $dir;
            $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $dirPath, $profile->basePath);
            /** @var array<string, string> $claimed */
            $claimed = CloudPathReservationStore::withLockedReservations(
                $canonicalDirKey,
                function (array &$reserved, int $now, array $dirLeases = []) use ($filesystem, $storageFactory, $volume, $dirPath, $candidatesByNormKey): array {
                    $liveBasenames = $this->snapshotDirectoryBasenames($filesystem, $dirPath);
                    $batchHeads = [];
                    $batchDirs = [];
                    if ($liveBasenames === null) {
                        $candidatePaths = array_values($candidatesByNormKey);
                        $batchHeads = $storageFactory->batchHeadS3Objects($volume, $candidatePaths, $filesystem, 6);
                        $batchDirs = $storageFactory->batchCheckS3DirectoriesExist($volume, $candidatePaths, $filesystem, 6);
                    }

                    $newlyReserved = [];
                    foreach ($candidatesByNormKey as $normKey => $candidatePath) {
                        if (isset($reserved[$normKey]) || isset($dirLeases[$normKey])) {
                            continue;
                        }
                        if ($liveBasenames !== null) {
                            if (isset($liveBasenames[$normKey])) {
                                continue;
                            }
                        } else {
                            if (!isset($batchHeads[$candidatePath]) || $batchHeads[$candidatePath]['exists']) {
                                continue;
                            }
                            if (!isset($batchDirs[$candidatePath]) || $batchDirs[$candidatePath]) {
                                continue;
                            }
                        }

                        $reserved[$normKey] = $now + 600;
                        $newlyReserved[$normKey] = $candidatePath;
                    }

                    return $newlyReserved;
                },
            );

            foreach ($claimed as $normKey => $claimedPath) {
                $heldCloudReservations[$canonicalDirKey][$normKey] = $claimedPath;
            }
        }
    }

    /**
     * @param array{files: array<string, int>, dirs: array<string, true>} $destSnapshot
     *
     * @return array<string, array<string, string>>
     */
    private function collectCloudExtractCandidatesByDir(
        ZipArchive $zip,
        ProfileConfig $profile,
        string $destBase,
        int $maxFiles,
        array $destSnapshot,
    ): array {
        $archiveDirs = [];
        $candidatesByDir = [];
        $collected = 0;
        $limit = max(1, $maxFiles);

        for ($i = 0; $i < $zip->numFiles && $collected < $limit; ++$i) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $rawEntry = $stat['name'];
            if ($this->isJunkArchiveEntry($rawEntry)) {
                continue;
            }
            if (str_ends_with($rawEntry, '/') || str_ends_with($rawEntry, '\\')) {
                try {
                    $cleanDir = $this->normalizeAndValidateArchivePath(rtrim($rawEntry, '/\\'), $profile, true);
                    if ($cleanDir !== '') {
                        $archiveDirs[$this->pathNormalizer->join($destBase, $cleanDir)] = true;
                    }
                } catch (Throwable) {
                    // Defer archive path errors to the main extraction loop.
                }
                continue;
            }

            try {
                $cleanRelFile = $this->normalizeAndValidateArchivePath($rawEntry, $profile, false);
            } catch (Throwable) {
                continue;
            }

            $destPath = $this->pathNormalizer->join($destBase, $cleanRelFile);
            if (
                isset($archiveDirs[$destPath])
                || array_key_exists($destPath, $destSnapshot['files'])
                || isset($destSnapshot['dirs'][$destPath])
            ) {
                continue;
            }

            $dir = PathNormalizer::dirnameUtf8($destPath);
            $normKey = CloudPathReservationStore::normalizeEntryKey($destPath);
            if (!isset($candidatesByDir[$dir][$normKey])) {
                $candidatesByDir[$dir][$normKey] = $destPath;
                ++$collected;
            }
        }

        if ($archiveDirs !== []) {
            foreach ($candidatesByDir as $dir => $entries) {
                foreach ($entries as $normKey => $destPath) {
                    if (isset($archiveDirs[$destPath])) {
                        unset($candidatesByDir[$dir][$normKey]);
                    }
                }
            }
        }

        return $candidatesByDir;
    }

    /**
     * Releases all held file reservations and directory leases in a single atomic shard operation per directory.
     *
     * @param array<string, array<string, string>>                                                                   $heldCloudReservations
     * @param array<string, array<string, array{path: string, leaseId: string, verifiedPaths: array<string, true>}>> $heldCloudDirLeases
     */
    private function releaseHeldCloudReservations(array $heldCloudReservations, array $heldCloudDirLeases): void
    {
        $allDirKeys = array_unique(array_merge(array_keys($heldCloudReservations), array_keys($heldCloudDirLeases)));
        foreach ($allDirKeys as $canonicalDirKey) {
            $filePaths = isset($heldCloudReservations[$canonicalDirKey])
                ? array_values($heldCloudReservations[$canonicalDirKey])
                : [];
            $dirLeases = [];
            foreach ($heldCloudDirLeases[$canonicalDirKey] ?? [] as $lease) {
                $dirLeases[] = ['path' => $lease['path'], 'leaseId' => $lease['leaseId']];
            }
            CloudPathReservationStore::releaseBatch($canonicalDirKey, $filePaths, $dirLeases);
        }
    }

    /**
     * @param array<string, true>                                              $verifiedDirs
     * @param array{files: array<string, int>, dirs: array<string, true>}|null $destSnapshot
     * @param array<string, true>                                              $createdDirPaths
     */
    private function assertNoAncestorFileCollision(
        FilesystemOperator $filesystem,
        string $dirPath,
        array &$verifiedDirs = [],
        ?array $destSnapshot = null,
        ?ProfileConfig $profile = null,
        ?VolumeConfig $volume = null,
        array $createdDirPaths = [],
    ): void {
        if ($dirPath === '') {
            return;
        }

        $cursor = $dirPath;
        $checked = [];
        while ($cursor !== '') {
            if (isset($verifiedDirs[$cursor]) || isset($createdDirPaths[$cursor])) {
                break;
            }
            $isFile = ($destSnapshot !== null
                ? array_key_exists($cursor, $destSnapshot['files'])
                : $filesystem->fileExists($cursor))
                || ($profile !== null && $volume !== null && $this->isCloudPathReserved($profile, $volume, $cursor));
            if ($isFile) {
                throw new FileManagerException(sprintf('Target "%s" already exists in destination.', PathNormalizer::basenameUtf8($cursor)), 'errors.target_exists', ['%name%' => PathNormalizer::basenameUtf8($cursor)]);
            }
            $checked[] = $cursor;
            $next = PathNormalizer::dirnameUtf8($cursor);
            if ($next === $cursor) {
                break;
            }
            $cursor = $next;
        }

        foreach ($checked as $verified) {
            $verifiedDirs[$verified] = true;
        }
    }

    private function assertExtractGranted(ProfileConfig $profile, string $cleanArchive, ?string $volumeName): void
    {
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanArchive, $volumeName);
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::EXTRACT_ZIP, $cleanArchive, $volumeName);
    }

    /**
     * @param array<string, true>                                              $verifiedDirs
     * @param array{files: array<string, int>, dirs: array<string, true>}|null $destSnapshot
     */
    private function assertArchiveSubdirCreationAllowed(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        string $targetDir,
        string $volumeName,
        array &$verifiedDirs = [],
        ?array $destSnapshot = null,
    ): void {
        if ($targetDir === '' || isset($verifiedDirs[$targetDir])) {
            return;
        }

        $immediateParent = PathNormalizer::dirnameUtf8($targetDir);
        if (
            $destSnapshot === null
            && $this->authorizer->isGranted($profile, FileManagerPermissions::CREATE_FOLDER, '', $volumeName)
            && ($immediateParent === '' || $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $immediateParent, $volumeName))
        ) {
            $verifiedDirs[$targetDir] = true;

            return;
        }

        $dirExists = static fn (string $dir): bool => $destSnapshot !== null
            ? isset($destSnapshot['dirs'][$dir])
            : $filesystem->directoryExists($dir);

        if ($dirExists($targetDir)) {
            $verifiedDirs[$targetDir] = true;

            return;
        }

        $existingAncestor = $immediateParent;
        while ($existingAncestor !== '' && !isset($verifiedDirs[$existingAncestor]) && !$dirExists($existingAncestor)) {
            $existingAncestor = PathNormalizer::dirnameUtf8($existingAncestor);
        }

        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $existingAncestor, $volumeName);
        if ($immediateParent !== $existingAncestor) {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $immediateParent, $volumeName);
        }
        $verifiedDirs[$targetDir] = true;
    }

    private function resolveExtractDestination(string $cleanArchive, ?string $targetDir, ProfileConfig $profile): string
    {
        if ($targetDir !== null && trim($targetDir) !== '') {
            $cleanTarget = $this->pathNormalizer->normalize(UnicodeHelper::toNfc($targetDir));
            $this->fileSecurityGuard->assertSafeDirectoryPath($cleanTarget, $profile);

            return $cleanTarget;
        }

        $parent = PathNormalizer::dirnameUtf8($cleanArchive);
        $nfcStem = UnicodeHelper::stripIgnorableFillers(UnicodeHelper::toNfc(PathNormalizer::stemUtf8($cleanArchive)));
        $stem = preg_replace('/[^\p{L}\p{M}\p{N}\x{200C}._-]+/u', '-', $nfcStem) ?? 'extracted';
        $stem = preg_replace('/(?<=^|-)[\p{M}]+/u', '', $stem) ?? $stem;
        $stem = UnicodeHelper::trimEdgeInvisiblesAndDots(trim($stem, '.-'));
        $stem = UnicodeHelper::truncateStemBytes($stem, 200);
        if ($stem === '' || UnicodeHelper::visibleSkeleton($stem) === '') {
            $stem = 'extracted';
        }
        try {
            $this->fileSecurityGuard->assertSafeFolderName($stem);
        } catch (FileManagerException) {
            $stem = 'extracted-' . substr(hash('sha256', $cleanArchive), 0, 8);
            $this->fileSecurityGuard->assertSafeFolderName($stem);
        }

        $dest = $this->pathNormalizer->join($parent, $stem);
        $this->fileSecurityGuard->assertAccessiblePath($dest, $profile);

        return $dest;
    }

    /**
     * Resolves an archive path for read-only extraction, opening verified local archives directly
     * without temp-file duplication and falling back to bounded temp staging for cloud volumes.
     *
     * @return array{0: string, 1: bool} [pathOnDisk, shouldUnlinkAfterClose]
     */
    private function resolveArchiveForExtraction(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanArchive,
        int $maxArchiveBytes,
    ): array {
        $localArchive = $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $cleanArchive);
        if ($localArchive !== null && is_readable($localArchive)) {
            clearstatcache(true, $localArchive);
            $size = @filesize($localArchive);
            if (is_int($size)) {
                if ($maxArchiveBytes > 0 && $size > $maxArchiveBytes) {
                    throw new UploadValidationException('Archive file exceeds maximum allowed extraction size.', 'errors.zip_bomb_detected');
                }

                return [$localArchive, false];
            }
        }

        return [$this->copyArchiveToTemp($filesystem, $cleanArchive, $maxArchiveBytes), true];
    }

    private function copyArchiveToTemp(FilesystemOperator $filesystem, string $cleanArchive, int $maxArchiveBytes): string
    {
        $in = $filesystem->readStream($cleanArchive);
        if (!is_resource($in)) {
            throw new FileManagerException('Unable to read ZIP archive.', 'errors.zip_invalid_archive');
        }

        $tempZip = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_unzip_');
        if ($tempZip === false) {
            fclose($in);

            throw new FileManagerException('Unable to allocate temporary file.', 'errors.temp_file_failed');
        }

        $out = fopen($tempZip, 'wb');
        if ($out === false) {
            fclose($in);
            @unlink($tempZip);

            throw new FileManagerException('Unable to read ZIP archive.', 'errors.zip_invalid_archive');
        }

        $copied = 0;
        try {
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    throw new FileManagerException('Unable to read file stream for ZIP archive.', 'errors.zip_create_failed');
                }
                if ($chunk === '') {
                    if (feof($in)) {
                        break;
                    }
                    throw new FileManagerException('Unexpected empty read while building ZIP archive.', 'errors.zip_create_failed');
                }
                $copied += strlen($chunk);
                if ($maxArchiveBytes > 0 && $copied > $maxArchiveBytes) {
                    throw new UploadValidationException('Archive file exceeds maximum allowed extraction size.', 'errors.zip_bomb_detected');
                }
                $written = fwrite($out, $chunk);
                if ($written === false || $written !== strlen($chunk)) {
                    throw new FileManagerException('Unable to write temporary ZIP archive.', 'errors.zip_create_failed');
                }
            }
        } catch (Throwable $e) {
            fclose($in);
            fclose($out);
            @unlink($tempZip);
            throw $e;
        }

        fclose($in);
        fclose($out);

        return $tempZip;
    }

    private function isJunkArchiveEntry(string $rawEntry): bool
    {
        $norm = ltrim(str_replace('\\', '/', $rawEntry), '/');
        if ($norm === '' || str_starts_with($norm, '__MACOSX/') || str_contains($norm, '/__MACOSX/')) {
            return true;
        }

        $base = PathNormalizer::basenameUtf8($norm);

        return $base === '.DS_Store' || $base === 'Thumbs.db' || str_starts_with($base, '._');
    }

    private function assertNotSymlink(ZipArchive $zip, int $index): void
    {
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            $unixMode = ($attr >> 16) & 0xF000;
            // 3 = UNIX, 19 = macOS / Darwin (PKWARE APPNOTE)
            $isUnixLike = $opsys === ZipArchive::OPSYS_UNIX || $opsys === 19;
            // Allow unset (0), regular files (0x8000), and directories (0x4000); block symlinks (0xA000), FIFOs, devices, and sockets.
            if ($isUnixLike && $unixMode !== 0 && $unixMode !== 0x8000 && $unixMode !== 0x4000) {
                throw new UploadValidationException('Symbolic links inside ZIP archives are blocked for security reasons.', 'errors.zip_symlink_blocked');
            }
        }
    }

    private function normalizeAndValidateArchivePath(string $rawEntry, ProfileConfig $profile, bool $isDirectory = false): string
    {
        if (str_starts_with($rawEntry, '/') || str_starts_with($rawEntry, '\\')) {
            throw new UploadValidationException('Absolute paths inside ZIP archives are blocked.', 'errors.path_traversal');
        }

        $cleanRel = $this->pathNormalizer->normalize(UnicodeHelper::toNfc($rawEntry));
        if ($cleanRel === '') {
            return '';
        }

        $this->fileSecurityGuard->assertAccessiblePath($cleanRel, $profile);
        $parts = array_values(array_filter(explode('/', $cleanRel), static fn (string $s): bool => $s !== ''));
        $lastIdx = count($parts) - 1;
        foreach ($parts as $idx => $segment) {
            if ($isDirectory || $idx < $lastIdx) {
                $this->fileSecurityGuard->assertSafeFolderName($segment);
            } else {
                $this->fileSecurityGuard->assertSafeFilename($segment);
            }
        }

        return $cleanRel;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function streamEntryWithBombGuard(
        ZipArchive $zip,
        int $index,
        int $compressedSize,
        int $maxRatio,
        int $maxSingleBytes,
        int $maxTotalBytes,
        int &$cumulativeBytes,
    ): array {
        $entryStream = $zip->getStreamIndex($index);
        if (!is_resource($entryStream)) {
            throw new FileManagerException('Unable to read entry from ZIP archive.', 'errors.zip_invalid_archive');
        }

        $entryTemp = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_entry_');
        if ($entryTemp === false) {
            fclose($entryStream);
            throw new FileManagerException('Unable to allocate temporary file.', 'errors.temp_file_failed');
        }

        $out = fopen($entryTemp, 'wb');
        if ($out === false) {
            fclose($entryStream);
            @unlink($entryTemp);
            throw new FileManagerException('Unable to allocate temporary file.', 'errors.temp_file_failed');
        }

        $entryBytes = 0;
        try {
            while (!feof($entryStream)) {
                $chunk = fread($entryStream, 8192);
                if ($chunk === false) {
                    throw new FileManagerException('Unable to read ZIP entry stream.', 'errors.zip_invalid_archive');
                }
                if ($chunk === '') {
                    if (feof($entryStream)) {
                        break;
                    }
                    throw new FileManagerException('Unexpected empty read from ZIP entry stream.', 'errors.zip_invalid_archive');
                }
                $len = strlen($chunk);
                $entryBytes += $len;
                $cumulativeBytes += $len;

                if ($maxSingleBytes > 0 && $entryBytes > $maxSingleBytes) {
                    throw new UploadValidationException('Archive entry exceeds maximum single-file upload limit.', 'errors.zip_bomb_detected');
                }
                if ($maxTotalBytes > 0 && $cumulativeBytes > $maxTotalBytes) {
                    throw new UploadValidationException('Extracted archive exceeds maximum allowed uncompressed size.', 'errors.zip_bomb_detected');
                }
                if ($entryBytes > 10240) {
                    if ($compressedSize <= 0 && $entryBytes > 102400) {
                        throw new UploadValidationException('Suspicious compression ratio detected (possible ZIP bomb).', 'errors.zip_bomb_detected');
                    }
                    if ($compressedSize > 0 && ($entryBytes / $compressedSize) > $maxRatio) {
                        throw new UploadValidationException('Suspicious compression ratio detected (possible ZIP bomb).', 'errors.zip_bomb_detected');
                    }
                }

                $written = fwrite($out, $chunk);
                if ($written === false || $written !== strlen($chunk)) {
                    throw new FileManagerException('Unable to write temporary ZIP archive.', 'errors.zip_create_failed');
                }
            }
        } catch (Throwable $e) {
            fclose($out);
            fclose($entryStream);
            @unlink($entryTemp);
            throw $e;
        }

        fclose($out);
        fclose($entryStream);

        return [$entryTemp, $entryBytes];
    }

    /**
     * @param array<string, string>    $seenArchiveHashes
     * @param array<int, list<string>> $volumeSizeIndex
     * @param array<string, string>    $volumePathHashes
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    private function validateOptimizeAndConstrainExtractedFile(
        string $entryTemp,
        string $filename,
        string $destPath,
        ProfileConfig $profile,
        string $volumeName,
        array &$seenArchiveHashes = [],
        array $volumeSizeIndex = [],
        array &$volumePathHashes = [],
    ): array {
        $this->fileSecurityGuard->assertSafeFilename($filename);

        $mimeTypes = MimeTypes::getDefault();
        $ext = PathNormalizer::extensionUtf8($filename);
        $detected = $mimeTypes->guessMimeType($entryTemp);
        if ($detected === null || $detected === '') {
            $detected = $mimeTypes->getMimeTypes($ext)[0] ?? 'application/octet-stream';
        }

        $normalizedMime = strtolower(trim(explode(';', $detected, 2)[0]));
        $isSvgEntry = $ext === 'svg' || FileSecurityGuard::isSvgFilename($filename);
        if (
            $normalizedMime === 'image/svg'
            || ($isSvgEntry && in_array($normalizedMime, ['text/plain', 'text/xml', 'application/xml', 'application/octet-stream'], true))
        ) {
            $normalizedMime = 'image/svg+xml';
        } elseif (in_array($normalizedMime, ['text/plain', 'text/xml', 'application/xml', 'application/octet-stream'], true) && FileSecurityGuard::looksLikeSvgDocument($entryTemp)) {
            $normalizedMime = 'image/svg+xml';
        }
        $this->fileSecurityGuard->assertMimeMatchesExtension($filename, $normalizedMime);

        if ($this->fileSecurityGuard->matchesMimeList($normalizedMime, $profile->uploadDeny)) {
            throw new UploadValidationException(sprintf('MIME type "%s" inside archive is denied by security policy.', $normalizedMime), 'errors.upload_mime_denied', ['%mime%' => $normalizedMime]);
        }
        $this->fileSecurityGuard->assertNotDeniedByExtensionFallback($filename, $normalizedMime, $profile);

        if (
            $profile->uploadAllow !== []
            && !$this->fileSecurityGuard->matchesMimeList($normalizedMime, $profile->uploadAllow)
            && !$this->fileSecurityGuard->isZipContainerFallbackAllowed($filename, $normalizedMime, $profile)
        ) {
            throw new UploadValidationException(sprintf('MIME type "%s" inside archive is not allowed.', $normalizedMime), 'errors.upload_mime_not_allowed', ['%mime%' => $normalizedMime]);
        }

        if ($isSvgEntry || $normalizedMime === 'image/svg+xml') {
            clearstatcache(true, $entryTemp);
            $svgSize = @filesize($entryTemp);
            if ($svgSize === false || $svgSize > SvgSanitizer::MAX_SVG_BYTES) {
                throw new UploadValidationException('Invalid or unsafe SVG inside ZIP archive rejected.', 'errors.svg_invalid');
            }
            $rawSvg = file_get_contents($entryTemp);
            if (!is_string($rawSvg) || trim($rawSvg) === '') {
                throw new UploadValidationException('Invalid or unsafe SVG inside ZIP archive rejected.', 'errors.svg_invalid');
            }
            if (($profile->security['sanitize_svg'] ?? true) === true) {
                $cleanSvg = $this->svgSanitizer->sanitize($rawSvg);
                if ($cleanSvg === '') {
                    throw new UploadValidationException('Invalid or unsafe SVG inside ZIP archive rejected.', 'errors.svg_invalid');
                }
                $written = @file_put_contents($entryTemp, $cleanSvg);
                if ($written === false || $written !== strlen($cleanSvg)) {
                    throw new UploadValidationException('Unable to persist sanitized SVG entry.', 'errors.upload_failed');
                }
                clearstatcache(true, $entryTemp);
            } elseif (SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype($rawSvg)) {
                throw new UploadValidationException('Invalid or unsafe SVG inside ZIP archive rejected.', 'errors.svg_invalid');
            }
        } else {
            $opt = $this->imageOptimizer->optimizeIfEnabled($entryTemp, $filename, $normalizedMime, $profile);
            $postOptMime = strtolower(trim(explode(';', $opt['mime'], 2)[0]));
            if ($opt['optimized'] === true || $opt['filename'] !== $filename || $postOptMime !== $normalizedMime) {
                $normalizedMime = $postOptMime;
                if ($this->fileSecurityGuard->matchesMimeList($normalizedMime, $profile->uploadDeny)) {
                    throw new UploadValidationException(sprintf('MIME type "%s" inside archive is denied by security policy.', $normalizedMime), 'errors.upload_mime_denied', ['%mime%' => $normalizedMime]);
                }
                $this->fileSecurityGuard->assertNotDeniedByExtensionFallback($opt['filename'], $normalizedMime, $profile);
                if (
                    $profile->uploadAllow !== []
                    && !$this->fileSecurityGuard->matchesMimeList($normalizedMime, $profile->uploadAllow)
                    && !$this->fileSecurityGuard->isZipContainerFallbackAllowed($opt['filename'], $normalizedMime, $profile)
                ) {
                    throw new UploadValidationException(sprintf('MIME type "%s" inside archive is not allowed.', $normalizedMime), 'errors.upload_mime_not_allowed', ['%mime%' => $normalizedMime]);
                }
                if ($opt['filename'] !== $filename) {
                    $this->fileSecurityGuard->assertSafeFilename($opt['filename']);
                    $destPath = $this->pathNormalizer->join(PathNormalizer::dirnameUtf8($destPath), $opt['filename']);
                    $this->fileSecurityGuard->assertAccessiblePath($destPath, $profile);
                }
            }
            $this->assertExtractedImageConstraints($profile, $entryTemp, $normalizedMime, $opt['filename']);
        }

        $entryHash = null;
        if ($this->duplicateDetector !== null && $this->duplicateDetector->isEnabled($profile) && $this->duplicateDetector->getPolicy($profile) === 'reject') {
            $entryHash = $this->duplicateDetector->computeFileHash($entryTemp);
            if ($entryHash !== null && isset($seenArchiveHashes[$entryHash])) {
                $existingInZip = $seenArchiveHashes[$entryHash];
                throw new UploadValidationException(sprintf('Identical file already exists at "/%s".', $existingInZip), 'errors.duplicate_file_detected', ['%existing%' => '/' . $existingInZip]);
            }
            $dup = $this->duplicateDetector->findDuplicateInSizeIndex(
                $profile,
                $volumeName,
                $entryTemp,
                $volumeSizeIndex,
                $volumePathHashes,
                fn (string $cand): bool => $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cand, $volumeName),
                $entryHash,
            );
            if ($dup !== null) {
                throw new UploadValidationException(sprintf('Identical file already exists at "/%s".', $dup), 'errors.duplicate_file_detected', ['%existing%' => '/' . $dup]);
            }
        }

        return [$normalizedMime, $destPath, $entryHash];
    }

    private function assertExtractedImageConstraints(ProfileConfig $profile, string $localPath, string $mime, string $name): void
    {
        $constraints = $profile->imageConstraints;
        if ($constraints === [] || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/bmp'], true)) {
            return;
        }

        $minW = is_int($constraints['min_width'] ?? null) && $constraints['min_width'] > 0 ? $constraints['min_width'] : null;
        $minH = is_int($constraints['min_height'] ?? null) && $constraints['min_height'] > 0 ? $constraints['min_height'] : null;
        $maxW = is_int($constraints['max_width'] ?? null) && $constraints['max_width'] > 0 ? $constraints['max_width'] : null;
        $maxH = is_int($constraints['max_height'] ?? null) && $constraints['max_height'] > 0 ? $constraints['max_height'] : null;
        $ratioLabel = is_string($constraints['aspect_ratio'] ?? null) ? trim($constraints['aspect_ratio']) : '';
        if ($minW === null && $minH === null && $maxW === null && $maxH === null && $ratioLabel === '') {
            return;
        }

        $info = @getimagesize($localPath);
        if (!is_array($info) || $info[0] <= 0 || $info[1] <= 0) {
            throw new UploadValidationException('Unable to read extracted image dimensions.', 'errors.edited_image_invalid');
        }

        $w = (int) $info[0];
        $h = (int) $info[1];
        if (($minW !== null && $w < $minW) || ($minH !== null && $h < $minH)) {
            throw new UploadValidationException(sprintf('Image "%s" (%dx%dpx) is smaller than the minimum required.', $name, $w, $h), 'errors.image_too_small', ['%name%' => $name, '%width%' => $w, '%height%' => $h, '%minWidth%' => $minW ?? 0, '%minHeight%' => $minH ?? 0]);
        }
        if (($maxW !== null && $w > $maxW) || ($maxH !== null && $h > $maxH)) {
            throw new UploadValidationException(sprintf('Image "%s" (%dx%dpx) exceeds maximum allowed dimensions.', $name, $w, $h), 'errors.image_too_large_dim', ['%name%' => $name, '%width%' => $w, '%height%' => $h, '%maxWidth%' => $maxW ?? '∞', '%maxHeight%' => $maxH ?? '∞']);
        }
        if ($ratioLabel !== '' && preg_match('/^(\d+(?:\.\d+)?)\s*[:\/]\s*(\d+(?:\.\d+)?)$/', $ratioLabel, $m) === 1) {
            $rw = (float) $m[1];
            $rh = (float) $m[2];
            if ($rw > 0.0 && $rh > 0.0) {
                $expected = $rw / $rh;
                $tol = is_numeric($constraints['aspect_ratio_tolerance'] ?? null) ? max(0.0, min(0.5, (float) $constraints['aspect_ratio_tolerance'])) : 0.05;
                if ((abs(($w / $h) - $expected) / $expected) > $tol) {
                    throw new UploadValidationException(sprintf('Image "%s" (%dx%dpx) does not match required aspect ratio (%s).', $name, $w, $h, $ratioLabel), 'errors.image_aspect_ratio', ['%name%' => $name, '%width%' => $w, '%height%' => $h, '%expected%' => $ratioLabel]);
                }
            }
        }
    }

    /**
     * @param array<string, int> $usedNames
     */
    private function deduplicateName(string $name, array &$usedNames): string
    {
        $key = PathNormalizer::foldCaseInsensitivePath($name);
        if (!isset($usedNames[$key])) {
            $usedNames[$key] = 1;

            return $name;
        }

        $dir = PathNormalizer::dirnameUtf8($name);
        $base = PathNormalizer::stemUtf8($name);
        $ext = PathNormalizer::extensionUtf8($name);
        $index = $usedNames[$key];

        do {
            ++$index;
            $candidateLeaf = $ext !== '' ? sprintf('%s-%d.%s', $base, $index, $ext) : sprintf('%s-%d', $base, $index);
            $candidate = $dir !== '' ? $dir . '/' . $candidateLeaf : $candidateLeaf;
            $candidateKey = PathNormalizer::foldCaseInsensitivePath($candidate);
        } while (isset($usedNames[$candidateKey]));

        $usedNames[$key] = $index;
        $usedNames[$candidateKey] = 1;

        return $candidate;
    }
}
