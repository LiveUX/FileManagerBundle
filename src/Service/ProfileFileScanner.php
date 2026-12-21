<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use Generator;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\ManagedLocalScanner;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;

/**
 * Shared profile/volume scanner for CLI maintenance commands (thumbnail warmup/clear,
 * batch image optimization, orphan cleanup, and storage statistics).
 */
final readonly class ProfileFileScanner
{
    public function __construct(
        private ConfigProviderInterface $configProvider,
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
    ) {
    }

    /**
     * @return list<ProfileConfig>
     */
    public function resolveTargetProfiles(?string $profileName): array
    {
        if ($profileName !== null && trim($profileName) !== '') {
            return [$this->configProvider->getProfile(trim($profileName))];
        }

        $profiles = [];
        foreach ($this->configProvider->getProfileNames() as $name) {
            $profiles[] = $this->configProvider->getProfile($name);
        }

        return $profiles;
    }

    /**
     * @return list<VolumeConfig>
     */
    public function resolveTargetVolumes(ProfileConfig $profile, ?string $volumeFilter): array
    {
        if ($profile->isUserScopeEnabled()) {
            if ($volumeFilter !== null && trim($volumeFilter) !== '') {
                return [$this->volumeRegistry->getRawVolumeForProfile($profile, trim($volumeFilter))];
            }

            return $this->volumeRegistry->getRawVolumesForProfile($profile);
        }

        if ($volumeFilter !== null && trim($volumeFilter) !== '') {
            return [$this->volumeRegistry->getVolumeForProfile($profile, trim($volumeFilter))];
        }

        return $this->volumeRegistry->getVolumesForProfile($profile);
    }

    public function volumeUsesUserIdToken(ProfileConfig $profile, string $volumeName): bool
    {
        if ($profile->isUserScopeEnabled()) {
            return true;
        }

        $raw = $this->volumeRegistry->getRawVolumeForProfile($profile, $volumeName);
        if ($raw->path !== null && DynamicPathResolver::containsUserIdToken($raw->path)) {
            return true;
        }
        $s3Prefix = $raw->driverOptions['prefix'] ?? null;

        return is_string($s3Prefix) && DynamicPathResolver::containsUserIdToken($s3Prefix);
    }

    public function volumeUsesDateTokens(ProfileConfig $profile, string $volumeName): bool
    {
        $raw = $this->volumeRegistry->getRawVolumeForProfile($profile, $volumeName);
        if ($raw->path !== null && DynamicPathResolver::containsDateTokens($raw->path)) {
            return true;
        }
        $s3Prefix = $raw->driverOptions['prefix'] ?? null;

        return is_string($s3Prefix) && DynamicPathResolver::containsDateTokens($s3Prefix);
    }

    /**
     * Streams eligible raster image files lazily as a Generator without buffering all paths in memory.
     *
     * @param list<string> $allowedExtensions Defaults to FileSecurityGuard::SAFE_RASTER_EXTENSIONS
     *
     * @return Generator<int, array{path: string, canonical: string, extension: string, size: int}>
     */
    public function iterateRasterImages(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $subPath = '',
        array $allowedExtensions = FileSecurityGuard::SAFE_RASTER_EXTENSIONS,
    ): Generator {
        $cleanSubPath = $this->pathNormalizer->normalize($subPath);
        $this->fileSecurityGuard->assertAccessiblePath($cleanSubPath, $profile);
        $filesystem = $this->volumeRegistry->getStorageFactory()->create($volume);
        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $allowedExtMap = array_fill_keys($allowedExtensions, true);

        $localGen = ManagedLocalScanner::iterate(
            $this->volumeRegistry,
            $this->pathNormalizer,
            $volume,
            $filesystem,
            $cleanSubPath,
            fn (string $relPath, string $name): bool => $this->fileSecurityGuard->isChildSegmentIgnored($relPath, $name, $profile),
        );
        foreach ($localGen as $entry) {
            if ($entry['isDir']) {
                continue;
            }
            $ext = PathNormalizer::extensionUtf8($entry['name']);
            if ($ext === '' || !isset($allowedExtMap[$ext])) {
                continue;
            }

            yield [
                'path' => $entry['path'],
                'canonical' => PathNormalizer::joinCanonicalRoot($rootPrefix, $entry['path']),
                'extension' => $ext,
                'size' => $entry['size'],
            ];
        }
        if ($localGen->getReturn() === true) {
            return;
        }

        foreach ($filesystem->listContents($cleanSubPath, true) as $attr) {
            if (!$attr instanceof FileAttributes) {
                continue;
            }

            try {
                $relPath = $this->pathNormalizer->normalizeFastCloudKey($attr->path());
            } catch (\LiveUX\FileManagerBundle\Exception\InvalidPathException) {
                continue;
            }
            if ($relPath === '' || $this->shouldSkipPath($relPath, $profile)) {
                continue;
            }

            $ext = PathNormalizer::extensionUtf8($relPath);
            if ($ext === '' || !isset($allowedExtMap[$ext])) {
                continue;
            }

            yield [
                'path' => $relPath,
                'canonical' => PathNormalizer::joinCanonicalRoot($rootPrefix, $relPath),
                'extension' => $ext,
                'size' => (int) ($attr->fileSize() ?? 0),
            ];
        }
    }

    /**
     * @param (callable(array{path: string, canonical: string, extension: string, size: int}): void)|null $onImage
     * @param list<string>                                                                                $allowedExtensions
     *
     * @return array{files: int, folders: int, bytes: int}
     */
    public function scanStorageSummary(
        ProfileConfig $profile,
        VolumeConfig $volume,
        ?callable $onImage = null,
        array $allowedExtensions = FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS,
    ): array {
        $filesystem = $this->volumeRegistry->getStorageFactory()->create($volume);
        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $allowedExtMap = $onImage !== null ? array_fill_keys($allowedExtensions, true) : [];
        $files = 0;
        $localFolders = 0;
        $seenFolders = [];
        $bytes = 0;

        $handledLocal = ManagedLocalScanner::walk(
            $this->volumeRegistry,
            $this->pathNormalizer,
            $volume,
            $filesystem,
            '',
            fn (string $relPath, string $name): bool => $this->fileSecurityGuard->isChildSegmentIgnored($relPath, $name, $profile),
            static function (string $relPath, string $name, bool $isDir, int $size) use (
                &$files,
                &$localFolders,
                &$bytes,
                $onImage,
                $allowedExtMap,
                $rootPrefix,
            ): bool {
                if ($isDir) {
                    if ($relPath !== '') {
                        ++$localFolders;
                    }

                    return true;
                }
                ++$files;
                $safeSize = max(0, $size);
                $bytes = ($safeSize > PHP_INT_MAX - $bytes) ? PHP_INT_MAX : ($bytes + $safeSize);
                if ($onImage !== null) {
                    $ext = PathNormalizer::extensionUtf8($name);
                    if ($ext !== '' && isset($allowedExtMap[$ext])) {
                        $onImage([
                            'path' => $relPath,
                            'canonical' => PathNormalizer::joinCanonicalRoot($rootPrefix, $relPath),
                            'extension' => $ext,
                            'size' => $size,
                        ]);
                    }
                }

                return true;
            },
            PHP_INT_MAX,
        );

        if (!$handledLocal) {
            foreach ($filesystem->listContents('', true) as $attr) {
                try {
                    $relPath = $this->pathNormalizer->normalizeFastCloudKey($attr->path());
                } catch (\LiveUX\FileManagerBundle\Exception\InvalidPathException) {
                    continue;
                }
                if ($this->shouldSkipPath($relPath, $profile)) {
                    continue;
                }

                if ($attr instanceof DirectoryAttributes) {
                    if ($relPath !== '') {
                        $seenFolders[$relPath] = true;
                    }
                    continue;
                }

                if ($attr instanceof FileAttributes) {
                    ++$files;
                    $size = max(0, (int) ($attr->fileSize() ?? 0));
                    $bytes = ($size > PHP_INT_MAX - $bytes) ? PHP_INT_MAX : ($bytes + $size);
                    $this->registerVirtualAncestors($relPath, $seenFolders);
                    if ($onImage !== null) {
                        $ext = PathNormalizer::extensionUtf8($relPath);
                        if ($ext !== '' && isset($allowedExtMap[$ext])) {
                            $onImage([
                                'path' => $relPath,
                                'canonical' => PathNormalizer::joinCanonicalRoot($rootPrefix, $relPath),
                                'extension' => $ext,
                                'size' => $size,
                            ]);
                        }
                    }
                }
            }
        }

        return [
            'files' => $files,
            'folders' => $handledLocal ? $localFolders : count($seenFolders),
            'bytes' => $bytes,
        ];
    }

    /**
     * @param array<string, true> $seenFolders
     */
    private function registerVirtualAncestors(string $relPath, array &$seenFolders): void
    {
        $ancestor = PathNormalizer::dirnameUtf8($relPath);
        while ($ancestor !== '' && !isset($seenFolders[$ancestor])) {
            $seenFolders[$ancestor] = true;
            $next = PathNormalizer::dirnameUtf8($ancestor);
            if ($next === $ancestor) {
                break;
            }
            $ancestor = $next;
        }
    }

    public function buildCanonicalVolumeRoot(ProfileConfig $profile, VolumeConfig $volume): string
    {
        return $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath);
    }

    public function formatBytes(int $bytes): string
    {
        return ByteSizeParser::format($bytes);
    }

    private function shouldSkipPath(string $relPath, ProfileConfig $profile): bool
    {
        if ($relPath === '') {
            return true;
        }

        return $this->fileSecurityGuard->isPathIgnored($relPath, $profile);
    }
}
