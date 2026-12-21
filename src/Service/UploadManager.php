<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use DateTimeImmutable;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

final readonly class UploadManager
{
    private const int MAX_CHUNKS = 2000;
    private const int MAX_ACTIVE_CHUNK_SESSIONS = 150;
    private const int MAX_USER_CHUNK_SESSIONS = 20;
    private const int CHUNK_TTL_SECONDS = 7200;
    private const string SESSION_LOCK_FILE = '.session.lock';
    private const string CHUNK_STATE_FILE = '.state.json';

    private FileManagerAuthorizer $authorizer;

    public function __construct(
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        private FilenameNormalizer $filenameNormalizer,
        private EventDispatcherInterface $eventDispatcher,
        private SvgSanitizer $svgSanitizer = new SvgSanitizer(),
        ?AuthorizationCheckerInterface $authChecker = null,
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private ImageOptimizer $imageOptimizer = new ImageOptimizer(),
        private ?StorageQuotaChecker $quotaChecker = null,
        private ?DynamicPathResolver $dynamicPathResolver = null,
        private ?DuplicateDetector $duplicateDetector = null,
        private ?Security $security = null,
        private ?AssetUsageGuardService $usageGuard = null,
        private ?\Symfony\Component\HttpFoundation\RequestStack $requestStack = null,
        private ?ThumbnailManager $thumbnailManager = null,
        private ?FlysystemStorageFactory $storageFactory = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    /**
     * @return array{completed: bool, path?: string, name?: string, size?: int, chunkIndex?: int}
     *
     * @throws FileException
     * @throws FilesystemException
     */
    public function handleUpload(
        ProfileConfig $profile,
        UploadedFile $uploadedFile,
        string $targetDirectory = '',
        ?string $volumeName = null,
        ?string $uploadId = null,
        int $chunkIndex = 0,
        int $totalChunks = 1,
        ?string $originalFilename = null,
        ?DateTimeImmutable $fixedDate = null,
    ): array {
        $fixedDate ??= new DateTimeImmutable();
        $cleanDir = $this->pathNormalizer->normalize($targetDirectory);
        $this->fileSecurityGuard->assertSafeDirectoryPath($cleanDir, $profile);
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $fixedDate);
        $this->assertUploadGranted($profile, $cleanDir, $volume->name);
        $effectiveDir = $this->resolveEffectiveUploadDir($profile, $cleanDir, $fixedDate);
        if ($effectiveDir !== $cleanDir) {
            $this->assertUploadGranted($profile, $effectiveDir, $volume->name);
        }

        $clientName = $originalFilename ?? $uploadedFile->getClientOriginalName();
        $this->fileSecurityGuard->assertSafeFilename($clientName, strictOsChars: false);

        if ($totalChunks < 1 || $chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            throw new UploadValidationException('Invalid upload chunk index.', 'errors.invalid_chunk_index');
        }

        if ($totalChunks > 1) {
            if (($profile->chunkUpload['enabled'] ?? true) !== true) {
                throw new UploadValidationException('Chunked uploads are disabled for this profile.', 'errors.chunk_disabled');
            }
            if ($uploadId === null || trim($uploadId) === '') {
                throw new UploadValidationException('Invalid upload session identifier.', 'errors.invalid_upload_id');
            }
            $this->filenameNormalizer->normalizeForUpload($clientName, $profile, PathNormalizer::basenameUtf8($effectiveDir), $fixedDate);

            return $this->handleChunk($profile, $uploadedFile, $cleanDir, $volume->name, $uploadId, $chunkIndex, $totalChunks, $clientName, $effectiveDir, $fixedDate);
        }

        $this->assertSubfolderCreationAllowed($profile, $cleanDir, $volume->name, $fixedDate);
        $this->assertNoAncestorFileCollision($profile, $effectiveDir, $volume->name, $fixedDate);
        $localPath = $uploadedFile->getPathname();

        return $this->finalizeFile($profile, $localPath, $clientName, $cleanDir, $volume->name, $effectiveDir, $fixedDate);
    }

    /**
     * Finalizes a file downloaded to a local temporary path (e.g. via RemoteUrlImporter).
     *
     * @return array{completed: bool, path: string, name: string, size: int}
     *
     * @throws FilesystemException
     */
    public function handleImportedTempFile(
        ProfileConfig $profile,
        string $localTempPath,
        string $clientName,
        string $targetDirectory = '',
        ?string $volumeName = null,
        ?DateTimeImmutable $fixedDate = null,
    ): array {
        $fixedDate ??= new DateTimeImmutable();
        $cleanDir = $this->pathNormalizer->normalize($targetDirectory);
        $this->fileSecurityGuard->assertSafeDirectoryPath($cleanDir, $profile);
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $fixedDate);
        $effectiveDir = $this->assertCanImportInto($profile, $cleanDir, $volume->name, $fixedDate);
        $this->fileSecurityGuard->assertSafeFilename($clientName, strictOsChars: false);

        return $this->finalizeFile($profile, $localTempPath, $clientName, $cleanDir, $volume->name, $effectiveDir, $fixedDate);
    }

    /**
     * Pre-authorizes upload + effective upload_subfolder + subfolder creation BEFORE
     * remote URL downloads execute so denied users cannot force outbound SSRF/bandwidth fetches.
     */
    public function assertCanImportInto(
        ProfileConfig $profile,
        string $targetDirectory = '',
        ?string $volumeName = null,
        ?DateTimeImmutable $fixedDate = null,
    ): string {
        $fixedDate ??= new DateTimeImmutable();
        $cleanDir = $this->pathNormalizer->normalize($targetDirectory);
        $this->fileSecurityGuard->assertSafeDirectoryPath($cleanDir, $profile);
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $fixedDate);
        $this->assertUploadGranted($profile, $cleanDir, $volume->name);
        $effectiveDir = $this->resolveEffectiveUploadDir($profile, $cleanDir, $fixedDate);
        if ($effectiveDir !== $cleanDir) {
            $this->assertUploadGranted($profile, $effectiveDir, $volume->name);
        }
        $this->assertSubfolderCreationAllowed($profile, $cleanDir, $volume->name, $fixedDate);
        $this->assertNoAncestorFileCollision($profile, $effectiveDir, $volume->name, $fixedDate);

        return $effectiveDir;
    }

    /**
     * Resolves the effective upload size cap: per-volume `upload_max_size` overrides profile `upload_max_size`.
     *
     * @return array{bytes: int, label: string}
     */
    private function resolveEffectiveUploadMaxSize(ProfileConfig $profile, ?string $volumeName, ?DateTimeImmutable $fixedDate = null): array
    {
        $volume = $fixedDate !== null
            ? $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $fixedDate)
            : $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        if ($volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '') {
            $label = trim($volume->uploadMaxSize);

            return [
                'bytes' => ByteSizeParser::parse($label),
                'label' => $label,
            ];
        }

        return [
            'bytes' => ByteSizeParser::parse($profile->uploadMaxSize),
            'label' => $profile->uploadMaxSize,
        ];
    }

    /**
     * @return array{completed: bool, path?: string, name?: string, size?: int, chunkIndex?: int}
     */
    private function handleChunk(
        ProfileConfig $profile,
        UploadedFile $chunkFile,
        string $cleanDir,
        string $volumeName,
        string $uploadId,
        int $chunkIndex,
        int $totalChunks,
        string $clientName,
        ?string $authorizedEffectiveDir = null,
        ?DateTimeImmutable $fixedDate = null,
    ): array {
        if ($totalChunks > self::MAX_CHUNKS) {
            throw new UploadValidationException(sprintf('Maximum allowed chunks (%d) exceeded.', self::MAX_CHUNKS), 'errors.max_chunks_exceeded', ['%max%' => self::MAX_CHUNKS]);
        }

        if ($chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            throw new UploadValidationException('Invalid upload chunk index.', 'errors.invalid_chunk_index');
        }

        $safeId = preg_replace('/[^a-zA-Z0-9_-]+/', '', $uploadId) ?? '';
        if (strlen($safeId) < 8 || strlen($safeId) > 80) {
            throw new UploadValidationException('Invalid upload session identifier.', 'errors.invalid_upload_id');
        }

        $effectiveLimit = $this->resolveEffectiveUploadMaxSize($profile, $volumeName, $fixedDate);
        $maxBytes = $effectiveLimit['bytes'];
        $maxLabel = $effectiveLimit['label'];
        $chunkSize = (int) $chunkFile->getSize();
        if ($maxBytes > 0 && $chunkSize > $maxBytes) {
            throw new UploadValidationException(sprintf('Chunk exceeds maximum allowed file size (%s).', $maxLabel), 'errors.chunk_too_large', ['%max%' => $maxLabel]);
        }

        $chunkDir = $this->resolveChunkDir($profile, $volumeName, $cleanDir, $safeId);

        if ($chunkIndex === 0 || random_int(1, 16) === 1) {
            $this->purgeStaleChunkDirs();
        }

        // Acquire the persistent external per-session lock once across directory creation, chunk write,
        // completeness check, and assembly so POSIX unlink/recreate cannot split locks or resurrect aborted sessions.
        $heldLockPath = $this->resolveChunkSessionLockFilePath($chunkDir);
        $lock = $this->acquireChunkSessionLock($chunkDir, false);
        $exceededMax = false;
        $assembledTempPath = null;

        try {
            $createdChunkDir = false;
            if (!is_dir($chunkDir)) {
                $this->assertSubfolderCreationAllowed($profile, $cleanDir, $volumeName, $fixedDate);
                $chunkEffectiveDir = $authorizedEffectiveDir ?? $this->resolveEffectiveUploadDir($profile, $cleanDir, $fixedDate);
                $this->assertNoAncestorFileCollision($profile, $chunkEffectiveDir, $volumeName, $fixedDate);
                $this->assertActiveChunkSessionCap(dirname($chunkDir), $chunkDir, $heldLockPath);
                if (!@mkdir($chunkDir, 0750, true) && !is_dir($chunkDir)) {
                    throw new UploadValidationException('Unable to allocate temporary chunk storage.', 'errors.chunk_assemble_failed');
                }
                $createdChunkDir = true;
            }

            try {
                $persistResult = $this->persistChunkLocked(
                    $chunkDir,
                    $chunkFile,
                    $chunkIndex,
                    $chunkSize,
                    $maxBytes,
                    $profile,
                    $volumeName,
                    $clientName,
                    $authorizedEffectiveDir ?? $cleanDir,
                    $totalChunks,
                    $fixedDate,
                );
            } catch (Throwable $e) {
                if ($createdChunkDir) {
                    $this->cleanupChunkDir($chunkDir);
                }

                throw $e;
            }
            $exceededMax = $persistResult['exceededMax'];

            if ($exceededMax) {
                $this->cleanupChunkDir($chunkDir);
            } elseif ($persistResult['receivedCount'] >= $totalChunks && $this->allChunksPresent($chunkDir, $totalChunks)) {
                try {
                    $assembledPath = $this->assembleChunks($chunkDir, $totalChunks, $maxBytes, $maxLabel, $clientName);
                    $assembledTempPath = $this->detachAssembledTempFile($assembledPath);
                } finally {
                    $this->cleanupChunkDir($chunkDir);
                }
            }
        } finally {
            $this->releaseChunkSessionLock($lock);
        }

        if ($exceededMax) {
            throw new UploadValidationException(sprintf('Uploaded file exceeds maximum allowed size (%s).', $maxLabel), 'errors.upload_too_large', ['%name%' => $clientName, '%max%' => $maxLabel]);
        }

        if ($assembledTempPath === null) {
            return ['completed' => false, 'chunkIndex' => $chunkIndex];
        }

        try {
            $this->assertSubfolderCreationAllowed($profile, $cleanDir, $volumeName, $fixedDate);
            $finalEffectiveDir = $authorizedEffectiveDir ?? $this->resolveEffectiveUploadDir($profile, $cleanDir, $fixedDate);
            $this->assertNoAncestorFileCollision($profile, $finalEffectiveDir, $volumeName, $fixedDate);

            return $this->finalizeFile($profile, $assembledTempPath, $clientName, $cleanDir, $volumeName, $finalEffectiveDir, $fixedDate);
        } finally {
            @unlink($assembledTempPath);
        }
    }

    private function assembleChunks(string $chunkDir, int $totalChunks, int $maxBytes, string $maxLabel, string $clientName): string
    {
        $assembledPath = $chunkDir . DIRECTORY_SEPARATOR . 'assembled.bin';
        $out = fopen($assembledPath, 'wb');
        if ($out === false) {
            throw new UploadValidationException('Unable to assemble uploaded chunks.', 'errors.chunk_assemble_failed');
        }

        $cumulativeBytes = 0;
        try {
            for ($i = 0; $i < $totalChunks; ++$i) {
                $part = $chunkDir . DIRECTORY_SEPARATOR . sprintf('part_%05d', $i);
                if (!is_file($part)) {
                    throw new UploadValidationException(sprintf('Missing upload chunk %d of %d.', $i + 1, $totalChunks), 'errors.chunk_missing', ['%index%' => $i + 1, '%total%' => $totalChunks]);
                }
                clearstatcache(true, $part);
                $cumulativeBytes += (int) filesize($part);
                if ($maxBytes > 0 && $cumulativeBytes > $maxBytes) {
                    throw new UploadValidationException(sprintf('Uploaded file exceeds maximum allowed size (%s).', $maxLabel), 'errors.upload_too_large', ['%name%' => $clientName, '%max%' => $maxLabel]);
                }
                $in = fopen($part, 'rb');
                if ($in === false) {
                    throw new UploadValidationException('Unable to assemble uploaded chunks.', 'errors.chunk_assemble_failed');
                }
                try {
                    $copied = stream_copy_to_stream($in, $out);
                } finally {
                    fclose($in);
                }
                if ($copied === false) {
                    throw new UploadValidationException('Unable to assemble uploaded chunks.', 'errors.chunk_assemble_failed');
                }
                @unlink($part);
            }
        } catch (Throwable $e) {
            if (is_resource($out)) {
                fclose($out);
                $out = null;
            }
            @unlink($assembledPath);
            throw $e;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
        }

        return $assembledPath;
    }

    /**
     * Acquires an exclusive lock stored outside `$chunkDir` in a private UID-scoped `0700` lock directory.
     * Lock files are never unlinked on session completion, eliminating POSIX inode-split races.
     *
     * @return resource|null returns `null` only when `$nonBlocking === true` and the lock is held
     */
    private function acquireChunkSessionLock(string $chunkDir, bool $nonBlocking)
    {
        $lockPath = $this->resolveChunkSessionLockFilePath($chunkDir);
        $handle = @fopen($lockPath, 'c+b');
        if ($handle === false) {
            if ($nonBlocking) {
                return null;
            }

            throw new UploadValidationException('Unable to acquire chunk session lock.', 'errors.chunk_assemble_failed');
        }

        $flags = $nonBlocking ? (LOCK_EX | LOCK_NB) : LOCK_EX;
        if (!@flock($handle, $flags)) {
            fclose($handle);
            if ($nonBlocking) {
                return null;
            }

            throw new UploadValidationException('Unable to acquire chunk session lock.', 'errors.chunk_assemble_failed');
        }

        return $handle;
    }

    private function resolveChunkSessionLockFilePath(string $chunkDir): string
    {
        $lockDir = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::resolve('liveux_fm_locks', true);
        if ($lockDir === null) {
            throw new UploadValidationException('Unable to allocate chunk session lock directory.', 'errors.chunk_assemble_failed');
        }

        // Bounded 256-stripe lock pool prevents per-session /tmp lock-file inode leaks.
        $lockPath = $lockDir . DIRECTORY_SEPARATOR . 'chunk_' . substr(hash('sha256', $chunkDir), 0, 2) . '.lock';
        if (is_link($lockPath)) {
            throw new UploadValidationException('Chunk session lock file must not be a symlink.', 'errors.chunk_assemble_failed');
        }

        return $lockPath;
    }

    private function detachAssembledTempFile(string $assembledPath): string
    {
        $chunkRoot = $this->resolveChunkRoot(true);
        if ($chunkRoot === null) {
            throw new UploadValidationException('Unable to allocate chunk upload directory.', 'errors.chunk_assemble_failed');
        }

        $target = $chunkRoot . DIRECTORY_SEPARATOR . 'liveux_fm_assembled_' . bin2hex(random_bytes(12)) . '.bin';
        if (@rename($assembledPath, $target)) {
            @chmod($target, 0600);

            return $target;
        }

        $in = @fopen($assembledPath, 'rb');
        $out = @fopen($target, 'wb');
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($target);
            throw new UploadValidationException('Unable to assemble uploaded chunks.', 'errors.chunk_assemble_failed');
        }
        @chmod($target, 0600);

        $outClosed = false;
        try {
            $copied = stream_copy_to_stream($in, $out);
            if ($copied === false) {
                throw new UploadValidationException('Unable to assemble uploaded chunks.', 'errors.chunk_assemble_failed');
            }
        } catch (Throwable $e) {
            fclose($out);
            $outClosed = true;
            @unlink($target);
            throw $e;
        } finally {
            fclose($in);
            if (!$outClosed) {
                fclose($out);
            }
            @unlink($assembledPath);
        }

        return $target;
    }

    /**
     * @param resource|null $handle
     */
    private function releaseChunkSessionLock($handle): void
    {
        if (!is_resource($handle)) {
            return;
        }
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Reads live filesystem state (another request may consume the parts between two calls).
     *
     * @phpstan-impure
     */
    private function allChunksPresent(string $chunkDir, int $totalChunks): bool
    {
        for ($i = 0; $i < $totalChunks; ++$i) {
            if (!is_file($chunkDir . DIRECTORY_SEPARATOR . sprintf('part_%05d', $i))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Cleans up any temporary chunk files left behind when a user cancels an in-progress chunked upload.
     */
    public function abortChunkedUpload(
        ProfileConfig $profile,
        string $uploadId,
        ?string $volumeName = null,
        string $targetDirectory = '',
    ): bool {
        $cleanDir = $this->pathNormalizer->normalize($targetDirectory);
        $this->fileSecurityGuard->assertSafeDirectoryPath($cleanDir, $profile);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $this->assertUploadGranted($profile, $cleanDir, $volume->name);
        $effectiveDir = $this->resolveEffectiveUploadDir($profile, $cleanDir, $snapshotDate);
        if ($effectiveDir !== $cleanDir) {
            $this->assertUploadGranted($profile, $effectiveDir, $volume->name);
        }

        $safeId = preg_replace('/[^a-zA-Z0-9_-]+/', '', $uploadId) ?? '';
        if (strlen($safeId) < 8 || strlen($safeId) > 80) {
            return false;
        }

        $chunkDir = $this->resolveChunkDir($profile, $volume->name, $cleanDir, $safeId);
        $lock = $this->acquireChunkSessionLock($chunkDir, true);
        if ($lock === null) {
            return false;
        }

        try {
            if (!is_dir($chunkDir)) {
                return false;
            }
            $this->cleanupChunkDir($chunkDir);
        } finally {
            $this->releaseChunkSessionLock($lock);
        }

        return true;
    }

    private function resolveChunkRoot(bool $create = false): ?string
    {
        $root = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::resolve('liveux_fm_chunks', $create);
        if ($root === null && $create) {
            throw new UploadValidationException('Unable to allocate chunk upload directory.', 'errors.chunk_assemble_failed');
        }

        return $root;
    }

    private function purgeStaleChunkDirs(?string $activeChunkDir = null, ?string $heldLockPath = null): void
    {
        $root = $this->resolveChunkRoot(false);
        if ($root === null || !is_dir($root)) {
            return;
        }

        $cutoff = time() - self::CHUNK_TTL_SECONDS;
        $purged = 0;
        foreach (scandir($root) ?: [] as $userEntry) {
            if ($userEntry === '.' || $userEntry === '..') {
                continue;
            }
            $userPath = $root . DIRECTORY_SEPARATOR . $userEntry;
            if (is_link($userPath)) {
                continue;
            }
            if (!is_dir($userPath)) {
                if (
                    is_file($userPath)
                    && str_starts_with($userEntry, 'liveux_fm_assembled_')
                    && str_ends_with($userEntry, '.bin')
                ) {
                    $fileMtime = @filemtime($userPath);
                    if (is_int($fileMtime) && $fileMtime < $cutoff && @unlink($userPath)) {
                        if (++$purged >= 100) {
                            return;
                        }
                    }
                }
                continue;
            }

            // Single scandir() per directory handles both legacy flat session dirs and user-partitioned dirs.
            $mtime = @filemtime($userPath);
            $entries = @scandir($userPath);
            if (!is_array($entries)) {
                continue;
            }
            if ($this->hasChunkSessionMarker($entries)) {
                if (is_int($mtime) && $mtime < $cutoff && $this->safelyPurgeUnlockedChunkDir($userPath, $cutoff, $activeChunkDir, $heldLockPath)) {
                    if (++$purged >= 100) {
                        return;
                    }
                }
                continue;
            }

            $remaining = 0;
            foreach ($entries as $sessionEntry) {
                if ($sessionEntry === '.' || $sessionEntry === '..') {
                    continue;
                }
                $sessionPath = $userPath . DIRECTORY_SEPARATOR . $sessionEntry;
                $sMtime = @filemtime($sessionPath);
                if (!is_link($sessionPath) && is_dir($sessionPath) && is_int($sMtime) && $sMtime < $cutoff && $this->safelyPurgeUnlockedChunkDir($sessionPath, $cutoff, $activeChunkDir, $heldLockPath)) {
                    if (++$purged >= 100) {
                        return;
                    }
                    continue;
                }
                ++$remaining;
            }
            // Only remove empty user-partition directories after TTL so we never race a fresh first-chunk mkdir().
            if ($remaining === 0 && is_int($mtime) && $mtime < $cutoff) {
                @rmdir($userPath);
            }
        }
    }

    /**
     * @param list<string> $entries
     */
    private function hasChunkSessionMarker(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (
                $entry === self::SESSION_LOCK_FILE
                || $entry === self::CHUNK_STATE_FILE
                || $entry === '.assemble.lock'
                || str_starts_with($entry, 'part_')
                || str_starts_with($entry, '.part_')
            ) {
                return true;
            }
        }

        return false;
    }

    private function assertActiveChunkSessionCap(string $userChunkRoot, ?string $activeChunkDir = null, ?string $heldLockPath = null): void
    {
        $userActive = $this->countDirEntries($userChunkRoot);
        if ($userActive >= self::MAX_USER_CHUNK_SESSIONS) {
            $this->purgeStaleChunkDirs($activeChunkDir, $heldLockPath);
            $userActive = $this->countDirEntries($userChunkRoot);
            if ($userActive >= self::MAX_USER_CHUNK_SESSIONS) {
                throw new UploadValidationException('Too many concurrent chunked upload sessions.', 'errors.chunk_assemble_failed');
            }
        }

        $root = $this->resolveChunkRoot(true);
        $totalActive = $root !== null ? $this->countTotalChunkSessions($root) : 0;
        if ($totalActive >= self::MAX_ACTIVE_CHUNK_SESSIONS) {
            $this->purgeStaleChunkDirs($activeChunkDir, $heldLockPath);
            if ($root !== null && $this->countTotalChunkSessions($root) >= self::MAX_ACTIVE_CHUNK_SESSIONS) {
                throw new UploadValidationException('Too many concurrent chunked upload sessions.', 'errors.chunk_assemble_failed');
            }
        }
    }

    private function countDirEntries(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                ++$count;
            }
        }

        return $count;
    }

    private function countTotalChunkSessions(string $root): int
    {
        if (!is_dir($root)) {
            return 0;
        }

        $total = 0;
        foreach (scandir($root) ?: [] as $userEntry) {
            if ($userEntry === '.' || $userEntry === '..') {
                continue;
            }
            $userPath = $root . DIRECTORY_SEPARATOR . $userEntry;
            if (!is_dir($userPath)) {
                continue;
            }
            $entries = @scandir($userPath);
            if (!is_array($entries)) {
                continue;
            }
            if ($this->hasChunkSessionMarker($entries)) {
                ++$total;
                continue;
            }
            foreach ($entries as $child) {
                if ($child !== '.' && $child !== '..') {
                    ++$total;
                }
            }
        }

        return $total;
    }

    /**
     * Persists a single chunk while the caller already holds the exclusive external session lock.
     * Maintains an O(1) `.state.json` manifest inside `$chunkDir` to avoid O(C²) directory scans
     * and repeated per-chunk S3 HEAD requests for overwrite-target sizes.
     *
     * @return array{exceededMax: bool, receivedCount: int}
     */
    private function persistChunkLocked(
        string $chunkDir,
        UploadedFile $chunkFile,
        int $chunkIndex,
        int $chunkSize,
        int $maxBytes,
        ProfileConfig $profile,
        ?string $volumeName,
        string $clientName,
        string $targetDir = '',
        int $totalChunks = 1,
        ?DateTimeImmutable $fixedDate = null,
    ): array {
        $partBase = sprintf('part_%05d', $chunkIndex);
        $partFile = $chunkDir . DIRECTORY_SEPARATOR . $partBase;
        $state = $this->readChunkState($chunkDir);
        if ($state['totalChunks'] !== null && $state['totalChunks'] !== $totalChunks) {
            throw new UploadValidationException('Upload chunk count does not match existing session.', 'errors.invalid_chunk_index');
        }
        // Reject mid-session filename changes for multi-chunk sessions while keeping defensive
        // overwrite-size cache invalidation intact for legacy single-chunk direct calls.
        if (($totalChunks > 1 || ($state['totalChunks'] !== null && $state['totalChunks'] > 1)) && $state['parts'] !== [] && $state['clientName'] !== null && $state['clientName'] !== $clientName) {
            throw new UploadValidationException('Upload filename does not match existing session.', 'errors.invalid_upload_id');
        }
        $prevPartSize = $state['parts'][$chunkIndex] ?? 0;
        $existingBytes = max(0, $state['totalBytes'] - $prevPartSize);

        if ($maxBytes > 0 && ($existingBytes + $chunkSize) > $maxBytes) {
            return ['exceededMax' => true, 'receivedCount' => count($state['parts'])];
        }

        $incomingBytes = $existingBytes + $chunkSize;
        if (
            ($state['clientName'] !== null && $state['clientName'] !== $clientName)
            || ($state['targetDir'] !== null && $state['targetDir'] !== $targetDir)
        ) {
            $state['overwriteTargetSize'] = null;
        }
        if ($incomingBytes > 0 && $this->quotaChecker !== null && ByteSizeParser::parse($profile->storageQuota) > 0) {
            if ($state['overwriteTargetSize'] === null) {
                $state['overwriteTargetSize'] = $this->resolveOverwriteTargetSize($profile, $volumeName, $targetDir, $clientName, $fixedDate);
            }
            $deltaBytes = max(0, $incomingBytes - $state['overwriteTargetSize']);
            if ($deltaBytes > 0) {
                $this->quotaChecker->assertHasQuota($profile, $volumeName, $deltaBytes);
            }
        }

        $tmpPartBase = sprintf('.part_%05d.%s.tmp', $chunkIndex, bin2hex(random_bytes(4)));
        $tmpPartPath = $chunkDir . DIRECTORY_SEPARATOR . $tmpPartBase;
        $chunkFile->move($chunkDir, $tmpPartBase);
        if (!@rename($tmpPartPath, $partFile)) {
            @unlink($tmpPartPath);
            throw new UploadValidationException('Unable to persist upload chunk.', 'errors.chunk_assemble_failed');
        }

        $state['parts'][$chunkIndex] = $chunkSize;
        $state['totalBytes'] = $incomingBytes;
        $state['clientName'] = $clientName;
        $state['totalChunks'] = $totalChunks;
        $state['targetDir'] = $targetDir;
        $this->writeChunkState($chunkDir, $state);

        return ['exceededMax' => false, 'receivedCount' => count($state['parts'])];
    }

    /**
     * @return array{parts: array<int, int>, totalBytes: int, overwriteTargetSize: ?int, clientName: ?string, totalChunks: ?int, targetDir: ?string}
     */
    private function readChunkState(string $chunkDir): array
    {
        $statePath = $chunkDir . DIRECTORY_SEPARATOR . self::CHUNK_STATE_FILE;
        if (is_file($statePath)) {
            $raw = @file_get_contents($statePath);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && is_array($decoded['parts'] ?? null) && is_int($decoded['totalBytes'] ?? null)) {
                $parts = [];
                foreach ($decoded['parts'] as $k => $v) {
                    if ((is_int($k) || ctype_digit((string) $k)) && is_int($v) && $v >= 0) {
                        $parts[(int) $k] = $v;
                    }
                }
                $overwriteSize = is_int($decoded['overwriteTargetSize'] ?? null) ? $decoded['overwriteTargetSize'] : null;
                $storedClientName = is_string($decoded['clientName'] ?? null) ? $decoded['clientName'] : null;
                $storedTotalChunks = is_int($decoded['totalChunks'] ?? null) && $decoded['totalChunks'] > 1 ? $decoded['totalChunks'] : null;
                $storedTargetDir = is_string($decoded['targetDir'] ?? null) ? $decoded['targetDir'] : null;

                return [
                    'parts' => $parts,
                    'totalBytes' => max(0, $decoded['totalBytes']),
                    'overwriteTargetSize' => $overwriteSize,
                    'clientName' => $storedClientName,
                    'totalChunks' => $storedTotalChunks,
                    'targetDir' => $storedTargetDir,
                ];
            }
        }

        return $this->rebuildChunkState($chunkDir);
    }

    /**
     * @return array{parts: array<int, int>, totalBytes: int, overwriteTargetSize: ?int, clientName: ?string, totalChunks: ?int, targetDir: ?string}
     */
    private function rebuildChunkState(string $chunkDir): array
    {
        $parts = [];
        $total = 0;
        foreach (scandir($chunkDir) ?: [] as $entry) {
            if (!str_starts_with($entry, 'part_')) {
                continue;
            }
            $idxStr = substr($entry, 5);
            if ($idxStr === '' || !ctype_digit($idxStr)) {
                continue;
            }
            $path = $chunkDir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($path)) {
                clearstatcache(true, $path);
                $sz = max(0, (int) @filesize($path));
                $parts[(int) $idxStr] = $sz;
                $total = ($sz > PHP_INT_MAX - $total) ? PHP_INT_MAX : ($total + $sz);
            }
        }

        return ['parts' => $parts, 'totalBytes' => $total, 'overwriteTargetSize' => null, 'clientName' => null, 'totalChunks' => null, 'targetDir' => null];
    }

    /**
     * @param array{parts: array<int, int>, totalBytes: int, overwriteTargetSize: ?int, clientName: ?string, totalChunks: ?int, targetDir: ?string} $state
     */
    private function writeChunkState(string $chunkDir, array $state): void
    {
        $json = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return;
        }
        $statePath = $chunkDir . DIRECTORY_SEPARATOR . self::CHUNK_STATE_FILE;
        $tmp = $statePath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !@rename($tmp, $statePath)) {
            @unlink($tmp);
        }
    }

    /**
     * When `overwrite_policy === 'overwrite'`, computes the byte size of an already-existing
     * target file so chunked uploads replacing a large file do not fail quota prematurely.
     */
    private function resolveOverwriteTargetSize(
        ProfileConfig $profile,
        ?string $volumeName,
        string $targetDir,
        string $clientName,
        ?DateTimeImmutable $fixedDate = null,
    ): int {
        if ($profile->overwritePolicy !== 'overwrite') {
            return 0;
        }

        try {
            $fixedDate ??= new DateTimeImmutable();
            $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $fixedDate);
            $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $fixedDate);
            $normalizedName = $this->filenameNormalizer->normalizeForUpload(
                $clientName,
                $profile,
                PathNormalizer::basenameUtf8($targetDir),
                $fixedDate,
            );
            $candidate = $this->pathNormalizer->join($targetDir, $normalizedName);
            $this->fileSecurityGuard->assertAccessiblePath($candidate, $profile);
            if (
                !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $candidate, $volume->name)
                || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $candidate, $volume->name)
            ) {
                return 0;
            }
            $s3Head = $this->storageFactory?->headS3Object($volume, $candidate, $filesystem);
            if ($s3Head !== null) {
                return $s3Head['exists'] ? max(0, $s3Head['size']) : 0;
            }
            if ($filesystem->fileExists($candidate)) {
                return max(0, $filesystem->fileSize($candidate));
            }
        } catch (Throwable) {
            return 0;
        }

        return 0;
    }

    private function resolveChunkDir(ProfileConfig $profile, ?string $volumeName, string $cleanDir, string $safeId): string
    {
        $root = $this->resolveChunkRoot(true);
        if ($root === null) {
            throw new UploadValidationException('Unable to allocate chunk upload directory.', 'errors.chunk_assemble_failed');
        }
        $userScope = $this->resolveChunkScopeIdentity();
        $userHash = hash('sha256', $userScope);
        $scopedId = hash('sha256', $profile->name . '|' . ($volumeName ?? '') . '|' . $cleanDir . '|' . $userScope . '|' . $safeId);

        return $root . DIRECTORY_SEPARATOR . $userHash . DIRECTORY_SEPARATOR . $scopedId;
    }

    private function safelyPurgeUnlockedChunkDir(
        string $chunkDir,
        int $cutoff,
        ?string $activeChunkDir = null,
        ?string $heldLockPath = null,
    ): bool {
        if ($activeChunkDir !== null && $chunkDir === $activeChunkDir) {
            return false;
        }

        $reentrantSameStripe = $heldLockPath !== null && $this->resolveChunkSessionLockFilePath($chunkDir) === $heldLockPath;
        $lock = $reentrantSameStripe ? null : $this->acquireChunkSessionLock($chunkDir, true);
        if (!$reentrantSameStripe && $lock === null) {
            return false;
        }

        try {
            clearstatcache(true, $chunkDir);
            if (!is_dir($chunkDir)) {
                return false;
            }
            $liveMtime = @filemtime($chunkDir);
            $statePath = $chunkDir . DIRECTORY_SEPARATOR . self::CHUNK_STATE_FILE;
            if (is_file($statePath)) {
                clearstatcache(true, $statePath);
                $stateMtime = @filemtime($statePath);
                if (is_int($stateMtime) && (!is_int($liveMtime) || $stateMtime > $liveMtime)) {
                    $liveMtime = $stateMtime;
                }
            }
            if (!is_int($liveMtime) || $liveMtime >= $cutoff) {
                return false;
            }

            $this->cleanupChunkDir($chunkDir);
        } finally {
            if ($lock !== null) {
                $this->releaseChunkSessionLock($lock);
            }
        }

        return true;
    }

    private function resolveChunkScopeIdentity(): string
    {
        $user = $this->security?->getUser();
        if ($user === null) {
            $req = $this->requestStack?->getCurrentRequest();
            if ($req !== null) {
                $sessionAvailable = $req->hasPreviousSession() || ($req->hasSession() && $req->getSession()->isStarted());
                if ($sessionAvailable) {
                    try {
                        $sid = $req->getSession()->getId();
                        if ($sid !== '') {
                            return 'anon_sess:' . $sid;
                        }
                    } catch (Throwable) {
                    }
                }
                $ip = $req->getClientIp();
                if (is_string($ip) && $ip !== '') {
                    return 'anon_ip:' . $ip;
                }
            }

            return 'anon';
        }

        return 'user:' . $user->getUserIdentifier();
    }

    private function cleanupChunkDir(string $chunkDir): void
    {
        if (!is_dir($chunkDir)) {
            return;
        }

        foreach (scandir($chunkDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($chunkDir . DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($chunkDir);
    }

    /**
     * @return array{completed: bool, path: string, name: string, size: int}
     */
    private function finalizeFile(
        ProfileConfig $profile,
        string $localTempPath,
        string $clientName,
        string $cleanDir,
        ?string $volumeName,
        ?string $authorizedEffectiveDir = null,
        ?DateTimeImmutable $fixedDate = null,
    ): array {
        $fixedDate ??= new DateTimeImmutable();
        clearstatcache(true, $localTempPath);
        $size = is_file($localTempPath) ? (int) filesize($localTempPath) : 0;
        $effectiveLimit = $this->resolveEffectiveUploadMaxSize($profile, $volumeName, $fixedDate);
        $maxBytes = $effectiveLimit['bytes'];
        $maxLabel = $effectiveLimit['label'];

        if ($maxBytes > 0 && $size > $maxBytes) {
            throw new UploadValidationException(sprintf('File "%s" exceeds maximum allowed size (%s).', $clientName, $maxLabel), 'errors.upload_too_large', ['%name%' => $clientName, '%max%' => $maxLabel]);
        }

        $effectiveDir = $authorizedEffectiveDir ?? $this->resolveEffectiveUploadDir($profile, $cleanDir, $fixedDate);
        // Normalize filename FIRST so MIME matching, SVG sanitization, and image optimization
        // inspect the exact final extension and basename that will be persisted.
        $normalizedName = $this->filenameNormalizer->normalizeForUpload($clientName, $profile, PathNormalizer::basenameUtf8($effectiveDir), $fixedDate);

        $mimeType = $this->detectMimeType($localTempPath, $normalizedName);
        $this->validateMimeType($profile, $mimeType, $normalizedName);

        $ext = PathNormalizer::extensionUtf8($normalizedName);
        if ($ext === 'svg' || FileSecurityGuard::isSvgFilename($normalizedName) || $mimeType === 'image/svg+xml') {
            clearstatcache(true, $localTempPath);
            if ($size > SvgSanitizer::MAX_SVG_BYTES) {
                throw new UploadValidationException('Invalid or unsafe SVG file rejected.', 'errors.svg_invalid');
            }
            $rawSvg = file_get_contents($localTempPath);
            if (!is_string($rawSvg) || trim($rawSvg) === '') {
                throw new UploadValidationException('Invalid or unsafe SVG file rejected.', 'errors.svg_invalid');
            }
            if (($profile->security['sanitize_svg'] ?? true) === true) {
                $sanitizedSvg = $this->svgSanitizer->sanitize($rawSvg);
                if ($sanitizedSvg === '') {
                    throw new UploadValidationException('Invalid or unsafe SVG file rejected.', 'errors.svg_invalid');
                }
                $written = @file_put_contents($localTempPath, $sanitizedSvg);
                if ($written === false || $written !== strlen($sanitizedSvg)) {
                    throw new UploadValidationException('Unable to persist sanitized SVG file.', 'errors.upload_failed');
                }
                clearstatcache(true, $localTempPath);
                $size = strlen($sanitizedSvg);
                if ($maxBytes > 0 && $size > $maxBytes) {
                    throw new UploadValidationException(sprintf('File "%s" exceeds maximum allowed size (%s).', $normalizedName, $maxLabel), 'errors.upload_too_large', ['%name%' => $normalizedName, '%max%' => $maxLabel]);
                }
            } elseif (SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype($rawSvg)) {
                throw new UploadValidationException('Invalid or unsafe SVG file rejected.', 'errors.svg_invalid');
            }
        } else {
            $optimized = $this->imageOptimizer->optimizeIfEnabled($localTempPath, $normalizedName, $mimeType, $profile);
            if ($optimized['optimized'] === true || $optimized['filename'] !== $normalizedName || $optimized['mime'] !== $mimeType) {
                $normalizedName = $optimized['filename'];
                $this->validateMimeType($profile, $optimized['mime'], $normalizedName);
            }
            $mimeType = $optimized['mime'];
            $size = $optimized['size'];
            if ($maxBytes > 0 && $size > $maxBytes) {
                throw new UploadValidationException(sprintf('File "%s" exceeds maximum allowed size (%s).', $normalizedName, $maxLabel), 'errors.upload_too_large', ['%name%' => $normalizedName, '%max%' => $maxLabel]);
            }
            $this->validateImageConstraints($profile, $localTempPath, $mimeType, $normalizedName);
        }

        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $fixedDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $fixedDate);

        $dupEnabled = $this->duplicateDetector !== null && $this->duplicateDetector->isEnabled($profile);
        $dupPolicy = $dupEnabled ? $this->duplicateDetector->getPolicy($profile) : 'warn';
        $strictDuplicatePolicy = $dupEnabled && ($dupPolicy === 'reject' || $dupPolicy === 'reuse');
        $duplicateOf = null;
        $reusedDuplicate = null;
        $duplicateRecorded = false;
        $createdParentDirectory = false;
        $overwroteExisting = false;
        if ($dupEnabled && !$strictDuplicatePolicy) {
            $candidateDup = $this->duplicateDetector->findDuplicate(
                $profile,
                $volume->name,
                $localTempPath,
                fn (string $candidate): bool => $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $candidate, $volume->name),
            );
            if ($candidateDup !== null) {
                $duplicateOf = $candidateDup;
            }
        }

        $commitUpload = function () use (
            $filesystem,
            $effectiveDir,
            $normalizedName,
            $profile,
            $volume,
            $size,
            $localTempPath,
            $strictDuplicatePolicy,
            $dupPolicy,
            &$reusedDuplicate,
            &$duplicateRecorded,
            &$createdParentDirectory,
            &$overwroteExisting,
        ): string {
            $canonicalDirKey = null;
            $reservedTargetPath = null;
            $ancestorDirLeases = [];
            try {
                if (!$volume->isLocalFilesystem()) {
                    if ($effectiveDir !== '') {
                        $ancestorDirLeases = $this->acquireCloudAncestorDirectoryLeases($filesystem, $profile, $volume, $effectiveDir);
                    }
                    $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $effectiveDir, $profile->basePath);
                    $resolved = CloudPathReservationStore::withLockedReservations(
                        $canonicalDirKey,
                        function (array &$reserved, int $now, array $dirLeases = []) use ($filesystem, $effectiveDir, $normalizedName, $profile, $volume, &$reservedTargetPath): array {
                            $res = $this->resolveOverwritePolicy($filesystem, $effectiveDir, $normalizedName, $profile->overwritePolicy, $volume, $reserved, $dirLeases);
                            $candidateNormKey = CloudPathReservationStore::normalizeEntryKey($res['path']);
                            $shouldReserve = ($res['reservedByOther'] ?? false) !== true && !isset($reserved[$candidateNormKey]);
                            if ($shouldReserve) {
                                $reservedTargetPath = $res['path'];
                                $reserved[$candidateNormKey] = $now + 120;
                            }

                            return $res;
                        },
                    );
                } else {
                    $resolved = $this->resolveOverwritePolicy($filesystem, $effectiveDir, $normalizedName, $profile->overwritePolicy, $volume);
                }
                $targetPath = $resolved['path'];
                // The final target must also be accessible and upload-authorized: never overwrite hidden / excluded / voter-denied files.
                $this->fileSecurityGuard->assertAccessiblePath($targetPath, $profile);
                $this->assertUploadGranted($profile, $targetPath, $volume->name);

                $overwriteHead = $resolved['existingHead'];
                if ($profile->overwritePolicy === 'overwrite' && $overwriteHead === null && $resolved['existedAsFile'] === null) {
                    $overwriteHead = $this->storageFactory?->headS3Object($volume, $targetPath, $filesystem);
                }
                $isOverwritingExisting = $profile->overwritePolicy === 'overwrite'
                    && (
                        $overwriteHead !== null
                            ? $overwriteHead['exists']
                            : ($resolved['existedAsFile'] ?? $filesystem->fileExists($targetPath))
                    );

                // Check duplicate policies after overwrite resolution so `overwrite_policy: 'reject'` runs first
                // and `overwrite_policy: 'overwrite'` never treats the file being replaced as a duplicate of itself.
                if ($strictDuplicatePolicy && $this->duplicateDetector !== null) {
                    $candidateDup = $this->duplicateDetector->findDuplicate(
                        $profile,
                        $volume->name,
                        $localTempPath,
                        fn (string $candidate): bool => (!$isOverwritingExisting || $candidate !== $targetPath)
                            && $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $candidate, $volume->name),
                    );
                    if ($candidateDup !== null) {
                        if ($dupPolicy === 'reject') {
                            throw new UploadValidationException(sprintf('Identical file already exists at "/%s".', $candidateDup), 'errors.duplicate_file_detected', ['%existing%' => '/' . $candidateDup]);
                        }
                        if ($dupPolicy === 'reuse') {
                            $reusedDuplicate = $candidateDup;

                            return '';
                        }
                    }
                }

                if ($isOverwritingExisting) {
                    $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $targetPath, $volume->name);
                    $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $targetPath, $volume->name);
                    $this->usageGuard?->assertAllowed($profile, $volume, $targetPath, false, 'overwrite');
                }
                $overwroteExisting = $isOverwritingExisting || ($resolved['reservedByOther'] ?? false);
                $existingSize = ($isOverwritingExisting && !($resolved['reservedByOther'] ?? false))
                    ? ($overwriteHead !== null ? $overwriteHead['size'] : $filesystem->fileSize($targetPath))
                    : 0;
                $deltaBytes = max(0, $size - $existingSize);
                if ($deltaBytes > 0) {
                    $this->quotaChecker?->assertHasQuota($profile, $volume->name, $deltaBytes);
                }

                $stream = fopen($localTempPath, 'rb');
                if ($stream === false) {
                    throw new UploadValidationException('Unable to read uploaded file stream.', 'errors.upload_stream_unreadable');
                }

                if ($volume->isLocalFilesystem() && $effectiveDir !== '' && !$filesystem->directoryExists($effectiveDir)) {
                    $createdParentDirectory = true;
                }

                try {
                    $filesystem->writeStream($targetPath, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $canonicalForQuota = $this->pathNormalizer->buildCanonicalKey($volume, $targetPath, $profile->basePath);
                $this->quotaChecker?->adjustCachedUsedBytes($profile, $volume->name, $size - $existingSize, $canonicalForQuota);
                if ($strictDuplicatePolicy && $this->duplicateDetector !== null) {
                    $this->duplicateDetector->recordUploadedFile($profile, $volume->name, $targetPath, $size, $canonicalForQuota);
                    $duplicateRecorded = true;
                }

                return $targetPath;
            } finally {
                if ($canonicalDirKey !== null && $reservedTargetPath !== null) {
                    CloudPathReservationStore::release($canonicalDirKey, $reservedTargetPath);
                }
                if ($ancestorDirLeases !== []) {
                    $this->releaseCloudAncestorDirectoryLeases($ancestorDirLeases);
                }
            }
        };

        $hasQuota = ByteSizeParser::parse($profile->storageQuota) > 0;
        $needsCollisionLock = $volume->isLocalFilesystem() || $profile->overwritePolicy !== 'overwrite' || $strictDuplicatePolicy;
        if (!$hasQuota && !$strictDuplicatePolicy && $profile->overwritePolicy === 'rename' && !$volume->isLocalFilesystem()) {
            // Release the per-directory collision lock immediately after reserving a unique target path
            // so parallel cloud uploads (`parallel_uploads: 3`) stream concurrently over the network.
            $targetPath = $this->uploadCloudRenameWithoutNetworkLock($profile, $volume, $filesystem, $effectiveDir, $normalizedName, $localTempPath, $size);
        } else {
            $lockScope = $strictDuplicatePolicy ? null : $effectiveDir;
            $targetPath = ($this->quotaChecker !== null && ($hasQuota || $needsCollisionLock))
                ? $this->quotaChecker->withQuotaLock($profile, $volume->name, $commitUpload, $needsCollisionLock, $lockScope)
                : $commitUpload();
        }

        if ($reusedDuplicate !== null) {
            return [
                'completed' => true,
                'path' => $reusedDuplicate,
                'name' => PathNormalizer::basenameUtf8($reusedDuplicate),
                'size' => $size,
                'duplicateOf' => $reusedDuplicate,
                'reused' => true,
            ];
        }

        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $targetPath, $profile->basePath);
        if (!$duplicateRecorded && $dupEnabled && $this->duplicateDetector !== null) {
            $this->duplicateDetector->recordUploadedFile($profile, $volume->name, $targetPath, $size, $canonical);
        }
        $this->eventDispatcher->dispatch(new FileUploadedEvent($profile, $volume, $targetPath, $canonical, $size, $mimeType, false, $localTempPath, $createdParentDirectory));
        $this->prewarmLocalThumbnail($profile, $targetPath, $canonical, $localTempPath, $size);

        $response = [
            'completed' => true,
            'path' => $targetPath,
            'name' => PathNormalizer::basenameUtf8($targetPath),
            'size' => $size,
        ];
        if ($overwroteExisting) {
            $response['overwritten'] = true;
        }
        if ($duplicateOf !== null && (!$overwroteExisting || $duplicateOf !== $targetPath)) {
            $response['duplicateOf'] = $duplicateOf;
        }

        return $response;
    }

    /**
     * Reserves a unique destination path under a short per-directory lock and executes the cloud
     * `writeStream` outside the lock so concurrent uploads never serialize on S3 network RTTs.
     */
    private function uploadCloudRenameWithoutNetworkLock(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $effectiveDir,
        string $normalizedName,
        string $localTempPath,
        int $size,
    ): string {
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $effectiveDir, $profile->basePath);
        $ancestorDirLeases = [];
        $targetPath = null;
        try {
            if ($effectiveDir !== '') {
                $ancestorDirLeases = $this->acquireCloudAncestorDirectoryLeases($filesystem, $profile, $volume, $effectiveDir);
            }
            $reserveTarget = function () use ($filesystem, $effectiveDir, $normalizedName, $profile, $volume, $canonicalDirKey): string {
                return CloudPathReservationStore::withLockedReservations($canonicalDirKey, function (array &$reserved, int $now, array $dirLeases = []) use ($filesystem, $effectiveDir, $normalizedName, $profile, $volume): string {
                    $resolved = $this->resolveOverwritePolicy($filesystem, $effectiveDir, $normalizedName, 'rename', $volume, $reserved, $dirLeases);
                    $candidate = $resolved['path'];
                    $this->fileSecurityGuard->assertAccessiblePath($candidate, $profile);
                    $this->assertUploadGranted($profile, $candidate, $volume->name);
                    $reserved[CloudPathReservationStore::normalizeEntryKey($candidate)] = $now + 600;

                    return $candidate;
                });
            };

            $targetPath = $this->quotaChecker !== null
                ? $this->quotaChecker->withQuotaLock($profile, $volume->name, $reserveTarget, true, $effectiveDir)
                : $reserveTarget();

            $stream = fopen($localTempPath, 'rb');
            if ($stream === false) {
                throw new UploadValidationException('Unable to read uploaded file stream.', 'errors.upload_stream_unreadable');
            }
            try {
                $filesystem->writeStream($targetPath, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $canonicalForQuota = $this->pathNormalizer->buildCanonicalKey($volume, $targetPath, $profile->basePath);
            $this->quotaChecker?->adjustCachedUsedBytes($profile, $volume->name, $size, $canonicalForQuota);

            return $targetPath;
        } finally {
            if ($targetPath !== null) {
                CloudPathReservationStore::release($canonicalDirKey, $targetPath);
            }
            if ($ancestorDirLeases !== []) {
                $this->releaseCloudAncestorDirectoryLeases($ancestorDirLeases);
            }
        }
    }

    /**
     * Acquires top-down cloud directory leases for every ancestor segment of `$effectiveDir`,
     * atomically preventing a concurrent file upload from shadowing any parent folder.
     *
     * @return list<array{dirKey: string, path: string, leaseId: string}>
     */
    private function acquireCloudAncestorDirectoryLeases(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $effectiveDir,
    ): array {
        $segments = [];
        $cursor = $effectiveDir;
        while ($cursor !== '') {
            $segments[] = $cursor;
            $next = PathNormalizer::dirnameUtf8($cursor);
            if ($next === $cursor) {
                break;
            }
            $cursor = $next;
        }

        $acquired = [];
        try {
            foreach (array_reverse($segments) as $segment) {
                $parentDir = PathNormalizer::dirnameUtf8($segment);
                $canonicalParentKey = $this->pathNormalizer->buildCanonicalKey($volume, $parentDir, $profile->basePath);
                $normKey = CloudPathReservationStore::normalizeEntryKey($segment);
                $leaseId = CloudPathReservationStore::acquireDirectoryLease(
                    $canonicalParentKey,
                    $segment,
                    600,
                    function (array $fileReserved) use ($filesystem, $volume, $segment, $normKey): bool {
                        $s3Head = $this->storageFactory?->headS3Object($volume, $segment, $filesystem);
                        $liveFileExists = $s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($segment);
                        if (isset($fileReserved[$normKey]) || $liveFileExists) {
                            $basename = PathNormalizer::basenameUtf8($segment);

                            throw new UploadValidationException(sprintf('Target "%s" already exists.', $basename), 'errors.target_exists', ['%name%' => $basename]);
                        }

                        return true;
                    },
                );
                if ($leaseId !== null) {
                    $acquired[] = [
                        'dirKey' => $canonicalParentKey,
                        'path' => $segment,
                        'leaseId' => $leaseId,
                    ];
                }
            }
        } catch (Throwable $e) {
            $this->releaseCloudAncestorDirectoryLeases($acquired);

            throw $e;
        }

        return $acquired;
    }

    /**
     * @param list<array{dirKey: string, path: string, leaseId: string}> $leases
     */
    private function releaseCloudAncestorDirectoryLeases(array $leases): void
    {
        foreach (array_reverse($leases) as $lease) {
            CloudPathReservationStore::releaseDirectoryLease($lease['dirKey'], $lease['path'], $lease['leaseId']);
        }
    }

    /**
     * Generates the cached thumbnail immediately from the local temp file before it is cleaned up,
     * avoiding a redundant cloud `GetObject` download when the grid renders the newly uploaded image.
     */
    private function prewarmLocalThumbnail(
        ProfileConfig $profile,
        string $targetPath,
        string $canonicalPath,
        string $localTempPath,
        int $size,
    ): void {
        if (
            $this->thumbnailManager === null
            || !$profile->isThumbnailEnabled()
            || $size <= 0
            || $size > 26_214_400
        ) {
            return;
        }

        $ext = PathNormalizer::extensionUtf8($targetPath);
        if (!in_array($ext, FileSecurityGuard::SAFE_RASTER_EXTENSIONS, true)) {
            return;
        }

        try {
            $this->thumbnailManager->regenerateFromFile($profile, $canonicalPath, $localTempPath);
        } catch (Throwable) {
            // Best-effort thumbnail warmup: never fail an upload if image driver is unavailable.
        }
    }

    private function assertUploadGranted(ProfileConfig $profile, string $cleanDir, ?string $volumeName): void
    {
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanDir, $volumeName);
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $cleanDir, $volumeName);
    }

    private function assertSubfolderCreationAllowed(ProfileConfig $profile, string $cleanDir, string $volumeName, ?DateTimeImmutable $fixedDate = null): void
    {
        if ($cleanDir === '') {
            return;
        }

        // Fast-path: if the caller already holds CREATE_FOLDER permission from root through $cleanDir, avoid an S3 directoryExists() probe.
        if (
            $this->authorizer->isGranted($profile, FileManagerPermissions::CREATE_FOLDER, '', $volumeName)
            && $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $cleanDir, $volumeName)
        ) {
            return;
        }

        $filesystem = $fixedDate !== null
            ? $this->volumeRegistry->getFilesystemWithContext($profile, $volumeName, $fixedDate)
            : $this->volumeRegistry->getFilesystem($profile, $volumeName);
        if ($filesystem->directoryExists($cleanDir)) {
            return;
        }

        $immediateParent = PathNormalizer::dirnameUtf8($cleanDir);
        $existingAncestor = $immediateParent;
        while ($existingAncestor !== '' && !$filesystem->directoryExists($existingAncestor)) {
            $existingAncestor = PathNormalizer::dirnameUtf8($existingAncestor);
        }

        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $existingAncestor, $volumeName);
        if ($immediateParent !== $existingAncestor) {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $immediateParent, $volumeName);
        }
    }

    /**
     * Prevents uploading beneath an existing file path (both local volumes and flat cloud namespaces).
     */
    private function assertNoAncestorFileCollision(ProfileConfig $profile, string $dirPath, string $volumeName, ?DateTimeImmutable $fixedDate = null): void
    {
        if ($dirPath === '') {
            return;
        }

        $prefixes = [];
        $acc = '';
        foreach (explode('/', $dirPath) as $seg) {
            if ($seg === '') {
                continue;
            }
            $acc = $acc === '' ? $seg : $acc . '/' . $seg;
            $prefixes[] = $acc;
        }
        if ($prefixes === []) {
            return;
        }

        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $fixedDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $fixedDate);
        $prefetchedHeads = (
            !$volume->isLocalFilesystem()
            && count($prefixes) >= 2
            && $this->storageFactory !== null
            && $this->storageFactory->canRunS3CommandPool($volume, $filesystem)
        ) ? $this->storageFactory->batchHeadS3Objects($volume, $prefixes, $filesystem, 6) : [];

        foreach ($prefixes as $ancPrefix) {
            if (isset($prefetchedHeads[$ancPrefix])) {
                $isFile = $prefetchedHeads[$ancPrefix]['exists'];
            } elseif (!$volume->isLocalFilesystem() && count($prefixes) === 1 && $this->storageFactory !== null) {
                $head = $this->storageFactory->headS3Object($volume, $ancPrefix, $filesystem);
                $isFile = $head !== null ? $head['exists'] : $filesystem->fileExists($ancPrefix);
            } else {
                $isFile = $filesystem->fileExists($ancPrefix);
            }

            if (
                $isFile
                || (
                    !$volume->isLocalFilesystem()
                    && CloudPathReservationStore::isFileReserved(
                        $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($ancPrefix), $profile->basePath),
                        $ancPrefix,
                    )
                )
            ) {
                $basename = PathNormalizer::basenameUtf8($ancPrefix);

                throw new UploadValidationException(sprintf('Target "%s" already exists.', $basename), 'errors.target_exists', ['%name%' => $basename]);
            }
        }
    }

    private function detectMimeType(string $localTempPath, string $clientName): string
    {
        $mimeTypes = MimeTypes::getDefault();
        $guessed = $mimeTypes->guessMimeType($localTempPath);
        $ext = PathNormalizer::extensionUtf8($clientName);
        if ($ext === '' && FileSecurityGuard::isSvgFilename($clientName)) {
            $ext = 'svg';
        }
        $resolved = ($guessed !== null && $guessed !== '')
            ? $guessed
            : ($mimeTypes->getMimeTypes($ext)[0] ?? 'application/octet-stream');

        return $this->canonicalizeSvgMime($localTempPath, $ext, $resolved);
    }

    private function canonicalizeSvgMime(string $localTempPath, string $ext, string $mime): string
    {
        $clean = strtolower(trim(explode(';', $mime, 2)[0]));
        if ($clean === 'image/svg') {
            return 'image/svg+xml';
        }
        if ($ext === 'svg' && in_array($clean, ['text/plain', 'text/xml', 'application/xml', 'application/octet-stream'], true)) {
            return 'image/svg+xml';
        }
        if (in_array($clean, ['text/plain', 'text/xml', 'application/xml', 'application/octet-stream'], true) && FileSecurityGuard::looksLikeSvgDocument($localTempPath)) {
            return 'image/svg+xml';
        }

        return $mime;
    }

    private function validateMimeType(ProfileConfig $profile, string $mimeType, string $clientName): void
    {
        $this->fileSecurityGuard->assertSafeFilename($clientName);
        $this->fileSecurityGuard->assertMimeMatchesExtension($clientName, $mimeType);

        $normalizedMime = strtolower(trim(explode(';', $mimeType, 2)[0]));
        if ($this->fileSecurityGuard->matchesMimeList($normalizedMime, $profile->uploadDeny)) {
            throw new UploadValidationException(sprintf('MIME type "%s" is denied by upload_deny policy.', $normalizedMime), 'errors.upload_mime_denied', ['%mime%' => $normalizedMime]);
        }
        $this->fileSecurityGuard->assertNotDeniedByExtensionFallback($clientName, $normalizedMime, $profile);

        if (
            $profile->uploadAllow !== []
            && !$this->fileSecurityGuard->matchesMimeList($normalizedMime, $profile->uploadAllow)
            && !$this->fileSecurityGuard->isZipContainerFallbackAllowed($clientName, $normalizedMime, $profile)
        ) {
            throw new UploadValidationException(sprintf('MIME type "%s" is not in upload_allow list.', $normalizedMime), 'errors.upload_mime_not_allowed', ['%mime%' => $normalizedMime]);
        }
    }

    /**
     * @param array<string, int> $reservedLowerPaths
     * @param array<string, int> $reservedDirLowerPaths
     *
     * @return array{path: string, existingHead: ?array{exists: bool, size: int, etag: string}, existedAsFile: ?bool, reservedByOther?: bool}
     */
    private function resolveOverwritePolicy(
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $filename,
        string $policy,
        VolumeConfig $volume,
        array $reservedLowerPaths = [],
        array $reservedDirLowerPaths = [],
    ): array {
        $candidate = $this->pathNormalizer->join($cleanDir, $filename);
        $isLocal = $volume->isLocalFilesystem();
        $normKey = CloudPathReservationStore::normalizeEntryKey($candidate);
        $isReservedDir = isset($reservedDirLowerPaths[$normKey]);
        $isReservedCandidate = isset($reservedLowerPaths[$normKey]);
        $s3Head = (!$isLocal && !$isReservedCandidate) ? $this->storageFactory?->headS3Object($volume, $candidate, $filesystem) : null;
        if ($isReservedCandidate) {
            if ($policy === 'overwrite' && !$isReservedDir && !$filesystem->directoryExists($candidate)) {
                return ['path' => $candidate, 'existingHead' => null, 'existedAsFile' => true, 'reservedByOther' => true];
            }
            if ($policy === 'reject') {
                throw new UploadValidationException(sprintf('File "%s" already exists (overwrite_policy: reject).', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
            }
        } elseif ($s3Head !== null && $s3Head['exists']) {
            if ($policy === 'overwrite') {
                return ['path' => $candidate, 'existingHead' => $s3Head, 'existedAsFile' => true];
            }
            if ($policy === 'reject') {
                throw new UploadValidationException(sprintf('File "%s" already exists (overwrite_policy: reject).', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
            }
        } else {
            $isDirCollision = $filesystem->directoryExists($candidate);
            $fileExists = $s3Head !== null ? false : $filesystem->fileExists($candidate);
            if (!$isDirCollision && !$fileExists) {
                return ['path' => $candidate, 'existingHead' => $s3Head, 'existedAsFile' => false];
            }

            if ($policy === 'overwrite' && !$isDirCollision) {
                return ['path' => $candidate, 'existingHead' => $s3Head, 'existedAsFile' => true];
            }

            if ($policy === 'reject') {
                throw new UploadValidationException(sprintf('File "%s" already exists (overwrite_policy: reject).', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
            }
        }

        $ext = PathNormalizer::extensionUtf8($filename);
        $extTailBytes = $ext !== '' ? strlen($ext) + 1 : 0;
        if ($extTailBytes >= 246) {
            throw new UploadValidationException(sprintf('Filename "%s" is too long to rename safely.', $filename), 'errors.upload_failed');
        }
        $maxBaseBytes = min(200, 255 - $extTailBytes - 9);
        $base = UnicodeHelper::truncateStemBytes(PathNormalizer::stemUtf8($filename), $maxBaseBytes);
        if ($base === '') {
            $base = substr('file', 0, $maxBaseBytes);
        }

        if (!$isLocal) {
            $resolvedFromListing = $this->resolveUniqueNameFromDirectoryListing($filesystem, $cleanDir, $base, $ext, $reservedLowerPaths);
            if ($resolvedFromListing !== null) {
                return ['path' => $resolvedFromListing, 'existingHead' => null, 'existedAsFile' => false];
            }
        }

        $isTaken = static fn (string $path): bool => isset($reservedLowerPaths[CloudPathReservationStore::normalizeEntryKey($path)])
            || $filesystem->fileExists($path)
            || $filesystem->directoryExists($path);

        $counter = 1;

        do {
            $nextName = $ext !== '' ? sprintf('%s-%d.%s', $base, $counter, $ext) : sprintf('%s-%d', $base, $counter);
            $candidate = $this->pathNormalizer->join($cleanDir, $nextName);
            ++$counter;
        } while ($counter <= 100 && $isTaken($candidate));

        if ($isTaken($candidate)) {
            $suffix = bin2hex(random_bytes(4));
            $fallbackName = $ext !== '' ? sprintf('%s-%s.%s', $base, $suffix, $ext) : sprintf('%s-%s', $base, $suffix);
            $candidate = $this->pathNormalizer->join($cleanDir, $fallbackName);
            if ($isTaken($candidate)) {
                throw new UploadValidationException(sprintf('File "%s" already exists.', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
            }
        }

        return ['path' => $candidate, 'existingHead' => null, 'existedAsFile' => false];
    }

    /**
     * Resolves a collision-free filename on cloud volumes in a single `listContents()` call
     * instead of up to 200 sequential `HeadObject` round-trips.
     *
     * @param array<string, int> $reservedLowerPaths
     */
    private function resolveUniqueNameFromDirectoryListing(
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $base,
        string $ext,
        array $reservedLowerPaths = [],
    ): ?string {
        try {
            $existing = [];
            foreach (array_keys($reservedLowerPaths) as $reservedPath) {
                $existing[PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc(PathNormalizer::basenameUtf8((string) $reservedPath)))] = true;
            }
            $count = 0;
            foreach ($filesystem->listContents($cleanDir, false) as $attr) {
                $existing[PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc(PathNormalizer::basenameUtf8($attr->path())))] = true;
                if (++$count >= 5000) {
                    return null;
                }
            }
        } catch (Throwable) {
            return null;
        }

        for ($counter = 1; $counter <= 500; ++$counter) {
            $nextName = $ext !== '' ? sprintf('%s-%d.%s', $base, $counter, $ext) : sprintf('%s-%d', $base, $counter);
            if (!isset($existing[PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($nextName))])) {
                return $this->pathNormalizer->join($cleanDir, $nextName);
            }
        }

        $suffix = bin2hex(random_bytes(4));
        $fallbackName = $ext !== '' ? sprintf('%s-%s.%s', $base, $suffix, $ext) : sprintf('%s-%s', $base, $suffix);
        if (!isset($existing[PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($fallbackName))])) {
            return $this->pathNormalizer->join($cleanDir, $fallbackName);
        }

        return null;
    }

    private function resolveEffectiveUploadDir(ProfileConfig $profile, string $cleanDir, ?DateTimeImmutable $fixedDate = null): string
    {
        if ($profile->uploadSubfolder === null || trim($profile->uploadSubfolder) === '') {
            return $cleanDir;
        }

        $rawSub = $this->dynamicPathResolver !== null
            ? $this->dynamicPathResolver->resolve($profile->uploadSubfolder, $fixedDate)
            : $profile->uploadSubfolder;
        $cleanSub = $this->pathNormalizer->normalize($rawSub);
        if ($cleanSub === '') {
            return $cleanDir;
        }

        $joined = $this->pathNormalizer->join($cleanDir, $cleanSub);
        $this->fileSecurityGuard->assertAccessiblePath($joined, $profile);

        return $joined;
    }

    private function validateImageConstraints(
        ProfileConfig $profile,
        string $localTempPath,
        string $mimeType,
        string $clientName,
    ): void {
        $constraints = $profile->imageConstraints;
        if ($constraints === []) {
            return;
        }

        $minW = is_int($constraints['min_width'] ?? null) && $constraints['min_width'] > 0 ? $constraints['min_width'] : null;
        $minH = is_int($constraints['min_height'] ?? null) && $constraints['min_height'] > 0 ? $constraints['min_height'] : null;
        $maxW = is_int($constraints['max_width'] ?? null) && $constraints['max_width'] > 0 ? $constraints['max_width'] : null;
        $maxH = is_int($constraints['max_height'] ?? null) && $constraints['max_height'] > 0 ? $constraints['max_height'] : null;
        $ratioStr = is_string($constraints['aspect_ratio'] ?? null) && trim($constraints['aspect_ratio']) !== ''
            ? trim($constraints['aspect_ratio'])
            : null;

        if ($minW === null && $minH === null && $maxW === null && $maxH === null && $ratioStr === null) {
            return;
        }

        if (!in_array(strtolower($mimeType), ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/bmp'], true)) {
            return;
        }

        $info = @getimagesize($localTempPath);
        if (!is_array($info) || $info[0] <= 0 || $info[1] <= 0) {
            throw new UploadValidationException(sprintf('Unable to determine dimensions of image "%s".', $clientName), 'errors.edited_image_invalid');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $this->assertImageDimensions($clientName, $width, $height, $minW, $minH, $maxW, $maxH);
        if ($ratioStr !== null) {
            $tolerance = is_numeric($constraints['aspect_ratio_tolerance'] ?? null)
                ? max(0.0, min(0.5, (float) $constraints['aspect_ratio_tolerance']))
                : 0.05;
            $this->assertImageAspectRatio($clientName, $width, $height, $ratioStr, $tolerance);
        }
    }

    private function assertImageDimensions(
        string $clientName,
        int $width,
        int $height,
        ?int $minW,
        ?int $minH,
        ?int $maxW,
        ?int $maxH,
    ): void {
        if (($minW !== null && $width < $minW) || ($minH !== null && $height < $minH)) {
            $minWLabel = (string) ($minW ?? 0);
            $minHLabel = (string) ($minH ?? 0);
            throw new UploadValidationException(sprintf('Image "%s" (%dx%dpx) is smaller than the minimum required (%sx%spx).', $clientName, $width, $height, $minWLabel, $minHLabel), 'errors.image_too_small', ['%name%' => $clientName, '%width%' => $width, '%height%' => $height, '%minWidth%' => $minW ?? 0, '%minHeight%' => $minH ?? 0]);
        }

        if (($maxW !== null && $width > $maxW) || ($maxH !== null && $height > $maxH)) {
            $maxWLabel = $maxW !== null ? (string) $maxW : '∞';
            $maxHLabel = $maxH !== null ? (string) $maxH : '∞';
            throw new UploadValidationException(sprintf('Image "%s" (%dx%dpx) exceeds maximum allowed dimensions (%sx%spx).', $clientName, $width, $height, $maxWLabel, $maxHLabel), 'errors.image_too_large_dim', ['%name%' => $clientName, '%width%' => $width, '%height%' => $height, '%maxWidth%' => $maxW ?? '∞', '%maxHeight%' => $maxH ?? '∞']);
        }
    }

    private function assertImageAspectRatio(
        string $clientName,
        int $width,
        int $height,
        string $expectedRatioLabel,
        float $tolerance,
    ): void {
        $expected = $this->parseAspectRatio($expectedRatioLabel);
        if ($expected === null || $expected <= 0.0) {
            return;
        }

        $actual = $width / $height;
        $delta = abs($actual - $expected) / $expected;
        if ($delta > $tolerance) {
            throw new UploadValidationException(sprintf('Image "%s" (%dx%dpx) does not match required aspect ratio (%s).', $clientName, $width, $height, $expectedRatioLabel), 'errors.image_aspect_ratio', ['%name%' => $clientName, '%width%' => $width, '%height%' => $height, '%expected%' => $expectedRatioLabel]);
        }
    }

    private function parseAspectRatio(string $raw): ?float
    {
        if (preg_match('/^(\d+(?:\.\d+)?)\s*[:\/]\s*(\d+(?:\.\d+)?)$/', trim($raw), $m) === 1) {
            $w = (float) $m[1];
            $h = (float) $m[2];

            return ($w > 0.0 && $h > 0.0) ? ($w / $h) : null;
        }

        return null;
    }
}
