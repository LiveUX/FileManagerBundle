<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Util;

use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use RuntimeException;

/**
 * Shared per-directory in-flight cloud path reservation store coordinating concurrent
 * server-side uploads (`UploadManager`) and direct-to-S3 presigned uploads (`PresignedUploadService`).
 *
 * Uses `flock(LOCK_EX)` on a persistent per-directory lock/state file without unlinking under lock,
 * preventing POSIX inode split-brain races across concurrent PHP-FPM / FrankenPHP workers.
 */
final class CloudPathReservationStore
{
    private const int MAX_ENTRIES_PER_SHARD = 2000;
    private const string KEY_SEPARATOR = "\0";
    private const string DIR_LEASE_SEPARATOR = "\0\0";

    /**
     * Acquires an exclusive lock on the directory's reservation shard, prunes expired entries,
     * invokes `$callback(array &$reserved, int $now, array $dirLeases): mixed` with that directory's active keys,
     * and persists file-reservation mutations atomically before unlocking while preserving co-held directory leases.
     *
     * @template T
     *
     * @param callable(array<string, int> &$reserved, int $now, array<string, int> $dirLeases): T $callback
     *
     * @return T
     */
    public static function withLockedReservations(string $canonicalDirKey, callable $callback): mixed
    {
        return self::withLockedTypedReservations(
            $canonicalDirKey,
            static fn (array &$reserved, int $now, array $dirLeases): mixed => $callback($reserved, $now, $dirLeases),
        );
    }

