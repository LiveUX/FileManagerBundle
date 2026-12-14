<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Model\DirectoryListing;
use LiveUX\FileManagerBundle\Model\FileItem;
use LiveUX\FileManagerBundle\Model\FolderItem;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\ManagedLocalScanner;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

final class DirectoryLister implements ResetInterface
{
    public const string TREE_CACHE_KEY = '__tree_v2__';
    public const string DEEP_INDEX_CACHE_KEY = '__cloud_deep_index__';
    public const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico'];
    public const array VIDEO_EXTENSIONS = ['mp4', 'webm', 'ogv', 'mov', 'avi', 'mkv', 'm4v'];
    private const array IMAGE_EXTENSION_MAP = [
        'jpg' => true, 'jpeg' => true, 'png' => true, 'gif' => true, 'webp' => true,
        'avif' => true, 'svg' => true, 'bmp' => true, 'ico' => true,
    ];
    private const array VIDEO_EXTENSION_MAP = [
        'mp4' => true, 'webm' => true, 'ogv' => true, 'mov' => true, 'avi' => true,
        'mkv' => true, 'm4v' => true,
    ];
    private const int MAX_RECURSIVE_SCAN = 5000;
    private const int MAX_RECURSIVE_ITERATIONS = 50000;
    private const int MAX_TREE_NODES = 2000;
    private const int MAX_GRAPH_DEPTH = 16;
    private const int MAX_GRAPH_NODES = 5000;
    private const int MAX_COUNT_DEPTH = 16;
    private const int MAX_COUNT_DIRS = 5000;
    private const int MAX_CLOUD_TREE_ENTRIES = 25000;
    private const int MAX_CLOUD_PREWARM_DIRS = 250;
    private const int MAX_CACHED_FILE_NAMES_PER_DIR = 200;
    private const int MAX_CACHED_TREE_FILE_NAMES = 5000;

    private FileManagerAuthorizer $authorizer;

    private readonly bool $hasExternalVoters;

    /**
     * @var array<string, list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}>>
     */
    private array $requestTreeCache = [];

    /**
     * @var array<string, array{visibleNodes: list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}>, counts: array<string, int>}>
     */
    private array $requestResolvedTreeCache = [];

    /**
     * Canonical directory keys pre-warmed by scanCloudFolderTree() during the current request.
     *
     * @var array<string, true>
     */
    private array $requestPrewarmedDirCanonicals = [];

    /**
     * Transient single-pass cloud directory entries indexed by canonical directory key so
     * voter-aware folder file counts never issue N+1 cloud ListObjects calls even with cache disabled.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $requestCloudDirEntries = [];

    private int $lastSeenInvalidationEpoch = 0;

    public function __construct(
        private readonly VolumeRegistry $volumeRegistry,
        private readonly PathNormalizer $pathNormalizer,
        private readonly DirectoryCacheManager $cacheManager,
        private readonly FolderMetadataStorageInterface $metadataStorage,
        private readonly FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        ?AuthorizationCheckerInterface $authChecker = null,
        bool $hasExternalVoters = true,
        ?FlysystemStorageFactory $storageFactory = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker, $hasExternalVoters);
        $this->hasExternalVoters = $this->authorizer->hasExternalVoters();
        unset($storageFactory);
    }

    public function reset(): void
    {
        $this->authorizer->reset();
        $this->requestTreeCache = [];
        $this->requestResolvedTreeCache = [];
        $this->requestPrewarmedDirCanonicals = [];
        $this->requestCloudDirEntries = [];
        $this->lastSeenInvalidationEpoch = 0;
    }

    private function syncInvalidationEpoch(): void
    {
        $epoch = $this->cacheManager->getRequestMemoEpoch();
        if ($epoch === $this->lastSeenInvalidationEpoch) {
            return;
        }

        $this->requestTreeCache = [];
        $this->requestResolvedTreeCache = [];
        $this->requestPrewarmedDirCanonicals = [];
        $this->requestCloudDirEntries = [];
        $this->lastSeenInvalidationEpoch = $epoch;
    }

    public function wasDirectoryPrewarmedInRequest(ProfileConfig $profile, VolumeConfig $volume, string $cleanPath): bool
    {
        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $memoKey = $this->buildRequestDirMemoKey($profile, $canonical);

        return isset($this->requestPrewarmedDirCanonicals[$memoKey]) || isset($this->requestCloudDirEntries[$memoKey]);
    }

    private function buildRequestDirMemoKey(ProfileConfig $profile, string $dirCanonical): string
    {
        $this->syncInvalidationEpoch();

        return $dirCanonical
            . '|' . $profile->name
            . '|' . $this->cacheManager->buildProfilePolicyFingerprint($profile)
            . '|e' . $this->lastSeenInvalidationEpoch;
    }

    private function invalidateDirectoryPreservingRefreshedTree(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $canonicalDir,
        bool $treeAlreadyRefreshed,
    ): void {
        if (!$treeAlreadyRefreshed) {
            $this->cacheManager->invalidateDirectory($canonicalDir);
            $this->syncInvalidationEpoch();

            return;
        }

        $this->syncInvalidationEpoch();
        $prevEpoch = $this->cacheManager->getRequestMemoEpoch();
        $policyFp = $this->cacheManager->buildProfilePolicyFingerprint($profile);
        $treeCanonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, self::TREE_CACHE_KEY, $profile->basePath);
        $prevMemKey = $treeCanonicalKey . '|' . $profile->name . '|' . $policyFp . '|e' . $prevEpoch;
        $savedRawTree = $this->requestTreeCache[$prevMemKey] ?? null;
        $prevResolvedKey = $this->buildResolvedTreeCacheKey($profile, $volume);
        $savedResolvedTree = $this->requestResolvedTreeCache[$prevResolvedKey] ?? null;

        $this->cacheManager->invalidateDirectory($canonicalDir);
        $this->syncInvalidationEpoch();

        $nextEpoch = $this->cacheManager->getRequestMemoEpoch();
        if ($savedRawTree !== null) {
            $nextMemKey = $treeCanonicalKey . '|' . $profile->name . '|' . $policyFp . '|e' . $nextEpoch;
            $this->requestTreeCache[$nextMemKey] = $savedRawTree;
        }
        if ($savedResolvedTree !== null) {
            $this->requestResolvedTreeCache[$this->buildResolvedTreeCacheKey($profile, $volume)] = $savedResolvedTree;
        }
    }

    public function hasExternalVoters(): bool
    {
        return $this->hasExternalVoters;
    }

    public function list(
        ProfileConfig $profile,
        ?string $volumeName = null,
        string $path = '',
        int $page = 1,
        ?int $perPage = null,
        string $typeFilter = 'all',
        string $search = '',
        ?string $sortBy = null,
        ?string $sortDirection = null,
        bool $forceRefresh = false,
        bool $treeAlreadyRefreshed = false,
        ?int $hybridLimit = null,
        ?int $hybridFallbackPerPage = null,
    ): DirectoryListing {
        $startTime = microtime(true);
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $cleanPath = $this->pathNormalizer->normalize($path);
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        if (!$this->isPathAndAncestorsViewGranted($profile, $volume, '', $cleanPath)) {
            throw new AccessDeniedException('Access denied.', 'errors.access_denied');
        }
        $canonicalDir = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);

        $effectiveForceRefresh = $forceRefresh
            && $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CLEAR_CACHE, $cleanPath, $volume->name);
        if ($effectiveForceRefresh) {
            $this->invalidateDirectoryPreservingRefreshedTree($profile, $volume, $canonicalDir, $treeAlreadyRefreshed);
        }

        $volumeScope = $this->resolveVolumeCacheScope($profile, $volume);
        $memoKey = $this->buildRequestDirMemoKey($profile, $canonicalDir);
        $usedCloudRequestMemo = !$effectiveForceRefresh && isset($this->requestCloudDirEntries[$memoKey]);
        if ($usedCloudRequestMemo) {
            $cached = [
                'data' => $this->requestCloudDirEntries[$memoKey],
                'hit' => isset($this->requestPrewarmedDirCanonicals[$memoKey]),
            ];
        } else {
            $cached = $this->cacheManager->remember(
                $profile,
                $canonicalDir,
                fn (): array => $this->attachSortKeys($this->scanRawDirectory($profile, $volume, $cleanPath), $profile->locale),
                $volume->cacheTtl,
                $volumeScope,
            );
        }

        $switchedToHybridServerPage = false;
        if ($hybridLimit !== null) {
            $unfilteredRaw = $this->filterRawEntries($profile, $volume, $cached['data'], 'all', '', $cleanPath);
            $switchedToHybridServerPage = count($unfilteredRaw) > $hybridLimit;
            $filteredRaw = ($switchedToHybridServerPage && ($typeFilter !== 'all' || $search !== ''))
                ? $this->filterAuthorizedRawEntriesByTypeAndSearch($unfilteredRaw, $typeFilter, $search)
                : $unfilteredRaw;
        } else {
            $filteredRaw = $this->filterRawEntries($profile, $volume, $cached['data'], $typeFilter, $search, $cleanPath);
        }
        $sortedRaw = $this->sortRawEntries(
            $filteredRaw,
            $sortBy ?? $profile->sortBy,
            $sortDirection ?? $profile->sortDirection,
            $profile->foldersFirst,
            $profile->locale,
        );

        $resolvedPerPage = max(1, $perPage ?? (int) ($profile->ui['per_page'] ?? 24));
        $total = count($sortedRaw);
        if ($switchedToHybridServerPage) {
            // Switch to server-paginated page size BEFORE metadata preloading, lstat(), and hydration
            // so large folders (>500 items) never hydrate 500–5,000 items only to discard 95–99% of them.
            $resolvedPerPage = max(1, $hybridFallbackPerPage ?? (int) ($profile->ui['per_page'] ?? 24));
            $totalPages = max(1, (int) ceil($total / $resolvedPerPage));
            $safePage = 1;
        } else {
            $totalPages = max(1, (int) ceil($total / $resolvedPerPage));
            $safePage = min(max(1, $page), $totalPages);
        }
        $rawSlice = array_slice($sortedRaw, ($safePage - 1) * $resolvedPerPage, $resolvedPerPage);

        $needsFolderCounts = $this->shouldResolveFolderCounts($profile)
            && (!$switchedToHybridServerPage || $typeFilter === 'all' || $typeFilter === 'folder')
            && $this->hasFolderEntry($rawSlice);
        $folderCounts = $needsFolderCounts
            ? $this->getFolderCountMapForDirectory($profile, $volume, $rawSlice, $effectiveForceRefresh && !$treeAlreadyRefreshed, $usedCloudRequestMemo || $treeAlreadyRefreshed)
            : [];
        $slice = $this->hydrateRawEntries($profile, $volume, $rawSlice, $folderCounts);

        return new DirectoryListing(
            items: $slice,
            total: $total,
            page: $safePage,
            perPage: $resolvedPerPage,
            totalPages: $totalPages,
            fromCache: $cached['hit'],
            durationMs: round((microtime(true) - $startTime) * 1000, 2),
            serverPaginated: $switchedToHybridServerPage,
        );
    }

    /**
     * Verifies that a non-root directory still exists on the underlying storage (e.g. after external FTP/S3 deletion).
     * Walks up parent directories until an existing folder or root ('') is found, invalidating stale cache on fallback.
     *
     * @return array{path: string, fallbackApplied: bool}
     */
    public function resolveExistingPath(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $cleanPath,
        bool $invalidateCaches = true,
    ): array {
        if ($cleanPath === '') {
            return ['path' => '', 'fallbackApplied' => false];
        }

        $directoryExists = $this->buildDirectoryExistsProbe($profile, $volume);
        if ($directoryExists($cleanPath)) {
            return ['path' => $cleanPath, 'fallbackApplied' => false];
        }

        $candidate = PathNormalizer::dirnameUtf8($cleanPath);
        while ($candidate !== '') {
            if ($directoryExists($candidate)) {
                if ($invalidateCaches) {
                    $this->invalidateFallbackCaches($profile, $volume, $cleanPath, $candidate);
                }

                return ['path' => $candidate, 'fallbackApplied' => true];
            }
            $candidate = PathNormalizer::dirnameUtf8($candidate);
        }

        if ($invalidateCaches) {
            $this->invalidateFallbackCaches($profile, $volume, $cleanPath, '');
        }

        return ['path' => '', 'fallbackApplied' => true];
    }

    /**
     * Managed-local volumes probe directories with a confined `is_dir()` against the pre-resolved
     * volume root (zero Flysystem construction; one realpath per call instead of a Flysystem check).
     *
     * @return callable(string): bool
     */
    private function buildDirectoryExistsProbe(ProfileConfig $profile, VolumeConfig $volume): callable
    {
        if ($this->volumeRegistry->isManagedLocalVolume($volume)) {
            $rootReal = $this->volumeRegistry->resolveManagedLocalDirectoryDirect($volume);
            if ($rootReal !== null) {
                return fn (string $dir): bool => $this->volumeRegistry->resolveManagedLocalDirectoryDirect($volume, $dir, $rootReal) !== null;
            }
        }

        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $rootReal = $this->volumeRegistry->resolveManagedLocalDirectory($volume, $filesystem);
        if ($rootReal === null) {
            return static fn (string $dir): bool => $filesystem->directoryExists($dir);
        }

        return fn (string $dir): bool => $this->volumeRegistry->resolveManagedLocalDirectory($volume, $filesystem, $dir, $rootReal) !== null;
    }

    public function invalidateFallbackCaches(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $originalPath,
        string $resolvedPath,
        bool $invalidateTree = true,
    ): void {
        if ($originalPath === '' || $originalPath === $resolvedPath) {
            return;
        }

        $keys = [
            $this->pathNormalizer->buildCanonicalKey($volume, $originalPath, $profile->basePath),
            $this->pathNormalizer->buildCanonicalKey($volume, $resolvedPath, $profile->basePath),
        ];
        if ($invalidateTree) {
            $keys[] = $this->pathNormalizer->buildCanonicalKey($volume, self::TREE_CACHE_KEY, $profile->basePath);
        }
        $this->cacheManager->invalidateBatch($keys);
    }

