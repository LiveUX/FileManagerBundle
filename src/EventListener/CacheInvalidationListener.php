<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\EventListener;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\AbstractFileManagerEvent;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Event\FolderCreatedEvent;
use LiveUX\FileManagerBundle\Event\FolderDeletedEvent;
use LiveUX\FileManagerBundle\Event\ItemClonedEvent;
use LiveUX\FileManagerBundle\Event\ItemMovedEvent;
use LiveUX\FileManagerBundle\Event\ItemRenamedEvent;
use LiveUX\FileManagerBundle\Event\TrashPurgedEvent;
use LiveUX\FileManagerBundle\Event\TrashRestoredEvent;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

final class CacheInvalidationListener implements EventSubscriberInterface, ResetInterface
{
    private int $batchDepth = 0;

    private ?StorageQuotaChecker $resolvedQuotaChecker = null;
    private bool $quotaCheckerResolved = false;

    private ?DuplicateDetector $resolvedDuplicateDetector = null;
    private bool $duplicateDetectorResolved = false;

    /**
     * @var list<AbstractFileManagerEvent>
     */
    private array $queuedEvents = [];

    /**
     * Buffers directory, scope, and profile invalidations for a single mutation or bulk flush
     * so all keys are flushed in ONE `DirectoryCacheManager::invalidateBatch()` call.
     *
     * @var array<string, true>|null
     */
    private ?array $batchInvalidatedDirs = null;

    /**
     * @var array<string, true>|null
     */
    private ?array $batchInvalidatedScopes = null;

    /**
     * @var array<string, true>|null
     */
    private ?array $batchInvalidatedProfiles = null;

    /**
     * @var array<string, string>
     */
    private array $normalizedPhysicalPathCache = [];

    public function __construct(
        private readonly DirectoryCacheManager $cacheManager,
        private readonly PathNormalizer $pathNormalizer,
        private readonly ?ConfigProviderInterface $configProvider = null,
        private readonly ?VolumeRegistry $volumeRegistry = null,
        private readonly ?StorageQuotaChecker $quotaChecker = null,
        private readonly ?DuplicateDetector $duplicateDetector = null,
        private readonly ?ContainerInterface $lazyServices = null,
        private readonly bool $hasExternalVoters = true,
    ) {
    }

    private function getQuotaChecker(): ?StorageQuotaChecker
    {
        if ($this->quotaChecker !== null) {
            return $this->quotaChecker;
        }
        if ($this->quotaCheckerResolved) {
            return $this->resolvedQuotaChecker;
        }
        $this->quotaCheckerResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('quotaChecker')) {
            $service = $this->lazyServices->get('quotaChecker');
            $this->resolvedQuotaChecker = $service instanceof StorageQuotaChecker ? $service : null;
        }

