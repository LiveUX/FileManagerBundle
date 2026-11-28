<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Thumbnail;

use FilesystemIterator;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Thumbnail\Driver\GdThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\Driver\ImagickThumbnailDriver;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Contracts\Service\ResetInterface;

final class ThumbnailManager implements ResetInterface
{
    private bool $missingDriverWarned = false;

    public function __construct(
        private readonly ImagickThumbnailDriver $imagickDriver,
        private readonly GdThumbnailDriver $gdDriver,
        private readonly ?LoggerInterface $logger = null,
        private readonly string $cacheSecret = '',
    ) {
    }

    public function reset(): void
    {
        $this->missingDriverWarned = false;
    }

    public function resolveDriver(ProfileConfig $profile): ?ThumbnailDriverInterface
    {
        if (($profile->thumbnail['enabled'] ?? true) !== true) {
            return null;
        }

        $requested = is_string($profile->thumbnail['driver'] ?? null) ? $profile->thumbnail['driver'] : 'auto';
        if ($requested === 'none') {
            return null;
        }

        if ($requested === 'liip_imagine') {
            $this->handleMissingDriver($profile, 'liip_imagine');

            return null;
        }

        if ($requested === 'imagick') {
            if ($this->imagickDriver->isAvailable()) {
                return $this->imagickDriver;
            }
            $this->handleMissingDriver($profile, 'imagick');

            return null;
        }

        if ($requested === 'gd') {
            if ($this->gdDriver->isAvailable()) {
                return $this->gdDriver;
            }
            $this->handleMissingDriver($profile, 'gd');

            return null;
        }

        if ($this->imagickDriver->isAvailable()) {
            return $this->imagickDriver;
        }

        if ($this->gdDriver->isAvailable()) {
            return $this->gdDriver;
        }

        $this->handleMissingDriver($profile, 'auto (imagick/gd)');

        return null;
    }

    public function getCachedPath(ProfileConfig $profile, string $canonicalPath): string
    {
        $canonicalPath = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($canonicalPath);
        $cacheDir = rtrim(trim((string) ($profile->thumbnail['cache_dir'] ?? '')), '/\\');
        if ($cacheDir === '') {
            return '';
        }

        $format = $this->resolveEffectiveFormat($profile);
        $width = max(1, (int) ($profile->thumbnail['width'] ?? 320));
        $height = max(1, (int) ($profile->thumbnail['height'] ?? 240));
        $quality = min(100, max(10, (int) ($profile->thumbnail['quality'] ?? 80)));
        $fit = (string) ($profile->thumbnail['fit'] ?? 'contain');
        $baseScope = ($profile->basePath !== '' && str_starts_with($canonicalPath, 'local::'))
            ? '|b:' . substr(md5(strtolower(rtrim(str_replace('\\', '/', $profile->basePath), '/'))), 0, 8)
            : '';
        $material = $canonicalPath . $baseScope . '|' . $width . 'x' . $height . '|' . $fit . '|q' . $quality;
        // When a secret is configured the file name is not guessable, so a publicly served cache dir cannot be probed.
        $hash = $this->cacheSecret !== '' ? hash_hmac('sha256', $material, $this->cacheSecret) : md5($material);

        return $cacheDir . DIRECTORY_SEPARATOR . substr($hash, 0, 2) . DIRECTORY_SEPARATOR . $hash . '.' . $format;
    }

    public function generateIfMissing(ProfileConfig $profile, string $canonicalPath, string $sourceBinary): ?string
    {
        $driver = $this->resolveDriver($profile);
        if ($driver === null) {
            return null;
        }

        $targetPath = $this->getCachedPath($profile, $canonicalPath);
        if ($targetPath === '') {
            return null;
        }

        if (is_file($targetPath)) {
            return $targetPath;
        }

        return $this->withThumbnailLock($targetPath, function () use ($driver, $profile, $targetPath, $sourceBinary): ?string {
            clearstatcache(true, $targetPath);
            if (is_file($targetPath)) {
                return $targetPath;
            }

            $ok = $driver->generate(
                sourceBinary: $sourceBinary,
                targetFilePath: $targetPath,
                width: max(1, (int) ($profile->thumbnail['width'] ?? 320)),
                height: max(1, (int) ($profile->thumbnail['height'] ?? 240)),
                format: $this->resolveEffectiveFormat($profile, $driver),
                quality: min(100, max(10, (int) ($profile->thumbnail['quality'] ?? 80))),
                fit: (string) ($profile->thumbnail['fit'] ?? 'contain'),
            );

            return $ok ? $targetPath : null;
        });
    }

