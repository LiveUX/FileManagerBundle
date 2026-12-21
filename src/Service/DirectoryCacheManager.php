<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use LiveUX\FileManagerBundle\Config\ProfileConfig;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

final class DirectoryCacheManager implements ResetInterface
{
    private const string GLOBAL_GEN_KEY = 'liveux_fm_gen_all';
    private const string TAG_EPOCH_KEY = 'liveux_fm_tag_epoch';
    private const int MAX_MEMOIZED_GENS = 2048;

    private readonly ?TagAwareCacheInterface $resolvedTagAwareCache;

    private int $invalidationEpoch = 0;

    private int $inRequestMutationEpoch = 0;

    /**
     * In-request generation cache so repeated remember() calls in the same HTTP request
     * (e.g. list + tree + quota) avoid redundant Redis/filesystem generation lookups.
     *
     * @var array<string, string>
     */
    private array $requestGenCache = [];

    public function __construct(
        private readonly ?CacheItemPoolInterface $cachePool = null,
        ?TagAwareCacheInterface $tagAwareCache = null,
    ) {
        $this->resolvedTagAwareCache = $tagAwareCache
            ?? ($cachePool instanceof TagAwareCacheInterface ? $cachePool : null);
    }

    public function reset(): void
    {
        $this->requestGenCache = [];
        $this->invalidationEpoch = 0;
        $this->inRequestMutationEpoch = 0;
    }

    public function getInvalidationEpoch(): int
    {
        return $this->invalidationEpoch;
    }

    public function bumpInRequestEpoch(): void
    {
        ++$this->inRequestMutationEpoch;
    }

    public function getRequestMemoEpoch(): int
    {
        return $this->invalidationEpoch + $this->inRequestMutationEpoch;
    }

    /**
     * @template T
     *
     * @param callable(): T $loader
     *
     * @return array{data: T, hit: bool}
     */
    public function remember(
        ProfileConfig $profile,
        string $canonicalDirPath,
        callable $loader,
        ?int $overrideTtl = null,
        ?string $volumeScope = null,
        ?string $sharedGroupKey = null,
    ): array {
        $ttl = $this->resolveTtl($profile, $overrideTtl);
        if ($ttl <= 0 || ($this->resolvedTagAwareCache === null && $this->cachePool === null)) {
            return ['data' => $loader(), 'hit' => false];
        }

        $effectiveVolumeScope = $volumeScope ?? $this->extractVolumeScope($canonicalDirPath);

        if ($this->resolvedTagAwareCache !== null) {
            return $this->rememberWithTags($this->resolvedTagAwareCache, $profile, $canonicalDirPath, $effectiveVolumeScope, $ttl, $loader, $sharedGroupKey);
        }

        return $this->rememberWithGenerations($this->cachePool, $profile, $canonicalDirPath, $effectiveVolumeScope, $ttl, $loader, $sharedGroupKey);
    }

    /**
     * Read-only cache lookup under the same key/tag/generation scheme as `remember()` without
     * invoking a loader or writing on a miss.
     *
     * @return array{hit: bool, data: mixed}
     */
    public function peek(
        ProfileConfig $profile,
        string $canonicalDirPath,
        ?string $volumeScope = null,
        ?string $sharedGroupKey = null,
        ?int $overrideTtl = null,
    ): array {
        if ($this->resolveTtl($profile, $overrideTtl) <= 0) {
            return ['hit' => false, 'data' => null];
        }

        $effectiveVolumeScope = $volumeScope ?? $this->extractVolumeScope($canonicalDirPath);

        if ($this->resolvedTagAwareCache !== null) {
            if (!$this->resolvedTagAwareCache instanceof CacheItemPoolInterface) {
                return ['hit' => false, 'data' => null];
            }
            $key = $this->buildDirectoryKey($canonicalDirPath, $profile->name, $this->buildProfilePolicyFingerprint($profile));
            $item = $this->resolvedTagAwareCache->getItem($key);

            return $item->isHit()
                ? ['hit' => true, 'data' => $item->get()]
                : ['hit' => false, 'data' => null];
        }

        if ($this->cachePool === null) {
            return ['hit' => false, 'data' => null];
        }

        $key = $this->buildGenerationVersionedKey($profile, $canonicalDirPath, $effectiveVolumeScope, $sharedGroupKey);
        $item = $this->cachePool->getItem($key);

        return $item->isHit()
            ? ['hit' => true, 'data' => $item->get()]
            : ['hit' => false, 'data' => null];
    }

    /**
     * Batched read-only cache lookup under the same key/tag/generation scheme as `remember()` and `peek()`,
     * collapsing N sequential PSR-6 `getItem()` / generation round-trips into chunked `getItems()` calls.
     *
     * @param list<string> $canonicalDirPaths
     *
     * @return array<string, mixed> Map of canonicalDirPath => cached data (cache hits only)
     */
    public function peekMany(
        ProfileConfig $profile,
        array $canonicalDirPaths,
        ?string $volumeScope = null,
        ?string $sharedGroupKey = null,
        ?int $overrideTtl = null,
    ): array {
        if ($canonicalDirPaths === [] || $this->resolveTtl($profile, $overrideTtl) <= 0) {
            return [];
        }

        $uniquePaths = array_values(array_unique($canonicalDirPaths));
        $policyFingerprint = $this->buildProfilePolicyFingerprint($profile);

        if ($this->resolvedTagAwareCache !== null) {
            if (!$this->resolvedTagAwareCache instanceof CacheItemPoolInterface) {
                return [];
            }

            return $this->peekManyWithTags($this->resolvedTagAwareCache, $profile, $uniquePaths, $policyFingerprint);
        }

        if ($this->cachePool === null) {
            return [];
        }

        return $this->peekManyWithGenerations($this->cachePool, $profile, $uniquePaths, $policyFingerprint, $volumeScope, $sharedGroupKey);
    }