    /**
     * Acquires an exclusive lock on the directory's reservation shard, prunes expired entries,
     * invokes `$callback(array &$reserved, int $now, array $dirLeases, callable $acquireDirLease): mixed`
     * with that directory's active keys, and persists both file-reservation mutations and any
     * newly staged directory leases atomically before unlocking while preserving co-held leases.
     *
     * @template T
     *
     * @param callable(array<string, int> &$reserved, int $now, array<string, int> $dirLeases, (callable(string, int=): string)): T $callback
     *
     * @return T
     */
    public static function withLockedTypedReservations(string $canonicalDirKey, callable $callback): mixed
    {
        $file = self::resolveReservationFile($canonicalDirKey, true);
        if ($file === null) {
            throw new UploadValidationException('Unable to allocate cloud upload reservation directory.', 'errors.upload_failed');
        }

        $fp = @fopen($file, 'c+');
        if (!is_resource($fp)) {
            throw new UploadValidationException('Unable to open cloud upload reservation store.', 'errors.upload_failed');
        }

        $locked = @flock($fp, LOCK_EX);
        if (!$locked) {
            fclose($fp);

            throw new UploadValidationException('Unable to lock cloud upload reservation store.', 'errors.upload_failed');
        }

        try {
            $now = time();
            $all = self::readFromHandle($fp, $now);
            $split = self::extractDirectoryEntriesSplit($all, $canonicalDirKey);
            $before = self::mergeReservationMaps($split['files'], $split['dirs']);
            $dirReserved = $before;
            /** @var array<string, int> $stagedDirLeases */
            $stagedDirLeases = [];
            $acquireDirLease = static function (string $targetPath, int $ttlSeconds = 600) use (
                $canonicalDirKey,
                $now,
                &$stagedDirLeases,
            ): string {
                $leaseId = bin2hex(random_bytes(8));
                $normKey = self::normalizeEntryKey($targetPath);
                $exp = $now + max(10, $ttlSeconds);
                $compositeKey = $canonicalDirKey . self::DIR_LEASE_SEPARATOR . $normKey . self::KEY_SEPARATOR . $leaseId;
                $stagedDirLeases[$compositeKey] = $exp;

                return $leaseId;
            };

            $result = $callback($dirReserved, $now, $split['dirs'], $acquireDirLease);
            if ($dirReserved !== $before || $stagedDirLeases !== []) {
                $nextFiles = $split['files'];
                $seenNormKeys = [];
                $protectedKeys = [];
                $filePrefix = $canonicalDirKey . self::KEY_SEPARATOR;
                foreach ($dirReserved as $relKey => $exp) {
                    $normKey = self::normalizeEntryKey((string) $relKey);
                    $seenNormKeys[$normKey] = true;
                    if (!array_key_exists($normKey, $before) || $before[$normKey] !== $exp) {
                        $nextFiles[$normKey] = $exp;
                        $protectedKeys[] = $filePrefix . $normKey;
                    }
                }
                foreach (array_keys($before) as $oldKey) {
                    $oldKeyStr = (string) $oldKey;
                    if (!isset($seenNormKeys[$oldKeyStr])) {
                        unset($nextFiles[$oldKeyStr]);
                    }
                }
                $merged = self::replaceDirectoryFileEntries($all, $canonicalDirKey, $nextFiles);
                foreach ($stagedDirLeases as $compositeKey => $exp) {
                    $merged[$compositeKey] = $exp;
                    $protectedKeys[] = $compositeKey;
                }
                self::writeToHandle($fp, $merged, self::MAX_ENTRIES_PER_SHARD, $protectedKeys);
            }

            return $result;
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Acquires a co-holdable per-lease directory reservation after optional atomic shard validation.
     * Returns null when `$guard` returns `false` (used by idempotent `ifNotExists` folder creation).
     *
     * @param (callable(array<string, int> $fileReserved, array<string, int> $dirReserved, int $now): bool)|null $guard
     */
    public static function acquireDirectoryLease(
        string $canonicalDirKey,
        string $targetPath,
        int $ttlSeconds = 600,
        ?callable $guard = null,
    ): ?string {
        $file = self::resolveReservationFile($canonicalDirKey, true);
        if ($file === null) {
            throw new UploadValidationException('Unable to allocate cloud upload reservation directory.', 'errors.upload_failed');
        }

        $fp = @fopen($file, 'c+');
        if (!is_resource($fp)) {
            throw new UploadValidationException('Unable to open cloud upload reservation store.', 'errors.upload_failed');
        }

        $locked = @flock($fp, LOCK_EX);
        if (!$locked) {
            fclose($fp);

            throw new UploadValidationException('Unable to lock cloud upload reservation store.', 'errors.upload_failed');
        }

        try {
            $now = time();
            $all = self::readFromHandle($fp, $now);
            $split = self::extractDirectoryEntriesSplit($all, $canonicalDirKey);
            if ($guard !== null && !$guard($split['files'], $split['dirs'], $now)) {
                return null;
            }
            $leaseId = bin2hex(random_bytes(8));
            $normKey = self::normalizeEntryKey($targetPath);
            $compositeKey = $canonicalDirKey . self::DIR_LEASE_SEPARATOR . $normKey . self::KEY_SEPARATOR . $leaseId;
            $all[$compositeKey] = $now + max(10, $ttlSeconds);
            self::writeToHandle($fp, $all, self::MAX_ENTRIES_PER_SHARD, [$compositeKey]);

            return $leaseId;
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public static function releaseDirectoryLease(string $canonicalDirKey, string $targetPath, string $leaseId): void
    {
        if ($leaseId === '') {
            return;
        }

        $file = self::resolveReservationFile($canonicalDirKey, false);
        if ($file === null || !is_file($file)) {
            return;
        }

        $fp = @fopen($file, 'c+');
        if (!is_resource($fp)) {
            return;
        }

        $locked = @flock($fp, LOCK_EX);
        try {
            if (!$locked) {
                return;
            }
            $all = self::readFromHandle($fp, time());
            $compositeKey = $canonicalDirKey . self::DIR_LEASE_SEPARATOR . self::normalizeEntryKey($targetPath) . self::KEY_SEPARATOR . $leaseId;
            if (isset($all[$compositeKey])) {
                unset($all[$compositeKey]);
                self::writeToHandle($fp, $all, self::MAX_ENTRIES_PER_SHARD);
            }
        } finally {
            if ($locked) {
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
    }

    /**
     * Best-effort removal of a single reserved relative path once upload completes or aborts.
     */
    public static function release(string $canonicalDirKey, string $relativePath): void
    {
        $file = self::resolveReservationFile($canonicalDirKey, false);
        if ($file === null || !is_file($file)) {
            return;
        }

        $fp = @fopen($file, 'c+');
        if (!is_resource($fp)) {
            return;
        }

        $locked = @flock($fp, LOCK_EX);
        try {
            if (!$locked) {
                return;
            }
            $all = self::readFromHandle($fp, time());
            $dirPrefix = $canonicalDirKey . self::DIR_LEASE_SEPARATOR;
            $changed = false;
            foreach ([
                $canonicalDirKey . self::KEY_SEPARATOR . self::normalizeEntryKey($relativePath),
                $canonicalDirKey . self::KEY_SEPARATOR . PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($relativePath)),
            ] as $compositeKey) {
                if (isset($all[$compositeKey]) && !str_starts_with($compositeKey, $dirPrefix)) {
                    unset($all[$compositeKey]);
                    $changed = true;
                }
            }
            if ($changed) {
                self::writeToHandle($fp, $all, self::MAX_ENTRIES_PER_SHARD);
            }
        } finally {
            if ($locked) {
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
    }

    /**
     * Best-effort atomic batch removal of file reservations and directory leases in `$canonicalDirKey`,
     * collapsing N per-entry lock/read/write disk cycles into a single shard flock operation.
     *
     * @param list<string>                               $relativePaths
     * @param list<array{path: string, leaseId: string}> $dirLeases
     */
    public static function releaseBatch(string $canonicalDirKey, array $relativePaths = [], array $dirLeases = []): void
    {
        if ($relativePaths === [] && $dirLeases === []) {
            return;
        }

        $file = self::resolveReservationFile($canonicalDirKey, false);
        if ($file === null || !is_file($file)) {
            return;
        }

        $fp = @fopen($file, 'c+');
        if (!is_resource($fp)) {
            return;
        }

        $locked = @flock($fp, LOCK_EX);
        try {
            if (!$locked) {
                return;
            }
            $all = self::readFromHandle($fp, time());
            $dirPrefix = $canonicalDirKey . self::DIR_LEASE_SEPARATOR;
            $changed = false;

            foreach ($relativePaths as $relativePath) {
                foreach ([
                    $canonicalDirKey . self::KEY_SEPARATOR . self::normalizeEntryKey($relativePath),
                    $canonicalDirKey . self::KEY_SEPARATOR . PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($relativePath)),
                ] as $compositeKey) {
                    if (isset($all[$compositeKey]) && !str_starts_with($compositeKey, $dirPrefix)) {
                        unset($all[$compositeKey]);
                        $changed = true;
                    }
                }
            }

            foreach ($dirLeases as $lease) {
                if ($lease['leaseId'] === '') {
                    continue;
                }
                $compositeKey = $dirPrefix . self::normalizeEntryKey($lease['path']) . self::KEY_SEPARATOR . $lease['leaseId'];
                if (isset($all[$compositeKey])) {
                    unset($all[$compositeKey]);
                    $changed = true;
                }
            }

            if ($changed) {
                self::writeToHandle($fp, $all, self::MAX_ENTRIES_PER_SHARD);
            }
        } finally {
            if ($locked) {
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
    }

    /**
     * Read-only snapshot of active reservations (file + directory leases) in `$canonicalDirKey`.
     *
     * @return array<string, int>
     */
    public static function snapshot(string $canonicalDirKey): array
    {
        $split = self::snapshotSplit($canonicalDirKey);

        return self::mergeReservationMaps($split['files'], $split['dirs']);
    }

    /**
     * @return array{files: array<string, int>, dirs: array<string, int>}
     */
    public static function snapshotSplit(string $canonicalDirKey): array
    {
        $file = self::resolveReservationFile($canonicalDirKey, false);
        if ($file === null || !is_file($file)) {
            return ['files' => [], 'dirs' => []];
        }

        $fp = @fopen($file, 'rb');
        if (!is_resource($fp)) {
            return ['files' => [], 'dirs' => []];
        }

        $locked = @flock($fp, LOCK_SH);
        try {
            if (!$locked) {
                return ['files' => [], 'dirs' => []];
            }

            return self::extractDirectoryEntriesSplit(self::readFromHandle($fp, time()), $canonicalDirKey);
        } finally {
            if ($locked) {
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
    }

    public static function normalizeEntryKey(string $path): string
    {
        return str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc(PathNormalizer::basenameUtf8($path))));
    }

    public static function isReserved(string $canonicalDirKey, string $targetPath): bool
    {
        $reserved = self::snapshot($canonicalDirKey);

        return isset($reserved[self::normalizeEntryKey($targetPath)]);
    }

    public static function isFileReserved(string $canonicalDirKey, string $targetPath): bool
    {
        $split = self::snapshotSplit($canonicalDirKey);

        return isset($split['files'][self::normalizeEntryKey($targetPath)]);
    }

    public static function isDirectoryReserved(string $canonicalDirKey, string $targetPath): bool
    {
        $split = self::snapshotSplit($canonicalDirKey);

        return isset($split['dirs'][self::normalizeEntryKey($targetPath)]);
    }

    private static function resolveReservationFile(string $canonicalDirKey, bool $createDir): ?string
    {
        $dir = PrivateTempDirectory::resolve('liveux_fm_locks', $createDir);
        if ($dir === null) {
            return null;
        }

        // Bounded 256-stripe shard pool prevents unbounded /tmp inode accumulation on dynamic cloud directories.
        $stripe = substr(hash('sha256', $canonicalDirKey), 0, 2);
        $file = $dir . DIRECTORY_SEPARATOR . 'res_' . $stripe . '.json';
        if (is_link($file)) {
            return null;
        }

        return $file;
    }

    /**
     * @param array<string, int> $all
     *
     * @return array{files: array<string, int>, dirs: array<string, int>}
     */
    private static function extractDirectoryEntriesSplit(array $all, string $canonicalDirKey): array
    {
        $filePrefix = $canonicalDirKey . self::KEY_SEPARATOR;
        $filePrefixLen = strlen($filePrefix);
        $dirPrefix = $canonicalDirKey . self::DIR_LEASE_SEPARATOR;
        $dirPrefixLen = strlen($dirPrefix);
        $files = [];
        $dirs = [];
        foreach ($all as $compositeKey => $exp) {
            if (str_starts_with($compositeKey, $dirPrefix)) {
                $rest = substr($compositeKey, $dirPrefixLen);
                $sepPos = strrpos($rest, self::KEY_SEPARATOR);
                $rawEntry = $sepPos !== false ? substr($rest, 0, $sepPos) : $rest;
                $normKey = self::normalizeEntryKey($rawEntry);
                $dirs[$normKey] = max($dirs[$normKey] ?? 0, $exp);
                continue;
            }
            if (str_starts_with($compositeKey, $filePrefix)) {
                $normKey = self::normalizeEntryKey(substr($compositeKey, $filePrefixLen));
                $files[$normKey] = max($files[$normKey] ?? 0, $exp);
            }
        }

        return ['files' => $files, 'dirs' => $dirs];
    }

    /**
     * @param array<string, int> $files
     * @param array<string, int> $dirs
     *
     * @return array<string, int>
     */
    private static function mergeReservationMaps(array $files, array $dirs): array
    {
        $merged = $files;
        foreach ($dirs as $normKey => $exp) {
            $merged[$normKey] = max($merged[$normKey] ?? 0, $exp);
        }

        return $merged;
    }

    /**
     * @param array<string, int> $all
     * @param array<string, int> $fileEntries
     *
     * @return array<string, int>
     */
    private static function replaceDirectoryFileEntries(array $all, string $canonicalDirKey, array $fileEntries): array
    {
        $filePrefix = $canonicalDirKey . self::KEY_SEPARATOR;
        $dirPrefix = $canonicalDirKey . self::DIR_LEASE_SEPARATOR;
        foreach (array_keys($all) as $compositeKey) {
            if (str_starts_with($compositeKey, $filePrefix) && !str_starts_with($compositeKey, $dirPrefix)) {
                unset($all[$compositeKey]);
            }
        }
        foreach ($fileEntries as $relKey => $exp) {
            $normKey = self::normalizeEntryKey((string) $relKey);
            $all[$filePrefix . $normKey] = max($all[$filePrefix . $normKey] ?? 0, $exp);
        }

        return $all;
    }

    /**
     * @param resource $fp
     *
     * @return array<string, int>
     */
    public static function readFromHandle($fp, int $now): array
    {
        rewind($fp);
        $raw = stream_get_contents($fp);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $active = [];
        foreach ($decoded as $pathKey => $exp) {
            if (is_string($pathKey) && is_int($exp) && $exp > $now) {
                $active[$pathKey] = $exp;
            }
        }

        return $active;
    }

    /**
     * @param resource           $fp
     * @param array<string, int> $reserved
     * @param list<string>       $protectedKeys
     */
    public static function writeToHandle($fp, array $reserved, int $maxEntries = self::MAX_ENTRIES_PER_SHARD, array $protectedKeys = []): void
    {
        if (count($reserved) > $maxEntries) {
            $reserved = self::pruneEntriesToLimit($reserved, $maxEntries, $protectedKeys);
        }

        $encoded = $reserved === [] ? '{}' : json_encode($reserved);
        if (!is_string($encoded)) {
            throw new RuntimeException('Unable to encode cloud path reservation shard.');
        }

        rewind($fp);
        $previousRaw = stream_get_contents($fp);
        $restore = static function () use ($fp, $previousRaw): void {
            if (!is_string($previousRaw)) {
                return;
            }
            rewind($fp);
            $prevLen = strlen($previousRaw);
            $prevOff = 0;
            while ($prevOff < $prevLen) {
                $prevWritten = @fwrite($fp, substr($previousRaw, $prevOff));
                if ($prevWritten === false || $prevWritten === 0) {
                    break;
                }
                $prevOff += $prevWritten;
            }
            @ftruncate($fp, $prevOff);
            @fflush($fp);
        };

        $totalLength = strlen($encoded);
        $offset = 0;
        rewind($fp);
        while ($offset < $totalLength) {
            $written = @fwrite($fp, substr($encoded, $offset));
            if ($written === false || $written === 0) {
                $restore();
                throw new RuntimeException('Unable to persist cloud path reservation shard.');
            }
            $offset += $written;
        }
        if (@ftruncate($fp, $totalLength) === false || @fflush($fp) === false) {
            $restore();
            throw new RuntimeException('Unable to flush cloud path reservation shard.');
        }
    }

    /**
     * Preserves newly acquired/protected keys first, then active directory leases, before
     * evicting oldest-expiring file reservations when a shard exceeds `$maxEntries`.
     *
     * @param array<string, int> $reserved
     * @param list<string>       $protectedKeys
     *
     * @return array<string, int>
     */
    private static function pruneEntriesToLimit(array $reserved, int $maxEntries, array $protectedKeys): array
    {
        if ($maxEntries <= 0) {
            return [];
        }

        $protected = [];
        foreach ($protectedKeys as $protectedKey) {
            if (isset($reserved[$protectedKey])) {
                $protected[$protectedKey] = $reserved[$protectedKey];
                unset($reserved[$protectedKey]);
            }
        }
        if (count($protected) >= $maxEntries) {
            asort($protected);

            return array_slice($protected, -$maxEntries, null, true);
        }

        $dirLeases = [];
        $fileEntries = [];
        foreach ($reserved as $compositeKey => $exp) {
            if (str_contains($compositeKey, self::DIR_LEASE_SEPARATOR)) {
                $dirLeases[$compositeKey] = $exp;
            } else {
                $fileEntries[$compositeKey] = $exp;
            }
        }

        $remainingSlots = $maxEntries - count($protected);
        if (count($dirLeases) >= $remainingSlots) {
            asort($dirLeases);

            return $protected + array_slice($dirLeases, -$remainingSlots, null, true);
        }

        $fileSlots = $remainingSlots - count($dirLeases);
        if (count($fileEntries) > $fileSlots) {
            asort($fileEntries);
            $fileEntries = array_slice($fileEntries, -$fileSlots, null, true);
        }

        return $protected + $dirLeases + $fileEntries;
    }
}
