<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\ManagedLocalScanner;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use SplMinHeap;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Enforces optional per-profile storage quotas (e.g. "500M", "2G") across local & cloud volumes
 * and provides cached detailed storage breakdowns (by file category, top folders, largest files & trash).
 */
final class StorageQuotaChecker implements ResetInterface
{
    public const string QUOTA_CACHE_KEY = '__quota__';
    public const string QUOTA_DETAIL_CACHE_KEY = '__quota_detail__';
    private const int MAX_SCANNED_ITEMS = 25000;
    private const int TOP_LIST_LIMIT = 6;

    private const array EXTENSION_CATEGORY_MAP = [
        'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image', 'gif' => 'image', 'webp' => 'image',
        'avif' => 'image', 'svg' => 'image', 'bmp' => 'image', 'ico' => 'image',
        'mp4' => 'video', 'webm' => 'video', 'mov' => 'video', 'avi' => 'video', 'mkv' => 'video',
        'm4v' => 'video', 'mp3' => 'video', 'wav' => 'video', 'ogg' => 'video', 'flac' => 'video', 'm4a' => 'video',
        'pdf' => 'doc', 'doc' => 'doc', 'docx' => 'doc', 'xls' => 'doc', 'xlsx' => 'doc', 'csv' => 'doc',
        'ppt' => 'doc', 'pptx' => 'doc', 'txt' => 'doc', 'md' => 'doc', 'rtf' => 'doc', 'odt' => 'doc',
        'ods' => 'doc', 'json' => 'doc', 'xml' => 'doc', 'yaml' => 'doc', 'yml' => 'doc',
        'zip' => 'archive', 'rar' => 'archive', '7z' => 'archive', 'tar' => 'archive', 'gz' => 'archive',
        'bz2' => 'archive', 'xz' => 'archive',
    ];

    /**
     * Re-entrancy reference counters keyed by physical lock path so nested writes within the
     * same PHP process (e.g. an event listener reacting to FileUploadedEvent) never self-deadlock.
     *
     * @var array<string, int>
     */
    private static array $heldLocks = [];

    /**
     * @var array<string, int>
     */
    private static array $heldSharedVolumeLocks = [];

    private readonly FileManagerAuthorizer $authorizer;

    /**
     * Tracks canonical paths whose quota delta was already applied in-place during this request
     * so CacheInvalidationListener does not wipe the freshly updated `__quota__` cache entry.
     *
     * @var array<string, bool>
     */
    private array $adjustedEventCanonicals = [];