    /**
     * @param list<string> $canonicalDirPaths
     *
     * @return array<string, mixed>
     */
    private function peekManyWithTags(
        CacheItemPoolInterface $pool,
        ProfileConfig $profile,
        array $canonicalDirPaths,
        string $policyFingerprint,
    ): array {
        $hits = [];
        foreach (array_chunk($canonicalDirPaths, 400) as $chunk) {
            $keyToCanonical = [];
            foreach ($chunk as $canonicalDirPath) {
                $keyToCanonical[$this->buildDirectoryKey($canonicalDirPath, $profile->name, $policyFingerprint)] = $canonicalDirPath;
            }
            foreach ($pool->getItems(array_keys($keyToCanonical)) as $key => $item) {
                $strKey = (string) $key;
                if (isset($keyToCanonical[$strKey]) && $item->isHit()) {
                    $hits[$keyToCanonical[$strKey]] = $item->get();
                }
            }
        }

        return $hits;
    }

    /**
     * @param list<string> $canonicalDirPaths
     *
     * @return array<string, mixed>
     */
    private function peekManyWithGenerations(
        CacheItemPoolInterface $pool,
        ProfileConfig $profile,
        array $canonicalDirPaths,
        string $policyFingerprint,
        ?string $volumeScope,
        ?string $sharedGroupKey,
    ): array {
        $profileGenKey = $this->buildProfileGenKey($profile->name);
        $sharedGenKey = $sharedGroupKey !== null ? $this->buildDirGenKey($sharedGroupKey) : null;
        $genKeys = [self::GLOBAL_GEN_KEY, $profileGenKey];
        if ($sharedGenKey !== null) {
            $genKeys[] = $sharedGenKey;
        }

        $metaByCanonical = [];
        foreach ($canonicalDirPaths as $canonicalDirPath) {
            $effectiveScope = $volumeScope ?? $this->extractVolumeScope($canonicalDirPath);
            $volGenKey = $this->buildVolumeGenKey($effectiveScope);
            $dirGenKey = $this->buildDirGenKey($canonicalDirPath);
            $genKeys[] = $volGenKey;
            $genKeys[] = $dirGenKey;
            $metaByCanonical[$canonicalDirPath] = [$volGenKey, $dirGenKey];
        }

        $gens = $this->readGenerations(array_values(array_unique($genKeys)));
        $keyToCanonical = [];
        foreach ($metaByCanonical as $canonicalDirPath => [$volGenKey, $dirGenKey]) {
            $canonicalDirPathStr = (string) $canonicalDirPath;
            $cacheKey = sprintf(
                '%s_g%s_p%s_v%s_d%s_s%s',
                $this->buildDirectoryKey($canonicalDirPathStr, $profile->name, $policyFingerprint),
                $gens[self::GLOBAL_GEN_KEY],
                $gens[$profileGenKey],
                $gens[$volGenKey],
                $gens[$dirGenKey],
                ($sharedGroupKey !== null && $sharedGroupKey !== $canonicalDirPathStr && $sharedGenKey !== null) ? $gens[$sharedGenKey] : '0',
            );
            $keyToCanonical[$cacheKey] = $canonicalDirPathStr;
        }

        $hits = [];
        foreach (array_chunk(array_keys($keyToCanonical), 400) as $keyChunk) {
            foreach ($pool->getItems($keyChunk) as $key => $item) {
                $strKey = (string) $key;
                if (isset($keyToCanonical[$strKey]) && $item->isHit()) {
                    $hits[$keyToCanonical[$strKey]] = $item->get();
                }
            }
        }

        return $hits;
    }

    /**
     * Updates an already-warm cache entry in place without triggering a full reload.
     * Returns true if the entry existed and was updated, or false on cache miss / updater abort.
     *
     * @param callable(mixed): mixed $updater return null to abort update (caller may invalidate instead)
     */
    public function updateCachedValue(
        ProfileConfig $profile,
        string $canonicalDirPath,
        callable $updater,
        ?int $overrideTtl = null,
        ?string $volumeScope = null,
        ?string $sharedGroupKey = null,
    ): bool {
        $ttl = $this->resolveTtl($profile, $overrideTtl);
        if ($ttl <= 0) {
            return false;
        }

        $effectiveVolumeScope = $volumeScope ?? $this->extractVolumeScope($canonicalDirPath);
        $writeToken = $this->captureWriteToken($profile, $effectiveVolumeScope, $overrideTtl);
        if (isset($writeToken['values']['__read_error__'])) {
            return false;
        }

        if ($this->resolvedTagAwareCache !== null) {
            if (!$this->resolvedTagAwareCache instanceof CacheItemPoolInterface) {
                return false;
            }
            $key = $this->buildDirectoryKey($canonicalDirPath, $profile->name, $this->buildProfilePolicyFingerprint($profile));
            $item = $this->resolvedTagAwareCache->getItem($key);
            if (!$item->isHit()) {
                return false;
            }
            $next = $updater($item->get());
            if ($next === null || !$this->isWriteTokenValid($writeToken)) {
                return false;
            }
            $item->set($next);
            $item->expiresAfter($ttl);
            if ($item instanceof ItemInterface) {
                $tags = [
                    $this->buildDirectoryTag($canonicalDirPath),
                    $this->buildVolumeTag($effectiveVolumeScope),
                    $this->buildProfileTag($profile->name),
                    'liveux_fm_all',
                ];
                if ($sharedGroupKey !== null && $sharedGroupKey !== $canonicalDirPath) {
                    $tags[] = $this->buildDirectoryTag($sharedGroupKey);
                }
                $item->tag($tags);
            }

            return $this->resolvedTagAwareCache->save($item);
        }

        if ($this->cachePool === null) {
            return false;
        }

        $key = $this->buildGenerationVersionedKey($profile, $canonicalDirPath, $effectiveVolumeScope, $sharedGroupKey);
        $item = $this->cachePool->getItem($key);
        if (!$item->isHit()) {
            return false;
        }

        $next = $updater($item->get());
        if ($next === null || !$this->isWriteTokenValid($writeToken)) {
            return false;
        }

        $item->set($next);
        $item->expiresAfter($ttl);

        return $this->cachePool->save($item);
    }

