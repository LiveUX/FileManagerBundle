<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\EventListener;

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

    /** @var list<array{profile: ProfileConfig, path: string, volume: VolumeConfig, localTempPath: ?string}> */
    private array $pendingEnrichments = [];

    /** @var list<string> */
    private array $pendingDeletes = [];

    /** @var list<string> */
    private array $pendingExactDeletes = [];

    /** @var list<array{old: string, new: string, exact?: bool}> */
    private array $pendingRelocations = [];

    /** @var list<array{0: string, 1: string}> */
    private array $pendingSingleCopies = [];

    public function __construct(
        private readonly ?FolderMetadataStorageInterface $metadataStorage = null,
        private readonly ?AssetEnrichmentService $enrichmentService = null,
        private readonly ?VolumeRegistry $volumeRegistry = null,
        private readonly ?RequestStack $requestStack = null,
        private readonly ?ContainerInterface $lazyServices = null,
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

    public function reset(): void
    {
        $this->pendingEnrichments = [];
        $this->deferEnrichment = false;
        $this->batchDepth = 0;
        $this->pendingDeletes = [];
        $this->pendingExactDeletes = [];
        $this->pendingRelocations = [];
        $this->pendingSingleCopies = [];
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

    private function flushBatch(): void
    {
        $deletes = $this->pendingDeletes;
        $exactDeletes = $this->pendingExactDeletes;
        $relocations = $this->pendingRelocations;
        $copies = $this->pendingSingleCopies;
        $this->pendingDeletes = [];
        $this->pendingExactDeletes = [];
        $this->pendingRelocations = [];
        $this->pendingSingleCopies = [];

        if ($deletes === [] && $exactDeletes === [] && $relocations === [] && $copies === []) {
            return;
        }

        $storage = $this->getMetadataStorage();

        if ($deletes !== [] || $exactDeletes !== []) {
            $uniqueDeletes = array_values(array_unique($deletes));
            $uniqueExactDeletes = array_values(array_unique($exactDeletes));
            if (method_exists($storage, 'deleteMany')) {
                $storage->deleteMany($uniqueDeletes, $uniqueExactDeletes);
            } else {
                foreach (array_merge($uniqueDeletes, $uniqueExactDeletes) as $key) {
                    $storage->delete($key);
                }
            }
        }

        if ($relocations !== []) {
            if (
                method_exists($storage, 'relocatePrefixes')
                && (count($relocations) > 1 || ($relocations[0]['exact'] ?? false) === true)
            ) {
                $storage->relocatePrefixes($relocations);
            } else {
                foreach ($relocations as $reloc) {
                    $storage->relocatePrefix($reloc['old'], $reloc['new']);
                }
            }
        }

        if ($copies !== []) {
            if (method_exists($storage, 'preload')) {
                $srcKeys = array_values(array_unique(array_column($copies, 0)));
                $storage->preload($srcKeys);
            }
            $toSave = [];
            $emptyDstKeys = [];
            foreach ($copies as [$srcKey, $dstKey]) {
                $meta = $storage->get($srcKey);
                if (!$meta->isEmpty()) {
                    $toSave[$dstKey] = $meta;
                    unset($emptyDstKeys[$dstKey]);
                } elseif (!isset($toSave[$dstKey])) {
                    $emptyDstKeys[$dstKey] = true;
                }
            }
            if ($emptyDstKeys !== []) {
                $keysToClear = array_keys($emptyDstKeys);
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
                        $storage->save($dstKey, $meta);
                    }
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
            if ($this->batchDepth > 0) {
                $this->pendingExactDeletes[] = $event->canonicalPath;

                return;
            }
            $storage = $this->getMetadataStorage();
            if (method_exists($storage, 'deleteMany')) {
                $storage->deleteMany([], [$event->canonicalPath]);
            } else {
                $storage->delete($event->canonicalPath);
            }

            return;
        }

        if ($event->trashCanonicalPath !== null && $event->trashCanonicalPath !== '') {
            if ($this->batchDepth > 0) {
                $this->pendingRelocations[] = ['old' => $event->canonicalPath, 'new' => $event->trashCanonicalPath, 'exact' => true];

                return;
            }
            $this->relocateExactOrPrefix($event->canonicalPath, $event->trashCanonicalPath, true);
        }
    }

    public function onFolderDeleted(FolderDeletedEvent $event): void
    {
        if (!$event->movedToTrash) {
            if ($this->batchDepth > 0) {
                $this->pendingDeletes[] = $event->canonicalPath;

                return;
            }
            $this->getMetadataStorage()->delete($event->canonicalPath);

            return;
        }

        if ($event->trashCanonicalPath !== null && $event->trashCanonicalPath !== '') {
            if ($this->batchDepth > 0) {
                $this->pendingRelocations[] = ['old' => $event->canonicalPath, 'new' => $event->trashCanonicalPath, 'exact' => false];

                return;
            }
            $this->getMetadataStorage()->relocatePrefix($event->canonicalPath, $event->trashCanonicalPath);
        }
    }

    public function onItemRenamed(ItemRenamedEvent $event): void
    {
        $this->relocateExactOrPrefix($event->canonicalPath, $event->newCanonicalPath, !$event->isFolder);
    }

    public function onItemMoved(ItemMovedEvent $event): void
    {
        if (!$event->isCopy) {
            if ($this->batchDepth > 0) {
                $this->pendingRelocations[] = ['old' => $event->canonicalPath, 'new' => $event->targetCanonicalPath, 'exact' => !$event->isFolder];

                return;
            }
            $this->relocateExactOrPrefix($event->canonicalPath, $event->targetCanonicalPath, !$event->isFolder);

            return;
        }

        if ($event->isFolder) {
            $this->copyFilteredFolderMetadata(
                $event->profile,
                $event->targetVolume,
                $event->canonicalPath,
                $event->targetPath,
                $event->targetCanonicalPath,
                $event->childPaths,
            );

            return;
        }

        if ($this->batchDepth > 0) {
            $this->pendingSingleCopies[] = [$event->canonicalPath, $event->targetCanonicalPath];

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
        if ($event->isFolder) {
            $this->copyFilteredFolderMetadata(
                $event->profile,
                $event->volume,
                $event->canonicalPath,
                $event->clonedPath,
                $event->clonedCanonicalPath,
                $event->childPaths,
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
    ): void {
        $storage = $this->getMetadataStorage();
        if (!$this->hasVolumeRegistry() && $knownTargetChildPaths === []) {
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
                if ($canonicalKey === $sourceCanonicalPrefix || str_starts_with($canonicalKey, $sourceSlashPrefix)) {
                    $relevant[$canonicalKey] = $meta;
                }
            }
            if ($relevant === []) {
                return;
            }

            $hasChildEntries = count($relevant) > (isset($relevant[$sourceCanonicalPrefix]) ? 1 : 0);
            if ($hasChildEntries) {
                $existingPaths = $knownTargetChildPaths !== []
                    ? $this->indexKnownTargetPaths($knownTargetChildPaths, $targetFolderPath)
                    : $this->collectExistingTargetPaths($profile, $targetVolume, $targetFolderPath);
            } else {
                $existingPaths = [];
            }

            $toSave = [];
            foreach ($relevant as $sourceKey => $meta) {
                if ($sourceKey === $sourceCanonicalPrefix) {
                    $toSave[$targetCanonicalPrefix] = $meta;
                    continue;
                }
                $rel = ltrim(substr($sourceKey, strlen($sourceCanonicalPrefix)), '/');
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
                        $storage->save($key, $meta);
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
            if ($canonicalKey === $targetCanonicalPrefix || str_starts_with($canonicalKey, $targetSlashPrefix)) {
                $staleKeys[] = $canonicalKey;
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
        $normalizer = new PathNormalizer();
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
            while ($ancestor !== '' && $ancestor !== $targetFolderPath) {
                $existingPaths[$ancestor] = true;
                $ancestor = PathNormalizer::dirnameUtf8($ancestor);
            }
        }

        return $existingPaths;
    }

    public function onTrashRestored(TrashRestoredEvent $event): void
    {
        if ($event->originalCanonicalPath !== null && $event->originalCanonicalPath !== $event->canonicalPath) {
            $this->relocateExactOrPrefix($event->originalCanonicalPath, $event->canonicalPath, $event->isFolder === false);
        }
    }

    public function onTrashPurged(TrashPurgedEvent $event): void
    {
        $keysToDelete = [];
        if ($event->trashCanonicalPath !== null && $event->trashCanonicalPath !== '') {
            $keysToDelete[] = $event->trashCanonicalPath;
        }
        if ($event->originalCanonicalPath !== null && $event->originalCanonicalPath !== '') {
            $keysToDelete[] = $event->originalCanonicalPath;
        }

        if ($keysToDelete === []) {
            return;
        }

        if ($this->batchDepth > 0) {
            foreach ($keysToDelete as $key) {
                $this->pendingDeletes[] = $key;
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

    private function relocateExactOrPrefix(string $oldKey, string $newKey, bool $exact): void
    {
        $storage = $this->getMetadataStorage();
        if ($exact && method_exists($storage, 'relocatePrefixes')) {
            $storage->relocatePrefixes([['old' => $oldKey, 'new' => $newKey, 'exact' => true]]);

            return;
        }

        $storage->relocatePrefix($oldKey, $newKey);
    }
}
