<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Security;

use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Symfony\Contracts\Service\ResetInterface;

final class PathNormalizer implements ResetInterface
{
    private const int MAX_PATH_LENGTH = 1024;
    private const int MAX_PATH_BYTES = 3072;
    private const int MAX_DEPTH = 32;
    private const string FAST_CLOUD_KEY_PATTERN = '#^\.?[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:/\.?[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*$#D';
    private const string WINDOWS_RESERVED_SEGMENT_PATTERN = '#(?:^|/)(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|/|$)#iD';

    private const array WINDOWS_RESERVED_MAP = [
        'con' => true, 'prn' => true, 'aux' => true, 'nul' => true, 'conin$' => true, 'conout$' => true,
        'com1' => true, 'com2' => true, 'com3' => true, 'com4' => true, 'com5' => true, 'com6' => true, 'com7' => true, 'com8' => true, 'com9' => true,
        'lpt1' => true, 'lpt2' => true, 'lpt3' => true, 'lpt4' => true, 'lpt5' => true, 'lpt6' => true, 'lpt7' => true, 'lpt8' => true, 'lpt9' => true,
    ];

    /**
     * Memoizes volume canonical root prefixes (`s3::bucket/prefix`, `local::sub`, etc.)
     * so directory listings and cloud tree walks avoid recomputing volume roots thousands of times.
     *
     * @var array<string, string>
     */
    private array $volumeRootPrefixCache = [];

    /** @var array<string, string> */
    private array $canonicalPhysicalPathCache = [];

    public function reset(): void
    {
        $this->volumeRootPrefixCache = [];
        $this->canonicalPhysicalPathCache = [];
    }

    /**
     * Locale-independent UTF-8 basename (immune to PHP C-locale stripping of Japanese/Arabic/Chinese/Korean characters).
     */
    public static function basenameUtf8(string $path): string
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');
        if ($normalized === '') {
            return '';
        }

        $pos = strrpos($normalized, '/');