    public function __construct(
        private readonly VolumeRegistry $volumeRegistry,
        private readonly PathNormalizer $pathNormalizer,
        private readonly DirectoryCacheManager $cacheManager,
        private readonly FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        ?AuthorizationCheckerInterface $authChecker = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function reset(): void
    {
        $this->authorizer->reset();
        $this->adjustedEventCanonicals = [];
    }

    public function assertHasQuota(ProfileConfig $profile, ?string $volumeName, int $incomingBytes, ?VolumeConfig $resolvedVolume = null): void
    {
        $maxBytes = ByteSizeParser::parse($profile->storageQuota);
        if ($maxBytes <= 0) {
            return;
        }

        $safeIncoming = max(0, $incomingBytes);
        $usage = $this->getUsedBytesState($profile, $volumeName, $resolvedVolume);
        if ($usage['capped'] || $usage['bytes'] > $maxBytes || $safeIncoming > ($maxBytes - $usage['bytes'])) {
            $limitLabel = $profile->storageQuota ?? $this->formatBytes($maxBytes);

            throw new UploadValidationException(sprintf('Storage quota exceeded (limit: %s).', $limitLabel), 'errors.storage_quota_exceeded', ['%limit%' => $limitLabel]);
        }
    }

    /**
     * Checks quota (failing closed on capped scans or already-exceeded volumes) and returns the summary
     * from a single volume scan, avoiding duplicate scans inside exclusive archive-extraction locks.
     *
     * @return array{
     *     enabled: bool,
     *     usedBytes: int,
     *     maxBytes: int,
     *     remainingBytes: int,
     *     percent: float,
     *     usedFormatted: string,
     *     maxFormatted: string,
     *     remainingFormatted: string
     * }
     */
    public function assertAndGetQuotaSummary(ProfileConfig $profile, ?string $volumeName = null, int $incomingBytes = 0, ?VolumeConfig $resolvedVolume = null): array
    {
        $maxBytes = ByteSizeParser::parse($profile->storageQuota);
        if ($maxBytes <= 0) {
            return $this->buildSummaryFromUsedBytes($profile, 0);
        }

        $safeIncoming = max(0, $incomingBytes);
        $usage = $this->getUsedBytesState($profile, $volumeName, $resolvedVolume);
        if ($usage['capped'] || $usage['bytes'] > $maxBytes || $safeIncoming > ($maxBytes - $usage['bytes'])) {
            $limitLabel = $profile->storageQuota ?? $this->formatBytes($maxBytes);

            throw new UploadValidationException(sprintf('Storage quota exceeded (limit: %s).', $limitLabel), 'errors.storage_quota_exceeded', ['%limit%' => $limitLabel]);
        }

        return $this->buildSummaryFromUsedBytes($profile, $usage['bytes']);
    }

    /**
     * Serializes quota-checked write operations per physical volume root when `storage_quota` is active
     * so parallel uploads, archive extractions, copies, or image edits cannot bypass the quota via TOCTOU.
     * When `storage_quota` is disabled and `$forceLock` is used only to prevent filename collisions,
     * callers may pass `$collisionScope` (target directory) so parallel writes to distinct folders do not serialize.
     * Re-entrant within the same PHP process and fail-closed if the OS lock cannot be acquired.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function withQuotaLock(
        ProfileConfig $profile,
        ?string $volumeName,
        callable $callback,
        bool $forceLock = false,
        ?string $collisionScope = null,
        ?VolumeConfig $resolvedVolume = null,
    ): mixed {
        $maxQuotaBytes = ByteSizeParser::parse($profile->storageQuota);
        if (!$forceLock && $maxQuotaBytes <= 0) {
            return $callback();
        }

        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $volumeScope = $this->resolvePhysicalLockScope($profile, $volume);
        $isDirScoped = $maxQuotaBytes <= 0 && $collisionScope !== null;

        if ($isDirScoped) {
            $cleanScope = trim($collisionScope, '/');
            $dirScope = $this->resolvePhysicalDirLockScope($profile, $volume, $cleanScope);
            // Bounded 256-stripe directory lock pool prevents unbounded /tmp inode accumulation.
            $dirLockKey = 'dir_' . substr(hash('sha256', $dirScope), 0, 2);
            $volumeLockKeys = $this->collectOverlappingVolumeLockKeys($profile, $volumeScope, $dirScope);

            return $this->withSharedVolumeLocks(
                $volumeLockKeys,
                fn (): mixed => $this->withExclusiveLockFile($dirLockKey, $callback),
            );
        }

        $lockPlan = $this->collectHierarchicalVolumeLockPlan($profile, $volumeScope);

        return $this->withHierarchicalVolumeLocks($lockPlan, $callback);
    }

    /**
     * @param list<array{key: string, mode: 'ex'|'sh'}> $lockPlan
     * @param callable(): T                             $callback
     *
     * @template T
     *
     * @return T
     */
    private function withHierarchicalVolumeLocks(array $lockPlan, callable $callback): mixed
    {
        $runner = $callback;
        foreach (array_reverse($lockPlan) as $step) {
            $next = $runner;
            $key = $step['key'];
            $runner = $step['mode'] === 'sh'
                ? fn (): mixed => $this->withSharedVolumeLock($key, $next)
                : fn (): mixed => $this->withExclusiveVolumeLock($key, $next);
        }

        return $runner();
    }

    /**
     * @param list<string>  $volumeLockKeys
     * @param callable(): T $callback
     *
     * @template T
     *
     * @return T
     */
    private function withSharedVolumeLocks(array $volumeLockKeys, callable $callback): mixed
    {
        $runner = $callback;
        foreach (array_reverse($volumeLockKeys) as $lockKey) {
            $next = $runner;
            $runner = fn (): mixed => $this->withSharedVolumeLock($lockKey, $next);
        }

        return $runner();
    }

    /**
     * Acquires an OS-level shared lock (`LOCK_SH`) on a physical volume lock when running
     * a directory-scoped operation, allowing distinct directories to run in parallel while
     * serializing cleanly against volume-wide exclusive writers (`ZipArchiveService`, strict dupes, quota profiles).
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withSharedVolumeLock(string $volumeLockKey, callable $callback): mixed
    {
        if ((self::$heldLocks[$volumeLockKey] ?? 0) > 0) {
            return $callback();
        }

        if ((self::$heldSharedVolumeLocks[$volumeLockKey] ?? 0) > 0) {
            ++self::$heldSharedVolumeLocks[$volumeLockKey];
            try {
                return $callback();
            } finally {
                --self::$heldSharedVolumeLocks[$volumeLockKey];
            }
        }

        $lockPath = $this->resolvePrivateLockFilePath($volumeLockKey);
        $lockFp = @fopen($lockPath, 'c+');
        if ($lockFp === false || !@flock($lockFp, LOCK_SH)) {
            if (is_resource($lockFp)) {
                fclose($lockFp);
            }

            throw new FileManagerException('Unable to acquire shared storage volume lock.', 'errors.action_failed');
        }

        self::$heldSharedVolumeLocks[$volumeLockKey] = 1;
        try {
            return $callback();
        } finally {
            unset(self::$heldSharedVolumeLocks[$volumeLockKey]);
            @flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withExclusiveVolumeLock(string $volumeLockKey, callable $callback): mixed
    {
        if ((self::$heldSharedVolumeLocks[$volumeLockKey] ?? 0) > 0 && (self::$heldLocks[$volumeLockKey] ?? 0) === 0) {
            // flock() cannot atomically upgrade LOCK_SH -> LOCK_EX across processes without releasing; fail closed to avoid AB-BA deadlocks.
            throw new FileManagerException('Cannot acquire volume-wide exclusive lock while holding a directory-scoped lock.', 'errors.action_failed');
        }

        return $this->withExclusiveLockFile($volumeLockKey, $callback);
    }

    /**
     * Builds a deadlock-free hierarchical lock plan for volume-wide writes:
     * strict ancestor volumes take `LOCK_SH` (allowing isolated `user_scope` tenants to run in parallel),
     * while the target volume and any strict descendant volumes take `LOCK_EX` (serializing unscoped
     * admin writes cleanly against in-flight tenant operations). Locks are ordered globally by key.
     *
     * @return list<array{key: string, mode: 'ex'|'sh'}>
     */
    private function collectHierarchicalVolumeLockPlan(ProfileConfig $profile, string $lockScope): array
    {
        /** @var array<string, 'ex'|'sh'> $byKey */
        $byKey = [];
        $register = static function (array &$map, string $key, string $mode): void {
            if (!isset($map[$key]) || $mode === 'ex') {
                $map[$key] = $mode;
            }
        };

        $selfKey = 'quota_' . substr(hash('sha256', $lockScope), 0, 3);
        $register($byKey, $selfKey, 'ex');

        foreach ($this->volumeRegistry->getAllResolvedVolumes() as $candidateVolume) {
            $otherScope = $this->resolvePhysicalLockScope($profile, $candidateVolume);
            if ($otherScope === $lockScope) {
                continue;
            }
            $otherKey = 'quota_' . substr(hash('sha256', $otherScope), 0, 3);
            if ($this->isPhysicalScopeAncestorOrEqual($otherScope, $lockScope)) {
                $register($byKey, $otherKey, 'sh');
            } elseif ($this->isPhysicalScopeAncestorOrEqual($lockScope, $otherScope)) {
                $register($byKey, $otherKey, 'ex');
            }
        }

        ksort($byKey, SORT_STRING);
        $plan = [];
        foreach ($byKey as $key => $mode) {
            $plan[] = ['key' => $key, 'mode' => $mode];
        }

        return $plan;
    }

    /**
     * @return list<string>
     */
    private function collectOverlappingVolumeLockKeys(
        ProfileConfig $profile,
        string $lockScope,
        ?string $dirScope,
    ): array {
        $keys = ['quota_' . substr(hash('sha256', $lockScope), 0, 3)];

        foreach ($this->volumeRegistry->getAllResolvedVolumes() as $candidateVolume) {
            $otherScope = $this->resolvePhysicalLockScope($profile, $candidateVolume);
            if ($otherScope === $lockScope) {
                continue;
            }
            $overlaps = $dirScope !== null
                ? $this->isPhysicalScopeAncestorOrEqual($otherScope, $dirScope)
                : ($this->isPhysicalScopeAncestorOrEqual($otherScope, $lockScope) || $this->isPhysicalScopeAncestorOrEqual($lockScope, $otherScope));
            if ($overlaps) {
                $keys[] = 'quota_' . substr(hash('sha256', $otherScope), 0, 3);
            }
        }

        if ($dirScope !== null && $this->volumeRegistry->hasDynamicOrUserScopedProfiles()) {
            $this->appendIntermediateQuotaLockKeys($lockScope, $dirScope, $keys);
        }

        $unique = array_values(array_unique($keys));
        sort($unique, SORT_STRING);

        return $unique;
    }

    /**
     * Adds `quota_*` lock keys for every intermediate physical scope between `$rootScope` and `$dirScope`
     * so unscoped admin directory-scoped writes acquire `LOCK_SH` on any nested `user_scope` / dynamic
     * tenant root and serialize cleanly against that tenant's exclusive quota/zip/dedup lock.
     *
     * @param list<string> $keys
     */
    private function appendIntermediateQuotaLockKeys(string $rootScope, string $dirScope, array &$keys): void
    {
        if ($rootScope === $dirScope || !$this->isPhysicalScopeAncestorOrEqual($rootScope, $dirScope)) {
            return;
        }

        $basePrefix = '';
        $tail = '';
        if (str_starts_with($rootScope, 'local|') && str_starts_with($dirScope, 'local|')) {
            $rootPath = substr($rootScope, 6);
            $dirPath = substr($dirScope, 6);
            $basePrefix = 'local|' . ($rootPath === '' ? '/' : $rootPath);
            $tail = ltrim(substr($dirPath, strlen($rootPath)), '/');
        } elseif (str_starts_with($rootScope, 's3|') && str_starts_with($dirScope, 's3|')) {
            $rParts = explode('|', $rootScope, 4);
            $dParts = explode('|', $dirScope, 4);
            if (count($rParts) !== 4 || count($dParts) !== 4) {
                return;
            }
            $basePrefix = 's3|' . $rParts[1] . '|' . $rParts[2] . '|' . $rParts[3];
            $tail = ltrim(substr($dParts[3], strlen($rParts[3])), '/');
        } elseif (str_starts_with($rootScope, 'flysystemservice|') && str_starts_with($dirScope, 'flysystemservice|')) {
            $rParts = explode('|', $rootScope, 3);
            $dParts = explode('|', $dirScope, 3);
            if (count($rParts) !== 3 || count($dParts) !== 3) {
                return;
            }
            $basePrefix = 'flysystemservice|' . $rParts[1] . '|' . $rParts[2];
            $tail = ltrim(substr($dParts[2], strlen($rParts[2])), '/');
        } else {
            return;
        }

        if ($tail === '') {
            return;
        }

        $running = $basePrefix;
        $needsLeadingSlash = !str_ends_with($running, '|') && !str_ends_with($running, '/');
        foreach (explode('/', $tail) as $segment) {
            if ($segment === '') {
                continue;
            }
            $running .= ($needsLeadingSlash ? '/' : '') . $segment;
            $needsLeadingSlash = true;
            $keys[] = 'quota_' . substr(hash('sha256', $running), 0, 3);
        }
    }

    private function isPhysicalScopeAncestorOrEqual(string $ancestorScope, string $targetScope): bool
    {
        if ($ancestorScope === $targetScope) {
            return true;
        }

        if (str_starts_with($ancestorScope, 'local|') && str_starts_with($targetScope, 'local|')) {
            $ancPath = substr($ancestorScope, 6);
            $tgtPath = substr($targetScope, 6);
            $prefix = ($ancPath === '' || $ancPath === '/') ? '/' : $ancPath . '/';

            return str_starts_with($tgtPath, $prefix);
        }

        if (str_starts_with($ancestorScope, 's3|') && str_starts_with($targetScope, 's3|')) {
            $ancParts = explode('|', $ancestorScope, 4);
            $tgtParts = explode('|', $targetScope, 4);
            if (count($ancParts) !== 4 || count($tgtParts) !== 4) {
                return false;
            }
            if ($ancParts[1] !== $tgtParts[1] || $ancParts[2] !== $tgtParts[2]) {
                return false;
            }
            if ($ancParts[3] === '') {
                return $tgtParts[3] !== '';
            }

            return str_starts_with($tgtParts[3], $ancParts[3] . '/');
        }

        if (str_starts_with($ancestorScope, 'flysystemservice|') && str_starts_with($targetScope, 'flysystemservice|')) {
            $ancParts = explode('|', $ancestorScope, 3);
            $tgtParts = explode('|', $targetScope, 3);
            if (count($ancParts) !== 3 || count($tgtParts) !== 3 || $ancParts[1] !== $tgtParts[1]) {
                return false;
            }
            if ($ancParts[2] === '') {
                return $tgtParts[2] !== '';
            }

            return str_starts_with($tgtParts[2], $ancParts[2] . '/');
        }

        return false;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withExclusiveLockFile(string $lockKey, callable $callback): mixed
    {
        if ((self::$heldLocks[$lockKey] ?? 0) > 0) {
            ++self::$heldLocks[$lockKey];
            try {
                return $callback();
            } finally {
                --self::$heldLocks[$lockKey];
            }
        }

        $lockPath = $this->resolvePrivateLockFilePath($lockKey);
        $lockFp = @fopen($lockPath, 'c+');
        if ($lockFp === false || !@flock($lockFp, LOCK_EX)) {
            if (is_resource($lockFp)) {
                fclose($lockFp);
            }

            throw new FileManagerException('Unable to acquire storage quota lock.', 'errors.action_failed');
        }

        self::$heldLocks[$lockKey] = 1;
        try {
            return $callback();
        } finally {
            unset(self::$heldLocks[$lockKey]);
            @flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    private function resolvePhysicalDirLockScope(ProfileConfig $profile, VolumeConfig $volume, string $cleanScope): string
    {
        if ($volume->isLocalFilesystem() && $volume->path !== null) {
            $normalized = $this->resolveNearestExistingPhysicalPath($volume->path);
            if ($cleanScope !== '') {
                $normalized .= '/' . $cleanScope;
            }
            if (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') {
                $normalized = PathNormalizer::foldCaseInsensitivePath($normalized);
            }

            return 'local|' . $normalized;
        }

        if (strtolower($volume->driver) === 'awss3') {
            $endpoint = PathNormalizer::normalizeS3Endpoint((string) ($volume->driverOptions['endpoint'] ?? ''));
            $bucket = trim((string) ($volume->driverOptions['bucket'] ?? ''));
            $prefix = trim(str_replace('\\', '/', (string) ($volume->driverOptions['prefix'] ?? '')), '/');
            $combinedPrefix = trim($prefix . ($prefix !== '' && $cleanScope !== '' ? '/' : '') . $cleanScope, '/');

            return 's3|' . $endpoint . '|' . $bucket . '|' . $combinedPrefix;
        }

        if (strtolower($volume->driver) === 'flysystemservice') {
            $service = trim((string) ($volume->driverOptions['service'] ?? ''));
            if ($service !== '') {
                $prefix = trim(str_replace('\\', '/', (string) ($volume->driverOptions['prefix'] ?? '')), '/');
                $combinedPrefix = trim($prefix . ($prefix !== '' && $cleanScope !== '' ? '/' : '') . $cleanScope, '/');

                return 'flysystemservice|' . $service . '|' . $combinedPrefix;
            }
        }

        return $this->resolvePhysicalLockScope($profile, $volume) . '|dir:' . $cleanScope;
    }

    private function resolvePhysicalLockScope(ProfileConfig $profile, VolumeConfig $volume): string
    {
        if ($volume->isLocalFilesystem() && $volume->path !== null) {
            $normalized = $this->resolveNearestExistingPhysicalPath($volume->path);
            if (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') {
                $normalized = PathNormalizer::foldCaseInsensitivePath($normalized);
            }

            return 'local|' . $normalized;
        }

        if (strtolower($volume->driver) === 'awss3') {
            $endpoint = PathNormalizer::normalizeS3Endpoint((string) ($volume->driverOptions['endpoint'] ?? ''));
            $bucket = trim((string) ($volume->driverOptions['bucket'] ?? ''));
            $prefix = trim(str_replace('\\', '/', (string) ($volume->driverOptions['prefix'] ?? '')), '/');

            return 's3|' . $endpoint . '|' . $bucket . '|' . $prefix;
        }

        if (strtolower($volume->driver) === 'flysystemservice') {
            $service = trim((string) ($volume->driverOptions['service'] ?? ''));
            if ($service !== '') {
                $prefix = trim(str_replace('\\', '/', (string) ($volume->driverOptions['prefix'] ?? '')), '/');

                return 'flysystemservice|' . $service . '|' . $prefix;
            }
        }

        return $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath);
    }

    private function resolveNearestExistingPhysicalPath(string $path): string
    {
        $real = @realpath($path);
        if (is_string($real)) {
            return rtrim(str_replace('\\', '/', $real), '/');
        }

        $slashed = rtrim(str_replace('\\', '/', $path), '/');
        if ($slashed === '') {
            return '';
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
        $collapsed = $prefix === '' ? $joined : ($joined === '' ? $prefix : (str_ends_with($prefix, '/') ? $prefix . $joined : $prefix . '/' . $joined));
        $cursor = $collapsed;
        $tail = [];
        while ($cursor !== '') {
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $tail[] = PathNormalizer::basenameUtf8($cursor);
            $cursor = $parent;
            $parentReal = @realpath($cursor);
            if (is_string($parentReal)) {
                return rtrim(rtrim(str_replace('\\', '/', $parentReal), '/') . '/' . implode('/', array_reverse($tail)), '/');
            }
        }

        return rtrim($collapsed, '/');
    }

    private function resolvePrivateLockFilePath(string $lockKey): string
    {
        $lockDir = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::resolve('liveux_fm_locks', true);
        if ($lockDir === null) {
            throw new FileManagerException('Unable to allocate private storage lock directory.', 'errors.action_failed');
        }

        $lockPath = $lockDir . DIRECTORY_SEPARATOR . $lockKey . '.lock';
        if (is_link($lockPath)) {
            throw new FileManagerException('Storage lock file is an unsafe symbolic link.', 'errors.action_failed');
        }

        return $lockPath;
    }

    /**
     * Immediately invalidates cached quota summaries for the target volume so subsequent locked writes
     * observe newly committed bytes even before asynchronous/deferred listeners execute.
     */
    public function invalidateQuotaCache(ProfileConfig $profile, ?string $volumeName = null, ?VolumeConfig $resolvedVolume = null): void
    {
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $this->cacheManager->invalidateBatch([
            $this->pathNormalizer->buildCanonicalKey($volume, self::QUOTA_CACHE_KEY, $profile->basePath),
            $this->pathNormalizer->buildCanonicalKey($volume, self::QUOTA_DETAIL_CACHE_KEY, $profile->basePath),
        ]);
    }

    /**
     * Incrementally adjusts the warm `__quota__` cache entry by `$deltaBytes` (avoiding full
     * cloud `ListObjectsV2` rescans on every upload/delete) while always invalidating the detailed
     * breakdown cache. Falls back to full invalidation when the cache is cold or capped.
     */
    public function adjustCachedUsedBytes(
        ProfileConfig $profile,
        ?string $volumeName,
        int $deltaBytes,
        ?string $eventCanonicalPath = null,
        ?VolumeConfig $resolvedVolume = null,
    ): bool {
        if (ByteSizeParser::parse($profile->storageQuota) <= 0) {
            // `getQuotaSummary()` never reads `__quota__` when `storage_quota` is unset;
            // only invalidate `__quota_detail__` if no follow-up event will coalesce it.
            if (
                ($eventCanonicalPath === null || $eventCanonicalPath === '')
                && ($profile->cache['enabled'] ?? true) === true
                && ($profile->ui['show_quota'] ?? true) !== false
                && ($profile->ui['show_quota_details'] ?? true) !== false
            ) {
                $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
                $detailKey = $this->pathNormalizer->buildCanonicalKey($volume, self::QUOTA_DETAIL_CACHE_KEY, $profile->basePath);
                $this->cacheManager->invalidateDirectory($detailKey);
            }

            return false;
        }

        // Serialize read-modify-write of the shared `__quota__` entry with other quota-checked writers
        // (re-entrant when the caller already holds the volume quota lock) so concurrent deltas are never lost.
        return $this->withQuotaLock(
            $profile,
            $volumeName,
            fn (): bool => $this->applyCachedUsedBytesDelta($profile, $volumeName, $deltaBytes, $eventCanonicalPath, $resolvedVolume),
            false,
            null,
            $resolvedVolume,
        );
    }

    private function applyCachedUsedBytesDelta(
        ProfileConfig $profile,
        ?string $volumeName,
        int $deltaBytes,
        ?string $eventCanonicalPath,
        ?VolumeConfig $resolvedVolume = null,
    ): bool {
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $quotaKey = $this->pathNormalizer->buildCanonicalKey($volume, self::QUOTA_CACHE_KEY, $profile->basePath);
        $volumeScope = $this->cacheManager->resolveVolumeScopeForRoot(
            $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath),
        );
        $hasFollowUpEvent = $eventCanonicalPath !== null && $eventCanonicalPath !== '';

        // When an event listener will follow, let CacheInvalidationListener coalesce the __quota_detail__
        // invalidation into its single batched flush instead of issuing duplicate PSR-6 writes.
        if (!$hasFollowUpEvent) {
            $detailKey = $this->pathNormalizer->buildCanonicalKey($volume, self::QUOTA_DETAIL_CACHE_KEY, $profile->basePath);
            $this->cacheManager->invalidateDirectory($detailKey);
        }

        $wasCapped = false;
        $updated = $this->cacheManager->updateCachedValue(
            $profile,
            $quotaKey,
            static function (mixed $current) use ($deltaBytes, &$wasCapped): ?array {
                if (!is_array($current) || ($current['capped'] ?? false) === true) {
                    $wasCapped = true;

                    return null;
                }

                $currentBytes = max(0, (int) ($current['bytes'] ?? 0));
                $nextBytes = ($deltaBytes > 0 && $deltaBytes > PHP_INT_MAX - $currentBytes)
                    ? PHP_INT_MAX
                    : max(0, $currentBytes + $deltaBytes);

                return [
                    'bytes' => $nextBytes,
                    'capped' => false,
                ];
            },
            $volume->cacheTtl,
            $volumeScope,
        );

        if (!$updated) {
            // Avoid double-invalidating cold/capped __quota__ keys when a follow-up event will flush them.
            if (!$hasFollowUpEvent && $wasCapped) {
                $this->cacheManager->invalidateDirectory($quotaKey);
            }

            return false;
        }

        if ($hasFollowUpEvent) {
            if (count($this->adjustedEventCanonicals) >= 512) {
                $this->adjustedEventCanonicals = array_slice($this->adjustedEventCanonicals, -256, null, true);
            }
            $this->adjustedEventCanonicals[$eventCanonicalPath] = true;
        }

        return true;
    }

    public function consumeAdjustedFlag(string $eventCanonicalPath): bool
    {
        if (!isset($this->adjustedEventCanonicals[$eventCanonicalPath])) {
            return false;
        }

        unset($this->adjustedEventCanonicals[$eventCanonicalPath]);

        return true;
    }

    /**
     * @return array{
     *     enabled: bool,
     *     usedBytes: int,
     *     maxBytes: int,
     *     remainingBytes: int,
     *     percent: float,
     *     usedFormatted: string,
     *     maxFormatted: string,
     *     remainingFormatted: string
     * }
     */
    public function getQuotaSummary(ProfileConfig $profile, ?string $volumeName = null): array
    {
        $maxBytes = ByteSizeParser::parse($profile->storageQuota);
        if ($maxBytes <= 0) {
            return [
                'enabled' => false,
                'usedBytes' => 0,
                'maxBytes' => 0,
                'remainingBytes' => 0,
                'percent' => 0.0,
                'usedFormatted' => '0 B',
                'maxFormatted' => '',
                'remainingFormatted' => '',
            ];
        }

        $usedBytes = $this->getUsedBytes($profile, $volumeName);

        return $this->buildSummaryFromUsedBytes($profile, $usedBytes);
    }

    /**
     * Builds a quota summary array from an already-computed byte total (avoids double volume scans in CLI commands).
     *
     * @return array{
     *     enabled: bool,
     *     usedBytes: int,
     *     maxBytes: int,
     *     remainingBytes: int,
     *     percent: float,
     *     usedFormatted: string,
     *     maxFormatted: string,
     *     remainingFormatted: string
     * }
     */
    public function buildSummaryFromUsedBytes(ProfileConfig $profile, int $usedBytes): array
    {
        $maxBytes = ByteSizeParser::parse($profile->storageQuota);
        if ($maxBytes <= 0) {
            return [
                'enabled' => false,
                'usedBytes' => 0,
                'maxBytes' => 0,
                'remainingBytes' => 0,
                'percent' => 0.0,
                'usedFormatted' => '0 B',
                'maxFormatted' => '',
                'remainingFormatted' => '',
            ];
        }

        $safeUsed = max(0, $usedBytes);
        $remainingBytes = max(0, $maxBytes - $safeUsed);
        $percent = min(100.0, round(($safeUsed / $maxBytes) * 100, 1));

        return [
            'enabled' => true,
            'usedBytes' => $safeUsed,
            'maxBytes' => $maxBytes,
            'remainingBytes' => $remainingBytes,
            'percent' => $percent,
            'usedFormatted' => $this->formatBytes($safeUsed),
            'maxFormatted' => $profile->storageQuota ?? $this->formatBytes($maxBytes),
            'remainingFormatted' => $this->formatBytes($remainingBytes),
        ];
    }

    /**
     * Returns a detailed, cached breakdown of storage usage by category, top folders, largest files, and Trash.
     *
     * @return array<string, mixed>
     */
    public function getDetailedBreakdown(ProfileConfig $profile, ?string $volumeName = null): array
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $canonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, self::QUOTA_DETAIL_CACHE_KEY, $profile->basePath);

        $volumeScope = $this->cacheManager->resolveVolumeScopeForRoot($this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath));
        $cached = $this->cacheManager->remember(
            $profile,
            $canonicalKey,
            fn (): array => $this->scanDetailedVolumeStats($profile, $volume->name),
            $volume->cacheTtl,
            $volumeScope,
        );

        $stats = $cached['data'];
        $maxBytes = ByteSizeParser::parse($profile->storageQuota);
        $usedBytes = (int) ($stats['totalBytes'] ?? 0);
        $remainingBytes = $maxBytes > 0 ? max(0, $maxBytes - $usedBytes) : 0;
        $percent = $maxBytes > 0 ? min(100.0, round(($usedBytes / $maxBytes) * 100, 1)) : 0.0;
        $baseDenominator = $maxBytes > 0 ? $maxBytes : max(1, $usedBytes);

        $categories = [];
        foreach (['image', 'video', 'doc', 'archive', 'other'] as $catKey) {
            $catBytes = (int) ($stats['categories'][$catKey]['bytes'] ?? 0);
            $catCount = (int) ($stats['categories'][$catKey]['count'] ?? 0);
            $categories[] = [
                'key' => $catKey,
                'bytes' => $catBytes,
                'formatted' => $this->formatBytes($catBytes),
                'count' => $catCount,
                'percent' => $catBytes > 0 ? round(($catBytes / $baseDenominator) * 100, 1) : 0.0,
            ];
        }

        $trashBytes = (int) ($stats['trashBytes'] ?? 0);

        /** @var list<array{path: string, bytes: int, fileCount: int}> $rawFolders */
        $rawFolders = is_array($stats['folders'] ?? null) ? $stats['folders'] : [];
        /** @var list<array{name: string, path: string, folder: string, bytes: int, category: string}> $rawFiles */
        $rawFiles = is_array($stats['files'] ?? null) ? $stats['files'] : [];
        $visibleFolders = $this->collectFirstVisibleFolders($rawFolders, $profile, $volume->name, self::TOP_LIST_LIMIT);
        $visibleFiles = $this->collectFirstVisibleFiles($rawFiles, $profile, $volume->name, self::TOP_LIST_LIMIT);

        return [
            'volume' => $volume->name,
            'volumeLabel' => $volume->label,
            'summary' => [
                'enabled' => $maxBytes > 0,
                'usedBytes' => $usedBytes,
                'maxBytes' => $maxBytes,
                'remainingBytes' => $remainingBytes,
                'percent' => $percent,
                'usedFormatted' => $this->formatBytes($usedBytes),
                'maxFormatted' => $maxBytes > 0 ? ($profile->storageQuota ?? $this->formatBytes($maxBytes)) : '',
                'remainingFormatted' => $maxBytes > 0 ? $this->formatBytes($remainingBytes) : '',
            ],
            'counts' => [
                'files' => (int) ($stats['fileCount'] ?? 0),
                'folders' => (int) ($stats['folderCount'] ?? 0),
                'trashFiles' => (int) ($stats['trashFiles'] ?? 0),
                'trashBytes' => $trashBytes,
                'trashFormatted' => $this->formatBytes($trashBytes),
                'trashPercent' => $trashBytes > 0 ? round(($trashBytes / $baseDenominator) * 100, 1) : 0.0,
            ],
            'categories' => $categories,
            'topFolders' => $this->formatTopFolders($visibleFolders),
            'largestFiles' => $this->formatLargestFiles($visibleFiles),
            'capped' => ($stats['capped'] ?? false) === true,
        ];
    }

