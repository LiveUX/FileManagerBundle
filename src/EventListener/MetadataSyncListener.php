<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\EventListener;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Event\FolderDeletedEvent;
use LiveUX\FileManagerBundle\Event\ItemClonedEvent;
use LiveUX\FileManagerBundle\Event\ItemMovedEvent;
use LiveUX\FileManagerBundle\Event\ItemRenamedEvent;
use LiveUX\FileManagerBundle\Event\TrashPurgedEvent;
use LiveUX\FileManagerBundle\Event\TrashRestoredEvent;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

final class MetadataSyncListener implements EventSubscriberInterface, ResetInterface
{
    private const int MAX_DEFERRED_ENRICHMENTS = 200;

    private int $batchDepth = 0;

    /**
     * Legacy/BC override flag set by deprecated `onKernelRequest()`; normal HTTP requests
     * detect main-request context lazily via `$requestStack` without subscribing to `kernel.request`.
     */
    private bool $deferEnrichment = false;

    private ?FolderMetadataStorageInterface $resolvedMetadataStorage = null;

    private ?AssetEnrichmentService $resolvedEnrichmentService = null;
    private bool $enrichmentServiceResolved = false;

    private ?VolumeRegistry $resolvedVolumeRegistry = null;
    private bool $volumeRegistryResolved = false;

    private ?ConfigProviderInterface $resolvedConfigProvider = null;
    private bool $configProviderResolved = false;

    private ?PathNormalizer $pathNormalizer = null;

    /** @var WeakMap<ProfileConfig, array{scope: string, volumes: list<VolumeConfig>}>|null */
    private ?WeakMap $profileVolumesCache = null;

    /** @var list<array{profile: ProfileConfig, path: string, volume: VolumeConfig, localTempPath: ?string}> */
    private array $pendingEnrichments = [];

    /**
     * Ordered coalesced batch phases preserving chronological causality across
     * interleaved delete / relocate / copy operations (e.g. bulk soft-delete with FIFO trash eviction).
     *
     * @var list<array{type: 'delete', prefixes: list<string>, exact: list<string>}|array{type: 'relocate', items: list<array{old: string, new: string, exact?: bool}>}|array{type: 'copy', items: list<array{0: string, 1: string}>}>
     */
    private array $pendingBatchPhases = [];

    public function __construct(
        private readonly ?FolderMetadataStorageInterface $metadataStorage = null,
        private readonly ?AssetEnrichmentService $enrichmentService = null,
        private readonly ?VolumeRegistry $volumeRegistry = null,
        private readonly ?RequestStack $requestStack = null,
        private readonly ?ContainerInterface $lazyServices = null,
        private readonly ?ConfigProviderInterface $configProvider = null,
    ) {
    }

    private function getMetadataStorage(): FolderMetadataStorageInterface
    {
        if ($this->metadataStorage !== null) {
            return $this->metadataStorage;
        }
        if ($this->resolvedMetadataStorage !== null) {
            return $this->resolvedMetadataStorage;
        }
        if ($this->lazyServices !== null && $this->lazyServices->has('metadataStorage')) {
            $service = $this->lazyServices->get('metadataStorage');
            if ($service instanceof FolderMetadataStorageInterface) {
                return $this->resolvedMetadataStorage = $service;
            }
        }

        return $this->resolvedMetadataStorage = new NullMetadataStorage();
    }

    private function getEnrichmentService(): ?AssetEnrichmentService
    {
        if ($this->enrichmentService !== null) {
            return $this->enrichmentService;
        }
        if ($this->enrichmentServiceResolved) {
            return $this->resolvedEnrichmentService;
        }
        $this->enrichmentServiceResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('enrichmentService')) {
            $service = $this->lazyServices->get('enrichmentService');
            $this->resolvedEnrichmentService = $service instanceof AssetEnrichmentService ? $service : null;
        }

