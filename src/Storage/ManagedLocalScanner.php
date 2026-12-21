<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Storage;

use Generator;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;

/**
 * Shared pruned managed-local BFS directory walker.
 *
 * Uses `scandir(..., SCANDIR_SORT_NONE)` and a single `@lstat()` per non-pruned entry while
 * rejecting symlinks, NTFS directory junctions, FIFOs, sockets, and device nodes. Prunes
 * ignored/excluded directories BEFORE stat/descent so `.git`, `node_modules`, `_thumbs`, etc.
 * never consume I/O or trip hard iteration caps.
 */
final class ManagedLocalScanner
{
    /**
     * Walks a managed local directory recursively in breadth-first order.
     *
     * Returns `false` when the volume/directory cannot be safely resolved as a managed local
     * filesystem so callers can seamlessly fall back to Flysystem.
     *
     * @param callable(string, string): bool                         $shouldPrune Called as ($normalizedRelPath, $normalizedName); return true to skip and never descend
     * @param callable(string, string, bool, int, int, string): bool $onEntry     Called as ($normalizedRelPath, $normalizedName, $isDir, $size, $mtime, $absPath); return false to stop early
     */
    public static function walk(
        VolumeRegistry $volumeRegistry,
        PathNormalizer $pathNormalizer,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $baseDir,
        callable $shouldPrune,
        callable $onEntry,
        int $maxRawVisited = 200000,
        bool &$rawCapReached = false,
    ): bool {
        $baseDirReal = $volumeRegistry->resolveManagedLocalDirectory($volume, $filesystem, $baseDir);
        if ($baseDirReal === null) {
            return false;
        }

        $initialDepth = $baseDir === '' ? 0 : (substr_count($baseDir, '/') + 1);
        $queue = [['rel' => $baseDir, 'abs' => $baseDirReal, 'depth' => $initialDepth]];
        $qIdx = 0;
        $rawVisited = 0;

        while (isset($queue[$qIdx])) {
            $current = $queue[$qIdx];
            unset($queue[$qIdx]);
            ++$qIdx;

            if ($current['depth'] >= 32) {
                continue;
            }

            $rawNames = @scandir($current['abs'], SCANDIR_SORT_NONE);
            if (!is_array($rawNames)) {
                continue;
            }

            $absPrefix = rtrim($current['abs'], '/\\') . DIRECTORY_SEPARATOR;
            $relPrefix = $current['rel'] !== '' ? $current['rel'] . '/' : '';
            $childDepth = $current['depth'] + 1;

            foreach ($rawNames as $rawName) {
                if ($rawName === '.' || $rawName === '..') {
                    continue;
                }
                if (++$rawVisited > $maxRawVisited) {
                    $rawCapReached = true;

                    return true;
                }

                try {
                    if (str_starts_with($rawName, ' ') || str_ends_with($rawName, ' ')) {
                        continue;
                    }
                    $normalizedName = $pathNormalizer->normalizeSingleSegment($rawName);
                } catch (InvalidPathException) {
                    continue;
                }

                $itemPath = $relPrefix . $normalizedName;
                if (self::exceedsPathLimits($itemPath) || $shouldPrune($itemPath, $normalizedName)) {
                    continue;
                }

                $childAbs = $absPrefix . $rawName;
                $stat = self::statConfinedChild($childAbs);
                if ($stat === null) {
                    continue;
                }

                if ($stat['isDir'] && $childDepth < 32) {
                    $queue[] = ['rel' => $itemPath, 'abs' => $childAbs, 'depth' => $childDepth];
                }

                $keepGoing = $onEntry(
                    $itemPath,
                    $normalizedName,
                    $stat['isDir'],
                    $stat['size'],
                    $stat['mtime'],
                    $childAbs,
                );
                if (!$keepGoing) {
                    return true;
                }
            }
        }

        return true;
    }