    /**
     * Marks a canonical mutation key as already accounted for in `__quota__` so
     * `CacheInvalidationListener` preserves the freshly computed quota cache entry.
     */
    public function markQuotaAdjusted(string $canonicalPath, ?ProfileConfig $profile = null): void
    {
        if ($canonicalPath === '') {
            return;
        }
        if ($profile !== null) {
            if (($profile->cache['enabled'] ?? true) !== true || ByteSizeParser::parse($profile->storageQuota) <= 0) {
                return;
            }
        }
        if (count($this->adjustedEventCanonicals) >= 512) {
            $this->adjustedEventCanonicals = array_slice($this->adjustedEventCanonicals, -256, null, true);
        }
        $this->adjustedEventCanonicals[$canonicalPath] = true;
    }

    /**
     * @param list<array{path: string, bytes: int, fileCount: int}> $entries
     *
     * @return list<array{path: string, bytes: int, fileCount: int}>
     */
    private function collectFirstVisibleFolders(array $entries, ProfileConfig $profile, string $volumeName, int $limit): array
    {
        $visible = [];
        foreach ($entries as $entry) {
            if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $entry['path'], $volumeName)) {
                continue;
            }
            $visible[] = $entry;
            if (count($visible) >= $limit) {
                break;
            }
        }

        return $visible;
    }

    /**
     * @param list<array{name: string, path: string, folder: string, bytes: int, category: string}> $entries
     *
     * @return list<array{name: string, path: string, folder: string, bytes: int, category: string}>
     */
    private function collectFirstVisibleFiles(array $entries, ProfileConfig $profile, string $volumeName, int $limit): array
    {
        $visible = [];
        foreach ($entries as $entry) {
            if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $entry['path'], $volumeName)) {
                continue;
            }
            $visible[] = $entry;
            if (count($visible) >= $limit) {
                break;
            }
        }

        return $visible;
    }

    public function getUsedBytes(ProfileConfig $profile, ?string $volumeName = null): int
    {
        return $this->getUsedBytesState($profile, $volumeName)['bytes'];
    }

    /**
     * @return array{bytes: int, capped: bool}
     */
    private function getUsedBytesState(ProfileConfig $profile, ?string $volumeName = null, ?VolumeConfig $resolvedVolume = null): array
    {
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $canonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, self::QUOTA_CACHE_KEY, $profile->basePath);

        $volumeScope = $this->cacheManager->resolveVolumeScopeForRoot($this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath));
        $cached = $this->cacheManager->remember(
            $profile,
            $canonicalKey,
            fn (): array => $this->scanVolumeBytesState($profile, $volume->name, $volume),
            $volume->cacheTtl,
            $volumeScope,
        );

        return [
            'bytes' => (int) ($cached['data']['bytes'] ?? 0),
            'capped' => ($cached['data']['capped'] ?? false) === true,
        ];
    }

    /**
     * @return array{bytes: int, capped: bool}
     */
    private function scanVolumeBytesState(ProfileConfig $profile, string $volumeName, ?VolumeConfig $resolvedVolume = null): array
    {
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $filesystem = $resolvedVolume !== null
            ? $this->volumeRegistry->getStorageFactory()->create($resolvedVolume)
            : $this->volumeRegistry->getFilesystem($profile, $volumeName);
        $trashDir = $this->resolveTrashDirectory($profile);
        $total = 0;
        $countedFiles = 0;
        $maxIterations = self::MAX_SCANNED_ITEMS * 4;
        $capped = false;

        $trashFirstSegment = ($trashDir !== '' && str_contains($trashDir, '/'))
            ? explode('/', $trashDir, 2)[0]
            : null;

        $handledLocal = ManagedLocalScanner::walk(
            $this->volumeRegistry,
            $this->pathNormalizer,
            $volume,
            $filesystem,
            '',
            function (string $relPath, string $name) use ($trashDir, $trashFirstSegment, $profile): bool {
                $lowerPath = UnicodeHelper::isPrintableAscii($relPath) ? strtolower($relPath) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($relPath)));
                $inTrash = $trashDir !== '' && ($lowerPath === $trashDir || str_starts_with($lowerPath, $trashDir . '/'));
                $isTrashAncestor = $trashFirstSegment !== null && str_starts_with($trashDir, $lowerPath . '/');
                if ($inTrash || $isTrashAncestor) {
                    return false;
                }
                if ($trashFirstSegment !== null && str_starts_with($lowerPath, $trashFirstSegment . '/')) {
                    return $this->isHiddenOrExcludedPath($relPath, $profile);
                }

                return $this->fileSecurityGuard->isLeafSegmentIgnored($name, $profile);
            },
            function (string $relPath, string $name, bool $isDir, int $size) use ($trashDir, $trashFirstSegment, $profile, &$total, &$countedFiles, &$capped): bool {
                unset($name);
                if ($isDir) {
                    return true;
                }
                if ($trashFirstSegment !== null) {
                    $lowerPath = UnicodeHelper::isPrintableAscii($relPath) ? strtolower($relPath) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($relPath)));
                    if ($lowerPath === $trashFirstSegment || str_starts_with($lowerPath, $trashFirstSegment . '/')) {
                        $inTrash = $lowerPath === $trashDir || str_starts_with($lowerPath, $trashDir . '/');
                        if (!$inTrash && $this->isHiddenOrExcludedPath($relPath, $profile)) {
                            return true;
                        }
                    }
                }
                ++$countedFiles;
                if ($countedFiles > self::MAX_SCANNED_ITEMS) {
                    $capped = true;

                    return false;
                }
                $total = ($size > PHP_INT_MAX - $total) ? PHP_INT_MAX : ($total + $size);

                return true;
            },
            $maxIterations,
            $capped,
        );

        if ($handledLocal) {
            return ['bytes' => $total, 'capped' => $capped];
        }

        $iterations = 0;
        foreach ($filesystem->listContents('', true) as $attr) {
            ++$iterations;
            if ($iterations > $maxIterations) {
                $capped = true;
                break;
            }
            if (!$attr instanceof FileAttributes) {
                continue;
            }
            $rawPath = $this->normalizeScannedCloudPath($attr->path());
            if ($rawPath === null || $rawPath === '') {
                continue;
            }
            $lowerPath = UnicodeHelper::isPrintableAscii($rawPath) ? strtolower($rawPath) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($rawPath)));
            $inTrash = $trashDir !== '' && ($lowerPath === $trashDir || str_starts_with($lowerPath, $trashDir . '/'));
            if (!$inTrash && $this->isHiddenOrExcludedPath($rawPath, $profile)) {
                continue;
            }
            ++$countedFiles;
            if ($countedFiles > self::MAX_SCANNED_ITEMS) {
                $capped = true;
                break;
            }
            $cloudSize = max(0, (int) ($attr->fileSize() ?? 0));
            $total = ($cloudSize > PHP_INT_MAX - $total) ? PHP_INT_MAX : ($total + $cloudSize);
        }

        return ['bytes' => $total, 'capped' => $capped];
    }

    /**
     * @return array<string, mixed>
     */
    private function scanDetailedVolumeStats(ProfileConfig $profile, string $volumeName): array
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $volumeScope = $this->cacheManager->resolveVolumeScopeForRoot(
            $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath),
        );
        $writeToken = $this->cacheManager->captureWriteToken($profile, $volumeScope, $volume->cacheTtl);
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volumeName);
        $trashDir = $this->resolveTrashDirectory($profile);

        $totalBytes = 0;
        $fileCount = 0;
        $seenFolders = [];
        $trashBytes = 0;
        $trashFiles = 0;
        $billableScanned = 0;
        $maxIterations = self::MAX_SCANNED_ITEMS * 4;
        $capped = false;

        $categories = [
            'image' => ['bytes' => 0, 'count' => 0],
            'video' => ['bytes' => 0, 'count' => 0],
            'doc' => ['bytes' => 0, 'count' => 0],
            'archive' => ['bytes' => 0, 'count' => 0],
            'other' => ['bytes' => 0, 'count' => 0],
        ];
        $folderTotals = [];
        $topFilesLimit = self::TOP_LIST_LIMIT * 16;
        /** @var SplMinHeap<array{bytes: int, entry: array{name: string, path: string, folder: string, bytes: int, category: string}}> $topFilesHeap */
        $topFilesHeap = new class extends SplMinHeap {
            protected function compare(mixed $value1, mixed $value2): int
            {
                return $value2['bytes'] <=> $value1['bytes'];
            }
        };

        $recordEntry = function (string $rawPath, string $name, bool $isDir, int $size) use (
            $trashDir,
            $topFilesLimit,
            &$seenFolders,
            &$billableScanned,
            &$capped,
            &$totalBytes,
            &$trashBytes,
            &$trashFiles,
            &$fileCount,
            &$categories,
            &$folderTotals,
            $topFilesHeap,
        ): bool {
            $lowerPath = UnicodeHelper::isPrintableAscii($rawPath) ? strtolower($rawPath) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($rawPath)));
            $inTrash = $trashDir !== '' && ($lowerPath === $trashDir || str_starts_with($lowerPath, $trashDir . '/'));

            if ($isDir) {
                if (!$inTrash) {
                    $seenFolders[$rawPath] = true;
                }

                return true;
            }

            ++$billableScanned;
            if ($billableScanned > self::MAX_SCANNED_ITEMS) {
                $capped = true;

                return false;
            }

            if ($inTrash) {
                $totalBytes = ($size > PHP_INT_MAX - $totalBytes) ? PHP_INT_MAX : ($totalBytes + $size);
                $trashBytes = ($size > PHP_INT_MAX - $trashBytes) ? PHP_INT_MAX : ($trashBytes + $size);
                if ($name !== '.meta.json') {
                    ++$trashFiles;
                }

                return true;
            }

            $parentDir = PathNormalizer::dirnameUtf8($rawPath);
            $ancestor = $parentDir;
            while ($ancestor !== '' && !isset($seenFolders[$ancestor])) {
                $seenFolders[$ancestor] = true;
                $nextAncestor = PathNormalizer::dirnameUtf8($ancestor);
                if ($nextAncestor === $ancestor) {
                    break;
                }
                $ancestor = $nextAncestor;
            }

            $totalBytes = ($size > PHP_INT_MAX - $totalBytes) ? PHP_INT_MAX : ($totalBytes + $size);
            ++$fileCount;
            $ext = PathNormalizer::extensionUtf8($name);
            $cat = $this->classifyCategory($ext);
            if (!isset($categories[$cat])) {
                $categories[$cat] = ['bytes' => 0, 'count' => 0];
            }
            $categories[$cat]['bytes'] = ($size > PHP_INT_MAX - $categories[$cat]['bytes']) ? PHP_INT_MAX : ($categories[$cat]['bytes'] + $size);
            ++$categories[$cat]['count'];

            $firstSlash = strpos($rawPath, '/');
            $bucket = $firstSlash !== false ? substr($rawPath, 0, $firstSlash) : '';
            if (!isset($folderTotals[$bucket])) {
                $folderTotals[$bucket] = ['path' => $bucket, 'bytes' => 0, 'fileCount' => 0];
            }
            $folderTotals[$bucket]['bytes'] = ($size > PHP_INT_MAX - $folderTotals[$bucket]['bytes']) ? PHP_INT_MAX : ($folderTotals[$bucket]['bytes'] + $size);
            ++$folderTotals[$bucket]['fileCount'];

            if ($topFilesHeap->count() < $topFilesLimit || $size > $topFilesHeap->top()['bytes']) {
                if ($topFilesHeap->count() >= $topFilesLimit) {
                    $topFilesHeap->extract();
                }
                $topFilesHeap->insert([
                    'bytes' => $size,
                    'entry' => [
                        'name' => $name,
                        'path' => $rawPath,
                        'folder' => $parentDir,
                        'bytes' => $size,
                        'category' => $cat,
                    ],
                ]);
            }

            return true;
        };

        $trashFirstSegment = ($trashDir !== '' && str_contains($trashDir, '/'))
            ? explode('/', $trashDir, 2)[0]
            : null;

        $handledLocal = ManagedLocalScanner::walk(
            $this->volumeRegistry,
            $this->pathNormalizer,
            $volume,
            $filesystem,
            '',
            function (string $relPath, string $name) use ($trashDir, $trashFirstSegment, $profile): bool {
                $lowerPath = UnicodeHelper::isPrintableAscii($relPath) ? strtolower($relPath) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($relPath)));
                $inTrash = $trashDir !== '' && ($lowerPath === $trashDir || str_starts_with($lowerPath, $trashDir . '/'));
                $isTrashAncestor = $trashFirstSegment !== null && str_starts_with($trashDir, $lowerPath . '/');
                if ($inTrash || $isTrashAncestor) {
                    return false;
                }
                if ($trashFirstSegment !== null && str_starts_with($lowerPath, $trashFirstSegment . '/')) {
                    return $this->isHiddenOrExcludedPath($relPath, $profile);
                }

                return $this->fileSecurityGuard->isLeafSegmentIgnored($name, $profile);
            },
            function (string $relPath, string $name, bool $isDir, int $size) use ($trashDir, $trashFirstSegment, $profile, $recordEntry): bool {
                if ($trashFirstSegment !== null) {
                    $lowerPath = UnicodeHelper::isPrintableAscii($relPath) ? strtolower($relPath) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($relPath)));
                    if ($lowerPath === $trashFirstSegment || str_starts_with($lowerPath, $trashFirstSegment . '/')) {
                        $inTrash = $lowerPath === $trashDir || str_starts_with($lowerPath, $trashDir . '/');
                        if (!$inTrash && $this->isHiddenOrExcludedPath($relPath, $profile)) {
                            return true;
                        }
                    }
                }

                return $recordEntry($relPath, $name, $isDir, $size);
            },
            $maxIterations,
            $capped,
        );

        if (!$handledLocal) {
            $iterations = 0;
            foreach ($filesystem->listContents('', true) as $attr) {
                ++$iterations;
                if ($iterations > $maxIterations) {
                    $capped = true;
                    break;
                }

                $rawPath = $this->normalizeScannedCloudPath($attr->path());
                if ($rawPath === null || $rawPath === '') {
                    continue;
                }

                $lowerPath = UnicodeHelper::isPrintableAscii($rawPath) ? strtolower($rawPath) : str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($rawPath)));
                $inTrash = $trashDir !== '' && ($lowerPath === $trashDir || str_starts_with($lowerPath, $trashDir . '/'));
                if (!$inTrash && $this->isHiddenOrExcludedPath($rawPath, $profile)) {
                    continue;
                }

                if ($attr instanceof DirectoryAttributes) {
                    $recordEntry($rawPath, PathNormalizer::basenameUtf8($rawPath), true, 0);
                    continue;
                }

                if (!$attr instanceof FileAttributes) {
                    continue;
                }

                if (!$recordEntry($rawPath, PathNormalizer::basenameUtf8($rawPath), false, max(0, (int) ($attr->fileSize() ?? 0)))) {
                    break;
                }
            }
        }

        $topFiles = [];
        while (!$topFilesHeap->isEmpty()) {
            $topFiles[] = $topFilesHeap->extract()['entry'];
        }
        usort($folderTotals, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        usort($topFiles, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

        // Warm `__quota__` cache from the exact total we just scanned so subsequent quota checks avoid a 2nd scan.
        try {
            $quotaKey = $this->pathNormalizer->buildCanonicalKey($volume, self::QUOTA_CACHE_KEY, $profile->basePath);
            $this->cacheManager->put($profile, $quotaKey, ['bytes' => $totalBytes, 'capped' => $capped], $volume->cacheTtl, $volumeScope, null, $writeToken);
        } catch (Throwable) {
        }

        return [
            'totalBytes' => $totalBytes,
            'fileCount' => $fileCount,
            'folderCount' => count($seenFolders),
            'trashBytes' => $trashBytes,
            'trashFiles' => $trashFiles,
            'categories' => $categories,
            'folders' => array_slice($folderTotals, 0, $topFilesLimit),
            'files' => $topFiles,
            'capped' => $capped,
        ];
    }

    private function normalizeScannedCloudPath(string $path): ?string
    {
        try {
            return $this->pathNormalizer->normalizeFastCloudKey($path);
        } catch (\LiveUX\FileManagerBundle\Exception\InvalidPathException) {
            return null;
        }
    }

    private function resolveTrashDirectory(ProfileConfig $profile): string
    {
        $raw = is_string($profile->trash['directory'] ?? null) ? $profile->trash['directory'] : '.trash';
        try {
            $normalized = $this->pathNormalizer->normalize($raw);
            if ($normalized === '') {
                return '.trash';
            }

            return str_replace("i\u{0307}", 'i', PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($normalized)));
        } catch (Throwable) {
            return '.trash';
        }
    }

    private function isHiddenOrExcludedPath(string $rawPath, ProfileConfig $profile): bool
    {
        return $this->fileSecurityGuard->isPathIgnored($rawPath, $profile);
    }

    private function classifyCategory(string $extension): string
    {
        return self::EXTENSION_CATEGORY_MAP[$extension] ?? 'other';
    }

    /**
     * @param list<array{path: string, bytes: int, fileCount: int}> $folders
     *
     * @return list<array{path: string, bytes: int, formatted: string, fileCount: int}>
     */
    private function formatTopFolders(array $folders): array
    {
        $result = [];
        foreach ($folders as $row) {
            $bytes = $row['bytes'];
            $result[] = [
                'path' => $row['path'],
                'bytes' => $bytes,
                'formatted' => $this->formatBytes($bytes),
                'fileCount' => $row['fileCount'],
            ];
        }

        return $result;
    }

    /**
     * @param list<array{name: string, path: string, folder: string, bytes: int, category: string}> $files
     *
     * @return list<array{name: string, path: string, folder: string, bytes: int, formatted: string, category: string}>
     */
    private function formatLargestFiles(array $files): array
    {
        $result = [];
        foreach ($files as $row) {
            $bytes = $row['bytes'];
            $result[] = [
                'name' => $row['name'],
                'path' => $row['path'],
                'folder' => $row['folder'],
                'bytes' => $bytes,
                'formatted' => $this->formatBytes($bytes),
                'category' => $row['category'],
            ];
        }

        return $result;
    }

    private function formatBytes(int $bytes): string
    {
        return ByteSizeParser::format($bytes, 1);
    }
}
