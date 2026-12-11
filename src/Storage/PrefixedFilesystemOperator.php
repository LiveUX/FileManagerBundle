<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Storage;

use DateTimeInterface;
use Generator;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\PathTraversalDetected;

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
        return $this->inner->fileExists($this->prefixPath($location));
    }

    public function directoryExists(string $location): bool
    {
        return $this->inner->directoryExists($this->prefixPath($location));
    }

    public function has(string $location): bool
    {
        return $this->inner->has($this->prefixPath($location));
    }

    public function read(string $location): string
    {
        return $this->inner->read($this->prefixPath($location));
    }

    public function readStream(string $location)
    {
        return $this->inner->readStream($this->prefixPath($location));
    }

    public function listContents(string $location, bool $deep = self::LIST_SHALLOW): DirectoryListing
    {
        $prefixedLocation = $this->prefixPath($location);
        if (!$this->inner->directoryExists($prefixedLocation)) {
            return new DirectoryListing([]);
        }

        $prefixWithSlash = $this->prefix !== '' ? $this->prefix . '/' : '';
        $prefixLen = strlen($prefixWithSlash);

        $generator = (function () use ($prefixedLocation, $deep, $prefixWithSlash, $prefixLen): Generator {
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
        })();

        return new DirectoryListing($generator);
    }

    public function lastModified(string $path): int
    {
        return $this->inner->lastModified($this->prefixPath($path));
    }

    public function fileSize(string $path): int
    {
        return $this->inner->fileSize($this->prefixPath($path));
    }

    public function mimeType(string $path): string
    {
        return $this->inner->mimeType($this->prefixPath($path));
    }

    public function visibility(string $path): string
    {
        return $this->inner->visibility($this->prefixPath($path));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function write(string $location, string $contents, array $config = []): void
    {
        $this->inner->write($this->prefixPath($location), $contents, $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function writeStream(string $location, $contents, array $config = []): void
    {
        $this->inner->writeStream($this->prefixPath($location), $contents, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->inner->setVisibility($this->prefixPath($path), $visibility);
    }

    public function delete(string $location): void
    {
        $this->inner->delete($this->prefixPath($location));
    }

    public function deleteDirectory(string $location): void
    {
        $this->inner->deleteDirectory($this->prefixPath($location));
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
        $this->inner->move($this->prefixPath($source), $this->prefixPath($destination), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function copy(string $source, string $destination, array $config = []): void
    {
        $this->inner->copy($this->prefixPath($source), $this->prefixPath($destination), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function checksum(string $path, array $config = []): string
    {
        return $this->inner->checksum($this->prefixPath($path), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function publicUrl(string $path, array $config = []): string
    {
        return $this->inner->publicUrl($this->prefixPath($path), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
    {
        return $this->inner->temporaryUrl($this->prefixPath($path), $expiresAt, $config);
    }

    private function prefixPath(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw PathTraversalDetected::forPath($path);
        }

        $clean = trim(str_replace('\\', '/', $path), '/');
        if ($clean !== '') {
            foreach (explode('/', $clean) as $segment) {
                if ($segment === '..' || $segment === '.') {
                    throw PathTraversalDetected::forPath($path);
                }
            }
        }

        if ($this->prefix === '') {
            return $clean;
        }

        return $clean === '' ? $this->prefix : $this->prefix . '/' . $clean;
    }
}
