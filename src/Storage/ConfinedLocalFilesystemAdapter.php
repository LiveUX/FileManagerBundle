<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Storage;

use FilesystemIterator;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\StorageAttributes;
use League\Flysystem\SymbolicLinkEncountered;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use UnexpectedValueException;

/**
 * Symlink-confined decorator around Flysystem's LocalFilesystemAdapter.
 *
 * Flysystem v3's LocalFilesystemAdapter::DISALLOW_LINKS only guards listContents();
 * direct read/write/copy/move/delete/deleteDirectory/stat operations follow pre-existing
 * symlinks outside the volume root. This adapter verifies every path segment against
 * is_link() and realpath() confinement on every operation, blocks recursive deletes of
 * directories containing nested symlinks, and uses SKIP_LINKS in listContents() so stray
 * symlinks cannot crash directory listings.
 */
final readonly class ConfinedLocalFilesystemAdapter implements FilesystemAdapter
{
    private LocalFilesystemAdapter $inner;
    private string $rootLocation;
    private ?string $cachedRootReal;
    private ?string $cachedNormalizedRoot;

    public function __construct(string $rootLocation)
    {
        $trimmed = rtrim($rootLocation, '/\\');
        $this->rootLocation = ($trimmed === '' && $rootLocation !== '') ? DIRECTORY_SEPARATOR : $trimmed;
        $resolvedRoot = @realpath($this->rootLocation);
        $this->cachedRootReal = is_string($resolvedRoot) ? $resolvedRoot : null;
        $this->cachedNormalizedRoot = $this->cachedRootReal !== null
            ? $this->normalizeComparablePath($this->cachedRootReal)
            : null;
        $this->inner = new LocalFilesystemAdapter(
            location: $rootLocation,
            linkHandling: LocalFilesystemAdapter::SKIP_LINKS,
        );
    }

    public function fileExists(string $path): bool
    {
        $this->assertPathConfined($path);

        return $this->inner->fileExists($path);
    }

    public function directoryExists(string $path): bool
    {
        $this->assertPathConfined($path);

        return $this->inner->directoryExists($path);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->assertPathConfined($path);
        $this->inner->write($path, $contents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->assertPathConfined($path);
        $this->inner->writeStream($path, $contents, $config);
    }

    public function read(string $path): string
    {
        $this->assertPathConfined($path);

        return $this->inner->read($path);
    }

    public function readStream(string $path)
    {
        $this->assertPathConfined($path);

        return $this->inner->readStream($path);
    }

    public function delete(string $path): void
    {
        $this->assertPathConfined($path);
        $this->inner->delete($path);
    }

    public function deleteDirectory(string $path): void
    {
        $fullPath = $this->assertPathConfined($path);
        if (is_dir($fullPath)) {
            $this->assertSubtreeContainsNoSymlinks($fullPath);
        }

        $this->inner->deleteDirectory($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->assertPathConfined($path);
        $this->inner->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->assertPathConfined($path);
        $this->inner->setVisibility($path, $visibility);
    }

    public function visibility(string $path): FileAttributes
    {
        $this->assertPathConfined($path);

        return $this->inner->visibility($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        $this->assertPathConfined($path);

        return $this->inner->mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        $this->assertPathConfined($path);

        return $this->inner->lastModified($path);
    }

    public function fileSize(string $path): FileAttributes
    {
        $this->assertPathConfined($path);

        return $this->inner->fileSize($path);
    }

    /**
     * @return iterable<StorageAttributes>
     */
    public function listContents(string $path, bool $deep): iterable
    {
        $fullPath = $this->assertPathConfined($path);
        if (!is_dir($fullPath)) {
            return [];
        }

        $normalizedRoot = $this->cachedNormalizedRoot
            ?? $this->normalizeComparablePath((string) (realpath($this->rootLocation) ?: $this->rootLocation));
        $basePrefix = trim(str_replace('\\', '/', $path), '/');

        return $this->walkDirectory($fullPath, $basePrefix, $normalizedRoot, $deep);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $fullSource = $this->assertPathConfined($source);
        $this->assertPathConfined($destination);
        if (is_dir($fullSource)) {
            $this->assertSubtreeContainsNoSymlinks($fullSource);
        }
        $this->inner->move($source, $destination, $config);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->assertPathConfined($source);
        $this->assertPathConfined($destination);
        $this->inner->copy($source, $destination, $config);
    }

    /**
     * Ensures every existing segment of `$path` is a real file/directory inside the volume root
     * and never traverses a symlink or escapes the canonical root directory.
     */
    private function assertPathConfined(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw PathTraversalDetected::forPath($path);
        }

        $rootReal = $this->cachedRootReal;
        $normalizedRoot = $this->cachedNormalizedRoot;
        if ($rootReal === null || $normalizedRoot === null) {
            $resolvedRoot = realpath($this->rootLocation);
            if ($resolvedRoot === false) {
                throw PathTraversalDetected::forPath($path);
            }
            $rootReal = $resolvedRoot;
            $normalizedRoot = $this->normalizeComparablePath($rootReal);
        }

        $trimmed = trim(str_replace('\\', '/', $path), '/');
        if ($trimmed === '') {
            return $rootReal;
        }

        $segments = explode('/', $trimmed);
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw PathTraversalDetected::forPath($path);
            }
        }

        // Fast-path on case-sensitive POSIX systems: if the full path exists, is not a symlink,
        // and `realpath($abs) === $abs`, no ancestor segment inside `$rootReal` can be a symlink.
        $abs = $rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $trimmed);
        if (DIRECTORY_SEPARATOR === '/' && PHP_OS_FAMILY !== 'Darwin' && !is_link($abs)) {
            $fastReal = @realpath($abs);
            if (is_string($fastReal) && $fastReal === $abs) {
                return $abs;
            }
        }

        $current = $rootReal;
        $deepestExisting = null;
        $sawMissing = false;

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            $current .= DIRECTORY_SEPARATOR . $segment;
            if ($sawMissing) {
                continue;
            }

            if (is_link($current)) {
                throw SymbolicLinkEncountered::atLocation($current);
            }

            if (file_exists($current)) {
                $deepestExisting = $current;
            } else {
                $sawMissing = true;
            }
        }

        if ($deepestExisting !== null) {
            $resolved = realpath($deepestExisting);
            if ($resolved === false || !$this->isWithinRoot($resolved, $normalizedRoot)) {
                throw PathTraversalDetected::forPath($path);
            }
            if (\PHP_OS_FAMILY === 'Windows' && $this->normalizeComparablePath($resolved) !== $this->normalizeComparablePath($deepestExisting)) {
                throw SymbolicLinkEncountered::atLocation($deepestExisting);
            }
        }

        return $current;
    }

    private function assertSubtreeContainsNoSymlinks(string $directory): void
    {
        $normalizedRoot = $this->cachedNormalizedRoot ?? $this->normalizeComparablePath((string) (realpath($this->rootLocation) ?: $this->rootLocation));
        $dirResolved = realpath($directory);
        if ($dirResolved === false || !$this->isWithinRoot($dirResolved, $normalizedRoot)) {
            throw PathTraversalDetected::forPath($directory);
        }
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dirResolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $pathname = $entry->getPathname();
            if ($entry->isLink()) {
                throw SymbolicLinkEncountered::atLocation($pathname);
            }
            // On POSIX, verifying `$directory` + every ancestor directory in SELF_FIRST order with `!isLink()`
            // already confines every regular child file; skip per-file `realpath()` syscalls (still check dirs & Windows).
            if ($isWindows || $entry->isDir()) {
                $resolved = realpath($pathname);
                if ($resolved === false || !$this->isWithinRoot($resolved, $normalizedRoot)) {
                    throw PathTraversalDetected::forPath($pathname);
                }
                if ($isWindows && $this->normalizeComparablePath($resolved) !== $this->normalizeComparablePath($pathname)) {
                    throw SymbolicLinkEncountered::atLocation($pathname);
                }
            }
        }
    }

    /**
     * Symlink- and unreadable-directory-safe traversal across POSIX and Windows.
     * On Windows, rejects NTFS directory junctions (mklink /J) where SplFileInfo::isLink() returns false.
     *
     * @return iterable<StorageAttributes>
     */
    private function walkDirectory(string $directory, string $relativePrefix, string $normalizedRoot, bool $deep): iterable
    {
        try {
            $iterator = new FilesystemIterator(
                $directory,
                FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO,
            );
        } catch (UnexpectedValueException) {
            return;
        }

        $isWindows = \PHP_OS_FAMILY === 'Windows';

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            try {
                $entryPath = $entry->getPathname();
                if ($entry->isLink() || is_link($entryPath)) {
                    continue;
                }

                $resolved = @realpath($entryPath);
                if (
                    $resolved === false
                    || !$this->isWithinRoot($resolved, $normalizedRoot)
                    || ($isWindows && $this->normalizeComparablePath($resolved) !== $this->normalizeComparablePath($entryPath))
                ) {
                    continue;
                }

                $name = $entry->getFilename();
                $relativePath = $relativePrefix === '' ? $name : $relativePrefix . '/' . $name;
                $mtime = $entry->getMTime();
                $lastModified = is_int($mtime) ? $mtime : null;

                if ($entry->isDir()) {
                    yield new DirectoryAttributes($relativePath, null, $lastModified);
                    if ($deep) {
                        yield from $this->walkDirectory($entryPath, $relativePath, $normalizedRoot, true);
                    }
                } elseif ($entry->isFile()) {
                    $size = $entry->getSize();
                    yield new FileAttributes($relativePath, is_int($size) ? $size : null, null, $lastModified);
                }
            } catch (RuntimeException) {
                continue;
            }
        }
    }

    private function isWithinRoot(string $resolvedPath, string $normalizedRoot): bool
    {
        $comparable = $this->normalizeComparablePath($resolvedPath);
        if ($comparable === $normalizedRoot) {
            return true;
        }

        return str_starts_with($comparable, $normalizedRoot . '/');
    }

    private function normalizeComparablePath(string $path): string
    {
        $forward = rtrim(str_replace('\\', '/', $path), '/');

        return (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') ? mb_convert_case($forward, MB_CASE_LOWER_SIMPLE, 'UTF-8') : $forward;
    }
}