    /**
     * Generates a thumbnail from a local file path (loaded lazily INSIDE the per-hash lock)
     * so concurrent cold requests for the same cloud image never stampede S3 bandwidth or PHP RAM.
     *
     * @param callable(): (?string) $loadLocalSourceFile Returns a verified local file path (or null to abort)
     *
     * @return array{path: ?string, loadedFile: ?string}
     */
    public function generateFromLazyFile(
        ProfileConfig $profile,
        string $canonicalPath,
        callable $loadLocalSourceFile,
        bool $forceRegenerate = false,
        ?int $minMtime = null,
    ): array {
        $driver = $this->resolveDriver($profile);
        if ($driver === null) {
            return ['path' => null, 'loadedFile' => null];
        }

        $targetPath = $this->getCachedPath($profile, $canonicalPath);
        if ($targetPath === '') {
            return ['path' => null, 'loadedFile' => null];
        }

        if (!$forceRegenerate && is_file($targetPath)) {
            return ['path' => $targetPath, 'loadedFile' => null];
        }

        return $this->withThumbnailLock($targetPath, function () use ($driver, $profile, $canonicalPath, $targetPath, $loadLocalSourceFile, $forceRegenerate, $minMtime): array {
            clearstatcache(true, $targetPath);
            if ($this->isCachedFileFresh($targetPath, $forceRegenerate, $minMtime)) {
                return ['path' => $targetPath, 'loadedFile' => null];
            }

            $sourceFile = $loadLocalSourceFile();
            if (!is_string($sourceFile) || $sourceFile === '' || !is_file($sourceFile)) {
                return ['path' => null, 'loadedFile' => $sourceFile];
            }

            $ok = $this->invokeDriverFromFile($driver, $profile, $sourceFile, $targetPath);
            if ($ok && $forceRegenerate) {
                $this->deleteAlternateCachedThumbnails($profile, $canonicalPath, $targetPath);
            }

            return ['path' => $ok ? $targetPath : null, 'loadedFile' => $sourceFile];
        });
    }

    private function isCachedFileFresh(string $targetPath, bool $forceRegenerate, ?int $minMtime): bool
    {
        if (!is_file($targetPath)) {
            return false;
        }
        if (!$forceRegenerate) {
            return true;
        }
        if ($minMtime === null) {
            return false;
        }
        $existingMtime = @filemtime($targetPath);

        return is_int($existingMtime) && $existingMtime >= $minMtime;
    }

    public function regenerateFromFile(ProfileConfig $profile, string $canonicalPath, string $sourceFilePath): ?string
    {
        if (!is_file($sourceFilePath)) {
            return null;
        }

        $result = $this->generateFromLazyFile($profile, $canonicalPath, static fn (): string => $sourceFilePath, true);

        return $result['path'];
    }

    private function invokeDriverFromFile(
        ThumbnailDriverInterface $driver,
        ProfileConfig $profile,
        string $sourceFilePath,
        string $targetPath,
    ): bool {
        $w = max(1, (int) ($profile->thumbnail['width'] ?? 320));
        $h = max(1, (int) ($profile->thumbnail['height'] ?? 240));
        $fmt = $this->resolveEffectiveFormat($profile, $driver);
        $quality = min(100, max(10, (int) ($profile->thumbnail['quality'] ?? 80)));
        $fit = (string) ($profile->thumbnail['fit'] ?? 'contain');

        if (method_exists($driver, 'generateFromFile')) {
            return (bool) $driver->generateFromFile($sourceFilePath, $targetPath, $w, $h, $fmt, $quality, $fit);
        }

        $binary = @file_get_contents($sourceFilePath);
        if (!is_string($binary) || $binary === '') {
            return false;
        }

        return $driver->generate($binary, $targetPath, $w, $h, $fmt, $quality, $fit);
    }

    public function hasCachedThumbnail(ProfileConfig $profile, string $canonicalPath): bool
    {
        foreach ($this->getCandidateCachedPaths($profile, $canonicalPath) as $path) {
            if (is_file($path)) {
                return true;
            }
        }

        return false;
    }

