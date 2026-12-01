<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Util;

use LiveUX\FileManagerBundle\Exception\UploadValidationException;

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

    /**
     * Acquires an exclusive lock on the directory's reservation shard, prunes expired entries,
     * invokes `$callback(array &$reserved, int $now): mixed` with that directory's active keys,
     * and persists mutations atomically before unlocking.
     *
     * @template T
     *
     * @param callable(array<string, int> &$reserved, int $now): T $callback
     *
     * @return T
     */
    public static function withLockedReservations(string $canonicalDirKey, callable $callback): mixed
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
            $prefix = $canonicalDirKey . self::KEY_SEPARATOR;
            $dirReserved = self::extractDirectoryEntries($all, $prefix);
            $before = $dirReserved;
            $result = $callback($dirReserved, $now);
            if ($dirReserved !== $before) {
                $merged = self::replaceDirectoryEntries($all, $prefix, $dirReserved);
                self::writeToHandle($fp, $merged, self::MAX_ENTRIES_PER_SHARD);
            }

            return $result;
        } finally {
            @flock($fp, LOCK_UN);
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
            $compositeKey = $canonicalDirKey . self::KEY_SEPARATOR . mb_strtolower($relativePath, 'UTF-8');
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
     * Read-only snapshot of active reservations in `$canonicalDirKey` (used inside callers already
     * holding an outer lock or probing candidates).
     *
     * @return array<string, int>
     */
    public static function snapshot(string $canonicalDirKey): array
    {
        $file = self::resolveReservationFile($canonicalDirKey, false);
        if ($file === null || !is_file($file)) {
            return [];
        }

        $fp = @fopen($file, 'rb');
        if (!is_resource($fp)) {
            return [];
        }

        $locked = @flock($fp, LOCK_SH);
        try {
            if (!$locked) {
                return [];
            }

            return self::extractDirectoryEntries(self::readFromHandle($fp, time()), $canonicalDirKey . self::KEY_SEPARATOR);
        } finally {
            if ($locked) {
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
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
     * @return array<string, int>
     */
    private static function extractDirectoryEntries(array $all, string $prefix): array
    {
        $prefixLen = strlen($prefix);
        $dirEntries = [];
        foreach ($all as $compositeKey => $exp) {
            if (str_starts_with($compositeKey, $prefix)) {
                $dirEntries[substr($compositeKey, $prefixLen)] = $exp;
            }
        }

        return $dirEntries;
    }

    /**
     * @param array<string, int> $all
     * @param array<string, int> $dirEntries
     *
     * @return array<string, int>
     */
    private static function replaceDirectoryEntries(array $all, string $prefix, array $dirEntries): array
    {
        foreach (array_keys($all) as $compositeKey) {
            if (str_starts_with($compositeKey, $prefix)) {
                unset($all[$compositeKey]);
            }
        }
        foreach ($dirEntries as $relKey => $exp) {
            $all[$prefix . $relKey] = $exp;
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
     */
    public static function writeToHandle($fp, array $reserved, int $maxEntries = self::MAX_ENTRIES_PER_SHARD): void
    {
        if (count($reserved) > $maxEntries) {
            asort($reserved);
            $reserved = array_slice($reserved, -$maxEntries, null, true);
        }

        $encoded = $reserved === [] ? '{}' : json_encode($reserved);
        if (!is_string($encoded)) {
            return;
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $encoded);
        fflush($fp);
    }
}