    /**
     * @return list<FolderItem>
     */
    public function listSubfolders(ProfileConfig $profile, ?string $volumeName = null, string $path = '', bool $forceRefresh = false): array
    {
        $listing = $this->list(
            profile: $profile,
            volumeName: $volumeName,
            path: $path,
            page: 1,
            perPage: 1000,
            typeFilter: 'folder',
            sortBy: 'name',
            sortDirection: 'asc',
            forceRefresh: $forceRefresh,
        );

        $folders = [];
        foreach ($listing->items as $item) {
            if ($item instanceof FolderItem) {
                $folders[] = $item;
            }
        }

        return $folders;
    }

    /**
     * Searches recursively across subfolders (strictly bounded and filtered by ignore/security rules).
     */
    public function searchRecursive(
        ProfileConfig $profile,
        ?string $volumeName,
        string $basePath,
        string $search,
        string $typeFilter = 'all',
        int $maxResults = 300,
        ?string $sortBy = null,
        ?string $sortDirection = null,
        bool $forceRefresh = false,
    ): DirectoryListing {
        $startTime = microtime(true);
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $cleanBase = $this->pathNormalizer->normalize($basePath);
        $this->fileSecurityGuard->assertAccessiblePath($cleanBase, $profile);
        if (!$this->isPathAndAncestorsViewGranted($profile, $volume, '', $cleanBase)) {
            throw new AccessDeniedException('Access denied.', 'errors.access_denied');
        }
        $query = UnicodeHelper::foldForSearch(UnicodeHelper::trimSpaces($search));
        $maxResults = min(max(1, $maxResults), 1000);
        // Collect up to MAX_RECURSIVE_SCAN before sorting so newest/sorted entries beyond the first
        // $maxResults lexicographical/BFS items are never truncated prior to sortRawEntries().
        $collectCap = self::MAX_RECURSIVE_SCAN;
        $rawMatches = [];
        $pendingMetaCandidates = [];
        $scanned = 0;
        $iterations = 0;
        $canPreloadMeta = method_exists($this->metadataStorage, 'preload');

        $usedDeepCache = false;
        $isManagedLocal = false;
        $cachedCloudIndex = (!$volume->isLocalFilesystem() && ($profile->cache['enabled'] ?? true) === true)
            ? $this->loadCachedCloudDeepIndex($profile, $volume, $forceRefresh)
            : null;

        if ($cachedCloudIndex !== null) {
            $usedDeepCache = $cachedCloudIndex['hit'];
            $basePrefix = $cleanBase !== '' ? $cleanBase . '/' : '';
            foreach ($cachedCloudIndex['entries'] as $entry) {
                ++$iterations;
                if ($iterations > self::MAX_RECURSIVE_ITERATIONS || count($rawMatches) >= $collectCap) {
                    break;
                }
                $itemPath = (string) ($entry['path'] ?? '');
                if ($itemPath === '' || ($basePrefix !== '' && !str_starts_with($itemPath, $basePrefix))) {
                    continue;
                }
                if ($this->hasIgnoredSegment($itemPath, $profile)) {
                    continue;
                }
                if (!$this->isPathAndAncestorsViewGranted($profile, $volume, $cleanBase, $itemPath)) {
                    continue;
                }
                ++$scanned;
                if ($scanned > self::MAX_RECURSIVE_SCAN) {
                    break;
                }
                if (!$this->matchesRawTypeFilter($entry, $typeFilter)) {
                    continue;
                }
                $name = (string) ($entry['name'] ?? '');
                if ($query === '' || str_contains(UnicodeHelper::foldForSearch($name), $query)) {
                    $rawMatches[] = $entry;
                    continue;
                }
                $pendingMetaCandidates[] = $entry;
                if (count($pendingMetaCandidates) >= 250) {
                    $this->flushRecursiveMetaCandidates($pendingMetaCandidates, $rawMatches, $query, $collectCap, $canPreloadMeta);
                    $pendingMetaCandidates = [];
                }
            }
        } else {
            $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
            $isManagedLocal = $this->volumeRegistry->isManagedLocalFilesystem($volume, $filesystem);
            if (
                !$isManagedLocal
                || !$this->searchManagedLocalRecursive(
                    $profile,
                    $volume,
                    $filesystem,
                    $cleanBase,
                    $query,
                    $typeFilter,
                    $collectCap,
                    $canPreloadMeta,
                    $rawMatches,
                    $pendingMetaCandidates,
                )
            ) {
                $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
                /** @var StorageAttributes $attributes */
                foreach ($filesystem->listContents($cleanBase, true) as $attributes) {
                    ++$iterations;
                    if ($iterations > self::MAX_RECURSIVE_ITERATIONS || count($rawMatches) >= $collectCap) {
                        break;
                    }

                    try {
                        $itemPath = $this->pathNormalizer->normalizeFastCloudKey($attributes->path());
                    } catch (InvalidPathException) {
                        continue;
                    }

                    if ($this->hasIgnoredSegment($itemPath, $profile)) {
                        continue;
                    }

                    if (!$this->isPathAndAncestorsViewGranted($profile, $volume, $cleanBase, $itemPath)) {
                        continue;
                    }

                    ++$scanned;
                    if ($scanned > self::MAX_RECURSIVE_SCAN) {
                        break;
                    }

                    $name = PathNormalizer::basenameUtf8($itemPath);
                    if (!$this->matchesTypeFilter($attributes, $name, $typeFilter)) {
                        continue;
                    }

                    $entry = $this->buildRawEntry($attributes, $volume, $profile, $itemPath, $name, $rootPrefix);
                    if ($query === '' || str_contains(UnicodeHelper::foldForSearch($name), $query)) {
                        $rawMatches[] = $entry;
                        continue;
                    }

                    $pendingMetaCandidates[] = $entry;
                    if (count($pendingMetaCandidates) >= 250) {
                        $this->flushRecursiveMetaCandidates($pendingMetaCandidates, $rawMatches, $query, $collectCap, $canPreloadMeta);
                        $pendingMetaCandidates = [];
                    }
                }
            }
        }

        if ($pendingMetaCandidates !== [] && count($rawMatches) < $collectCap) {
            $this->flushRecursiveMetaCandidates($pendingMetaCandidates, $rawMatches, $query, $collectCap, $canPreloadMeta);
        }

        $effectiveSortBy = $sortBy ?? $profile->sortBy;
        $effectiveSortDirection = $sortDirection ?? $profile->sortDirection;
        $rawMatches = $this->sortRawEntries($rawMatches, $effectiveSortBy, $effectiveSortDirection, $profile->foldersFirst, $profile->locale);
        if (count($rawMatches) > $maxResults) {
            $rawMatches = array_slice($rawMatches, 0, $maxResults);
        }

        $needsFolderCounts = $this->shouldResolveFolderCounts($profile)
            && ($typeFilter === 'all' || $typeFilter === 'folder')
            && $this->hasFolderEntry($rawMatches);
        $folderCounts = $needsFolderCounts
            ? $this->getFolderCountMap($profile, $volume)
            : [];
        $items = $this->hydrateRawEntries($profile, $volume, $rawMatches, $folderCounts, $isManagedLocal);
        $items = $this->sortItems($items, $effectiveSortBy, $effectiveSortDirection, $profile->foldersFirst, $profile->locale);

        return new DirectoryListing(
            items: $items,
            total: count($items),
            page: 1,
            perPage: max(1, count($items)),
            totalPages: 1,
            fromCache: $usedDeepCache,
            durationMs: round((microtime(true) - $startTime) * 1000, 2),
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function matchesRawTypeFilter(array $entry, string $typeFilter): bool
    {
        if ($typeFilter === 'all' || $typeFilter === '') {
            return true;
        }

        if (($entry['kind'] ?? '') === 'folder') {
            return $typeFilter === 'folder';
        }

        if ($typeFilter === 'file') {
            return true;
        }

        return (string) ($entry['category'] ?? '') === $typeFilter;
    }

    /**
     * Loads or warms the volume-wide raw cloud search index so repeated recursive search keystrokes
     * and searches after initial tree load require 0 extra S3 ListObjectsV2 calls.
     *
     * @return array{entries: list<array<string, mixed>>, hit: bool}|null
     */
    private function loadCachedCloudDeepIndex(ProfileConfig $profile, VolumeConfig $volume, bool $forceRefresh = false): ?array
    {
        $deepKey = $this->pathNormalizer->buildCanonicalKey($volume, self::DEEP_INDEX_CACHE_KEY, $profile->basePath);
        $volumeScope = $this->resolveVolumeCacheScope($profile, $volume);
        if ($forceRefresh) {
            $this->cacheManager->invalidateDirectory($deepKey);
        }
        try {
            $cached = $this->cacheManager->remember(
                $profile,
                $deepKey,
                fn (): array => $this->scanCloudDeepIndex($profile, $volume),
                $volume->cacheTtl,
                $volumeScope,
            );
        } catch (Throwable) {
            return null;
        }

        $data = $cached['data'];
        if (!is_array($data) || ($data['complete'] ?? false) !== true || !is_array($data['entries'] ?? null)) {
            return null;
        }

        /** @var list<array<string, mixed>> $entries */
        $entries = $data['entries'];

        return ['entries' => $entries, 'hit' => $cached['hit']];
    }

    /**
     * @return array{complete: bool, entries: list<array<string, mixed>>}
     */
    private function scanCloudDeepIndex(ProfileConfig $profile, VolumeConfig $volume): array
    {
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $folders = [];
        $folderMtimes = [];
        $noDirectFolders = null;
        $files = [];
        $seen = 0;

        foreach ($filesystem->listContents('', true) as $attributes) {
            if (++$seen > self::MAX_CLOUD_TREE_ENTRIES) {
                return ['complete' => false, 'entries' => []];
            }
            try {
                $itemPath = $this->pathNormalizer->normalizeFastCloudKey($attributes->path());
            } catch (InvalidPathException) {
                continue;
            }
            if ($itemPath === '' || $this->hasIgnoredSegment($itemPath, $profile)) {
                continue;
            }

            $parent = PathNormalizer::dirnameUtf8($itemPath);
            $this->registerCloudAncestors($profile, $volume, $parent, $folders, $noDirectFolders, $rootPrefix);
            if ($attributes instanceof DirectoryAttributes) {
                $this->registerCloudAncestors($profile, $volume, $itemPath, $folders, $noDirectFolders, $rootPrefix);
                $folderMtimes[$itemPath] = $attributes->lastModified() ?? 0;
            } else {
                $name = PathNormalizer::basenameUtf8($itemPath);
                $files[] = $this->buildRawEntry($attributes, $volume, $profile, $itemPath, $name, $rootPrefix);
            }
        }

        return [
            'complete' => true,
            'entries' => $this->assembleCloudDeepEntries($folders, $folderMtimes, $files),
        ];
    }

    /**
     * @param array<string, array{name: string, path: string, parent: string, canonicalPath: string}> $folders
     * @param array<string, int>                                                                      $folderMtimes
     * @param list<array<string, mixed>>                                                              $files
     *
     * @return list<array<string, mixed>>
     */
    private function assembleCloudDeepEntries(array $folders, array $folderMtimes, array $files): array
    {
        $entries = [];
        foreach ($folders as $path => $meta) {
            $entries[] = [
                'kind' => 'folder',
                'name' => $meta['name'],
                'path' => $meta['path'],
                'canonicalPath' => $meta['canonicalPath'],
                'lastModified' => $folderMtimes[$path] ?? 0,
            ];
        }
        foreach ($files as $fileEntry) {
            $entries[] = $fileEntry;
        }

        return $entries;
    }

    private function isPathAndAncestorsViewGranted(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $cleanBase,
        string $itemPath,
    ): bool {
        if (!$this->isViewGrantedCached($profile, $volume, $itemPath)) {
            return false;
        }
        if (!$this->hasExternalVoters || !$this->authorizer->hasAuthChecker() || !$profile->isVoterEnabled()) {
            return true;
        }

        $cursor = PathNormalizer::dirnameUtf8($itemPath);
        while ($cursor !== '' && $cursor !== $cleanBase) {
            if (!$this->isViewGrantedCached($profile, $volume, $cursor)) {
                return false;
            }
            $parent = PathNormalizer::dirnameUtf8($cursor);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
        }

        return true;
    }

    private function matchesTypeFilter(StorageAttributes $attributes, string $name, string $typeFilter): bool
    {
        if ($typeFilter === 'all' || $typeFilter === '') {
            return true;
        }

        if ($attributes instanceof DirectoryAttributes) {
            return $typeFilter === 'folder';
        }

        if ($typeFilter === 'file') {
            return true;
        }

        return $this->detectCategory(PathNormalizer::extensionUtf8($name)) === $typeFilter;
    }

    /**
     * Returns the full folder tree for a volume in a single cached call so the sidebar
     * expands and collapses at 0ms with zero per-click AJAX requests.
     *
     * @return list<array{name: string, path: string, parent: string, color: ?string, icon: ?string, pinned: bool, itemCount: ?int}>
     */
    public function listFullTree(ProfileConfig $profile, ?string $volumeName = null, int $maxDepth = 6, bool $forceRefresh = false): array
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        $needsPerNodeVoter = $this->authorizer->hasAuthChecker() && $profile->isVoterEnabled() && $this->hasExternalVoters;
        if (!$needsPerNodeVoter && !$this->isViewGrantedCached($profile, $volume, '')) {
            return [];
        }
        $rawTree = $this->loadCachedRawTree($profile, $volume, $forceRefresh);
        $resolved = $this->resolveVisibleTreeAndCounts($profile, $volume, $rawTree);
        $visibleNodes = $resolved['visibleNodes'];
        $folderCounts = $resolved['counts'];

        $uiNodes = [];
        $canonicalKeys = [];
        $uiCount = 0;
        foreach ($visibleNodes as $raw) {
            if ($raw['depth'] >= $maxDepth) {
                continue;
            }
            $uiNodes[] = $raw;
            $canonicalKeys[] = $raw['canonicalPath'];
            if (++$uiCount >= self::MAX_TREE_NODES) {
                break;
            }
        }

        if (method_exists($this->metadataStorage, 'preload')) {
            $this->metadataStorage->preload($canonicalKeys);
        }

        $result = [];
        foreach ($uiNodes as $raw) {
            $folderPath = $raw['path'];
            $canonical = $raw['canonicalPath'];
            $meta = $this->metadataStorage->get($canonical);
            $result[] = [
                'name' => $raw['name'],
                'path' => $folderPath,
                'parent' => $raw['parent'],
                'color' => $meta->color,
                'icon' => $meta->icon,
                'pinned' => $meta->pinned,
                'itemCount' => $folderCounts[$folderPath] ?? null,
            ];
        }

        return $result;
    }

    /**
     * @return list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}>
     */
    private function loadCachedRawTree(ProfileConfig $profile, VolumeConfig $volume, bool $forceRefresh = false, bool $reuseCloudRequestTree = false): array
    {
        $this->syncInvalidationEpoch();
        $canMemoize = $this->isTreeCacheActive($profile, $volume);
        $canonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, self::TREE_CACHE_KEY, $profile->basePath);
        $policyFp = $this->cacheManager->buildProfilePolicyFingerprint($profile);
        $memKey = $canonicalKey . '|' . $profile->name . '|' . $policyFp . '|e' . $this->lastSeenInvalidationEpoch;

        if (
            $forceRefresh
            && $this->isViewGrantedCached($profile, $volume, '')
            && $this->authorizer->isGranted($profile, FileManagerPermissions::CLEAR_CACHE, '', $volume->name)
        ) {
            unset($this->requestTreeCache[$memKey]);
            $this->requestResolvedTreeCache = [];
            $this->cacheManager->invalidateDirectory($canonicalKey);
        } elseif (($canMemoize || $reuseCloudRequestTree || !$volume->isLocalFilesystem()) && isset($this->requestTreeCache[$memKey])) {
            return $this->requestTreeCache[$memKey];
        }

        $volumeScope = $this->resolveVolumeCacheScope($profile, $volume);
        $scanFn = function () use ($profile, $volume): array {
            if (!$volume->isLocalFilesystem()) {
                return $this->scanCloudFolderTree($profile, $volume, self::MAX_GRAPH_DEPTH);
            }
            $nodeCount = 0;
            $countBudget = self::MAX_COUNT_DIRS;
            $fileNameBudget = $this->hasExternalVoters ? self::MAX_CACHED_TREE_FILE_NAMES : 0;
            $nodes = [];
            $this->scanFullFolderTree($profile, $volume, '', 0, self::MAX_GRAPH_DEPTH, $nodeCount, $countBudget, null, null, $fileNameBudget, $nodes);

            return $nodes;
        };

        try {
            $cached = $this->cacheManager->remember(
                $profile,
                $canonicalKey,
                $scanFn,
                $volume->cacheTtl,
                $volumeScope,
            );
        } catch (AccessDeniedException $e) {
            throw $e;
        } catch (Throwable) {
            return [];
        }

        $nodes = $cached['data'];
        if ($cached['hit'] && !$this->hasValidTreeCountSchema($nodes)) {
            $this->cacheManager->invalidateDirectory($canonicalKey);
            try {
                $refreshed = $this->cacheManager->remember(
                    $profile,
                    $canonicalKey,
                    $scanFn,
                    $volume->cacheTtl,
                    $volumeScope,
                );
                $nodes = $refreshed['data'];
            } catch (AccessDeniedException $e) {
                throw $e;
            } catch (Throwable) {
                return [];
            }
        }

        if ($canMemoize || !$volume->isLocalFilesystem()) {
            $this->syncInvalidationEpoch();
            if (count($this->requestTreeCache) >= 32) {
                $this->requestTreeCache = [];
            }
            $storeKey = $canonicalKey . '|' . $profile->name . '|' . $policyFp . '|e' . $this->lastSeenInvalidationEpoch;
            $this->requestTreeCache[$storeKey] = $nodes;
        }

        return $nodes;
    }

