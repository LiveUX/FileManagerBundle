<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Storage;

use DateTimeInterface;
use Generator;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToListContents;

/**
 * Confines any `FilesystemOperator` (e.g. a `FlysystemService` volume) to a strict relative
 * directory prefix so `user_scope` multi-tenant isolation works uniformly across all drivers.
 */
final readonly class PrefixedFilesystemOperator implements FilesystemOperator
{
    private string $prefix;

    public function __construct(
        private FilesystemOperator $inner,
        string $prefix,
    ) {
        if (str_contains($prefix, "\0")) {
            throw PathTraversalDetected::forPath($prefix);
        }

        $clean = trim(str_replace('\\', '/', $prefix), '/');
        if ($clean !== '') {
            $segments = [];
            foreach (explode('/', $clean) as $segment) {
                if ($segment === '') {
                    continue;
                }
                if ($segment === '.' || $segment === '..') {
                    throw PathTraversalDetected::forPath($prefix);
                }
                $segments[] = $segment;
            }
            $clean = implode('/', $segments);
        }

        $this->prefix = $clean;
    }

    public function fileExists(string $location): bool
    {
        $clean = $this->normalizeRelativePath($location);
        if ($clean === '') {
            return false;
        }

        return $this->inner->fileExists($this->joinPrefix($clean));
    }

    public function directoryExists(string $location): bool
    {
        return $this->inner->directoryExists($this->prefixPath($location));
    }

    public function has(string $location): bool
    {
        $clean = $this->normalizeRelativePath($location);
        if ($clean === '') {
            return $this->inner->directoryExists($this->prefix);
        }

        return $this->inner->has($this->joinPrefix($clean));
    }

    public function read(string $location): string
    {
        return $this->inner->read($this->prefixNonEmptyPath($location));
    }

    public function readStream(string $location)
    {
        return $this->inner->readStream($this->prefixNonEmptyPath($location));
    }

    public function listContents(string $location, bool $deep = self::LIST_SHALLOW): DirectoryListing
    {
        $prefixedLocation = $this->prefixPath($location);
        $prefixWithSlash = $this->prefix !== '' ? $this->prefix . '/' : '';
        $prefixLen = strlen($prefixWithSlash);

        $generator = (function () use ($prefixedLocation, $deep, $prefixWithSlash, $prefixLen): Generator {
            try {
                foreach ($this->inner->listContents($prefixedLocation, $deep) as $item) {
                    $rawPath = ltrim(str_replace('\\', '/', $item->path()), '/');
                    if ($prefixWithSlash !== '') {
                        if (!str_starts_with($rawPath, $prefixWithSlash)) {
                            continue;
                        }
                        $stripped = substr($rawPath, $prefixLen);
                        if ($stripped === '') {
                            continue;
                        }
                        yield $item->withPath($stripped);
                    } else {
                        yield $item;
                    }
                }
            } catch (UnableToListContents $e) {
                if (!$this->inner->directoryExists($prefixedLocation)) {
                    return;
                }
                throw $e;
            }
        })();

        return new DirectoryListing($generator);
    }

    public function lastModified(string $path): int
    {
        return $this->inner->lastModified($this->prefixNonEmptyPath($path));
    }

    public function fileSize(string $path): int
    {
        return $this->inner->fileSize($this->prefixNonEmptyPath($path));
    }

    public function mimeType(string $path): string
    {
        return $this->inner->mimeType($this->prefixNonEmptyPath($path));
    }

    public function visibility(string $path): string
    {
        return $this->inner->visibility($this->prefixNonEmptyPath($path));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function write(string $location, string $contents, array $config = []): void
    {
        $this->inner->write($this->prefixNonEmptyPath($location), $contents, $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function writeStream(string $location, $contents, array $config = []): void
    {
        $this->inner->writeStream($this->prefixNonEmptyPath($location), $contents, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->inner->setVisibility($this->prefixNonEmptyPath($path), $visibility);
    }

    public function delete(string $location): void
    {
        $this->inner->delete($this->prefixNonEmptyPath($location));
    }

    public function deleteDirectory(string $location): void
    {
        $this->inner->deleteDirectory($this->prefixNonEmptyPath($location));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function createDirectory(string $location, array $config = []): void
    {
        $this->inner->createDirectory($this->prefixPath($location), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function move(string $source, string $destination, array $config = []): void
    {
        $this->inner->move($this->prefixNonEmptyPath($source), $this->prefixNonEmptyPath($destination), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function copy(string $source, string $destination, array $config = []): void
    {
        $this->inner->copy($this->prefixNonEmptyPath($source), $this->prefixNonEmptyPath($destination), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function checksum(string $path, array $config = []): string
    {
        return $this->inner->checksum($this->prefixNonEmptyPath($path), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function publicUrl(string $path, array $config = []): string
    {
        return $this->inner->publicUrl($this->prefixNonEmptyPath($path), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
    {
        return $this->inner->temporaryUrl($this->prefixNonEmptyPath($path), $expiresAt, $config);
    }

    private function prefixNonEmptyPath(string $path): string
    {
        $clean = $this->normalizeRelativePath($path);
        if ($clean === '') {
            throw PathTraversalDetected::forPath($path);
        }

        return $this->joinPrefix($clean);
    }

    private function prefixPath(string $path): string
    {
        return $this->joinPrefix($this->normalizeRelativePath($path));
    }

    private function normalizeRelativePath(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw PathTraversalDetected::forPath($path);
        }

        $clean = trim(str_replace('\\', '/', $path), '/');
        $normalizedSegments = [];
        if ($clean !== '') {
            foreach (explode('/', $clean) as $segment) {
                if ($segment === '') {
                    continue;
                }
                if ($segment === '..' || $segment === '.') {
                    throw PathTraversalDetected::forPath($path);
                }
                $normalizedSegments[] = $segment;
            }
        }

        return implode('/', $normalizedSegments);
    }

    private function joinPrefix(string $clean): string
    {
        if ($this->prefix === '') {
            return $clean;
        }

        return $clean === '' ? $this->prefix : $this->prefix . '/' . $clean;
    }
}