    public function regenerate(ProfileConfig $profile, string $canonicalPath, string $sourceBinary): ?string
    {
        $driver = $this->resolveDriver($profile);
        if ($driver === null) {
            return null;
        }

        $targetPath = $this->getCachedPath($profile, $canonicalPath);
        if ($targetPath === '') {
            return null;
        }

        return $this->withThumbnailLock($targetPath, function () use ($driver, $profile, $canonicalPath, $targetPath, $sourceBinary): ?string {
            $ok = $driver->generate(
                sourceBinary: $sourceBinary,
                targetFilePath: $targetPath,
                width: max(1, (int) ($profile->thumbnail['width'] ?? 320)),
                height: max(1, (int) ($profile->thumbnail['height'] ?? 240)),
                format: $this->resolveEffectiveFormat($profile, $driver),
                quality: min(100, max(10, (int) ($profile->thumbnail['quality'] ?? 80))),
                fit: (string) ($profile->thumbnail['fit'] ?? 'contain'),
            );
            if ($ok) {
                $this->deleteAlternateCachedThumbnails($profile, $canonicalPath, $targetPath);
            }

            return $ok ? $targetPath : null;
        });
    }

    /**
     * Prevents thumbnail cache stampedes when concurrent requests hit an uncached image simultaneously:
     * only one PHP worker runs GD/Imagick while peers wait on the per-hash lock and reuse the result.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withThumbnailLock(string $targetPath, callable $callback): mixed
    {
        $lockDir = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::resolve('liveux_fm_thumblocks', true);
        if ($lockDir === null) {
            return $callback();
        }

        // Bounded 256-stripe lock pool prevents unbounded /tmp inode growth on long-lived servers.
        $lockPath = $lockDir . DIRECTORY_SEPARATOR . 'thumb_' . substr(hash('sha256', $targetPath), 0, 2) . '.lock';
        if (is_link($lockPath)) {
            return $callback();
        }
        $lockFp = @fopen($lockPath, 'c');
        if ($lockFp === false) {
            return $callback();
        }

        $locked = @flock($lockFp, LOCK_EX);
        try {
            return $callback();
        } finally {
            if ($locked) {
                @flock($lockFp, LOCK_UN);
            }
            fclose($lockFp);
        }
    }

    public function deleteCachedThumbnail(ProfileConfig $profile, string $canonicalPath): void
    {
        $this->deleteCachedThumbnailIfPresent($profile, $canonicalPath, false);
    }

    public function deleteCachedThumbnailIfPresent(ProfileConfig $profile, string $canonicalPath, bool $dryRun = false): bool
    {
        $found = false;
        foreach ($this->getCandidateCachedPaths($profile, $canonicalPath) as $targetPath) {
            if (!is_file($targetPath)) {
                continue;
            }
            $found = true;
            if (!$dryRun) {
                @unlink($targetPath);
            }
        }

        return $found;
    }

    private function deleteAlternateCachedThumbnails(ProfileConfig $profile, string $canonicalPath, string $keepPath): void
    {
        foreach ($this->getCandidateCachedPaths($profile, $canonicalPath) as $candidatePath) {
            if ($candidatePath !== $keepPath && is_file($candidatePath)) {
                @unlink($candidatePath);
            }
        }
    }

    public function getCachedSvgPath(ProfileConfig $profile, string $canonicalPath): string
    {
        $primary = $this->getCachedPath($profile, $canonicalPath);
        if ($primary === '') {
            return '';
        }

        $dotPos = strrpos($primary, '.');
        $stem = $dotPos !== false ? substr($primary, 0, $dotPos) : $primary;

        return $stem . '.svg';
    }

    /**
     * Atomically writes a sanitized SVG thumbnail into the managed thumbnail cache directory
     * under the per-hash lock so repeated SVG previews skip S3 reads and DOMDocument sanitization.
     */
    public function writeCachedSvg(ProfileConfig $profile, string $canonicalPath, string $sanitizedSvg): ?string
    {
        $targetPath = $this->getCachedSvgPath($profile, $canonicalPath);
        if ($targetPath === '' || $sanitizedSvg === '') {
            return null;
        }

        return $this->withThumbnailLock($targetPath, fn (): ?string => $this->writeAtomicSvgFile($targetPath, $sanitizedSvg));
    }