    private function isTreeCacheActive(ProfileConfig $profile, VolumeConfig $volume): bool
    {
        if (($profile->cache['enabled'] ?? true) !== true) {
            return false;
        }

        $ttl = $volume->cacheTtl ?? (is_int($profile->cache['ttl'] ?? null) ? $profile->cache['ttl'] : 3600);

        return $ttl > 0;
    }

    /**
     * Guards against stale cached tree entries created before count/depth metadata existed.
     *
     * @param list<array<string, mixed>> $nodes
     */
    private function hasValidTreeCountSchema(array $nodes): bool
    {
        if ($nodes === []) {
            return true;
        }

        $first = $nodes[0];

        return array_key_exists('depth', $first)
            && array_key_exists('directFileCount', $first)
            && array_key_exists('directItemCount', $first)
            && array_key_exists('recursiveFileCount', $first);
    }

    /**
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}> $rawTree
     *
     * @return array{visibleNodes: list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}>, counts: array<string, int>}
     */
    private function resolveVisibleTreeAndCounts(ProfileConfig $profile, VolumeConfig $volume, array $rawTree): array
    {
        $canMemoize = $this->isTreeCacheActive($profile, $volume);
        $cacheKey = $this->buildResolvedTreeCacheKey($profile, $volume);

        if ($canMemoize && isset($this->requestResolvedTreeCache[$cacheKey])) {
            return $this->requestResolvedTreeCache[$cacheKey];
        }

        $visibleNodes = $this->filterVisibleRawNodes($profile, $volume, $rawTree);
        $counts = $this->shouldResolveFolderCounts($profile)
            ? $this->buildFolderCountsFromRawNodes($profile, $volume, $rawTree, $visibleNodes)
            : [];

        $resolved = [
            'visibleNodes' => $visibleNodes,
            'counts' => $counts,
        ];
        if ($canMemoize) {
            if (count($this->requestResolvedTreeCache) >= 32) {
                $this->requestResolvedTreeCache = [];
            }
            $this->requestResolvedTreeCache[$cacheKey] = $resolved;
        }

        return $resolved;
    }

    private function buildResolvedTreeCacheKey(ProfileConfig $profile, VolumeConfig $volume): string
    {
        $this->syncInvalidationEpoch();
        $canonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, self::TREE_CACHE_KEY, $profile->basePath);
        $countMode = $this->shouldResolveFolderCounts($profile) ? $this->resolveFolderCountMode($profile) : 'off';