    /**
     * Captures an opaque snapshot of the active volume/profile/global invalidation epochs (taggable mode)
     * or generation counters (non-taggable mode) before a slow storage scan. Passing the returned token
     * to `put()` or `putMany()` aborts the write if a concurrent mutation invalidated the same scope mid-scan.
     *
     * @return array{mode: string, profileName: string, volumeScope: string, values: array<string, string>}
     */
    public function captureWriteToken(ProfileConfig $profile, string $volumeScope, ?int $overrideTtl = null): array
    {
        if ($this->resolveTtl($profile, $overrideTtl) <= 0) {
            return [
                'mode' => 'none',
                'profileName' => $profile->name,
                'volumeScope' => $volumeScope,
                'values' => [],
            ];
        }

        if ($this->resolvedTagAwareCache !== null) {
            return [
                'mode' => 'tags',
                'profileName' => $profile->name,
                'volumeScope' => $volumeScope,
                'values' => $this->readTagEpochsForScope($profile->name, $volumeScope),
            ];
        }

        if ($this->cachePool !== null) {
            return [
                'mode' => 'gen',
                'profileName' => $profile->name,
                'volumeScope' => $volumeScope,
                'values' => $this->readGenerationWriteGuards($profile->name, $volumeScope),
            ];
        }

        return [
            'mode' => 'none',
            'profileName' => $profile->name,
            'volumeScope' => $volumeScope,
            'values' => [],
        ];
    }

    /**
     * Writes a value directly into the cache under the same key/tag/generation scheme as `remember()`.
     * Used by single-pass cloud tree scanners to warm `__quota__` without a second full bucket scan.
     *
     * @param array<string, mixed>|null $writeToken
     */
    public function put(
        ProfileConfig $profile,
        string $canonicalDirPath,
        mixed $value,
        ?int $overrideTtl = null,
        ?string $volumeScope = null,
        ?string $sharedGroupKey = null,
        ?array $writeToken = null,
    ): void {
        $ttl = $this->resolveTtl($profile, $overrideTtl);
        if ($ttl <= 0) {
            return;
        }

        if ($writeToken !== null && !$this->isWriteTokenValid($writeToken)) {
            return;
        }

        $effectiveVolumeScope = $volumeScope ?? $this->extractVolumeScope($canonicalDirPath);

        if ($this->resolvedTagAwareCache !== null) {
            if (!$this->resolvedTagAwareCache instanceof CacheItemPoolInterface) {
                return;
            }
            $key = $this->buildDirectoryKey($canonicalDirPath, $profile->name, $this->buildProfilePolicyFingerprint($profile));
            $item = $this->resolvedTagAwareCache->getItem($key);
            $item->set($value);
            $item->expiresAfter($ttl);
            if ($item instanceof ItemInterface) {
                $tags = [
                    $this->buildDirectoryTag($canonicalDirPath),
                    $this->buildVolumeTag($effectiveVolumeScope),
                    $this->buildProfileTag($profile->name),
                    'liveux_fm_all',
                ];
                if ($sharedGroupKey !== null && $sharedGroupKey !== $canonicalDirPath) {
                    $tags[] = $this->buildDirectoryTag($sharedGroupKey);
                }
                $item->tag($tags);
            }
            $this->resolvedTagAwareCache->save($item);

            return;
        }

        if ($this->cachePool === null) {
            return;
        }

        $key = $this->buildGenerationVersionedKey($profile, $canonicalDirPath, $effectiveVolumeScope, $sharedGroupKey);
        $item = $this->cachePool->getItem($key);
        $item->set($value);
        $item->expiresAfter($ttl);
        $this->cachePool->save($item);
    }

    /**
     * Batch-writes multiple cache entries using PSR-6 deferred saves + single commit
     * (and a single batched generation lookup in non-taggable mode), collapsing up to 251
     * sequential Redis/filesystem writes during cloud tree prewarming into 1-2 round-trips.
     *
     * @param array<string, mixed>      $entries    map of canonicalDirPath => value
     * @param array<string, mixed>|null $writeToken
     */
    public function putMany(
        ProfileConfig $profile,
        array $entries,
        ?int $overrideTtl = null,
        ?string $volumeScope = null,
        ?string $sharedGroupKey = null,
        ?array $writeToken = null,
    ): bool {
        if ($entries === []) {
            return false;
        }

        $ttl = $this->resolveTtl($profile, $overrideTtl);
        if ($ttl <= 0) {
            return false;
        }

        if ($writeToken !== null && !$this->isWriteTokenValid($writeToken)) {
            return false;
        }

        $policyFingerprint = $this->buildProfilePolicyFingerprint($profile);

        if ($this->resolvedTagAwareCache !== null) {
            if (!$this->resolvedTagAwareCache instanceof CacheItemPoolInterface) {
                return false;
            }

            return $this->putManyWithTags($this->resolvedTagAwareCache, $profile, $entries, $ttl, $policyFingerprint, $volumeScope, $sharedGroupKey);
        }

        if ($this->cachePool === null) {
            return false;
        }

        return $this->putManyWithGenerations($this->cachePool, $profile, $entries, $ttl, $policyFingerprint, $volumeScope, $sharedGroupKey);
    }

