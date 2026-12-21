<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use DateTimeImmutable;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\TrashPurgedEvent;
use LiveUX\FileManagerBundle\Event\TrashRestoredEvent;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Model\TrashEntry;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

final class TrashManager implements ResetInterface
{
    private const int MAX_TRASH_MOVE_ITEMS = 5000;

    /**
     * Re-entrant per-process lock reference counters for physical volume trash operations.
     *
     * @var array<string, int>
     */
    private static array $heldTrashLocks = [];

    private int $bulkBatchDepth = 0;

    /** @var array<string, array<string, TrashEntry>> */
    private array $bulkBatchTrashCache = [];

    /** @var array<string, array<string, true>> */
    private array $bulkBatchProtectedOrigPaths = [];

    /**
     * Purged events queued while an outer re-entrant trash lock is held; dispatched strictly AFTER
     * releasing the OS `flock` in the outermost `withTrashLock()` frame to prevent lock-order deadlocks.
     *
     * @var array<string, list<TrashPurgedEvent>>
     */
    private array $deferredPurgedEventsByLock = [];

    private readonly FileManagerAuthorizer $authorizer;

    public function __construct(
        private readonly VolumeRegistry $volumeRegistry,
        private readonly PathNormalizer $pathNormalizer,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private readonly ?string $localMetaFallbackFile = null,
        ?AuthorizationCheckerInterface $authChecker = null,
        private readonly ?StorageQuotaChecker $quotaChecker = null,
        private readonly ?FlysystemStorageFactory $storageFactory = null,
        private readonly ?FolderMetadataStorageInterface $metadataStorage = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function reset(): void
    {
        $this->authorizer->reset();
        $this->bulkBatchDepth = 0;
        $this->bulkBatchTrashCache = [];
        $this->bulkBatchProtectedOrigPaths = [];
        $this->deferredPurgedEventsByLock = [];
    }

    /**
     * Executes a bulk delete/trash batch with a shared in-memory trash index snapshot so
     * FIFO eviction planning reads `.meta.json` sidecars ONCE per volume instead of O(B * T) times.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function withBulkTrashBatch(callable $callback): mixed
    {
        ++$this->bulkBatchDepth;
        try {
            return $callback();
        } finally {
            --$this->bulkBatchDepth;
            if ($this->bulkBatchDepth <= 0) {
                $this->bulkBatchDepth = 0;
                $this->bulkBatchTrashCache = [];
                $this->bulkBatchProtectedOrigPaths = [];
            }
        }
    }

    /**
     * Acquires the per-volume exclusive trash lock ONCE around a bulk trash batch so nested
     * `moveToTrash()` calls hit the re-entrant lock fast-path without wiping `$bulkBatchTrashCache`
     * (reducing O(B * T) `.meta.json` sidecar scans down to O(T) and closing pre-check TOCTOU).
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function withLockedBulkTrashBatch(ProfileConfig $profile, VolumeConfig $volume, callable $callback): mixed
    {
        return $this->withTrashLock($profile, $volume, fn (): mixed => $this->withBulkTrashBatch($callback));
    }

    public function isEnabled(ProfileConfig $profile): bool
    {
        return ($profile->trash['enabled'] ?? true) === true;
    }

    /**
     * @param list<array{attr: StorageAttributes, path: string}>|null $preScannedEntries
     */
    public function moveToTrash(
        ProfileConfig $profile,
        string $path,
        ?string $volumeName = null,
        ?string $deletedBy = null,
        ?int $precomputedSize = null,
        ?bool $precomputedIsFolder = null,
        ?array $preScannedEntries = null,
        ?VolumeConfig $resolvedVolume = null,
        ?FilesystemOperator $resolvedFilesystem = null,
    ): TrashEntry {
        if (!$this->isEnabled($profile)) {
            throw new AccessDeniedException('Trash is disabled for this profile.', 'errors.access_denied');
        }

        $snapshotDate = new DateTimeImmutable();
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $resolvedFilesystem ?? $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $cleanPath = $this->pathNormalizer->normalize($path);
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        $this->fileSecurityGuard->assertNotTrashAncestor($cleanPath, $profile);

        if ($cleanPath === '') {
            throw new FileManagerException('Cannot move root directory to trash.', 'errors.cannot_trash_root');
        }

        $pendingPurgedEvents = [];
        $primaryError = null;
        try {
            $entry = $this->withTrashLock($profile, $volume, function () use ($profile, $volume, $filesystem, $cleanPath, $deletedBy, $precomputedSize, $precomputedIsFolder, $preScannedEntries, &$pendingPurgedEvents): TrashEntry {
                if ($precomputedIsFolder !== null) {
                    $isFolder = $precomputedIsFolder;
                } else {
                    $isFolder = $filesystem->directoryExists($cleanPath);
                    if (!$isFolder && !$filesystem->fileExists($cleanPath)) {
                        throw new FileManagerException(sprintf('Item "%s" does not exist.', $cleanPath), 'errors.item_not_found', ['%path%' => $cleanPath]);
                    }
                }

                $size = $precomputedSize !== null
                    ? max(0, $precomputedSize)
                    : ($isFolder ? $this->calculateFolderSize($filesystem, $cleanPath) : $filesystem->fileSize($cleanPath));
                $entriesToEvict = $this->planFifoTrashEvictions($profile, $volume->name, $size, null, [], $volume, $filesystem);
                $trashId = date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
                $trashDir = $this->getTrashDir($profile);
                $entryDir = $trashDir . '/' . $trashId;
                $itemName = PathNormalizer::basenameUtf8($cleanPath);
                $payloadPath = $entryDir . '/' . $itemName;
                $metaPath = $entryDir . '/.meta.json';

                $plannedEntries = null;
                if ($isFolder && !$volume->isLocalFilesystem() && $preScannedEntries !== null) {
                    $plannedEntries = [];
                    foreach ($preScannedEntries as $item) {
                        $relative = ltrim(substr($item['path'], strlen($cleanPath)), '/');
                        $plannedEntries[] = [
                            'attr' => $item['attr'],
                            'src' => $item['path'],
                            'dst' => $this->pathNormalizer->join($payloadPath, $relative),
                        ];
                    }
                }

                $sourceRemovalStarted = false;
                try {
                    if ($volume->isLocalFilesystem()) {
                        $filesystem->createDirectory($entryDir);
                    }
                    $this->moveItem($filesystem, $volume, $cleanPath, $payloadPath, $isFolder, $plannedEntries, $sourceRemovalStarted);
                } catch (Throwable $e) {
                    if (!$sourceRemovalStarted) {
                        try {
                            $filesystem->deleteDirectory($entryDir);
                        } catch (Throwable) {
                            // Best-effort cleanup of partially copied non-local folder before source removal.
                        }
                    }
                    throw $e;
                }

                $entry = new TrashEntry(
                    id: $trashId,
                    name: $itemName,
                    originalPath: $cleanPath,
                    volume: $volume->name,
                    isFolder: $isFolder,
                    size: $size,
                    deletedAt: time(),
                    deletedBy: $deletedBy,
                );

                try {
                    $this->persistMetaEntry($filesystem, $volume, $metaPath, $entry, $profile->basePath);
                } catch (Throwable $metaError) {
                    try {
                        $rollbackStarted = false;
                        $this->moveItem($filesystem, $volume, $payloadPath, $cleanPath, $isFolder, null, $rollbackStarted);
                        $filesystem->deleteDirectory($entryDir);
                    } catch (Throwable) {
                        // Preserve trash payload if rollback fails so data is never silently lost.
                    }
                    throw $metaError;
                }
                $this->recordBatchTrashAddition($profile, $volume, $entry);

                if ($entriesToEvict !== []) {
                    try {
                        $this->evictPlannedTrashEntriesLocked($profile, $volume, $filesystem, $entriesToEvict, [$cleanPath => true], $pendingPurgedEvents);
                    } catch (Throwable) {
                        // Entry is already committed in trash; never report the committed move as failed on eviction error.
                        $this->resetAfterFailedEviction($profile, $volume);
                    }
                }

                return $entry;
            });

            return $entry;
        } catch (Throwable $e) {
            $primaryError = $e;
            throw $e;
        } finally {
            if ($pendingPurgedEvents !== []) {
                try {
                    $this->dispatchOrDeferPurgedEvents($profile, $volume, $pendingPurgedEvents);
                } catch (Throwable $dispatchError) {
                    if ($primaryError === null) {
                        throw $dispatchError;
                    }
                }
            }
        }
    }

    /**
     * Moves multiple pre-validated items to trash, batching single-file AwsS3 moves via
     * concurrent `CopyObject` + `PutObject` (`.meta.json`) + single `DeleteObjects` calls
     * instead of 4 sequential S3 HTTP calls per file.
     *
     * @param list<array{cleanPath: string, isFolder: bool, totalBytes: int, preScannedEntries?: list<array{attr: StorageAttributes, path: string}>|null}> $items
     * @param array<string, TrashEntry>                                                                                                                    $completedEntries Populated incrementally so callers can still emit events on partial failure
     *
     * @return array<string, TrashEntry> Map of cleanPath => TrashEntry
     */
    public function moveBatchToTrash(
        ProfileConfig $profile,
        array $items,
        ?string $volumeName = null,
        ?string $deletedBy = null,
        array &$completedEntries = [],
        ?VolumeConfig $resolvedVolume = null,
        ?FilesystemOperator $resolvedFilesystem = null,
    ): array {
        if (!$this->isEnabled($profile)) {
            throw new AccessDeniedException('Trash is disabled for this profile.', 'errors.access_denied');
        }
        if ($items === []) {
            return [];
        }

        $snapshotDate = new DateTimeImmutable();
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $resolvedFilesystem ?? $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);

        $singleFiles = [];
        $fallbackItems = [];
        foreach ($items as $item) {
            if ($item['isFolder']) {
                $fallbackItems[] = $item;
            } else {
                $singleFiles[] = $item;
            }
        }

        $entries = [];
        $storageFactory = $this->storageFactory;
        $canCloudBatch = count($singleFiles) >= 2
            && !$volume->isLocalFilesystem()
            && $storageFactory !== null
            && $storageFactory->canRunS3CommandPool($volume, $filesystem);

        if ($canCloudBatch) {
            $pendingPurgedEvents = [];
            $unbatchedFiles = [];
            $batchPrimaryException = null;
            try {
                $this->withTrashLock($profile, $volume, function () use (
                    $profile,
                    $volume,
                    $filesystem,
                    $storageFactory,
                    $singleFiles,
                    $deletedBy,
                    &$entries,
                    &$completedEntries,
                    &$pendingPurgedEvents,
                    &$unbatchedFiles,
                ): void {
                    $trashDir = $this->getTrashDir($profile);
                    $now = time();

                    $planned = [];
                    $plannedTrashIds = [];
                    $copyPairs = [];
                    foreach ($singleFiles as $file) {
                        $cleanPath = $file['cleanPath'];
                        if (isset($planned[$cleanPath])) {
                            continue;
                        }
                        $size = max(0, $file['totalBytes']);
                        $trashId = date('Ymd_His', $now) . '_' . substr(bin2hex(random_bytes(5)), 0, 10);
                        $entryDir = $trashDir . '/' . $trashId;
                        $itemName = PathNormalizer::basenameUtf8($cleanPath);
                        $payloadPath = $entryDir . '/' . $itemName;
                        $metaPath = $entryDir . '/.meta.json';
                        $plannedTrashIds[$trashId] = true;
                        $planned[$cleanPath] = [
                            'item' => $file,
                            'trashId' => $trashId,
                            'payloadPath' => $payloadPath,
                            'metaPath' => $metaPath,
                            'entry' => new TrashEntry(
                                id: $trashId,
                                name: $itemName,
                                originalPath: $cleanPath,
                                volume: $volume->name,
                                isFolder: false,
                                size: $size,
                                deletedAt: $now,
                                deletedBy: $deletedBy,
                            ),
                        ];
                        $copyPairs[] = ['src' => $cleanPath, 'dest' => $payloadPath, 'size' => $size];
                    }

                    // Snapshot existing trash under the lock BEFORE copying new payloads so orphan recovery
                    // in listTrash() can never count or self-evict newly copied batch objects.
                    $preCopyTrashEntries = $this->resolveTrashMaxBytes($profile) > 0
                        ? $this->listTrashForPlanning($profile, $volume)
                        : null;

                    $copied = $storageFactory->batchCopyS3Objects($volume, $copyPairs, $filesystem, 6);
                    $metaWrites = [];
                    $copiedSources = [];
                    $copiedBytes = 0;
                    foreach ($planned as $cleanPath => $info) {
                        $cleanPathStr = (string) $cleanPath;
                        if (!isset($copied[$cleanPathStr])) {
                            $unbatchedFiles[] = $info['item'];
                            continue;
                        }
                        $copiedSources[] = $cleanPathStr;
                        $itemBytes = max(0, $info['item']['totalBytes']);
                        $copiedBytes = ($itemBytes > PHP_INT_MAX - $copiedBytes) ? PHP_INT_MAX : ($copiedBytes + $itemBytes);
                        $json = json_encode($info['entry']->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                        if (!is_string($json)) {
                            throw new FileManagerException('Unable to serialize trash metadata.', 'errors.action_failed');
                        }
                        $metaWrites[] = [
                            'path' => $info['metaPath'],
                            'body' => $json,
                            'contentType' => 'application/json',
                        ];
                    }

                    if ($copiedSources === []) {
                        return;
                    }

                    // Plan FIFO evictions ONLY for actually copied bytes so a failed S3 batch never deletes old trash.
                    // Clean up copied S3 payloads and any written local fallback metadata if planning/persistence fails.
                    /** @var array<string, true> $writtenFallbackIds */
                    $writtenFallbackIds = [];
                    try {
                        $entriesToEvict = $this->planFifoTrashEvictions($profile, $volume->name, $copiedBytes, $preCopyTrashEntries, $plannedTrashIds, $volume, $filesystem);

                        $writtenMeta = count($metaWrites) >= 2
                            ? $storageFactory->batchWriteS3Objects($volume, $metaWrites, $filesystem, 6)
                            : [];

                        $missingMetaEntries = [];
                        foreach ($copiedSources as $cleanPath) {
                            $info = $planned[$cleanPath];
                            if (!isset($writtenMeta[$info['metaPath']])) {
                                $missingMetaEntries[] = $info;
                            }
                        }
                        if ($missingMetaEntries !== []) {
                            // When all batched .meta.json PUTs failed (e.g. MIME-restricted bucket like Supabase),
                            // persist all metadata entries in ONE locked local fallback write instead of N failing S3 PUTs + N flocks.
                            $allBatchFailed = count($metaWrites) >= 2 && $writtenMeta === [];
                            $fallbackBatch = [];
                            foreach ($missingMetaEntries as $info) {
                                if ($allBatchFailed) {
                                    $fallbackBatch[] = $info['entry'];
                                } else {
                                    $this->persistMetaEntry($filesystem, $volume, $info['metaPath'], $info['entry'], $profile->basePath);
                                    $writtenFallbackIds[$info['trashId']] = true;
                                }
                            }
                            if ($fallbackBatch !== []) {
                                $this->saveLocalFallbackEntriesBatch($volume, $fallbackBatch, $profile->basePath);
                                foreach ($fallbackBatch as $fbEntry) {
                                    $writtenFallbackIds[$fbEntry->id] = true;
                                }
                            }
                        }
                    } catch (Throwable $e) {
                        $this->rollbackBatchTrashCopies(
                            $filesystem,
                            $volume,
                            $storageFactory,
                            $planned,
                            $copiedSources,
                            array_keys($writtenFallbackIds),
                            $profile->basePath,
                        );

                        throw $e;
                    }

                    $protectedOrigPaths = [];
                    $ambiguousRetainedPaths = [];
                    $failedDeletePath = null;
                    try {
                        try {
                            $deletedOriginals = count($copiedSources) >= 2
                                ? $storageFactory->batchDeleteS3Objects($volume, $copiedSources, $filesystem)
                                : [];
                        } catch (Throwable $batchDelErr) {
                            $probeMap = [];
                            try {
                                $probeMap = count($copiedSources) >= 2
                                    ? $storageFactory->batchHeadS3Objects($volume, $copiedSources, $filesystem)
                                    : [];
                            } catch (Throwable) {
                                $probeMap = [];
                            }
                            $uncommittedSources = [];
                            $uncommittedFallbackIds = [];
                            foreach ($copiedSources as $cleanPath) {
                                if (isset($probeMap[$cleanPath]['exists'])) {
                                    $sourceState = $probeMap[$cleanPath]['exists'] ? 'present' : 'gone';
                                } else {
                                    try {
                                        $sourceState = $filesystem->fileExists($cleanPath) ? 'present' : 'gone';
                                    } catch (Throwable) {
                                        $sourceState = 'unknown';
                                    }
                                }
                                if ($sourceState === 'gone') {
                                    $entry = $planned[$cleanPath]['entry'];
                                    $this->recordBatchTrashAddition($profile, $volume, $entry);
                                    $entries[$cleanPath] = $entry;
                                    $completedEntries[$cleanPath] = $entry;
                                    $protectedOrigPaths[$cleanPath] = true;
                                    continue;
                                }
                                if ($sourceState === 'unknown') {
                                    $ambiguousRetainedPaths[$cleanPath] = true;
                                    continue;
                                }
                                $uncommittedSources[] = $cleanPath;
                                $tId = $planned[$cleanPath]['trashId'];
                                if (isset($writtenFallbackIds[$tId])) {
                                    $uncommittedFallbackIds[] = $tId;
                                }
                            }

                            throw $batchDelErr;
                        }

                        // Record every batch-deleted original FIRST before sequential fallbacks so a partial failure
                        // never loses tracking or skips FIFO eviction for already-trashed items.
                        foreach ($copiedSources as $cleanPath) {
                            if (isset($deletedOriginals[$cleanPath])) {
                                $entry = $planned[$cleanPath]['entry'];
                                $this->recordBatchTrashAddition($profile, $volume, $entry);
                                $entries[$cleanPath] = $entry;
                                $completedEntries[$cleanPath] = $entry;
                                $protectedOrigPaths[$cleanPath] = true;
                            }
                        }
                        foreach ($copiedSources as $cleanPath) {
                            if (isset($deletedOriginals[$cleanPath])) {
                                continue;
                            }
                            $failedDeletePath = $cleanPath;
                            $filesystem->delete($cleanPath);
                            $failedDeletePath = null;
                            $entry = $planned[$cleanPath]['entry'];
                            $this->recordBatchTrashAddition($profile, $volume, $entry);
                            $entries[$cleanPath] = $entry;
                            $completedEntries[$cleanPath] = $entry;
                            $protectedOrigPaths[$cleanPath] = true;
                        }
                    } catch (Throwable $deleteErr) {
                        // On ambiguous remote delete failures (e.g. timeout/5xx after server-side delete),
                        // preserve the trash copy unless the source is confirmed still present.
                        // Only emit commit/eviction tracking when the source is confirmed gone (fileExists() === false);
                        // if the existence probe itself fails (e.g. 403), retain the copy without false deletion events.
                        if ($failedDeletePath !== null && !isset($protectedOrigPaths[$failedDeletePath])) {
                            $sourceState = 'unknown';
                            try {
                                $sourceState = $filesystem->fileExists($failedDeletePath) ? 'present' : 'gone';
                            } catch (Throwable) {
                                $sourceState = 'unknown';
                            }
                            if ($sourceState === 'gone') {
                                $entry = $planned[$failedDeletePath]['entry'];
                                $this->recordBatchTrashAddition($profile, $volume, $entry);
                                $entries[$failedDeletePath] = $entry;
                                $completedEntries[$failedDeletePath] = $entry;
                                $protectedOrigPaths[$failedDeletePath] = true;
                            } elseif ($sourceState === 'unknown') {
                                $ambiguousRetainedPaths[$failedDeletePath] = true;
                            }
                        }
                        $uncommittedSources = [];
                        $uncommittedFallbackIds = [];
                        foreach ($copiedSources as $cleanPath) {
                            if (isset($protectedOrigPaths[$cleanPath]) || isset($ambiguousRetainedPaths[$cleanPath])) {
                                continue;
                            }
                            $uncommittedSources[] = $cleanPath;
                            $tId = $planned[$cleanPath]['trashId'];
                            if (isset($writtenFallbackIds[$tId])) {
                                $uncommittedFallbackIds[] = $tId;
                            }
                        }
                        if ($uncommittedSources !== [] || $uncommittedFallbackIds !== []) {
                            $this->rollbackBatchTrashCopies(
                                $filesystem,
                                $volume,
                                $storageFactory,
                                $planned,
                                $uncommittedSources,
                                $uncommittedFallbackIds,
                                $profile->basePath,
                            );
                        }

                        throw $deleteErr;
                    } finally {
                        if ($entriesToEvict !== [] && ($protectedOrigPaths !== [] || $ambiguousRetainedPaths !== [])) {
                            try {
                                $effectiveEvictions = $entriesToEvict;
                                if (count($protectedOrigPaths) < count($copiedSources)) {
                                    $actualTrashedBytes = 0;
                                    foreach (array_keys($protectedOrigPaths + $ambiguousRetainedPaths) as $retainedPath) {
                                        $itemBytes = max(0, $planned[$retainedPath]['entry']->size);
                                        $actualTrashedBytes = ($itemBytes > PHP_INT_MAX - $actualTrashedBytes) ? PHP_INT_MAX : ($actualTrashedBytes + $itemBytes);
                                    }
                                    try {
                                        $effectiveEvictions = $this->planFifoTrashEvictions($profile, $volume->name, $actualTrashedBytes, $preCopyTrashEntries, $plannedTrashIds, $volume, $filesystem);
                                    } catch (Throwable) {
                                        $effectiveEvictions = [];
                                        $this->resetAfterFailedEviction($profile, $volume);
                                    }
                                }
                                if ($effectiveEvictions !== []) {
                                    $this->evictPlannedTrashEntriesLocked($profile, $volume, $filesystem, $effectiveEvictions, $protectedOrigPaths + $ambiguousRetainedPaths, $pendingPurgedEvents);
                                }
                            } catch (Throwable) {
                                // Committed items are already in trash; never report the committed batch move as failed on eviction error.
                                $this->resetAfterFailedEviction($profile, $volume);
                            }
                        }
                    }
                });
            } catch (Throwable $e) {
                $batchPrimaryException = $e;

                throw $e;
            } finally {
                if ($pendingPurgedEvents !== []) {
                    try {
                        $this->dispatchOrDeferPurgedEvents($profile, $volume, $pendingPurgedEvents);
                    } catch (Throwable $dispatchErr) {
                        if ($batchPrimaryException === null) {
                            throw $dispatchErr;
                        }
                    }
                }
            }
            foreach ($unbatchedFiles as $item) {
                $fallbackItems[] = $item;
            }
        } else {
            foreach ($singleFiles as $item) {
                $fallbackItems[] = $item;
            }
        }

        foreach ($fallbackItems as $item) {
            $entry = $this->moveToTrash(
                $profile,
                $item['cleanPath'],
                $volume->name,
                $deletedBy,
                $item['totalBytes'],
                $item['isFolder'],
                $item['preScannedEntries'] ?? null,
                $volume,
                $filesystem,
            );
            $entries[$item['cleanPath']] = $entry;
            $completedEntries[$item['cleanPath']] = $entry;
        }

        return $entries;
    }

    /**
     * @return list<TrashEntry>
     */
    public function listTrash(
        ProfileConfig $profile,
        ?string $volumeName = null,
        bool $enforceVoter = false,
        ?VolumeConfig $resolvedVolume = null,
        ?FilesystemOperator $resolvedFilesystem = null,
    ): array {
        $snapshotDate = new DateTimeImmutable();
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $resolvedFilesystem ?? $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $trashDir = $this->getTrashDir($profile);

        if ($volume->isLocalFilesystem() && !$filesystem->directoryExists($trashDir)) {
            return [];
        }

        $fallbackMap = $volume->isLocalFilesystem() ? [] : $this->readLocalFallbackMap();
        $canBatchS3 = !$volume->isLocalFilesystem()
            && $this->storageFactory !== null
            && $this->storageFactory->canRunS3CommandPool($volume, $filesystem);
        $trashDirs = [];
        $metaPathsToPrefetch = [];
        try {
            foreach ($filesystem->listContents($trashDir, false) as $attr) {
                if (!$attr instanceof DirectoryAttributes) {
                    continue;
                }
                $entryDir = $attr->path();
                $trashId = PathNormalizer::basenameUtf8($entryDir);
                $trashDirs[] = ['entryDir' => $entryDir, 'trashId' => $trashId];

                if ($canBatchS3) {
                    $fallbackKey = $this->buildFallbackKey($volume, $trashId, $profile->basePath);
                    $legacyKey = $volume->name . '::' . $trashId;
                    if (!isset($fallbackMap[$fallbackKey]) && !isset($fallbackMap[$legacyKey])) {
                        $metaPathsToPrefetch[] = $entryDir . '/.meta.json';
                    }
                }
            }
        } catch (FilesystemException) {
            return [];
        }

        $prefetchedMeta = ($canBatchS3 && count($metaPathsToPrefetch) >= 2 && $this->storageFactory !== null)
            ? $this->storageFactory->batchReadS3Objects($volume, $metaPathsToPrefetch, $filesystem, 65536, 6)
            : [];

        $allowOrphan = !($enforceVoter && $profile->isVoterEnabled());
        $entries = [];
        foreach ($trashDirs as $dirInfo) {
            $entryDir = $dirInfo['entryDir'];
            $trashId = $dirInfo['trashId'];
            $metaPath = $entryDir . '/.meta.json';
            $entry = $this->resolveEntry(
                $filesystem,
                $volume,
                $entryDir,
                $trashId,
                $fallbackMap,
                $profile->basePath,
                $prefetchedMeta[$metaPath] ?? null,
                false,
                $allowOrphan,
            );
            if ($entry === null) {
                continue;
            }
            if ($enforceVoter && !$this->canViewTrashEntry($profile, $volume->name, $entry->originalPath)) {
                continue;
            }
            $entries[] = $entry;
        }

        usort($entries, static fn (TrashEntry $a, TrashEntry $b): int => $b->deletedAt <=> $a->deletedAt);

        return $entries;
    }

    public function findEntry(ProfileConfig $profile, string $trashId, ?string $volumeName = null, bool $allowOrphanRecovery = true): ?TrashEntry
    {
        if (!$this->isEnabled($profile)) {
            return null;
        }

        $safeId = $this->validateTrashId($trashId);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $entryDir = $this->getTrashDir($profile) . '/' . $safeId;
        if ($volume->isLocalFilesystem() && !$filesystem->directoryExists($entryDir)) {
            return null;
        }

        return $this->resolveEntry($filesystem, $volume, $entryDir, $safeId, null, $profile->basePath, null, !$volume->isLocalFilesystem(), $allowOrphanRecovery);
    }

    public function restore(
        ProfileConfig $profile,
        string $trashId,
        ?string $volumeName = null,
        bool $enforceVoter = false,
        ?TrashEntry $prefetchedEntry = null,
    ): TrashEntry {
        if (!$this->isEnabled($profile)) {
            throw new AccessDeniedException('Trash is disabled for this profile.', 'errors.access_denied');
        }

        $safeId = $this->validateTrashId($trashId);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $entryDir = $this->getTrashDir($profile) . '/' . $safeId;

        $restoredData = $this->withTrashLock($profile, $volume, function () use ($profile, $volume, $filesystem, $entryDir, $safeId, $enforceVoter, $prefetchedEntry): array {
            $allowOrphan = !($enforceVoter && $profile->isVoterEnabled());
            $entry = ($prefetchedEntry !== null && $prefetchedEntry->id === $safeId)
                ? $prefetchedEntry
                : $this->resolveEntry($filesystem, $volume, $entryDir, $safeId, null, $profile->basePath, null, false, $allowOrphan);

            if ($entry === null || (!$allowOrphan && $entry->isOrphan)) {
                throw new FileManagerException(sprintf('Trash entry "%s" was not found.', $safeId), 'errors.trash_entry_not_found', ['%id%' => $safeId]);
            }

            $normalizedOrig = $this->pathNormalizer->normalize($entry->originalPath);
            $this->fileSecurityGuard->assertAccessiblePath($normalizedOrig, $profile);
            if ($enforceVoter) {
                $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $normalizedOrig, $volume->name);
                $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_RESTORE, $normalizedOrig, $volume->name);
            }
            if (!$entry->isFolder) {
                $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($normalizedOrig));
            } else {
                $this->assertSafeRestoredFolderName(PathNormalizer::basenameUtf8($normalizedOrig));
            }

            $safePayloadName = $this->pathNormalizer->normalize(PathNormalizer::basenameUtf8($entry->name));
            if ($safePayloadName === '' || str_contains($safePayloadName, '/')) {
                throw new FileManagerException('Trash payload name is invalid.', 'errors.invalid_trash_id');
            }
            $payloadPath = $entryDir . '/' . $safePayloadName;
            $payloadExists = $entry->isFolder
                ? $filesystem->directoryExists($payloadPath)
                : $filesystem->fileExists($payloadPath);
            if (!$payloadExists) {
                throw new FileManagerException(sprintf('Trash entry "%s" was not found.', $safeId), 'errors.trash_entry_not_found', ['%id%' => $safeId]);
            }

            $restoreParentDir = PathNormalizer::dirnameUtf8($normalizedOrig);
            $executeRestoreMove = function () use (
                $filesystem,
                $volume,
                $profile,
                $normalizedOrig,
                $entry,
                $payloadPath,
                $entryDir,
                $enforceVoter,
            ): array {
                $cloudReservation = null;
                if (!$volume->isLocalFilesystem()) {
                    $cloudReservation = $this->reserveCloudRestoreTarget($filesystem, $normalizedOrig, $profile, $entry->isFolder, $volume);
                    $targetPath = $cloudReservation[0];
                } else {
                    $targetPath = $this->resolveUniqueRestorePath($filesystem, $normalizedOrig, $profile, $entry->isFolder, true, $volume);
                }

                try {
                    if ($targetPath !== $normalizedOrig) {
                        $this->fileSecurityGuard->assertAccessiblePath($targetPath, $profile);
                        if ($enforceVoter) {
                            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $targetPath, $volume->name);
                            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_RESTORE, $targetPath, $volume->name);
                        }
                    }
                    $preScannedRestoreEntries = null;
                    if ($entry->isFolder) {
                        $preScannedRestoreEntries = $this->validateRestoredFolderContents($filesystem, $payloadPath, $targetPath, $profile, $volume->name, $enforceVoter);
                    }
                    $parentDir = PathNormalizer::dirnameUtf8($targetPath);
                    if ($parentDir !== '') {
                        $this->assertRestoreAncestorNoFileCollision($profile, $filesystem, $volume, $parentDir);
                        $parentExists = $filesystem->directoryExists($parentDir);
                        if ($enforceVoter && !$parentExists) {
                            $this->assertRestoreMissingParentCreationAllowed($filesystem, $profile, $parentDir, $volume->name);
                        }
                        if ($volume->isLocalFilesystem() && !$parentExists) {
                            $filesystem->createDirectory($parentDir);
                        }
                    }

                    $this->moveItem($filesystem, $volume, $payloadPath, $targetPath, $entry->isFolder, $preScannedRestoreEntries);
                    if (!$entry->isFolder && !$volume->isLocalFilesystem() && $this->storageFactory !== null && $this->storageFactory->canRunS3CommandPool($volume, $filesystem)) {
                        try {
                            $filesystem->delete($entryDir . '/.meta.json');
                        } catch (Throwable) {
                            // Best-effort cleanup of single remaining S3 sidecar (avoids ListObjectsV2 on virtual prefix).
                        }
                    } else {
                        $filesystem->deleteDirectory($entryDir);
                    }

                    return [$targetPath, $preScannedRestoreEntries];
                } finally {
                    if ($cloudReservation !== null) {
                        if ($cloudReservation[2] !== null) {
                            CloudPathReservationStore::releaseDirectoryLease($cloudReservation[1], $cloudReservation[0], $cloudReservation[2]);
                        } else {
                            CloudPathReservationStore::release($cloudReservation[1], $cloudReservation[0]);
                        }
                    }
                }
            };

            [$targetPath, $preScannedRestoreEntries] = $this->quotaChecker !== null
                ? $this->quotaChecker->withQuotaLock($profile, $volume->name, $executeRestoreMove, true, $restoreParentDir, $volume)
                : $executeRestoreMove();
            $this->deleteLocalFallbackEntry($volume, $safeId, $profile->basePath);
            $this->recordBatchTrashRemoval($profile, $volume, $safeId);

            $childPaths = [];
            if ($preScannedRestoreEntries !== null) {
                foreach ($preScannedRestoreEntries as $plannedEntry) {
                    if ($plannedEntry['attr']->isFile()) {
                        $childPaths[] = $plannedEntry['dst'];
                    }
                }
            }

            return ['entry' => $entry, 'targetPath' => $targetPath, 'childPaths' => $childPaths];
        });

        /** @var TrashEntry $entry */
        $entry = $restoredData['entry'];
        /** @var string $targetPath */
        $targetPath = $restoredData['targetPath'];
        /** @var list<string> $restoredChildPaths */
        $restoredChildPaths = $restoredData['childPaths'];

        $trashMetaCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '__trash_meta__/' . $safeId, $profile->basePath);
        $canonicalPath = $this->pathNormalizer->buildCanonicalKey($volume, $targetPath, $profile->basePath);
        $this->eventDispatcher->dispatch(new TrashRestoredEvent($profile, $volume, $targetPath, $canonicalPath, $trashMetaCanonical, $entry->isFolder, $restoredChildPaths, $entry->isFolder));

        return new TrashEntry(
            id: $entry->id,
            name: PathNormalizer::basenameUtf8($targetPath),
            originalPath: $targetPath,
            volume: $entry->volume,
            isFolder: $entry->isFolder,
            size: $entry->size,
            deletedAt: $entry->deletedAt,
            deletedBy: $entry->deletedBy,
        );
    }

    public function deletePermanently(
        ProfileConfig $profile,
        string $trashId,
        ?string $volumeName = null,
        bool $enforceVoter = false,
        ?TrashEntry $prefetchedEntry = null,
    ): void {
        if (!$this->isEnabled($profile)) {
            throw new AccessDeniedException('Trash is disabled for this profile.', 'errors.access_denied');
        }

        $safeId = $this->validateTrashId($trashId);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $knownHasLegacyMeta = $prefetchedEntry !== null
            ? $this->preloadLegacyMetaPresence($profile, $volume, [$prefetchedEntry])
            : null;

        $event = $this->withTrashLock(
            $profile,
            $volume,
            fn (): ?TrashPurgedEvent => $this->deletePermanentlyLocked(
                $profile,
                $volume,
                $filesystem,
                $safeId,
                $enforceVoter,
                $prefetchedEntry,
                false,
                false,
                $knownHasLegacyMeta,
            ),
        );

        if ($event !== null) {
            $this->eventDispatcher->dispatch($event);
        }
    }

    /**
     * @param array<string, bool>|null $knownHasLegacyMeta Optional pre-probed map of origCanonical => hasMetadata
     * @param array<string, true>      $protectedOrigPaths Paths currently being trashed in the same operation
     */
    private function deletePermanentlyLocked(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $safeId,
        bool $enforceVoter,
        ?TrashEntry $prefetchedEntry = null,
        bool $deferFallbackDelete = false,
        bool $skipDirectoryDelete = false,
        ?array $knownHasLegacyMeta = null,
        array $protectedOrigPaths = [],
    ): ?TrashPurgedEvent {
        $entryDir = $this->getTrashDir($profile) . '/' . $safeId;

        if (!$skipDirectoryDelete && !$filesystem->directoryExists($entryDir)) {
            return null;
        }

        $allowOrphan = !($enforceVoter && $profile->isVoterEnabled());
        $entry = $prefetchedEntry ?? $this->resolveEntry($filesystem, $volume, $entryDir, $safeId, null, $profile->basePath, null, false, $allowOrphan);
        $legacyOrigCanonical = $this->authorizeAndResolveLegacyOrigCanonical($profile, $volume, $filesystem, $entryDir, $entry, $enforceVoter, $knownHasLegacyMeta, $protectedOrigPaths);

        if (!$skipDirectoryDelete) {
            $filesystem->deleteDirectory($entryDir);
        }
        if (!$deferFallbackDelete) {
            $this->deleteLocalFallbackEntry($volume, $safeId, $profile->basePath);
        }
        $this->recordBatchTrashRemoval($profile, $volume, $safeId);

        $trashMetaCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '__trash_meta__/' . $safeId, $profile->basePath);
        $canonicalPath = $this->pathNormalizer->buildCanonicalKey($volume, $entryDir, $profile->basePath);

        return new TrashPurgedEvent($profile, $volume, $entryDir, $canonicalPath, 1, $legacyOrigCanonical, $trashMetaCanonical);
    }

    /**
     * @param array<string, bool>|null $knownHasLegacyMeta
     * @param array<string, true>      $protectedOrigPaths
     */
    private function authorizeAndResolveLegacyOrigCanonical(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $entryDir,
        ?TrashEntry $entry,
        bool $enforceVoter,
        ?array $knownHasLegacyMeta = null,
        array $protectedOrigPaths = [],
    ): ?string {
        if ($enforceVoter && $profile->isVoterEnabled() && ($entry === null || $entry->isOrphan)) {
            throw new AccessDeniedException('Orphan trash entry requires administrative purge.', 'errors.access_denied');
        }
        if ($entry !== null && $entry->originalPath !== '') {
            if ($enforceVoter) {
                $cleanOrig = $this->pathNormalizer->normalize($entry->originalPath);
                $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanOrig, $volume->name);
                $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_PURGE, $cleanOrig, $volume->name);
                if ($entry->isFolder) {
                    $safePayloadName = $this->pathNormalizer->normalize(PathNormalizer::basenameUtf8($entry->name));
                    if ($safePayloadName === '' || str_contains($safePayloadName, '/')) {
                        throw new FileManagerException('Trash entry metadata is invalid.', 'errors.invalid_trash_id');
                    }
                    $this->validateTrashedFolderContentsForPurge($filesystem, $entryDir . '/' . $safePayloadName, $cleanOrig, $profile, $volume->name);
                }

                return $this->resolveLegacyOrigCanonicalIfNeeded($profile, $volume, $filesystem, $cleanOrig, $knownHasLegacyMeta, $protectedOrigPaths);
            }

            try {
                $cleanOrig = $this->pathNormalizer->normalize($entry->originalPath);

                return $this->resolveLegacyOrigCanonicalIfNeeded($profile, $volume, $filesystem, $cleanOrig, $knownHasLegacyMeta, $protectedOrigPaths);
            } catch (Throwable) {
                return null;
            }
        }

        if ($enforceVoter) {
            $this->authorizer->assertGranted($profile, FileManagerPermissions::VIEW, '', $volume->name);
            $this->authorizer->assertGranted($profile, FileManagerPermissions::TRASH_PURGE, '', $volume->name);
        }

        return null;
    }

    /**
     * @param array<string, bool>|null $knownHasLegacyMeta
     * @param array<string, true>      $protectedOrigPaths
     */
    private function resolveLegacyOrigCanonicalIfNeeded(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanOrig,
        ?array $knownHasLegacyMeta,
        array $protectedOrigPaths = [],
    ): ?string {
        if ($cleanOrig === '' || isset($protectedOrigPaths[$cleanOrig])) {
            return null;
        }
        foreach ($protectedOrigPaths as $protectedPath => $_) {
            $protectedPathStr = (string) $protectedPath;
            if (str_starts_with($cleanOrig, $protectedPathStr . '/') || str_starts_with($protectedPathStr, $cleanOrig . '/')) {
                return null;
            }
        }

        $origCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanOrig, $profile->basePath);
        if ($knownHasLegacyMeta !== null && ($knownHasLegacyMeta[$origCanonical] ?? false) === false) {
            return null;
        }

        if (!$this->pathExistsFast($volume, $filesystem, $cleanOrig)) {
            return $origCanonical;
        }

        return null;
    }

    /**
     * Pre-checks which trashed candidates actually have legacy metadata at their original path
     * so `purgeExpired()` skips 2×N redundant S3 existence calls when no legacy metadata exists.
     *
     * @param list<TrashEntry> $candidates
     *
     * @return array<string, bool>|null
     */
    private function preloadLegacyMetaPresence(ProfileConfig $profile, VolumeConfig $volume, array $candidates): ?array
    {
        if ($this->metadataStorage === null || $volume->isLocalFilesystem()) {
            return null;
        }

        $canonicals = [];
        foreach ($candidates as $entry) {
            if ($entry->originalPath === '' || $entry->isFolder) {
                // Keep folders conservatively flagged true so descendant metadata is never missed.
                if ($entry->originalPath !== '') {
                    try {
                        $clean = $this->pathNormalizer->normalize($entry->originalPath);
                        if ($clean !== '') {
                            $canonicals[$this->pathNormalizer->buildCanonicalKey($volume, $clean, $profile->basePath)] = true;
                        }
                    } catch (Throwable) {
                    }
                }
                continue;
            }
            try {
                $clean = $this->pathNormalizer->normalize($entry->originalPath);
                if ($clean !== '') {
                    $canonicals[$this->pathNormalizer->buildCanonicalKey($volume, $clean, $profile->basePath)] = false;
                }
            } catch (Throwable) {
            }
        }

        $fileCanonicals = array_keys(array_filter($canonicals, static fn (bool $v): bool => !$v));
        if ($fileCanonicals !== []) {
            try {
                if (method_exists($this->metadataStorage, 'preload')) {
                    $this->metadataStorage->preload($fileCanonicals);
                }
                foreach ($fileCanonicals as $key) {
                    if (!$this->metadataStorage->get($key)->isEmpty()) {
                        $canonicals[$key] = true;
                    }
                }
            } catch (Throwable) {
                return null;
            }
        }

        return $canonicals;
    }

    private function pathExistsFast(VolumeConfig $volume, FilesystemOperator $filesystem, string $cleanPath): bool
    {
        if (!$volume->isLocalFilesystem() && $volume->driver === 'AwsS3' && $this->storageFactory !== null) {
            try {
                $head = $this->storageFactory->headS3Object($volume, $cleanPath, $filesystem);
            } catch (Throwable) {
                $head = null;
            }
            if ($head !== null) {
                return $head['exists'] || $filesystem->directoryExists($cleanPath);
            }
        }

        return $filesystem->fileExists($cleanPath) || $filesystem->directoryExists($cleanPath);
    }

    private function validateTrashId(string $trashId): string
    {
        $trimmed = trim($trashId);
        if (preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $trimmed) !== 1) {
            throw new FileManagerException('Invalid trash entry identifier.', 'errors.invalid_trash_id');
        }

        return $trimmed;
    }

    public function purgeExpired(
        ProfileConfig $profile,
        ?string $volumeName = null,
        ?int $overrideDays = null,
        bool $enforceVoter = false,
        bool $requireAnyCandidate = false,
    ): int {
        if (!$this->isEnabled($profile)) {
            return 0;
        }

        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $days = min(max(0, $overrideDays ?? (int) ($profile->trash['retention_days'] ?? 30)), intdiv(PHP_INT_MAX, 86400));
        $purgeAll = $days <= 0;
        $cutoff = time() - ($days * 86400);

        /** @var list<TrashPurgedEvent> $pendingEvents */
        $pendingEvents = [];
        $purgePrimaryException = null;
        try {
            $purged = $this->withTrashLock($profile, $volume, function () use ($profile, $volume, $filesystem, $purgeAll, $cutoff, $enforceVoter, $requireAnyCandidate, &$pendingEvents): int {
                $candidates = [];
                foreach ($this->listTrash($profile, $volume->name, $enforceVoter, $volume, $filesystem) as $entry) {
                    if ($purgeAll || $entry->deletedAt <= $cutoff) {
                        if ($enforceVoter) {
                            try {
                                $normalizedOrig = $this->pathNormalizer->normalize($entry->originalPath);
                            } catch (Throwable) {
                                continue;
                            }
                            if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_PURGE, $normalizedOrig, $volume->name)) {
                                continue;
                            }
                        }
                        $candidates[] = $entry;
                    }
                }

                if ($candidates === []) {
                    if ($requireAnyCandidate) {
                        throw new AccessDeniedException('Access denied.', 'errors.access_denied');
                    }

                    return 0;
                }

                $knownHasLegacyMeta = $this->preloadLegacyMetaPresence($profile, $volume, $candidates);
                $batchDeletedIds = $this->batchDeleteS3SingleFileTrashEntries($profile, $volume, $filesystem, $candidates, $enforceVoter);
                $orderedCandidates = $this->orderBatchDeletedFirst($candidates, $batchDeletedIds);
                $count = 0;
                $deniedCount = 0;
                $purgedIds = [];
                $firstUnexpectedError = null;
                try {
                    foreach ($orderedCandidates as $entry) {
                        try {
                            $safeId = $this->validateTrashId($entry->id);
                            $skipDirDelete = isset($batchDeletedIds[$safeId]);
                            $event = $this->deletePermanentlyLocked($profile, $volume, $filesystem, $safeId, $enforceVoter, $entry, true, $skipDirDelete, $knownHasLegacyMeta);
                            if ($event !== null) {
                                $pendingEvents[] = $event;
                                $purgedIds[] = $safeId;
                                ++$count;
                            }
                        } catch (AccessDeniedException) {
                            if (!$enforceVoter) {
                                $firstUnexpectedError ??= new AccessDeniedException('Access denied.', 'errors.access_denied');
                                continue;
                            }
                            ++$deniedCount;
                        } catch (Throwable $entryErr) {
                            $firstUnexpectedError ??= $entryErr;
                        }
                    }
                } finally {
                    if ($purgedIds !== []) {
                        $this->deleteLocalFallbackEntriesBatch($volume, $purgedIds, $profile->basePath);
                    }
                }

                if ($firstUnexpectedError !== null) {
                    throw $firstUnexpectedError;
                }

                if ($requireAnyCandidate && $count === 0 && $deniedCount > 0) {
                    throw new AccessDeniedException('Access denied.', 'errors.access_denied');
                }

                return $count;
            });
        } catch (Throwable $e) {
            $purgePrimaryException = $e;

            throw $e;
        } finally {
            foreach ($pendingEvents as $event) {
                try {
                    $this->eventDispatcher->dispatch($event);
                } catch (Throwable $dispatchErr) {
                    if ($purgePrimaryException === null) {
                        throw $dispatchErr;
                    }
                }
            }
        }

        return $purged;
    }

    /**
     * Batch-deletes single-file S3 trash entries in a single `DeleteObjects` API call instead of
     * issuing N sequential `ListObjectsV2` + `DeleteObjects` calls via `deleteDirectory()`.
     *
     * @param list<TrashEntry> $candidates
     *
     * @return array<string, true> map of trashId => true whose objects were confirmed deleted in batch
     */
    private function batchDeleteS3SingleFileTrashEntries(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        array $candidates,
        bool $enforceVoter,
    ): array {
        if (
            $volume->isLocalFilesystem()
            || $this->storageFactory === null
            || count($candidates) < 2
            || !$this->storageFactory->canRunS3CommandPool($volume, $filesystem)
        ) {
            return [];
        }

        $trashDir = $this->getTrashDir($profile);
        $keysToDelete = [];
        $payloadById = [];
        foreach ($candidates as $entry) {
            if ($entry->isFolder) {
                continue;
            }
            try {
                $safeId = $this->validateTrashId($entry->id);
                if ($enforceVoter && $entry->originalPath !== '') {
                    $cleanOrig = $this->pathNormalizer->normalize($entry->originalPath);
                    if (
                        !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanOrig, $volume->name)
                        || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_PURGE, $cleanOrig, $volume->name)
                    ) {
                        continue;
                    }
                }
                $safePayloadName = $this->pathNormalizer->normalize(PathNormalizer::basenameUtf8($entry->name));
                if ($safePayloadName === '' || str_contains($safePayloadName, '/')) {
                    continue;
                }
            } catch (Throwable) {
                continue;
            }

            $entryDir = $trashDir . '/' . $safeId;
            $payloadPath = $entryDir . '/' . $safePayloadName;
            $metaPath = $entryDir . '/.meta.json';
            $payloadById[$safeId] = ['payload' => $payloadPath, 'meta' => $metaPath];
            $keysToDelete[] = $payloadPath;
            $keysToDelete[] = $metaPath;
        }

        if (count($payloadById) < 2) {
            return [];
        }

        $deletedMap = $this->storageFactory->batchDeleteS3Objects($volume, $keysToDelete, $filesystem);
        $confirmedIds = [];
        foreach ($payloadById as $safeId => $paths) {
            if (isset($deletedMap[$paths['payload']], $deletedMap[$paths['meta']])) {
                $confirmedIds[$safeId] = true;
            }
        }

        return $confirmedIds;
    }

    private function canViewTrashEntry(ProfileConfig $profile, string $volumeName, string $originalPath): bool
    {
        try {
            $cleanOrig = $this->pathNormalizer->normalize($originalPath);
        } catch (Throwable) {
            return false;
        }

        if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanOrig, $volumeName)) {
            return false;
        }

        return $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $cleanOrig, $volumeName)
            || $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_RESTORE, $cleanOrig, $volumeName)
            || $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_PURGE, $cleanOrig, $volumeName);
    }

    private function getTrashDir(ProfileConfig $profile): string
    {
        $dir = is_string($profile->trash['directory'] ?? null) ? $profile->trash['directory'] : '.trash';
        $normalized = $this->pathNormalizer->normalize($dir);

        return $normalized !== '' ? $normalized : '.trash';
    }

    private function calculateFolderSize(FilesystemOperator $filesystem, string $folderPath): int
    {
        $bytes = 0;
        $count = 0;
        foreach ($filesystem->listContents($folderPath, true) as $attr) {
            if (++$count > self::MAX_TRASH_MOVE_ITEMS) {
                throw new FileManagerException(sprintf('Folder exceeds maximum move item limit (%d).', self::MAX_TRASH_MOVE_ITEMS), 'errors.copy_limit_exceeded', ['%max%' => self::MAX_TRASH_MOVE_ITEMS]);
            }
            if ($attr instanceof FileAttributes) {
                $fileSize = max(0, (int) ($attr->fileSize() ?? 0));
                $bytes = $bytes > PHP_INT_MAX - $fileSize ? PHP_INT_MAX : $bytes + $fileSize;
            }
        }

        return $bytes;
    }

    /**
     * Validates `trash.max_size` BEFORE touching storage, and returns the exact list of oldest TrashEntry objects
     * to evict ONLY AFTER `moveItem()` succeeds (preventing permanent data loss if the move fails, avoiding
     * 4–5 redundant S3 calls per evicted item, and requiring `TRASH_PURGE` authorization before evicting).
     *
     * @param array<int|string, TrashEntry>|null $preScannedEntries Oldest-first map keyed by trash ID, or newest-first list
     * @param array<string, true>                $excludedTrashIds
     *
     * @return list<TrashEntry>
     */
    private function planFifoTrashEvictions(
        ProfileConfig $profile,
        string $volumeName,
        int $incomingBytes,
        ?array $preScannedEntries = null,
        array $excludedTrashIds = [],
        ?VolumeConfig $resolvedVolume = null,
        ?FilesystemOperator $resolvedFilesystem = null,
    ): array {
        $rawMaxSize = $this->resolveRawTrashMaxSize($profile);
        $maxBytes = ByteSizeParser::parse($rawMaxSize !== '' ? $rawMaxSize : null);
        if ($maxBytes <= 0) {
            return [];
        }

        // An item larger than the whole quota can never fit: refuse before purging any unrelated entries.
        if ($incomingBytes > $maxBytes) {
            throw new FileManagerException(sprintf('Item exceeds the trash size limit (%s). Use permanent delete instead.', $rawMaxSize), 'errors.trash_item_too_large', ['%max%' => $rawMaxSize]);
        }

        $snapshotDate = new DateTimeImmutable();
        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        if ($preScannedEntries === null) {
            $oldestFirst = $this->listTrashForPlanning($profile, $volume, $resolvedFilesystem);
        } elseif (array_is_list($preScannedEntries)) {
            $oldestFirst = [];
            foreach (array_reverse($preScannedEntries) as $item) {
                $oldestFirst[$item->id] = $item;
            }
        } else {
            $oldestFirst = $preScannedEntries;
        }
        if ($excludedTrashIds !== []) {
            $oldestFirst = array_diff_key($oldestFirst, $excludedTrashIds);
        }
        $currentBytes = 0;
        foreach ($oldestFirst as $item) {
            $itemSize = max(0, $item->size);
            $currentBytes = ($itemSize > PHP_INT_MAX - $currentBytes) ? PHP_INT_MAX : ($currentBytes + $itemSize);
        }

        if ($incomingBytes <= $maxBytes && $currentBytes <= $maxBytes - $incomingBytes) {
            return [];
        }

        $evictEntries = [];
        $filesystem = $resolvedFilesystem ?? $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $trashDir = $this->getTrashDir($profile);
        foreach ($oldestFirst as $old) {
            if ($incomingBytes <= $maxBytes && $currentBytes <= $maxBytes - $incomingBytes) {
                break;
            }
            if (!$this->canEvictTrashEntry($filesystem, $trashDir, $profile, $volume->name, $old)) {
                continue;
            }
            $evictEntries[] = $old;
            $currentBytes = max(0, $currentBytes - max(0, $old->size));
        }

        if ($incomingBytes > $maxBytes || $currentBytes > $maxBytes - $incomingBytes) {
            throw new AccessDeniedException('Trash capacity is full and you do not have permission to purge older trash items.', 'errors.trash_item_too_large', ['%max%' => $rawMaxSize]);
        }

        return $evictEntries;
    }

    /**
     * Batch-evicts planned FIFO trash entries using prefetched TrashEntry objects, preloaded metadata
     * presence, single-call S3 `DeleteObjects`, and one batched local fallback metadata cleanup.
     *
     * @param list<TrashEntry>       $evictEntries
     * @param array<string, true>    $protectedOrigPaths
     * @param list<TrashPurgedEvent> $events
     */
    private function evictPlannedTrashEntriesLocked(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        array $evictEntries,
        array $protectedOrigPaths,
        array &$events,
    ): void {
        if ($evictEntries === []) {
            return;
        }

        $knownHasLegacyMeta = $this->preloadLegacyMetaPresence($profile, $volume, $evictEntries);
        $batchDeletedIds = $this->batchDeleteS3SingleFileTrashEntries($profile, $volume, $filesystem, $evictEntries, false);
        $batchProtected = $this->bulkBatchDepth > 0
            ? ($this->bulkBatchProtectedOrigPaths[$this->buildBatchTrashCacheKey($profile, $volume)] ?? [])
            : [];
        $effectiveProtected = $protectedOrigPaths + $batchProtected;
        $orderedEntries = $this->orderBatchDeletedFirst($evictEntries, $batchDeletedIds);
        $evictedIds = [];
        $firstError = null;
        try {
            foreach ($orderedEntries as $entry) {
                try {
                    $safeId = $this->validateTrashId($entry->id);
                    $evictedEvent = $this->deletePermanentlyLocked(
                        $profile,
                        $volume,
                        $filesystem,
                        $safeId,
                        false,
                        $entry,
                        true,
                        isset($batchDeletedIds[$safeId]),
                        $knownHasLegacyMeta,
                        $effectiveProtected,
                    );
                    if ($evictedEvent !== null) {
                        $events[] = $evictedEvent;
                        $evictedIds[] = $safeId;
                    }
                } catch (Throwable $entryErr) {
                    $firstError ??= $entryErr;
                }
            }
        } finally {
            if ($evictedIds !== []) {
                $this->deleteLocalFallbackEntriesBatch($volume, $evictedIds, $profile->basePath);
            }
        }
        if ($firstError !== null) {
            throw $firstError;
        }
    }

    /**
     * Places entries already deleted in the S3 batch call ahead of remaining items so an error
     * on another entry never skips event dispatch, cache invalidation, or fallback cleanup.
     *
     * @param list<TrashEntry>    $entries
     * @param array<string, true> $batchDeletedIds
     *
     * @return list<TrashEntry>
     */
    private function orderBatchDeletedFirst(array $entries, array $batchDeletedIds): array
    {
        if ($batchDeletedIds === []) {
            return $entries;
        }

        $deletedFirst = [];
        $remaining = [];
        foreach ($entries as $entry) {
            $safeKey = $entry->id;
            try {
                $safeKey = $this->validateTrashId($entry->id);
            } catch (Throwable) {
            }
            if (isset($batchDeletedIds[$safeKey])) {
                $deletedFirst[] = $entry;
            } else {
                $remaining[] = $entry;
            }
        }

        return array_merge($deletedFirst, $remaining);
    }

    private function resetAfterFailedEviction(ProfileConfig $profile, VolumeConfig $volume): void
    {
        unset($this->bulkBatchTrashCache[$this->buildBatchTrashCacheKey($profile, $volume)]);
        try {
            $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name, $volume);
        } catch (Throwable) {
        }
    }

    /**
     * Returns an oldest-first map keyed by trash entry ID for O(1) bulk batch additions/removals
     * and zero-copy FIFO eviction planning.
     *
     * @return array<string, TrashEntry>
     */
    private function listTrashForPlanning(ProfileConfig $profile, VolumeConfig $volume, ?FilesystemOperator $resolvedFilesystem = null): array
    {
        if ($this->bulkBatchDepth <= 0) {
            $oldestFirst = [];
            foreach (array_reverse($this->listTrash($profile, $volume->name, false, $volume, $resolvedFilesystem)) as $entry) {
                $oldestFirst[$entry->id] = $entry;
            }

            return $oldestFirst;
        }

        $batchKey = $this->buildBatchTrashCacheKey($profile, $volume);
        if (!isset($this->bulkBatchTrashCache[$batchKey])) {
            $oldestFirst = [];
            foreach (array_reverse($this->listTrash($profile, $volume->name, false, $volume, $resolvedFilesystem)) as $entry) {
                $oldestFirst[$entry->id] = $entry;
            }
            $this->bulkBatchTrashCache[$batchKey] = $oldestFirst;
        }

        return $this->bulkBatchTrashCache[$batchKey];
    }

    private function recordBatchTrashAddition(ProfileConfig $profile, VolumeConfig $volume, TrashEntry $entry): void
    {
        if ($this->bulkBatchDepth <= 0) {
            return;
        }
        $batchKey = $this->buildBatchTrashCacheKey($profile, $volume);
        $this->bulkBatchProtectedOrigPaths[$batchKey][$entry->originalPath] = true;
        if (!isset($this->bulkBatchTrashCache[$batchKey])) {
            return;
        }
        unset($this->bulkBatchTrashCache[$batchKey][$entry->id]);
        $this->bulkBatchTrashCache[$batchKey][$entry->id] = $entry;
    }

    private function recordBatchTrashRemoval(ProfileConfig $profile, VolumeConfig $volume, string $trashId): void
    {
        if ($this->bulkBatchDepth <= 0) {
            return;
        }
        $batchKey = $this->buildBatchTrashCacheKey($profile, $volume);
        if (!isset($this->bulkBatchTrashCache[$batchKey])) {
            return;
        }
        unset($this->bulkBatchTrashCache[$batchKey][$trashId]);
    }

    private function buildBatchTrashCacheKey(ProfileConfig $profile, VolumeConfig $volume): string
    {
        return $this->resolveTrashLockScope($profile, $volume);
    }

    /**
     * Re-entrant per-volume exclusive lock serializing trash moves and restores so concurrent
     * restores sharing the same originalPath cannot overwrite each other and FIFO evictions stay atomic.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withTrashLock(ProfileConfig $profile, VolumeConfig $volume, callable $callback): mixed
    {
        $lockScope = $this->resolveTrashLockScope($profile, $volume);
        $lockHash = hash('sha256', $lockScope);
        // Key both the physical 256-stripe OS lock file and in-process re-entrancy map by the same stripe
        // so nested calls across two volumes sharing a 2-hex stripe never self-deadlock on flock(LOCK_EX).
        $lockKey = 'trash_' . substr($lockHash, 0, 2);

        if ((self::$heldTrashLocks[$lockKey] ?? 0) > 0) {
            ++self::$heldTrashLocks[$lockKey];
            try {
                return $callback();
            } finally {
                --self::$heldTrashLocks[$lockKey];
            }
        }

        $lockDir = PrivateTempDirectory::resolve('liveux_fm_locks');
        if ($lockDir === null) {
            throw new FileManagerException('Unable to create trash lock directory.', 'errors.action_failed');
        }

        $lockPath = $lockDir . DIRECTORY_SEPARATOR . $lockKey . '.lock';
        if (is_link($lockPath)) {
            throw new FileManagerException('Unable to acquire trash lock.', 'errors.action_failed');
        }
        $lockFp = @fopen($lockPath, 'c');
        if ($lockFp === false || !@flock($lockFp, LOCK_EX)) {
            if (is_resource($lockFp)) {
                fclose($lockFp);
            }

            throw new FileManagerException('Unable to acquire trash lock.', 'errors.action_failed');
        }

        self::$heldTrashLocks[$lockKey] = 1;
        // Discard any unlocked pre-lock planning snapshot so FIFO eviction reads authoritative locked state.
        unset($this->bulkBatchTrashCache[$lockScope]);
        $primary = null;
        try {
            return $callback();
        } catch (Throwable $e) {
            $primary = $e;

            throw $e;
        } finally {
            unset(self::$heldTrashLocks[$lockKey]);
            @flock($lockFp, LOCK_UN);
            fclose($lockFp);
            $deferred = $this->deferredPurgedEventsByLock[$lockKey] ?? [];
            unset($this->deferredPurgedEventsByLock[$lockKey]);
            $this->dispatchDeferredPurgedEventsPreservingPrimary($deferred, $primary);
        }
    }

    /**
     * @param list<TrashPurgedEvent> $deferred
     */
    private function dispatchDeferredPurgedEventsPreservingPrimary(array $deferred, ?Throwable $primary): void
    {
        $firstDispatchError = null;
        foreach ($deferred as $event) {
            try {
                $this->eventDispatcher->dispatch($event);
            } catch (Throwable $dispatchError) {
                $firstDispatchError ??= $dispatchError;
            }
        }
        if ($primary === null && $firstDispatchError !== null) {
            throw $firstDispatchError;
        }
    }

    /**
     * @param list<TrashPurgedEvent> $events
     */
    private function dispatchOrDeferPurgedEvents(ProfileConfig $profile, VolumeConfig $volume, array $events): void
    {
        if ($events === []) {
            return;
        }

        $lockKey = 'trash_' . substr(hash('sha256', $this->resolveTrashLockScope($profile, $volume)), 0, 2);
        if ((self::$heldTrashLocks[$lockKey] ?? 0) > 0) {
            foreach ($events as $event) {
                $this->deferredPurgedEventsByLock[$lockKey][] = $event;
            }

            return;
        }

        foreach ($events as $event) {
            $this->eventDispatcher->dispatch($event);
        }
    }

    private function resolveTrashLockScope(ProfileConfig $profile, VolumeConfig $volume): string
    {
        $trashDir = PathNormalizer::foldCaseInsensitivePath($this->getTrashDir($profile));
        if ($volume->isLocalFilesystem() && $volume->path !== null) {
            $real = @realpath($volume->path);
            $resolved = is_string($real) ? $real : $volume->path;
            $normalized = rtrim(str_replace('\\', '/', $resolved), '/');
            if (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') {
                $normalized = PathNormalizer::foldCaseInsensitivePath($normalized);
            }

            return 'local|' . $normalized . '|' . $trashDir;
        }

        if (strtolower($volume->driver) === 'awss3') {
            $endpoint = PathNormalizer::normalizeS3Endpoint((string) ($volume->driverOptions['endpoint'] ?? ''));
            $bucket = trim((string) ($volume->driverOptions['bucket'] ?? ''));
            $prefix = trim(str_replace('\\', '/', (string) ($volume->driverOptions['prefix'] ?? '')), '/');

            return 's3|' . $endpoint . '|' . $bucket . '|' . $prefix . '|' . $trashDir;
        }

        if (strtolower($volume->driver) === 'flysystemservice') {
            $service = trim((string) ($volume->driverOptions['service'] ?? ''));
            if ($service !== '') {
                $prefix = trim(str_replace('\\', '/', (string) ($volume->driverOptions['prefix'] ?? '')), '/');

                return 'flysystemservice|' . $service . '|' . $prefix . '|' . $trashDir;
            }
        }

        return $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath) . '|' . $trashDir;
    }

    private function resolveTrashMaxBytes(ProfileConfig $profile): int
    {
        $rawMaxSize = $this->resolveRawTrashMaxSize($profile);

        return ByteSizeParser::parse($rawMaxSize !== '' ? $rawMaxSize : null);
    }

    private function resolveRawTrashMaxSize(ProfileConfig $profile): string
    {
        $raw = $profile->trash['max_size'] ?? null;
        if (is_string($raw)) {
            return trim($raw);
        }
        if (is_int($raw)) {
            return (string) $raw;
        }
        if (is_float($raw) && is_finite($raw)) {
            return rtrim(rtrim(sprintf('%.6F', $raw), '0'), '.');
        }

        return '';
    }

    /**
     * Dry-run validation for bulk trash moves: checks cumulative/single size against `trash.max_size`
     * and FIFO `TRASH_PURGE` permissions upfront without deleting any entry.
     */
    public function assertBatchCanMoveToTrash(
        ProfileConfig $profile,
        string $volumeName,
        int $totalBytes,
        int $maxSingleItemBytes = 0,
    ): void {
        if (!$this->isEnabled($profile)) {
            return;
        }

        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $effectiveTotal = max(0, $totalBytes, $maxSingleItemBytes);
        $this->planFifoTrashEvictions($profile, $volume->name, $effectiveTotal, null, [], $volume, $filesystem);
    }

    private function canEvictTrashEntry(
        FilesystemOperator $filesystem,
        string $trashDir,
        ProfileConfig $profile,
        string $volumeName,
        TrashEntry $old,
    ): bool {
        if ($profile->isVoterEnabled() && $old->isOrphan) {
            return false;
        }

        try {
            $cleanOrig = $this->pathNormalizer->normalize($old->originalPath);
        } catch (Throwable) {
            return false;
        }

        if (
            !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanOrig, $volumeName)
            || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_PURGE, $cleanOrig, $volumeName)
        ) {
            return false;
        }

        if ($old->isFolder) {
            try {
                $safePayloadName = $this->pathNormalizer->normalize(PathNormalizer::basenameUtf8($old->name));
                if ($safePayloadName === '' || str_contains($safePayloadName, '/')) {
                    return false;
                }
                $payloadPath = $trashDir . '/' . $old->id . '/' . $safePayloadName;
                $this->validateTrashedFolderContentsForPurge($filesystem, $payloadPath, $cleanOrig, $profile, $volumeName);
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }

    private function resolveLocalFallbackFile(): ?string
    {
        $file = $this->localMetaFallbackFile;
        if ($file === null || trim($file) === '') {
            return null;
        }

        $base = basename($file);
        if ($base === 'trash-meta.json' || str_ends_with($base, '.trash-meta.json')) {
            return $file;
        }

        if ($base === 'metadata.json') {
            return \dirname($file) . DIRECTORY_SEPARATOR . 'trash-meta.json';
        }

        $stem = pathinfo($base, PATHINFO_FILENAME);
        $safeStem = $stem !== '' ? $stem : 'metadata';

        return \dirname($file) . DIRECTORY_SEPARATOR . $safeStem . '.trash-meta.json';
    }

    private function persistMetaEntry(
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        string $metaPath,
        TrashEntry $entry,
        string $basePath = '',
    ): void {
        $json = json_encode($entry->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            throw new FileManagerException('Unable to serialize trash metadata.', 'errors.action_failed');
        }

        try {
            $filesystem->write($metaPath, $json);
        } catch (FilesystemException $exception) {
            // MIME-restricted cloud buckets (e.g., Supabase allowing only PDF/images) reject application/json sidecars.
            $fallbackFile = $this->resolveLocalFallbackFile();
            if ($volume->isLocalFilesystem() || $fallbackFile === null) {
                throw $exception;
            }
            $this->saveLocalFallbackEntry($volume, $entry, $basePath);
        }
    }

    /**
     * @param array<string, array<string, mixed>>|null $cachedFallbackMap
     */
    private function resolveEntry(
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        string $entryDir,
        string $trashId,
        ?array $cachedFallbackMap = null,
        string $basePath = '',
        ?string $prefetchedMetaJson = null,
        bool $verifyCloudFallbackDir = false,
        bool $allowOrphanRecovery = true,
    ): ?TrashEntry {
        $fallbackKey = $this->buildFallbackKey($volume, $trashId, $basePath);
        $legacyKey = $volume->name . '::' . $trashId;
        if (
            !$volume->isLocalFilesystem()
            && $cachedFallbackMap !== null
            && (isset($cachedFallbackMap[$fallbackKey]) || isset($cachedFallbackMap[$legacyKey]))
        ) {
            $fallback = $this->readLocalFallbackEntry($volume, $trashId, $cachedFallbackMap, $basePath);
            if ($fallback !== null) {
                return $fallback;
            }
        }

        if ($prefetchedMetaJson !== null) {
            $decoded = json_decode($prefetchedMetaJson, true);
            if (is_array($decoded)) {
                $prefetchedEntry = TrashEntry::fromArray($decoded);
                if ($prefetchedEntry->id === $trashId) {
                    return $prefetchedEntry;
                }
            }
        }

        $entry = $this->readMetaEntry($filesystem, $entryDir . '/.meta.json', $trashId);
        if ($entry !== null) {
            return $entry;
        }

        $fallback = $this->readLocalFallbackEntry($volume, $trashId, $cachedFallbackMap, $basePath);
        if ($fallback !== null) {
            if ($verifyCloudFallbackDir && !$filesystem->directoryExists($entryDir)) {
                return null;
            }

            return $fallback;
        }

        return $allowOrphanRecovery ? $this->recoverOrphanEntry($filesystem, $volume, $entryDir, $trashId) : null;
    }

    private function readMetaEntry(FilesystemOperator $filesystem, string $metaPath, string $expectedTrashId): ?TrashEntry
    {
        try {
            $raw = $filesystem->read($metaPath);
        } catch (FilesystemException) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $entry = TrashEntry::fromArray($decoded);

        return $entry->id === $expectedTrashId ? $entry : null;
    }

    private function recoverOrphanEntry(
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        string $entryDir,
        string $trashId,
    ): ?TrashEntry {
        if (preg_match('/^[a-zA-Z0-9_-]{4,64}$/D', $trashId) !== 1) {
            return null;
        }

        foreach ($filesystem->listContents($entryDir, false) as $child) {
            $name = PathNormalizer::basenameUtf8($child->path());
            if ($name === '' || $name === '.meta.json') {
                continue;
            }

            $isFolder = $child instanceof DirectoryAttributes;
            $size = $child instanceof FileAttributes ? ($child->fileSize() ?? 0) : 0;
            $deletedAt = $this->extractTimestampFromTrashId($trashId) ?? ($child->lastModified() ?? time());

            return new TrashEntry(
                id: $trashId,
                name: $name,
                originalPath: $name,
                volume: $volume->name,
                isFolder: $isFolder,
                size: $size,
                deletedAt: $deletedAt,
                isOrphan: true,
            );
        }

        return null;
    }

    private function extractTimestampFromTrashId(string $trashId): ?int
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})_/', $trashId, $m) !== 1) {
            return null;
        }

        $ts = strtotime(sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]));

        return $ts !== false ? $ts : null;
    }

    private function buildFallbackKey(VolumeConfig $volume, string $trashId, string $basePath = ''): string
    {
        return $this->pathNormalizer->buildCanonicalKey($volume, '__trash_fb__/' . $trashId, $basePath);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readLocalFallbackMap(): array
    {
        $file = $this->resolveLocalFallbackFile();
        if ($file === null || !is_file($file)) {
            return [];
        }

        // Coordinate with mutateLocalFallbackMap() on the exact same sibling `.lock` file so Windows atomic copy/rename cannot race readers.
        $lockFp = @fopen($file . '.lock', 'c+b');
        if ($lockFp !== false) {
            @flock($lockFp, LOCK_SH);
        }

        try {
            $raw = @file_get_contents($file);
        } finally {
            if ($lockFp !== false) {
                @flock($lockFp, LOCK_UN);
                fclose($lockFp);
            }
        }

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Atomically mutates the local fallback JSON map under an exclusive sibling lock file
     * using write-to-temp + rename so I/O or disk-full failures can never truncate existing data.
     *
     * @param callable(array<string, array<string, mixed>>): (array<string, array<string, mixed>>|null) $mutator
     */
    private function mutateLocalFallbackMap(callable $mutator, bool $throwOnFailure = false): void
    {
        $file = $this->resolveLocalFallbackFile();
        if ($file === null) {
            $this->failFallbackWrite($throwOnFailure);

            return;
        }

        $dir = \dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->failFallbackWrite($throwOnFailure);

            return;
        }

        $lockFp = @fopen($file . '.lock', 'c+b');
        if ($lockFp === false) {
            $this->failFallbackWrite($throwOnFailure);

            return;
        }

        try {
            if (!flock($lockFp, LOCK_EX)) {
                $this->failFallbackWrite($throwOnFailure);

                return;
            }

            $raw = is_file($file) ? @file_get_contents($file) : '';
            if ($raw === false) {
                $this->failFallbackWrite($throwOnFailure);

                return;
            }
            $decoded = trim($raw) !== '' ? json_decode($raw, true) : [];
            if (trim($raw) !== '' && !is_array($decoded)) {
                $this->failFallbackWrite($throwOnFailure);

                return;
            }
            $map = is_array($decoded) ? $decoded : [];

            $next = $mutator($map);
            if ($next === null) {
                return;
            }

            $json = json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($json)) {
                $this->failFallbackWrite($throwOnFailure);

                return;
            }
            $this->writeFallbackAtomically($file, $dir, $json, $throwOnFailure);
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    private function writeFallbackAtomically(string $file, string $dir, string $json, bool $throwOnFailure = false): void
    {
        $tmpFile = $dir . DIRECTORY_SEPARATOR . '.' . basename($file) . '.tmp.' . bin2hex(random_bytes(6));
        $tmpFp = @fopen($tmpFile, 'wb');
        if ($tmpFp === false) {
            $this->failFallbackWrite($throwOnFailure);

            return;
        }
        @chmod($tmpFile, 0600);

        $expectedLen = strlen($json);
        $written = 0;
        try {
            $res = fwrite($tmpFp, $json);
            $written = is_int($res) ? $res : 0;
            fflush($tmpFp);
        } finally {
            fclose($tmpFp);
        }

        if ($written !== $expectedLen) {
            @unlink($tmpFile);
            $this->failFallbackWrite($throwOnFailure);

            return;
        }

        if (!@rename($tmpFile, $file)) {
            if (@copy($tmpFile, $file)) {
                @unlink($tmpFile);
            } else {
                @unlink($tmpFile);
                $this->failFallbackWrite($throwOnFailure);
            }
        }
    }

    /**
     * Best-effort cleanup of uncommitted S3 trash payloads/sidecars and local fallback entries
     * when metadata persistence or original-file deletion fails partway through a batch trash move.
     *
     * @param array<string, array{payloadPath: string, metaPath: string}> $planned
     * @param list<string>                                                $sourcesToRollback
     * @param list<string>                                                $fallbackIds
     */
    private function rollbackBatchTrashCopies(
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        FlysystemStorageFactory $storageFactory,
        array $planned,
        array $sourcesToRollback,
        array $fallbackIds,
        string $basePath,
    ): void {
        $rollbackKeys = [];
        foreach ($sourcesToRollback as $cleanPath) {
            if (!isset($planned[$cleanPath])) {
                continue;
            }
            $rollbackKeys[] = $planned[$cleanPath]['payloadPath'];
            $rollbackKeys[] = $planned[$cleanPath]['metaPath'];
        }
        if ($rollbackKeys !== []) {
            $rollbackDeleted = [];
            if (count($rollbackKeys) >= 2) {
                try {
                    $rollbackDeleted = $storageFactory->batchDeleteS3Objects($volume, $rollbackKeys, $filesystem);
                } catch (Throwable) {
                    $rollbackDeleted = [];
                }
            }
            foreach ($rollbackKeys as $rbKey) {
                if (!isset($rollbackDeleted[$rbKey])) {
                    try {
                        $filesystem->delete($rbKey);
                    } catch (Throwable) {
                        // Best-effort orphan cleanup.
                    }
                }
            }
        }
        if ($fallbackIds !== []) {
            try {
                $this->deleteLocalFallbackEntriesBatch($volume, $fallbackIds, $basePath);
            } catch (Throwable) {
                // Best-effort local fallback cleanup.
            }
        }
    }

    private function failFallbackWrite(bool $throwOnFailure): void
    {
        if ($throwOnFailure) {
            throw new FileManagerException('Failed to write trash metadata.', 'errors.operation_failed');
        }
    }

    private function saveLocalFallbackEntry(VolumeConfig $volume, TrashEntry $entry, string $basePath = ''): void
    {
        $this->saveLocalFallbackEntriesBatch($volume, [$entry], $basePath);
    }

    /**
     * @param list<TrashEntry> $entries
     */
    private function saveLocalFallbackEntriesBatch(VolumeConfig $volume, array $entries, string $basePath = ''): void
    {
        if ($entries === []) {
            return;
        }

        $updates = [];
        foreach ($entries as $entry) {
            $updates[$this->buildFallbackKey($volume, $entry->id, $basePath)] = $entry->toArray();
        }

        $this->mutateLocalFallbackMap(static function (array $map) use ($updates): array {
            foreach ($updates as $key => $data) {
                $map[$key] = $data;
            }

            return $map;
        }, true);
    }

    /**
     * @param array<string, array<string, mixed>>|null $cachedMap
     */
    private function readLocalFallbackEntry(VolumeConfig $volume, string $trashId, ?array $cachedMap = null, string $basePath = ''): ?TrashEntry
    {
        $map = $cachedMap ?? $this->readLocalFallbackMap();
        $key = $this->buildFallbackKey($volume, $trashId, $basePath);
        if (isset($map[$key])) {
            return TrashEntry::fromArray($map[$key]);
        }

        // Backward-compatible read for pre-existing legacy `<volumeName>::<trashId>` entries
        $legacyKey = $volume->name . '::' . $trashId;

        return isset($map[$legacyKey]) ? TrashEntry::fromArray($map[$legacyKey]) : null;
    }

    private function deleteLocalFallbackEntry(VolumeConfig $volume, string $trashId, string $basePath = ''): void
    {
        $this->deleteLocalFallbackEntriesBatch($volume, [$trashId], $basePath);
    }

    /**
     * @param list<string> $trashIds
     */
    private function deleteLocalFallbackEntriesBatch(VolumeConfig $volume, array $trashIds, string $basePath = ''): void
    {
        if ($trashIds === []) {
            return;
        }

        $file = $this->resolveLocalFallbackFile();
        if ($file === null || !is_file($file)) {
            return;
        }

        $keysToDrop = [];
        foreach ($trashIds as $trashId) {
            $keysToDrop[] = $this->buildFallbackKey($volume, $trashId, $basePath);
            $keysToDrop[] = $volume->name . '::' . $trashId;
        }

        $this->mutateLocalFallbackMap(static function (array $map) use ($keysToDrop): ?array {
            $changed = false;
            foreach ($keysToDrop as $k) {
                if (isset($map[$k])) {
                    unset($map[$k]);
                    $changed = true;
                }
            }

            return $changed ? $map : null;
        });
    }

    /**
     * @param list<array{attr: StorageAttributes, src: string, dst: string}>|null $preScannedEntries
     */
    private function moveItem(
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        string $source,
        string $destination,
        bool $isFolder,
        ?array $preScannedEntries = null,
        bool &$sourceRemovalStarted = false,
    ): void {
        if (!$isFolder || $volume->isLocalFilesystem()) {
            $filesystem->move($source, $destination);

            return;
        }

        if ($preScannedEntries !== null) {
            $planned = $preScannedEntries;
        } else {
            $planned = [];
            $count = 0;
            foreach ($filesystem->listContents($source, true) as $attr) {
                ++$count;
                if ($count > self::MAX_TRASH_MOVE_ITEMS) {
                    throw new FileManagerException(sprintf('Folder exceeds maximum move item limit (%d).', self::MAX_TRASH_MOVE_ITEMS), 'errors.copy_limit_exceeded', ['%max%' => self::MAX_TRASH_MOVE_ITEMS]);
                }

                $itemPath = $this->pathNormalizer->normalize($attr->path());
                $relative = ltrim(substr($itemPath, strlen($source)), '/');
                $target = $this->pathNormalizer->join($destination, $relative);
                $planned[] = ['attr' => $attr, 'src' => $itemPath, 'dst' => $target];
            }
        }

        $batchCopied = [];
        $nonEmptyDstDirs = [];
        if ($this->storageFactory !== null && $this->storageFactory->canRunS3CommandPool($volume, $filesystem)) {
            $pairs = [];
            foreach ($planned as $entry) {
                if ($entry['attr'] instanceof FileAttributes) {
                    $pairs[] = [
                        'src' => $entry['src'],
                        'dest' => $entry['dst'],
                        'size' => $entry['attr']->fileSize(),
                    ];
                    $cursor = PathNormalizer::dirnameUtf8($entry['dst']);
                    while ($cursor !== '' && !isset($nonEmptyDstDirs[$cursor])) {
                        $nonEmptyDstDirs[$cursor] = true;
                        $next = PathNormalizer::dirnameUtf8($cursor);
                        if ($next === $cursor) {
                            break;
                        }
                        $cursor = $next;
                    }
                }
            }
            if (count($pairs) >= 2) {
                $batchCopied = $this->storageFactory->batchCopyS3Objects($volume, $pairs, $filesystem, 6);
            }
        }

        try {
            if (!isset($nonEmptyDstDirs[$destination])) {
                try {
                    $filesystem->createDirectory($destination);
                } catch (FilesystemException) {
                    // Virtual-prefix cloud buckets with MIME restrictions reject 0-byte directory marker PutObject.
                }
            }

            foreach ($planned as $entry) {
                $attr = $entry['attr'];
                if ($attr instanceof DirectoryAttributes) {
                    if (!isset($nonEmptyDstDirs[$entry['dst']])) {
                        try {
                            $filesystem->createDirectory($entry['dst']);
                        } catch (FilesystemException) {
                            // Best-effort directory marker on MIME-restricted cloud buckets.
                        }
                    }
                } elseif ($attr instanceof FileAttributes) {
                    if (!isset($batchCopied[$entry['src']])) {
                        $filesystem->copy($entry['src'], $entry['dst']);
                    }
                }
            }
        } catch (Throwable $e) {
            try {
                $filesystem->deleteDirectory($destination);
            } catch (Throwable) {
                // Best-effort cleanup of incomplete destination copy while source is still intact.
            }
            throw $e;
        }

        // Source removal begins only after the full destination copy succeeds; callers must NOT delete
        // the destination backup if `deleteDirectory($source)` fails mid-way (prevents permanent data loss).
        $sourceRemovalStarted = true;
        $filesystem->deleteDirectory($source);
    }

    private function assertSafeRestoredFolderName(string $folderName): void
    {
        $this->fileSecurityGuard->assertSafeFolderName($folderName);
    }

    private function validateTrashedFolderContentsForPurge(
        FilesystemOperator $filesystem,
        string $payloadPath,
        string $targetRootPath,
        ProfileConfig $profile,
        string $volumeName,
    ): void {
        if (!$filesystem->directoryExists($payloadPath)) {
            return;
        }

        $count = 0;
        foreach ($filesystem->listContents($payloadPath, true) as $attr) {
            if (++$count > self::MAX_TRASH_MOVE_ITEMS) {
                throw new FileManagerException(sprintf('Folder exceeds maximum trash item limit (%d).', self::MAX_TRASH_MOVE_ITEMS), 'errors.copy_limit_exceeded', ['%max%' => self::MAX_TRASH_MOVE_ITEMS]);
            }
            $itemPath = $this->pathNormalizer->normalize($attr->path());
            $relative = ltrim(substr($itemPath, strlen($payloadPath)), '/');
            if ($relative === '') {
                continue;
            }
            $restoredItemPath = $this->pathNormalizer->join($targetRootPath, $relative);
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $restoredItemPath, $volumeName);
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_PURGE, $restoredItemPath, $volumeName);
        }
    }

    /**
     * @return list<array{attr: StorageAttributes, src: string, dst: string}>
     */
    private function validateRestoredFolderContents(
        FilesystemOperator $filesystem,
        string $payloadPath,
        string $targetRootPath,
        ProfileConfig $profile,
        string $volumeName,
        bool $enforceVoter,
    ): array {
        $planned = [];
        $count = 0;
        foreach ($filesystem->listContents($payloadPath, true) as $attr) {
            ++$count;
            if ($count > self::MAX_TRASH_MOVE_ITEMS) {
                throw new FileManagerException(sprintf('Folder exceeds maximum trash item limit (%d).', self::MAX_TRASH_MOVE_ITEMS), 'errors.copy_limit_exceeded', ['%max%' => self::MAX_TRASH_MOVE_ITEMS]);
            }

            $itemPath = $this->pathNormalizer->normalize($attr->path());
            $relative = ltrim(substr($itemPath, strlen($payloadPath)), '/');
            if ($relative === '') {
                continue;
            }

            $restoredItemPath = $this->pathNormalizer->join($targetRootPath, $relative);
            $this->fileSecurityGuard->assertAccessiblePath($restoredItemPath, $profile);

            if ($attr instanceof FileAttributes) {
                $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($restoredItemPath));
            } else {
                $this->assertSafeRestoredFolderName(PathNormalizer::basenameUtf8($restoredItemPath));
            }

            if ($enforceVoter) {
                $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $restoredItemPath, $volumeName);
                $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::TRASH_RESTORE, $restoredItemPath, $volumeName);
            }

            $planned[] = ['attr' => $attr, 'src' => $itemPath, 'dst' => $restoredItemPath];
        }

        return $planned;
    }

    /**
     * @return array{0: string, 1: string, 2: ?string} [reservedTargetPath, canonicalDirKey, leaseId]
     */
    private function reserveCloudRestoreTarget(
        FilesystemOperator $filesystem,
        string $originalPath,
        ProfileConfig $profile,
        bool $isFolder,
        VolumeConfig $volume,
    ): array {
        $dir = PathNormalizer::dirnameUtf8($originalPath);
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $dir, $profile->basePath);

        /** @var array{0: string, 1: ?string} $reservedTarget */
        $reservedTarget = CloudPathReservationStore::withLockedTypedReservations(
            $canonicalDirKey,
            function (array &$reserved, int $now, array $dirLeases, callable $acquireDirLease) use ($filesystem, $originalPath, $profile, $isFolder, $volume): array {
                $candidate = $this->resolveUniqueRestorePath($filesystem, $originalPath, $profile, $isFolder, false, $volume, $reserved);
                if ($isFolder) {
                    return [$candidate, $acquireDirLease($candidate, 600)];
                }

                $reserved[CloudPathReservationStore::normalizeEntryKey($candidate)] = $now + 600;

                return [$candidate, null];
            },
        );

        return [$reservedTarget[0], $canonicalDirKey, $reservedTarget[1]];
    }

    /**
     * @param array<string, int>|null $reservedPathsOverride
     */
    private function resolveUniqueRestorePath(
        FilesystemOperator $filesystem,
        string $originalPath,
        ProfileConfig $profile,
        bool $isFolder = false,
        bool $isLocal = true,
        ?VolumeConfig $volume = null,
        ?array $reservedPathsOverride = null,
    ): string {
        $dir = PathNormalizer::dirnameUtf8($originalPath);
        $reservedPaths = $reservedPathsOverride ?? (
            (!$isLocal && $volume !== null)
                ? CloudPathReservationStore::snapshot($this->pathNormalizer->buildCanonicalKey($volume, $dir, $profile->basePath))
                : []
        );

        if (
            !isset($reservedPaths[CloudPathReservationStore::normalizeEntryKey($originalPath)])
            && !$filesystem->fileExists($originalPath)
            && !$filesystem->directoryExists($originalPath)
        ) {
            return $originalPath;
        }

        $ext = $isFolder ? '' : PathNormalizer::extensionUtf8($originalPath);
        $extTailBytes = $ext !== '' ? strlen($ext) + 1 : 0;
        if ($extTailBytes >= 233) {
            throw new FileManagerException('Filename is too long to restore with a collision suffix.', 'errors.path_too_long');
        }
        $maxBaseBytes = min(180, 255 - $extTailBytes - 22);
        $rawBase = $isFolder ? PathNormalizer::basenameUtf8($originalPath) : PathNormalizer::stemUtf8($originalPath);
        $base = \LiveUX\FileManagerBundle\Util\UnicodeHelper::truncateStemBytes($rawBase, $maxBaseBytes);
        if ($base === '') {
            $base = substr('restored', 0, $maxBaseBytes);
        }
        $stamp = date('His');

        if (!$isLocal) {
            $existing = $this->collectDirectoryBasenames($filesystem, $dir);
            if ($existing !== null) {
                for ($counter = 0; $counter < 1000; ++$counter) {
                    $suffix = $counter === 0 ? '_restored_' . $stamp : sprintf('_restored_%s_%d', $stamp, $counter);
                    $newName = $ext !== '' ? $base . $suffix . '.' . $ext : $base . $suffix;
                    $normKey = CloudPathReservationStore::normalizeEntryKey($newName);
                    if (
                        !isset($existing[$normKey])
                        && !isset($reservedPaths[$normKey])
                    ) {
                        return $this->buildValidatedRestoreCandidate($dir, $newName, $isFolder, $profile);
                    }
                }
            }
        }

        for ($counter = 0; $counter < 1000; ++$counter) {
            $suffix = $counter === 0 ? '_restored_' . $stamp : sprintf('_restored_%s_%d', $stamp, $counter);
            $newName = $ext !== '' ? $base . $suffix . '.' . $ext : $base . $suffix;
            $candidate = $this->buildValidatedRestoreCandidate($dir, $newName, $isFolder, $profile);
            if (
                !isset($reservedPaths[CloudPathReservationStore::normalizeEntryKey($candidate)])
                && !$filesystem->fileExists($candidate)
                && !$filesystem->directoryExists($candidate)
            ) {
                return $candidate;
            }
        }

        $fallbackName = $ext !== ''
            ? sprintf('%s_restored_%s.%s', $base, bin2hex(random_bytes(4)), $ext)
            : sprintf('%s_restored_%s', $base, bin2hex(random_bytes(4)));

        $candidate = $this->buildValidatedRestoreCandidate($dir, $fallbackName, $isFolder, $profile);
        if ($filesystem->fileExists($candidate) || $filesystem->directoryExists($candidate)) {
            throw new FileManagerException(sprintf('Target "%s" already exists.', $fallbackName), 'errors.target_exists', ['%name%' => $fallbackName]);
        }

        return $candidate;
    }

    private function buildValidatedRestoreCandidate(string $dir, string $leafName, bool $isFolder, ProfileConfig $profile): string
    {
        if ($isFolder) {
            $this->assertSafeRestoredFolderName($leafName);
        } else {
            $this->fileSecurityGuard->assertSafeFilename($leafName);
        }
        $candidate = $this->pathNormalizer->join($dir, $leafName);
        $this->fileSecurityGuard->assertAccessiblePath($candidate, $profile);

        return $candidate;
    }

    /**
     * @return array<string, true>|null
     */
    private function collectDirectoryBasenames(FilesystemOperator $filesystem, string $dir): ?array
    {
        try {
            $existing = [];
            $count = 0;
            foreach ($filesystem->listContents($dir, false) as $attr) {
                $existing[CloudPathReservationStore::normalizeEntryKey($attr->path())] = true;
                if (++$count >= 5000) {
                    return null;
                }
            }

            return $existing;
        } catch (Throwable) {
            return null;
        }
    }

    private function assertRestoreAncestorNoFileCollision(
        ProfileConfig $profile,
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        string $parentDir,
    ): void {
        $ancPrefixes = [];
        $acc = '';
        foreach (explode('/', $parentDir) as $seg) {
            if ($seg === '') {
                continue;
            }
            $acc = $acc === '' ? $seg : $acc . '/' . $seg;
            $ancPrefixes[] = $acc;
        }
        $prefetchedHeads = (
            !$volume->isLocalFilesystem()
            && count($ancPrefixes) >= 2
            && $this->storageFactory !== null
            && $this->storageFactory->canRunS3CommandPool($volume, $filesystem)
        ) ? $this->storageFactory->batchHeadS3Objects($volume, $ancPrefixes, $filesystem, 6) : [];
        foreach ($ancPrefixes as $ancPath) {
            $head = $prefetchedHeads[$ancPath] ?? null;
            $isFile = $head !== null ? $head['exists'] : $filesystem->fileExists($ancPath);
            if (
                $isFile
                || (
                    !$volume->isLocalFilesystem()
                    && CloudPathReservationStore::isFileReserved(
                        $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($ancPath), $profile->basePath),
                        $ancPath,
                    )
                )
            ) {
                throw new FileManagerException(sprintf('Target "%s" already exists in destination.', PathNormalizer::basenameUtf8($ancPath)), 'errors.target_exists', ['%name%' => PathNormalizer::basenameUtf8($ancPath)]);
            }
        }
    }

    private function assertRestoreMissingParentCreationAllowed(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        string $parentDir,
        string $volumeName,
    ): void {
        if (
            $this->authorizer->isGranted($profile, FileManagerPermissions::CREATE_FOLDER, '', $volumeName)
            && $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $parentDir, $volumeName)
        ) {
            return;
        }

        $immediateParent = PathNormalizer::dirnameUtf8($parentDir);
        $existingAncestor = $immediateParent;
        while ($existingAncestor !== '' && !$filesystem->directoryExists($existingAncestor)) {
            $existingAncestor = PathNormalizer::dirnameUtf8($existingAncestor);
        }

        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $existingAncestor, $volumeName);
        if ($immediateParent !== $existingAncestor) {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $immediateParent, $volumeName);
        }
    }
}