        return implode('|', [
            $canonicalKey,
            'e' . $this->lastSeenInvalidationEpoch,
            $profile->name,
            $this->cacheManager->buildProfilePolicyFingerprint($profile),
            $volume->name,
            $countMode,
            $profile->isVoterEnabled() ? 'v1' : 'v0',
            $this->hasExternalVoters ? 'ext' : 'int',
            $profile->isVoterEnabled() ? $this->authorizer->getTokenMemoKey() : 'no-voter',
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function getFolderCountMap(ProfileConfig $profile, VolumeConfig $volume, bool $forceRefresh = false): array
    {
        $rawTree = $this->loadCachedRawTree($profile, $volume, $forceRefresh);

        return $this->resolveVisibleTreeAndCounts($profile, $volume, $rawTree)['counts'];
    }

    /**
     * @param list<array<string, mixed>> $rawDirEntries
     *
     * @return array<string, int>
     */
    private function getFolderCountMapForDirectory(ProfileConfig $profile, VolumeConfig $volume, array $rawDirEntries, bool $forceRefresh = false, bool $reuseCloudRequestTree = false): array
    {
        $rawTree = $this->loadCachedRawTree($profile, $volume, $forceRefresh, $reuseCloudRequestTree);
        $map = $this->resolveScopedFolderCountsForDirectory($profile, $volume, $rawTree, $rawDirEntries);

        // On non-local cloud volumes, rely strictly on the single-pass cached tree walk and never
        // trigger uncached sequential S3 ListObjectsV2 calls per subfolder (even when depth/node caps applied).
        if (!$volume->isLocalFilesystem()) {
            return $map;
        }

        $sharedBudget = 500;
        foreach ($rawDirEntries as $entry) {
            if (($entry['kind'] ?? '') !== 'folder') {
                continue;
            }
            $folderPath = (string) ($entry['path'] ?? '');
            if ($folderPath === '' || isset($map[$folderPath])) {
                continue;
            }
            if (!$this->isViewGrantedCached($profile, $volume, $folderPath)) {
                continue;
            }
            if ($sharedBudget <= 0) {
                break;
            }
            $onDemand = $this->countFolderOnDemand($profile, $volume, $folderPath, $sharedBudget);
            if ($onDemand !== null) {
                $map[$folderPath] = $onDemand;
            }
        }

        return $map;
    }

    /**
     * When external voters are active, scopes folder count resolution to only the target folders
     * present in the current directory slice (and their relevant descendants), avoiding full-tree
     * voter evaluation on every subdirectory listing unless the full tree is already memoized.
     *
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}> $rawTree
     * @param list<array<string, mixed>>                                                                                                                                                                              $rawDirEntries
     *
     * @return array<string, int>
     */
    private function resolveScopedFolderCountsForDirectory(
        ProfileConfig $profile,
        VolumeConfig $volume,
        array $rawTree,
        array $rawDirEntries,
    ): array {
        $voterFilteredTree = $this->authorizer->hasAuthChecker() && $profile->isVoterEnabled() && $this->hasExternalVoters;
        if (!$voterFilteredTree) {
            return $this->resolveVisibleTreeAndCounts($profile, $volume, $rawTree)['counts'];
        }

        $canMemoize = $this->isTreeCacheActive($profile, $volume);
        $cacheKey = $this->buildResolvedTreeCacheKey($profile, $volume);
        if ($canMemoize && isset($this->requestResolvedTreeCache[$cacheKey])) {
            return $this->requestResolvedTreeCache[$cacheKey]['counts'];
        }

        $targetPaths = [];
        $preAuthorizedParents = [];
        foreach ($rawDirEntries as $entry) {
            if (($entry['kind'] ?? '') !== 'folder') {
                continue;
            }
            $folderPath = (string) ($entry['path'] ?? '');
            if ($folderPath === '') {
                continue;
            }
            $targetPaths[$folderPath] = true;
            $parentPath = PathNormalizer::dirnameUtf8($folderPath);
            if ($parentPath !== '') {
                $preAuthorizedParents[$parentPath] = true;
            }
        }
        if ($targetPaths === []) {
            return [];
        }

        $scopedRawTree = $this->sliceRawTreeForTargetFolders($rawTree, $targetPaths, $this->resolveFolderCountMode($profile));
        if (count($scopedRawTree) >= count($rawTree)) {
            return $this->resolveVisibleTreeAndCounts($profile, $volume, $rawTree)['counts'];
        }

        $visibleNodes = $this->filterVisibleRawNodes($profile, $volume, $scopedRawTree, $preAuthorizedParents);

        return $this->shouldResolveFolderCounts($profile)
            ? $this->buildFolderCountsFromRawNodes($profile, $volume, $scopedRawTree, $visibleNodes, $targetPaths)
            : [];
    }

    /**
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}> $rawTree
     * @param array<string, true>                                                                                                                                                                                     $targetPaths
     *
     * @return list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}>
     */
    private function sliceRawTreeForTargetFolders(array $rawTree, array $targetPaths, string $mode): array
    {
        $sliced = [];
        $includedPaths = [];
        foreach ($rawTree as $raw) {
            $path = $raw['path'];
            $parent = $raw['parent'];
            if (isset($targetPaths[$path])) {
                $includedPaths[$path] = true;
                $sliced[] = $raw;
                continue;
            }
            if ($mode === 'files') {
                continue;
            }
            if ($mode === 'items') {
                if (isset($targetPaths[$parent])) {
                    $includedPaths[$path] = true;
                    $sliced[] = $raw;
                }
                continue;
            }
            if (isset($includedPaths[$parent])) {
                $includedPaths[$path] = true;
                $sliced[] = $raw;
            }
        }

        return $sliced;
    }

    /**
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int}> $rawTree
     */
    private function hasTruncatedTreeCounts(array $rawTree): bool
    {
        foreach ($rawTree as $raw) {
            if ($raw['directFileCount'] === null || $raw['recursiveFileCount'] === null) {
                return true;
            }
        }

        return false;
    }

    private function isViewGrantedCached(ProfileConfig $profile, VolumeConfig $volume, string $path): bool
    {
        $effectivePath = (!$this->hasExternalVoters || !$profile->isVoterEnabled()) ? '' : $path;

        return $this->authorizer->isGranted(
            $profile,
            FileManagerPermissions::VIEW,
            $effectivePath,
            $volume->name,
        );
    }

    /**
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}> $rawTree
     * @param array<string, true>                                                                                                                                                                                     $preAuthorizedParents
     *
     * @return list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}>
     */
    private function filterVisibleRawNodes(
        ProfileConfig $profile,
        VolumeConfig $volume,
        array $rawTree,
        array $preAuthorizedParents = [],
    ): array {
        if ($this->fileSecurityGuard->hasInvalidExcludePattern($profile)) {
            return [];
        }

        $needsPerNodeVoter = $this->authorizer->hasAuthChecker() && $profile->isVoterEnabled() && $this->hasExternalVoters;
        if (!$needsPerNodeVoter && !$this->isViewGrantedCached($profile, $volume, '')) {
            return [];
        }

        $visible = [];
        $allowedByPath = $preAuthorizedParents;
        foreach ($rawTree as $raw) {
            $folderPath = $raw['path'];
            $parentPath = $raw['parent'];
            if ($parentPath !== '' && !isset($allowedByPath[$parentPath])) {
                continue;
            }
            // Parent was already verified above (either root-level parent or present in $allowedByPath),
            // so skip redundant trash prefix scans once past configured trash depth.
            if ($this->fileSecurityGuard->isChildSegmentIgnoredWithVerifiedParent($folderPath, $parentPath, $raw['name'], $profile)) {
                continue;
            }
            if ($needsPerNodeVoter && !$this->isViewGrantedCached($profile, $volume, $folderPath)) {
                continue;
            }
            $allowedByPath[$folderPath] = true;
            $visible[] = $raw;
        }

        return $visible;
    }

    /**
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}> $rawTree
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}> $visibleNodes
     * @param array<string, true>|null                                                                                                                                                                                $scopedTargetPaths
     *
     * @return array<string, int>
     */
    private function buildFolderCountsFromRawNodes(
        ProfileConfig $profile,
        VolumeConfig $volume,
        array $rawTree,
        array $visibleNodes,
        ?array $scopedTargetPaths = null,
    ): array {
        if (!$this->isFolderCountEnabled($profile) || $visibleNodes === []) {
            return [];
        }

        $voterFilteredTree = $this->authorizer->hasAuthChecker() && $profile->isVoterEnabled() && $this->hasExternalVoters;
        if (!$voterFilteredTree) {
            return $this->extractDirectCountsFromRawNodes($profile, $visibleNodes);
        }

        $mode = $this->resolveFolderCountMode($profile);
        $rawChildrenByParent = [];
        foreach ($rawTree as $raw) {
            $rawChildrenByParent[$raw['parent']][] = $raw['path'];
        }

        $isCloudTruncated = !$volume->isLocalFilesystem() && $this->hasTruncatedTreeCounts($rawTree);
        $deepBoundaryPaths = [];
        if (!$isCloudTruncated) {
            foreach ($visibleNodes as $raw) {
                $path = $raw['path'];
                if ($mode === 'items' && $scopedTargetPaths !== null && !isset($scopedTargetPaths[$path])) {
                    continue;
                }
                $rec = $raw['recursiveFileCount'];
                $dirFiles = $raw['directFileCount'];
                $dirItems = $raw['directItemCount'];
                $isDeepBoundary = match ($mode) {
                    'files' => $dirFiles === null,
                    'items' => $dirFiles === null || $dirItems === null || (($rawChildrenByParent[$path] ?? []) === [] && $dirItems > $dirFiles),
                    default => ($rawChildrenByParent[$path] ?? []) === []
                        && ($rec === null || $dirFiles === null || $dirItems === null || $rec > $dirFiles || $dirItems > $dirFiles),
                };
                if ($isDeepBoundary) {
                    $deepBoundaryPaths[$path] = true;
                }
            }
        }

        /** @var array<string, ?int> $visibleChildCount */
        $visibleChildCount = [];
        /** @var array<string, ?int> $directFiles */
        $directFiles = [];
        $childrenByParent = [];

        $filesystem = $deepBoundaryPaths !== [] ? $this->volumeRegistry->getFilesystem($profile, $volume->name) : null;
        $volumeScope = $this->resolveVolumeCacheScope($profile, $volume);
        $deepBudget = self::MAX_COUNT_DIRS;

        $canonicalToPeek = [];
        foreach ($visibleNodes as $raw) {
            $path = $raw['path'];
            if (
                ($mode === 'items' && $scopedTargetPaths !== null && !isset($scopedTargetPaths[$path]))
                || isset($deepBoundaryPaths[$path])
                || $raw['directFileCount'] === null
                || $raw['directFileCount'] === 0
                || ($raw['directFileNames'] ?? null) !== null
            ) {
                continue;
            }
            $dirCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $path, $profile->basePath);
            $memoKey = $this->buildRequestDirMemoKey($profile, $dirCanonical);
            if (!isset($this->requestCloudDirEntries[$memoKey])) {
                $canonicalToPeek[] = $dirCanonical;
            }
        }
        $prefetchedDirEntries = $canonicalToPeek !== []
            ? $this->cacheManager->peekMany($profile, $canonicalToPeek, $volumeScope, null, $volume->cacheTtl)
            : [];

        foreach ($visibleNodes as $raw) {
            $path = $raw['path'];
            $parent = $raw['parent'];
            if ($mode === 'items' && $scopedTargetPaths !== null && !isset($scopedTargetPaths[$path])) {
                $visibleChildCount[$parent] = ($visibleChildCount[$parent] ?? 0) + 1;
                $childrenByParent[$parent][] = $path;
                continue;
            }
            if (!isset($deepBoundaryPaths[$path])) {
                $directFiles[$path] = $this->resolveVoterFilteredDirectFileCount(
                    $profile,
                    $volume,
                    $path,
                    $raw['directFileCount'],
                    $raw['directFileNames'] ?? null,
                    $volumeScope,
                    $prefetchedDirEntries,
                );
            } else {
                $directFiles[$path] = $raw['directFileCount'];
            }
            $visibleChildCount[$parent] = ($visibleChildCount[$parent] ?? 0) + 1;
            $childrenByParent[$parent][] = $path;
        }

        /** @var array<string, ?int> $recursiveTotals */
        $recursiveTotals = [];
        /** @var array<string, bool> $itemsTruncated */
        $itemsTruncated = [];
        $needsRecursiveCount = $mode !== 'files' && $mode !== 'items';
        foreach (array_reverse($visibleNodes) as $raw) {
            $path = $raw['path'];
            if ($mode === 'items' && $scopedTargetPaths !== null && !isset($scopedTargetPaths[$path])) {
                continue;
            }
            if (isset($deepBoundaryPaths[$path]) && $filesystem !== null) {
                $deep = $this->countDeepSubtreeVoterAware($filesystem, $profile, $volume, $path, 0, $deepBudget, null, null, $needsRecursiveCount);
                $directFiles[$path] = $deep['directFiles'];
                $visibleChildCount[$path] = $deep['directFolders'];
                $itemsTruncated[$path] = $deep['directFolders'] === null;
                $recursiveTotals[$path] = $deep['truncated'] ? null : $deep['recursiveFiles'];
                continue;
            }
            $baseDirect = $directFiles[$path] ?? null;
            $rawDirectFiles = $raw['directFileCount'];
            $rawRec = $raw['recursiveFileCount'];
            $rawDirItems = $raw['directItemCount'];
            $expectedRawSubdirs = ($rawDirItems !== null && $rawDirectFiles !== null) ? max(0, $rawDirItems - $rawDirectFiles) : null;
            $emittedRawSubdirs = count($rawChildrenByParent[$path] ?? []);
            $missingDirectSubdirs = $rawDirItems === null || ($expectedRawSubdirs !== null && $emittedRawSubdirs < $expectedRawSubdirs);
            $itemsTruncated[$path] = $missingDirectSubdirs;
            if ($baseDirect === null || $rawRec === null || $missingDirectSubdirs) {
                $recursiveTotals[$path] = null;
                continue;
            }
            $sum = $baseDirect;
            $hasUnknownChild = false;
            foreach ($childrenByParent[$path] ?? [] as $childPath) {
                $childTotal = $recursiveTotals[$childPath] ?? null;
                if ($childTotal === null) {
                    $hasUnknownChild = true;
                    break;
                }
                $sum += $childTotal;
            }
            $recursiveTotals[$path] = $hasUnknownChild ? null : $sum;
        }

        $map = [];
        foreach ($visibleNodes as $raw) {
            $path = $raw['path'];
            $direct = $directFiles[$path] ?? null;
            $childCount = $visibleChildCount[$path] ?? 0;
            $resolved = match ($mode) {
                'files' => $direct,
                'items' => ($direct !== null && !($itemsTruncated[$path] ?? false)) ? ($direct + $childCount) : null,
                default => $recursiveTotals[$path] ?? null,
            };
            if ($resolved !== null) {
                $map[$path] = $resolved;
            }
        }

        return $map;
    }

    /**
     * Resolves a voter-accurate direct file count for a visible folder in pure RAM from cached
     * raw tree file names (or a warm directory cache entry), preserving zero-I/O warm-cache hits
     * while never disclosing denied files inside visible folders.
     *
     * @param list<string>|null         $cachedFileNames
     * @param array<string, mixed>|null $prefetchedDirEntries
     */
    private function resolveVoterFilteredDirectFileCount(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $dirPath,
        ?int $rawDirectFileCount,
        ?array $cachedFileNames,
        string $volumeScope,
        ?array $prefetchedDirEntries = null,
    ): ?int {
        if ($rawDirectFileCount === 0) {
            return 0;
        }
        if ($rawDirectFileCount === null) {
            return null;
        }

        if ($cachedFileNames !== null) {
            $prefix = $dirPath === '' ? '' : $dirPath . '/';
            $count = 0;
            foreach ($cachedFileNames as $fileName) {
                if ($this->isViewGrantedCached($profile, $volume, $prefix . $fileName)) {
                    ++$count;
                }
            }

            return $count;
        }

        $dirCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $dirPath, $profile->basePath);
        $memoKey = $this->buildRequestDirMemoKey($profile, $dirCanonical);
        if (isset($this->requestCloudDirEntries[$memoKey])) {
            $entries = $this->requestCloudDirEntries[$memoKey];
        } elseif ($prefetchedDirEntries !== null) {
            $entries = $prefetchedDirEntries[$dirCanonical] ?? null;
        } else {
            $cached = $this->cacheManager->peek($profile, $dirCanonical, $volumeScope, null, $volume->cacheTtl);
            $entries = $cached['hit'] ? $cached['data'] : null;
        }
        if (!is_array($entries)) {
            return null;
        }

        $count = 0;
        foreach ($entries as $entry) {
            if (
                !is_array($entry)
                || ($entry['kind'] ?? '') === 'folder'
                || ($entry['isFolder'] ?? false) === true
            ) {
                continue;
            }
            $entryPath = is_string($entry['path'] ?? null) ? $entry['path'] : '';
            if ($entryPath !== '' && $this->isViewGrantedCached($profile, $volume, $entryPath)) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int}> $visibleNodes
     *
     * @return array<string, int>
     */
    private function extractDirectCountsFromRawNodes(ProfileConfig $profile, array $visibleNodes): array
    {
        if (!$this->isFolderCountEnabled($profile)) {
            return [];
        }

        $field = match ($this->resolveFolderCountMode($profile)) {
            'files' => 'directFileCount',
            'items' => 'directItemCount',
            default => 'recursiveFileCount',
        };

        $map = [];
        foreach ($visibleNodes as $raw) {
            $count = $raw[$field];
            if ($count !== null) {
                $map[$raw['path']] = $count;
            }
        }

        return $map;
    }

    private function resolveFolderCountMode(ProfileConfig $profile): string
    {
        return is_string($profile->ui['folder_count_mode'] ?? null)
            ? $profile->ui['folder_count_mode']
            : 'recursive_files';
    }

    private function isFolderCountEnabled(ProfileConfig $profile): bool
    {
        return ($profile->ui['show_folder_item_count'] ?? true) === true;
    }

    private function shouldResolveFolderCounts(ProfileConfig $profile): bool
    {
        return $this->isFolderCountEnabled($profile);
    }

    /**
     * @param list<array<string, mixed>> $candidates
     * @param list<array<string, mixed>> $rawMatches
     */
    private function flushRecursiveMetaCandidates(
        array $candidates,
        array &$rawMatches,
        string $foldedQuery,
        int $maxResults,
        bool $canPreloadMeta,
    ): void {
        if ($canPreloadMeta && method_exists($this->metadataStorage, 'preload')) {
            $keys = [];
            foreach ($candidates as $cand) {
                $keys[] = (string) $cand['canonicalPath'];
            }
            $this->metadataStorage->preload($keys);
        }

        foreach ($candidates as $cand) {
            if (count($rawMatches) >= $maxResults) {
                break;
            }
            $canonical = (string) $cand['canonicalPath'];
            $meta = $this->metadataStorage->get($canonical);
            if (!$meta->isEmpty() && $meta->matchesSearch($foldedQuery)) {
                $rawMatches[] = $cand;
            }
        }
    }

    private function resolveVolumeCacheScope(ProfileConfig $profile, VolumeConfig $volume): string
    {
        $rootCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath);

        return $this->cacheManager->resolveVolumeScopeForRoot($rootCanonical);
    }

    /**
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}> $out
     *
     * @return array{
     *     directFiles: ?int,
     *     directFileNames: list<string>|null,
     *     directFolders: ?int,
     *     recursiveFiles: ?int,
     *     truncated: bool
     * }
     */
    private function scanFullFolderTree(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $dirPath,
        int $depth,
        int $maxDepth,
        int &$nodeCount = 0,
        int &$countBudget = self::MAX_COUNT_DIRS,
        ?string $resolvedRootReal = null,
        ?string $currentDirAbs = null,
        int &$fileNameBudget = 0,
        array &$out = [],
    ): array {
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        if ($resolvedRootReal === null && $volume->isLocalFilesystem() && $volume->path !== null && $volume->path !== '') {
            $real = @realpath($volume->path);
            if (is_string($real)) {
                $resolvedRootReal = $real;
            }
        }
        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $childFolders = [];
        $directFiles = 0;
        $collectNames = $fileNameBudget > 0;
        /** @var list<string>|null $directFileNames */
        $directFileNames = $collectNames ? [] : null;
        $truncated = false;

        try {
            $localStep = $this->scanManagedLocalFolderStep(
                $profile,
                $volume,
                $filesystem,
                $dirPath,
                $resolvedRootReal,
                $currentDirAbs,
                $nodeCount,
                false,
                true,
                $fileNameBudget,
            );
            if ($localStep !== null) {
                $directFiles = $localStep['directFiles'];
                $directFileNames = $localStep['directFileNames'];
                $truncated = $localStep['truncated'];
                foreach ($localStep['childFolders'] as $cf) {
                    $childFolders[] = [
                        'name' => $cf['name'],
                        'path' => $cf['path'],
                        'parent' => $dirPath,
                        'canonicalPath' => PathNormalizer::joinCanonicalRoot($rootPrefix, $cf['path']),
                        'abs' => $cf['abs'],
                    ];
                }
            } else {
                /** @var StorageAttributes $attributes */
                foreach ($filesystem->listContents($dirPath, false) as $attributes) {
                    try {
                        $itemPath = $this->pathNormalizer->normalizeFastCloudKey($attributes->path());
                    } catch (InvalidPathException) {
                        continue;
                    }

                    $name = PathNormalizer::basenameUtf8($itemPath);
                    if ($this->fileSecurityGuard->isChildSegmentIgnored($itemPath, $name, $profile)) {
                        continue;
                    }

                    if (!$attributes instanceof DirectoryAttributes) {
                        ++$directFiles;
                        if ($directFileNames !== null) {
                            if (count($directFileNames) < self::MAX_CACHED_FILE_NAMES_PER_DIR && $fileNameBudget > 0) {
                                $directFileNames[] = $name;
                                --$fileNameBudget;
                            } else {
                                $directFileNames = null;
                            }
                        }
                        continue;
                    }

                    if ($nodeCount >= self::MAX_GRAPH_NODES) {
                        $truncated = true;
                        continue;
                    }
                    ++$nodeCount;

                    $childFolders[] = [
                        'name' => $name,
                        'path' => $itemPath,
                        'parent' => $dirPath,
                        'canonicalPath' => PathNormalizer::joinCanonicalRoot($rootPrefix, $itemPath),
                        'abs' => null,
                    ];
                }
            }
        } catch (Throwable $e) {
            if ($depth === 0) {
                throw $e;
            }

            return [
                'directFiles' => null,
                'directFileNames' => null,
                'directFolders' => null,
                'recursiveFiles' => null,
                'truncated' => true,
            ];
        }

        $this->sortNamedRowsNaturally($childFolders, $profile->locale);

        $recursiveFiles = $directFiles;
        $localTruncated = $truncated;
        $subtreeTruncated = false;
        $hasNullSubtree = $localTruncated;

        foreach ($childFolders as $folder) {
            $slot = count($out);
            $nodeRow = [
                'name' => $folder['name'],
                'path' => $folder['path'],
                'parent' => $folder['parent'],
                'canonicalPath' => $folder['canonicalPath'],
                'depth' => $depth,
                'directFileCount' => null,
                'directItemCount' => null,
                'recursiveFileCount' => null,
            ];
            $out[] = $nodeRow;

            $childAbs = is_string($folder['abs'] ?? null) ? $folder['abs'] : null;
            if ($depth + 1 < $maxDepth) {
                $sub = $this->scanFullFolderTree($profile, $volume, $folder['path'], $depth + 1, $maxDepth, $nodeCount, $countBudget, $resolvedRootReal, $childAbs, $fileNameBudget, $out);
            } else {
                $sub = $this->countDeepSubtree($filesystem, $profile, $volume, $folder['path'], 0, $countBudget, $resolvedRootReal, $childAbs);
            }

            if ($sub['truncated']) {
                $subtreeTruncated = true;
            }
            $nodeRec = $sub['truncated'] ? null : $sub['recursiveFiles'];
            if ($nodeRec === null) {
                $hasNullSubtree = true;
            } else {
                $recursiveFiles += $nodeRec;
            }
            $dirItems = ($sub['directFiles'] !== null && $sub['directFolders'] !== null)
                ? ($sub['directFiles'] + $sub['directFolders'])
                : null;

            $nodeRow['directFileCount'] = $sub['directFiles'];
            $nodeRow['directItemCount'] = $dirItems;
            $nodeRow['recursiveFileCount'] = $nodeRec;
            if (array_key_exists('directFileNames', $sub)) {
                $nodeRow['directFileNames'] = $sub['directFileNames'];
            }
            $out[$slot] = $nodeRow;
        }

        return [
            'directFiles' => $directFiles,
            'directFileNames' => $directFileNames,
            'directFolders' => $localTruncated ? null : count($childFolders),
            'recursiveFiles' => ($localTruncated || $subtreeTruncated || $hasNullSubtree) ? null : $recursiveFiles,
            'truncated' => $localTruncated || $subtreeTruncated,
        ];
    }

