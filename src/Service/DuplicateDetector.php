<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\ManagedLocalScanner;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * SHA-256 content-based duplicate file detector with cached volume hash index.
 * Uses streaming hash_update_stream() so large files never bloat PHP memory.
 */
final class DuplicateDetector implements ResetInterface
{
    private const int MAX_HASHABLE_FILE_BYTES = 104_857_600; // 100 MB per-file stream cap
    private const int S3_PREFIX_PROBE_BYTES = 4096;

    /** @var array<string, true> */
    private array $sizeIndexAdjustedCanonicals = [];

    public function __construct(
        private readonly VolumeRegistry $volumeRegistry,
        private readonly PathNormalizer $pathNormalizer,
        private readonly DirectoryCacheManager $cacheManager,
        private readonly FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private readonly ?FlysystemStorageFactory $storageFactory = null,
    ) {
    }

    public function reset(): void
    {
        $this->sizeIndexAdjustedCanonicals = [];
    }

    public function consumeSizeIndexAdjustedFlag(string $canonicalPath): bool
    {
        if (!isset($this->sizeIndexAdjustedCanonicals[$canonicalPath])) {
            return false;
        }
        unset($this->sizeIndexAdjustedCanonicals[$canonicalPath]);

        return true;
    }

    /**
     * Incrementally adds a newly uploaded file into the warm `__sha256__` byte-size index
     * so multi-file uploads do not wipe and re-scan the entire volume on every single file.
     */
    public function recordUploadedFile(
        ProfileConfig $profile,
        string $volumeName,
        string $relPath,
        int $size,
        ?string $canonicalPath = null,
    ): void {
        if ($size <= 0 || $size > self::MAX_HASHABLE_FILE_BYTES || $relPath === '') {
            return;
        }

        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $indexKey = $this->pathNormalizer->buildCanonicalKey($volume, '__sha256__', $profile->basePath);
        $volumeScope = $this->cacheManager->resolveVolumeScopeForRoot($this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath));
        $updated = $this->withIndexLock($indexKey, fn (): bool => $this->cacheManager->updateCachedValue(
            $profile,
            $indexKey,
            static function (mixed $cached) use ($relPath, $size): ?array {
                if (!is_array($cached)) {
                    return null;
                }
                $sizes = is_array($cached['sizes'] ?? null) ? $cached['sizes'] : null;
                if ($sizes === null) {
                    return null;
                }
                // Maintain a reverse path -> size map so overwrite updates touch only the previous bucket in O(1)
                // instead of scanning every size bucket across the entire volume on every upload.
                if (is_array($cached['pathToSize'] ?? null)) {
                    $pathToSize = $cached['pathToSize'];
                } else {
                    $pathToSize = [];
                    foreach ($sizes as $bucketSize => $paths) {
                        if (!is_array($paths)) {
                            continue;
                        }
                        foreach ($paths as $p) {
                            if (is_string($p)) {
                                $pathToSize[$p] = (int) $bucketSize;
                            }
                        }
                    }
                }

                $prevSize = $pathToSize[$relPath] ?? null;
                if (is_int($prevSize) && isset($sizes[$prevSize]) && is_array($sizes[$prevSize])) {
                    $filtered = array_values(array_filter($sizes[$prevSize], static fn (mixed $p): bool => $p !== $relPath));
                    if ($filtered === []) {
                        unset($sizes[$prevSize]);
                    } else {
                        $sizes[$prevSize] = $filtered;
                    }
                }
                $sizes[$size][] = $relPath;
                $pathToSize[$relPath] = $size;
                $cached['sizes'] = $sizes;
                $cached['pathToSize'] = $pathToSize;

                return $cached;
            },
            $volume->cacheTtl,
            $volumeScope,
        ));