        return $this->resolvedQuotaChecker;
    }

    private function getDuplicateDetector(): ?DuplicateDetector
    {
        if ($this->duplicateDetector !== null) {
            return $this->duplicateDetector;
        }
        if ($this->duplicateDetectorResolved) {
            return $this->resolvedDuplicateDetector;
        }
        $this->duplicateDetectorResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('duplicateDetector')) {
            $service = $this->lazyServices->get('duplicateDetector');
            $this->resolvedDuplicateDetector = $service instanceof DuplicateDetector ? $service : null;
        }

        return $this->resolvedDuplicateDetector;
    }

    private function isCacheEnabled(ProfileConfig $profile): bool
    {
        return ($profile->cache['enabled'] ?? true) === true;
    }

    private function hasStorageQuotaLimit(ProfileConfig $profile): bool
    {
        return $profile->storageQuota !== null
            && trim($profile->storageQuota) !== ''
            && ByteSizeParser::parse($profile->storageQuota) > 0;
    }

    private function isQuotaEnabled(ProfileConfig $profile): bool
    {
        return $this->hasStorageQuotaLimit($profile)
            || ($profile->ui['show_quota'] ?? true) !== false;
    }

    private function isQuotaDetailEnabled(ProfileConfig $profile): bool
    {
        return ($profile->ui['show_quota'] ?? true) !== false
            && ($profile->ui['show_quota_details'] ?? true) !== false;
    }

    private function isDuplicateDetectionEnabled(ProfileConfig $profile): bool
    {
        return ($profile->duplicateDetection['enabled'] ?? false) === true;
    }

    public function reset(): void
    {
        $this->batchDepth = 0;
        $this->queuedEvents = [];
        $this->batchInvalidatedDirs = null;
        $this->batchInvalidatedScopes = null;
        $this->batchInvalidatedProfiles = null;
        $this->normalizedPhysicalPathCache = [];
    }

    /**
     * Coalesces cache invalidations across bulk operations (e.g. deleting/moving 50+ items)
     * so volume tree, quota, hash index, and overlapping root invalidations execute once per
     * affected volume instead of once per item.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function runInBatch(callable $callback): mixed
    {
        ++$this->batchDepth;
        $primary = null;
        try {
            return $callback();
        } catch (Throwable $e) {
            $primary = $e;

            throw $e;
        } finally {
            --$this->batchDepth;
            if ($this->batchDepth === 0 && $this->queuedEvents !== []) {
                $events = $this->queuedEvents;
                $this->queuedEvents = [];
                $this->flushQueuedEventsPreservingPrimary($events, $primary);
            }
        }
    }

    /**
     * @param list<AbstractFileManagerEvent> $events
     */
    private function flushQueuedEventsPreservingPrimary(array $events, ?Throwable $primary): void
    {
        try {
            $this->flushQueuedEvents($events);
        } catch (Throwable $flushError) {
            if ($primary === null) {
                throw $flushError;
            }
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            FileUploadedEvent::class => 'onMutate',
            FileDeletedEvent::class => 'onMutate',
            FolderDeletedEvent::class => 'onMutate',
            FolderCreatedEvent::class => 'onMutate',
            ItemRenamedEvent::class => 'onMutate',
            ItemMovedEvent::class => 'onMove',
            ItemClonedEvent::class => 'onMutate',
            TrashRestoredEvent::class => 'onMutate',
            TrashPurgedEvent::class => 'onMutate',
        ];
    }

    public function onMutate(AbstractFileManagerEvent $event): void
    {
        if ($this->batchDepth > 0) {
            $this->queuedEvents[] = $event;

            return;
        }

        if (!$this->hasAnyCacheEnabledForEvent($event)) {
            $this->drainAdjustedEventFlags($event);
            $this->cacheManager->bumpInRequestEpoch();

            return;
        }

        $this->withDeferredInvalidationFlush(function () use ($event): void {
            $this->processMutate($event, true);
        });
    }

    public function onMove(ItemMovedEvent $event): void
    {
        if ($this->batchDepth > 0) {
            $this->queuedEvents[] = $event;

            return;
        }

        if (!$this->hasAnyCacheEnabledForEvent($event)) {
            $this->drainAdjustedEventFlags($event);
            $this->cacheManager->bumpInRequestEpoch();

            return;
        }

        $this->withDeferredInvalidationFlush(function () use ($event): void {
            $this->processMove($event, true);
        });
    }

    private function withDeferredInvalidationFlush(callable $callback): void
    {
        if ($this->batchInvalidatedDirs !== null) {
            $callback();

            return;
        }

        $this->batchInvalidatedDirs = [];
        $this->batchInvalidatedScopes = [];
        $this->batchInvalidatedProfiles = [];
        $primary = null;
        try {
            $callback();
        } catch (Throwable $e) {
            $primary = $e;

            throw $e;
        } finally {
            $dirs = array_map('strval', array_keys($this->batchInvalidatedDirs ?? []));
            $scopes = array_map('strval', array_keys($this->batchInvalidatedScopes ?? []));
            $profiles = array_map('strval', array_keys($this->batchInvalidatedProfiles ?? []));
            $this->batchInvalidatedDirs = null;
            $this->batchInvalidatedScopes = null;
            $this->batchInvalidatedProfiles = null;

            if ($dirs !== [] || $scopes !== [] || $profiles !== []) {
                try {
                    $this->cacheManager->invalidateBatch($dirs, $scopes, $profiles);
                } catch (Throwable $flushError) {
                    if ($primary === null) {
                        throw $flushError;
                    }
                }
            }
        }
    }

    /**
     * @param list<AbstractFileManagerEvent> $events
     */
    private function flushQueuedEvents(array $events): void
    {
        $activeEvents = [];
        foreach ($events as $event) {
            if ($this->hasAnyCacheEnabledForEvent($event)) {
                $activeEvents[] = $event;
            } else {
                $this->drainAdjustedEventFlags($event);
            }
        }
        if ($activeEvents === []) {
            $this->cacheManager->bumpInRequestEpoch();

            return;
        }

        /** @var array<string, list<AbstractFileManagerEvent>> $volumeEventsByRoot */
        $volumeEventsByRoot = [];
        /** @var array<string, array{volume: VolumeConfig, basePath: string, targetCanonicals: list<string>, profiles: array<string, ProfileConfig>}> $uniqueTargetVolumes */
        $uniqueTargetVolumes = [];

        $this->withDeferredInvalidationFlush(function () use ($activeEvents, &$volumeEventsByRoot, &$uniqueTargetVolumes): void {
            foreach ($activeEvents as $event) {
                if ($event instanceof ItemMovedEvent) {
                    $this->processMove($event, false);
                    $srcBatchKey = $this->buildBatchRootKey($event->volume, $event->profile->basePath);
                    $dstBatchKey = $this->buildBatchRootKey($event->targetVolume, $event->profile->basePath);
                    if (!$event->isCopy || $dstBatchKey === $srcBatchKey) {
                        $volumeEventsByRoot[$srcBatchKey][] = $event;
                    }
                    if ($dstBatchKey !== $srcBatchKey) {
                        if (!isset($uniqueTargetVolumes[$dstBatchKey])) {
                            $uniqueTargetVolumes[$dstBatchKey] = [
                                'volume' => $event->targetVolume,
                                'basePath' => $event->profile->basePath,
                                'targetCanonicals' => [],
                                'profiles' => [],
                            ];
                        }
                        $uniqueTargetVolumes[$dstBatchKey]['targetCanonicals'][] = $event->targetCanonicalPath;
                        $uniqueTargetVolumes[$dstBatchKey]['profiles'][$event->profile->name] = $event->profile;
                    }
                    continue;
                }

                $this->processMutate($event, false);
                if (!($event instanceof FileUploadedEvent && $event->fromArchiveExtraction)) {
                    $volBatchKey = $this->buildBatchRootKey($event->volume, $event->profile->basePath);
                    $volumeEventsByRoot[$volBatchKey][] = $event;
                }
            }

            foreach ($volumeEventsByRoot as $volEvents) {
                $this->invalidateVolumeTreeBatch($volEvents);
            }

            foreach ($uniqueTargetVolumes as $entry) {
                $flags = $this->resolveRootFeatureFlags($entry['volume'], $entry['basePath'], $entry['profiles']);
                $allTargetQuotaAdjusted = false;
                if ($flags['quota'] && ($flags['hasQuotaLimit'] || $this->quotaChecker !== null) && $entry['targetCanonicals'] !== []) {
                    $quotaChecker = $this->getQuotaChecker();
                    $allTargetQuotaAdjusted = true;
                    foreach ($entry['targetCanonicals'] as $targetCanonical) {
                        if (!($quotaChecker?->consumeAdjustedFlag($targetCanonical) ?? false)) {
                            $allTargetQuotaAdjusted = false;
                        }
                    }
                } elseif ($entry['targetCanonicals'] !== []) {
                    $quotaChecker = $this->resolveExistingOrActiveQuotaCheckerForProfiles($entry['profiles']);
                    if ($quotaChecker !== null) {
                        foreach ($entry['targetCanonicals'] as $targetCanonical) {
                            $quotaChecker->consumeAdjustedFlag($targetCanonical);
                        }
                    }
                }
                $this->invalidateTargetVolumeMetadata($entry['volume'], $entry['basePath'], null, $allTargetQuotaAdjusted, $entry['profiles'], $flags);
            }
        });
    }

    private function invalidateDirectoryKey(string $canonicalDirPath): void
    {
        if ($this->batchInvalidatedDirs !== null) {
            $this->batchInvalidatedDirs[$canonicalDirPath] = true;

            return;
        }

        $this->cacheManager->invalidateDirectory($canonicalDirPath);
    }

    private function invalidateProfileKey(string $profileName): void
    {
        if ($this->batchInvalidatedProfiles !== null) {
            $this->batchInvalidatedProfiles[$profileName] = true;

            return;
        }

        $this->cacheManager->invalidateProfile($profileName);
    }

    private function processMutate(AbstractFileManagerEvent $event, bool $includeVolumeTree): void
    {
        $this->invalidatePathAndParent($event, $event->path, $event->canonicalPath);
        if ($event instanceof FileUploadedEvent && $event->fromArchiveExtraction) {
            // ZipArchiveService dispatches a single FolderCreatedEvent at the end of extraction
            // to invalidate ancestors, tree, quota, hash indexes, and overlapping roots once.
            return;
        }
        $this->invalidateAncestors($event, $event->path);

        if ($event instanceof ItemRenamedEvent && $event->newCanonicalPath !== $event->canonicalPath) {
            $this->invalidateDirectoryKey($event->newCanonicalPath);
            $this->invalidateAncestors($event, $event->newPath);
            if ($event->isFolder) {
                $this->invalidateScopedVolume($event->volume, $event->profile->basePath);
            }
        } elseif ($event instanceof ItemClonedEvent) {
            $this->invalidatePathAndParent($event, $event->clonedPath, $event->clonedCanonicalPath);
            $this->invalidateAncestors($event, $event->clonedPath);
            if ($event->isFolder) {
                $this->invalidateScopedVolume($event->volume, $event->profile->basePath);
            }
        } elseif (
            $event instanceof FolderDeletedEvent
            || ($event instanceof TrashRestoredEvent && $event->isFolder !== false)
            || ($event instanceof FolderCreatedEvent && $event->fromArchiveExtraction)
        ) {
            $this->invalidateScopedVolume($event->volume, $event->profile->basePath);
        }

        if ($includeVolumeTree) {
            $this->invalidateVolumeTree($event);
        }
    }

    private function processMove(ItemMovedEvent $event, bool $includeVolumeTree): void
    {
        $srcRoot = $this->pathNormalizer->buildCanonicalKey($event->volume, '', $event->profile->basePath);
        $dstRoot = $this->pathNormalizer->buildCanonicalKey($event->targetVolume, '', $event->profile->basePath);
        $samePhysicalRoot = $srcRoot === $dstRoot;

        if (!$event->isCopy || $samePhysicalRoot) {
            $this->processMutate($event, $includeVolumeTree);
        }

        $targetParentPath = PathNormalizer::dirnameUtf8($event->targetPath);
        $targetParentCanonical = $this->pathNormalizer->buildCanonicalKey($event->targetVolume, $targetParentPath, $event->profile->basePath);
        $this->invalidateDirectoryKey($targetParentCanonical);
        $this->invalidateAncestorsForVolume($event->targetVolume, $event->profile->basePath, $event->targetPath);

        $extractedTargetParent = $this->extractParentCanonical($event->targetCanonicalPath);
        if ($extractedTargetParent !== '' && $extractedTargetParent !== $targetParentCanonical) {
            $this->invalidateDirectoryKey($extractedTargetParent);
        }

        $this->invalidateDirectoryKey($event->targetCanonicalPath);
        if ($event->isFolder) {
            if (!$event->isCopy || $samePhysicalRoot) {
                $this->invalidateScopedVolume($event->volume, $event->profile->basePath);
            }
            if (!$samePhysicalRoot) {
                $this->invalidateScopedVolume($event->targetVolume, $event->profile->basePath);
            }
        }
        if ($includeVolumeTree && !$samePhysicalRoot) {
            $this->invalidateTargetVolumeMetadata(
                $event->targetVolume,
                $event->profile->basePath,
                $event->targetCanonicalPath,
                false,
                [$event->profile->name => $event->profile],
            );
        }
    }

    /**
     * @param array<string, ProfileConfig>                                                                                              $triggerProfiles
     * @param array{quota: bool, hasQuotaLimit: bool, quotaDetail: bool, duplicate: bool, folderItemCount: bool, hasSibling: bool}|null $precomputedFlags
     */
    private function invalidateTargetVolumeMetadata(
        VolumeConfig $targetVolume,
        string $basePath,
        ?string $adjustedTargetCanonical = null,
        bool $quotaAlreadyAdjustedOverride = false,
        array $triggerProfiles = [],
        ?array $precomputedFlags = null,
    ): void {
        $flags = $precomputedFlags ?? $this->resolveRootFeatureFlags($targetVolume, $basePath, $triggerProfiles);
        $targetTreeKey = $this->pathNormalizer->buildCanonicalKey($targetVolume, DirectoryLister::TREE_CACHE_KEY, $basePath);
        $this->invalidateDirectoryKey($targetTreeKey);
        if (!$targetVolume->isLocalFilesystem()) {
            $targetDeepKey = $this->pathNormalizer->buildCanonicalKey($targetVolume, DirectoryLister::DEEP_INDEX_CACHE_KEY, $basePath);
            $this->invalidateDirectoryKey($targetDeepKey);
        }
        if ($flags['quota']) {
            $quotaChecker = ($flags['hasQuotaLimit'] || $this->quotaChecker !== null) ? $this->getQuotaChecker() : null;
            $quotaAlreadyAdjusted = $quotaAlreadyAdjustedOverride
                || ($adjustedTargetCanonical !== null && ($quotaChecker?->consumeAdjustedFlag($adjustedTargetCanonical) ?? false));
            if (!$quotaAlreadyAdjusted || $flags['hasSibling']) {
                $targetQuotaKey = $this->pathNormalizer->buildCanonicalKey($targetVolume, StorageQuotaChecker::QUOTA_CACHE_KEY, $basePath);
                $this->invalidateDirectoryKey($targetQuotaKey);
            }
        } elseif ($adjustedTargetCanonical !== null) {
            $this->resolveExistingOrActiveQuotaCheckerForProfiles($triggerProfiles)?->consumeAdjustedFlag($adjustedTargetCanonical);
        }
        if ($flags['quotaDetail']) {
            $targetQuotaDetailKey = $this->pathNormalizer->buildCanonicalKey($targetVolume, StorageQuotaChecker::QUOTA_DETAIL_CACHE_KEY, $basePath);
            $this->invalidateDirectoryKey($targetQuotaDetailKey);
        }
        if ($flags['duplicate']) {
            $targetHashKey = $this->pathNormalizer->buildCanonicalKey($targetVolume, '__sha256__', $basePath);
            $this->invalidateDirectoryKey($targetHashKey);
            $targetHashesKey = $this->pathNormalizer->buildCanonicalKey($targetVolume, '__sha256_hashes__', $basePath);
            $this->invalidateDirectoryKey($targetHashesKey);
        }
        $this->invalidateOverlappingLocalRoots($targetVolume, $basePath, $flags);
    }

    private function invalidateScopedVolume(
        VolumeConfig $volume,
        string $basePath,
    ): void {
        $rootCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '', $basePath);
        $scope = $this->cacheManager->resolveVolumeScopeForRoot($rootCanonical);
        if ($this->batchInvalidatedScopes !== null) {
            $this->batchInvalidatedScopes[$scope] = true;

            return;
        }
        $this->cacheManager->invalidateVolumeScope($scope);
    }

    private function invalidatePathAndParent(AbstractFileManagerEvent $event, string $path, string $canonicalPath): void
    {
        $parentPath = PathNormalizer::dirnameUtf8($path);
        $parentCanonical = $this->pathNormalizer->buildCanonicalKey($event->volume, $parentPath, $event->profile->basePath);
        $this->invalidateDirectoryKey($parentCanonical);

        $extractedParent = $this->extractParentCanonical($canonicalPath);
        if ($extractedParent !== '' && $extractedParent !== $parentCanonical) {
            $this->invalidateDirectoryKey($extractedParent);
        }

        $this->invalidateDirectoryKey($canonicalPath);
    }

    private function invalidateAncestors(AbstractFileManagerEvent $event, string $path): void
    {
        $this->invalidateAncestorsForVolume($event->volume, $event->profile->basePath, $path);
    }

    private function invalidateAncestorsForVolume(VolumeConfig $volume, string $basePath, string $path): void
    {
        $cursor = PathNormalizer::dirnameUtf8($path);
        $depth = 0;
        while ($cursor !== '' && $depth < 32) {
            $parent = PathNormalizer::dirnameUtf8($cursor);
            $parentCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $parent, $basePath);
            $this->invalidateDirectoryKey($parentCanonical);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
            ++$depth;
        }
    }

    private function invalidateVolumeTree(AbstractFileManagerEvent $event): void
    {
        $this->invalidateVolumeTreeBatch([$event]);
    }

    /**
     * Aggregates per-volume tree, deep-index, quota, and hash-index invalidations across all
     * events emitted in a batch, ensuring EVERY event's adjusted flags are consumed and quota/hash
     * caches are skipped ONLY when every event in the batch is zero-byte or already accounted for.
     *
     * @param list<AbstractFileManagerEvent> $events
     */
    private function invalidateVolumeTreeBatch(array $events): void
    {
        if ($events === []) {
            return;
        }
        $first = $events[0];
        $volume = $first->volume;
        $basePath = $first->profile->basePath;

        /** @var array<string, ProfileConfig> $triggerProfiles */
        $triggerProfiles = [];
        $allFileOnlyRenames = true;
        $anyTouchesFolder = false;
        foreach ($events as $event) {
            $triggerProfiles[$event->profile->name] = $event->profile;
            if (!($event instanceof ItemRenamedEvent && !$event->isFolder)) {
                $allFileOnlyRenames = false;
            }
            if ($this->eventTouchesFolder($event)) {
                $anyTouchesFolder = true;
            }
        }
        $flags = $this->resolveRootFeatureFlags($volume, $basePath, $triggerProfiles);

        $skipTreeInvalidation = ($allFileOnlyRenames && !($this->hasExternalVoters && $flags['folderItemCount']))
            || ($volume->isLocalFilesystem() && !$anyTouchesFolder && !$flags['folderItemCount']);
        if (!$skipTreeInvalidation) {
            $treeKey = $this->pathNormalizer->buildCanonicalKey($volume, DirectoryLister::TREE_CACHE_KEY, $basePath);
            $this->invalidateDirectoryKey($treeKey);
        }
        if (!$volume->isLocalFilesystem()) {
            $deepKey = $this->pathNormalizer->buildCanonicalKey($volume, DirectoryLister::DEEP_INDEX_CACHE_KEY, $basePath);
            $this->invalidateDirectoryKey($deepKey);
        }

        $allQuotaAccounted = true;
        $anyIncrementalQuotaAdjusted = false;
        $needsQuotaDetail = false;
        $anyNonFolderCreate = false;
        $allSizeIndexAdjusted = true;
        $anyIncrementalSizeAdjusted = false;
        $quotaChecker = ($flags['hasQuotaLimit'] || $this->quotaChecker !== null) ? $this->getQuotaChecker() : null;
        $duplicateDetector = $flags['duplicate'] ? $this->getDuplicateDetector() : null;

        foreach ($events as $event) {
            $samePhysicalRoot = $event instanceof ItemMovedEvent
                && $this->pathNormalizer->buildCanonicalKey($event->volume, '', $event->profile->basePath)
                    === $this->pathNormalizer->buildCanonicalKey($event->targetVolume, '', $event->profile->basePath);
            $isPureFolderCreate = $event instanceof FolderCreatedEvent && !$event->fromArchiveExtraction;
            $isZeroByteMutation = $isPureFolderCreate
                || $event instanceof ItemRenamedEvent
                || ($event instanceof ItemMovedEvent && !$event->isCopy && $samePhysicalRoot);

            if ($flags['quota']) {
                $eventQuotaAccounted = $isZeroByteMutation;
                if ($event instanceof FileUploadedEvent && !$event->fromArchiveExtraction) {
                    $eventQuotaAccounted = ($quotaChecker?->consumeAdjustedFlag($event->canonicalPath) ?? false) || $eventQuotaAccounted;
                } elseif ($event instanceof FileDeletedEvent || $event instanceof FolderDeletedEvent) {
                    $eventQuotaAccounted = ($quotaChecker?->consumeAdjustedFlag($event->canonicalPath) ?? false) || $eventQuotaAccounted;
                } elseif ($event instanceof ItemClonedEvent) {
                    $eventQuotaAccounted = ($quotaChecker?->consumeAdjustedFlag($event->clonedCanonicalPath) ?? false) || $eventQuotaAccounted;
                } elseif ($event instanceof ItemMovedEvent && $event->isCopy && $samePhysicalRoot) {
                    $eventQuotaAccounted = ($quotaChecker?->consumeAdjustedFlag($event->targetCanonicalPath) ?? false) || $eventQuotaAccounted;
                } elseif ($event instanceof ItemMovedEvent && !$event->isCopy && !$samePhysicalRoot) {
                    $eventQuotaAccounted = ($quotaChecker?->consumeAdjustedFlag($event->canonicalPath) ?? false) || $eventQuotaAccounted;
                }
                if (!$isZeroByteMutation && $eventQuotaAccounted) {
                    $anyIncrementalQuotaAdjusted = true;
                }
                if (!$eventQuotaAccounted) {
                    $allQuotaAccounted = false;
                }
            } else {
                $this->drainQuotaFlagForEvent($event, false);
            }

            if ($flags['quotaDetail'] && (!$isZeroByteMutation || $event instanceof FolderCreatedEvent || ($event instanceof ItemMovedEvent && (!$event->isCopy || $samePhysicalRoot)) || $event instanceof ItemRenamedEvent)) {
                $needsQuotaDetail = true;
            }

            if ($flags['duplicate'] && !$isPureFolderCreate) {
                $anyNonFolderCreate = true;
                $eventSizeAdjusted = $event instanceof FileUploadedEvent
                    && !$event->fromArchiveExtraction
                    && ($duplicateDetector?->consumeSizeIndexAdjustedFlag($event->canonicalPath) ?? false);
                if ($eventSizeAdjusted) {
                    $anyIncrementalSizeAdjusted = true;
                } else {
                    $allSizeIndexAdjusted = false;
                }
            } else {
                $this->drainDuplicateFlagForEvent($event);
            }
        }

        // Incremental in-place quota / size-index updates only refresh the triggering profile's cache key.
        // If another configured profile maps to the same canonical root, bump the shared generation key so
        // sibling profiles cannot serve stale quota counts or bypass storage_quota limits.
        if ($flags['hasSibling']) {
            if ($flags['quota'] && $allQuotaAccounted && $anyIncrementalQuotaAdjusted) {
                $allQuotaAccounted = false;
            }
            if ($flags['duplicate'] && $anyNonFolderCreate && $allSizeIndexAdjusted && $anyIncrementalSizeAdjusted) {
                $allSizeIndexAdjusted = false;
            }
        }

        if ($flags['quota'] && !$allQuotaAccounted) {
            $quotaKey = $this->pathNormalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_CACHE_KEY, $basePath);
            $this->invalidateDirectoryKey($quotaKey);
        }
        if ($flags['quotaDetail'] && $needsQuotaDetail) {
            $quotaDetailKey = $this->pathNormalizer->buildCanonicalKey($volume, StorageQuotaChecker::QUOTA_DETAIL_CACHE_KEY, $basePath);
            $this->invalidateDirectoryKey($quotaDetailKey);
        }
        if ($flags['duplicate'] && $anyNonFolderCreate) {
            if (!$allSizeIndexAdjusted) {
                $hashKey = $this->pathNormalizer->buildCanonicalKey($volume, '__sha256__', $basePath);
                $this->invalidateDirectoryKey($hashKey);
            }
            $hashesKey = $this->pathNormalizer->buildCanonicalKey($volume, '__sha256_hashes__', $basePath);
            $this->invalidateDirectoryKey($hashesKey);
        }
        $this->invalidateOverlappingLocalRoots($volume, $basePath, $flags);
    }

    /**
     * Resolves active cache feature flags (`quota`, `hasQuotaLimit`, `quotaDetail`, `duplicate`, `folderItemCount`)
     * and whether any cache-enabled sibling profile shares the exact same canonical root.
     *
     * @param array<string, ProfileConfig> $triggerProfiles
     *
     * @return array{quota: bool, hasQuotaLimit: bool, quotaDetail: bool, duplicate: bool, folderItemCount: bool, hasSibling: bool}
     */
    private function resolveRootFeatureFlags(VolumeConfig $mutatedVolume, string $basePath, array $triggerProfiles): array
    {
        $quota = false;
        $hasQuotaLimit = false;
        $quotaDetail = false;
        $duplicate = false;
        $folderItemCount = false;
        $hasSibling = false;

        foreach ($triggerProfiles as $profile) {
            if (!$this->isCacheEnabled($profile)) {
                continue;
            }
            $quota = $quota || $this->isQuotaEnabled($profile);
            $hasQuotaLimit = $hasQuotaLimit || $this->hasStorageQuotaLimit($profile);
            $quotaDetail = $quotaDetail || $this->isQuotaDetailEnabled($profile);
            $duplicate = $duplicate || $this->isDuplicateDetectionEnabled($profile);
            $folderItemCount = $folderItemCount || $this->isFolderItemCountEnabled($profile);
        }

        if ($this->configProvider === null) {
            return [
                'quota' => $quota,
                'hasQuotaLimit' => $hasQuotaLimit,
                'quotaDetail' => $quotaDetail,
                'duplicate' => $duplicate,
                'folderItemCount' => $folderItemCount,
                'hasSibling' => false,
            ];
        }

        $mutatedRootCanonical = $this->pathNormalizer->buildCanonicalKey($mutatedVolume, '', $basePath);
        foreach ($this->configProvider->getProfileNames() as $profileName) {
            if (isset($triggerProfiles[$profileName])) {
                continue;
            }
            try {
                $profile = $this->configProvider->getProfile($profileName);
            } catch (Throwable) {
                continue;
            }
            if (!$this->isCacheEnabled($profile)) {
                continue;
            }
            foreach ($this->resolveProfileCandidateVolumes($profile) as $candidate) {
                $candRoot = $this->pathNormalizer->buildCanonicalKey($candidate, '', $profile->basePath);
                if ($candRoot === $mutatedRootCanonical) {
                    $hasSibling = true;
                    $quota = $quota || $this->isQuotaEnabled($profile);
                    $hasQuotaLimit = $hasQuotaLimit || $this->hasStorageQuotaLimit($profile);
                    $quotaDetail = $quotaDetail || $this->isQuotaDetailEnabled($profile);
                    $duplicate = $duplicate || $this->isDuplicateDetectionEnabled($profile);
                    $folderItemCount = $folderItemCount || $this->isFolderItemCountEnabled($profile);
                    break;
                }
            }
        }

        return [
            'quota' => $quota,
            'hasQuotaLimit' => $hasQuotaLimit,
            'quotaDetail' => $quotaDetail,
            'duplicate' => $duplicate,
            'folderItemCount' => $folderItemCount,
            'hasSibling' => $hasSibling,
        ];
    }

    private function isFolderItemCountEnabled(ProfileConfig $profile): bool
    {
        return ($profile->ui['show_folder_item_count'] ?? true) === true;
    }

    private function eventTouchesFolder(AbstractFileManagerEvent $event): bool
    {
        if ($event instanceof FolderCreatedEvent || $event instanceof FolderDeletedEvent) {
            return true;
        }
        if ($event instanceof FileUploadedEvent) {
            return $event->fromArchiveExtraction
                || $event->createdParentDirectory
                || ($event->profile->uploadSubfolder !== null && trim($event->profile->uploadSubfolder) !== '');
        }
        if ($event instanceof FileDeletedEvent) {
            return false;
        }
        if ($event instanceof ItemRenamedEvent || $event instanceof ItemMovedEvent || $event instanceof ItemClonedEvent) {
            return $event->isFolder;
        }
        if ($event instanceof TrashRestoredEvent) {
            return $event->isFolder !== false || PathNormalizer::dirnameUtf8($event->path) !== '';
        }

        return true;
    }

    private function hasAnyCacheEnabledForEvent(AbstractFileManagerEvent $event): bool
    {
        if ($this->isCacheEnabled($event->profile)) {
            return true;
        }
        if ($this->configProvider === null) {
            return false;
        }

        $volumes = [$event->volume];
        if ($event instanceof ItemMovedEvent) {
            $srcRoot = $this->pathNormalizer->buildCanonicalKey($event->volume, '', $event->profile->basePath);
            $dstRoot = $this->pathNormalizer->buildCanonicalKey($event->targetVolume, '', $event->profile->basePath);
            if ($event->isCopy && $dstRoot !== $srcRoot) {
                $volumes = [$event->targetVolume];
            } elseif ($event->targetVolume->name !== $event->volume->name) {
                $volumes[] = $event->targetVolume;
            }
        }

        foreach ($this->configProvider->getProfileNames() as $otherName) {
            if ($otherName === $event->profile->name) {
                continue;
            }
            try {
                $otherProfile = $this->configProvider->getProfile($otherName);
            } catch (Throwable) {
                continue;
            }
            if (!$this->isCacheEnabled($otherProfile)) {
                continue;
            }
            foreach ($volumes as $mutatedVolume) {
                if ($this->profileOverlapsMutatedVolume($otherProfile, $mutatedVolume, $event->profile->basePath)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function profileOverlapsMutatedVolume(
        ProfileConfig $otherProfile,
        VolumeConfig $mutatedVolume,
        string $mutatedBasePath,
    ): bool {
        $mutatedRootCanonical = $this->pathNormalizer->buildCanonicalKey($mutatedVolume, '', $mutatedBasePath);
        foreach ($this->resolveProfileCandidateVolumes($otherProfile) as $candidate) {
            $candRoot = $this->pathNormalizer->buildCanonicalKey($candidate, '', $otherProfile->basePath);
            if (
                $candRoot === $mutatedRootCanonical
                || $this->canonicalRootsOverlap($mutatedRootCanonical, $candRoot)
                || $this->localPhysicalPathsOverlap($mutatedVolume, $candidate)
                || $this->flysystemServiceVolumesOverlap($mutatedVolume, $candidate)
            ) {
                return true;
            }
        }

        if ($mutatedVolume->isLocalFilesystem() && $mutatedVolume->path !== null) {
            return $this->matchesLocalDynamicTemplate($otherProfile, $mutatedVolume->path);
        }

        if (strtolower($mutatedVolume->driver) === 'awss3') {
            return $this->matchesS3DynamicTemplate($otherProfile, $mutatedVolume);
        }

        if (strtolower($mutatedVolume->driver) === 'flysystemservice') {
            return $this->matchesFlysystemServiceDynamicTemplate($otherProfile, $mutatedVolume);
        }

        return false;
    }

    /**
     * @param array{quota: bool, hasQuotaLimit: bool, quotaDetail: bool, duplicate: bool, folderItemCount: bool, hasSibling: bool}|null $flags
     */
    private function invalidateOverlappingLocalRoots(
        VolumeConfig $volume,
        string $basePath,
        ?array $flags = null,
    ): void {
        $rootCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '', $basePath);
        if ($volume->isLocalFilesystem() && str_starts_with($rootCanonical, 'local::') && !str_starts_with($rootCanonical, 'local::@ext_') && $rootCanonical !== 'local::') {
            $relPrefix = substr($rootCanonical, 7);
            $cursor = '';
            $segments = explode('/', trim($relPrefix, '/'));
            // Invalidate parent root ('local::') and every intermediate sub-root up to, but excluding, $rootCanonical itself.
            $lastIdx = count($segments) - 1;
            $invalQuota = $flags === null ? true : $flags['quota'];
            $invalQuotaDetail = $flags === null ? true : $flags['quotaDetail'];
            $invalDuplicate = $flags === null ? true : $flags['duplicate'];
            foreach ($segments as $idx => $segment) {
                $prefix = $cursor === '' ? 'local::' : 'local::' . $cursor . '/';
                $this->invalidateRootCachesByPrefix($prefix, 'local::' . $cursor, $invalQuota, $invalQuotaDetail, $invalDuplicate);

                if ($idx < $lastIdx && $segment !== '') {
                    $cursor = $cursor === '' ? $segment : $cursor . '/' . $segment;
                }
            }
        } elseif (str_starts_with($rootCanonical, 's3::') || str_starts_with($rootCanonical, 'flysystemservice::')) {
            $scheme = str_starts_with($rootCanonical, 's3::') ? 's3::' : 'flysystemservice::';
            $rest = substr($rootCanonical, strlen($scheme));
            $firstSlash = strpos($rest, '/');
            if ($firstSlash !== false) {
                $baseSeg = substr($rest, 0, $firstSlash);
                $subRel = trim(substr($rest, $firstSlash + 1), '/');
                if ($subRel !== '') {
                    $segments = explode('/', $subRel);
                    $lastIdx = count($segments) - 1;
                    $cursor = $baseSeg;
                    $invalQuota = $flags === null ? true : $flags['quota'];
                    $invalQuotaDetail = $flags === null ? true : $flags['quotaDetail'];
                    $invalDuplicate = $flags === null ? true : $flags['duplicate'];
                    foreach ($segments as $idx => $segment) {
                        $this->invalidateRootCachesByPrefix($scheme . $cursor . '/', $scheme . $cursor, $invalQuota, $invalQuotaDetail, $invalDuplicate);
                        if ($idx < $lastIdx && $segment !== '') {
                            $cursor .= '/' . $segment;
                        }
                    }
                }
            }
        }

        if ($this->configProvider !== null) {
            $this->invalidateOverlappingConfiguredVolumes($volume, $rootCanonical);
        }
    }

    private function invalidateRootCachesByPrefix(
        string $prefix,
        string $rootKey,
        bool $includeQuota = true,
        bool $includeQuotaDetail = true,
        bool $includeDuplicate = true,
    ): void {
        $suffixes = [
            DirectoryLister::TREE_CACHE_KEY,
            DirectoryLister::DEEP_INDEX_CACHE_KEY,
        ];
        if ($includeQuota) {
            $suffixes[] = StorageQuotaChecker::QUOTA_CACHE_KEY;
        }
        if ($includeQuotaDetail) {
            $suffixes[] = StorageQuotaChecker::QUOTA_DETAIL_CACHE_KEY;
        }
        if ($includeDuplicate) {
            $suffixes[] = '__sha256__';
            $suffixes[] = '__sha256_hashes__';
        }
        foreach ($suffixes as $suffix) {
            $this->invalidateDirectoryKey($prefix . $suffix);
        }
        $this->invalidateDirectoryKey($rootKey);
    }

    private function invalidateOverlappingConfiguredVolumes(
        VolumeConfig $mutatedVolume,
        string $mutatedRootCanonical,
    ): void {
        if ($this->configProvider === null) {
            return;
        }

        /** @var array<string, array{volume: VolumeConfig, basePath: string, quota: bool, quotaDetail: bool, duplicate: bool}> $overlapping */
        $overlapping = [];
        foreach ($this->configProvider->getProfileNames() as $profileName) {
            try {
                $profile = $this->configProvider->getProfile($profileName);
            } catch (Throwable) {
                continue;
            }
            if (!$this->isCacheEnabled($profile)) {
                continue;
            }
            $profileBase = $profile->basePath;
            $profileQuota = $this->isQuotaEnabled($profile);
            $profileQuotaDetail = $this->isQuotaDetailEnabled($profile);
            $profileDuplicate = $this->isDuplicateDetectionEnabled($profile);
            $candidates = $this->resolveProfileCandidateVolumes($profile);
            /** @var array<string, VolumeConfig> $matchedExactCandidates */
            $matchedExactCandidates = [];
            foreach ($candidates as $candidate) {
                $candRoot = $this->pathNormalizer->buildCanonicalKey($candidate, '', $profileBase);
                if ($candRoot === $mutatedRootCanonical) {
                    if ($this->hasDistinctOverlappingLocalPaths($mutatedVolume, $candidate)) {
                        $this->invalidateProfileKey($profileName);
                    } else {
                        $matchedExactCandidates[$candidate->name] = $candidate;
                    }
                    continue;
                }
                if ($this->canonicalRootsOverlap($mutatedRootCanonical, $candRoot) || $this->localPhysicalPathsOverlap($mutatedVolume, $candidate) || $this->flysystemServiceVolumesOverlap($mutatedVolume, $candidate)) {
                    if (!isset($overlapping[$candRoot])) {
                        $overlapping[$candRoot] = [
                            'volume' => $candidate,
                            'basePath' => $profileBase,
                            'quota' => $profileQuota,
                            'quotaDetail' => $profileQuotaDetail,
                            'duplicate' => $profileDuplicate,
                        ];
                    } else {
                        $overlapping[$candRoot]['quota'] = $overlapping[$candRoot]['quota'] || $profileQuota;
                        $overlapping[$candRoot]['quotaDetail'] = $overlapping[$candRoot]['quotaDetail'] || $profileQuotaDetail;
                        $overlapping[$candRoot]['duplicate'] = $overlapping[$candRoot]['duplicate'] || $profileDuplicate;
                    }
                }
            }
            /** @var array<string, true> $matchedExactVolumeNames */
            $matchedExactVolumeNames = array_fill_keys(array_keys($matchedExactCandidates), true);
            $this->invalidateDynamicTenantTemplatesForProfile($profile, $mutatedVolume, $matchedExactVolumeNames);
            if ($matchedExactCandidates !== [] && $profile->isUserScopeEnabled()) {
                $this->invalidateUnscopedAdminRootCaches($profile, $matchedExactCandidates, $profileBase, $profileQuota, $profileQuotaDetail, $profileDuplicate);
            }
        }

        foreach ($overlapping as $candRoot => $entry) {
            $this->invalidateScopedVolume($entry['volume'], $entry['basePath']);
            $prefix = PathNormalizer::buildCanonicalChildPrefix($candRoot);
            $this->invalidateRootCachesByPrefix($prefix, $candRoot, $entry['quota'], $entry['quotaDetail'], $entry['duplicate']);
        }
    }

    private function hasDistinctOverlappingLocalPaths(VolumeConfig $a, VolumeConfig $b): bool
    {
        if (!$a->isLocalFilesystem() || !$b->isLocalFilesystem() || $a->path === null || $b->path === null) {
            return false;
        }

        return $this->normalizePhysicalPath($a->path) !== $this->normalizePhysicalPath($b->path)
            && $this->localPhysicalPathsOverlap($a, $b);
    }

    private function localPhysicalPathsOverlap(VolumeConfig $a, VolumeConfig $b): bool
    {
        if (!$a->isLocalFilesystem() || !$b->isLocalFilesystem()) {
            return false;
        }
        if ($a->path === null || $b->path === null || $a->path === '' || $b->path === '') {
            return false;
        }
        $normA = $this->normalizePhysicalPath($a->path);
        $normB = $this->normalizePhysicalPath($b->path);
        if ($normA === '' || $normB === '') {
            return false;
        }

        return $normA === $normB
            || str_starts_with($normB, $normA . '/')
            || str_starts_with($normA, $normB . '/');
    }

    private function buildBatchRootKey(VolumeConfig $volume, string $basePath): string
    {
        $root = $this->pathNormalizer->buildCanonicalKey($volume, '', $basePath);
        if ($volume->isLocalFilesystem() && $volume->path !== null && $volume->path !== '') {
            return $root . '|' . $this->normalizePhysicalPath($volume->path);
        }

        return $root;
    }

    private function normalizePhysicalPath(string $path): string
    {
        if (isset($this->normalizedPhysicalPathCache[$path])) {
            return $this->normalizedPhysicalPathCache[$path];
        }

        $real = @realpath($path);
        $resolved = is_string($real) ? $real : $this->resolveNearestExistingPhysicalPath($path);
        $forward = rtrim(str_replace('\\', '/', $resolved), '/');
        $normalized = (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') ? PathNormalizer::foldCaseInsensitivePath($forward) : $forward;

        if (count($this->normalizedPhysicalPathCache) >= 256) {
            $this->normalizedPhysicalPathCache = [];
        }

        return $this->normalizedPhysicalPathCache[$path] = $normalized;
    }

    private function resolveNearestExistingPhysicalPath(string $path): string
    {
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
                return rtrim(str_replace('\\', '/', $parentReal), '/') . '/' . implode('/', array_reverse($tail));
            }
        }

        return $collapsed;
    }

    /**
     * When a static admin volume (e.g. `/uploads/users` or S3 prefix `users`) mutates a directory
     * overlapping a dynamic `{user_id}` / `{Y}/{m}/{d}` template volume (local OR AwsS3),
     * invalidates that profile's cache scope so affected tenant trees/quotas never stay stale.
     *
     * @param array<string, true> $matchedExactVolumeNames
     */
    private function invalidateDynamicTenantTemplatesForProfile(
        ProfileConfig $profile,
        VolumeConfig $mutatedVolume,
        array $matchedExactVolumeNames = [],
    ): void {
        if ($this->configProvider === null) {
            return;
        }

        if ($mutatedVolume->isLocalFilesystem() && $mutatedVolume->path !== null) {
            $this->invalidateLocalDynamicTemplatesForProfile($profile, $mutatedVolume->path, $matchedExactVolumeNames);

            return;
        }

        if (strtolower($mutatedVolume->driver) === 'awss3') {
            $this->invalidateS3DynamicTemplatesForProfile($profile, $mutatedVolume, $matchedExactVolumeNames);

            return;
        }

        if (strtolower($mutatedVolume->driver) === 'flysystemservice' && $this->matchesFlysystemServiceDynamicTemplate($profile, $mutatedVolume, $matchedExactVolumeNames)) {
            $this->invalidateProfileKey($profile->name);
        }
    }

    /**
     * Keeps an admin's bypassed root tree/quota/duplicate/intermediate-dir caches fresh on user_scope profiles
     * without wiping unrelated tenants' caches via invalidateProfile().
     *
     * @param array<string, VolumeConfig> $matchedExactCandidates
     */
    private function invalidateUnscopedAdminRootCaches(
        ProfileConfig $profile,
        array $matchedExactCandidates,
        string $profileBase,
        bool $quota,
        bool $quotaDetail,
        bool $duplicate,
    ): void {
        foreach ($matchedExactCandidates as $candidate) {
            $rawVol = $this->resolveUnscopedRawVolumeForProfile($profile, $candidate->name);
            if ($rawVol === null) {
                continue;
            }
            if (
                ($rawVol->path !== null && str_contains($rawVol->path, '{'))
                || (is_string($rawVol->driverOptions['prefix'] ?? null) && str_contains($rawVol->driverOptions['prefix'], '{'))
            ) {
                continue;
            }

            $unscopedRoot = $this->pathNormalizer->buildCanonicalKey($rawVol, '', $profileBase);
            $candRoot = $this->pathNormalizer->buildCanonicalKey($candidate, '', $profileBase);
            if ($unscopedRoot === $candRoot) {
                continue;
            }

            $this->invalidateScopedVolume($rawVol, $profileBase);
            $prefix = PathNormalizer::buildCanonicalChildPrefix($unscopedRoot);
            $this->invalidateRootCachesByPrefix($prefix, $unscopedRoot, $quota, $quotaDetail, $duplicate);
            $this->invalidateIntermediateCanonicalDirs($unscopedRoot, $candRoot);
        }
    }

    private function resolveUnscopedRawVolumeForProfile(ProfileConfig $profile, string $volumeName): ?VolumeConfig
    {
        if ($profile->volumes === []) {
            if ($volumeName !== $profile->name) {
                return null;
            }

            return new VolumeConfig(
                name: $profile->name,
                label: $profile->name,
                group: $profile->driver === 'LocalFileSystem' ? 'local' : 'network',
                driver: $profile->driver,
                path: $profile->path,
                urlPrefix: $profile->urlPrefix,
                private: $profile->private,
                driverOptions: $profile->driverOptions,
            );
        }

        if ($this->configProvider === null || !in_array($volumeName, $profile->volumes, true) || !$this->configProvider->hasVolume($volumeName)) {
            return null;
        }

        return $this->configProvider->getVolume($volumeName);
    }

    private function invalidateIntermediateCanonicalDirs(string $ancestorRoot, string $descendantRoot): void
    {
        $prefix = PathNormalizer::buildCanonicalChildPrefix($ancestorRoot);
        if (!str_starts_with($descendantRoot, $prefix)) {
            return;
        }

        $rel = trim(substr($descendantRoot, strlen($prefix)), '/');
        if ($rel === '') {
            return;
        }

        $segments = explode('/', $rel);
        array_pop($segments);
        $cursor = $ancestorRoot;
        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }
            $cursor = PathNormalizer::buildCanonicalChildPrefix($cursor) . $segment;
            $this->invalidateDirectoryKey($cursor);
        }
    }

    /**
     * @param array<string, true> $matchedExactVolumeNames
     */
    private function matchesFlysystemServiceDynamicTemplate(
        ProfileConfig $profile,
        VolumeConfig $mutatedVolume,
        array $matchedExactVolumeNames = [],
    ): bool {
        if ($this->configProvider === null) {
            return false;
        }

        $mutatedService = trim((string) ($mutatedVolume->driverOptions['service'] ?? ''));
        if ($mutatedService === '') {
            return false;
        }
        $mutatedPrefix = trim(str_replace('\\', '/', (string) ($mutatedVolume->driverOptions['prefix'] ?? '')), '/');

        $rawVolumes = $profile->volumes !== [] ? $profile->volumes : [$profile->name];
        foreach ($rawVolumes as $volName) {
            $rawOptions = null;
            if ($profile->volumes === []) {
                $rawOptions = strtolower($profile->driver) === 'flysystemservice' ? $profile->driverOptions : null;
            } elseif ($this->configProvider->hasVolume($volName)) {
                $rawVol = $this->configProvider->getVolume($volName);
                $rawOptions = strtolower($rawVol->driver) === 'flysystemservice' ? $rawVol->driverOptions : null;
            }
            if (!is_array($rawOptions)) {
                continue;
            }
            $candService = trim((string) ($rawOptions['service'] ?? ''));
            $rawPrefix = (string) ($rawOptions['prefix'] ?? '');
            $hasToken = str_contains($rawPrefix, '{');
            if ($candService !== $mutatedService || (!$hasToken && !$profile->isUserScopeEnabled())) {
                continue;
            }
            if (!$hasToken) {
                $scopePrefix = trim(str_replace('\\', '/', (string) ($profile->userScope['prefix'] ?? '')), '/');
                $basePrefix = trim(str_replace('\\', '/', $rawPrefix), '/');
                $staticPrefix = $basePrefix !== '' && $scopePrefix !== ''
                    ? $basePrefix . '/' . $scopePrefix
                    : ($basePrefix !== '' ? $basePrefix : $scopePrefix);
                if (
                    $mutatedPrefix === ''
                    || $staticPrefix === ''
                    || $staticPrefix === $mutatedPrefix
                    || str_starts_with($staticPrefix, $mutatedPrefix . '/')
                ) {
                    return true;
                }
                if (!isset($matchedExactVolumeNames[$volName]) && str_starts_with($mutatedPrefix, $staticPrefix . '/')) {
                    return true;
                }
                continue;
            }
            $rawBeforeToken = str_replace('\\', '/', explode('{', $rawPrefix, 2)[0]);
            $endsWithSlash = str_ends_with($rawBeforeToken, '/');
            $staticPrefix = trim($rawBeforeToken, '/');
            if (
                $mutatedPrefix === ''
                || $staticPrefix === ''
                || $staticPrefix === $mutatedPrefix
                || str_starts_with($staticPrefix, $mutatedPrefix . '/')
            ) {
                return true;
            }
            if (
                !isset($matchedExactVolumeNames[$volName])
                && ($endsWithSlash ? str_starts_with($mutatedPrefix, $staticPrefix . '/') : str_starts_with($mutatedPrefix, $staticPrefix))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $matchedExactVolumeNames
     */
    private function invalidateLocalDynamicTemplatesForProfile(
        ProfileConfig $profile,
        string $mutatedLocalPath,
        array $matchedExactVolumeNames = [],
    ): void {
        if ($this->matchesLocalDynamicTemplate($profile, $mutatedLocalPath, $matchedExactVolumeNames)) {
            $this->invalidateProfileKey($profile->name);
        }
    }

    /**
     * @param array<string, true> $matchedExactVolumeNames
     */
    private function matchesLocalDynamicTemplate(
        ProfileConfig $profile,
        string $mutatedLocalPath,
        array $matchedExactVolumeNames = [],
    ): bool {
        if ($this->configProvider === null) {
            return false;
        }

        $mutatedNorm = $this->normalizePhysicalPath($mutatedLocalPath);
        $rawVolumes = $profile->volumes !== [] ? $profile->volumes : [$profile->name];
        foreach ($rawVolumes as $volName) {
            $rawPath = null;
            if ($profile->volumes === []) {
                $rawPath = $profile->driver === 'LocalFileSystem' ? $profile->path : null;
            } elseif ($this->configProvider->hasVolume($volName)) {
                $rawVol = $this->configProvider->getVolume($volName);
                $rawPath = $rawVol->isLocalFilesystem() ? $rawVol->path : null;
            }
            if (!is_string($rawPath)) {
                continue;
            }
            $hasToken = str_contains($rawPath, '{');
            if (!$hasToken && !$profile->isUserScopeEnabled()) {
                continue;
            }
            if (!$hasToken) {
                $scopePrefix = trim(str_replace('\\', '/', (string) ($profile->userScope['prefix'] ?? '')), '/');
                $effectiveBase = $scopePrefix !== '' ? rtrim($rawPath, '/\\') . '/' . $scopePrefix : rtrim($rawPath, '/\\');
                $normBase = $this->normalizePhysicalPath($effectiveBase);
                if ($normBase !== '') {
                    if ($normBase === $mutatedNorm || str_starts_with($normBase, $mutatedNorm . '/')) {
                        return true;
                    }
                    if (!isset($matchedExactVolumeNames[$volName]) && str_starts_with($mutatedNorm, $normBase . '/')) {
                        return true;
                    }
                }
                continue;
            }
            $staticPrefix = explode('{', $rawPath, 2)[0];
            $endsWithSep = str_ends_with($staticPrefix, '/') || str_ends_with($staticPrefix, '\\');
            if ($endsWithSep) {
                $normPrefix = $this->normalizePhysicalPath($staticPrefix);
                if ($normPrefix !== '') {
                    if ($normPrefix === $mutatedNorm || str_starts_with($normPrefix, $mutatedNorm . '/')) {
                        return true;
                    }
                    if (!isset($matchedExactVolumeNames[$volName]) && str_starts_with($mutatedNorm, $normPrefix . '/')) {
                        return true;
                    }
                }
            } else {
                $slashed = str_replace('\\', '/', $staticPrefix);
                $lastSlash = strrpos($slashed, '/');
                $dirPart = $lastSlash !== false ? substr($slashed, 0, $lastSlash) : '';
                $leafPrefix = $lastSlash !== false ? substr($slashed, $lastSlash + 1) : $slashed;
                if (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') {
                    $leafPrefix = PathNormalizer::foldCaseInsensitivePath($leafPrefix);
                }
                $normDir = $dirPart !== '' ? $this->normalizePhysicalPath($dirPart) : '';
                if ($normDir !== '') {
                    if ($normDir === $mutatedNorm || str_starts_with($normDir, $mutatedNorm . '/')) {
                        return true;
                    }
                    if (!isset($matchedExactVolumeNames[$volName]) && str_starts_with($mutatedNorm, $normDir . '/' . $leafPrefix)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $matchedExactVolumeNames
     */
    private function invalidateS3DynamicTemplatesForProfile(
        ProfileConfig $profile,
        VolumeConfig $mutatedVolume,
        array $matchedExactVolumeNames = [],
    ): void {
        if ($this->matchesS3DynamicTemplate($profile, $mutatedVolume, $matchedExactVolumeNames)) {
            $this->invalidateProfileKey($profile->name);
        }
    }

    /**
     * @param array<string, true> $matchedExactVolumeNames
     */
    private function matchesS3DynamicTemplate(
        ProfileConfig $profile,
        VolumeConfig $mutatedVolume,
        array $matchedExactVolumeNames = [],
    ): bool {
        if ($this->configProvider === null) {
            return false;
        }

        $mutatedBucket = trim((string) ($mutatedVolume->driverOptions['bucket'] ?? ''));
        if ($mutatedBucket === '') {
            return false;
        }
        $mutatedEndpoint = PathNormalizer::normalizeS3Endpoint((string) ($mutatedVolume->driverOptions['endpoint'] ?? ''));
        $mutatedPrefix = trim(str_replace('\\', '/', (string) ($mutatedVolume->driverOptions['prefix'] ?? '')), '/');

        $rawVolumes = $profile->volumes !== [] ? $profile->volumes : [$profile->name];
        foreach ($rawVolumes as $volName) {
            $rawOptions = null;
            if ($profile->volumes === []) {
                $rawOptions = strtolower($profile->driver) === 'awss3' ? $profile->driverOptions : null;
            } elseif ($this->configProvider->hasVolume($volName)) {
                $rawVol = $this->configProvider->getVolume($volName);
                $rawOptions = strtolower($rawVol->driver) === 'awss3' ? $rawVol->driverOptions : null;
            }
            if (!is_array($rawOptions)) {
                continue;
            }
            $candBucket = trim((string) ($rawOptions['bucket'] ?? ''));
            $candEndpoint = PathNormalizer::normalizeS3Endpoint((string) ($rawOptions['endpoint'] ?? ''));
            $rawPrefix = (string) ($rawOptions['prefix'] ?? '');
            $hasToken = str_contains($rawPrefix, '{');
            if ($candBucket !== $mutatedBucket || $candEndpoint !== $mutatedEndpoint || (!$hasToken && !$profile->isUserScopeEnabled())) {
                continue;
            }
            if (!$hasToken) {
                $scopePrefix = trim(str_replace('\\', '/', (string) ($profile->userScope['prefix'] ?? '')), '/');
                $basePrefix = trim(str_replace('\\', '/', $rawPrefix), '/');
                $staticPrefix = $basePrefix !== '' && $scopePrefix !== ''
                    ? $basePrefix . '/' . $scopePrefix
                    : ($basePrefix !== '' ? $basePrefix : $scopePrefix);
                if (
                    $mutatedPrefix === ''
                    || $staticPrefix === ''
                    || $staticPrefix === $mutatedPrefix
                    || str_starts_with($staticPrefix, $mutatedPrefix . '/')
                ) {
                    return true;
                }
                if (!isset($matchedExactVolumeNames[$volName]) && str_starts_with($mutatedPrefix, $staticPrefix . '/')) {
                    return true;
                }
                continue;
            }
            $rawBeforeToken = str_replace('\\', '/', explode('{', $rawPrefix, 2)[0]);
            $endsWithSlash = str_ends_with($rawBeforeToken, '/');
            $staticPrefix = trim($rawBeforeToken, '/');
            if (
                $mutatedPrefix === ''
                || $staticPrefix === ''
                || $staticPrefix === $mutatedPrefix
                || str_starts_with($staticPrefix, $mutatedPrefix . '/')
            ) {
                return true;
            }
            if (
                !isset($matchedExactVolumeNames[$volName])
                && ($endsWithSlash ? str_starts_with($mutatedPrefix, $staticPrefix . '/') : str_starts_with($mutatedPrefix, $staticPrefix))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves both explicit and implicit (inline) profile volumes, expanding dynamic tokens
     * when VolumeRegistry is available so overlapping tenant/date roots stay coherent.
     *
     * @return list<VolumeConfig>
     */
    private function resolveProfileCandidateVolumes(ProfileConfig $profile): array
    {
        if ($this->volumeRegistry !== null) {
            try {
                return $this->volumeRegistry->getVolumesForProfile($profile);
            } catch (Throwable) {
                // Fall through to static config fallback below.
            }
        }

        if ($this->configProvider === null) {
            return [];
        }

        if ($profile->volumes === []) {
            return [new VolumeConfig(
                name: $profile->name,
                label: $profile->name,
                group: $profile->driver === 'LocalFileSystem' ? 'local' : 'network',
                driver: $profile->driver,
                path: $profile->path,
                urlPrefix: $profile->urlPrefix,
                private: $profile->private,
                driverOptions: $profile->driverOptions,
            )];
        }

        $volumes = [];
        foreach ($profile->volumes as $volName) {
            try {
                $volumes[] = $this->configProvider->getVolume($volName);
            } catch (Throwable) {
            }
        }

        return $volumes;
    }

    private function canonicalRootsOverlap(string $a, string $b): bool
    {
        $sepA = strpos($a, '::');
        $sepB = strpos($b, '::');
        if ($sepA === false || $sepB === false) {
            return false;
        }
        if (substr($a, 0, $sepA) !== substr($b, 0, $sepB)) {
            return false;
        }
        $restA = trim(substr($a, $sepA + 2), '/');
        $restB = trim(substr($b, $sepB + 2), '/');
        $isExtA = str_starts_with($restA, '@ext_');
        $isExtB = str_starts_with($restB, '@ext_');
        if ($isExtA !== $isExtB) {
            // External paths outside base_path (@ext_<hash>) cannot overlap relative paths under base_path.
            return false;
        }
        if ($restA === '' || $restB === '') {
            return true;
        }

        return $restA === $restB
            || str_starts_with($restB, $restA . '/')
            || str_starts_with($restA, $restB . '/');
    }

    private function flysystemServiceVolumesOverlap(VolumeConfig $a, VolumeConfig $b): bool
    {
        if (strtolower($a->driver) !== 'flysystemservice' || strtolower($b->driver) !== 'flysystemservice') {
            return false;
        }

        $serviceA = trim((string) ($a->driverOptions['service'] ?? ''));
        $serviceB = trim((string) ($b->driverOptions['service'] ?? ''));
        if ($serviceA === '' || $serviceA !== $serviceB) {
            return false;
        }

        $prefixA = trim(str_replace('\\', '/', (string) ($a->driverOptions['prefix'] ?? '')), '/');
        $prefixB = trim(str_replace('\\', '/', (string) ($b->driverOptions['prefix'] ?? '')), '/');

        return $prefixA === ''
            || $prefixB === ''
            || $prefixA === $prefixB
            || str_starts_with($prefixA, $prefixB . '/')
            || str_starts_with($prefixB, $prefixA . '/');
    }

    private function extractParentCanonical(string $canonicalPath): string
    {
        $sepPos = strpos($canonicalPath, '::');
        if ($sepPos === false) {
            return '';
        }

        $prefix = substr($canonicalPath, 0, $sepPos + 2);
        $rest = substr($canonicalPath, $sepPos + 2);
        $lastSlash = strrpos($rest, '/');

        if ($lastSlash === false) {
            return $prefix;
        }

        return $prefix . substr($rest, 0, $lastSlash);
    }

    /**
     * @param iterable<ProfileConfig> $profiles
     */
    private function resolveExistingOrActiveQuotaCheckerForProfiles(iterable $profiles): ?StorageQuotaChecker
    {
        if ($this->quotaChecker !== null) {
            return $this->quotaChecker;
        }
        if ($this->quotaCheckerResolved) {
            return $this->resolvedQuotaChecker;
        }
        foreach ($profiles as $profile) {
            if ($profile->storageQuota !== null && trim($profile->storageQuota) !== '') {
                return $this->getQuotaChecker();
            }
        }

        return null;
    }

    private function drainAdjustedEventFlags(AbstractFileManagerEvent $event): void
    {
        $this->drainQuotaFlagForEvent($event, true);
        $this->drainDuplicateFlagForEvent($event);
    }

    private function drainQuotaFlagForEvent(AbstractFileManagerEvent $event, bool $includeCrossVolumeTarget = true): void
    {
        $quotaChecker = $this->resolveExistingOrActiveQuotaCheckerForProfiles([$event->profile]);
        if ($quotaChecker === null) {
            return;
        }
        if ($event instanceof FileUploadedEvent && !$event->fromArchiveExtraction) {
            $quotaChecker->consumeAdjustedFlag($event->canonicalPath);
        } elseif ($event instanceof FileDeletedEvent || $event instanceof FolderDeletedEvent) {
            $quotaChecker->consumeAdjustedFlag($event->canonicalPath);
        } elseif ($event instanceof ItemClonedEvent) {
            $quotaChecker->consumeAdjustedFlag($event->clonedCanonicalPath);
        } elseif ($event instanceof ItemMovedEvent) {
            if (!$event->isCopy) {
                $quotaChecker->consumeAdjustedFlag($event->canonicalPath);
            }
            if ($event->isCopy || ($includeCrossVolumeTarget && $event->targetCanonicalPath !== $event->canonicalPath)) {
                $quotaChecker->consumeAdjustedFlag($event->targetCanonicalPath);
            }
        }
    }

    private function drainDuplicateFlagForEvent(AbstractFileManagerEvent $event): void
    {
        if (!$event instanceof FileUploadedEvent || $event->fromArchiveExtraction) {
            return;
        }
        $duplicateDetector = ($this->duplicateDetector !== null || $this->duplicateDetectorResolved || (($event->profile->duplicateDetection['enabled'] ?? false) === true))
            ? $this->getDuplicateDetector()
            : null;
        $duplicateDetector?->consumeSizeIndexAdjustedFlag($event->canonicalPath);
    }
}