        return $this->resolvedEnrichmentService;
    }

    private function hasVolumeRegistry(): bool
    {
        if ($this->volumeRegistry !== null || $this->resolvedVolumeRegistry !== null) {
            return true;
        }

        return !$this->volumeRegistryResolved
            && $this->lazyServices !== null
            && $this->lazyServices->has('volumeRegistry');
    }

    private function getVolumeRegistry(): ?VolumeRegistry
    {
        if ($this->volumeRegistry !== null) {
            return $this->volumeRegistry;
        }
        if ($this->volumeRegistryResolved) {
            return $this->resolvedVolumeRegistry;
        }
        $this->volumeRegistryResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('volumeRegistry')) {
            $service = $this->lazyServices->get('volumeRegistry');
            $this->resolvedVolumeRegistry = $service instanceof VolumeRegistry ? $service : null;
        }

        return $this->resolvedVolumeRegistry;
    }

    private function getConfigProvider(): ?ConfigProviderInterface
    {
        if ($this->configProvider !== null) {
            return $this->configProvider;
        }
        if ($this->configProviderResolved) {
            return $this->resolvedConfigProvider;
        }
        $this->configProviderResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('configProvider')) {
            $service = $this->lazyServices->get('configProvider');
            $this->resolvedConfigProvider = $service instanceof ConfigProviderInterface ? $service : null;
        }

        return $this->resolvedConfigProvider;
    }

    public function reset(): void
    {
        $this->pendingEnrichments = [];
        $this->deferEnrichment = false;
        $this->batchDepth = 0;
        $this->pendingBatchPhases = [];
        $this->profileVolumesCache = null;
        $this->pathNormalizer?->reset();
    }

    /**
     * @deprecated No longer subscribed to `kernel.request`; HTTP request context is detected lazily
     *             via `RequestStack` inside `onFileUploaded()`. Retained for backwards compatibility.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->deferEnrichment = true;
        }
    }

    /**
     * Runs queued AI auto-enrichments after the HTTP response was sent (`kernel.terminate`)
     * or when a console command finishes (`console.terminate`).
     */
    public function onTerminate(): void
    {
        $this->deferEnrichment = false;
        if ($this->pendingEnrichments === []) {
            return;
        }
        $this->processDeferredEnrichments();
    }

    /**
     * Coalesces per-item metadata delete/relocate/copy events emitted during bulk operations
     * into a single batched flush (one `metadata.json` lock/write or one DBAL transaction).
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
            if ($this->batchDepth <= 0) {
                $this->batchDepth = 0;
                $this->flushBatchPreservingPrimary($primary);
            }
        }
    }

    /**
     * Flushes the pending batch without ever masking the callback's primary exception: a flush
     * failure is only rethrown when the batched operation itself succeeded.
     */
    private function flushBatchPreservingPrimary(?Throwable $primary): void
    {
        try {
            $this->flushBatch();
        } catch (Throwable $flushError) {
            if ($primary === null) {
                throw $flushError;
            }
        }
    }

    private function queuePrefixDelete(string $key): void
    {
        $lastIdx = count($this->pendingBatchPhases) - 1;
        if ($lastIdx >= 0 && $this->pendingBatchPhases[$lastIdx]['type'] === 'delete') {
            $this->pendingBatchPhases[$lastIdx]['prefixes'][] = $key;

            return;
        }

        $this->pendingBatchPhases[] = ['type' => 'delete', 'prefixes' => [$key], 'exact' => []];
    }

    private function queueExactDelete(string $key): void
    {
        $lastIdx = count($this->pendingBatchPhases) - 1;
        if ($lastIdx >= 0 && $this->pendingBatchPhases[$lastIdx]['type'] === 'delete') {
            $this->pendingBatchPhases[$lastIdx]['exact'][] = $key;

            return;
        }

        $this->pendingBatchPhases[] = ['type' => 'delete', 'prefixes' => [], 'exact' => [$key]];
    }

    private function queueRelocation(string $old, string $new, bool $exact): void
    {
        $item = ['old' => $old, 'new' => $new, 'exact' => $exact];
        $lastIdx = count($this->pendingBatchPhases) - 1;
        if ($lastIdx >= 0 && $this->pendingBatchPhases[$lastIdx]['type'] === 'relocate') {
            $this->pendingBatchPhases[$lastIdx]['items'][] = $item;

            return;
        }

        $this->pendingBatchPhases[] = ['type' => 'relocate', 'items' => [$item]];
    }

    private function queueSingleCopy(string $srcKey, string $dstKey): void
    {
        $pair = [$srcKey, $dstKey];
        $lastIdx = count($this->pendingBatchPhases) - 1;
        if ($lastIdx >= 0 && $this->pendingBatchPhases[$lastIdx]['type'] === 'copy') {
            $this->pendingBatchPhases[$lastIdx]['items'][] = $pair;

            return;
        }

        $this->pendingBatchPhases[] = ['type' => 'copy', 'items' => [$pair]];
    }

    private function flushBatch(): void
    {
        $phases = $this->pendingBatchPhases;
        $this->pendingBatchPhases = [];

        if ($phases === []) {
            return;
        }

        $storage = $this->getMetadataStorage();

        foreach ($phases as $phase) {
            if ($phase['type'] === 'delete') {
                $this->flushDeletePhase($storage, $phase['prefixes'], $phase['exact']);
            } elseif ($phase['type'] === 'relocate') {
                $this->flushRelocatePhase($storage, $phase['items']);
            } else {
                $this->flushCopyPhase($storage, $phase['items']);
            }
        }
    }

    /**
     * @param list<string> $deletes
     * @param list<string> $exactDeletes
     */
    private function flushDeletePhase(FolderMetadataStorageInterface $storage, array $deletes, array $exactDeletes): void
    {
        if ($deletes === [] && $exactDeletes === []) {
            return;
        }

        $uniqueDeletes = array_values(array_unique($deletes));
        $uniqueExactDeletes = array_values(array_unique($exactDeletes));
        if (method_exists($storage, 'deleteMany')) {
            $storage->deleteMany($uniqueDeletes, $uniqueExactDeletes);

            return;
        }

        foreach (array_merge($uniqueDeletes, $uniqueExactDeletes) as $key) {
            $storage->delete($key);
        }
    }

    /**
     * @param list<array{old: string, new: string, exact?: bool}> $relocations
     */
    private function flushRelocatePhase(FolderMetadataStorageInterface $storage, array $relocations): void
    {
        if ($relocations === []) {
            return;
        }

        if (
            method_exists($storage, 'relocatePrefixes')
            && (count($relocations) > 1 || ($relocations[0]['exact'] ?? false) === true)
        ) {
            $storage->relocatePrefixes($relocations);

            return;
        }

        foreach ($relocations as $reloc) {
            $storage->relocatePrefix($reloc['old'], $reloc['new']);
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $copies
     */
    private function flushCopyPhase(FolderMetadataStorageInterface $storage, array $copies): void
    {
        if ($copies === []) {
            return;
        }

        $canPreload = method_exists($storage, 'preload');
        $toSave = [];
        $emptyDstKeys = [];
        foreach (array_chunk($copies, 400) as $copyChunk) {
            if ($canPreload) {
                $srcKeys = [];
                foreach ($copyChunk as [$srcKey]) {
                    if (!isset($toSave[$srcKey]) && !isset($emptyDstKeys[$srcKey])) {
                        $srcKeys[$srcKey] = true;
                    }
                }
                if ($srcKeys !== []) {
                    $storage->preload(array_map('strval', array_keys($srcKeys)));
                }
            }

            foreach ($copyChunk as [$srcKey, $dstKey]) {
                if (isset($toSave[$srcKey])) {
                    $meta = $toSave[$srcKey];
                } elseif (isset($emptyDstKeys[$srcKey])) {
                    $meta = FolderMetadata::empty();
                } else {
                    $meta = $storage->get($srcKey);
                }

                if (!$meta->isEmpty()) {
                    $toSave[$dstKey] = $meta;
                    unset($emptyDstKeys[$dstKey]);
                } else {
                    unset($toSave[$dstKey]);
                    $emptyDstKeys[$dstKey] = true;
                }
            }
        }

        if ($emptyDstKeys !== []) {
            $keysToClear = array_map('strval', array_keys($emptyDstKeys));
            if (method_exists($storage, 'deleteMany')) {
                $storage->deleteMany([], $keysToClear);
            } else {
                foreach ($keysToClear as $dstKey) {
                    $storage->delete($dstKey);
                }
            }
        }

        if ($toSave !== []) {
            if (count($toSave) > 1 && method_exists($storage, 'saveMany')) {
                $storage->saveMany($toSave);
            } else {
                foreach ($toSave as $dstKey => $meta) {
                    $storage->save((string) $dstKey, $meta);
                }
            }
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            FileUploadedEvent::class => 'onFileUploaded',
            FileDeletedEvent::class => 'onFileDeleted',
            FolderDeletedEvent::class => 'onFolderDeleted',
            ItemRenamedEvent::class => 'onItemRenamed',
            ItemMovedEvent::class => 'onItemMoved',
            ItemClonedEvent::class => 'onItemCloned',
            TrashRestoredEvent::class => 'onTrashRestored',
            TrashPurgedEvent::class => 'onTrashPurged',
        ];
    }

    public function onFileUploaded(FileUploadedEvent $event): void
    {
        if (
            $event->fromArchiveExtraction
            || ($event->profile->ai['enabled'] ?? false) !== true
            || ($event->profile->ai['auto_enrich_on_upload'] ?? false) !== true
            || $event->mimeType === null
        ) {
            return;
        }

        $enrichmentService = $this->getEnrichmentService();
        if (
            $enrichmentService === null
            || !$enrichmentService->isAvailableForProfile($event->profile)
            || !$enrichmentService->supportsMime($event->mimeType)
        ) {
            return;
        }

        $job = [
            'profile' => $event->profile,
            'path' => $event->path,
            'volume' => $event->volume,
            'localTempPath' => $event->localTempPath,
        ];
        $shouldDefer = $this->deferEnrichment
            || ($this->requestStack !== null && $this->requestStack->getMainRequest() !== null);
        if ($shouldDefer) {
            if (count($this->pendingEnrichments) < self::MAX_DEFERRED_ENRICHMENTS) {
                $this->pendingEnrichments[] = $job;
            }

            return;
        }

        $this->runEnrichment($job);
    }

    private function processDeferredEnrichments(): void
    {
        $jobs = $this->pendingEnrichments;
        $this->pendingEnrichments = [];
        foreach ($jobs as $job) {
            $this->runEnrichment($job);
        }
    }

    /**
     * @param array{profile: ProfileConfig, path: string, volume: VolumeConfig, localTempPath: ?string} $job
     */
    private function runEnrichment(array $job): void
    {
        $enrichmentService = $this->getEnrichmentService();
        if ($enrichmentService === null) {
            return;
        }

        // Upload temp files are usually unlinked before `kernel.terminate`; fall back to reading from storage.
        $localTempPath = $job['localTempPath'] !== null && is_file($job['localTempPath']) ? $job['localTempPath'] : null;
        try {
            $enrichmentService->enrichAndSave(
                profile: $job['profile'],
                path: $job['path'],
                volumeName: $job['volume']->name,
                onlyMissing: true,
                skipVoter: false,
                localTempPath: $localTempPath,
                resolvedVolume: $job['volume'],
            );
        } catch (Throwable) {
            // Best-effort auto-enrichment must never abort or fail a completed file upload.
        }
    }

    public function onFileDeleted(FileDeletedEvent $event): void
    {
        if (!$event->movedToTrash) {
            $keys = $this->resolveEquivalentCanonicalKeys($event->profile, $event->volume, $event->path, $event->canonicalPath);
            if ($this->batchDepth > 0) {
                foreach ($keys as $key) {
                    $this->queueExactDelete($key);
                }

                return;
            }
            $storage = $this->getMetadataStorage();
            if (method_exists($storage, 'deleteMany')) {
                $storage->deleteMany([], $keys);
            } else {
                foreach ($keys as $key) {
                    $storage->delete($key);
                }
            }

            return;
        }

        if ($event->trashCanonicalPath !== null && $event->trashCanonicalPath !== '') {
            $siblingKeys = array_values(array_filter(
                $this->resolveEquivalentCanonicalKeys($event->profile, $event->volume, $event->path, $event->canonicalPath),
                static fn (string $k): bool => $k !== $event->canonicalPath,
            ));
            if ($this->batchDepth > 0) {
                $this->queueRelocation($event->canonicalPath, $event->trashCanonicalPath, true);
                foreach ($siblingKeys as $siblingKey) {
                    $this->queueExactDelete($siblingKey);
                }

                return;
            }
            $this->relocateExactOrPrefix($event->canonicalPath, $event->trashCanonicalPath, true);
            $this->deleteExactKeys($siblingKeys);
        }
    }

    public function onFolderDeleted(FolderDeletedEvent $event): void
    {
        if (!$event->movedToTrash) {
            $keys = $this->resolveEquivalentCanonicalKeys($event->profile, $event->volume, $event->path, $event->canonicalPath);
            if ($this->batchDepth > 0) {
                foreach ($keys as $key) {
                    $this->queuePrefixDelete($key);
                }

                return;
            }
            $storage = $this->getMetadataStorage();
            if (count($keys) > 1 && method_exists($storage, 'deleteMany')) {
                $storage->deleteMany($keys);

                return;
            }
            foreach ($keys as $key) {
                $storage->delete($key);
            }

            return;
        }

        if ($event->trashCanonicalPath !== null && $event->trashCanonicalPath !== '') {
            $siblingKeys = array_values(array_filter(
                $this->resolveEquivalentCanonicalKeys($event->profile, $event->volume, $event->path, $event->canonicalPath),
                static fn (string $k): bool => $k !== $event->canonicalPath,
            ));
            if ($this->batchDepth > 0) {
                $this->queueRelocation($event->canonicalPath, $event->trashCanonicalPath, false);
                foreach ($siblingKeys as $siblingKey) {
                    $this->queuePrefixDelete($siblingKey);
                }

                return;
            }
            $this->getMetadataStorage()->relocatePrefix($event->canonicalPath, $event->trashCanonicalPath);
            $this->deletePrefixKeys($siblingKeys);
        }
    }

    public function onItemRenamed(ItemRenamedEvent $event): void
    {
        if ($this->batchDepth > 0) {
            $this->flushBatch();
        }
        $pairs = $this->resolveEquivalentCanonicalRelocationPairs(
            $event->profile,
            $event->volume,
            $event->oldPath,
            $event->canonicalPath,
            $event->volume,
            $event->newPath,
            $event->newCanonicalPath,
        );
        $this->relocatePairs($pairs, !$event->isFolder);
    }

    public function onItemMoved(ItemMovedEvent $event): void
    {
        if (!$event->isCopy) {
            $pairs = $this->resolveEquivalentCanonicalRelocationPairs(
                $event->profile,
                $event->sourceVolume,
                $event->sourcePath,
                $event->canonicalPath,
                $event->targetVolume,
                $event->targetPath,
                $event->targetCanonicalPath,
            );
            $relocatedOldKeys = [];
            foreach ($pairs as $pair) {
                $relocatedOldKeys[$pair['old']] = true;
            }
            $orphanedSourceKeys = [];
            foreach ($this->resolveEquivalentCanonicalKeys($event->profile, $event->sourceVolume, $event->sourcePath, $event->canonicalPath) as $srcKey) {
                if (!isset($relocatedOldKeys[$srcKey])) {
                    $orphanedSourceKeys[] = $srcKey;
                }
            }
            if ($this->batchDepth > 0) {
                foreach ($pairs as $pair) {
                    $this->queueRelocation($pair['old'], $pair['new'], !$event->isFolder);
                }
                foreach ($orphanedSourceKeys as $orphanKey) {
                    if ($event->isFolder) {
                        $this->queuePrefixDelete($orphanKey);
                    } else {
                        $this->queueExactDelete($orphanKey);
                    }
                }

                return;
            }
            $this->relocatePairs($pairs, !$event->isFolder);
            if ($orphanedSourceKeys !== []) {
                if ($event->isFolder) {
                    $this->deletePrefixKeys($orphanedSourceKeys);
                } else {
                    $this->deleteExactKeys($orphanedSourceKeys);
                }
            }

            return;
        }

        if ($event->isFolder) {
            if ($this->batchDepth > 0) {
                $this->flushBatch();
            }
            $this->copyFilteredFolderMetadata(
                $event->profile,
                $event->targetVolume,
                $event->canonicalPath,
                $event->targetPath,
                $event->targetCanonicalPath,
                $event->childPaths,
                $event->childPathsScanned,
            );

            return;
        }

        if ($this->batchDepth > 0) {
            $this->queueSingleCopy($event->canonicalPath, $event->targetCanonicalPath);

            return;
        }
        $storage = $this->getMetadataStorage();
        $meta = $storage->get($event->canonicalPath);
        if ($meta->isEmpty() && $storage->get($event->targetCanonicalPath)->isEmpty()) {
            return;
        }
        $storage->save($event->targetCanonicalPath, $meta);
    }

    public function onItemCloned(ItemClonedEvent $event): void
    {
        if ($this->batchDepth > 0) {
            $this->flushBatch();
        }
        if ($event->isFolder) {
            $this->copyFilteredFolderMetadata(
                $event->profile,
                $event->volume,
                $event->canonicalPath,
                $event->clonedPath,
                $event->clonedCanonicalPath,
                $event->childPaths,
                $event->childPathsScanned,
            );

            return;
        }

        $storage = $this->getMetadataStorage();
        $meta = $storage->get($event->canonicalPath);
        if ($meta->isEmpty() && $storage->get($event->clonedCanonicalPath)->isEmpty()) {
            return;
        }
        $storage->save($event->clonedCanonicalPath, $meta);
    }

    /**
     * Copies folder metadata ONLY for files/subfolders that actually survived copy/clone
     * into the target directory, avoiding any transient disclosure of voter-denied or
     * excluded child metadata (and eliminating N+1 post-copy deletion queries).
     *
     * @param list<string> $knownTargetChildPaths
     */
    private function copyFilteredFolderMetadata(
        ProfileConfig $profile,
        VolumeConfig $targetVolume,
        string $sourceCanonicalPrefix,
        string $targetFolderPath,
        string $targetCanonicalPrefix,
        array $knownTargetChildPaths = [],
        bool $knownChildPathsScanned = false,
    ): void {
        $storage = $this->getMetadataStorage();
        if (!$this->hasVolumeRegistry() && $knownTargetChildPaths === [] && !$knownChildPathsScanned) {
            $storage->copyPrefix($sourceCanonicalPrefix, $targetCanonicalPrefix);

            return;
        }

        try {
            $this->purgeStaleTargetPrefixMetadata($storage, $targetCanonicalPrefix);

            $sourceEntries = method_exists($storage, 'getByPrefix')
                ? $storage->getByPrefix($sourceCanonicalPrefix)
                : $storage->all();

            $sourceSlashPrefix = str_ends_with($sourceCanonicalPrefix, '::')
                ? $sourceCanonicalPrefix
                : $sourceCanonicalPrefix . '/';

            $relevant = [];
            foreach ($sourceEntries as $canonicalKey => $meta) {
                $canonicalKeyStr = (string) $canonicalKey;
                if ($canonicalKeyStr === $sourceCanonicalPrefix || str_starts_with($canonicalKeyStr, $sourceSlashPrefix)) {
                    $relevant[$canonicalKeyStr] = $meta;
                }
            }
            if ($relevant === []) {
                return;
            }

            $hasChildEntries = count($relevant) > (isset($relevant[$sourceCanonicalPrefix]) ? 1 : 0);
            if ($hasChildEntries) {
                $existingPaths = ($knownTargetChildPaths !== [] || $knownChildPathsScanned)
                    ? $this->indexKnownTargetPaths($knownTargetChildPaths, $targetFolderPath)
                    : $this->collectExistingTargetPaths($profile, $targetVolume, $targetFolderPath);
            } else {
                $existingPaths = [];
            }

            $sourcePrefixLen = strlen($sourceCanonicalPrefix);
            $sourcePrefixEndsWithRootSep = str_ends_with($sourceCanonicalPrefix, '::');
            $toSave = [];
            foreach ($relevant as $sourceKey => $meta) {
                $sourceKeyStr = (string) $sourceKey;
                if ($sourceKeyStr === $sourceCanonicalPrefix) {
                    $toSave[$targetCanonicalPrefix] = $meta;
                    continue;
                }
                if (!$sourcePrefixEndsWithRootSep && ($sourceKeyStr[$sourcePrefixLen] ?? '') !== '/') {
                    continue;
                }
                $rel = ltrim(substr($sourceKeyStr, $sourcePrefixLen), '/');
                if ($rel === '') {
                    continue;
                }
                $candidatePath = $targetFolderPath !== '' ? $targetFolderPath . '/' . $rel : $rel;
                if (isset($existingPaths[$candidatePath])) {
                    $targetKey = str_ends_with($targetCanonicalPrefix, '::')
                        ? $targetCanonicalPrefix . $rel
                        : $targetCanonicalPrefix . '/' . $rel;
                    $toSave[$targetKey] = $meta;
                }
            }

            if ($toSave !== []) {
                if (method_exists($storage, 'saveMany')) {
                    $storage->saveMany($toSave);
                } else {
                    foreach ($toSave as $key => $meta) {
                        $storage->save((string) $key, $meta);
                    }
                }
            }
        } catch (Throwable) {
            // Best-effort sync must never leak voter-denied child metadata on storage errors.
        }
    }

    private function purgeStaleTargetPrefixMetadata(FolderMetadataStorageInterface $storage, string $targetCanonicalPrefix): void
    {
        $targetSlashPrefix = str_ends_with($targetCanonicalPrefix, '::')
            ? $targetCanonicalPrefix
            : $targetCanonicalPrefix . '/';

        $existingEntries = method_exists($storage, 'getByPrefix')
            ? $storage->getByPrefix($targetCanonicalPrefix)
            : $storage->all();

        $staleKeys = [];
        foreach ($existingEntries as $canonicalKey => $_meta) {
            $canonicalKeyStr = (string) $canonicalKey;
            if ($canonicalKeyStr === $targetCanonicalPrefix || str_starts_with($canonicalKeyStr, $targetSlashPrefix)) {
                $staleKeys[] = $canonicalKeyStr;
            }
        }
        if ($staleKeys === []) {
            return;
        }

        if (method_exists($storage, 'deleteMany')) {
            $storage->deleteMany([$targetCanonicalPrefix]);

            return;
        }

        $storage->delete($targetCanonicalPrefix);
        foreach ($staleKeys as $staleKey) {
            if ($staleKey !== $targetCanonicalPrefix) {
                $storage->delete($staleKey);
            }
        }
    }

    /**
     * @param list<string> $knownTargetChildPaths
     *
     * @return array<string, true>
     */
    private function indexKnownTargetPaths(array $knownTargetChildPaths, string $targetFolderPath): array
    {
        $existingPaths = [];
        foreach ($knownTargetChildPaths as $normalized) {
            if ($normalized === '') {
                continue;
            }
            $existingPaths[$normalized] = true;
            $ancestor = PathNormalizer::dirnameUtf8($normalized);
            while ($ancestor !== '' && $ancestor !== $targetFolderPath && !isset($existingPaths[$ancestor])) {
                $existingPaths[$ancestor] = true;
                $next = PathNormalizer::dirnameUtf8($ancestor);
                if ($next === $ancestor) {
                    break;
                }
                $ancestor = $next;
            }
        }

        return $existingPaths;
    }

    /**
     * @return array<string, true>
     */
    private function collectExistingTargetPaths(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $targetFolderPath,
    ): array {
        $volumeRegistry = $this->getVolumeRegistry();
        if ($volumeRegistry === null) {
            return [];
        }

        $fs = $volumeRegistry->getFilesystem($profile, $volume->name);
        $normalizer = $this->pathNormalizer ??= new PathNormalizer();
        $existingPaths = [];
        foreach ($fs->listContents($targetFolderPath, true) as $attr) {
            try {
                $normalized = $normalizer->normalize($attr->path());
            } catch (Throwable) {
                continue;
            }
            if ($normalized === '') {
                continue;
            }
            $existingPaths[$normalized] = true;
            $ancestor = PathNormalizer::dirnameUtf8($normalized);
            while ($ancestor !== '' && $ancestor !== $targetFolderPath && !isset($existingPaths[$ancestor])) {
                $existingPaths[$ancestor] = true;
                $next = PathNormalizer::dirnameUtf8($ancestor);
                if ($next === $ancestor) {
                    break;
                }
                $ancestor = $next;
            }
        }

        return $existingPaths;
    }

    public function onTrashRestored(TrashRestoredEvent $event): void
    {
        if ($this->batchDepth > 0) {
            $this->flushBatch();
        }
        if ($event->originalCanonicalPath !== null && $event->originalCanonicalPath !== $event->canonicalPath) {
            $this->relocateExactOrPrefix($event->originalCanonicalPath, $event->canonicalPath, $event->isFolder === false);
        }
    }

    public function onTrashPurged(TrashPurgedEvent $event): void
    {
        $keysToDelete = [];
        if ($event->trashCanonicalPath !== null && $event->trashCanonicalPath !== '') {
            $trashRelPath = $this->extractRelativePathFromCanonical($event->volume, $event->profile->basePath, $event->trashCanonicalPath);
            if ($trashRelPath !== null && $trashRelPath !== '') {
                foreach ($this->resolveEquivalentCanonicalKeys($event->profile, $event->volume, $trashRelPath, $event->trashCanonicalPath) as $eqKey) {
                    $keysToDelete[] = $eqKey;
                }
            } else {
                $keysToDelete[] = $event->trashCanonicalPath;
            }
        }
        if ($event->originalCanonicalPath !== null && $event->originalCanonicalPath !== '') {
            $origRelPath = $this->extractRelativePathFromCanonical($event->volume, $event->profile->basePath, $event->originalCanonicalPath);
            if ($origRelPath !== null && $origRelPath !== '') {
                foreach ($this->resolveEquivalentCanonicalKeys($event->profile, $event->volume, $origRelPath, $event->originalCanonicalPath) as $eqKey) {
                    $keysToDelete[] = $eqKey;
                }
            } else {
                $keysToDelete[] = $event->originalCanonicalPath;
            }
        }
        $keysToDelete = array_values(array_unique($keysToDelete));

        if ($keysToDelete === []) {
            return;
        }

        if ($this->batchDepth > 0) {
            foreach ($keysToDelete as $key) {
                $this->queuePrefixDelete($key);
            }

            return;
        }

        $storage = $this->getMetadataStorage();
        if (count($keysToDelete) > 1 && method_exists($storage, 'deleteMany')) {
            $storage->deleteMany($keysToDelete);

            return;
        }

        foreach ($keysToDelete as $key) {
            $storage->delete($key);
        }
    }

    /**
     * @param list<string> $keys
     */
    private function deleteExactKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $storage = $this->getMetadataStorage();
        if (method_exists($storage, 'deleteMany')) {
            $storage->deleteMany([], $keys);

            return;
        }
        foreach ($keys as $key) {
            $storage->delete($key);
        }
    }

    /**
     * @param list<string> $keys
     */
    private function deletePrefixKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $storage = $this->getMetadataStorage();
        if (count($keys) > 1 && method_exists($storage, 'deleteMany')) {
            $storage->deleteMany($keys);

            return;
        }
        foreach ($keys as $key) {
            $storage->delete($key);
        }
    }

    private function relocateExactOrPrefix(string $oldKey, string $newKey, bool $exact): void
    {
        $storage = $this->getMetadataStorage();
        if ($exact && method_exists($storage, 'relocatePrefixes')) {
            $storage->relocatePrefixes([['old' => $oldKey, 'new' => $newKey, 'exact' => true]]);

            return;
        }

        $storage->relocatePrefix($oldKey, $newKey);
    }

    /**
     * @param list<array{old: string, new: string}> $pairs
     */
    private function relocatePairs(array $pairs, bool $exact): void
    {
        if ($pairs === []) {
            return;
        }
        $storage = $this->getMetadataStorage();
        if (method_exists($storage, 'relocatePrefixes')) {
            $items = [];
            foreach ($pairs as $pair) {
                $items[] = ['old' => $pair['old'], 'new' => $pair['new'], 'exact' => $exact];
            }
            $storage->relocatePrefixes($items);

            return;
        }
        foreach ($pairs as $pair) {
            $storage->relocatePrefix($pair['old'], $pair['new']);
        }
    }

    /**
     * @return list<string>
     */
    private function resolveEquivalentCanonicalKeys(
        ProfileConfig $triggerProfile,
        VolumeConfig $volume,
        string $path,
        string $fallbackCanonical,
    ): array {
        $keys = [$fallbackCanonical];
        $provider = $this->getConfigProvider();
        if ($provider === null || !$this->hasVolumeRegistry()) {
            return $keys;
        }
        $isLocal = $volume->isLocalFilesystem();
        $isSharedService = strtolower($volume->driver) === 'flysystemservice';
        $normalizer = $this->pathNormalizer ??= new PathNormalizer();

        try {
            foreach ($provider->getProfileNames() as $name) {
                $profile = $name === $triggerProfile->name ? $triggerProfile : $provider->getProfile($name);
                if ($isLocal || $isSharedService) {
                    $vols = $this->resolveProfileVolumes($profile);
                    $found = $isLocal
                        ? $normalizer->resolveLocalCanonicalKeysForTarget($volume, $path, $profile->basePath, $vols)
                        : $normalizer->resolveFlysystemServiceCanonicalKeysForTarget($volume, $path, $profile->basePath, $vols);
                    foreach ($found as $key) {
                        if ($key !== '' && !in_array($key, $keys, true)) {
                            $keys[] = $key;
                        }
                    }
                } elseif ($profile->basePath !== $triggerProfile->basePath) {
                    $altKey = $normalizer->buildCanonicalKey($volume, $path, $profile->basePath);
                    if ($altKey !== '' && !in_array($altKey, $keys, true)) {
                        $keys[] = $altKey;
                    }
                }
            }
        } catch (Throwable) {
        }

        return $keys;
    }

    /**
     * @return list<array{old: string, new: string}>
     */
    private function resolveEquivalentCanonicalRelocationPairs(
        ProfileConfig $triggerProfile,
        VolumeConfig $sourceVolume,
        string $oldPath,
        string $oldCanonical,
        VolumeConfig $destVolume,
        string $newPath,
        string $newCanonical,
    ): array {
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
        $addPair($oldCanonical, $newCanonical);

        $provider = $this->getConfigProvider();
        if ($provider === null || !$this->hasVolumeRegistry()) {
            return $pairs;
        }
        $bothLocal = $sourceVolume->isLocalFilesystem() && $destVolume->isLocalFilesystem();
        $bothSharedService = strtolower($sourceVolume->driver) === 'flysystemservice' && strtolower($destVolume->driver) === 'flysystemservice';
        $normalizer = $this->pathNormalizer ??= new PathNormalizer();

        try {
            foreach ($provider->getProfileNames() as $name) {
                $profile = $name === $triggerProfile->name ? $triggerProfile : $provider->getProfile($name);
                if ($bothLocal || $bothSharedService) {
                    $found = $normalizer->resolveEquivalentCanonicalRelocations(
                        $sourceVolume,
                        $oldPath,
                        $destVolume,
                        $newPath,
                        $profile->basePath,
                        $this->resolveProfileVolumes($profile),
                    );
                    foreach ($found as $pair) {
                        $addPair($pair['old'], $pair['new']);
                    }
                } elseif ($profile->basePath !== $triggerProfile->basePath) {
                    $addPair(
                        $normalizer->buildCanonicalKey($sourceVolume, $oldPath, $profile->basePath),
                        $normalizer->buildCanonicalKey($destVolume, $newPath, $profile->basePath),
                    );
                }
            }
        } catch (Throwable) {
        }

        return $pairs;
    }

    private function extractRelativePathFromCanonical(VolumeConfig $volume, string $basePath, string $canonicalPath): ?string
    {
        $normalizer = $this->pathNormalizer ??= new PathNormalizer();
        $rootCanonical = $normalizer->buildCanonicalKey($volume, '', $basePath);
        $prefix = PathNormalizer::buildCanonicalChildPrefix($rootCanonical);
        if (!str_starts_with($canonicalPath, $prefix)) {
            return null;
        }

        return ltrim(substr($canonicalPath, strlen($prefix)), '/');
    }

    /**
     * @return list<VolumeConfig>
     */
    private function resolveProfileVolumes(ProfileConfig $profile): array
    {
        $registry = $this->getVolumeRegistry();
        if ($registry === null) {
            return [];
        }
        $scope = $registry->getDynamicScopeKey($profile);
        $this->profileVolumesCache ??= new WeakMap();
        if (isset($this->profileVolumesCache[$profile]) && $this->profileVolumesCache[$profile]['scope'] === $scope) {
            return $this->profileVolumesCache[$profile]['volumes'];
        }
        $volumes = [];
        $seen = [];
        try {
            foreach ($registry->getVolumesForProfile($profile) as $vol) {
                $sig = $vol->driver . "\0" . $vol->name . "\0" . ($vol->path ?? '') . "\0" . (string) ($vol->driverOptions['prefix'] ?? '');
                $seen[$sig] = true;
                $volumes[] = $vol;
            }
        } catch (Throwable) {
        }
        if ($profile->isUserScopeEnabled()) {
            try {
                foreach ($registry->getRawVolumesForProfile($profile) as $rawVol) {
                    if (
                        ($rawVol->path !== null && str_contains($rawVol->path, '{'))
                        || (is_string($rawVol->driverOptions['prefix'] ?? null) && str_contains($rawVol->driverOptions['prefix'], '{'))
                    ) {
                        continue;
                    }
                    $sig = $rawVol->driver . "\0" . $rawVol->name . "\0" . ($rawVol->path ?? '') . "\0" . (string) ($rawVol->driverOptions['prefix'] ?? '');
                    if (!isset($seen[$sig])) {
                        $seen[$sig] = true;
                        $volumes[] = $rawVol;
                    }
                }
            } catch (Throwable) {
            }
        }
        $this->profileVolumesCache[$profile] = ['scope' => $scope, 'volumes' => $volumes];

        return $volumes;
    }
}