        if ($updated && $canonicalPath !== null && $canonicalPath !== '') {
            $this->sizeIndexAdjustedCanonicals[$canonicalPath] = true;
        }
    }

    /**
     * Serializes incremental `__sha256__` size-index read-modify-write updates across concurrent
     * upload workers using a bounded 64-stripe lock pool so parallel uploads never drop entries.
     *
     * @param callable(): bool $callback
     */
    private function withIndexLock(string $indexKey, callable $callback): bool
    {
        $lockDir = PrivateTempDirectory::resolve('liveux_fm_locks', true);
        if ($lockDir === null) {
            return $callback();
        }

        $stripe = sprintf('%02x', ord(hash('sha256', $indexKey, true)[0]) & 0x3F);
        $lockFile = $lockDir . DIRECTORY_SEPARATOR . 'dup_' . $stripe . '.lock';
        $fp = !is_link($lockFile) ? @fopen($lockFile, 'c') : false;
        if (!is_resource($fp)) {
            return $callback();
        }

        try {
            if (!@flock($fp, LOCK_EX)) {
                return false;
            }

            return $callback();
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public function isEnabled(ProfileConfig $profile): bool
    {
        return ($profile->duplicateDetection['enabled'] ?? false) === true;
    }

    public function getPolicy(ProfileConfig $profile): string
    {
        $policy = (string) ($profile->duplicateDetection['policy'] ?? 'warn');

        return in_array($policy, ['warn', 'reject', 'reuse'], true) ? $policy : 'warn';
    }

    public function computeFileHash(string $localFilePath): ?string
    {
        if (!is_file($localFilePath) || !is_readable($localFilePath)) {
            return null;
        }

        $hash = @hash_file('sha256', $localFilePath);

        return is_string($hash) ? $hash : null;
    }

    /**
     * Checks whether a file with identical SHA-256 content already exists in the volume.
     *
     * @param (callable(string): bool)|null $visibilityFilter
     */
    public function findDuplicate(
        ProfileConfig $profile,
        string $volumeName,
        string $localTempPath,
        ?callable $visibilityFilter = null,
    ): ?string {
        if (!is_file($localTempPath) || !is_readable($localTempPath)) {
            return null;
        }

        clearstatcache(true, $localTempPath);
        $targetSize = (int) @filesize($localTempPath);
        if ($targetSize <= 0 || $targetSize > self::MAX_HASHABLE_FILE_BYTES) {
            return null;
        }

        $sizeIndex = $this->getVolumeSizeIndex($profile, $volumeName);
        $sameSizePaths = $sizeIndex[$targetSize] ?? [];
        if ($sameSizePaths === []) {
            return null;
        }

        $hash = $this->computeFileHash($localTempPath);
        if ($hash === null) {
            return null;
        }

        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $pathHashMemo = [];
        $localPrefix = $this->readLocalPrefixForS3Probe($volume, $localTempPath, $targetSize);

        return $this->matchCandidateHash($volume, $filesystem, $sameSizePaths, $hash, $pathHashMemo, $visibilityFilter, $localPrefix);
    }

    private const int MAX_CANDIDATES_PER_UPLOAD = 25;

    /**
     * @param list<string>                  $sameSizePaths
     * @param array<string, string>         $pathHashMemo
     * @param (callable(string): bool)|null $visibilityFilter
     */
    private function matchCandidateHash(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        array $sameSizePaths,
        string $targetHash,
        array &$pathHashMemo,
        ?callable $visibilityFilter = null,
        ?string $localPrefix = null,
    ): ?string {
        $toProbe = [];
        foreach ($sameSizePaths as $candidatePath) {
            try {
                $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($candidatePath));
            } catch (Throwable) {
                continue;
            }
            if ($visibilityFilter !== null && !$visibilityFilter($candidatePath)) {
                continue;
            }
            $candHash = $pathHashMemo[$candidatePath] ?? null;
            if ($candHash !== null) {
                if ($candHash === $targetHash) {
                    return $candidatePath;
                }
                continue;
            }
            if (count($toProbe) < self::MAX_CANDIDATES_PER_UPLOAD) {
                $toProbe[] = $candidatePath;
            }
        }

        if ($toProbe === []) {
            return null;
        }

        $prefetchedRanges = (
            $localPrefix !== null
            && count($toProbe) >= 2
            && $this->storageFactory !== null
            && $this->storageFactory->canRunS3CommandPool($volume, $filesystem)
        ) ? $this->storageFactory->batchReadS3ObjectRanges($volume, $toProbe, strlen($localPrefix), $filesystem, 6) : [];

        foreach ($toProbe as $candidatePath) {
            if ($localPrefix !== null) {
                if (isset($prefetchedRanges[$candidatePath])) {
                    $range = $prefetchedRanges[$candidatePath];
                    if (!$range['exists'] || $range['content'] !== $localPrefix) {
                        continue;
                    }
                } elseif ($this->s3PrefixMismatches($volume, $filesystem, $candidatePath, $localPrefix)) {
                    continue;
                }
            }
            $candHash = $this->hashManagedLocalOrStreamFile($volume, $filesystem, $candidatePath);
            if ($candHash !== null) {
                $pathHashMemo[$candidatePath] = $candHash;
                if ($candHash === $targetHash) {
                    return $candidatePath;
                }
            }
        }

        return null;
    }

    private function readLocalPrefixForS3Probe(VolumeConfig $volume, string $localTempPath, int $targetSize): ?string
    {
        if (strtolower($volume->driver) !== 'awss3' || $this->storageFactory === null || $targetSize <= self::S3_PREFIX_PROBE_BYTES) {
            return null;
        }

        $prefix = @file_get_contents($localTempPath, false, null, 0, self::S3_PREFIX_PROBE_BYTES);

        return is_string($prefix) && $prefix !== '' ? $prefix : null;
    }

    private function s3PrefixMismatches(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $candidatePath,
        string $localPrefix,
    ): bool {
        if ($this->storageFactory === null || strtolower($volume->driver) !== 'awss3') {
            return false;
        }

        try {
            $range = $this->storageFactory->readS3ObjectRange($volume, $candidatePath, strlen($localPrefix), $filesystem);
        } catch (Throwable) {
            return false;
        }

        if ($range === null) {
            return false;
        }

        if (!$range['exists']) {
            return true;
        }

        return $range['content'] !== $localPrefix;
    }

    /**
     * @param array<int, list<string>>      $sizeIndex
     * @param array<string, string>         $pathHashMemo
     * @param (callable(string): bool)|null $visibilityFilter
     */
    public function findDuplicateInSizeIndex(
        ProfileConfig $profile,
        string $volumeName,
        string $localTempPath,
        array $sizeIndex,
        array &$pathHashMemo = [],
        ?callable $visibilityFilter = null,
        ?string $precomputedHash = null,
    ): ?string {
        if (!is_file($localTempPath) || !is_readable($localTempPath)) {
            return null;
        }

        clearstatcache(true, $localTempPath);
        $targetSize = (int) @filesize($localTempPath);
        if ($targetSize <= 0 || $targetSize > self::MAX_HASHABLE_FILE_BYTES) {
            return null;
        }

        $sameSizePaths = $sizeIndex[$targetSize] ?? [];
        if ($sameSizePaths === []) {
            return null;
        }

        $hash = $precomputedHash ?? $this->computeFileHash($localTempPath);
        if ($hash === null) {
            return null;
        }

        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $localPrefix = $this->readLocalPrefixForS3Probe($volume, $localTempPath, $targetSize);

        return $this->matchCandidateHash($volume, $filesystem, $sameSizePaths, $hash, $pathHashMemo, $visibilityFilter, $localPrefix);
    }

    /**
     * @return array<int, list<string>>
     */
    public function snapshotSizeIndex(ProfileConfig $profile, string $volumeName): array
    {
        return $this->getVolumeSizeIndex($profile, $volumeName);
    }

    /**
     * @return array<string, list<array{path: string, size: int}>>
     */
    public function findAllDuplicates(ProfileConfig $profile, string $volumeName, int $minSizeBytes = 0): array
    {
        $index = $this->getVolumeHashIndex($profile, $volumeName);
        $duplicates = [];

        foreach ($index as $hash => $entries) {
            if (count($entries) < 2) {
                continue;
            }
            if ($minSizeBytes > 0 && $entries[0]['size'] < $minSizeBytes) {
                continue;
            }
            $duplicates[$hash] = $entries;
        }

        return $duplicates;
    }

    /**
     * @return array<int, list<string>>
     */
    private function getVolumeSizeIndex(ProfileConfig $profile, string $volumeName): array
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $maxScanFiles = max(100, (int) ($profile->duplicateDetection['max_scan_files'] ?? 5000));
        $canonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, '__sha256__', $profile->basePath);
        $volumeScope = $this->cacheManager->resolveVolumeScopeForRoot($this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath));

        $cached = $this->cacheManager->remember(
            $profile,
            $canonicalKey,
            fn (): array => ['sizes' => $this->scanVolumeBySize($profile, $volume->name), 'maxScanFiles' => $maxScanFiles],
            $volume->cacheTtl,
            $volumeScope,
        );
        if (!is_array($cached['data']['sizes'] ?? null) || ($cached['data']['maxScanFiles'] ?? null) !== $maxScanFiles) {
            $writeToken = $this->cacheManager->captureWriteToken($profile, $volumeScope, $volume->cacheTtl);
            $fresh = ['sizes' => $this->scanVolumeBySize($profile, $volume->name), 'maxScanFiles' => $maxScanFiles];
            $this->cacheManager->put($profile, $canonicalKey, $fresh, $volume->cacheTtl, $volumeScope, null, $writeToken);

            return $fresh['sizes'];
        }

        return $cached['data']['sizes'];
    }

    /**
     * @return array<string, list<array{path: string, size: int}>>
     */
    private function getVolumeHashIndex(ProfileConfig $profile, string $volumeName): array
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $maxScanFiles = max(100, (int) ($profile->duplicateDetection['max_scan_files'] ?? 5000));
        $canonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, '__sha256_hashes__', $profile->basePath);
        $volumeScope = $this->cacheManager->resolveVolumeScopeForRoot($this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath));

        $cached = $this->cacheManager->remember(
            $profile,
            $canonicalKey,
            fn (): array => ['index' => $this->buildVolumeHashIndex($profile, $volume->name), 'maxScanFiles' => $maxScanFiles],
            $volume->cacheTtl,
            $volumeScope,
        );
        if (!is_array($cached['data']['index'] ?? null) || ($cached['data']['maxScanFiles'] ?? null) !== $maxScanFiles) {
            $writeToken = $this->cacheManager->captureWriteToken($profile, $volumeScope, $volume->cacheTtl);
            $fresh = ['index' => $this->buildVolumeHashIndex($profile, $volume->name), 'maxScanFiles' => $maxScanFiles];
            $this->cacheManager->put($profile, $canonicalKey, $fresh, $volume->cacheTtl, $volumeScope, null, $writeToken);

            return $fresh['index'];
        }

        return $cached['data']['index'];
    }

    /**
     * Lightweight O(N) metadata scan grouping file paths by exact byte size with zero file stream reads.
     *
     * @return array<int, list<string>>
     */
    private function scanVolumeBySize(ProfileConfig $profile, string $volumeName): array
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $maxFiles = max(100, (int) ($profile->duplicateDetection['max_scan_files'] ?? 5000));

        // On cloud volumes, reuse the warm `__cloud_deep_index__` populated by DirectoryLister
        // to build the exact byte-size map with 0 extra S3 ListObjectsV2 calls.
        if (!$volume->isLocalFilesystem()) {
            $cachedBySize = $this->tryBuildSizeIndexFromCloudDeepCache($profile, $volume, $maxFiles);
            if ($cachedBySize !== null) {
                return $cachedBySize;
            }
        }

        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $bySize = [];
        $scanned = 0;

        $handledLocal = ManagedLocalScanner::walk(
            $this->volumeRegistry,
            $this->pathNormalizer,
            $volume,
            $filesystem,
            '',
            fn (string $relPath, string $name): bool => $this->fileSecurityGuard->isChildSegmentIgnored($relPath, $name, $profile),
            function (string $relPath, string $name, bool $isDir, int $size) use (&$bySize, &$scanned, $maxFiles): bool {
                if ($isDir) {
                    return true;
                }
                try {
                    $this->fileSecurityGuard->assertSafeFilename($name);
                } catch (Throwable) {
                    return true;
                }
                ++$scanned;
                if ($scanned > $maxFiles) {
                    return false;
                }
                if ($size > 0 && $size <= self::MAX_HASHABLE_FILE_BYTES) {
                    $bySize[$size][] = $relPath;
                }

                return true;
            },
            200000,
        );

        if ($handledLocal) {
            return $bySize;
        }

        $iterations = 0;
        foreach ($filesystem->listContents('', true) as $attr) {
            ++$iterations;
            if ($iterations > 50000) {
                break;
            }

            if (!$attr instanceof FileAttributes) {
                continue;
            }

            try {
                $relPath = $this->pathNormalizer->normalizeFastCloudKey($attr->path());
            } catch (Throwable) {
                continue;
            }
            if ($relPath === '' || $this->shouldSkipPath($relPath, $profile)) {
                continue;
            }
            try {
                $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($relPath));
            } catch (Throwable) {
                continue;
            }

            ++$scanned;
            if ($scanned > $maxFiles) {
                break;
            }

            $size = (int) ($attr->fileSize() ?? 0);
            if ($size <= 0 || $size > self::MAX_HASHABLE_FILE_BYTES) {
                continue;
            }

            $bySize[$size][] = $relPath;
        }

        return $bySize;
    }

    /**
     * @return array<int, list<string>>|null
     */
    private function tryBuildSizeIndexFromCloudDeepCache(
        ProfileConfig $profile,
        VolumeConfig $volume,
        int $maxFiles,
    ): ?array {
        $deepKey = $this->pathNormalizer->buildCanonicalKey($volume, DirectoryLister::DEEP_INDEX_CACHE_KEY, $profile->basePath);
        $volumeScope = $this->cacheManager->resolveVolumeScopeForRoot(
            $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath),
        );
        try {
            $peeked = $this->cacheManager->peek($profile, $deepKey, $volumeScope, null, $volume->cacheTtl);
        } catch (Throwable) {
            return null;
        }

        if (!$peeked['hit'] || !is_array($peeked['data']) || ($peeked['data']['complete'] ?? false) !== true || !is_array($peeked['data']['entries'] ?? null)) {
            return null;
        }

        $bySize = [];
        $scanned = 0;
        foreach ($peeked['data']['entries'] as $entry) {
            if (!is_array($entry) || ($entry['kind'] ?? '') !== 'file') {
                continue;
            }
            $rawPath = (string) ($entry['path'] ?? '');
            try {
                $relPath = $this->pathNormalizer->normalizeFastCloudKey($rawPath);
            } catch (Throwable) {
                continue;
            }
            if ($relPath === '' || $this->shouldSkipPath($relPath, $profile)) {
                continue;
            }
            try {
                $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($relPath));
            } catch (Throwable) {
                continue;
            }

            ++$scanned;
            if ($scanned > $maxFiles) {
                break;
            }

            $size = (int) ($entry['size'] ?? 0);
            if ($size <= 0 || $size > self::MAX_HASHABLE_FILE_BYTES) {
                continue;
            }

            $bySize[$size][] = $relPath;
        }

        return $bySize;
    }

    /**
     * @return array<string, list<array{path: string, size: int}>>
     */
    private function buildVolumeHashIndex(ProfileConfig $profile, string $volumeName): array
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volumeName);
        $bySize = $this->getVolumeSizeIndex($profile, $volumeName);
        $index = [];
        $maxBucketCandidates = 100;
        $maxTotalBytesHashed = 536_870_912; // 512 MiB cap per scan prevents cloud I/O storms
        $bytesHashed = 0;

        $isManagedLocal = $this->volumeRegistry->isManagedLocalFilesystem($volume, $filesystem);
        $canBatchCloud = !$isManagedLocal
            && $this->storageFactory !== null
            && $this->storageFactory->canRunS3CommandPool($volume, $filesystem);

        /** @var list<array{path: string, size: int}> $candidates */
        $candidates = [];
        foreach ($bySize as $size => $paths) {
            // Unique-sized files can never be duplicates of another file in the volume; skip reading/hashing them!
            if (count($paths) < 2) {
                continue;
            }

            $bucketCount = 0;
            $intSize = (int) $size;
            $bucketCandidates = [];
            foreach ($paths as $relPath) {
                if (++$bucketCount > $maxBucketCandidates || ($bytesHashed + $intSize) > $maxTotalBytesHashed) {
                    break;
                }
                $bytesHashed += $intSize;
                $bucketCandidates[] = ['path' => $relPath, 'size' => $intSize];
            }
            if (count($bucketCandidates) >= 2) {
                foreach ($bucketCandidates as $bc) {
                    $candidates[] = $bc;
                }
            } else {
                foreach ($bucketCandidates as $bc) {
                    $bytesHashed = max(0, $bytesHashed - $bc['size']);
                }
            }
            if ($bytesHashed >= $maxTotalBytesHashed) {
                break;
            }
        }

        if ($canBatchCloud && count($candidates) >= 2) {
            return $this->hashCloudCandidatesInChunks($volume, $filesystem, $candidates);
        }

        foreach ($candidates as $candidate) {
            $hash = $isManagedLocal
                ? $this->hashManagedLocalOrStreamFile($volume, $filesystem, $candidate['path'])
                : $this->hashFlysystemFile($filesystem, $candidate['path']);
            if ($hash === null) {
                continue;
            }
            $index[$hash][] = $candidate;
        }

        return $index;
    }

    /**
     * @param list<array{path: string, size: int}> $candidates
     *
     * @return array<string, list<array{path: string, size: int}>>
     */
    private function hashCloudCandidatesInChunks(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        array $candidates,
    ): array {
        $index = [];
        foreach (array_chunk($candidates, 12) as $chunk) {
            $targets = [];
            $tempMap = [];
            $sizeMap = [];
            foreach ($chunk as $cand) {
                $tmp = PrivateTempDirectory::createTempFile('liveux_fm_dup_');
                if ($tmp === false) {
                    continue;
                }
                $tempMap[$cand['path']] = $tmp;
                $sizeMap[$cand['path']] = $cand['size'];
                $targets[] = [
                    'path' => $cand['path'],
                    'tempFile' => $tmp,
                    'maxBytes' => self::MAX_HASHABLE_FILE_BYTES,
                ];
            }

            try {
                if (count($targets) >= 2 && $this->storageFactory !== null) {
                    $batch = $this->storageFactory->batchDownloadS3ObjectsToTemp($volume, $targets, $filesystem, 6);
                    foreach ($batch['files'] as $path => $_bytes) {
                        $pathStr = (string) $path;
                        $tmpFile = $tempMap[$pathStr] ?? null;
                        if ($tmpFile !== null && is_file($tmpFile)) {
                            $hash = @hash_file('sha256', $tmpFile);
                            if (is_string($hash)) {
                                $index[$hash][] = ['path' => $pathStr, 'size' => $sizeMap[$pathStr] ?? 0];
                            }
                        }
                    }
                    // Fallback for non-oversized entries not downloaded in batch
                    foreach ($chunk as $cand) {
                        $path = $cand['path'];
                        if (isset($batch['files'][$path]) || isset($batch['oversized'][$path])) {
                            continue;
                        }
                        $hash = $this->hashFlysystemFile($filesystem, $path);
                        if ($hash !== null) {
                            $index[$hash][] = $cand;
                        }
                    }
                } else {
                    foreach ($chunk as $cand) {
                        $hash = $this->hashFlysystemFile($filesystem, $cand['path']);
                        if ($hash !== null) {
                            $index[$hash][] = $cand;
                        }
                    }
                }
            } finally {
                foreach ($tempMap as $tmpFile) {
                    @unlink($tmpFile);
                }
            }
        }

        return $index;
    }

    private function hashManagedLocalOrStreamFile(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $relPath,
    ): ?string {
        $realPath = $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $relPath);
        if ($realPath !== null) {
            $size = @filesize($realPath);
            if (is_int($size)) {
                if ($size <= 0 || $size > self::MAX_HASHABLE_FILE_BYTES) {
                    return null;
                }
                $hash = @hash_file('sha256', $realPath);
                if (is_string($hash)) {
                    return $hash;
                }
            }
        }

        return $this->hashFlysystemFile($filesystem, $relPath);
    }

    private function hashFlysystemFile(FilesystemOperator $filesystem, string $relPath): ?string
    {
        try {
            $stream = $filesystem->readStream($relPath);
            if (!is_resource($stream)) {
                return null;
            }

            try {
                $ctx = hash_init('sha256');
                $totalRead = 0;
                while (!feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false) {
                        return null;
                    }
                    if ($chunk === '') {
                        if (feof($stream)) {
                            break;
                        }

                        return null;
                    }
                    $totalRead += strlen($chunk);
                    if ($totalRead > self::MAX_HASHABLE_FILE_BYTES) {
                        return null;
                    }
                    hash_update($ctx, $chunk);
                }

                return hash_final($ctx);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } catch (Throwable) {
            return null;
        }
    }

    private function shouldSkipPath(string $relPath, ProfileConfig $profile): bool
    {
        if ($relPath === '') {
            return true;
        }

        return $this->fileSecurityGuard->isPathIgnored($relPath, $profile);
    }
}