    /**
     * Downloads, sanitizes, and caches an SVG thumbnail INSIDE the per-hash lock so concurrent
     * cold or stale SVG requests never stampede S3 bandwidth or DOMDocument XML parsing.
     *
     * @param callable(): (?string) $loadAndSanitize Returns sanitized SVG markup, or null/empty to abort
     *
     * @return array{path: ?string, svg: ?string}
     */
    public function generateCachedSvgFromLazy(
        ProfileConfig $profile,
        string $canonicalPath,
        callable $loadAndSanitize,
        bool $forceRegenerate = false,
        ?int $minMtime = null,
    ): array {
        $targetPath = $this->getCachedSvgPath($profile, $canonicalPath);
        if ($targetPath === '') {
            $svg = $loadAndSanitize();

            return ['path' => null, 'svg' => is_string($svg) && $svg !== '' ? $svg : null];
        }

        if (!$forceRegenerate && is_file($targetPath)) {
            return ['path' => $targetPath, 'svg' => null];
        }

        return $this->withThumbnailLock($targetPath, function () use ($targetPath, $loadAndSanitize, $forceRegenerate, $minMtime): array {
            clearstatcache(true, $targetPath);
            if ($this->isCachedFileFresh($targetPath, $forceRegenerate, $minMtime)) {
                return ['path' => $targetPath, 'svg' => null];
            }

            $sanitizedSvg = $loadAndSanitize();
            if (!is_string($sanitizedSvg) || $sanitizedSvg === '') {
                return ['path' => null, 'svg' => null];
            }

            $written = $this->writeAtomicSvgFile($targetPath, $sanitizedSvg);

            return ['path' => $written, 'svg' => $sanitizedSvg];
        });
    }

    private function writeAtomicSvgFile(string $targetPath, string $sanitizedSvg): ?string
    {
        $dir = \dirname($targetPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }

        $tmpFile = $targetPath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $written = @file_put_contents($tmpFile, $sanitizedSvg);
        if (!is_int($written) || $written !== strlen($sanitizedSvg)) {
            @unlink($tmpFile);

            return null;
        }

        if (!@rename($tmpFile, $targetPath)) {
            if (@copy($tmpFile, $targetPath)) {
                @unlink($tmpFile);

                return $targetPath;
            }
            @unlink($tmpFile);

            return is_file($targetPath) ? $targetPath : null;
        }

        return $targetPath;
    }

    /**
     * Returns all possible cached file paths for the given profile & canonical key,
     * including both `.webp` and `.jpeg` fallback extensions plus sanitized `.svg` cache files
     * so CLI/Web SAPI differences or SVG thumbnails never orphan cached files.
     *
     * @return list<string>
     */
    public function getCandidateCachedPaths(ProfileConfig $profile, string $canonicalPath): array
    {
        $primary = $this->getCachedPath($profile, $canonicalPath);
        if ($primary === '') {
            return [];
        }

        $dotPos = strrpos($primary, '.');
        $stem = $dotPos !== false ? substr($primary, 0, $dotPos) : null;
        $ext = PathNormalizer::extensionUtf8($canonicalPath);
        if ($ext === 'svg' && $stem !== null) {
            return [$stem . '.svg'];
        }

        $paths = [$primary];
        $configured = strtolower((string) ($profile->thumbnail['format'] ?? 'webp'));
        if ($stem !== null) {
            if (in_array($configured, ['webp', 'jpeg', 'jpg'], true)) {
                foreach (['webp', 'jpeg'] as $altExt) {
                    $alt = $stem . '.' . $altExt;
                    if ($alt !== $primary) {
                        $paths[] = $alt;
                    }
                }
            }
            if ($ext === '') {
                $svgPath = $stem . '.svg';
                if ($svgPath !== $primary) {
                    $paths[] = $svgPath;
                }
            }
        }

        return $paths;
    }