        return $pos === false ? $normalized : substr($normalized, $pos + 1);
    }

    /**
     * Locale-independent UTF-8 parent directory (returns '' for root-level items).
     */
    public static function dirnameUtf8(string $path): string
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');
        if ($normalized === '') {
            return '';
        }

        $pos = strrpos($normalized, '/');

        return $pos === false ? '' : substr($normalized, 0, $pos);
    }

    /**
     * Locale-independent UTF-8 file extension (lowercase ASCII/UTF-8, '' when none or dotfile).
     */
    public static function extensionUtf8(string $path): string
    {
        $base = self::basenameUtf8($path);
        $dotPos = strrpos($base, '.');
        if ($dotPos === false || $dotPos === 0 || $dotPos === strlen($base) - 1) {
            return '';
        }

        $ext = substr($base, $dotPos + 1);

        return UnicodeHelper::isPrintableAscii($ext) ? strtolower($ext) : mb_strtolower($ext, 'UTF-8');
    }

    /**
     * Locale-independent UTF-8 filename without its final extension.
     */
    public static function stemUtf8(string $path): string
    {
        $base = self::basenameUtf8($path);
        $dotPos = strrpos($base, '.');
        if ($dotPos === false || $dotPos === 0) {
            return $base;
        }

        return substr($base, 0, $dotPos);
    }

    public function normalize(string $path): string
    {
        $isAscii = UnicodeHelper::isPrintableAscii($path);
        $this->assertSafeRawPath($path, $isAscii);

        $trimmed = $isAscii ? trim($path, ' ') : UnicodeHelper::trimSpaces($path);
        $normalized = trim(str_replace('\\', '/', $trimmed), '/');

        if ($normalized === '') {
            return '';
        }

        $segments = [];
        foreach (explode('/', $normalized) as $segment) {
            $cleanSegment = $isAscii ? trim($segment, ' ') : UnicodeHelper::trimSpaces($segment);
            if ($cleanSegment === '' || $cleanSegment === '.') {
                continue;
            }

            if ($isAscii) {
                $this->assertSafeAsciiSegment($cleanSegment);
                $segments[] = $cleanSegment;
                continue;
            }

            $this->assertSafeSegment($cleanSegment);
            $nfcSegment = UnicodeHelper::toNfc($cleanSegment);
            if ($nfcSegment !== $cleanSegment) {
                $this->assertSafeSegment($nfcSegment);
            }
            $segments[] = $nfcSegment;
        }

        if (count($segments) > self::MAX_DEPTH) {
            throw new InvalidPathException(sprintf('Path exceeds maximum allowed depth (%d).', self::MAX_DEPTH), 'errors.path_max_depth', ['%max%' => self::MAX_DEPTH]);
        }

        return implode('/', $segments);
    }

    /**
     * Fast-path normalizer for cloud object keys: already-clean printable-ASCII keys without
     * traversal segments, trailing dots, Windows reserved names, or overlong segments bypass
     * per-segment splitting/UTF-8 checks while preserving 100% parity with `normalize()`.
     */
    public function normalizeFastCloudKey(string $path): string
    {
        if ($path === '') {
            return '';
        }

        $len = strlen($path);
        if (
            $len <= self::MAX_PATH_LENGTH
            && ($len <= 255 || $this->allSegmentsWithinByteLimit($path))
            && substr_count($path, '/') < self::MAX_DEPTH
            && preg_match(self::FAST_CLOUD_KEY_PATTERN, $path) === 1
            && preg_match(self::WINDOWS_RESERVED_SEGMENT_PATTERN, $path) !== 1
        ) {
            return $path;
        }

        return $this->normalize($path);
    }

    private function allSegmentsWithinByteLimit(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if (strlen($segment) > 255) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fast single-segment normalizer for managed-local directory walkers whose parent prefix
     * was already validated. Avoids O(depth) re-splitting and re-validating every ancestor.
     */
    public function normalizeSingleSegment(string $segment): string
    {
        if ($segment === '' || str_contains($segment, '/') || str_contains($segment, '\\')) {
            throw new InvalidPathException('Path segment must not be empty or contain separators.', 'errors.invalid_path');
        }

        $isAscii = UnicodeHelper::isPrintableAscii($segment);
        if (!$isAscii) {
            $normalized = $this->normalize($segment);
            if ($normalized === '' || str_contains($normalized, '/')) {
                throw new InvalidPathException('Path segment must not be empty or contain separators.', 'errors.invalid_path');
            }

            return $normalized;
        }

        $clean = trim($segment, ' ');
        if ($clean === '' || $clean === '.' || $clean === '..') {
            throw new InvalidPathException('Path traversal or empty segment is forbidden.', 'errors.invalid_path');
        }

        $this->assertSafeAsciiSegment($clean);

        return $clean;
    }

    public function join(string ...$parts): string
    {
        $cleanParts = [];
        foreach ($parts as $part) {
            $normalized = $this->normalize($part);
            if ($normalized !== '') {
                $cleanParts[] = $normalized;
            }
        }

        return implode('/', $cleanParts);
    }

    public static function normalizeS3Endpoint(string $endpoint): string
    {
        $normalized = rtrim(strtolower(trim($endpoint)), '/');
        if ($normalized === '') {
            return '';
        }

        if (preg_match('~^(https?)://(\[[0-9a-f:.]+\]|[^/:?#]+):(80|443)(/.*)?$~', $normalized, $m) === 1) {
            if (($m[1] === 'http' && $m[3] === '80') || ($m[1] === 'https' && $m[3] === '443')) {
                return $m[1] . '://' . $m[2] . ($m[4] ?? '');
            }
        }

        return $normalized;
    }

    public function buildCanonicalKey(VolumeConfig $volume, string $relativePath, string $basePath = ''): string
    {
        // normalize() already produces NFC segments joined by '/' (combining class 0).
        return self::joinCanonicalRoot(
            $this->resolveRootPrefix($volume, $basePath),
            $this->normalize($relativePath),
        );
    }

    /**
     * Resolves all canonical keys under `$targetBasePath` (and any matching local volumes of a target profile)
     * that refer to the same physical local file as `($sourceVolume, $relativePath)`.
     *
     * @param iterable<VolumeConfig> $targetVolumes
     *
     * @return list<string>
     */
    public function resolveLocalCanonicalKeysForTarget(
        VolumeConfig $sourceVolume,
        string $relativePath,
        string $targetBasePath,
        iterable $targetVolumes = [],
    ): array {
        $cleanRel = $this->normalize($relativePath);
        $keys = [];
        $addKey = static function (string $key) use (&$keys): void {
            if ($key !== '' && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        };

        if (!$sourceVolume->isLocalFilesystem() || $sourceVolume->path === null || $sourceVolume->path === '') {
            $addKey($this->buildCanonicalKey($sourceVolume, $cleanRel, $targetBasePath));

            return $keys;
        }

        $sourceRoot = $this->canonicalizePhysicalPath($sourceVolume->path);
        $physicalFile = $cleanRel === '' ? $sourceRoot : ($sourceRoot !== '' ? $sourceRoot . '/' . $cleanRel : $cleanRel);

        if ($targetBasePath !== '') {
            $relToBase = $this->relativePathInsideRoot($physicalFile, $targetBasePath);
            if ($relToBase !== null) {
                $addKey('local::' . $relToBase);
            }
        }

        foreach ($targetVolumes as $targetVol) {
            if (!$targetVol->isLocalFilesystem() || $targetVol->path === null || $targetVol->path === '') {
                continue;
            }
            $relInVol = $this->relativePathInsideRoot($physicalFile, $targetVol->path);
            if ($relInVol !== null) {
                $addKey($this->buildCanonicalKey($targetVol, $relInVol, $targetBasePath));
            }
        }

        if ($keys === []) {
            $addKey($this->buildCanonicalKey($sourceVolume, $cleanRel, $targetBasePath));
        }

        return $keys;
    }

    /**
     * Resolves all canonical keys across `$targetVolumes` backed by the same `FlysystemService`
     * service ID as `$sourceVolume` so cross-profile / cross-volume thumbnail cleanup catches
     * sibling volumes sharing the same underlying Flysystem operator under different volume names.
     *
     * @param iterable<VolumeConfig> $targetVolumes
     *
     * @return list<string>
     */
    public function resolveFlysystemServiceCanonicalKeysForTarget(
        VolumeConfig $sourceVolume,
        string $relativePath,
        string $targetBasePath,
        iterable $targetVolumes = [],
    ): array {
        $cleanRel = $this->normalize($relativePath);
        $sourceService = trim((string) ($sourceVolume->driverOptions['service'] ?? ''));
        $sourcePrefix = $this->normalizeFlysystemServicePrefix($sourceVolume);
        $physicalPath = $sourcePrefix === '' ? $cleanRel : ($cleanRel === '' ? $sourcePrefix : $sourcePrefix . '/' . $cleanRel);
        $keys = [];
        $addKey = static function (string $key) use (&$keys): void {
            if ($key !== '' && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        };

        if ($sourceService !== '') {
            foreach ($targetVolumes as $targetVol) {
                if (strtolower($targetVol->driver) !== 'flysystemservice') {
                    continue;
                }
                if (trim((string) ($targetVol->driverOptions['service'] ?? '')) !== $sourceService) {
                    continue;
                }
                $translatedRel = $this->translatePathIntoPrefix($physicalPath, $this->normalizeFlysystemServicePrefix($targetVol));
                if ($translatedRel !== null) {
                    $addKey($this->buildCanonicalKey($targetVol, $translatedRel, $targetBasePath));
                }
            }
        }

        $addKey($this->buildCanonicalKey($sourceVolume, $cleanRel, $targetBasePath));

        return $keys;
    }

    /**
     * Resolves 1-to-1 `(oldCanonical => newCanonical)` relocation pairs across `$targetVolumes`
     * for overlapping local directories / alternate `$targetBasePath`s and sibling `FlysystemService` volumes.
     *
     * @param iterable<VolumeConfig> $targetVolumes
     *
     * @return list<array{old: string, new: string}>
     */
    public function resolveEquivalentCanonicalRelocations(
        VolumeConfig $sourceVolume,
        string $oldRelativePath,
        VolumeConfig $destVolume,
        string $newRelativePath,
        string $targetBasePath,
        iterable $targetVolumes = [],
    ): array {
        $cleanOld = $this->normalize($oldRelativePath);
        $cleanNew = $this->normalize($newRelativePath);
        $pairs = [];
        $seen = [];
        $addPair = static function (string $oldKey, string $newKey) use (&$pairs, &$seen): void {
            if ($oldKey === '' || $newKey === '' || $oldKey === $newKey) {
                return;
            }
            $sig = $oldKey . "\0" . $newKey;
            if (!isset($seen[$sig])) {
                $seen[$sig] = true;
                $pairs[] = ['old' => $oldKey, 'new' => $newKey];
            }
        };

        $isSourceLocal = $sourceVolume->isLocalFilesystem() && $sourceVolume->path !== null && $sourceVolume->path !== '';
        $isDestLocal = $destVolume->isLocalFilesystem() && $destVolume->path !== null && $destVolume->path !== '';
        if ($isSourceLocal && $isDestLocal) {
            $oldRoot = $this->canonicalizePhysicalPath((string) $sourceVolume->path);
            $newRoot = $this->canonicalizePhysicalPath((string) $destVolume->path);
            $oldPhys = $cleanOld === '' ? $oldRoot : ($oldRoot !== '' ? $oldRoot . '/' . $cleanOld : $cleanOld);
            $newPhys = $cleanNew === '' ? $newRoot : ($newRoot !== '' ? $newRoot . '/' . $cleanNew : $cleanNew);

            if ($targetBasePath !== '') {
                $oldBaseRel = $this->relativePathInsideRoot($oldPhys, $targetBasePath);
                $newBaseRel = $this->relativePathInsideRoot($newPhys, $targetBasePath);
                if ($oldBaseRel !== null && $newBaseRel !== null) {
                    $addPair('local::' . $oldBaseRel, 'local::' . $newBaseRel);
                }
            }
            foreach ($targetVolumes as $targetVol) {
                if (!$targetVol->isLocalFilesystem() || $targetVol->path === null || $targetVol->path === '') {
                    continue;
                }
                $oldVolRel = $this->relativePathInsideRoot($oldPhys, $targetVol->path);
                $newVolRel = $this->relativePathInsideRoot($newPhys, $targetVol->path);
                if ($oldVolRel !== null && $newVolRel !== null) {
                    $addPair(
                        $this->buildCanonicalKey($targetVol, $oldVolRel, $targetBasePath),
                        $this->buildCanonicalKey($targetVol, $newVolRel, $targetBasePath),
                    );
                }
            }
        } elseif (strtolower($sourceVolume->driver) === 'flysystemservice' && strtolower($destVolume->driver) === 'flysystemservice') {
            $srcSvc = trim((string) ($sourceVolume->driverOptions['service'] ?? ''));
            $dstSvc = trim((string) ($destVolume->driverOptions['service'] ?? ''));
            if ($srcSvc !== '' && $srcSvc === $dstSvc) {
                $srcPrefix = $this->normalizeFlysystemServicePrefix($sourceVolume);
                $dstPrefix = $this->normalizeFlysystemServicePrefix($destVolume);
                $physOld = $srcPrefix === '' ? $cleanOld : ($cleanOld === '' ? $srcPrefix : $srcPrefix . '/' . $cleanOld);
                $physNew = $dstPrefix === '' ? $cleanNew : ($cleanNew === '' ? $dstPrefix : $dstPrefix . '/' . $cleanNew);
                foreach ($targetVolumes as $targetVol) {
                    if (strtolower($targetVol->driver) !== 'flysystemservice') {
                        continue;
                    }
                    if (trim((string) ($targetVol->driverOptions['service'] ?? '')) !== $srcSvc) {
                        continue;
                    }
                    $targetPrefix = $this->normalizeFlysystemServicePrefix($targetVol);
                    $relOld = $this->translatePathIntoPrefix($physOld, $targetPrefix);
                    $relNew = $this->translatePathIntoPrefix($physNew, $targetPrefix);
                    if ($relOld !== null && $relNew !== null) {
                        $addPair(
                            $this->buildCanonicalKey($targetVol, $relOld, $targetBasePath),
                            $this->buildCanonicalKey($targetVol, $relNew, $targetBasePath),
                        );
                    }
                }
            }
        }

        $addPair(
            $this->buildCanonicalKey($sourceVolume, $cleanOld, $targetBasePath),
            $this->buildCanonicalKey($destVolume, $cleanNew, $targetBasePath),
        );

        return $pairs;
    }

    /**
     * Performs 1-to-1 Unicode simple lowercase folding (`MB_CASE_LOWER_SIMPLE`) so Windows NTFS
     * and macOS APFS case-insensitive path comparisons match `İ` (`U+0130`) with `i` (`U+0069`)
     * without appending `U+0307` combining dot above.
     */
    public static function foldCaseInsensitivePath(string $path): string
    {
        return mb_convert_case($path, MB_CASE_LOWER_SIMPLE, 'UTF-8');
    }

    /**
     * Resolves and memoizes the canonical volume root prefix once outside directory/tree loops.
     */
    public function resolveRootPrefix(VolumeConfig $volume, string $basePath = ''): string
    {
        return $this->resolveVolumeRootPrefix($volume, $basePath);
    }

    /**
     * Combines a pre-resolved canonical root prefix with an already-normalized relative path
     * without re-running `normalize()` or `resolveVolumeRootPrefix()` inside hot loops.
     */
    public static function joinCanonicalRoot(string $rootPrefix, string $normalizedRelative): string
    {
        if ($normalizedRelative === '') {
            return $rootPrefix;
        }
        if ($rootPrefix === '') {
            return $normalizedRelative;
        }

        return str_ends_with($rootPrefix, '::')
            ? $rootPrefix . $normalizedRelative
            : $rootPrefix . '/' . $normalizedRelative;
    }

    private function resolveVolumeRootPrefix(VolumeConfig $volume, string $basePath): string
    {
        $bucket = is_string($volume->driverOptions['bucket'] ?? null) ? trim($volume->driverOptions['bucket']) : '';
        $endpoint = is_string($volume->driverOptions['endpoint'] ?? null) ? $volume->driverOptions['endpoint'] : '';
        $prefix = is_string($volume->driverOptions['prefix'] ?? null) ? $volume->driverOptions['prefix'] : '';
        $service = is_string($volume->driverOptions['service'] ?? null) ? trim($volume->driverOptions['service']) : '';
        $scopeBase = $volume->scopeBasePath ?? '';
        $scopeSub = $volume->userScopeSubpath ?? '';
        $cacheKey = $volume->driver . "\0" . $volume->name . "\0" . ($volume->path ?? '') . "\0" . $scopeBase . "\0" . $scopeSub . "\0" . $bucket . "\0" . $endpoint . "\0" . $prefix . "\0" . $service . "\0" . $basePath;

        if (isset($this->volumeRootPrefixCache[$cacheKey])) {
            return $this->volumeRootPrefixCache[$cacheKey];
        }

        if ($volume->driver === 'AwsS3') {
            $resolvedBucket = $bucket !== '' ? $bucket : $volume->name;
            $normEndpoint = $endpoint !== '' ? self::normalizeS3Endpoint($endpoint) : '';
            $bucketScope = $normEndpoint !== '' ? substr(md5($normEndpoint), 0, 8) . ':' . $resolvedBucket : $resolvedBucket;
            $cleanPrefix = $prefix !== '' ? $this->normalize($prefix) : '';
            $resolved = UnicodeHelper::toNfc($cleanPrefix === '' ? sprintf('s3::%s', $bucketScope) : sprintf('s3::%s/%s', $bucketScope, $cleanPrefix));
        } elseif ($volume->driver === 'LocalFileSystem' && $volume->path !== null) {
            if ($scopeBase !== '' && $scopeSub !== '') {
                $baseRel = $this->computeRelativeToBase(UnicodeHelper::toNfc($scopeBase), UnicodeHelper::toNfc($basePath));
                $cleanSub = $this->normalize($scopeSub);
                $relativeToBase = $baseRel === '' ? $cleanSub : ($cleanSub === '' ? $baseRel : $baseRel . '/' . $cleanSub);
            } else {
                $relativeToBase = $this->computeRelativeToBase(UnicodeHelper::toNfc($volume->path), UnicodeHelper::toNfc($basePath));
            }
            $resolved = UnicodeHelper::toNfc($relativeToBase === '' ? 'local::' : 'local::' . $relativeToBase);
        } elseif ($volume->driver === 'FlysystemService' && $service !== '') {
            $serviceScope = substr(hash('sha256', $service), 0, 12);
            $cleanPrefix = $prefix !== '' ? $this->normalize($prefix) : '';
            $base = sprintf('flysystemservice::%s:%s', $serviceScope, $volume->name);
            $resolved = UnicodeHelper::toNfc($cleanPrefix === '' ? $base : $base . '/' . $cleanPrefix);
        } else {
            $resolved = UnicodeHelper::toNfc(sprintf('%s::%s', strtolower($volume->driver), $volume->name));
        }

        if (count($this->volumeRootPrefixCache) >= 256) {
            $this->volumeRootPrefixCache = array_slice($this->volumeRootPrefixCache, -128, null, true);
        }

        return $this->volumeRootPrefixCache[$cacheKey] = $resolved;
    }

    private function assertSafeRawPath(string $path, bool $isAscii = false): void
    {
        if ($isAscii) {
            if (strlen($path) > self::MAX_PATH_LENGTH) {
                throw new InvalidPathException('Path exceeds maximum allowed length.', 'errors.path_too_long');
            }
        } else {
            if (!mb_check_encoding($path, 'UTF-8')) {
                throw new InvalidPathException('Invalid UTF-8 byte sequence in file path.', 'errors.path_control_chars');
            }

            if (strlen($path) > self::MAX_PATH_BYTES || mb_strlen($path, 'UTF-8') > self::MAX_PATH_LENGTH) {
                throw new InvalidPathException('Path exceeds maximum allowed length.', 'errors.path_too_long');
            }

            // Block ASCII/C1 control characters, null bytes, line separators, and BiDi override/isolate spoofing chars
            if (UnicodeHelper::hasForbiddenControls($path)) {
                throw new InvalidPathException('Control characters and null bytes are not allowed in file paths.', 'errors.path_control_chars');
            }
        }

        if (str_contains($path, ':')) {
            $ltrimmed = ltrim($path);
            if (preg_match('#^[a-zA-Z]+://#', $ltrimmed) === 1) {
                throw new InvalidPathException('Stream wrappers and schemes are not allowed in paths.', 'errors.path_schemes_forbidden');
            }

            if (preg_match('#^[a-zA-Z]:#', $ltrimmed) === 1) {
                throw new InvalidPathException('Absolute drive paths are not allowed.', 'errors.path_drive_forbidden');
            }
        }
    }

    private function assertSafeAsciiSegment(string $segment): void
    {
        $len = strlen($segment);
        if ($len > 255) {
            throw new InvalidPathException('Path segment exceeds maximum filesystem length (255 bytes).', 'errors.path_too_long');
        }

        if (strpbrk($segment, ':<>"|?*\\/') !== false) {
            throw new InvalidPathException('Illegal filesystem characters (e.g. ":", "<", ">", "|", "?", "*") are not allowed in paths.', 'errors.path_control_chars');
        }

        if ($segment === '..' || ($len >= 2 && strspn($segment, '.') === $len)) {
            throw new InvalidPathException('Path traversal ("..") is not allowed.', 'errors.path_traversal');
        }

        if ($segment[$len - 1] === '.' && $segment !== '.') {
            throw new InvalidPathException('Path segments ending with a dot are not allowed.', 'errors.path_trailing_dot');
        }

        if ($segment[0] === ' ' || $segment[$len - 1] === ' ') {
            throw new InvalidPathException('Invisible or trailing dot/space characters are not allowed in path segments.', 'errors.path_trailing_dot');
        }

        $hasSpace = str_contains($segment, ' ');
        $skeleton = $hasSpace ? str_replace(' ', '', $segment) : $segment;
        $skelLen = strlen($skeleton);
        if ($skeleton === '' || $skeleton === '.' || $skeleton === '..' || ($skelLen >= 2 && strspn($skeleton, '.') === $skelLen)) {
            throw new InvalidPathException('Invisible or spoofed traversal path segment is not allowed.', 'errors.path_traversal');
        }

        $firstPart = strtolower(explode('.', $segment, 2)[0]);
        $skeletonFirstPart = $hasSpace ? strtolower(explode('.', $skeleton, 2)[0]) : $firstPart;
        if (isset(self::WINDOWS_RESERVED_MAP[$firstPart]) || isset(self::WINDOWS_RESERVED_MAP[$skeletonFirstPart])) {
            throw new InvalidPathException(sprintf('Reserved system name "%s" is not allowed in path.', $segment), 'errors.path_reserved_name', ['%name%' => $segment]);
        }
    }

    private function assertSafeSegment(string $segment): void
    {
        if (strlen($segment) > 255) {
            throw new InvalidPathException('Path segment exceeds maximum filesystem length (255 bytes).', 'errors.path_too_long');
        }

        $nfkc = UnicodeHelper::toNfkc($segment);
        if (
            preg_match('/[:<>"|?*]/', $segment) === 1
            || preg_match('/[:<>"|?*]/', $nfkc) === 1
            || preg_match('/[\x{FF0F}\x{2215}\x{2044}\x{FF3C}]/u', $segment) === 1
            || str_contains($nfkc, '/')
            || str_contains($nfkc, '\\')
        ) {
            throw new InvalidPathException('Illegal filesystem characters (e.g. ":", "<", ">", "|", "?", "*") are not allowed in paths.', 'errors.path_control_chars');
        }

        if ($segment === '..' || str_contains($segment, '..')) {
            if ($segment === '..' || preg_match('/^\.{2,}$/', $segment) === 1) {
                throw new InvalidPathException('Path traversal ("..") is not allowed.', 'errors.path_traversal');
            }
        }

        if (str_ends_with($segment, '.') && $segment !== '.') {
            throw new InvalidPathException('Path segments ending with a dot are not allowed.', 'errors.path_trailing_dot');
        }

        if (UnicodeHelper::hasEdgeInvisibleOrTrailingDot($segment)) {
            throw new InvalidPathException('Invisible or trailing dot/space characters are not allowed in path segments.', 'errors.path_trailing_dot');
        }

        $skeleton = UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton($nfkc));
        if ($skeleton === '' || $skeleton === '.' || $skeleton === '..' || preg_match('/^\.{2,}$/', $skeleton) === 1) {
            throw new InvalidPathException('Invisible or spoofed traversal path segment is not allowed.', 'errors.path_traversal');
        }

        $firstPart = strtolower(explode('.', UnicodeHelper::foldDotEquivalents($segment), 2)[0]);
        $skeletonFirstPart = strtolower(explode('.', $skeleton, 2)[0]);
        if (isset(self::WINDOWS_RESERVED_MAP[$firstPart]) || isset(self::WINDOWS_RESERVED_MAP[$skeletonFirstPart])) {
            throw new InvalidPathException(sprintf('Reserved system name "%s" is not allowed in path.', $segment), 'errors.path_reserved_name', ['%name%' => $segment]);
        }
    }

    private function computeRelativeToBase(string $volumePath, string $basePath): string
    {
        $cleanVolume = $this->canonicalizePhysicalPath($volumePath);
        $cleanBase = $this->canonicalizePhysicalPath($basePath);
        $isCaseInsensitive = DIRECTORY_SEPARATOR === '\\'
            || preg_match('/^[a-zA-Z]:(?:\/|$)/', $cleanVolume) === 1
            || preg_match('/^[a-zA-Z]:(?:\/|$)/', $cleanBase) === 1;

        $cmpVolume = $isCaseInsensitive ? self::foldCaseInsensitivePath($cleanVolume) : $cleanVolume;
        $cmpBase = $isCaseInsensitive ? self::foldCaseInsensitivePath($cleanBase) : $cleanBase;

        $basePrefix = $cmpBase === '/' ? '/' : $cmpBase . '/';
        if ($cmpBase !== '' && ($cmpVolume === $cmpBase || str_starts_with($cmpVolume, $basePrefix))) {
            if ($cmpVolume === $cmpBase) {
                return '';
            }
            $volTrimmed = trim($cleanVolume, '/');
            $baseTrimmed = trim($cleanBase, '/');
            $volSegs = $volTrimmed === '' ? [] : explode('/', $volTrimmed);
            $baseSegs = $baseTrimmed === '' ? [] : explode('/', $baseTrimmed);

            return implode('/', array_slice($volSegs, count($baseSegs)));
        }

        $base = self::basenameUtf8($cleanVolume);
        $disambiguator = '@ext_' . substr(md5($cmpVolume), 0, 8);
        if ($base === '' || preg_match('/^[a-zA-Z]:$/', $base) === 1) {
            return $disambiguator;
        }
        $safeBase = UnicodeHelper::trimEdgeInvisiblesAndDots($base);
        if ($safeBase === '') {
            return $disambiguator;
        }

        return $disambiguator . '/' . $safeBase;
    }

    private function canonicalizePhysicalPath(string $path): string
    {
        if (isset($this->canonicalPhysicalPathCache[$path])) {
            return $this->canonicalPhysicalPathCache[$path];
        }

        $rawSlashed = str_replace('\\', '/', $path);
        if ($rawSlashed !== '' && preg_match('#^/+$#', $rawSlashed) === 1) {
            return $this->storeCanonicalPhysicalPath($path, '/');
        }
        $slashed = $this->normalizeDriveLetter(rtrim($rawSlashed, '/'));
        if ($slashed === '') {
            return $this->storeCanonicalPhysicalPath($path, '');
        }

        $prefix = '';
        $rest = $slashed;
        if (preg_match('/^([a-z]:)(?:\/(.*))?$/i', $slashed, $m) === 1) {
            $prefix = $m[1];
            $rest = $m[2] ?? '';
        } elseif (str_starts_with($slashed, '//')) {
            $prefix = '//';
            $rest = substr($slashed, 2);
        } elseif (str_starts_with($slashed, '/')) {
            $prefix = '/';
            $rest = substr($slashed, 1);
        }

        $stack = [];
        foreach (explode('/', $rest) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($stack !== [] && end($stack) !== '..') {
                    array_pop($stack);
                } elseif ($prefix === '') {
                    $stack[] = '..';
                }
                continue;
            }
            $stack[] = $part;
        }

        $joined = implode('/', $stack);
        if ($prefix === '') {
            $resolved = $joined;
        } elseif ($joined === '') {
            $resolved = $prefix;
        } else {
            $resolved = str_ends_with($prefix, '/') ? $prefix . $joined : $prefix . '/' . $joined;
        }

        return $this->storeCanonicalPhysicalPath($path, $resolved);
    }

    private function storeCanonicalPhysicalPath(string $rawPath, string $resolved): string
    {
        if (count($this->canonicalPhysicalPathCache) >= 256) {
            $this->canonicalPhysicalPathCache = [];
        }
        $this->canonicalPhysicalPathCache[$rawPath] = $resolved;

        return $resolved;
    }

    private function relativePathInsideRoot(string $cleanPhysicalPath, string $rootPath): ?string
    {
        $cleanRoot = $this->canonicalizePhysicalPath($rootPath);
        if ($cleanRoot === '' || $cleanPhysicalPath === '') {
            return null;
        }
        $isCaseInsensitive = DIRECTORY_SEPARATOR === '\\'
            || preg_match('/^[a-zA-Z]:(?:\/|$)/', $cleanPhysicalPath) === 1
            || preg_match('/^[a-zA-Z]:(?:\/|$)/', $cleanRoot) === 1;
        $cmpPath = $isCaseInsensitive ? self::foldCaseInsensitivePath($cleanPhysicalPath) : $cleanPhysicalPath;
        $cmpRoot = $isCaseInsensitive ? self::foldCaseInsensitivePath($cleanRoot) : $cleanRoot;

        if ($cmpPath === $cmpRoot) {
            return '';
        }
        $rootPrefix = $cmpRoot === '/' ? '/' : $cmpRoot . '/';
        if (!str_starts_with($cmpPath, $rootPrefix)) {
            return null;
        }

        $pathTrimmed = trim($cleanPhysicalPath, '/');
        $rootTrimmed = trim($cleanRoot, '/');
        $pathSegs = $pathTrimmed === '' ? [] : explode('/', $pathTrimmed);
        $rootSegs = $rootTrimmed === '' ? [] : explode('/', $rootTrimmed);

        return implode('/', array_slice($pathSegs, count($rootSegs)));
    }

    /**
     * Resolves a verified local file path strictly confined under `$volumeRoot`, rejecting both
     * leaf and intermediate ancestor symlinks/junctions inside the volume root so fast-path readers
     * can never bypass `ConfinedLocalFilesystemAdapter` or traverse into sibling restricted folders.
     */
    public static function resolveConfinedLocalFile(string $volumeRoot, string $cleanPath, ?string $resolvedRootReal = null): ?string
    {
        return self::resolveConfinedLocalNode($volumeRoot, $cleanPath, false, $resolvedRootReal);
    }

    /**
     * Resolves a verified local directory path strictly confined under `$volumeRoot`, rejecting
     * leaf and intermediate ancestor symlinks/junctions inside the volume root.
     */
    public static function resolveConfinedLocalDirectory(string $volumeRoot, string $cleanDir = '', ?string $resolvedRootReal = null): ?string
    {
        return self::resolveConfinedLocalNode($volumeRoot, $cleanDir, true, $resolvedRootReal);
    }

    private static function resolveConfinedLocalNode(
        string $volumeRoot,
        string $cleanPath,
        bool $expectDir,
        ?string $resolvedRootReal = null,
    ): ?string {
        if ($volumeRoot === '' || str_contains($volumeRoot, "\0") || str_contains($cleanPath, "\0")) {
            return null;
        }

        $rootReal = ($resolvedRootReal !== null && $resolvedRootReal !== '' && !str_contains($resolvedRootReal, "\0"))
            ? $resolvedRootReal
            : @realpath($volumeRoot);
        if (!is_string($rootReal)) {
            return null;
        }

        $normalizedClean = trim(str_replace('\\', '/', $cleanPath), '/');
        if ($normalizedClean === '') {
            return $expectDir && is_dir($rootReal) ? $rootReal : null;
        }

        $segments = explode('/', $normalizedClean);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        $rootClean = rtrim($rootReal, '/\\');
        $rootPrefix = $rootClean . DIRECTORY_SEPARATOR;
        $abs = $rootPrefix . implode(DIRECTORY_SEPARATOR, $segments);
        if (is_link($abs)) {
            return null;
        }

        $targetReal = @realpath($abs);
        if (!is_string($targetReal)) {
            return null;
        }

        if ($expectDir ? !is_dir($targetReal) : !is_file($targetReal)) {
            return null;
        }

        $isDarwin = \PHP_OS_FAMILY === 'Darwin';
        $isCaseInsensitive = \PHP_OS_FAMILY === 'Windows' || $isDarwin;
        $targetNorm = $isDarwin ? UnicodeHelper::toNfc($targetReal) : $targetReal;
        $prefixNorm = $isDarwin ? UnicodeHelper::toNfc($rootPrefix) : $rootPrefix;
        $cmpTarget = $isCaseInsensitive ? self::foldCaseInsensitivePath($targetNorm) : $targetNorm;
        $cmpPrefix = $isCaseInsensitive ? self::foldCaseInsensitivePath($prefixNorm) : $prefixNorm;
        if (!str_starts_with($cmpTarget, $cmpPrefix)) {
            return null;
        }

        // On Windows, comparing UTF-8 case-folded `$targetReal === $abs` also rejects NTFS directory
        // junctions inside `$rootReal` where `is_link()` returns false while `realpath()` redirects.
        if (\PHP_OS_FAMILY === 'Windows') {
            $winTarget = self::foldCaseInsensitivePath(str_replace('/', '\\', $targetReal));
            $winPrefix = self::foldCaseInsensitivePath(str_replace('/', '\\', $rootPrefix));
            $winAbs = self::foldCaseInsensitivePath(str_replace('/', '\\', $abs));

            return str_starts_with($winTarget, $winPrefix) && $winTarget === $winAbs ? $targetReal : null;
        }

        // On case-sensitive POSIX systems, `$targetReal === $abs` proves no ancestor segment inside
        // `$rootReal` is a symlink in zero extra syscalls. Otherwise verify each intermediate segment.
        if (DIRECTORY_SEPARATOR === '/' && !$isDarwin && $targetReal === $abs) {
            return $targetReal;
        }

        $cursor = $rootClean;
        foreach ($segments as $segment) {
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($cursor)) {
                return null;
            }
        }

        return $targetReal;
    }

    private function normalizeDriveLetter(string $path): string
    {
        if (preg_match('/^[A-Z]:(?=\/|$)/', $path) === 1) {
            return strtolower($path[0]) . substr($path, 1);
        }

        return $path;
    }

    public static function buildCanonicalChildPrefix(string $canonicalPrefix): string
    {
        return str_ends_with($canonicalPrefix, '::') ? $canonicalPrefix : $canonicalPrefix . '/';
    }

    /**
     * Extracts all query values whose raw or URL-decoded (including PHP `parse_str` leading-space-stripped)
     * parameter name is `path`, catching `%70ath`, `%20path`, `+path`, and HPP duplicates.
     * Returns `null` when array syntax (`path[]=...` / `+path[0]=...`) or non-string HPP mangling is encountered.
     *
     * @return ?list<string>
     */
    public static function extractQueryPathValues(string $rawQuery): ?array
    {
        if ($rawQuery === '') {
            return [];
        }

        $hasMangleChars = str_contains($rawQuery, '%')
            || str_contains($rawQuery, '+')
            || str_contains($rawQuery, '[')
            || str_contains($rawQuery, ' ')
            || str_contains($rawQuery, '.')
            || str_contains($rawQuery, "\0");
        if (!$hasMangleChars && stripos($rawQuery, 'path') === false) {
            return [];
        }

        $values = [];
        foreach (explode('&', $rawQuery) as $pair) {
            if ($pair === '') {
                continue;
            }
            $kv = explode('=', $pair, 2);
            $rawKey = $kv[0];
            if (!$hasMangleChars) {
                if (strtolower($rawKey) === 'path') {
                    $values[] = $kv[1] ?? '';
                }
                continue;
            }
            $decodedOnce = rawurldecode(str_replace('+', ' ', $rawKey));
            $decodedTwice = rawurldecode($decodedOnce);
            foreach ([$rawKey, $decodedOnce, $decodedTwice] as $candKey) {
                $trimmedLower = strtolower(ltrim($candKey, " \t\n\r\0\x0B"));
                if (str_starts_with($trimmedLower, 'path[')) {
                    return null;
                }
                $nulPos = strpos($trimmedLower, "\0");
                if ($nulPos !== false) {
                    $beforeNul = substr($trimmedLower, 0, $nulPos);
                    if ($beforeNul === 'path' || str_starts_with($beforeNul, 'path[')) {
                        return null;
                    }
                }
            }
            $canonicalKey = strtolower(ltrim($decodedOnce, " \t\n\r\0\x0B"));
            $canonicalTwice = strtolower(ltrim($decodedTwice, " \t\n\r\0\x0B"));
            if ($rawKey === 'path' || $canonicalKey === 'path' || $canonicalTwice === 'path') {
                $values[] = $kv[1] ?? '';
            }
        }

        if ($hasMangleChars) {
            parse_str($rawQuery, $parsed);
            if (array_key_exists('path', $parsed)) {
                if (!is_string($parsed['path'])) {
                    return null;
                }
                if ($values === []) {
                    $values[] = $parsed['path'];
                } else {
                    $lastExtracted = rawurldecode(str_replace('+', ' ', $values[count($values) - 1]));
                    if ($parsed['path'] !== $lastExtracted) {
                        return null;
                    }
                }
            }
        }

        return $values;
    }

    private function normalizeFlysystemServicePrefix(VolumeConfig $volume): string
    {
        $raw = is_string($volume->driverOptions['prefix'] ?? null) ? $volume->driverOptions['prefix'] : '';

        return $raw !== '' ? $this->normalize($raw) : '';
    }

    private function translatePathIntoPrefix(string $physicalPath, string $targetPrefix): ?string
    {
        if ($targetPrefix === '') {
            return $physicalPath;
        }
        if ($physicalPath === $targetPrefix) {
            return '';
        }
        if (str_starts_with($physicalPath, $targetPrefix . '/')) {
            return substr($physicalPath, strlen($targetPrefix) + 1);
        }

        return null;
    }
}