    /**
     * @param array<string, mixed> $entries
     */
    private function putManyWithTags(
        CacheItemPoolInterface $pool,
        ProfileConfig $profile,
        array $entries,
        int $ttl,
        string $policyFingerprint,
        ?string $volumeScope,
        ?string $sharedGroupKey,
    ): bool {
        $profileTag = $this->buildProfileTag($profile->name);
        $sharedTag = $sharedGroupKey !== null ? $this->buildDirectoryTag($sharedGroupKey) : null;
        $keyToCanonical = [];
        foreach (array_keys($entries) as $canonicalDirPath) {
            $canonicalDirPathStr = (string) $canonicalDirPath;
            $keyToCanonical[$this->buildDirectoryKey($canonicalDirPathStr, $profile->name, $policyFingerprint)] = $canonicalDirPathStr;
        }

        foreach ($pool->getItems(array_keys($keyToCanonical)) as $key => $item) {
            $strKey = (string) $key;
            if (!isset($keyToCanonical[$strKey])) {
                continue;
            }
            $canonicalDirPath = $keyToCanonical[$strKey];
            $effectiveScope = $volumeScope ?? $this->extractVolumeScope($canonicalDirPath);
            $item->set($entries[$canonicalDirPath]);
            $item->expiresAfter($ttl);
            if ($item instanceof ItemInterface) {
                $tags = [
                    $this->buildDirectoryTag($canonicalDirPath),
                    $this->buildVolumeTag($effectiveScope),
                    $profileTag,
                    'liveux_fm_all',
                ];
                if ($sharedGroupKey !== null && $sharedGroupKey !== $canonicalDirPath && $sharedTag !== null) {
                    $tags[] = $sharedTag;
                }
                $item->tag($tags);
            }
            $pool->saveDeferred($item);
        }

        return $pool->commit();
    }

    /**
     * @param array<string, mixed> $entries
     */
    private function putManyWithGenerations(
        CacheItemPoolInterface $pool,
        ProfileConfig $profile,
        array $entries,
        int $ttl,
        string $policyFingerprint,
        ?string $volumeScope,
        ?string $sharedGroupKey,
    ): bool {
        $profileGenKey = $this->buildProfileGenKey($profile->name);
        $sharedGenKey = $sharedGroupKey !== null ? $this->buildDirGenKey($sharedGroupKey) : null;
        $genKeys = [self::GLOBAL_GEN_KEY, $profileGenKey];
        if ($sharedGenKey !== null) {
            $genKeys[] = $sharedGenKey;
        }

        $metaByCanonical = [];
        foreach (array_keys($entries) as $canonicalDirPath) {
            $canonicalDirPathStr = (string) $canonicalDirPath;
            $effectiveScope = $volumeScope ?? $this->extractVolumeScope($canonicalDirPathStr);
            $volGenKey = $this->buildVolumeGenKey($effectiveScope);
            $dirGenKey = $this->buildDirGenKey($canonicalDirPathStr);
            $genKeys[] = $volGenKey;
            $genKeys[] = $dirGenKey;
            $metaByCanonical[$canonicalDirPathStr] = [$volGenKey, $dirGenKey];
        }

        $gens = $this->readGenerations(array_values(array_unique($genKeys)));
        $keyToCanonical = [];
        foreach ($metaByCanonical as $canonicalDirPath => [$volGenKey, $dirGenKey]) {
            $canonicalDirPathStr = (string) $canonicalDirPath;
            $cacheKey = sprintf(
                '%s_g%s_p%s_v%s_d%s_s%s',
                $this->buildDirectoryKey($canonicalDirPathStr, $profile->name, $policyFingerprint),
                $gens[self::GLOBAL_GEN_KEY],
                $gens[$profileGenKey],
                $gens[$volGenKey],
                $gens[$dirGenKey],
                ($sharedGroupKey !== null && $sharedGroupKey !== $canonicalDirPathStr && $sharedGenKey !== null) ? $gens[$sharedGenKey] : '0',
            );
            $keyToCanonical[$cacheKey] = $canonicalDirPathStr;
        }

        foreach ($pool->getItems(array_keys($keyToCanonical)) as $key => $item) {
            $strKey = (string) $key;
            if (!isset($keyToCanonical[$strKey])) {
                continue;
            }
            $item->set($entries[$keyToCanonical[$strKey]]);
            $item->expiresAfter($ttl);
            $pool->saveDeferred($item);
        }

        return $pool->commit();
    }