    /**
     * Bounded recursive counter for folders deeper than sidebar display depth.
     *
     * @return array{directFiles: ?int, directFolders: ?int, recursiveFiles: ?int, truncated: bool}
     */
    private function countDeepSubtree(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $dirPath,
        int $relDepth,
        int &$budget,
        ?string $resolvedRootReal = null,
        ?string $currentDirAbs = null,
    ): array {
        if ($relDepth > self::MAX_COUNT_DEPTH || $budget <= 0) {
            return ['directFiles' => null, 'directFolders' => null, 'recursiveFiles' => null, 'truncated' => true];
        }
        --$budget;

        $directFiles = 0;
        /** @var list<array{path: string, abs: ?string}> $childDirs */
        $childDirs = [];

        try {
            $unusedNodes = 0;
            $localStep = $this->scanManagedLocalFolderStep(
                $profile,
                $volume,
                $filesystem,
                $dirPath,
                $resolvedRootReal,
                $currentDirAbs,
                $unusedNodes,
                false,
                false,
            );
            if ($localStep !== null) {
                $directFiles = $localStep['directFiles'];
                foreach ($localStep['childFolders'] as $cf) {
                    $childDirs[] = ['path' => $cf['path'], 'abs' => $cf['abs']];
                }
            } else {
                /** @var StorageAttributes $attributes */
                foreach ($filesystem->listContents($dirPath, false) as $attributes) {
                    try {
                        $itemPath = $this->pathNormalizer->normalizeFastCloudKey($attributes->path());
                    } catch (InvalidPathException) {
                        continue;
                    }
                    if ($this->fileSecurityGuard->isChildSegmentIgnored($itemPath, PathNormalizer::basenameUtf8($itemPath), $profile)) {
                        continue;
                    }
                    if (!$attributes instanceof DirectoryAttributes) {
                        ++$directFiles;
                    } else {
                        $childDirs[] = ['path' => $itemPath, 'abs' => null];
                    }
                }
            }
        } catch (Throwable) {
            return ['directFiles' => null, 'directFolders' => null, 'recursiveFiles' => null, 'truncated' => true];
        }

        $recursiveFiles = $directFiles;
        $truncated = false;
        foreach ($childDirs as $childDir) {
            $sub = $this->countDeepSubtree($filesystem, $profile, $volume, $childDir['path'], $relDepth + 1, $budget, $resolvedRootReal, $childDir['abs']);
            if ($sub['truncated'] || $sub['recursiveFiles'] === null) {
                $truncated = true;
            } else {
                $recursiveFiles += $sub['recursiveFiles'];
            }
        }

        return [
            'directFiles' => $directFiles,
            'directFolders' => count($childDirs),
            'recursiveFiles' => $truncated ? null : $recursiveFiles,
            'truncated' => $truncated,
        ];
    }

    /**
     * Single-pass managed-local folder scanner for tree and deep-count operations: avoids per-subfolder
     * `realpath()`, prunes ignored/dotfile/.trash entries BEFORE `@lstat()`, counts files inline without
     * per-file array allocations, and forwards verified child `$abs` paths down the recursion.
     *
     * @return array{directFiles: int, directFileNames: list<string>|null, childFolders: list<array{name: string, path: string, abs: string}>, truncated: bool}|null
     */
    private function scanManagedLocalFolderStep(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $dirPath,
        ?string $resolvedRootReal,
        ?string $currentDirAbs,
        int &$nodeCount,
        bool $checkVoters,
        bool $enforceNodeCap,
        int &$fileNameBudget = 0,
    ): ?array {
        $dirReal = $currentDirAbs ?? $this->volumeRegistry->resolveManagedLocalDirectory($volume, $filesystem, $dirPath, $resolvedRootReal);
        if ($dirReal === null) {
            return null;
        }

        $rawEntries = @scandir($dirReal, SCANDIR_SORT_NONE);
        if (!is_array($rawEntries)) {
            return null;
        }

        $dirAbsPrefix = rtrim($dirReal, '/\\') . DIRECTORY_SEPARATOR;
        $trimmedDir = trim(str_replace('\\', '/', $dirPath), '/');
        $parentDepth = $trimmedDir === '' ? 0 : (substr_count($trimmedDir, '/') + 1);
        if ($parentDepth >= 32) {
            return [
                'directFiles' => 0,
                'directFileNames' => $fileNameBudget > 0 ? [] : null,
                'childFolders' => [],
                'truncated' => false,
            ];
        }
        $relPrefix = $trimmedDir !== '' ? $trimmedDir . '/' : '';
        $directFiles = 0;
        /** @var list<string>|null $directFileNames */
        $directFileNames = $fileNameBudget > 0 ? [] : null;
        $childFolders = [];
        $truncated = false;

        foreach ($rawEntries as $rawName) {
            if ($rawName === '.' || $rawName === '..' || str_starts_with($rawName, ' ') || str_ends_with($rawName, ' ')) {
                continue;
            }
            try {
                $normalizedName = $this->pathNormalizer->normalizeSingleSegment($rawName);
            } catch (InvalidPathException) {
                continue;
            }
            $itemPath = $relPrefix . $normalizedName;
            if (strlen($itemPath) > 1024 && (strlen($itemPath) > 3072 || mb_strlen($itemPath, 'UTF-8') > 1024)) {
                continue;
            }
            if ($this->fileSecurityGuard->isChildSegmentIgnoredWithVerifiedParent($itemPath, $trimmedDir, $normalizedName, $profile)) {
                continue;
            }

            $childAbs = $dirAbsPrefix . $rawName;
            $stat = $this->statConfinedLocalChild($childAbs);
            if ($stat === null) {
                continue;
            }

            if (!$stat['isDir']) {
                if (!$checkVoters || !$this->hasExternalVoters || $this->isViewGrantedCached($profile, $volume, $itemPath)) {
                    ++$directFiles;
                    if ($directFileNames !== null) {
                        if (count($directFileNames) < self::MAX_CACHED_FILE_NAMES_PER_DIR && $fileNameBudget > 0) {
                            $directFileNames[] = $normalizedName;
                            --$fileNameBudget;
                        } else {
                            $directFileNames = null;
                        }
                    }
                }
                continue;
            }

            if ($checkVoters && !$this->isViewGrantedCached($profile, $volume, $itemPath)) {
                continue;
            }
            if ($enforceNodeCap) {
                if ($nodeCount >= self::MAX_GRAPH_NODES) {
                    $truncated = true;
                    continue;
                }
                ++$nodeCount;
            }

            $childFolders[] = [
                'name' => $normalizedName,
                'path' => $itemPath,
                'abs' => $childAbs,
            ];
        }

        return [
            'directFiles' => $directFiles,
            'directFileNames' => $directFileNames,
            'childFolders' => $childFolders,
            'truncated' => $truncated,
        ];
    }

    /**
     * Stats a direct child of a verified local directory using a single `@lstat()` syscall, accepting
     * strictly regular files and non-junction directories (skipping symlinks, NTFS junctions, FIFOs,
     * Unix sockets, and device nodes).
     *
     * @return array{isDir: bool, size: int, mtime: int, ctime: int}|null
     */
    private function statConfinedLocalChild(string $childAbs): ?array
    {
        return ManagedLocalScanner::statConfinedChild($childAbs);
    }

    /**
     * Managed-local pruned BFS recursive search: skips `.trash`, dotfiles, `exclude_patterns`, and
     * Voter-denied subdirectories BEFORE descending so excluded trees never exhaust `MAX_RECURSIVE_ITERATIONS`.
     *
     * @param list<array<string, mixed>> $rawMatches
     * @param list<array<string, mixed>> $pendingMetaCandidates
     */
    private function searchManagedLocalRecursive(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanBase,
        string $query,
        string $typeFilter,
        int $maxResults,
        bool $canPreloadMeta,
        array &$rawMatches,
        array &$pendingMetaCandidates,
    ): bool {
        $baseDirReal = $this->volumeRegistry->resolveManagedLocalDirectory($volume, $filesystem, $cleanBase);
        if ($baseDirReal === null) {
            return false;
        }

        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $baseDepth = $cleanBase === '' ? 0 : (substr_count($cleanBase, '/') + 1);
        $queue = [['rel' => $cleanBase, 'abs' => $baseDirReal, 'depth' => $baseDepth]];
        $qIdx = 0;
        $iterations = 0;
        $scanned = 0;
        $rawVisited = 0;
        $maxRawVisited = self::MAX_RECURSIVE_ITERATIONS * 4;

        while (isset($queue[$qIdx])) {
            $current = $queue[$qIdx];
            unset($queue[$qIdx]);
            ++$qIdx;

            if ($rawVisited >= $maxRawVisited || $iterations >= self::MAX_RECURSIVE_ITERATIONS || $scanned >= self::MAX_RECURSIVE_SCAN || count($rawMatches) >= $maxResults) {
                break;
            }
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

            foreach ($rawNames as $name) {
                if ($name === '.' || $name === '..' || str_starts_with($name, ' ') || str_ends_with($name, ' ')) {
                    continue;
                }
                if (++$rawVisited > $maxRawVisited || $iterations >= self::MAX_RECURSIVE_ITERATIONS || $scanned >= self::MAX_RECURSIVE_SCAN || count($rawMatches) >= $maxResults) {
                    break;
                }

                try {
                    $normalizedName = $this->pathNormalizer->normalizeSingleSegment($name);
                } catch (InvalidPathException) {
                    continue;
                }
                $itemPath = $relPrefix . $normalizedName;
                if (strlen($itemPath) > 1024 && (strlen($itemPath) > 3072 || mb_strlen($itemPath, 'UTF-8') > 1024)) {
                    continue;
                }

                // Prune ignored/dotfile/.trash directories BEFORE stat/descent and before consuming scan budget.
                if ($this->fileSecurityGuard->isChildSegmentIgnored($itemPath, $normalizedName, $profile)) {
                    continue;
                }

                $childAbs = $absPrefix . $name;
                $stat = $this->statConfinedLocalChild($childAbs);
                if ($stat === null) {
                    continue;
                }

                if (!$this->isViewGrantedCached($profile, $volume, $itemPath)) {
                    continue;
                }

                ++$iterations;
                ++$scanned;

                if ($stat['isDir'] && $childDepth < 32) {
                    $queue[] = ['rel' => $itemPath, 'abs' => $childAbs, 'depth' => $childDepth];
                }

                $entry = $this->buildManagedLocalRawEntry($volume, $profile, $itemPath, $normalizedName, $stat, $rootPrefix);
                if (!$this->matchesRawTypeFilter($entry, $typeFilter)) {
                    continue;
                }

                if ($query === '' || str_contains(UnicodeHelper::foldForSearch($normalizedName), $query)) {
                    $rawMatches[] = $entry;
                    continue;
                }

                $pendingMetaCandidates[] = $entry;
                if (count($pendingMetaCandidates) >= 250) {
                    $this->flushRecursiveMetaCandidates($pendingMetaCandidates, $rawMatches, $query, $maxResults, $canPreloadMeta);
                    $pendingMetaCandidates = [];
                }
            }
        }

        return true;
    }

    /**
     * @param array{isDir: bool, size: int, mtime: int, ctime: int} $stat
     *
     * @return array<string, mixed>
     */
    private function buildManagedLocalRawEntry(
        VolumeConfig $volume,
        ProfileConfig $profile,
        string $itemPath,
        string $name,
        array $stat,
        ?string $rootPrefix = null,
    ): array {
        $canonicalPath = $rootPrefix !== null
            ? PathNormalizer::joinCanonicalRoot($rootPrefix, $itemPath)
            : $this->pathNormalizer->buildCanonicalKey($volume, $itemPath, $profile->basePath);
        if ($stat['isDir']) {
            return [
                'kind' => 'folder',
                'name' => $name,
                'path' => $itemPath,
                'canonicalPath' => $canonicalPath,
                'lastModified' => $stat['mtime'],
            ];
        }

        $ext = PathNormalizer::extensionUtf8($name);

        return [
            'kind' => 'file',
            'name' => $name,
            'path' => $itemPath,
            'canonicalPath' => $canonicalPath,
            'size' => $stat['size'],
            'extension' => $ext,
            'category' => $this->detectCategory($ext),
            'lastModified' => $stat['mtime'],
            'createdAt' => $stat['ctime'] > 0 ? $stat['ctime'] : null,
        ];
    }

