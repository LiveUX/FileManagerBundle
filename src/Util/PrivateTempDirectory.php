<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Util;

use LiveUX\FileManagerBundle\Security\PathNormalizer;

/**
 * Allocates and validates UID-scoped `0700` temporary subdirectories under `sys_get_temp_dir()`.
 * Guards against symlink attacks and shared-host `/tmp` directory squatting by verifying ownership
 * and permissions on POSIX systems.
 */
final class PrivateTempDirectory
{
    /** @var array<string, string> */
    private static array $verifiedDirs = [];

    public static function resolve(string $prefix, bool $create = true): ?string
    {
        $tempRoot = rtrim(sys_get_temp_dir(), '/\\');
        $cacheKey = $tempRoot . '|' . $prefix;
        if (isset(self::$verifiedDirs[$cacheKey])) {
            $cached = self::$verifiedDirs[$cacheKey];
            $st = @lstat($cached);
            $isValidDir = is_array($st) && (($st['mode'] & 0170000) === 0040000) && is_writable($cached);
            if ($isValidDir && function_exists('posix_geteuid')) {
                $isValidDir = $st['uid'] === posix_geteuid() && (($st['mode'] & 0077) === 0);
            }
            if ($isValidDir) {
                return $cached;
            }
            unset(self::$verifiedDirs[$cacheKey]);
        }

        $ownerScope = function_exists('posix_geteuid')
            ? (string) posix_geteuid()
            : substr(md5((string) get_current_user()), 0, 12);

        $dir = $tempRoot . DIRECTORY_SEPARATOR . $prefix . '_' . ($ownerScope !== '' ? $ownerScope : 'default');
        if (is_link($dir)) {
            return null;
        }

        if (!is_dir($dir)) {
            if (!$create) {
                return null;
            }
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return null;
            }
        }

        clearstatcache(true, $dir);
        if (is_link($dir) || !is_dir($dir)) {
            return null;
        }

        if (function_exists('posix_geteuid')) {
            $euid = posix_geteuid();
            $owner = @fileowner($dir);
            if ($owner !== $euid) {
                return null;
            }
            $perms = @fileperms($dir);
            if (!is_int($perms)) {
                return null;
            }
            if (($perms & 0077) !== 0) {
                @chmod($dir, 0700);
                clearstatcache(true, $dir);
                $perms = @fileperms($dir);
                if (!is_int($perms) || ($perms & 0077) !== 0) {
                    return null;
                }
            }
        }

        if (!is_writable($dir)) {
            return null;
        }

        return self::$verifiedDirs[$cacheKey] = $dir;
    }

    /**
     * Allocates a `0600` temporary file inside a UID-scoped `0700` subdirectory rather than
     * shared world-readable `/tmp` so private-volume working files are not exposed on shared hosts.
     */
    public static function createTempFile(string $filePrefix, string $dirPrefix = 'liveux_fm_work'): string|false
    {
        $dir = self::resolve($dirPrefix, true);
        if ($dir === null) {
            return false;
        }
        $tmp = @tempnam($dir, $filePrefix);
        if (!is_string($tmp)) {
            return false;
        }

        // PHP's tempnam() silently falls back to shared sys_get_temp_dir() if $dir becomes unwritable
        // between resolve() and tempnam(); verify the created file actually lives inside $dir.
        if (!self::isPathInsideDirectory($tmp, $dir)) {
            @unlink($tmp);

            return false;
        }

        @chmod($tmp, 0600);

        return $tmp;
    }

    private static function isPathInsideDirectory(string $filePath, string $expectedDir): bool
    {
        $realExpected = realpath($expectedDir);
        $realParent = realpath(dirname($filePath));
        $normExpected = rtrim(str_replace('\\', '/', $realExpected !== false ? $realExpected : $expectedDir), '/');
        $normActual = rtrim(str_replace('\\', '/', $realParent !== false ? $realParent : dirname($filePath)), '/');

        if (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') {
            return PathNormalizer::foldCaseInsensitivePath($normActual) === PathNormalizer::foldCaseInsensitivePath($normExpected);
        }

        return $normActual === $normExpected;
    }
}