    /**
     * Batch-invalidates multiple directories, volume scopes, and/or profiles in a single
     * `invalidateTags()` call (taggable pools) or a single PSR-6 `getItems()` + deferred `commit()`
     * round-trip (generation-keyed pools).
     *
     * @param list<string> $canonicalDirs
     * @param list<string> $volumeScopes
     * @param list<string> $profileNames
     */
    public function invalidateBatch(
        array $canonicalDirs = [],
        array $volumeScopes = [],
        array $profileNames = [],
    ): void {
        $dirs = array_values(array_unique(array_filter($canonicalDirs, static fn (string $v): bool => $v !== '')));
        $scopes = array_values(array_unique(array_filter($volumeScopes, static fn (string $v): bool => $v !== '')));
        $profiles = array_values(array_unique(array_filter($profileNames, static fn (string $v): bool => $v !== '')));

        if ($dirs === [] && $scopes === [] && $profiles === []) {
            return;
        }

        ++$this->invalidationEpoch;

        if ($this->resolvedTagAwareCache !== null) {
            $tags = [];
            $epochKeys = [];
            foreach ($dirs as $dir) {
                $tags[] = $this->buildDirectoryTag($dir);
                $epochKeys[] = $this->buildTagVolumeEpochKey($this->extractVolumeScope($dir));
            }
            foreach ($scopes as $scope) {
                $tags[] = $this->buildVolumeTag($scope);
                $epochKeys[] = $this->buildTagVolumeEpochKey($scope);
            }
            foreach ($profiles as $profileName) {
                $tags[] = $this->buildProfileTag($profileName);
                $epochKeys[] = $this->buildTagProfileEpochKey($profileName);
            }
            $this->bumpTagInvalidationEpochs($epochKeys);
            $this->resolvedTagAwareCache->invalidateTags($tags);

            return;
        }

        $genKeys = [];
        foreach ($dirs as $dir) {
            $genKeys[] = $this->buildDirGenKey($dir);
            $genKeys[] = $this->buildTagVolumeEpochKey($this->extractVolumeScope($dir));
        }
        foreach ($scopes as $scope) {
            $genKeys[] = $this->buildVolumeGenKey($scope);
        }
        foreach ($profiles as $profileName) {
            $genKeys[] = $this->buildProfileGenKey($profileName);
        }

        $this->bumpGenerationsBatch($genKeys);
    }

    public function invalidateDirectory(string $canonicalDirPath): void
    {
        ++$this->invalidationEpoch;

        $volEpochKey = $this->buildTagVolumeEpochKey($this->extractVolumeScope($canonicalDirPath));
        if ($this->resolvedTagAwareCache !== null) {
            $this->bumpTagInvalidationEpochs([$volEpochKey]);
            $this->resolvedTagAwareCache->invalidateTags([$this->buildDirectoryTag($canonicalDirPath)]);

            return;
        }

        $this->bumpGenerationsBatch([$this->buildDirGenKey($canonicalDirPath), $volEpochKey]);
    }

    public function invalidateVolume(string $volumeCanonicalRoot): void
    {
        $this->invalidateVolumeScope($this->resolveVolumeScopeForRoot($volumeCanonicalRoot));
    }

    public function invalidateVolumeScope(string $volumeScope): void
    {
        ++$this->invalidationEpoch;

        if ($this->resolvedTagAwareCache !== null) {
            $this->bumpTagInvalidationEpochs([$this->buildTagVolumeEpochKey($volumeScope)]);
            $this->resolvedTagAwareCache->invalidateTags([$this->buildVolumeTag($volumeScope)]);

            return;
        }

        $this->bumpGeneration($this->buildVolumeGenKey($volumeScope));
    }

    public function resolveVolumeScopeForRoot(string $volumeCanonicalRoot): string
    {
        if (str_starts_with($volumeCanonicalRoot, 'local::') && $volumeCanonicalRoot !== 'local::') {
            if (!str_starts_with($volumeCanonicalRoot, 'local::@ext_')) {
                return 'local_sub::' . substr($volumeCanonicalRoot, 7);
            }
            if (preg_match('/^local::(@ext_[0-9a-f]{8}\/.+)$/', $volumeCanonicalRoot, $m) === 1) {
                return 'local_sub::' . $m[1];
            }
        }

        if (str_starts_with($volumeCanonicalRoot, 's3::')) {
            $rest = substr($volumeCanonicalRoot, 4);
            if (str_contains($rest, '/')) {
                return 's3_sub::' . $rest;
            }
        }

        if (str_starts_with($volumeCanonicalRoot, 'flysystemservice::')) {
            $rest = substr($volumeCanonicalRoot, 18);
            if (str_contains($rest, '/')) {
                return 'flysystemservice_sub::' . $rest;
            }
        }

        return $this->extractVolumeScope($volumeCanonicalRoot);
    }

    public function invalidateProfile(string $profileName): void
    {
        ++$this->invalidationEpoch;

        if ($this->resolvedTagAwareCache !== null) {
            $this->bumpTagInvalidationEpochs([$this->buildTagProfileEpochKey($profileName)]);
            $this->resolvedTagAwareCache->invalidateTags([$this->buildProfileTag($profileName)]);

            return;
        }

        // Never call $this->cachePool->clear() — it would wipe the host application's entire cache.app!
        $this->bumpGeneration($this->buildProfileGenKey($profileName));
    }

    public function invalidateAll(): void
    {
        ++$this->invalidationEpoch;

        if ($this->resolvedTagAwareCache !== null) {
            $this->bumpTagInvalidationEpochs([self::TAG_EPOCH_KEY]);
            $this->resolvedTagAwareCache->invalidateTags(['liveux_fm_all']);

            return;
        }

        // Bump only FileManager's global generation key so unrelated host app cache entries remain intact.
        $this->bumpGeneration(self::GLOBAL_GEN_KEY);
    }

    /** @var WeakMap<ProfileConfig, string>|null */
    private ?WeakMap $policyFingerprintCache = null;