    private function isManagedLocalVolume(ProfileConfig $profile, VolumeConfig $volume): bool
    {
        if (!$volume->isLocalFilesystem() || $volume->path === null || $volume->path === '') {
            return false;
        }

        return $this->volumeRegistry->isManagedLocalFilesystem($volume, $this->volumeRegistry->getFilesystem($profile, $volume->name));
    }

    /**
     * Computes folder item count when browsing deeper than MAX_TREE_NODES or maxDepth.
     */
    private function countFolderOnDemand(ProfileConfig $profile, VolumeConfig $volume, string $folderPath, int &$budget): ?int
    {
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $mode = $this->resolveFolderCountMode($profile);
        $recursive = $mode !== 'files' && $mode !== 'items';
        $summary = $this->countDeepSubtreeVoterAware($filesystem, $profile, $volume, $folderPath, 0, $budget, null, null, $recursive);

        return match ($mode) {
            'files' => $summary['directFiles'],
            'items' => ($summary['directFiles'] !== null && $summary['directFolders'] !== null)
                ? ($summary['directFiles'] + $summary['directFolders'])
                : null,
            default => $summary['truncated'] ? null : $summary['recursiveFiles'],
        };
    }

    /**
     * @return array{directFiles: ?int, directFolders: ?int, recursiveFiles: ?int, truncated: bool}
     */
    private function countDeepSubtreeVoterAware(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $dirPath,
        int $relDepth,
        int &$budget,
        ?string $resolvedRootReal = null,
        ?string $currentDirAbs = null,
        bool $recursive = true,
    ): array {
        if ($relDepth > self::MAX_COUNT_DEPTH || $budget <= 0) {
            return ['directFiles' => null, 'directFolders' => null, 'recursiveFiles' => null, 'truncated' => true];
        }
        --$budget;

        $directFiles = 0;
        /** @var list<array{path: string, abs: ?string}> $childDirs */
        $childDirs = [];
        try {
            $unusedNodes = 0;
            $localStep = $this->scanManagedLocalFolderStep(
                $profile,
                $volume,
                $filesystem,
                $dirPath,
                $resolvedRootReal,
                $currentDirAbs,
                $unusedNodes,
                true,
                false,
            );
            if ($localStep !== null) {
                $directFiles = $localStep['directFiles'];
                foreach ($localStep['childFolders'] as $cf) {
                    $childDirs[] = ['path' => $cf['path'], 'abs' => $cf['abs']];
                }
            } else {
                /** @var StorageAttributes $attributes */
                foreach ($filesystem->listContents($dirPath, false) as $attributes) {
                    try {
                        $itemPath = $this->pathNormalizer->normalizeFastCloudKey($attributes->path());
                    } catch (InvalidPathException) {
                        continue;
                    }
                    if ($this->fileSecurityGuard->isChildSegmentIgnored($itemPath, PathNormalizer::basenameUtf8($itemPath), $profile)) {
                        continue;
                    }
                    if (!$attributes instanceof DirectoryAttributes) {
                        if (!$this->hasExternalVoters || $this->isViewGrantedCached($profile, $volume, $itemPath)) {
                            ++$directFiles;
                        }
                    } elseif ($this->isViewGrantedCached($profile, $volume, $itemPath)) {
                        $childDirs[] = ['path' => $itemPath, 'abs' => null];
                    }
                }
            }
        } catch (Throwable) {
            return ['directFiles' => null, 'directFolders' => null, 'recursiveFiles' => null, 'truncated' => true];
        }

        if (!$recursive) {
            return [
                'directFiles' => $directFiles,
                'directFolders' => count($childDirs),
                'recursiveFiles' => null,
                'truncated' => false,
            ];
        }

        $recursiveFiles = $directFiles;
        $truncated = false;
        foreach ($childDirs as $childDir) {
            $sub = $this->countDeepSubtreeVoterAware($filesystem, $profile, $volume, $childDir['path'], $relDepth + 1, $budget, $resolvedRootReal, $childDir['abs'], true);
            if ($sub['truncated'] || $sub['recursiveFiles'] === null) {
                $truncated = true;
            } else {
                $recursiveFiles += $sub['recursiveFiles'];
            }
        }

        return [
            'directFiles' => $directFiles,
            'directFolders' => count($childDirs),
            'recursiveFiles' => $truncated ? null : $recursiveFiles,
            'truncated' => $truncated,
        ];
    }