    /**
     * Streaming Generator variant of `walk()` for O(1)-RAM CLI/service iteration.
     * Yields `['path' => string, 'name' => string, 'isDir' => bool, 'size' => int, 'mtime' => int, 'abs' => string]`.
     * Returns `true` if handled as managed local filesystem, `false` if caller should fall back to Flysystem.
     *
     * @param callable(string, string): bool $shouldPrune
     *
     * @return Generator<int, array{path: string, name: string, isDir: bool, size: int, mtime: int, abs: string}, mixed, bool>
     */
    public static function iterate(
        VolumeRegistry $volumeRegistry,
        PathNormalizer $pathNormalizer,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $baseDir,
        callable $shouldPrune,
    ): Generator {
        $baseDirReal = $volumeRegistry->resolveManagedLocalDirectory($volume, $filesystem, $baseDir);
        if ($baseDirReal === null) {
            return false;
        }

        $initialDepth = $baseDir === '' ? 0 : (substr_count($baseDir, '/') + 1);
        $queue = [['rel' => $baseDir, 'abs' => $baseDirReal, 'depth' => $initialDepth]];
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $current = $queue[$qIdx];
            unset($queue[$qIdx]);
            ++$qIdx;

            if ($current['depth'] >= 32) {
                continue;
            }

            $rawNames = @scandir($current['abs'], SCANDIR_SORT_NONE);
            if (!is_array($rawNames)) {
                continue;
            }

            $absPrefix = rtrim($current['abs'], '/\\') . DIRECTORY_SEPARATOR;
            $relPrefix = $current['rel'] !== '' ? $current['rel'] . '/' : '';
            $childDepth = $current['depth'] + 1;

            foreach ($rawNames as $rawName) {
                if ($rawName === '.' || $rawName === '..') {
                    continue;
                }

                try {
                    if (str_starts_with($rawName, ' ') || str_ends_with($rawName, ' ')) {
                        continue;
                    }
                    $normalizedName = $pathNormalizer->normalizeSingleSegment($rawName);
                } catch (InvalidPathException) {
                    continue;
                }

                $itemPath = $relPrefix . $normalizedName;
                if (self::exceedsPathLimits($itemPath) || $shouldPrune($itemPath, $normalizedName)) {
                    continue;
                }

                $childAbs = $absPrefix . $rawName;
                $stat = self::statConfinedChild($childAbs);
                if ($stat === null) {
                    continue;
                }

                if ($stat['isDir'] && $childDepth < 32) {
                    $queue[] = ['rel' => $itemPath, 'abs' => $childAbs, 'depth' => $childDepth];
                }

                yield [
                    'path' => $itemPath,
                    'name' => $normalizedName,
                    'isDir' => $stat['isDir'],
                    'size' => $stat['size'],
                    'mtime' => $stat['mtime'],
                    'abs' => $childAbs,
                ];
            }
        }

        return true;
    }

    /**
     * Stats a direct child of an already-confined local directory with a single `@lstat()` syscall.
     *
     * @return array{isDir: bool, size: int, mtime: int, ctime: int}|null
     */
    public static function statConfinedChild(string $childAbs): ?array
    {
        if (\PHP_OS_FAMILY === 'Windows' && is_link($childAbs)) {
            return null;
        }

        $stat = @lstat($childAbs);
        if (!is_array($stat)) {
            return null;
        }

        $type = ((int) $stat['mode']) & 0170000;
        if ($type === 0100000) {
            $mtime = max(0, (int) $stat['mtime']);
            $ctime = max(0, (int) $stat['ctime']);
            if (\PHP_OS_FAMILY !== 'Windows' && $mtime > 0 && $ctime > $mtime) {
                $ctime = $mtime;
            }

            return [
                'isDir' => false,
                'size' => max(0, (int) $stat['size']),
                'mtime' => $mtime,
                'ctime' => $ctime,
            ];
        }

        if ($type !== 0040000) {
            return null;
        }

        // Reject NTFS directory junctions on Windows where lstat() reports S_IFDIR but realpath() redirects.
        if (\PHP_OS_FAMILY === 'Windows') {
            $real = @realpath($childAbs);
            if (
                !is_string($real)
                || PathNormalizer::foldCaseInsensitivePath(str_replace('/', '\\', $real)) !== PathNormalizer::foldCaseInsensitivePath(str_replace('/', '\\', $childAbs))
            ) {
                return null;
            }
        }

        return [
            'isDir' => true,
            'size' => 0,
            'mtime' => max(0, (int) $stat['mtime']),
            'ctime' => max(0, (int) $stat['ctime']),
        ];
    }

    private static function exceedsPathLimits(string $itemPath): bool
    {
        $byteLen = strlen($itemPath);
        if ($byteLen > 3072) {
            return true;
        }

        if (UnicodeHelper::isPrintableAscii($itemPath)) {
            return $byteLen > 1024;
        }

        return mb_strlen($itemPath, 'UTF-8') > 1024;
    }
}