    public function buildProfilePolicyFingerprint(ProfileConfig $profile): string
    {
        if ($this->policyFingerprintCache !== null && isset($this->policyFingerprintCache[$profile])) {
            return $this->policyFingerprintCache[$profile];
        }

        $patterns = [];
        foreach ($profile->excludePatterns as $pattern) {
            if (is_string($pattern) && trim($pattern) !== '') {
                $patterns[] = trim($pattern);
            }
        }
        sort($patterns);

        $rawTrashDir = is_string($profile->trash['directory'] ?? null) ? $profile->trash['directory'] : '.trash';
        $trashDir = trim(str_replace('\\', '/', $rawTrashDir), '/');
        $locale = is_string($profile->locale) ? trim($profile->locale) : '';

        $seed = json_encode([
            $profile->ignoreDotFiles,
            $patterns,
            $trashDir !== '' ? $trashDir : '.trash',
            $locale,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        $fingerprint = substr(md5(is_string($seed) ? $seed : ''), 0, 10);
        $this->policyFingerprintCache ??= new WeakMap();
        $this->policyFingerprintCache[$profile] = $fingerprint;

        return $fingerprint;
    }

    public function buildDirectoryKey(string $canonicalDirPath, string $profileName = '', string $policyFingerprint = ''): string
    {
        $seed = $profileName !== '' ? $profileName . '|' . $canonicalDirPath : $canonicalDirPath;
        if ($policyFingerprint !== '') {
            $seed .= '|fp:' . $policyFingerprint;
        }

        return 'liveux_fm_dir_' . md5($seed);
    }

    public function buildDirectoryTag(string $canonicalDirPath): string
    {
        return 'liveux_fm_path_' . md5($canonicalDirPath);
    }

    public function buildVolumeTag(string $volumeScope): string
    {
        return 'liveux_fm_vol_' . md5($volumeScope);
    }

    public function buildProfileTag(string $profileName): string
    {
        return 'liveux_fm_profile_' . md5($profileName);
    }

    /**
     * @template T
     *
     * @param callable(): T $loader
     *
     * @return array{data: T, hit: bool}
     */
    private function rememberWithTags(
        TagAwareCacheInterface $tagAwareCache,
        ProfileConfig $profile,
        string $canonicalDirPath,
        string $volumeScope,
        int $ttl,
        callable $loader,
        ?string $sharedGroupKey = null,
    ): array {
        $key = $this->buildDirectoryKey($canonicalDirPath, $profile->name, $this->buildProfilePolicyFingerprint($profile));
        $wasHit = true;

        $data = $tagAwareCache->get($key, function (ItemInterface $item, bool &$save = true) use ($loader, $ttl, $canonicalDirPath, $volumeScope, $profile, $sharedGroupKey, &$wasHit) {
            $wasHit = false;
            $item->expiresAfter($ttl);
            $tags = [
                $this->buildDirectoryTag($canonicalDirPath),
                $this->buildVolumeTag($volumeScope),
                $this->buildProfileTag($profile->name),
                'liveux_fm_all',
            ];
            if ($sharedGroupKey !== null && $sharedGroupKey !== $canonicalDirPath) {
                $tags[] = $this->buildDirectoryTag($sharedGroupKey);
            }
            $item->tag($tags);

            // TagAwareAdapter captures tag versions at commit time (after the loader), so an invalidateTags()
            // racing with a slow loader would otherwise persist the stale result as valid. Skip saving when
            // an invalidation affected this volume, profile, or global scope while the loader was running.
            $epochBefore = $this->readTagEpochsForScope($profile->name, $volumeScope);
            $result = $loader();
            $epochAfter = $this->readTagEpochsForScope($profile->name, $volumeScope);
            if (
                isset($epochBefore['__read_error__'])
                || isset($epochAfter['__read_error__'])
                || $epochAfter !== $epochBefore
            ) {
                $save = false;
            }

            return $result;
        });

        return ['data' => $data, 'hit' => $wasHit];
    }

    private function resolveEpochPool(): ?CacheItemPoolInterface
    {
        if ($this->cachePool !== null) {
            return $this->cachePool;
        }

        return $this->resolvedTagAwareCache instanceof CacheItemPoolInterface ? $this->resolvedTagAwareCache : null;
    }

    /**
     * @param array<string, mixed> $writeToken
     */
    private function isWriteTokenValid(array $writeToken): bool
    {
        $mode = $writeToken['mode'] ?? null;
        $profileName = $writeToken['profileName'] ?? null;
        $volumeScope = $writeToken['volumeScope'] ?? null;
        $expected = $writeToken['values'] ?? null;
        if (!is_string($mode) || !is_string($profileName) || !is_string($volumeScope) || !is_array($expected)) {
            return false;
        }

        if (isset($expected['__read_error__'])) {
            return false;
        }

        if ($mode === 'tags') {
            $current = $this->readTagEpochsForScope($profileName, $volumeScope);

            return !isset($current['__read_error__']) && $current === $expected;
        }

        if ($mode === 'gen') {
            $current = $this->readGenerationWriteGuards($profileName, $volumeScope);

            return !isset($current['__read_error__']) && $current === $expected;
        }

        return $mode === 'none';
    }

    /**
     * Reads volume-scoped, profile-scoped, and global tag epochs in a single batched `getItems()` call.
     *
     * @return array<string, string>
     */
    private function readTagEpochsForScope(string $profileName, string $volumeScope): array
    {
        $pool = $this->resolveEpochPool();
        if ($pool === null) {
            return [];
        }

        $keys = $this->collectTagEpochKeysForScope($profileName, $volumeScope);
        $result = array_fill_keys($keys, '');
        try {
            foreach ($pool->getItems($keys) as $key => $item) {
                $strKey = (string) $key;
                $value = $item->isHit() ? $item->get() : '';
                $result[$strKey] = is_string($value) ? $value : '';
            }
        } catch (Throwable) {
            return ['__read_error__' => bin2hex(random_bytes(8))];
        }

        return $result;
    }

    /**
     * Reads fresh generation + volume-epoch guards directly from the pool (bypassing in-request memo)
     * so both in-process and cross-process mid-scan invalidations abort stale `put()`/`putMany()` writes.
     *
     * @return array<string, string>
     */
    private function readGenerationWriteGuards(string $profileName, string $volumeScope): array
    {
        if ($this->cachePool === null) {
            return [];
        }

        $keys = [
            self::GLOBAL_GEN_KEY,
            $this->buildProfileGenKey($profileName),
            $this->buildVolumeGenKey($volumeScope),
            $this->buildTagVolumeEpochKey($volumeScope),
        ];
        $baseScope = $this->extractBaseVolumeScope($volumeScope);
        if ($baseScope !== null) {
            $keys[] = $this->buildVolumeGenKey($baseScope);
            $keys[] = $this->buildTagVolumeEpochKey($baseScope);
        }
        $uniqueKeys = array_values(array_unique($keys));
        $result = array_fill_keys($uniqueKeys, '0');

        try {
            foreach ($this->cachePool->getItems($uniqueKeys) as $key => $item) {
                $strKey = (string) $key;
                $resolved = '0';
                if ($item->isHit()) {
                    $val = $item->get();
                    $resolved = (is_string($val) && $val !== '') || is_int($val) ? (string) $val : '0';
                }
                $result[$strKey] = $resolved;
            }
        } catch (Throwable) {
            return ['__read_error__' => bin2hex(random_bytes(8))];
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function collectTagEpochKeysForScope(string $profileName, string $volumeScope): array
    {
        $keys = [
            self::TAG_EPOCH_KEY,
            $this->buildTagProfileEpochKey($profileName),
            $this->buildTagVolumeEpochKey($volumeScope),
        ];
        $baseScope = $this->extractBaseVolumeScope($volumeScope);
        if ($baseScope !== null) {
            $keys[] = $this->buildTagVolumeEpochKey($baseScope);
        }

        return array_values(array_unique($keys));
    }

    private function extractBaseVolumeScope(string $volumeScope): ?string
    {
        if (str_starts_with($volumeScope, 'local_sub::')) {
            $rest = substr($volumeScope, 11);
            if (preg_match('/^(@ext_[0-9a-f]{8})(?:\/|$)/', $rest, $m) === 1) {
                return 'local::' . $m[1];
            }

            return 'local';
        }
        if (str_starts_with($volumeScope, 's3_sub::')) {
            $rest = substr($volumeScope, 8);
            $firstSlash = strpos($rest, '/');
            $bucketSeg = $firstSlash === false ? $rest : substr($rest, 0, $firstSlash);

            return 's3::' . $bucketSeg;
        }
        if (str_starts_with($volumeScope, 'flysystemservice_sub::')) {
            $rest = substr($volumeScope, 22);
            $firstSlash = strpos($rest, '/');
            $rootSeg = $firstSlash === false ? $rest : substr($rest, 0, $firstSlash);

            return 'flysystemservice::' . $rootSeg;
        }

        return null;
    }

    private function buildTagVolumeEpochKey(string $volumeScope): string
    {
        return 'liveux_fm_tag_epoch_v_' . md5($volumeScope);
    }

    private function buildTagProfileEpochKey(string $profileName): string
    {
        return 'liveux_fm_tag_epoch_p_' . md5($profileName);
    }

    /**
     * Writes fresh random epoch markers (blind write, no read-modify-write race) BEFORE tag invalidation
     * so concurrent tag-aware loaders targeting affected volumes observe the change and refuse to persist
     * stale results, without disrupting unrelated volumes.
     *
     * @param list<string> $epochKeys
     */
    private function bumpTagInvalidationEpochs(array $epochKeys): void
    {
        $pool = $this->resolveEpochPool();
        if ($pool === null || $epochKeys === []) {
            return;
        }

        $uniqueKeys = array_values(array_unique($epochKeys));
        try {
            $token = bin2hex(random_bytes(8));
            if (count($uniqueKeys) === 1) {
                $item = $pool->getItem($uniqueKeys[0]);
                $item->set($token);
                $item->expiresAfter(86400);
                $pool->save($item);

                return;
            }

            foreach ($pool->getItems($uniqueKeys) as $item) {
                $item->set($token);
                $item->expiresAfter(86400);
                $pool->saveDeferred($item);
            }
            $pool->commit();
        } catch (Throwable) {
            // Best-effort race guard; tag invalidation itself still proceeds.
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $loader
     *
     * @return array{data: T, hit: bool}
     */
    private function rememberWithGenerations(
        CacheItemPoolInterface $cachePool,
        ProfileConfig $profile,
        string $canonicalDirPath,
        string $volumeScope,
        int $ttl,
        callable $loader,
        ?string $sharedGroupKey = null,
    ): array {
        $key = $this->buildGenerationVersionedKey($profile, $canonicalDirPath, $volumeScope, $sharedGroupKey);

        if ($cachePool instanceof CacheInterface) {
            $wasHit = true;
            $data = $cachePool->get($key, static function (ItemInterface $item) use ($loader, $ttl, &$wasHit) {
                $wasHit = false;
                $item->expiresAfter($ttl);

                return $loader();
            });

            return ['data' => $data, 'hit' => $wasHit];
        }

        $cacheItem = $cachePool->getItem($key);
        if ($cacheItem->isHit()) {
            return ['data' => $cacheItem->get(), 'hit' => true];
        }

        $data = $loader();
        $cacheItem->set($data);
        $cacheItem->expiresAfter($ttl);
        $cachePool->save($cacheItem);

        return ['data' => $data, 'hit' => false];
    }

    private function buildGenerationVersionedKey(
        ProfileConfig $profile,
        string $canonicalDirPath,
        string $volumeScope,
        ?string $sharedGroupKey,
    ): string {
        $profileGenKey = $this->buildProfileGenKey($profile->name);
        $volumeGenKey = $this->buildVolumeGenKey($volumeScope);
        $dirGenKey = $this->buildDirGenKey($canonicalDirPath);
        $genKeys = [
            self::GLOBAL_GEN_KEY,
            $profileGenKey,
            $volumeGenKey,
            $dirGenKey,
        ];
        $sharedGenKey = null;
        if ($sharedGroupKey !== null && $sharedGroupKey !== $canonicalDirPath) {
            $sharedGenKey = $this->buildDirGenKey($sharedGroupKey);
            $genKeys[] = $sharedGenKey;
        }
        $gens = $this->readGenerations($genKeys);

        return sprintf(
            '%s_g%s_p%s_v%s_d%s_s%s',
            $this->buildDirectoryKey($canonicalDirPath, $profile->name, $this->buildProfilePolicyFingerprint($profile)),
            $gens[self::GLOBAL_GEN_KEY],
            $gens[$profileGenKey],
            $gens[$volumeGenKey],
            $gens[$dirGenKey],
            $sharedGenKey !== null ? $gens[$sharedGenKey] : '0',
        );
    }

    private function extractVolumeScope(string $canonicalPath): string
    {
        $sepPos = strpos($canonicalPath, '::');
        if ($sepPos === false) {
            return $canonicalPath;
        }

        $driver = substr($canonicalPath, 0, $sepPos);
        $rest = substr($canonicalPath, $sepPos + 2);
        if ($driver === 'local') {
            if (preg_match('/^(@ext_[0-9a-f]{8})(?:\/|$)/', $rest, $m) === 1) {
                return 'local::' . $m[1];
            }

            return 'local';
        }

        $firstSlash = strpos($rest, '/');
        $rootSeg = $firstSlash === false ? $rest : substr($rest, 0, $firstSlash);

        return $driver . '::' . $rootSeg;
    }

    private function buildVolumeGenKey(string $volumeScope): string
    {
        return 'liveux_fm_gen_vol_' . md5($volumeScope);
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, string>
     */
    private function readGenerations(array $keys): array
    {
        $result = array_fill_keys($keys, '0');
        if ($this->cachePool === null) {
            return $result;
        }

        $missing = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $this->requestGenCache)) {
                $result[$key] = $this->requestGenCache[$key];
            } else {
                $missing[] = $key;
            }
        }

        if ($missing === []) {
            return $result;
        }

        if (count($this->requestGenCache) + count($missing) > self::MAX_MEMOIZED_GENS) {
            $this->requestGenCache = [];
        }

        foreach ($this->cachePool->getItems($missing) as $key => $item) {
            $strKey = (string) $key;
            $resolved = '0';
            if ($item->isHit()) {
                $val = $item->get();
                $resolved = (is_string($val) && $val !== '') || is_int($val) ? (string) $val : '0';
            }
            $result[$strKey] = $resolved;
            $this->requestGenCache[$strKey] = $resolved;
        }

        return $result;
    }

    private function bumpGeneration(string $key): void
    {
        if ($this->cachePool === null) {
            return;
        }

        $next = 'r' . bin2hex(random_bytes(8));
        $item = $this->cachePool->getItem($key);
        $item->set($next);
        // Keep generation markers alive far longer than directory/volume TTLs so pool eviction/default_lifetime
        // cannot reset the generation back to '0' and resurrect stale pre-mutation entries.
        $item->expiresAfter(2_592_000);
        $this->cachePool->save($item);
        if (count($this->requestGenCache) >= self::MAX_MEMOIZED_GENS) {
            $this->requestGenCache = [];
        }
        $this->requestGenCache[$key] = $next;
    }

    /**
     * @param list<string> $keys
     */
    private function bumpGenerationsBatch(array $keys): void
    {
        if ($this->cachePool === null || $keys === []) {
            return;
        }

        $uniqueKeys = array_values(array_unique($keys));
        if (count($uniqueKeys) === 1) {
            $this->bumpGeneration($uniqueKeys[0]);

            return;
        }

        if (count($this->requestGenCache) + count($uniqueKeys) > self::MAX_MEMOIZED_GENS) {
            $this->requestGenCache = [];
        }
        $next = 'r' . bin2hex(random_bytes(8));
        foreach ($this->cachePool->getItems($uniqueKeys) as $key => $item) {
            $strKey = (string) $key;
            $item->set($next);
            $item->expiresAfter(2_592_000);
            $this->cachePool->saveDeferred($item);
            $this->requestGenCache[$strKey] = $next;
        }

        $this->cachePool->commit();
    }

    private function buildProfileGenKey(string $profileName): string
    {
        return 'liveux_fm_gen_profile_' . md5($profileName);
    }

    private function buildDirGenKey(string $canonicalDirPath): string
    {
        return 'liveux_fm_gen_dir_' . md5($canonicalDirPath);
    }

    private function resolveTtl(ProfileConfig $profile, ?int $overrideTtl = null): int
    {
        if (($profile->cache['enabled'] ?? true) !== true) {
            return 0;
        }

        if ($overrideTtl !== null) {
            return max(0, $overrideTtl);
        }

        $ttl = $profile->cache['ttl'] ?? 3600;

        return is_int($ttl) ? max(0, $ttl) : 3600;
    }
}