    /**
     * Single-pass cloud/object-storage tree scanner (avoids O(F) sequential HTTP ListObjectsV2 calls).
     *
     * @return list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}>
     */
    private function scanCloudFolderTree(ProfileConfig $profile, VolumeConfig $volume, int $maxDepth): array
    {
        $volumeScope = $this->resolveVolumeCacheScope($profile, $volume);
        $writeToken = $this->cacheManager->captureWriteToken($profile, $volumeScope, $volume->cacheTtl);
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $trashDir = $this->resolveCloudTrashDirectory($profile);
        $folders = [];
        $folderMtimes = [];
        $directFiles = [];
        /** @var array<string, list<string>|null> $directFileNamesByDir */
        $directFileNamesByDir = [];
        $cloudFileNameBudget = $this->hasExternalVoters ? self::MAX_CACHED_TREE_FILE_NAMES : 0;
        $directFolders = [];
        $filesByDir = [];
        $allCloudFiles = [];
        $seen = 0;
        $truncated = false;
        $quotaBytes = 0;
        $quotaFiles = 0;

        foreach ($filesystem->listContents('', true) as $attributes) {
            if (++$seen > self::MAX_CLOUD_TREE_ENTRIES) {
                $truncated = true;
                break;
            }
            try {
                $itemPath = $this->pathNormalizer->normalizeFastCloudKey($attributes->path());
            } catch (InvalidPathException) {
                continue;
            }
            if ($itemPath === '') {
                continue;
            }

            if ($attributes instanceof FileAttributes) {
                $lowerPath = UnicodeHelper::isPrintableAscii($itemPath)
                    ? strtolower($itemPath)
                    : mb_strtolower($itemPath, 'UTF-8');
                $inTrash = $trashDir !== '' && ($lowerPath === $trashDir || str_starts_with($lowerPath, $trashDir . '/'));
                if ($inTrash) {
                    $quotaBytes += (int) ($attributes->fileSize() ?? 0);
                    ++$quotaFiles;
                    continue;
                }
                if ($this->hasIgnoredSegment($itemPath, $profile)) {
                    continue;
                }
                $quotaBytes += (int) ($attributes->fileSize() ?? 0);
                ++$quotaFiles;
            } elseif ($this->hasIgnoredSegment($itemPath, $profile)) {
                continue;
            }
            $parent = PathNormalizer::dirnameUtf8($itemPath);
            $this->registerCloudAncestors($profile, $volume, $parent, $folders, $directFolders, $rootPrefix);
            if ($attributes instanceof DirectoryAttributes) {
                $this->registerCloudAncestors($profile, $volume, $itemPath, $folders, $directFolders, $rootPrefix);
                $folderMtimes[$itemPath] = $attributes->lastModified() ?? 0;
            }
            if (count($folders) > self::MAX_CLOUD_PREWARM_DIRS && $filesByDir !== []) {
                $filesByDir = [];
            }
            if ($attributes instanceof FileAttributes) {
                $directFiles[$parent] = ($directFiles[$parent] ?? 0) + 1;
                $name = PathNormalizer::basenameUtf8($itemPath);
                if ($this->hasExternalVoters) {
                    if (!array_key_exists($parent, $directFileNamesByDir)) {
                        $directFileNamesByDir[$parent] = [];
                    }
                    if ($directFileNamesByDir[$parent] !== null) {
                        if (count($directFileNamesByDir[$parent]) < self::MAX_CACHED_FILE_NAMES_PER_DIR && $cloudFileNameBudget > 0) {
                            $directFileNamesByDir[$parent][] = $name;
                            --$cloudFileNameBudget;
                        } else {
                            $directFileNamesByDir[$parent] = null;
                        }
                    }
                }
                $canCollectRaw = count($allCloudFiles) <= 2500;
                if ($canCollectRaw) {
                    $rawFile = $this->buildRawEntry($attributes, $volume, $profile, $itemPath, $name, $rootPrefix);
                    $allCloudFiles[] = $rawFile;
                    if (count($folders) <= self::MAX_CLOUD_PREWARM_DIRS && count($allCloudFiles) <= 2500) {
                        $filesByDir[$parent][] = $rawFile;
                    } elseif ($filesByDir !== []) {
                        $filesByDir = [];
                    }
                } elseif ($filesByDir !== []) {
                    $filesByDir = [];
                }
            }
        }

        $childrenByParent = [];
        foreach ($folders as $path => $meta) {
            $childrenByParent[$meta['parent']][] = $meta;
        }

        // Warm `__quota__`, `__cloud_deep_index__` (for <=2,500-file buckets; larger buckets build lazily on
        // first recursive search to avoid 2–10 MB cache serialization churn after every mutation), and <=250
        // per-folder raw listings (also capped at <=2,500 total files) in ONE batched cache write.
        if (!$truncated) {
            $batchEntries = [];
            if ($quotaFiles <= self::MAX_CLOUD_TREE_ENTRIES) {
                $quotaKey = $this->pathNormalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_CACHE_KEY, $profile->basePath);
                $batchEntries[$quotaKey] = ['bytes' => $quotaBytes, 'capped' => false];
            }
            $withinFilePrewarmCap = count($allCloudFiles) <= 2500;
            if ($withinFilePrewarmCap) {
                $deepKey = $this->pathNormalizer->buildCanonicalKey($volume, self::DEEP_INDEX_CACHE_KEY, $profile->basePath);
                $batchEntries[$deepKey] = [
                    'complete' => true,
                    'entries' => $this->assembleCloudDeepEntries($folders, $folderMtimes, $allCloudFiles),
                ];
            }
            $volumeRootCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath);
            $volumeRootPrefix = PathNormalizer::buildCanonicalChildPrefix($volumeRootCanonical);
            foreach (array_keys($this->requestCloudDirEntries) as $existingKey) {
                if (str_starts_with($existingKey, $volumeRootCanonical . '|') || str_starts_with($existingKey, $volumeRootPrefix)) {
                    unset($this->requestCloudDirEntries[$existingKey]);
                }
            }
            foreach (array_keys($this->requestPrewarmedDirCanonicals) as $existingKey) {
                if (str_starts_with($existingKey, $volumeRootCanonical . '|') || str_starts_with($existingKey, $volumeRootPrefix)) {
                    unset($this->requestPrewarmedDirCanonicals[$existingKey]);
                }
            }
            $prewarmedDirEntries = [];
            if ($withinFilePrewarmCap && count($folders) <= self::MAX_CLOUD_PREWARM_DIRS) {
                $prewarmedDirEntries = $this->buildPrewarmedCloudDirectoryEntries($profile, $volume, $folders, $childrenByParent, $folderMtimes, $filesByDir);
                $batchEntries += $prewarmedDirEntries;
            }
            $persisted = false;
            if ($batchEntries !== []) {
                $persisted = $this->cacheManager->putMany($profile, $batchEntries, $volume->cacheTtl, $volumeScope, null, $writeToken);
                if ($persisted) {
                    $this->syncInvalidationEpoch();
                    if (count($this->requestPrewarmedDirCanonicals) >= 512) {
                        $this->requestPrewarmedDirCanonicals = [];
                    }
                    foreach (array_keys($prewarmedDirEntries) as $dirCanonical) {
                        $this->requestPrewarmedDirCanonicals[$this->buildRequestDirMemoKey($profile, $dirCanonical)] = true;
                    }
                }
            }
            if ($prewarmedDirEntries !== [] && ($persisted || !$this->isTreeCacheActive($profile, $volume))) {
                $this->syncInvalidationEpoch();
                if (count($this->requestCloudDirEntries) >= 512) {
                    $this->requestCloudDirEntries = [];
                }
                foreach ($prewarmedDirEntries as $dirCanonical => $dirEntries) {
                    $this->requestCloudDirEntries[$this->buildRequestDirMemoKey($profile, $dirCanonical)] = $dirEntries;
                }
            }
        }

        $nodes = [];
        $nodeCount = 0;
        $this->flattenSortedCloudNodes('', 0, $maxDepth, $profile->locale, $childrenByParent, $directFiles, $directFolders ?? [], $nodes, $nodeCount, $truncated, $directFileNamesByDir);

        return $nodes;
    }

    /**
     * @param array<string, array{name: string, path: string, parent: string, canonicalPath: string}>       $folders
     * @param array<string, list<array{name: string, path: string, parent: string, canonicalPath: string}>> $childrenByParent
     * @param array<string, int>                                                                            $folderMtimes
     * @param array<string, list<array<string, mixed>>>                                                     $filesByDir
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function buildPrewarmedCloudDirectoryEntries(
        ProfileConfig $profile,
        VolumeConfig $volume,
        array $folders,
        array $childrenByParent,
        array $folderMtimes,
        array $filesByDir,
    ): array {
        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $dirPaths = array_merge([''], array_keys($folders));
        $batchEntries = [];
        foreach ($dirPaths as $dirPath) {
            $dirPathStr = (string) $dirPath;
            $entries = [];
            foreach ($childrenByParent[$dirPathStr] ?? [] as $childMeta) {
                $entries[] = [
                    'kind' => 'folder',
                    'name' => $childMeta['name'],
                    'path' => $childMeta['path'],
                    'canonicalPath' => $childMeta['canonicalPath'],
                    'lastModified' => $folderMtimes[$childMeta['path']] ?? 0,
                ];
            }
            foreach ($filesByDir[$dirPathStr] ?? [] as $fileEntry) {
                $entries[] = $fileEntry;
            }
            $dirCanonical = PathNormalizer::joinCanonicalRoot($rootPrefix, $dirPathStr);
            $batchEntries[$dirCanonical] = $this->attachSortKeys($entries, $profile->locale);
        }

        return $batchEntries;
    }

    private function resolveCloudTrashDirectory(ProfileConfig $profile): string
    {
        $raw = is_string($profile->trash['directory'] ?? null) ? $profile->trash['directory'] : '.trash';
        try {
            return mb_strtolower($this->pathNormalizer->normalize($raw), 'UTF-8');
        } catch (Throwable) {
            return '.trash';
        }
    }

    /**
     * @param array<string, array{name: string, path: string, parent: string, canonicalPath: string}> $folders
     * @param array<string, int>|null                                                                 $directFolders
     */
    private function registerCloudAncestors(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $folderPath,
        array &$folders,
        ?array &$directFolders = null,
        ?string $rootPrefix = null,
    ): void {
        $resolvedRoot = $rootPrefix ?? $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $cursor = $folderPath;
        while ($cursor !== '' && !isset($folders[$cursor])) {
            $parent = PathNormalizer::dirnameUtf8($cursor);
            $folders[$cursor] = [
                'name' => PathNormalizer::basenameUtf8($cursor),
                'path' => $cursor,
                'parent' => $parent,
                'canonicalPath' => PathNormalizer::joinCanonicalRoot($resolvedRoot, $cursor),
            ];
            if ($directFolders !== null) {
                $directFolders[$parent] = ($directFolders[$parent] ?? 0) + 1;
            }
            $cursor = $parent;
        }
    }

    /**
     * @param array<string, list<array{name: string, path: string, parent: string, canonicalPath: string}>>                                                                                                           $childrenByParent
     * @param array<string, int>                                                                                                                                                                                      $directFiles
     * @param array<string, int>                                                                                                                                                                                      $directFolders
     * @param list<array{name: string, path: string, parent: string, canonicalPath: string, depth: int, directFileCount: ?int, directItemCount: ?int, recursiveFileCount: ?int, directFileNames?: list<string>|null}> $out
     * @param array<string, list<string>|null>                                                                                                                                                                        $directFileNamesByDir
     */
    private function flattenSortedCloudNodes(
        string $parentPath,
        int $depth,
        int $maxDepth,
        ?string $locale,
        array $childrenByParent,
        array $directFiles,
        array $directFolders,
        array &$out,
        int &$nodeCount,
        bool $cloudTruncated = false,
        array $directFileNamesByDir = [],
    ): ?int {
        $children = $childrenByParent[$parentPath] ?? [];
        $this->sortNamedRowsNaturally($children, $locale);

        /** @var int|null $sumRecursive */
        $sumRecursive = $cloudTruncated ? null : ($directFiles[$parentPath] ?? 0);
        foreach ($children as $folder) {
            $path = $folder['path'];
            $emitNode = $depth < $maxDepth && $nodeCount < self::MAX_GRAPH_NODES;
            $slot = null;
            $nodeRow = null;
            if ($emitNode) {
                ++$nodeCount;
                $slot = count($out);
                $nodeRow = [
                    'name' => $folder['name'],
                    'path' => $path,
                    'parent' => $folder['parent'],
                    'canonicalPath' => $folder['canonicalPath'],
                    'depth' => $depth,
                    'directFileCount' => $cloudTruncated ? null : ($directFiles[$path] ?? 0),
                    'directItemCount' => $cloudTruncated ? null : (($directFiles[$path] ?? 0) + ($directFolders[$path] ?? 0)),
                    'recursiveFileCount' => null,
                ];
                if ($this->hasExternalVoters) {
                    $nodeRow['directFileNames'] = $cloudTruncated ? null : (array_key_exists($path, $directFileNamesByDir) ? $directFileNamesByDir[$path] : []);
                }
                $out[] = $nodeRow;
            }
            $childRec = $this->flattenSortedCloudNodes($path, $depth + 1, $maxDepth, $locale, $childrenByParent, $directFiles, $directFolders, $out, $nodeCount, $cloudTruncated, $directFileNamesByDir);
            if ($childRec === null) {
                $sumRecursive = null;
            } elseif ($sumRecursive !== null) {
                $sumRecursive += $childRec;
            }
            if ($slot !== null && $nodeRow !== null && !$cloudTruncated) {
                $nodeRow['recursiveFileCount'] = $childRec;
                $out[$slot] = $nodeRow;
            }
        }

        return $sumRecursive;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scanRawDirectory(ProfileConfig $profile, VolumeConfig $volume, string $cleanPath): array
    {
        if ($this->volumeRegistry->isManagedLocalVolume($volume)) {
            $directDirReal = $this->volumeRegistry->resolveManagedLocalDirectoryDirect($volume, $cleanPath);
            if ($directDirReal !== null) {
                $localEntries = $this->scanManagedLocalRawDirectoryAt($profile, $volume, $cleanPath, $directDirReal);
                if ($localEntries !== null) {
                    return $localEntries;
                }
            }
        }

        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $localEntries = $this->tryScanManagedLocalRawDirectory($profile, $volume, $filesystem, $cleanPath);
        if ($localEntries !== null) {
            return $localEntries;
        }

        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $entries = [];

        /** @var StorageAttributes $attributes */
        foreach ($filesystem->listContents($cleanPath, false) as $attributes) {
            try {
                $itemPath = $this->pathNormalizer->normalizeFastCloudKey($attributes->path());
            } catch (InvalidPathException) {
                continue;
            }

            $name = PathNormalizer::basenameUtf8($itemPath);

            if ($this->fileSecurityGuard->isChildSegmentIgnored($itemPath, $name, $profile)) {
                continue;
            }

            // Defer local createdAt (lstat) resolution until hydrateRawEntries() so large cold folders only
            // lstat the 24..200 sliced page items instead of all N entries in the directory.
            $entries[] = $this->buildRawEntry($attributes, $volume, $profile, $itemPath, $name, $rootPrefix);
        }

        return $entries;
    }

    /**
     * Fast-path managed-local directory scan avoiding Flysystem `DirectoryIterator`/`SplFileInfo` overhead
     * while capturing `size`, `mtime`, and `ctime` in a single `@lstat()` per child entry.
     *
     * @return list<array<string, mixed>>|null
     */
    private function tryScanManagedLocalRawDirectory(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanPath,
    ): ?array {
        $dirReal = $this->volumeRegistry->resolveManagedLocalDirectory($volume, $filesystem, $cleanPath);
        if ($dirReal === null) {
            return null;
        }

        return $this->scanManagedLocalRawDirectoryAt($profile, $volume, $cleanPath, $dirReal);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function scanManagedLocalRawDirectoryAt(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $cleanPath,
        string $dirReal,
    ): ?array {
        $rawNames = @scandir($dirReal, SCANDIR_SORT_NONE);
        if (!is_array($rawNames)) {
            return null;
        }

        $parentDepth = $cleanPath === '' ? 0 : (substr_count($cleanPath, '/') + 1);
        if ($parentDepth >= 32) {
            return [];
        }

        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);
        $absPrefix = rtrim($dirReal, '/\\') . DIRECTORY_SEPARATOR;
        $relPrefix = $cleanPath !== '' ? $cleanPath . '/' : '';
        $entries = [];

        foreach ($rawNames as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, ' ') || str_ends_with($name, ' ')) {
                continue;
            }

            try {
                $normalizedName = $this->pathNormalizer->normalizeSingleSegment($name);
            } catch (InvalidPathException) {
                continue;
            }

            $itemPath = $relPrefix . $normalizedName;
            if (strlen($itemPath) > 1024 && (strlen($itemPath) > 3072 || mb_strlen($itemPath, 'UTF-8') > 1024)) {
                continue;
            }
            if ($this->fileSecurityGuard->isChildSegmentIgnoredWithVerifiedParent($itemPath, $cleanPath, $normalizedName, $profile)) {
                continue;
            }

            $stat = $this->statConfinedLocalChild($absPrefix . $name);
            if ($stat === null) {
                continue;
            }

            $entries[] = $this->buildManagedLocalRawEntry($volume, $profile, $itemPath, $normalizedName, $stat, $rootPrefix);
        }

        return $entries;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRawEntry(
        StorageAttributes $attributes,
        VolumeConfig $volume,
        ProfileConfig $profile,
        string $itemPath,
        string $name,
        ?string $rootPrefix = null,
    ): array {
        $canonicalPath = $rootPrefix !== null
            ? PathNormalizer::joinCanonicalRoot($rootPrefix, $itemPath)
            : $this->pathNormalizer->buildCanonicalKey($volume, $itemPath, $profile->basePath);

        if ($attributes instanceof DirectoryAttributes) {
            return [
                'kind' => 'folder',
                'name' => $name,
                'path' => $itemPath,
                'canonicalPath' => $canonicalPath,
                'lastModified' => $attributes->lastModified() ?? 0,
            ];
        }

        $fileSize = $attributes instanceof FileAttributes ? ($attributes->fileSize() ?? 0) : 0;
        $ext = PathNormalizer::extensionUtf8($name);
        $lastModified = $attributes->lastModified() ?? 0;

        return [
            'kind' => 'file',
            'name' => $name,
            'path' => $itemPath,
            'canonicalPath' => $canonicalPath,
            'size' => $fileSize,
            'extension' => $ext,
            'category' => $this->detectCategory($ext),
            'lastModified' => $lastModified,
        ];
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function hasFolderEntry(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (($entry['kind'] ?? '') === 'folder') {
                return true;
            }
        }

        return false;
    }

    private function hasIgnoredSegment(string $cleanPath, ProfileConfig $profile): bool
    {
        return $this->fileSecurityGuard->isPathIgnored($cleanPath, $profile);
    }

    public static function detectCategoryForExtension(string $extension): string
    {
        if (isset(self::IMAGE_EXTENSION_MAP[$extension])) {
            return 'image';
        }

        if (isset(self::VIDEO_EXTENSION_MAP[$extension])) {
            return 'video';
        }

        return 'doc';
    }

    private function detectCategory(string $extension): string
    {
        return self::detectCategoryForExtension($extension);
    }

    private function resolveLocalCreatedAt(
        VolumeConfig $volume,
        string $relativePath,
        int $knownMtime,
        string $cachedDirReal,
    ): ?int {
        if ($volume->driver !== 'LocalFileSystem' || $volume->path === null || $volume->path === '') {
            return null;
        }

        $absDirect = $cachedDirReal . DIRECTORY_SEPARATOR . PathNormalizer::basenameUtf8($relativePath);
        $stat = $this->statConfinedLocalChild($absDirect);
        if ($stat === null || $stat['isDir'] || $stat['ctime'] <= 0) {
            return null;
        }

        $ctime = $stat['ctime'];
        if (PHP_OS_FAMILY !== 'Windows' && $knownMtime > 0 && $ctime > $knownMtime) {
            return $knownMtime;
        }

        return $ctime;
    }

    /**
     * Filters raw cached entries (security, voter, type, and optional search) BEFORE sorting, slicing,
     * and hydrating objects so large paginated folders only preload metadata & instantiate objects for the active page.
     *
     * @param list<array<string, mixed>> $rawItems
     *
     * @return list<array<string, mixed>>
     */
    private function filterRawEntries(
        ProfileConfig $profile,
        VolumeConfig $volume,
        array $rawItems,
        string $typeFilter,
        string $search,
        string $verifiedParentPath = '',
    ): array {
        if ($this->fileSecurityGuard->hasInvalidExcludePattern($profile)) {
            return [];
        }

        $query = UnicodeHelper::foldForSearch(UnicodeHelper::trimSpaces($search));
        $needsPerItemVoter = $this->hasExternalVoters && $profile->isVoterEnabled();
        if (!$needsPerItemVoter && !$this->isViewGrantedCached($profile, $volume, '')) {
            return [];
        }

        $filtered = [];
        $pendingMeta = [];

        foreach ($rawItems as $raw) {
            $itemPath = (string) $raw['path'];
            $name = (string) $raw['name'];
            if ($this->fileSecurityGuard->isChildSegmentIgnoredWithVerifiedParent($itemPath, $verifiedParentPath, $name, $profile)) {
                continue;
            }
            if ($needsPerItemVoter && !$this->isViewGrantedCached($profile, $volume, $itemPath)) {
                continue;
            }
            if (!$this->matchesRawTypeFilter($raw, $typeFilter)) {
                continue;
            }

            if ($query === '') {
                $filtered[] = $raw;
                continue;
            }

            if (str_contains(UnicodeHelper::foldForSearch($name), $query)) {
                $filtered[] = $raw;
            } else {
                $pendingMeta[] = $raw;
            }
        }

        if ($pendingMeta !== []) {
            $this->filterPendingMetaMatches($pendingMeta, $query, $filtered);
        }

        return $filtered;
    }

    /**
     * Filters already security- & voter-authorized entries by type and search without re-running
     * `isChildSegmentIgnored()` or `isViewGrantedCached()` across all N entries in hybrid mode.
     *
     * @param list<array<string, mixed>> $authorizedItems
     *
     * @return list<array<string, mixed>>
     */
    private function filterAuthorizedRawEntriesByTypeAndSearch(
        array $authorizedItems,
        string $typeFilter,
        string $search,
    ): array {
        $query = UnicodeHelper::foldForSearch(UnicodeHelper::trimSpaces($search));
        $filtered = [];
        $pendingMeta = [];

        foreach ($authorizedItems as $raw) {
            if (!$this->matchesRawTypeFilter($raw, $typeFilter)) {
                continue;
            }
            if ($query === '') {
                $filtered[] = $raw;
                continue;
            }
            if (str_contains(UnicodeHelper::foldForSearch((string) $raw['name']), $query)) {
                $filtered[] = $raw;
            } else {
                $pendingMeta[] = $raw;
            }
        }

        if ($pendingMeta !== []) {
            $this->filterPendingMetaMatches($pendingMeta, $query, $filtered);
        }

        return $filtered;
    }

    /**
     * Evaluates metadata search matches in 400-item chunks so each chunk stays resident inside
     * bounded `DoctrineDbalMetadataStorage::$itemCache` (16,384 cap) without N+1 eviction thrashing.
     *
     * @param list<array<string, mixed>> $pendingMeta
     * @param list<array<string, mixed>> $filtered
     */
    private function filterPendingMetaMatches(array $pendingMeta, string $query, array &$filtered): void
    {
        $canPreload = method_exists($this->metadataStorage, 'preload');
        foreach (array_chunk($pendingMeta, 400) as $chunk) {
            if ($canPreload) {
                $keys = [];
                foreach ($chunk as $raw) {
                    $keys[] = (string) $raw['canonicalPath'];
                }
                $this->metadataStorage->preload($keys);
            }
            foreach ($chunk as $raw) {
                $meta = $this->metadataStorage->get((string) $raw['canonicalPath']);
                if (!$meta->isEmpty() && $meta->matchesSearch($query)) {
                    $filtered[] = $raw;
                }
            }
        }
    }

    /**
     * Sorts raw directory entries using a Schwartzian transform (O(N) Collator::getSortKey() calls
     * instead of O(N log N) Collator::compare() calls) prior to pagination slicing.
     *
     * @param list<array<string, mixed>> $rawItems
     *
     * @return list<array<string, mixed>>
     */
    private function sortRawEntries(
        array $rawItems,
        string $sortBy,
        string $sortDirection,
        bool $foldersFirst,
        ?string $locale = null,
    ): array {
        if (count($rawItems) <= 1) {
            return $rawItems;
        }

        $isDesc = strtolower($sortDirection) === 'desc';
        if ($sortBy === 'name' && $foldersFirst) {
            $folderCount = self::detectPreSortedFolderCount($rawItems, $locale, $isDesc);
            if ($folderCount !== null) {
                if (!$isDesc) {
                    return $rawItems;
                }

                $folders = $folderCount > 0 ? array_reverse(array_slice($rawItems, 0, $folderCount)) : [];
                $files = $folderCount < count($rawItems) ? array_reverse(array_slice($rawItems, $folderCount)) : [];

                return array_merge($folders, $files);
            }
        }

        $multiplier = $isDesc ? -1 : 1;
        $needsNameKey = $sortBy !== 'size' && $sortBy !== 'date';
        $decorated = [];
        $useBinaryKey = true;

        foreach ($rawItems as $raw) {
            $name = (string) $raw['name'];
            $nameKey = null;
            if ($needsNameKey) {
                if ($useBinaryKey) {
                    $nameKey = self::readCachedSortKey($raw, $locale) ?? UnicodeHelper::getSortKey($name, $locale);
                    if ($nameKey === null) {
                        $useBinaryKey = false;
                        // Re-key already-decorated entries so strnatcmp never compares ICU binary keys against folded UTF-8 strings.
                        foreach ($decorated as &$prev) {
                            $prev['nameKey'] = UnicodeHelper::foldForSearch((string) $prev['raw']['name']);
                        }
                        unset($prev);
                        $nameKey = UnicodeHelper::foldForSearch($name);
                    }
                } else {
                    $nameKey = UnicodeHelper::foldForSearch($name);
                }
            }
            $decorated[] = [
                'raw' => $raw,
                'isFolder' => ($raw['kind'] ?? '') === 'folder',
                'size' => ($raw['kind'] ?? '') === 'folder' ? 0 : (int) ($raw['size'] ?? 0),
                'date' => (int) ($raw['lastModified'] ?? 0),
                'ext' => ($raw['kind'] ?? '') === 'folder' ? '' : (string) ($raw['extension'] ?? ''),
                'nameKey' => $nameKey ?? '',
            ];
        }

        usort($decorated, static function (array $a, array $b) use ($sortBy, $multiplier, $foldersFirst, $useBinaryKey): int {
            if ($foldersFirst && $a['isFolder'] !== $b['isFolder']) {
                return $a['isFolder'] ? -1 : 1;
            }

            $cmp = match ($sortBy) {
                'size' => $a['size'] <=> $b['size'],
                'date' => $a['date'] <=> $b['date'],
                'type' => ($a['ext'] <=> $b['ext']) ?: ($useBinaryKey ? ($a['nameKey'] <=> $b['nameKey']) : strnatcmp($a['nameKey'], $b['nameKey'])),
                default => $useBinaryKey ? ($a['nameKey'] <=> $b['nameKey']) : strnatcmp($a['nameKey'], $b['nameKey']),
            };

            return $cmp * $multiplier;
        });

        $sorted = [];
        foreach ($decorated as $entry) {
            $sorted[] = $entry['raw'];
        }

        return $sorted;
    }

    /**
     * Precomputes the ICU collation key once at scan time and stores it in the cached raw entry
     * (`_sk` + `_skl` locale tag) so every paging/sorting request reuses it instead of recomputing
     * `Collator::getSortKey()` for all N entries. Leaves entries untouched when intl is unavailable.
     *
     * @param list<array<string, mixed>> $entries
     *
     * @return list<array<string, mixed>>
     */
    private function attachSortKeys(array $entries, ?string $locale): array
    {
        $localeTag = $locale ?? '';
        foreach ($entries as $idx => $entry) {
            $key = UnicodeHelper::getSortKey((string) $entry['name'], $locale);
            if ($key === null) {
                return $entries;
            }
            $entries[$idx]['_sk'] = $key;
            $entries[$idx]['_skl'] = $localeTag;
        }

        if (count($entries) > 1) {
            usort($entries, static function (array $a, array $b): int {
                $aFolder = ($a['kind'] ?? '') === 'folder';
                $bFolder = ($b['kind'] ?? '') === 'folder';
                if ($aFolder !== $bFolder) {
                    return $aFolder ? -1 : 1;
                }

                return ((string) $a['_sk']) <=> ((string) $b['_sk']);
            });
        }

        return $entries;
    }

    /**
     * Verifies whether raw entries are already sorted by `(folder first, cached ICU sort key ascending)`.
     * Returns the folder partition count when pre-sorted (strictly increasing if `$requireStrict` is true),
     * or `null` when a full Schwartzian sort is required.
     *
     * @param list<array<string, mixed>> $rawItems
     */
    private static function detectPreSortedFolderCount(array $rawItems, ?string $locale, bool $requireStrict): ?int
    {
        $localeTag = $locale ?? '';
        $folderCount = 0;
        $seenFile = false;
        $prevSk = null;
        $prevIsFolder = true;

        foreach ($rawItems as $raw) {
            $sk = $raw['_sk'] ?? null;
            if (!is_string($sk) || ($raw['_skl'] ?? null) !== $localeTag) {
                return null;
            }
            $isFolder = ($raw['kind'] ?? '') === 'folder';
            if ($isFolder) {
                if ($seenFile) {
                    return null;
                }
                ++$folderCount;
            } else {
                $seenFile = true;
            }

            if ($prevSk !== null && $prevIsFolder === $isFolder) {
                $cmp = $prevSk <=> $sk;
                if ($requireStrict ? $cmp >= 0 : $cmp > 0) {
                    return null;
                }
            }

            $prevSk = $sk;
            $prevIsFolder = $isFolder;
        }

        return $folderCount;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function readCachedSortKey(array $raw, ?string $locale): ?string
    {
        $key = $raw['_sk'] ?? null;

        return is_string($key) && ($raw['_skl'] ?? null) === ($locale ?? '') ? $key : null;
    }

    /**
     * Hydrates ONLY the sliced page of raw entries into `FolderItem`/`FileItem` objects,
     * preloading metadata strictly for the page's canonical keys.
     *
     * @param list<array<string, mixed>> $rawSlice
     * @param array<string, int>         $folderCounts
     *
     * @return list<FolderItem|FileItem>
     */
    private function hydrateRawEntries(
        ProfileConfig $profile,
        VolumeConfig $volume,
        array $rawSlice,
        array $folderCounts = [],
        ?bool $isManagedLocal = null,
    ): array {
        if ($rawSlice === []) {
            return [];
        }

        if (method_exists($this->metadataStorage, 'preload')) {
            $canonicalKeys = [];
            foreach ($rawSlice as $raw) {
                $canonicalKeys[] = (string) $raw['canonicalPath'];
            }
            $this->metadataStorage->preload($canonicalKeys);
        }

        $cachedDirRealByDir = [];
        $encodedDirUrlCache = [];
        $publicUrlBase = (!$volume->private && $volume->urlPrefix !== null && $volume->urlPrefix !== '')
            ? rtrim($volume->urlPrefix, '/')
            : null;
        $hasLocalPath = $volume->isLocalFilesystem() && $volume->path !== null && $volume->path !== '';
        $canResolveLocalCreatedAt = $isManagedLocal !== null ? ($isManagedLocal && $hasLocalPath) : null;

        $result = [];
        foreach ($rawSlice as $raw) {
            $itemPath = (string) $raw['path'];
            $name = (string) $raw['name'];
            $canonical = (string) $raw['canonicalPath'];
            $meta = $this->metadataStorage->get($canonical);

            if ($raw['kind'] === 'folder') {
                $result[] = new FolderItem(
                    name: $name,
                    path: $itemPath,
                    canonicalPath: $canonical,
                    metadata: $meta,
                    lastModified: (int) $raw['lastModified'],
                    itemCount: $folderCounts[$itemPath] ?? null,
                );
            } else {
                $lastModified = (int) $raw['lastModified'];
                $createdAt = is_int($raw['createdAt'] ?? null) ? $raw['createdAt'] : null;
                if ($createdAt === null && $hasLocalPath) {
                    $canResolveLocalCreatedAt ??= $this->isManagedLocalVolume($profile, $volume);
                    if ($canResolveLocalCreatedAt && $volume->path !== null) {
                        $parentDir = PathNormalizer::dirnameUtf8($itemPath);
                        if (!array_key_exists($parentDir, $cachedDirRealByDir)) {
                            $cachedDirRealByDir[$parentDir] = PathNormalizer::resolveConfinedLocalDirectory($volume->path, $parentDir);
                        }
                        if ($cachedDirRealByDir[$parentDir] !== null) {
                            $createdAt = $this->resolveLocalCreatedAt($volume, $itemPath, $lastModified, $cachedDirRealByDir[$parentDir]);
                        }
                    }
                }

                $publicUrl = is_string($raw['publicUrl'] ?? null) ? $raw['publicUrl'] : null;
                if ($publicUrl === null && $publicUrlBase !== null) {
                    $trimmedRel = ltrim($itemPath, '/');
                    if ($trimmedRel === '') {
                        $publicUrl = $publicUrlBase;
                    } else {
                        $lastSlash = strrpos($trimmedRel, '/');
                        if ($lastSlash === false) {
                            $publicUrl = $publicUrlBase . '/' . rawurlencode($trimmedRel);
                        } else {
                            $dirPart = substr($trimmedRel, 0, $lastSlash);
                            $leafPart = substr($trimmedRel, $lastSlash + 1);
                            $dirPrefix = $encodedDirUrlCache[$dirPart]
                                ??= $publicUrlBase . '/' . implode('/', array_map('rawurlencode', explode('/', $dirPart))) . '/';
                            $publicUrl = $dirPrefix . rawurlencode($leafPart);
                        }
                    }
                }

                $result[] = new FileItem(
                    name: $name,
                    path: $itemPath,
                    canonicalPath: $canonical,
                    size: (int) $raw['size'],
                    extension: (string) $raw['extension'],
                    category: (string) $raw['category'],
                    lastModified: $lastModified,
                    publicUrl: $publicUrl,
                    createdAt: $createdAt,
                    metadata: $meta->isEmpty() ? null : $meta,
                );
            }
        }

        return $result;
    }

    /**
     * @template TRow of array{name: string, path: string, parent: string, canonicalPath: string}
     *
     * @param list<TRow> $rows
     */
    private function sortNamedRowsNaturally(array &$rows, ?string $locale): void
    {
        if (count($rows) <= 1) {
            return;
        }

        $decorated = [];
        $useBinaryKey = true;
        foreach ($rows as $row) {
            if ($useBinaryKey) {
                $key = UnicodeHelper::getSortKey($row['name'], $locale);
                if ($key === null) {
                    $useBinaryKey = false;
                    foreach ($decorated as &$prev) {
                        $prev['key'] = UnicodeHelper::foldForSearch($prev['row']['name']);
                    }
                    unset($prev);
                    $key = UnicodeHelper::foldForSearch($row['name']);
                }
            } else {
                $key = UnicodeHelper::foldForSearch($row['name']);
            }
            $decorated[] = ['row' => $row, 'key' => $key];
        }

        usort(
            $decorated,
            static fn (array $a, array $b): int => $useBinaryKey ? ($a['key'] <=> $b['key']) : strnatcmp($a['key'], $b['key']),
        );

        $rows = [];
        foreach ($decorated as $entry) {
            $rows[] = $entry['row'];
        }
    }

    /**
     * @param list<FolderItem|FileItem> $items
     *
     * @return list<FolderItem|FileItem>
     */
    private function sortItems(
        array $items,
        string $sortBy,
        string $sortDirection,
        bool $foldersFirst,
        ?string $locale = null,
    ): array {
        if (count($items) <= 1) {
            return $items;
        }

        $multiplier = strtolower($sortDirection) === 'desc' ? -1 : 1;
        $needsNameKey = $sortBy !== 'size' && $sortBy !== 'date';
        $decorated = [];
        $useBinaryKey = true;

        foreach ($items as $item) {
            $nameKey = '';
            if ($needsNameKey) {
                if ($useBinaryKey) {
                    $resolvedKey = UnicodeHelper::getSortKey($item->name, $locale);
                    if ($resolvedKey === null) {
                        $useBinaryKey = false;
                        foreach ($decorated as &$prev) {
                            $prev['nameKey'] = UnicodeHelper::foldForSearch($prev['item']->name);
                        }
                        unset($prev);
                        $nameKey = UnicodeHelper::foldForSearch($item->name);
                    } else {
                        $nameKey = $resolvedKey;
                    }
                } else {
                    $nameKey = UnicodeHelper::foldForSearch($item->name);
                }
            }
            $decorated[] = [
                'item' => $item,
                'isFolder' => $item instanceof FolderItem,
                'size' => $item instanceof FileItem ? $item->size : 0,
                'date' => $item->lastModified,
                'ext' => $item instanceof FileItem ? $item->extension : '',
                'nameKey' => $nameKey,
            ];
        }

        usort($decorated, static function (array $a, array $b) use ($sortBy, $multiplier, $foldersFirst, $useBinaryKey): int {
            if ($foldersFirst && $a['isFolder'] !== $b['isFolder']) {
                return $a['isFolder'] ? -1 : 1;
            }

            $cmp = match ($sortBy) {
                'size' => $a['size'] <=> $b['size'],
                'date' => $a['date'] <=> $b['date'],
                'type' => ($a['ext'] <=> $b['ext']) ?: ($useBinaryKey ? ($a['nameKey'] <=> $b['nameKey']) : strnatcmp($a['nameKey'], $b['nameKey'])),
                default => $useBinaryKey ? ($a['nameKey'] <=> $b['nameKey']) : strnatcmp($a['nameKey'], $b['nameKey']),
            };

            return $cmp * $multiplier;
        });

        $sorted = [];
        foreach ($decorated as $entry) {
            $sorted[] = $entry['item'];
        }

        return $sorted;
    }
}