    public function clearCacheDir(string $cacheDir, bool $dryRun = false): int
    {
        $resolved = $this->resolveSafeCacheDir($cacheDir);
        if ($resolved === null) {
            return 0;
        }

        $deleted = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                if (!$dryRun && !$file->isLink()) {
                    @rmdir($file->getPathname());
                }
                continue;
            }
            if (!$file->isFile() || !$this->isManagedCacheFile($file)) {
                continue;
            }
            if ($dryRun || @unlink($file->getPathname())) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * Collects all existing managed thumbnail cache files in $cacheDir keyed by normalized real path.
     * Enables O(cached_thumbs) orphan verification without per-source-image `is_file()`/`realpath()` syscalls.
     *
     * @return array<string, true>
     */
    public function collectManagedCacheFiles(string $cacheDir): array
    {
        $resolved = $this->resolveSafeCacheDir($cacheDir);
        if ($resolved === null) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || !$this->isManagedCacheFile($file)) {
                continue;
            }
            $normalized = str_replace('\\', '/', $file->getRealPath() ?: $file->getPathname());
            $files[$normalized] = true;
        }

        return $files;
    }

    /**
     * Only files this manager generated (`<hex-hash>.<image-ext>`) may ever be deleted from a cache directory,
     * so a misconfigured `cache_dir` can never wipe unrelated files.
     */
    private function isManagedCacheFile(SplFileInfo $file): bool
    {
        return preg_match('/^(?:[0-9a-f]{32}|[0-9a-f]{64})\.(?:webp|jpe?g|png|gif|avif|svg)$/i', $file->getFilename()) === 1;
    }

    /**
     * Deletes orphaned thumbnails directly from an already-collected cache index (eliminating a
     * second full RecursiveDirectoryIterator walk over 50k–200k cached thumbnails) and prunes empty dirs.
     *
     * @param array<string, true> $existingCacheFiles Map of normalized paths collected via `collectManagedCacheFiles()`
     * @param array<string, true> $validPathsMap      Map of normalized real/absolute thumbnail paths to keep
     */
    public function purgeOrphansFromIndex(string $cacheDir, array $existingCacheFiles, array $validPathsMap, bool $dryRun = false): int
    {
        $resolved = $this->resolveSafeCacheDir($cacheDir);
        if ($resolved === null) {
            return 0;
        }

        $deleted = 0;
        $candidateDirs = [];
        $comparableRoot = self::normalizeComparableDirPath($resolved);
        $comparableRootPrefix = $comparableRoot . '/';
        foreach (array_diff_key($existingCacheFiles, $validPathsMap) as $orphanPath => $_) {
            if (!$this->isConfinedManagedCachePath($comparableRootPrefix, $orphanPath)) {
                continue;
            }
            if ($dryRun || @unlink($orphanPath)) {
                ++$deleted;
                if (!$dryRun) {
                    $candidateDirs[dirname($orphanPath)] = true;
                }
            }
        }

        if (!$dryRun && $candidateDirs !== []) {
            $this->pruneEmptyParentDirs($resolved, array_keys($candidateDirs));
        }

        return $deleted;
    }

    private function isConfinedManagedCachePath(string $comparableRootPrefix, string $candidatePath): bool
    {
        if ($candidatePath === '' || is_link($candidatePath) || !is_file($candidatePath)) {
            return false;
        }

        $resolvedFile = realpath($candidatePath);
        if ($resolvedFile === false) {
            return false;
        }

        $comparableFile = self::normalizeComparableDirPath($resolvedFile);
        if (!str_starts_with($comparableFile, $comparableRootPrefix)) {
            return false;
        }

        return preg_match('/^(?:[0-9a-f]{32}|[0-9a-f]{64})\.(?:webp|jpe?g|png|gif|avif|svg)$/i', basename($resolvedFile)) === 1;
    }

    private static function normalizeComparableDirPath(string $path): string
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');

        return DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($normalized, 'UTF-8') : $normalized;
    }

    /**
     * Walks up from directories that lost orphan files and removes any now-empty subdirectories
     * inside `$rootDir` without triggering a second full directory scan.
     *
     * @param list<string> $dirs
     */
    private function pruneEmptyParentDirs(string $rootDir, array $dirs): void
    {
        $comparableRoot = self::normalizeComparableDirPath($rootDir);
        $comparablePrefix = $comparableRoot . '/';
        usort($dirs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($dirs as $dir) {
            $current = rtrim(str_replace('\\', '/', $dir), '/');
            while (true) {
                $comparableCurrent = self::normalizeComparableDirPath($current);
                if ($comparableCurrent === $comparableRoot || !str_starts_with($comparableCurrent, $comparablePrefix)) {
                    break;
                }
                if (is_link($current) || !is_dir($current) || !@rmdir($current)) {
                    break;
                }
                $parent = dirname($current);
                if ($parent === $current) {
                    break;
                }
                $current = rtrim(str_replace('\\', '/', $parent), '/');
            }
        }
    }

    /**
     * Deletes cached thumbnail files inside $cacheDir whose normalized path is NOT in $validPathsMap.
     *
     * @param array<string, true> $validPathsMap Map of normalized real/absolute thumbnail paths to keep
     */
    public function purgeOrphans(string $cacheDir, array $validPathsMap, bool $dryRun = false): int
    {
        $resolved = $this->resolveSafeCacheDir($cacheDir);
        if ($resolved === null) {
            return 0;
        }

        $deleted = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                if (!$dryRun && !$file->isLink()) {
                    @rmdir($file->getPathname());
                }
                continue;
            }
            if (!$file->isFile() || !$this->isManagedCacheFile($file)) {
                continue;
            }
            $normalized = str_replace('\\', '/', $file->getRealPath() ?: $file->getPathname());
            if (isset($validPathsMap[$normalized])) {
                continue;
            }
            if ($dryRun || @unlink($file->getPathname())) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * @return array{files: int, bytes: int}
     */
    public function collectCacheStats(string $cacheDir): array
    {
        $resolved = $this->resolveSafeCacheDir($cacheDir);
        if ($resolved === null) {
            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                ++$files;
                $bytes += (int) $file->getSize();
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    private function resolveSafeCacheDir(string $cacheDir): ?string
    {
        $trimmed = trim($cacheDir);
        if ($trimmed === '' || !is_dir($trimmed)) {
            return null;
        }

        $resolved = realpath($trimmed);
        if ($resolved === false || strlen($resolved) < 5 || \dirname($resolved) === $resolved) {
            return null;
        }

        return $resolved;
    }

    /**
     * @return array{activeDriver: string, imagick: bool, gd: bool, webp: bool}
     */
    public function getDiagnostics(): array
    {
        $active = $this->imagickDriver->isAvailable()
            ? 'imagick'
            : ($this->gdDriver->isAvailable() ? 'gd' : 'none');

        return [
            'activeDriver' => $active,
            'imagick' => $this->imagickDriver->isAvailable(),
            'gd' => $this->gdDriver->isAvailable(),
            'webp' => $this->imagickDriver->supportsWebp() || $this->gdDriver->supportsWebp(),
        ];
    }

    private function resolveEffectiveFormat(ProfileConfig $profile, ?ThumbnailDriverInterface $activeDriver = null): string
    {
        $requested = (string) ($profile->thumbnail['format'] ?? 'webp');
        if ($requested === 'webp') {
            $driver = $activeDriver ?? $this->resolveDriverSilently($profile);
            if ($driver !== null) {
                return $driver->supportsWebp() ? 'webp' : 'jpeg';
            }
            if (!$this->imagickDriver->supportsWebp() && !$this->gdDriver->supportsWebp()) {
                return 'jpeg';
            }
        }

        return $requested;
    }

    private function resolveDriverSilently(ProfileConfig $profile): ?ThumbnailDriverInterface
    {
        $requested = is_string($profile->thumbnail['driver'] ?? null) ? $profile->thumbnail['driver'] : 'auto';
        if ($requested === 'imagick') {
            return $this->imagickDriver->isAvailable() ? $this->imagickDriver : null;
        }
        if ($requested === 'gd') {
            return $this->gdDriver->isAvailable() ? $this->gdDriver : null;
        }
        if ($requested === 'none' || $requested === 'liip_imagine') {
            return null;
        }

        if ($this->imagickDriver->isAvailable()) {
            return $this->imagickDriver;
        }

        return $this->gdDriver->isAvailable() ? $this->gdDriver : null;
    }

    private function handleMissingDriver(ProfileConfig $profile, string $driverName): void
    {
        $strategy = (string) ($profile->thumbnail['on_missing_driver'] ?? 'fallback_original');

        if ($strategy === 'exception') {
            throw new FileManagerException(sprintf('LiveUX FileManager thumbnail driver "%s" is not available on this server.', $driverName));
        }

        if (!$this->missingDriverWarned) {
            $this->missingDriverWarned = true;
            $this->logger?->warning('LiveUX FileManager thumbnail driver "{driver}" is unavailable; using fallback strategy "{strategy}".', [
                'driver' => $driverName,
                'strategy' => $strategy,
            ]);
        }
    }
}
