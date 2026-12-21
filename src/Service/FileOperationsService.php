<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use DateTimeImmutable;
use finfo;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Event\FolderCreatedEvent;
use LiveUX\FileManagerBundle\Event\FolderDeletedEvent;
use LiveUX\FileManagerBundle\Event\ItemClonedEvent;
use LiveUX\FileManagerBundle\Event\ItemMovedEvent;
use LiveUX\FileManagerBundle\Event\ItemRenamedEvent;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Model\TrashEntry;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

final readonly class FileOperationsService
{
    private const int MAX_RECURSIVE_COPY_ITEMS = 5000;

    private FileManagerAuthorizer $authorizer;

    public function __construct(
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        private FilenameNormalizer $filenameNormalizer,
        private TrashManager $trashManager,
        private FolderMetadataStorageInterface $metadataStorage,
        private EventDispatcherInterface $eventDispatcher,
        ?AuthorizationCheckerInterface $authChecker = null,
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private ?AssetUsageGuardService $usageGuard = null,
        private ?StorageQuotaChecker $quotaChecker = null,
        private SvgSanitizer $svgSanitizer = new SvgSanitizer(),
        ?ThumbnailManager $thumbnailManager = null,
        private ?FlysystemStorageFactory $storageFactory = null,
        ?FileManagerAuthorizer $authorizer = null,
        private ?UploadRollbackService $rollbackService = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
        unset($thumbnailManager);
    }

    public function createFolder(
        ProfileConfig $profile,
        string $parentPath,
        string $folderName,
        ?string $volumeName = null,
        bool $ifNotExists = false,
    ): string {
        $cleanParent = $this->pathNormalizer->normalize($parentPath);
        $this->fileSecurityGuard->assertAccessiblePath($cleanParent, $profile);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanParent, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::CREATE_FOLDER, $cleanParent, $volume->name);

        $safeName = $this->filenameNormalizer->normalizeFolderName($folderName, $profile);
        $newPath = $this->pathNormalizer->join($cleanParent, $safeName);
        $this->fileSecurityGuard->assertAccessiblePath($newPath, $profile);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $newPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::CREATE_FOLDER, $cleanParent, $volume->name, $newPath);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);

        if ($cleanParent !== '') {
            $this->assertParentFolderCreatable($filesystem, $profile, $cleanParent, $volume);
        }

        if (!$volume->isLocalFilesystem()) {
            $reservedDirLease = $this->reserveCloudDirectoryCreation($profile, $volume, $filesystem, $newPath, $safeName, $ifNotExists);
            if ($reservedDirLease === null) {
                return $newPath;
            }
            try {
                $filesystem->createDirectory($newPath);
            } finally {
                CloudPathReservationStore::releaseDirectoryLease($reservedDirLease[0], $newPath, $reservedDirLease[1]);
            }
        } else {
            if ($filesystem->fileExists($newPath)) {
                throw new FileManagerException(sprintf('Folder "%s" already exists.', $safeName), 'errors.folder_exists', ['%name%' => $safeName]);
            }

            if ($filesystem->directoryExists($newPath)) {
                if ($ifNotExists) {
                    return $newPath;
                }

                throw new FileManagerException(sprintf('Folder "%s" already exists.', $safeName), 'errors.folder_exists', ['%name%' => $safeName]);
            }

            $filesystem->createDirectory($newPath);
        }

        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $newPath, $profile->basePath);
        $this->eventDispatcher->dispatch(new FolderCreatedEvent($profile, $volume, $newPath, $canonical));

        return $newPath;
    }

    public function rename(ProfileConfig $profile, string $path, string $newName, ?string $volumeName = null): string
    {
        $cleanPath = $this->pathNormalizer->normalize($path);
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        $this->fileSecurityGuard->assertNotTrashAncestor($cleanPath, $profile);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::RENAME, $cleanPath, $volume->name);

        if ($cleanPath === '') {
            throw new FileManagerException('Cannot rename root directory.', 'errors.cannot_rename_root');
        }

        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $probe = $this->probeFileOrDirectory($volume, $filesystem, $cleanPath);

        if (!$probe['exists']) {
            throw new FileManagerException(sprintf('Item "%s" does not exist.', $cleanPath), 'errors.item_not_found', ['%path%' => $cleanPath]);
        }
        $isFolder = $probe['isFolder'];

        $parentDir = PathNormalizer::dirnameUtf8($cleanPath);
        $safeName = $isFolder
            ? $this->filenameNormalizer->normalizeFolderName($newName, $profile)
            : $this->filenameNormalizer->normalizeForRename(PathNormalizer::basenameUtf8($cleanPath), $newName, $profile, PathNormalizer::basenameUtf8($parentDir));

        $newPath = $this->pathNormalizer->join($parentDir, $safeName);
        $this->fileSecurityGuard->assertAccessiblePath($newPath, $profile);
        if ($newPath === $cleanPath) {
            return $cleanPath;
        }
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $newPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::RENAME, $cleanPath, $volume->name, $newPath);

        $isCaseOnlyRename = $this->isSameLocalInodeRename($volume, $filesystem, $cleanPath, $newPath);
        $preLockProbed = !$isCaseOnlyRename && $this->usageGuard !== null;
        if ($preLockProbed && $this->probeFileOrDirectory($volume, $filesystem, $newPath)['exists']) {
            throw new FileManagerException(sprintf('Target "%s" already exists.', $safeName), 'errors.target_exists', ['%name%' => $safeName]);
        }

        $this->usageGuard?->assertAllowed($profile, $volume, $cleanPath, $isFolder, 'rename');

        $probedSize = $probe['size'];
        $childPaths = [];
        $sanitizedSvgPayload = null;
        $executeRename = function () use (
            $volume,
            $filesystem,
            $profile,
            $cleanPath,
            $newPath,
            $safeName,
            $isFolder,
            $probedSize,
            $isCaseOnlyRename,
            $preLockProbed,
            &$sanitizedSvgPayload,
            &$childPaths,
        ): void {
            $cloudReservation = null;
            if (!$isCaseOnlyRename) {
                $cloudReservation = $this->reserveCloudPathIfRemote(
                    $profile,
                    $volume,
                    $newPath,
                    fn (): bool => $this->probeFileOrDirectory($volume, $filesystem, $newPath)['exists'],
                    sprintf('Target "%s" already exists.', $safeName),
                    'errors.target_exists',
                    ['%name%' => $safeName],
                    $isFolder,
                );
                if ($cloudReservation === null && ((!$preLockProbed || $this->quotaChecker !== null) && $this->probeFileOrDirectory($volume, $filesystem, $newPath)['exists'])) {
                    throw new FileManagerException(sprintf('Target "%s" already exists.', $safeName), 'errors.target_exists', ['%name%' => $safeName]);
                }
            }

            try {
                if ($isFolder && $volume->isLocalFilesystem()) {
                    $scan = $this->validateDirectoryContentsForMove($filesystem, $cleanPath, $profile, FileManagerPermissions::RENAME, $volume->name, $newPath);
                    $childPaths = $scan['childPaths'];
                }

                if (!$isFolder) {
                    $sanitizedSvgPayload = $this->validateExtensionChangeSecurity($filesystem, $profile, $cleanPath, $newPath);
                    if ($sanitizedSvgPayload !== null && $this->requiresQuotaCheck($profile)) {
                        $origBytes = $probedSize ?? $this->measureTransferBytes($filesystem, $cleanPath, false);
                        $deltaBytes = max(0, strlen($sanitizedSvgPayload) - $origBytes);
                        if ($deltaBytes > 0) {
                            $this->quotaChecker?->assertHasQuota($profile, $volume->name, $deltaBytes);
                        }
                    }
                }

                if ($isFolder && !$volume->isLocalFilesystem()) {
                    // copyDirectory(..., strictMove: true) performs the full recursive pre-validation before any write,
                    // avoiding a redundant second S3/R2 recursive listContents() scan.
                    try {
                        $childPaths = $this->copyDirectory($filesystem, $filesystem, $cleanPath, $newPath, $profile, false, FileManagerPermissions::RENAME, $volume->name, true, null, $volume);
                        $filesystem->deleteDirectory($cleanPath);
                    } catch (Throwable $e) {
                        $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name);

                        throw $e;
                    }
                } elseif ($sanitizedSvgPayload !== null) {
                    $wroteNewPath = false;
                    try {
                        if ($isCaseOnlyRename && $volume->isLocalFilesystem()) {
                            $filesystem->write($cleanPath, $sanitizedSvgPayload);
                            $this->performCaseOnlyLocalRename($filesystem, $cleanPath, $newPath);
                        } else {
                            $filesystem->write($newPath, $sanitizedSvgPayload);
                            $wroteNewPath = true;
                            if (!$isCaseOnlyRename) {
                                $filesystem->delete($cleanPath);
                            }
                        }
                    } catch (Throwable $e) {
                        $sourceState = 'present';
                        if ($wroteNewPath && !$isCaseOnlyRename) {
                            try {
                                $sourceState = $filesystem->fileExists($cleanPath) ? 'present' : 'gone';
                            } catch (Throwable) {
                                $sourceState = 'unknown';
                            }
                            if ($sourceState === 'present') {
                                try {
                                    $filesystem->delete($newPath);
                                } catch (Throwable) {
                                    // Best-effort rollback of newly written SVG on source-delete failure.
                                }
                            }
                        }
                        try {
                            $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name, $volume);
                        } catch (Throwable) {
                            // Never mask filesystem errors or abort post-commit events on cache outage.
                        }

                        if ($sourceState !== 'gone') {
                            throw $e;
                        }
                    }
                    try {
                        $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name, $volume);
                    } catch (Throwable) {
                        // Best-effort post-commit cache invalidation.
                    }
                } elseif ($isCaseOnlyRename && $volume->isLocalFilesystem()) {
                    $this->performCaseOnlyLocalRename($filesystem, $cleanPath, $newPath);
                } else {
                    $filesystem->move($cleanPath, $newPath);
                }
            } finally {
                $this->releaseCloudReservation($cloudReservation);
            }
        };

        if ($this->quotaChecker !== null) {
            $this->quotaChecker->withQuotaLock($profile, $volume->name, $executeRename, true, $parentDir, $volume);
        } else {
            $executeRename();
        }

        $oldCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $newCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $newPath, $profile->basePath);
        $this->eventDispatcher->dispatch(new ItemRenamedEvent($profile, $volume, $cleanPath, $oldCanonical, $newPath, $newCanonical, $isFolder, $childPaths, $isFolder));

        return $newPath;
    }

    public function cloneItem(ProfileConfig $profile, string $path, string $newName, ?string $volumeName = null): string
    {
        $cleanPath = $this->pathNormalizer->normalize($path);
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::CLONE, $cleanPath, $volume->name);

        if ($cleanPath === '') {
            throw new FileManagerException('Cannot clone root directory.', 'errors.cannot_clone_root');
        }

        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $probe = $this->probeFileOrDirectory($volume, $filesystem, $cleanPath);

        if (!$probe['exists']) {
            throw new FileManagerException(sprintf('Item "%s" does not exist.', $cleanPath), 'errors.item_not_found', ['%path%' => $cleanPath]);
        }
        $isFolder = $probe['isFolder'];
        $probedSize = $probe['size'];

        $parentDir = PathNormalizer::dirnameUtf8($cleanPath);
        $safeName = $isFolder
            ? $this->filenameNormalizer->normalizeFolderName($newName, $profile)
            : $this->filenameNormalizer->normalizeForRename(PathNormalizer::basenameUtf8($cleanPath), $newName, $profile, PathNormalizer::basenameUtf8($parentDir));

        $clonedPath = $this->pathNormalizer->join($parentDir, $safeName);
        $this->fileSecurityGuard->assertAccessiblePath($clonedPath, $profile);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $clonedPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::CLONE, $cleanPath, $volume->name, $clonedPath);

        $clonedCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $clonedPath, $profile->basePath);
        $childPaths = [];
        $executeClone = function () use ($profile, $filesystem, $cleanPath, $clonedPath, $clonedCanonical, $safeName, $isFolder, $probedSize, $volume, &$childPaths): void {
            $cloudReservation = $this->reserveCloudPathIfRemote(
                $profile,
                $volume,
                $clonedPath,
                fn (): bool => $this->probeFileOrDirectory($volume, $filesystem, $clonedPath)['exists'],
                sprintf('Target "%s" already exists.', $safeName),
                'errors.target_exists',
                ['%name%' => $safeName],
                $isFolder,
            );
            if ($cloudReservation === null && $this->probeFileOrDirectory($volume, $filesystem, $clonedPath)['exists']) {
                throw new FileManagerException(sprintf('Target "%s" already exists.', $safeName), 'errors.target_exists', ['%name%' => $safeName]);
            }

            $folderPlan = null;
            $sanitizedSvgPayload = null;
            $clonedFileBytes = null;
            try {
                if ($isFolder) {
                    $folderPlan = $this->validateDirectoryContentsForMove($filesystem, $cleanPath, $profile, FileManagerPermissions::CLONE, $volume->name, $clonedPath, false);
                    if ($this->requiresQuotaCheck($profile)) {
                        $this->quotaChecker?->assertHasQuota($profile, $volume->name, $folderPlan['totalBytes']);
                    }
                } else {
                    $sanitizedSvgPayload = $this->validateExtensionChangeSecurity($filesystem, $profile, $cleanPath, $clonedPath);
                    if ($sanitizedSvgPayload !== null) {
                        $clonedFileBytes = strlen($sanitizedSvgPayload);
                    } elseif ($probedSize !== null) {
                        $clonedFileBytes = $probedSize;
                    } elseif ($this->requiresQuotaCheck($profile) || $this->quotaChecker !== null) {
                        try {
                            $clonedFileBytes = $filesystem->fileSize($cleanPath);
                        } catch (Throwable) {
                            $clonedFileBytes = null;
                        }
                    }
                    if ($this->requiresQuotaCheck($profile)) {
                        $this->quotaChecker?->assertHasQuota($profile, $volume->name, $clonedFileBytes ?? 0);
                    }
                }

                try {
                    if ($isFolder && $folderPlan !== null) {
                        $childPaths = $this->copyDirectory($filesystem, $filesystem, $cleanPath, $clonedPath, $profile, $volume->isLocalFilesystem(), FileManagerPermissions::CLONE, $volume->name, false, null, $volume, $folderPlan['planned']);
                        $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name);
                    } elseif ($sanitizedSvgPayload !== null) {
                        $filesystem->write($clonedPath, $sanitizedSvgPayload);
                        if ($clonedFileBytes !== null) {
                            $this->quotaChecker?->adjustCachedUsedBytes($profile, $volume->name, $clonedFileBytes, $clonedCanonical);
                        } else {
                            $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name);
                        }
                    } else {
                        $filesystem->copy($cleanPath, $clonedPath);
                        if ($clonedFileBytes !== null) {
                            $this->quotaChecker?->adjustCachedUsedBytes($profile, $volume->name, $clonedFileBytes, $clonedCanonical);
                        } else {
                            $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name);
                        }
                    }
                } catch (Throwable $e) {
                    $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name);

                    throw $e;
                }
            } finally {
                $this->releaseCloudReservation($cloudReservation);
            }
        };

        if ($this->quotaChecker !== null) {
            $this->quotaChecker->withQuotaLock($profile, $volume->name, $executeClone, true, $parentDir);
        } else {
            $executeClone();
        }

        $sourceCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $this->eventDispatcher->dispatch(new ItemClonedEvent($profile, $volume, $cleanPath, $sourceCanonical, $clonedPath, $clonedCanonical, $isFolder, $childPaths, $isFolder));

        return $clonedPath;
    }

    public function moveOrCopy(
        ProfileConfig $profile,
        string $sourcePath,
        string $targetDirectory,
        bool $isCopy = false,
        ?string $sourceVolumeName = null,
        ?string $targetVolumeName = null,
    ): string {
        $cleanSource = $this->pathNormalizer->normalize($sourcePath);
        if ($cleanSource === '') {
            throw new FileManagerException('Cannot move or copy root directory.', 'errors.cannot_move_root');
        }

        $context = $this->resolveTransferContext($profile, $targetDirectory, $isCopy, $sourceVolumeName, $targetVolumeName);
        $this->assertTargetTransferPermissions(
            $profile,
            $context['targetVolume'],
            $context['cleanTargetDir'],
            $context['permission'],
            $isCopy || !$context['sameVolume'],
        );
        $this->assertTargetDirectoryAccessible($profile, $context['targetVolume'], $context['targetFs'], $context['cleanTargetDir']);

        $candidate = $this->validateTransferCandidate($profile, $context, $cleanSource, $isCopy);
        if ($candidate['noOp']) {
            return $candidate['targetPath'];
        }

        $sourceVolume = $context['sourceVolume'];
        $targetVolume = $context['targetVolume'];
        $permission = $context['permission'];
        $sourceFs = $context['sourceFs'];
        $targetFs = $context['targetFs'];
        $sameVolume = $context['sameVolume'];
        $cleanSource = $candidate['cleanSource'];
        $targetPath = $candidate['targetPath'];
        $isFolder = $candidate['isFolder'];
        $probedSize = $candidate['size'];
        $srcCanonical = $this->pathNormalizer->buildCanonicalKey($sourceVolume, $cleanSource, $profile->basePath);
        $dstCanonical = $this->pathNormalizer->buildCanonicalKey($targetVolume, $targetPath, $profile->basePath);
        $childPaths = [];

        $needsWriteLock = $this->quotaChecker !== null;
        $copiedFileBytes = $probedSize;
        $executeTransfer = function () use (
            $profile,
            $sourceFs,
            $targetFs,
            $cleanSource,
            $targetPath,
            $dstCanonical,
            $isFolder,
            $isCopy,
            $sameVolume,
            $sourceVolume,
            $targetVolume,
            $permission,
            &$childPaths,
            &$copiedFileBytes,
        ): void {
            $cloudReservation = $this->reserveCloudPathIfRemote(
                $profile,
                $targetVolume,
                $targetPath,
                fn (): bool => $this->probeFileOrDirectory($targetVolume, $targetFs, $targetPath)['exists'],
                sprintf('Target "%s" already exists in destination.', PathNormalizer::basenameUtf8($targetPath)),
                'errors.target_exists',
                ['%name%' => PathNormalizer::basenameUtf8($targetPath)],
                $isFolder,
            );
            if ($cloudReservation === null && $this->probeFileOrDirectory($targetVolume, $targetFs, $targetPath)['exists']) {
                throw new FileManagerException(sprintf('Target "%s" already exists in destination.', PathNormalizer::basenameUtf8($targetPath)), 'errors.target_exists', ['%name%' => PathNormalizer::basenameUtf8($targetPath)]);
            }

            try {
                $preScannedPlanned = null;
                if ($isCopy || !$sameVolume) {
                    if ($isFolder) {
                        $scan = $this->validateDirectoryContentsForMove(
                            $sourceFs,
                            $cleanSource,
                            $profile,
                            $permission,
                            $sourceVolume->name,
                            $targetPath,
                            !$isCopy,
                            $targetVolume->name,
                        );
                        $preScannedPlanned = $scan['planned'];
                        if ($this->requiresQuotaCheck($profile)) {
                            $this->quotaChecker?->assertHasQuota($profile, $targetVolume->name, $scan['totalBytes']);
                        }
                    } else {
                        if ($copiedFileBytes === null) {
                            try {
                                $copiedFileBytes = $sourceFs->fileSize($cleanSource);
                            } catch (Throwable) {
                                $copiedFileBytes = null;
                            }
                        }
                        if ($this->requiresQuotaCheck($profile)) {
                            $this->quotaChecker?->assertHasQuota($profile, $targetVolume->name, $copiedFileBytes ?? 0);
                        }
                    }
                }

                try {
                    $childPaths = $this->transferItem(
                        $sourceFs,
                        $targetFs,
                        $cleanSource,
                        $targetPath,
                        $isFolder,
                        $isCopy,
                        $sameVolume,
                        $sourceVolume->isLocalFilesystem(),
                        $targetVolume->isLocalFilesystem(),
                        $profile,
                        $permission,
                        $sourceVolume->name,
                        $targetVolume->name,
                        $sourceVolume,
                        $preScannedPlanned,
                    );
                } catch (Throwable $e) {
                    if ($isCopy || !$sameVolume || ($isFolder && !$sourceVolume->isLocalFilesystem())) {
                        $this->quotaChecker?->invalidateQuotaCache($profile, $targetVolume->name);
                    }
                    if (!$isCopy && !$sameVolume) {
                        $this->quotaChecker?->invalidateQuotaCache($profile, $sourceVolume->name);
                    }

                    throw $e;
                }

                if ($isCopy || !$sameVolume) {
                    if (!$isFolder && $copiedFileBytes !== null) {
                        $this->quotaChecker?->adjustCachedUsedBytes($profile, $targetVolume->name, $copiedFileBytes, $dstCanonical);
                    } else {
                        $this->quotaChecker?->invalidateQuotaCache($profile, $targetVolume->name);
                    }
                }
            } finally {
                $this->releaseCloudReservation($cloudReservation);
            }
        };

        if ($needsWriteLock) {
            $this->quotaChecker->withQuotaLock($profile, $targetVolume->name, $executeTransfer, true, $context['cleanTargetDir']);
        } else {
            $executeTransfer();
        }

        // Update source-volume quota cache strictly AFTER releasing the target-volume quota lock to prevent
        // AB-BA OS flock deadlocks when concurrent cross-volume moves run in opposite directions (A->B and B->A).
        if (!$isCopy && !$sameVolume) {
            if (!$isFolder && $copiedFileBytes !== null) {
                $this->quotaChecker?->adjustCachedUsedBytes($profile, $sourceVolume->name, -$copiedFileBytes, $srcCanonical);
            } else {
                $this->quotaChecker?->invalidateQuotaCache($profile, $sourceVolume->name);
            }
        }

        $this->eventDispatcher->dispatch(new ItemMovedEvent($profile, $sourceVolume, $cleanSource, $srcCanonical, $targetVolume, $targetPath, $dstCanonical, $isFolder, $isCopy, $childPaths, $isFolder));

        return $targetPath;
    }

    /**
     * Pre-validates and transfers a batch of paths in a single validation pass (eliminating 2-3x redundant
     * existence checks per item) and accelerates same-bucket S3 file moves/copies with parallel `CopyObject`
     * + batch `DeleteObjects`.
     *
     * @param list<string> $sourcePaths
     */
    public function moveOrCopyBatch(
        ProfileConfig $profile,
        array $sourcePaths,
        string $targetDirectory,
        bool $isCopy = false,
        ?string $sourceVolumeName = null,
        ?string $targetVolumeName = null,
        ?AssetUsageGuardService $usageGuard = null,
    ): void {
        if ($sourcePaths === []) {
            return;
        }

        $initialSourceVolume = $this->volumeRegistry->getVolumeForProfile($profile, $sourceVolumeName);
        $caseInsensitiveSource = $initialSourceVolume->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin');
        $sourcePaths = $this->deduplicateAndPruneBatchPaths($sourcePaths, $caseInsensitiveSource);
        if ($sourcePaths === []) {
            return;
        }

        if (count($sourcePaths) === 1 && $usageGuard === null) {
            $this->moveOrCopy($profile, $sourcePaths[0], $targetDirectory, $isCopy, $sourceVolumeName, $targetVolumeName);

            return;
        }

        $context = $this->resolveTransferContext($profile, $targetDirectory, $isCopy, $sourceVolumeName, $targetVolumeName);
        $this->assertTargetTransferPermissions(
            $profile,
            $context['targetVolume'],
            $context['cleanTargetDir'],
            $context['permission'],
            $isCopy || !$context['sameVolume'],
        );
        $this->assertTargetDirectoryAccessible($profile, $context['targetVolume'], $context['targetFs'], $context['cleanTargetDir']);

        $needsQuotaCheck = ($isCopy || !$context['sameVolume']) && $this->requiresQuotaCheck($profile);
        $sourcePaths = $this->assertTransferBatchAuthorized($profile, $context, $sourcePaths, $isCopy);
        $seenTargets = [];
        $caseInsensitiveTarget = $context['targetVolume']->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin');
        $existingTargetSnapshot = (count($sourcePaths) >= 2 && !$context['targetVolume']->isLocalFilesystem())
            ? $this->snapshotDirectoryChildren($context['targetFs'], $context['cleanTargetDir'])
            : null;
        $prefetchedSourceHeads = $this->prefetchBatchS3Heads($context['sourceVolume'], $context['sourceFs'], $sourcePaths);
        $validatedItems = [];

        foreach ($sourcePaths as $sourcePath) {
            $candidate = $this->validateTransferCandidate($profile, $context, $sourcePath, $isCopy, $usageGuard, $existingTargetSnapshot, $prefetchedSourceHeads, true);
            if ($candidate['noOp']) {
                continue;
            }

            $targetKey = $caseInsensitiveTarget ? PathNormalizer::foldCaseInsensitivePath($candidate['targetPath']) : $candidate['targetPath'];
            if (isset($seenTargets[$targetKey])) {
                $basename = PathNormalizer::basenameUtf8($candidate['targetPath']);

                throw new FileManagerException(sprintf('Target "%s" already exists in destination.', $basename), 'errors.target_exists', ['%name%' => $basename]);
            }
            $seenTargets[$targetKey] = true;

            $candidate['planned'] = null;
            $candidate['childPaths'] = [];
            $validatedItems[] = $candidate;
        }

        if ($validatedItems === []) {
            return;
        }

        $sourceVolume = $context['sourceVolume'];
        $targetVolume = $context['targetVolume'];
        $sourceFs = $context['sourceFs'];
        $targetFs = $context['targetFs'];
        $sameVolume = $context['sameVolume'];
        $permission = $context['permission'];

        /** @var list<array{cleanSource: string, targetPath: string, isFolder: bool, childPaths: list<string>}> $completedItems */
        $completedItems = [];
        $executeBatch = function () use (
            $profile,
            $sourceVolume,
            $targetVolume,
            $sourceFs,
            $targetFs,
            $sameVolume,
            $permission,
            $isCopy,
            $needsQuotaCheck,
            $validatedItems,
            &$completedItems,
        ): void {
            $totalTransferBytes = 0;
            foreach ($validatedItems as $idx => $item) {
                $folderBytes = null;
                if ($item['isFolder']) {
                    $scan = $this->validateDirectoryContentsForMove(
                        $sourceFs,
                        $item['cleanSource'],
                        $profile,
                        $permission,
                        $sourceVolume->name,
                        $item['targetPath'],
                        !$isCopy,
                        $targetVolume->name,
                    );
                    $folderBytes = $scan['totalBytes'];
                    $validatedItems[$idx]['planned'] = $scan['planned'];
                    $validatedItems[$idx]['childPaths'] = $scan['childPaths'];
                }

                if ($needsQuotaCheck) {
                    $transferItemBytes = max(0, $folderBytes ?? $item['size'] ?? $this->measureTransferBytes(
                        $sourceFs,
                        $item['cleanSource'],
                        false,
                    ));
                    $totalTransferBytes = ($transferItemBytes > PHP_INT_MAX - $totalTransferBytes)
                        ? PHP_INT_MAX
                        : ($totalTransferBytes + $transferItemBytes);
                }
            }

            if ($needsQuotaCheck) {
                $this->quotaChecker?->assertHasQuota($profile, $targetVolume->name, $totalTransferBytes);
            }

            $batchFailed = false;
            try {
                $this->executeValidatedBatchTransfers(
                    $profile,
                    $sourceVolume,
                    $targetVolume,
                    $sourceFs,
                    $targetFs,
                    $sameVolume,
                    $permission,
                    $isCopy,
                    $validatedItems,
                    $completedItems,
                );
            } catch (Throwable $e) {
                $batchFailed = true;

                throw $e;
            } finally {
                if ($isCopy || !$sameVolume || ($batchFailed && !$sourceVolume->isLocalFilesystem())) {
                    $this->quotaChecker?->invalidateQuotaCache($profile, $targetVolume->name);
                }
                if (!$isCopy && !$sameVolume) {
                    $this->quotaChecker?->invalidateQuotaCache($profile, $sourceVolume->name);
                }
            }
        };

        $primaryException = null;
        try {
            if ($this->quotaChecker !== null) {
                $this->quotaChecker->withQuotaLock($profile, $targetVolume->name, $executeBatch, true, $context['cleanTargetDir']);
            } else {
                $executeBatch();
            }
        } catch (Throwable $e) {
            $primaryException = $e;

            throw $e;
        } finally {
            $moveEvents = [];
            foreach ($completedItems as $item) {
                $srcCanonical = $this->pathNormalizer->buildCanonicalKey($sourceVolume, $item['cleanSource'], $profile->basePath);
                $dstCanonical = $this->pathNormalizer->buildCanonicalKey($targetVolume, $item['targetPath'], $profile->basePath);
                $moveEvents[] = new ItemMovedEvent(
                    $profile,
                    $sourceVolume,
                    $item['cleanSource'],
                    $srcCanonical,
                    $targetVolume,
                    $item['targetPath'],
                    $dstCanonical,
                    $item['isFolder'],
                    $isCopy,
                    $item['childPaths'],
                    $item['isFolder'],
                );
            }
            $this->dispatchEventsPreservingPrimary($moveEvents, $primaryException);
        }
    }

    /**
     * @param list<array{
     *     cleanSource: string,
     *     targetPath: string,
     *     isFolder: bool,
     *     noOp: bool,
     *     size: ?int,
     *     planned: list<array{attr: StorageAttributes, src: string, dest: string}>|null,
     *     childPaths: list<string>
     * }> $validatedItems
     * @param list<array{cleanSource: string, targetPath: string, isFolder: bool, childPaths: list<string>}> $completedItems
     */
    private function executeValidatedBatchTransfers(
        ProfileConfig $profile,
        VolumeConfig $sourceVolume,
        VolumeConfig $targetVolume,
        FilesystemOperator $sourceFs,
        FilesystemOperator $targetFs,
        bool $sameVolume,
        string $permission,
        bool $isCopy,
        array $validatedItems,
        array &$completedItems,
    ): void {
        $cleanTargetDir = $validatedItems !== [] ? PathNormalizer::dirnameUtf8($validatedItems[0]['targetPath']) : '';
        $batchReservation = $this->reserveCloudPathsBatchIfRemote(
            $profile,
            $targetVolume,
            $cleanTargetDir,
            $validatedItems,
            $targetFs,
        );

        if ($batchReservation === null) {
            foreach ($validatedItems as $item) {
                $targetPath = $item['targetPath'];
                if ($this->probeFileOrDirectory($targetVolume, $targetFs, $targetPath)['exists']) {
                    throw new FileManagerException(sprintf('Target "%s" already exists in destination.', PathNormalizer::basenameUtf8($targetPath)), 'errors.target_exists', ['%name%' => PathNormalizer::basenameUtf8($targetPath)]);
                }
            }
        }

        try {
            $batchCopied = [];
            $filePairs = [];
            if (
                $sameVolume
                && !$sourceVolume->isLocalFilesystem()
                && $this->storageFactory !== null
                && $this->storageFactory->canRunS3CommandPool($sourceVolume, $sourceFs)
            ) {
                foreach ($validatedItems as $item) {
                    if (!$item['isFolder']) {
                        $filePairs[] = ['src' => $item['cleanSource'], 'dest' => $item['targetPath'], 'size' => $item['size']];
                    }
                }
                if (count($filePairs) >= 2) {
                    $batchCopied = $this->storageFactory->batchCopyS3Objects($sourceVolume, $filePairs, $sourceFs, 6);
                }
            }

            // Finalize batch-copied single files (and batch-delete their sources on move) BEFORE running
            // sequential folder/fallback transfers so a later folder error never leaves duplicated S3 copies
            // or dropped ItemMovedEvent dispatches.
            if ($batchCopied !== []) {
                $this->finalizeBatchCopiedItems($sourceVolume, $sourceFs, $isCopy, $validatedItems, $batchCopied, $completedItems);
            }

            foreach ($validatedItems as $item) {
                $cleanSource = $item['cleanSource'];
                $targetPath = $item['targetPath'];
                $isFolder = $item['isFolder'];

                if (!$isFolder && isset($batchCopied[$cleanSource])) {
                    continue;
                }

                $this->transferItem(
                    $sourceFs,
                    $targetFs,
                    $cleanSource,
                    $targetPath,
                    $isFolder,
                    $isCopy,
                    $sameVolume,
                    $sourceVolume->isLocalFilesystem(),
                    $targetVolume->isLocalFilesystem(),
                    $profile,
                    $permission,
                    $sourceVolume->name,
                    $targetVolume->name,
                    $sourceVolume,
                    $item['planned'],
                );
                $completedItems[] = [
                    'cleanSource' => $cleanSource,
                    'targetPath' => $targetPath,
                    'isFolder' => $isFolder,
                    'childPaths' => $item['childPaths'],
                ];
            }
        } finally {
            $this->releaseCloudReservationsBatch($batchReservation);
        }
    }

    /**
     * @param list<array{
     *     cleanSource: string,
     *     targetPath: string,
     *     isFolder: bool,
     *     noOp: bool,
     *     size: ?int,
     *     planned: list<array{attr: StorageAttributes, src: string, dest: string}>|null,
     *     childPaths: list<string>
     * }> $validatedItems
     * @param array<string, true>                                                                            $batchCopied
     * @param list<array{cleanSource: string, targetPath: string, isFolder: bool, childPaths: list<string>}> $completedItems
     */
    private function finalizeBatchCopiedItems(
        VolumeConfig $sourceVolume,
        FilesystemOperator $sourceFs,
        bool $isCopy,
        array $validatedItems,
        array $batchCopied,
        array &$completedItems,
    ): void {
        $sourcesToBatchDelete = [];
        $batchItemsBySource = [];
        foreach ($validatedItems as $item) {
            $cleanSource = $item['cleanSource'];
            if ($item['isFolder'] || !isset($batchCopied[$cleanSource])) {
                continue;
            }
            if ($isCopy) {
                $completedItems[] = [
                    'cleanSource' => $cleanSource,
                    'targetPath' => $item['targetPath'],
                    'isFolder' => false,
                    'childPaths' => $item['childPaths'],
                ];
            } else {
                $sourcesToBatchDelete[] = $cleanSource;
                $batchItemsBySource[$cleanSource] = $item;
            }
        }

        if ($sourcesToBatchDelete === [] || $this->storageFactory === null) {
            return;
        }

        $deletedSources = [];
        try {
            $deletedMap = count($sourcesToBatchDelete) >= 2
                ? $this->storageFactory->batchDeleteS3Objects($sourceVolume, $sourcesToBatchDelete, $sourceFs)
                : [];
            // Record confirmed batch-deleted sources FIRST so a sequential fallback error never drops events.
            foreach ($sourcesToBatchDelete as $src) {
                if (isset($deletedMap[$src])) {
                    $deletedSources[$src] = true;
                    $it = $batchItemsBySource[$src];
                    $completedItems[] = [
                        'cleanSource' => $src,
                        'targetPath' => $it['targetPath'],
                        'isFolder' => false,
                        'childPaths' => $it['childPaths'],
                    ];
                }
            }
            foreach ($sourcesToBatchDelete as $src) {
                if (isset($deletedMap[$src])) {
                    continue;
                }
                $sourceFs->delete($src);
                $deletedSources[$src] = true;
                $it = $batchItemsBySource[$src];
                $completedItems[] = [
                    'cleanSource' => $src,
                    'targetPath' => $it['targetPath'],
                    'isFolder' => false,
                    'childPaths' => $it['childPaths'],
                ];
            }
        } catch (Throwable $e) {
            $remainingSources = [];
            foreach ($sourcesToBatchDelete as $src) {
                if (!isset($deletedSources[$src]) && isset($batchItemsBySource[$src]['targetPath'])) {
                    $remainingSources[] = $src;
                }
            }
            $probeMap = [];
            if (count($remainingSources) >= 2) {
                try {
                    $probeMap = $this->storageFactory->batchHeadS3Objects($sourceVolume, $remainingSources, $sourceFs);
                } catch (Throwable) {
                    $probeMap = [];
                }
            }
            $orphanTargets = [];
            foreach ($remainingSources as $src) {
                try {
                    $exists = isset($probeMap[$src]['exists'])
                        ? $probeMap[$src]['exists']
                        : $sourceFs->fileExists($src);
                    if ($exists) {
                        $orphanTargets[] = $batchItemsBySource[$src]['targetPath'];
                    } else {
                        $deletedSources[$src] = true;
                        $it = $batchItemsBySource[$src];
                        $completedItems[] = [
                            'cleanSource' => $src,
                            'targetPath' => $it['targetPath'],
                            'isFolder' => false,
                            'childPaths' => $it['childPaths'],
                        ];
                    }
                } catch (Throwable) {
                    // Ambiguous source probe: keep destination copy intact to prevent permanent data loss.
                }
            }
            $this->rollbackOrphanedBatchTargets($sourceVolume, $sourceFs, $orphanTargets);

            throw $e;
        }
    }

    /**
     * @param list<string> $orphanTargets
     */
    private function rollbackOrphanedBatchTargets(VolumeConfig $volume, FilesystemOperator $fs, array $orphanTargets): void
    {
        if ($orphanTargets === [] || $this->storageFactory === null) {
            return;
        }

        try {
            $deleted = count($orphanTargets) >= 2
                ? $this->storageFactory->batchDeleteS3Objects($volume, $orphanTargets, $fs)
                : [];
            foreach ($orphanTargets as $target) {
                if (!isset($deleted[$target])) {
                    try {
                        $fs->delete($target);
                    } catch (Throwable) {
                        // Best-effort orphan target cleanup.
                    }
                }
            }
        } catch (Throwable) {
            // Best-effort orphan target cleanup.
        }
    }

    public function delete(
        ProfileConfig $profile,
        string $path,
        ?string $volumeName = null,
        bool $forcePermanent = false,
        ?string $deletedBy = null,
    ): bool {
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $checkPurgeOnChildren = $forcePermanent && $this->trashManager->isEnabled($profile);
        $validated = $this->validateDeleteCandidate($profile, $volume, $filesystem, $path, $checkPurgeOnChildren);
        $cleanPath = $validated['cleanPath'];
        $isFolder = $validated['isFolder'];

        $useTrash = !$forcePermanent && $this->trashManager->isEnabled($profile);
        $deletedBytes = $validated['totalBytes'];
        if (!$useTrash && $deletedBytes === null && !$isFolder) {
            try {
                $deletedBytes = $filesystem->fileSize($cleanPath);
            } catch (Throwable) {
                $deletedBytes = null;
            }
        }

        $trashCanonical = null;
        if ($useTrash) {
            $trashEntry = $this->trashManager->moveToTrash($profile, $cleanPath, $volume->name, $deletedBy, $validated['totalBytes'], $isFolder, $validated['rawEntries'], $volume, $filesystem);
            $trashCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '__trash_meta__/' . $trashEntry->id, $profile->basePath);
        } elseif ($isFolder) {
            try {
                $filesystem->deleteDirectory($cleanPath);
            } catch (Throwable $e) {
                $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name, $volume);

                throw $e;
            }
        } else {
            $filesystem->delete($cleanPath);
        }

        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        // Soft-delete into same-volume .trash is a 0-byte volume delta (FIFO evictions dispatch TrashPurgedEvent
        // separately); permanent delete subtracts exact known bytes in O(1).
        if ($useTrash) {
            $this->quotaChecker?->markQuotaAdjusted($canonical, $profile);
        } elseif ($deletedBytes !== null) {
            $this->quotaChecker?->adjustCachedUsedBytes($profile, $volume->name, -$deletedBytes, $canonical);
        }

        $event = $isFolder
            ? new FolderDeletedEvent($profile, $volume, $cleanPath, $canonical, $useTrash, $trashCanonical, $validated['canonicals'], $validated['paths'])
            : new FileDeletedEvent($profile, $volume, $cleanPath, $canonical, $useTrash, $trashCanonical);

        $this->eventDispatcher->dispatch($event);

        return $useTrash;
    }

    /**
     * Convenience facade for host applications to physically delete a file by profile name and
     * volume-relative path (Local or AwsS3/R2 driver-agnostic, honoring `user_scope`).
     */
    public function deleteByProfilePath(
        string $profile,
        string $relativePath,
        ?string $volumeName = null,
        bool $forcePermanent = true,
    ): bool {
        if ($this->rollbackService === null) {
            throw new FileManagerException('UploadRollbackService is required for deleteByProfilePath().', 'errors.action_failed');
        }

        return $this->rollbackService->deleteByProfilePath($profile, $relativePath, $volumeName, $forcePermanent);
    }

    /**
     * Pre-validates and deletes a batch of paths in a single validation pass (eliminating duplicate
     * existence checks per item) and uses AWS S3 `DeleteObjects` batching for permanent multi-file cloud deletes.
     *
     * @param list<string> $paths
     */
    public function deleteBatch(
        ProfileConfig $profile,
        array $paths,
        ?string $volumeName = null,
        bool $forcePermanent = false,
        ?string $deletedBy = null,
        ?AssetUsageGuardService $usageGuard = null,
    ): bool {
        if ($paths === []) {
            return false;
        }

        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $caseInsensitive = $volume->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin');
        $paths = $this->deduplicateAndPruneBatchPaths($paths, $caseInsensitive);
        if ($paths === []) {
            return false;
        }

        if (count($paths) === 1 && $usageGuard === null) {
            return $this->delete($profile, $paths[0], $volumeName, $forcePermanent, $deletedBy);
        }

        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $useTrash = !$forcePermanent && $this->trashManager->isEnabled($profile);
        $checkPurgeOnChildren = $forcePermanent && $this->trashManager->isEnabled($profile);

        $prefetchedHeads = ($paths = $this->assertDeleteBatchAuthorized($profile, $volume, $paths, $checkPurgeOnChildren)) !== []
            ? $this->prefetchBatchS3Heads($volume, $filesystem, $paths)
            : [];

        $validatedItems = [];
        $totalTrashBytes = 0;
        $maxSingleItemBytes = 0;
        foreach ($paths as $path) {
            $validated = $this->validateDeleteCandidate($profile, $volume, $filesystem, $path, $checkPurgeOnChildren, $usageGuard, $prefetchedHeads, true);
            if ($useTrash) {
                $itemBytes = max(0, $validated['totalBytes'] ?? $this->measureTransferBytes($filesystem, $validated['cleanPath'], false));
                $validated['totalBytes'] = $itemBytes;
                $totalTrashBytes = ($itemBytes > PHP_INT_MAX - $totalTrashBytes) ? PHP_INT_MAX : ($totalTrashBytes + $itemBytes);
                if ($itemBytes > $maxSingleItemBytes) {
                    $maxSingleItemBytes = $itemBytes;
                }
            }
            $validatedItems[] = $validated;
        }

        if ($useTrash) {
            /** @var array<string, TrashEntry> $completedEntries */
            $completedEntries = [];
            /** @var array<string, array{cleanPath: string, isFolder: bool, canonicals: list<string>, paths: list<string>, totalBytes: ?int, rawEntries: list<array{attr: StorageAttributes, path: string}>|null}> $validatedByPath */
            $validatedByPath = [];
            foreach ($validatedItems as $validated) {
                $validatedByPath[$validated['cleanPath']] = $validated;
            }
            /** @var array<string, true> $dispatchedPaths */
            $dispatchedPaths = [];
            $dispatchCompleted = function (?Throwable $primary) use ($profile, $volume, &$completedEntries, $validatedByPath, &$dispatchedPaths): void {
                $events = [];
                foreach ($completedEntries as $cleanPath => $trashEntry) {
                    $cleanPathStr = (string) $cleanPath;
                    if (isset($dispatchedPaths[$cleanPathStr]) || !isset($validatedByPath[$cleanPathStr])) {
                        continue;
                    }
                    $validated = $validatedByPath[$cleanPathStr];
                    $dispatchedPaths[$cleanPathStr] = true;
                    $trashCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '__trash_meta__/' . $trashEntry->id, $profile->basePath);
                    $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPathStr, $profile->basePath);
                    $this->quotaChecker?->markQuotaAdjusted($canonical, $profile);
                    $events[] = $validated['isFolder']
                        ? new FolderDeletedEvent($profile, $volume, $cleanPathStr, $canonical, true, $trashCanonical, $validated['canonicals'], $validated['paths'])
                        : new FileDeletedEvent($profile, $volume, $cleanPathStr, $canonical, true, $trashCanonical);
                }
                $this->dispatchEventsPreservingPrimary($events, $primary);
            };

            // Acquire the per-volume trash lock ONCE for the entire batch (keeping bulkBatchTrashCache intact),
            // and dispatch Symfony events AFTER releasing the OS lock so listeners cannot deadlock.
            $primaryException = null;
            try {
                return $this->trashManager->withLockedBulkTrashBatch($profile, $volume, function () use ($profile, $volume, $filesystem, $validatedItems, $totalTrashBytes, $maxSingleItemBytes, $deletedBy, &$completedEntries): bool {
                    $this->trashManager->assertBatchCanMoveToTrash($profile, $volume->name, $totalTrashBytes, $maxSingleItemBytes);
                    if (count($validatedItems) >= 2) {
                        $batchPayload = [];
                        foreach ($validatedItems as $validated) {
                            $batchPayload[] = [
                                'cleanPath' => $validated['cleanPath'],
                                'isFolder' => $validated['isFolder'],
                                'totalBytes' => $validated['totalBytes'] ?? 0,
                                'preScannedEntries' => $validated['rawEntries'],
                            ];
                        }
                        $this->trashManager->moveBatchToTrash($profile, $batchPayload, $volume->name, $deletedBy, $completedEntries, $volume, $filesystem);
                    }
                    foreach ($validatedItems as $validated) {
                        $cleanPath = $validated['cleanPath'];
                        if (!isset($completedEntries[$cleanPath])) {
                            $completedEntries[$cleanPath] = $this->trashManager->moveToTrash($profile, $cleanPath, $volume->name, $deletedBy, $validated['totalBytes'], $validated['isFolder'], $validated['rawEntries'], $volume, $filesystem);
                        }
                    }

                    return true;
                });
            } catch (Throwable $e) {
                $primaryException = $e;

                throw $e;
            } finally {
                $dispatchCompleted($primaryException);
            }
        }

        $this->executePermanentBatchDelete($profile, $volume, $filesystem, $validatedItems);

        return false;
    }

    /**
     * @param list<array{cleanPath: string, isFolder: bool, canonicals: list<string>, paths: list<string>, totalBytes: ?int, rawEntries?: list<array{attr: StorageAttributes, path: string}>|null}> $validatedItems
     */
    private function executePermanentBatchDelete(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        array $validatedItems,
    ): void {
        $singleFilePaths = [];
        foreach ($validatedItems as $validated) {
            if (!$validated['isFolder']) {
                $singleFilePaths[] = $validated['cleanPath'];
            }
        }

        $batchDeleted = [];
        if (
            count($singleFilePaths) >= 2
            && $this->storageFactory !== null
            && $this->storageFactory->canRunS3CommandPool($volume, $filesystem)
        ) {
            $batchDeleted = $this->storageFactory->batchDeleteS3Objects($volume, $singleFilePaths, $filesystem);
        }

        $totalBatchDeletedBytes = 0;
        $allBatchBytesKnown = true;
        $batchCanonicals = [];
        $pendingEvents = [];

        $recordDeleted = function (array $validated, ?int $deletedBytes) use (
            $profile,
            $volume,
            &$totalBatchDeletedBytes,
            &$allBatchBytesKnown,
            &$batchCanonicals,
            &$pendingEvents,
        ): void {
            $cleanPath = $validated['cleanPath'];
            $isFolder = $validated['isFolder'];
            $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
            if ($deletedBytes === null) {
                $allBatchBytesKnown = false;
            } else {
                $safeDeletedBytes = max(0, $deletedBytes);
                $totalBatchDeletedBytes = ($safeDeletedBytes > PHP_INT_MAX - $totalBatchDeletedBytes)
                    ? PHP_INT_MAX
                    : ($totalBatchDeletedBytes + $safeDeletedBytes);
                $batchCanonicals[] = $canonical;
            }

            $pendingEvents[] = $isFolder
                ? new FolderDeletedEvent($profile, $volume, $cleanPath, $canonical, false, null, $validated['canonicals'], $validated['paths'])
                : new FileDeletedEvent($profile, $volume, $cleanPath, $canonical, false, null);
        };

        // Record EVERY object already deleted by batchDeleteS3Objects() BEFORE sequential fallbacks so
        // an exception during a folder/fallback delete never skips events or leaves quota/dir caches stale.
        foreach ($validatedItems as $validated) {
            if (!$validated['isFolder'] && isset($batchDeleted[$validated['cleanPath']])) {
                $recordDeleted($validated, $validated['totalBytes']);
            }
        }

        $primaryException = null;
        try {
            foreach ($validatedItems as $validated) {
                $cleanPath = $validated['cleanPath'];
                $isFolder = $validated['isFolder'];
                if (!$isFolder && isset($batchDeleted[$cleanPath])) {
                    continue;
                }
                $deletedBytes = $validated['totalBytes'];
                if (!$isFolder && $deletedBytes === null) {
                    try {
                        $deletedBytes = $filesystem->fileSize($cleanPath);
                    } catch (Throwable) {
                        $deletedBytes = null;
                    }
                }

                if ($isFolder) {
                    $filesystem->deleteDirectory($cleanPath);
                } else {
                    $filesystem->delete($cleanPath);
                }

                $recordDeleted($validated, $deletedBytes);
            }
        } catch (Throwable $e) {
            $primaryException = $e;
            $allBatchBytesKnown = false;
            $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name);

            throw $e;
        } finally {
            if ($allBatchBytesKnown && $batchCanonicals !== []) {
                $adjusted = $this->quotaChecker?->adjustCachedUsedBytes($profile, $volume->name, -$totalBatchDeletedBytes, $batchCanonicals[0]) ?? false;
                if ($adjusted) {
                    for ($i = 1, $count = count($batchCanonicals); $i < $count; ++$i) {
                        $this->quotaChecker?->markQuotaAdjusted($batchCanonicals[$i]);
                    }
                }
            }

            $this->dispatchEventsPreservingPrimary($pendingEvents, $primaryException);
        }
    }

    /**
     * @param list<object> $events
     */
    private function dispatchEventsPreservingPrimary(array $events, ?Throwable $primary): void
    {
        $secondary = null;
        foreach ($events as $event) {
            try {
                $this->eventDispatcher->dispatch($event);
            } catch (Throwable $e) {
                if ($primary === null && $secondary === null) {
                    $secondary = $e;
                }
            }
        }

        if ($primary === null && $secondary !== null) {
            throw $secondary;
        }
    }

    /**
     * Normalizes, deduplicates, and prunes descendant paths covered by an ancestor directory in the same batch.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function deduplicateAndPruneBatchPaths(array $paths, bool $caseInsensitive = false): array
    {
        $unique = [];
        foreach ($paths as $rawPath) {
            $clean = $this->pathNormalizer->normalize($rawPath);
            $dedupKey = $caseInsensitive ? mb_strtolower($clean, 'UTF-8') : $clean;
            $unique[$dedupKey] ??= $clean;
        }
        $list = array_values($unique);
        if (count($list) <= 1) {
            return $list;
        }
        usort($list, static fn (string $a, string $b): int => (substr_count($a, '/') <=> substr_count($b, '/')) ?: (strlen($a) <=> strlen($b)));
        $pruned = [];
        $prunedKeySet = [];
        foreach ($list as $candidate) {
            $candidateKey = $caseInsensitive ? mb_strtolower($candidate, 'UTF-8') : $candidate;
            $covered = false;
            $cursor = $candidateKey;
            while (($pos = strrpos($cursor, '/')) !== false) {
                $cursor = substr($cursor, 0, $pos);
                if ($cursor !== '' && isset($prunedKeySet[$cursor])) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $pruned[] = $candidate;
                if ($candidateKey !== '') {
                    $prunedKeySet[$candidateKey] = true;
                }
            }
        }

        return $pruned;
    }

    public function updateFolderAppearance(
        ProfileConfig $profile,
        string $folderPath,
        ?string $color,
        ?string $icon,
        ?bool $pinned = null,
        ?string $volumeName = null,
        bool $iconExplicit = false,
    ): FolderMetadata {
        $this->assertMetadataEnabled($profile);
        $cleanPath = $this->pathNormalizer->normalize($folderPath);
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::EDIT_METADATA, $cleanPath, $volume->name);
        $this->assertFolderExists($profile, $volume->name, $cleanPath, $snapshotDate);

        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $existing = $this->metadataStorage->get($canonical);
        $resolvedIcon = $iconExplicit ? $icon : ($icon ?? $existing->icon);
        $updated = FolderMetadata::fromArray([
            'color' => $color,
            'icon' => $resolvedIcon,
            'pinned' => $pinned ?? $existing->pinned,
            'alt' => $existing->alt,
            'title' => $existing->title,
            'caption' => $existing->caption,
            'tags' => $existing->tags,
            'focalPoint' => $existing->focalPoint,
        ]);
        $this->metadataStorage->save($canonical, $updated);

        return $updated;
    }

    public function toggleFolderPin(
        ProfileConfig $profile,
        string $folderPath,
        ?string $volumeName = null,
    ): bool {
        $this->assertMetadataEnabled($profile);
        $cleanPath = $this->pathNormalizer->normalize($folderPath);
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::EDIT_METADATA, $cleanPath, $volume->name);
        $this->assertFolderExists($profile, $volume->name, $cleanPath, $snapshotDate);

        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $existing = $this->metadataStorage->get($canonical);
        $nextPinned = !$existing->pinned;
        $this->metadataStorage->save($canonical, new FolderMetadata(
            color: $existing->color,
            icon: $existing->icon,
            pinned: $nextPinned,
            alt: $existing->alt,
            title: $existing->title,
            caption: $existing->caption,
            tags: $existing->tags,
            focalPoint: $existing->focalPoint,
        ));

        return $nextPinned;
    }

    /**
     * @param list<string>                   $tags
     * @param array{x: float, y: float}|null $focalPoint
     */
    public function updateFileMetadata(
        ProfileConfig $profile,
        string $filePath,
        ?string $alt,
        ?string $title,
        ?string $caption,
        array $tags,
        ?array $focalPoint,
        ?string $volumeName = null,
    ): FolderMetadata {
        $this->assertMetadataEnabled($profile);
        $cleanPath = $this->pathNormalizer->normalize($filePath);
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::EDIT_METADATA, $cleanPath, $volume->name);

        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        if ($cleanPath === '' || !$filesystem->fileExists($cleanPath)) {
            throw new FileManagerException(sprintf('Item "%s" does not exist.', $cleanPath), 'errors.item_not_found', ['%path%' => $cleanPath]);
        }

        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $existing = $this->metadataStorage->get($canonical);

        $updated = FolderMetadata::fromArray([
            'color' => $existing->color,
            'icon' => $existing->icon,
            'pinned' => $existing->pinned,
            'alt' => $alt,
            'title' => $title,
            'caption' => $caption,
            'tags' => $tags,
            'focalPoint' => $focalPoint,
        ]);

        $this->metadataStorage->save($canonical, $updated);

        return $updated;
    }

    private function assertMetadataEnabled(ProfileConfig $profile): void
    {
        if (!$profile->isMetadataEnabled()) {
            throw new AccessDeniedException('Metadata editing is disabled for this profile.', 'errors.access_denied');
        }
    }

    private function assertFolderExists(ProfileConfig $profile, string $volumeName, string $cleanPath, ?DateTimeImmutable $snapshotDate = null): void
    {
        if ($cleanPath === '') {
            return;
        }

        $filesystem = $snapshotDate !== null
            ? $this->volumeRegistry->getFilesystemWithContext($profile, $volumeName, $snapshotDate)
            : $this->volumeRegistry->getFilesystem($profile, $volumeName);
        if (!$filesystem->directoryExists($cleanPath)) {
            throw new FileManagerException(sprintf('Item "%s" does not exist.', $cleanPath), 'errors.item_not_found', ['%path%' => $cleanPath]);
        }
    }

    /**
     * Prevents Stored XSS and upload_allow/upload_deny bypasses when `naming.allow_extension_change: true`
     * allows renaming or cloning a file into a different extension (especially `.svg`).
     */
    private function validateExtensionChangeSecurity(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        string $sourcePath,
        string $targetPath,
    ): ?string {
        $oldExt = PathNormalizer::extensionUtf8($sourcePath);
        if ($oldExt === '') {
            $oldExt = FileSecurityGuard::isSvgFilename($sourcePath)
                ? 'svg'
                : FileSecurityGuard::resolveLeadingDotExtension($sourcePath);
        }
        $newExt = PathNormalizer::extensionUtf8($targetPath);
        if ($newExt === '') {
            $newExt = FileSecurityGuard::isSvgFilename($targetPath)
                ? 'svg'
                : FileSecurityGuard::resolveLeadingDotExtension($targetPath);
        }
        $isCaseOnlySvgRename = $newExt === 'svg' && $oldExt === 'svg' && substr($sourcePath, -4) !== substr($targetPath, -4);
        if ($oldExt === $newExt && !$isCaseOnlySvgRename) {
            return null;
        }

        $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($targetPath));

        $candidateMimes = $newExt !== '' ? MimeTypes::getDefault()->getMimeTypes($newExt) : [];
        $targetMime = strtolower($candidateMimes[0] ?? ($newExt === 'svg' ? 'image/svg+xml' : 'application/octet-stream'));

        $actualMime = $this->sniffFlysystemMimeType($filesystem, $sourcePath);
        $this->fileSecurityGuard->assertMimeMatchesExtension($targetPath, $actualMime);

        if ($newExt === 'svg') {
            $actualMime = 'image/svg+xml';
        }

        if ($actualMime !== '' && $this->fileSecurityGuard->matchesMimeList($actualMime, $profile->uploadDeny)) {
            throw new UploadValidationException(sprintf('MIME type "%s" is denied by upload_deny policy.', $actualMime), 'errors.upload_mime_denied', ['%mime%' => $actualMime]);
        }
        $fallbackProbeMime = $actualMime !== '' ? $actualMime : ($targetMime !== '' ? $targetMime : 'application/octet-stream');
        if ($actualMime === '' && $this->fileSecurityGuard->matchesMimeList($targetMime, $profile->uploadDeny)) {
            throw new UploadValidationException(sprintf('MIME type "%s" is denied by upload_deny policy.', $targetMime), 'errors.upload_mime_denied', ['%mime%' => $targetMime]);
        }
        $this->fileSecurityGuard->assertNotDeniedByExtensionFallback($targetPath, $fallbackProbeMime, $profile);

        if ($profile->uploadAllow !== []) {
            $this->assertExtensionChangeUploadAllow($profile, $targetPath, $actualMime, $candidateMimes, $targetMime);
        }

        if ($newExt === 'svg') {
            if ($filesystem->fileSize($sourcePath) > SvgSanitizer::MAX_SVG_BYTES) {
                throw new UploadValidationException('Invalid or unsafe SVG file rejected.', 'errors.svg_invalid');
            }
            $raw = $filesystem->read($sourcePath);
            if (($profile->security['sanitize_svg'] ?? true) === true) {
                $sanitized = $this->svgSanitizer->sanitize($raw);
                if ($sanitized === '') {
                    throw new UploadValidationException('Invalid or unsafe SVG file rejected.', 'errors.svg_invalid');
                }

                return $sanitized;
            }
            if (SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype($raw)) {
                throw new UploadValidationException('Invalid or unsafe SVG file rejected.', 'errors.svg_invalid');
            }
        }

        return null;
    }

    /**
     * @param array<int|string, string> $candidateMimes
     */
    private function assertExtensionChangeUploadAllow(
        ProfileConfig $profile,
        string $targetPath,
        string $actualMime,
        array $candidateMimes,
        string $targetMime,
    ): void {
        if ($actualMime !== '') {
            $allowed = $this->fileSecurityGuard->matchesMimeList($actualMime, $profile->uploadAllow)
                || $this->fileSecurityGuard->isZipContainerFallbackAllowed($targetPath, $actualMime, $profile);
            if (!$allowed) {
                throw new UploadValidationException(sprintf('MIME type "%s" is not in upload_allow list.', $actualMime), 'errors.upload_mime_not_allowed', ['%mime%' => $actualMime]);
            }

            return;
        }

        $candidates = $candidateMimes !== [] ? $candidateMimes : [$targetMime];
        foreach ($candidates as $rawCandidate) {
            $cleanCandidate = strtolower(trim(explode(';', $rawCandidate, 2)[0]));
            if ($cleanCandidate !== '' && $this->fileSecurityGuard->matchesMimeList($cleanCandidate, $profile->uploadAllow)) {
                return;
            }
        }

        throw new UploadValidationException(sprintf('MIME type "%s" is not in upload_allow list.', $targetMime), 'errors.upload_mime_not_allowed', ['%mime%' => $targetMime]);
    }

    private function sniffFlysystemMimeType(FilesystemOperator $filesystem, string $sourcePath): string
    {
        try {
            $stream = $filesystem->readStream($sourcePath);
            if (is_resource($stream)) {
                $header = '';
                try {
                    while (!feof($stream) && strlen($header) < 262144) {
                        $chunk = fread($stream, min(8192, 262144 - strlen($header)));
                        if (!is_string($chunk) || $chunk === '') {
                            break;
                        }
                        $header .= $chunk;
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                if ($header !== '' && class_exists(finfo::class)) {
                    $finfo = new finfo(\FILEINFO_MIME_TYPE);
                    $detected = $finfo->buffer($header);
                    if (is_string($detected) && $detected !== '') {
                        $clean = strtolower(trim(explode(';', $detected, 2)[0]));
                        if (
                            $clean === 'image/svg'
                            || (in_array($clean, ['text/plain', 'text/xml', 'application/xml', 'application/octet-stream'], true) && FileSecurityGuard::looksLikeSvgBuffer($header))
                        ) {
                            return 'image/svg+xml';
                        }

                        return $clean;
                    }
                }
            }
        } catch (Throwable) {
            // Fall through to adapter metadata lookup.
        }

        try {
            $fallback = strtolower(trim(explode(';', $filesystem->mimeType($sourcePath), 2)[0]));

            return $fallback === 'image/svg' ? 'image/svg+xml' : $fallback;
        } catch (Throwable) {
            return '';
        }
    }

    private function isSameLocalInodeRename(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanPath,
        string $newPath,
    ): bool {
        if (PathNormalizer::foldCaseInsensitivePath($cleanPath) !== PathNormalizer::foldCaseInsensitivePath($newPath)) {
            return false;
        }

        if (!$volume->isLocalFilesystem() || $volume->path === null || $volume->path === '') {
            return false;
        }

        if (!$filesystem->fileExists($newPath) && !$filesystem->directoryExists($newPath)) {
            return false;
        }

        $root = rtrim($volume->path, '/\\');
        $absOld = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanPath);
        $absNew = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $newPath);

        $realOld = @realpath($absOld);
        $realNew = @realpath($absNew);
        if (is_string($realOld) && is_string($realNew) && $realOld === $realNew) {
            return true;
        }

        $statOld = @stat($absOld);
        $statNew = @stat($absNew);

        return is_array($statOld)
            && is_array($statNew)
            && $statOld['dev'] === $statNew['dev']
            && $statOld['ino'] !== 0
            && $statOld['ino'] === $statNew['ino'];
    }

    /**
     * Validates descendant delete permissions and hidden-file rules while accumulating raster thumbnail keys,
     * exact cumulative byte size, and raw cloud entries in a single recursive traversal (zero duplicate S3 listContents scans).
     *
     * @return array{canonicals: list<string>, paths: list<string>, totalBytes: int, rawEntries: list<array{attr: StorageAttributes, path: string}>|null}
     */
    private function validateDirectoryContentsForDelete(
        FilesystemOperator $filesystem,
        string $folderPath,
        ProfileConfig $profile,
        VolumeConfig $volume,
        bool $checkPurge,
    ): array {
        $count = 0;
        $canonicals = [];
        $paths = [];
        $totalBytes = 0;
        $collectRaw = !$volume->isLocalFilesystem();
        $rawEntries = $collectRaw ? [] : null;
        $rootPrefix = $this->pathNormalizer->resolveRootPrefix($volume, $profile->basePath);

        foreach ($filesystem->listContents($folderPath, true) as $attr) {
            ++$count;
            if ($count > self::MAX_RECURSIVE_COPY_ITEMS) {
                throw new FileManagerException(sprintf('Folder exceeds maximum copy item limit (%d).', self::MAX_RECURSIVE_COPY_ITEMS), 'errors.copy_limit_exceeded', ['%max%' => self::MAX_RECURSIVE_COPY_ITEMS]);
            }

            $cleanItem = $this->pathNormalizer->normalize($attr->path());
            if ($this->fileSecurityGuard->isPathIgnored($cleanItem, $profile)) {
                throw new AccessDeniedException('Folder contains protected or hidden items that cannot be deleted.', 'errors.access_denied');
            }

            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanItem, $volume->name);
            $this->assertGranted($profile, FileManagerPermissions::DELETE, $cleanItem, $volume->name);
            if ($checkPurge) {
                $this->assertGranted($profile, FileManagerPermissions::TRASH_PURGE, $cleanItem, $volume->name);
            }

            if ($collectRaw) {
                $rawEntries[] = ['attr' => $attr, 'path' => $cleanItem];
            }

            if ($attr instanceof FileAttributes) {
                $itemBytes = max(0, (int) ($attr->fileSize() ?? 0));
                $totalBytes = ($itemBytes > PHP_INT_MAX - $totalBytes) ? PHP_INT_MAX : ($totalBytes + $itemBytes);
                $ext = PathNormalizer::extensionUtf8($cleanItem);
                if (in_array($ext, FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS, true)) {
                    $canonicals[] = PathNormalizer::joinCanonicalRoot($rootPrefix, $cleanItem);
                    $paths[] = $cleanItem;
                }
            }
        }

        return [
            'canonicals' => $canonicals,
            'paths' => $paths,
            'totalBytes' => $totalBytes,
            'rawEntries' => $rawEntries,
        ];
    }

    private function performCaseOnlyLocalRename(FilesystemOperator $filesystem, string $cleanPath, string $newPath): void
    {
        $dir = PathNormalizer::dirnameUtf8($cleanPath);
        $tempPath = ($dir !== '' ? $dir . '/' : '') . '.__ren_' . bin2hex(random_bytes(8));
        $filesystem->move($cleanPath, $tempPath);
        try {
            $filesystem->move($tempPath, $newPath);
        } catch (Throwable $e) {
            try {
                $filesystem->move($tempPath, $cleanPath);
            } catch (Throwable) {
                // Best-effort rollback on case-only rename failure.
            }
            throw $e;
        }
    }

    private function assertGranted(
        ProfileConfig $profile,
        string $attribute,
        string $path,
        ?string $volumeName = null,
        ?string $targetPath = null,
    ): void {
        $this->authorizer->assertPathAndAncestorsGranted($profile, $attribute, $path, $volumeName, $targetPath);
    }

    /**
     * @param list<array{attr: StorageAttributes, src: string, dest: string}>|null $preScannedPlanned
     *
     * @return list<string> target child paths when transferring a folder
     */
    private function transferItem(
        FilesystemOperator $sourceFs,
        FilesystemOperator $targetFs,
        string $sourcePath,
        string $targetPath,
        bool $isFolder,
        bool $isCopy,
        bool $sameVolume,
        bool $canNativeMoveFolder,
        bool $targetIsLocal,
        ProfileConfig $profile,
        string $permission = FileManagerPermissions::COPY,
        string $sourceVolumeName = '',
        ?string $targetVolumeName = null,
        ?VolumeConfig $sourceVolume = null,
        ?array $preScannedPlanned = null,
    ): array {
        if ($sameVolume && !$isCopy && (!$isFolder || $canNativeMoveFolder)) {
            $childPaths = [];
            if ($isFolder) {
                if ($preScannedPlanned !== null) {
                    foreach ($preScannedPlanned as $entry) {
                        $childPaths[] = $entry['dest'];
                    }
                } else {
                    $childPaths = $this->validateDirectoryContentsForMove($sourceFs, $sourcePath, $profile, $permission, $sourceVolumeName, $targetPath)['childPaths'];
                }
            }
            $sourceFs->move($sourcePath, $targetPath);

            return $childPaths;
        }

        if ($sameVolume && !$isFolder) {
            $sourceFs->copy($sourcePath, $targetPath);

            return [];
        }

        $childPaths = [];
        if ($isFolder) {
            $childPaths = $this->copyDirectory($sourceFs, $targetFs, $sourcePath, $targetPath, $profile, $targetIsLocal, $permission, $sourceVolumeName, !$isCopy, $targetVolumeName, $sourceVolume, $preScannedPlanned);
        } else {
            $this->copyStream($sourceFs, $targetFs, $sourcePath, $targetPath);
        }

        if (!$isCopy) {
            $sourceRemovalStarted = false;
            try {
                if ($isFolder) {
                    $sourceRemovalStarted = true;
                    $sourceFs->deleteDirectory($sourcePath);
                } else {
                    $sourceFs->delete($sourcePath);
                }
            } catch (Throwable $e) {
                $safeToRollbackTarget = false;
                if (!$sourceRemovalStarted) {
                    try {
                        $safeToRollbackTarget = $sourceFs->fileExists($sourcePath);
                    } catch (Throwable) {
                        $safeToRollbackTarget = false;
                    }
                }
                if ($safeToRollbackTarget) {
                    try {
                        $targetFs->delete($targetPath);
                    } catch (Throwable) {
                    }
                }

                throw $e;
            }
        }

        return $childPaths;
    }

    /**
     * @return array{
     *     totalBytes: int,
     *     childPaths: list<string>,
     *     planned: list<array{attr: StorageAttributes, src: string, dest: string}>
     * }
     */
    private function validateDirectoryContentsForMove(
        FilesystemOperator $sourceFs,
        string $sourceDir,
        ProfileConfig $profile,
        string $permission,
        string $sourceVolumeName,
        string $targetDir = '',
        bool $strictMove = true,
        ?string $targetVolumeName = null,
    ): array {
        $count = 0;
        $totalBytes = 0;
        $childPaths = [];
        $planned = [];
        $isCrossVolume = $targetVolumeName !== null && $targetVolumeName !== '' && $targetVolumeName !== $sourceVolumeName;

        foreach ($sourceFs->listContents($sourceDir, true) as $attr) {
            ++$count;
            if ($count > self::MAX_RECURSIVE_COPY_ITEMS) {
                throw new FileManagerException(sprintf('Folder exceeds maximum copy item limit (%d).', self::MAX_RECURSIVE_COPY_ITEMS), 'errors.copy_limit_exceeded', ['%max%' => self::MAX_RECURSIVE_COPY_ITEMS]);
            }
            $cleanItem = $this->pathNormalizer->normalize($attr->path());
            if ($this->fileSecurityGuard->isPathIgnored($cleanItem, $profile)) {
                if ($strictMove) {
                    throw new AccessDeniedException('Folder contains protected or hidden items that cannot be moved.', 'errors.access_denied');
                }
                continue;
            }
            $destTarget = null;
            if ($targetDir !== '') {
                $relative = ltrim(substr($cleanItem, strlen($sourceDir)), '/');
                if ($relative === '') {
                    continue;
                }
                $destTarget = $this->pathNormalizer->join($targetDir, $relative);
            }
            $sourceDenied = $sourceVolumeName !== '' && (
                !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanItem, $sourceVolumeName)
                || !$this->authorizer->isPathAndAncestorsGranted($profile, $permission, $cleanItem, $sourceVolumeName, $destTarget)
            );
            $effectiveTargetVolume = ($targetVolumeName !== null && $targetVolumeName !== '') ? $targetVolumeName : $sourceVolumeName;
            $requiresTargetUpload = $isCrossVolume || $permission === FileManagerPermissions::COPY;
            $targetDenied = $destTarget !== null && $effectiveTargetVolume !== '' && (
                !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $destTarget, $effectiveTargetVolume)
                || ($requiresTargetUpload && !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $destTarget, $effectiveTargetVolume))
            );
            if ($sourceDenied || $targetDenied) {
                if ($strictMove) {
                    throw new AccessDeniedException('Access denied.', 'errors.access_denied');
                }
                continue;
            }
            if ($attr instanceof FileAttributes) {
                $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($cleanItem));
                $itemBytes = max(0, (int) ($attr->fileSize() ?? 0));
                $totalBytes = ($itemBytes > PHP_INT_MAX - $totalBytes) ? PHP_INT_MAX : ($totalBytes + $itemBytes);
            } else {
                $this->fileSecurityGuard->assertSafeFolderName(PathNormalizer::basenameUtf8($cleanItem));
            }
            if ($destTarget !== null) {
                $this->fileSecurityGuard->assertAccessiblePath($destTarget, $profile);
                $childPaths[] = $destTarget;
                $planned[] = ['attr' => $attr, 'src' => $cleanItem, 'dest' => $destTarget];
            }
        }

        return [
            'totalBytes' => $totalBytes,
            'childPaths' => $childPaths,
            'planned' => $planned,
        ];
    }

    /**
     * @param list<array{attr: StorageAttributes, src: string, dest: string}>|null $preScannedPlanned
     *
     * @return list<string>
     */
    private function copyDirectory(
        FilesystemOperator $sourceFs,
        FilesystemOperator $targetFs,
        string $sourceDir,
        string $targetDir,
        ProfileConfig $profile,
        bool $targetIsLocal = true,
        string $permission = FileManagerPermissions::COPY,
        string $sourceVolumeName = '',
        bool $strictMove = false,
        ?string $targetVolumeName = null,
        ?VolumeConfig $sourceVolume = null,
        ?array $preScannedPlanned = null,
    ): array {
        if ($preScannedPlanned !== null) {
            $planned = $preScannedPlanned;
        } else {
            $planned = $this->validateDirectoryContentsForMove(
                $sourceFs,
                $sourceDir,
                $profile,
                $permission,
                $sourceVolumeName,
                $targetDir,
                $strictMove,
                $targetVolumeName,
            )['planned'];
        }

        $sameOperator = $sourceFs === $targetFs;
        $batchCopied = [];
        $nonEmptyDestDirs = [];
        if ($sameOperator && !$targetIsLocal && $sourceVolume !== null && $this->storageFactory !== null) {
            $pairs = [];
            foreach ($planned as $entry) {
                if ($entry['attr'] instanceof FileAttributes) {
                    $pairs[] = [
                        'src' => $entry['src'],
                        'dest' => $entry['dest'],
                        'size' => $entry['attr']->fileSize(),
                    ];
                    $cursor = PathNormalizer::dirnameUtf8($entry['dest']);
                    while ($cursor !== '' && !isset($nonEmptyDestDirs[$cursor])) {
                        $nonEmptyDestDirs[$cursor] = true;
                        $next = PathNormalizer::dirnameUtf8($cursor);
                        if ($next === $cursor) {
                            break;
                        }
                        $cursor = $next;
                    }
                }
            }
            $canPoolBatchCopy = count($pairs) >= 2 && $this->storageFactory->canRunS3CommandPool($sourceVolume, $sourceFs);
        } else {
            $pairs = [];
            $canPoolBatchCopy = false;
        }

        $childPaths = [];
        try {
            if ($canPoolBatchCopy) {
                $batchCopied = $this->storageFactory->batchCopyS3Objects($sourceVolume, $pairs, $sourceFs, 6);
            }
            if ($targetIsLocal || !isset($nonEmptyDestDirs[$targetDir])) {
                $this->createDirectoryBestEffort($targetFs, $targetDir, $targetIsLocal);
            }
            foreach ($planned as $entry) {
                $attr = $entry['attr'];
                $childPaths[] = $entry['dest'];
                if ($attr instanceof DirectoryAttributes) {
                    if ($targetIsLocal || !isset($nonEmptyDestDirs[$entry['dest']])) {
                        $this->createDirectoryBestEffort($targetFs, $entry['dest'], $targetIsLocal);
                    }
                } elseif ($attr instanceof FileAttributes) {
                    if (isset($batchCopied[$entry['src']])) {
                        continue;
                    }
                    if ($sameOperator) {
                        $sourceFs->copy($entry['src'], $entry['dest']);
                    } else {
                        $this->copyStream($sourceFs, $targetFs, $entry['src'], $entry['dest']);
                    }
                }
            }
        } catch (Throwable $e) {
            try {
                $targetFs->deleteDirectory($targetDir);
            } catch (Throwable) {
                // Best-effort cleanup of partially written destination directory; source remains intact.
            }

            throw $e;
        }

        return $childPaths;
    }

    /**
     * Prevents recursive mkdir() from silently creating disallowed top-level/intermediate ancestor directories
     * or colliding with an existing file along the parent path.
     */
    private function assertParentFolderCreatable(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        string $cleanParent,
        VolumeConfig $volume,
    ): void {
        $segments = explode('/', $cleanParent);
        $prefixes = [];
        $prefix = '';
        foreach ($segments as $seg) {
            $prefix = $prefix === '' ? $seg : $prefix . '/' . $seg;
            $prefixes[] = $prefix;
        }

        $prefetchedHeads = (!$volume->isLocalFilesystem() && count($prefixes) >= 2)
            ? $this->prefetchBatchS3Heads($volume, $filesystem, $prefixes)
            : [];

        // createFolder() already ran assertPathAndAncestorsGranted(VIEW & CREATE_FOLDER, $cleanParent)
        // for every non-empty ancestor; once root ('') also grants VIEW + CREATE_FOLDER, every possible
        // $nearestExisting is already authorized (even with custom voters), avoiding sequential S3 directoryExists calls.
        $skipDirProbes = $this->authorizer->isGranted($profile, FileManagerPermissions::VIEW, '', $volume->name)
            && $this->authorizer->isGranted($profile, FileManagerPermissions::CREATE_FOLDER, '', $volume->name);

        $nearestExisting = '';
        foreach ($prefixes as $ancPrefix) {
            $head = $prefetchedHeads[$ancPrefix] ?? null;
            $isFile = ($head !== null ? $head['exists'] : $filesystem->fileExists($ancPrefix))
                || $this->isCloudPathReserved($profile, $volume, $ancPrefix);
            if ($isFile) {
                throw new FileManagerException(sprintf('Parent path "%s" is a file.', $ancPrefix), 'errors.invalid_target_directory');
            }
            if (!$skipDirProbes && $filesystem->directoryExists($ancPrefix)) {
                $nearestExisting = $ancPrefix;
            }
        }

        if (!$skipDirProbes && $nearestExisting !== $cleanParent) {
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $nearestExisting, $volume->name);
            $this->assertGranted($profile, FileManagerPermissions::CREATE_FOLDER, $nearestExisting, $volume->name);
        }
    }

    private function createDirectoryBestEffort(FilesystemOperator $fs, string $path, bool $isLocal): void
    {
        if ($isLocal) {
            $fs->createDirectory($path);

            return;
        }

        try {
            $fs->createDirectory($path);
        } catch (FilesystemException) {
            // MIME-restricted cloud buckets (e.g. Supabase Storage) reject 0-byte directory markers;
            // non-empty directories materialize implicitly when child objects are written.
        }
    }

    /**
     * Pre-validates all items of a bulk move or copy batch before mutating any item.
     *
     * @deprecated since 0.3.2, superseded by moveOrCopyBatch() atomic validation.
     *
     * @param list<string> $sourcePaths
     */
    public function preValidateBulkMoveItems(
        ProfileConfig $profile,
        array $sourcePaths,
        string $targetDirectory,
        bool $isCopy = false,
        ?string $sourceVolumeName = null,
        ?string $targetVolumeName = null,
        ?AssetUsageGuardService $usageGuard = null,
    ): void {
        $context = $this->resolveTransferContext($profile, $targetDirectory, $isCopy, $sourceVolumeName, $targetVolumeName);
        $caseInsensitiveSource = $context['sourceVolume']->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin');
        $sourcePaths = $this->deduplicateAndPruneBatchPaths($sourcePaths, $caseInsensitiveSource);
        $this->assertTargetTransferPermissions(
            $profile,
            $context['targetVolume'],
            $context['cleanTargetDir'],
            $context['permission'],
            $isCopy || !$context['sameVolume'],
        );
        $this->assertTargetDirectoryAccessible($profile, $context['targetVolume'], $context['targetFs'], $context['cleanTargetDir']);

        $needsQuotaCheck = ($isCopy || !$context['sameVolume']) && $this->requiresQuotaCheck($profile);
        $sourcePaths = $this->assertTransferBatchAuthorized($profile, $context, $sourcePaths, $isCopy);
        $totalTransferBytes = 0;
        $seenTargets = [];
        $caseInsensitiveTarget = $context['targetVolume']->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin');
        $existingTargetSnapshot = (count($sourcePaths) >= 2 && !$context['targetVolume']->isLocalFilesystem())
            ? $this->snapshotDirectoryChildren($context['targetFs'], $context['cleanTargetDir'])
            : null;
        $prefetchedSourceHeads = $this->prefetchBatchS3Heads($context['sourceVolume'], $context['sourceFs'], $sourcePaths);

        foreach ($sourcePaths as $sourcePath) {
            $candidate = $this->validateTransferCandidate($profile, $context, $sourcePath, $isCopy, $usageGuard, $existingTargetSnapshot, $prefetchedSourceHeads, true);
            if ($candidate['noOp']) {
                continue;
            }

            $targetKey = $caseInsensitiveTarget ? PathNormalizer::foldCaseInsensitivePath($candidate['targetPath']) : $candidate['targetPath'];
            if (isset($seenTargets[$targetKey])) {
                $basename = PathNormalizer::basenameUtf8($candidate['targetPath']);

                throw new FileManagerException(sprintf('Target "%s" already exists in destination.', $basename), 'errors.target_exists', ['%name%' => $basename]);
            }
            $seenTargets[$targetKey] = true;

            $folderBytes = null;
            if ($candidate['isFolder']) {
                $folderBytes = $this->validateDirectoryContentsForMove(
                    $context['sourceFs'],
                    $candidate['cleanSource'],
                    $profile,
                    $context['permission'],
                    $context['sourceVolume']->name,
                    $candidate['targetPath'],
                    !$isCopy,
                    $context['targetVolume']->name,
                )['totalBytes'];
            }

            if ($needsQuotaCheck) {
                $totalTransferBytes += $folderBytes ?? $candidate['size'] ?? $this->measureTransferBytes(
                    $context['sourceFs'],
                    $candidate['cleanSource'],
                    false,
                );
            }
        }

        if ($needsQuotaCheck) {
            $this->quotaChecker?->assertHasQuota($profile, $context['targetVolume']->name, $totalTransferBytes);
        }
    }

    /**
     * Pre-validates all items of a bulk delete batch before deleting or trashing any item.
     * Returns a map of normalized path => isFolder so downstream callers (e.g. Usage Guard)
     * do not have to re-probe every item on remote storage.
     *
     * @param list<string> $paths
     *
     * @return array<string, bool>
     */
    public function preValidateDeleteItems(
        ProfileConfig $profile,
        array $paths,
        ?string $volumeName = null,
        bool $forcePermanent = false,
        ?AssetUsageGuardService $usageGuard = null,
        bool $checkTrashQuota = true,
    ): array {
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $useTrash = $checkTrashQuota && !$forcePermanent && $this->trashManager->isEnabled($profile);
        $checkPurgeOnChildren = $forcePermanent && $this->trashManager->isEnabled($profile);
        $totalTrashBytes = 0;
        $maxSingleItemBytes = 0;
        $isFolderMap = [];

        $prefetchedHeads = ($paths = $this->assertDeleteBatchAuthorized($profile, $volume, $paths, $checkPurgeOnChildren)) !== []
            ? $this->prefetchBatchS3Heads($volume, $filesystem, $paths)
            : [];
        foreach ($paths as $path) {
            $validated = $this->validateDeleteCandidate($profile, $volume, $filesystem, $path, $checkPurgeOnChildren, $usageGuard, $prefetchedHeads, true);
            $isFolderMap[$validated['cleanPath']] = $validated['isFolder'];
            if ($useTrash) {
                $itemBytes = max(0, $validated['totalBytes'] ?? $this->measureTransferBytes($filesystem, $validated['cleanPath'], false));
                $totalTrashBytes = ($itemBytes > PHP_INT_MAX - $totalTrashBytes) ? PHP_INT_MAX : ($totalTrashBytes + $itemBytes);
                if ($itemBytes > $maxSingleItemBytes) {
                    $maxSingleItemBytes = $itemBytes;
                }
            }
        }

        if ($useTrash) {
            $this->trashManager->assertBatchCanMoveToTrash($profile, $volume->name, $totalTrashBytes, $maxSingleItemBytes);
        }

        return $isFolderMap;
    }

    /**
     * @return array{
     *     cleanTargetDir: string,
     *     sourceVolume: VolumeConfig,
     *     targetVolume: VolumeConfig,
     *     sourceFs: FilesystemOperator,
     *     targetFs: FilesystemOperator,
     *     permission: string,
     *     sameVolume: bool
     * }
     */
    private function resolveTransferContext(
        ProfileConfig $profile,
        string $targetDirectory,
        bool $isCopy,
        ?string $sourceVolumeName,
        ?string $targetVolumeName,
    ): array {
        $cleanTargetDir = $this->pathNormalizer->normalize($targetDirectory);
        $this->fileSecurityGuard->assertAccessiblePath($cleanTargetDir, $profile);
        $snapshotDate = new DateTimeImmutable();
        $sourceVolume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $sourceVolumeName, $snapshotDate);
        $targetVolume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $targetVolumeName ?? $sourceVolume->name, $snapshotDate);

        return [
            'cleanTargetDir' => $cleanTargetDir,
            'sourceVolume' => $sourceVolume,
            'targetVolume' => $targetVolume,
            'sourceFs' => $this->volumeRegistry->getFilesystemWithContext($profile, $sourceVolume->name, $snapshotDate),
            'targetFs' => $this->volumeRegistry->getFilesystemWithContext($profile, $targetVolume->name, $snapshotDate),
            'permission' => $isCopy ? FileManagerPermissions::COPY : FileManagerPermissions::MOVE,
            'sameVolume' => $sourceVolume->name === $targetVolume->name,
        ];
    }

    private function assertTargetTransferPermissions(
        ProfileConfig $profile,
        VolumeConfig $targetVolume,
        string $cleanTargetDir,
        string $permission,
        bool $requiresUploadPermission,
    ): void {
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanTargetDir, $targetVolume->name);
        $this->assertGranted($profile, $permission, $cleanTargetDir, $targetVolume->name);
        if ($requiresUploadPermission) {
            $this->assertGranted($profile, FileManagerPermissions::UPLOAD, $cleanTargetDir, $targetVolume->name);
        }
    }

    private function assertTargetDirectoryAccessible(
        ProfileConfig $profile,
        VolumeConfig $targetVolume,
        FilesystemOperator $targetFs,
        string $cleanTargetDir,
    ): void {
        if ($cleanTargetDir === '') {
            return;
        }

        if ($targetVolume->isLocalFilesystem()) {
            if (!$targetFs->directoryExists($cleanTargetDir)) {
                throw new FileManagerException(sprintf('Target folder "%s" does not exist.', $cleanTargetDir), 'errors.item_not_found', ['%path%' => $cleanTargetDir]);
            }

            return;
        }

        $this->fileSecurityGuard->assertSafeDirectoryPath($cleanTargetDir, $profile);

        // On cloud volumes, prevent writing objects beneath an existing file key before allowing
        // implicit folder materialization.
        $this->assertNoCloudAncestorFileCollision($profile, $targetVolume, $targetFs, $cleanTargetDir);

        // On cloud volumes, moving/copying into a non-existent prefix implicitly materializes folders.
        // Fast-path with 0 extra S3 directoryExists calls when CREATE_FOLDER is granted at root and along ancestors;
        // otherwise verify the target exists or validate CREATE_FOLDER on nearest existing ancestor & immediate parent.
        if (
            $this->authorizer->isGranted($profile, FileManagerPermissions::CREATE_FOLDER, '', $targetVolume->name)
            && $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $cleanTargetDir, $targetVolume->name)
        ) {
            return;
        }

        if ($targetFs->directoryExists($cleanTargetDir)) {
            return;
        }

        $existingAncestor = $this->findNearestExistingCloudAncestor($targetFs, $cleanTargetDir);
        $immediateParent = PathNormalizer::dirnameUtf8($cleanTargetDir);
        if (
            !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $existingAncestor, $targetVolume->name)
            || ($immediateParent !== $existingAncestor && !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $immediateParent, $targetVolume->name))
        ) {
            throw new AccessDeniedException('Creating new folders is not permitted.', 'errors.access_denied');
        }
    }

    private function findNearestExistingCloudAncestor(FilesystemOperator $targetFs, string $cleanTargetDir): string
    {
        $candidate = PathNormalizer::dirnameUtf8($cleanTargetDir);
        while ($candidate !== '') {
            if ($targetFs->directoryExists($candidate)) {
                return $candidate;
            }
            $candidate = PathNormalizer::dirnameUtf8($candidate);
        }

        return '';
    }

    private function assertNoCloudAncestorFileCollision(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanDir,
    ): void {
        $prefixes = [];
        $acc = '';
        foreach (explode('/', $cleanDir) as $seg) {
            if ($seg === '') {
                continue;
            }
            $acc = $acc === '' ? $seg : $acc . '/' . $seg;
            $prefixes[] = $acc;
        }
        if ($prefixes === []) {
            return;
        }

        $prefetchedHeads = count($prefixes) >= 2
            ? $this->prefetchBatchS3Heads($volume, $filesystem, $prefixes)
            : [];

        foreach ($prefixes as $ancPrefix) {
            if (isset($prefetchedHeads[$ancPrefix])) {
                $isFile = $prefetchedHeads[$ancPrefix]['exists'];
            } elseif (count($prefixes) === 1 && $this->storageFactory !== null) {
                $head = $this->storageFactory->headS3Object($volume, $ancPrefix, $filesystem);
                $isFile = $head !== null ? $head['exists'] : $filesystem->fileExists($ancPrefix);
            } else {
                $isFile = $filesystem->fileExists($ancPrefix);
            }

            if ($isFile || $this->isCloudPathReserved($profile, $volume, $ancPrefix)) {
                $basename = PathNormalizer::basenameUtf8($ancPrefix);

                throw new FileManagerException(sprintf('Target "%s" already exists.', $basename), 'errors.target_exists', ['%name%' => $basename]);
            }
        }
    }

    /**
     * Snapshots direct children of a remote target directory in 1 `listContents` call so
     * bulk move/copy validation avoids 2×N sequential S3 existence probes.
     *
     * @return array<string, true>|null
     */
    private function snapshotDirectoryChildren(FilesystemOperator $fs, string $dir): ?array
    {
        try {
            $existing = [];
            $count = 0;
            foreach ($fs->listContents($dir, false) as $attr) {
                if (++$count > 10000) {
                    return null;
                }
                try {
                    $norm = $this->pathNormalizer->normalize($attr->path());
                    if ($norm !== '') {
                        $existing[$norm] = true;
                    }
                } catch (Throwable) {
                }
            }

            return $existing;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Prefetches S3 HeadObject metadata concurrently for multi-item delete/move/copy/usage-check batches
     * so per-item validation avoids N sequential remote HEAD round-trips.
     *
     * @param list<string> $paths
     *
     * @return array<string, array{exists: bool, size: int, lastModified: int}>
     */
    private function prefetchBatchS3Heads(VolumeConfig $volume, FilesystemOperator $filesystem, array $paths): array
    {
        if (
            $volume->isLocalFilesystem()
            || count($paths) < 2
            || $this->storageFactory === null
            || !$this->storageFactory->canRunS3CommandPool($volume, $filesystem)
        ) {
            return [];
        }

        $normPaths = [];
        foreach ($paths as $rawPath) {
            try {
                $c = $this->pathNormalizer->normalize($rawPath);
                if ($c !== '') {
                    $normPaths[] = $c;
                }
            } catch (Throwable) {
                // Let downstream candidate validation throw canonical path error.
            }
        }

        return count($normPaths) >= 2
            ? $this->storageFactory->batchHeadS3Objects($volume, $normPaths, $filesystem, 6)
            : [];
    }

    /**
     * @param array{
     *     cleanTargetDir: string,
     *     sourceVolume: VolumeConfig,
     *     targetVolume: VolumeConfig,
     *     sourceFs: FilesystemOperator,
     *     targetFs: FilesystemOperator,
     *     permission: string,
     *     sameVolume: bool
     * } $context
     * @param array<string, true>|null                                         $existingTargetSnapshot
     * @param array<string, array{exists: bool, size: int, lastModified: int}> $prefetchedSourceHeads
     *
     * @return array{cleanSource: string, targetPath: string, isFolder: bool, noOp: bool, size: ?int}
     */
    private function validateTransferCandidate(
        ProfileConfig $profile,
        array $context,
        string $sourcePath,
        bool $isCopy,
        ?AssetUsageGuardService $usageGuard = null,
        ?array $existingTargetSnapshot = null,
        array $prefetchedSourceHeads = [],
        bool $alreadyAuthorized = false,
    ): array {
        $cleanSource = $this->pathNormalizer->normalize($sourcePath);
        if (!$alreadyAuthorized) {
            $this->fileSecurityGuard->assertAccessiblePath($cleanSource, $profile);
            if (!$isCopy) {
                $this->fileSecurityGuard->assertNotTrashAncestor($cleanSource, $profile);
            }
        }
        if ($cleanSource === '') {
            throw new FileManagerException('Cannot move or copy root directory.', 'errors.cannot_move_root');
        }

        $sourceVolume = $context['sourceVolume'];
        $targetVolume = $context['targetVolume'];
        $sourceFs = $context['sourceFs'];
        $targetFs = $context['targetFs'];
        $cleanTargetDir = $context['cleanTargetDir'];
        $permission = $context['permission'];
        $sameVolume = $context['sameVolume'];

        if (!$alreadyAuthorized) {
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanSource, $sourceVolume->name);
            $this->assertGranted($profile, $permission, $cleanSource, $sourceVolume->name, $cleanTargetDir);
        }

        $prefetched = $prefetchedSourceHeads[$cleanSource] ?? null;
        $probe = $this->probeFileOrDirectory($sourceVolume, $sourceFs, $cleanSource, $prefetched);
        if (!$probe['exists']) {
            throw new FileManagerException(sprintf('Source item "%s" does not exist.', $cleanSource), 'errors.source_not_found', ['%path%' => $cleanSource]);
        }
        $isFolder = $probe['isFolder'];

        $sourceBasename = PathNormalizer::basenameUtf8($cleanSource);
        if ($isFolder) {
            $this->fileSecurityGuard->assertSafeFolderName($sourceBasename);
        } else {
            $this->fileSecurityGuard->assertSafeFilename($sourceBasename);
        }

        $targetPath = $this->pathNormalizer->join($cleanTargetDir, $sourceBasename);
        $this->fileSecurityGuard->assertAccessiblePath($targetPath, $profile);
        if ($isFolder) {
            $this->fileSecurityGuard->assertSafeFolderName(PathNormalizer::basenameUtf8($targetPath));
        } else {
            $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($targetPath));
        }

        if ($targetPath === $cleanSource && $sameVolume && !$isCopy) {
            return [
                'cleanSource' => $cleanSource,
                'targetPath' => $targetPath,
                'isFolder' => $isFolder,
                'noOp' => true,
                'size' => $probe['size'],
            ];
        }

        $this->assertGranted($profile, FileManagerPermissions::VIEW, $targetPath, $targetVolume->name);
        $this->assertGranted($profile, $context['permission'], $cleanSource, $sourceVolume->name, $targetPath);
        if ($isCopy || !$sameVolume) {
            $this->assertGranted($profile, FileManagerPermissions::UPLOAD, $targetPath, $targetVolume->name);
        }

        if ($isFolder) {
            $this->assertNotMovingFolderIntoSelf($sourceVolume, $targetVolume, $cleanSource, $targetPath, $sameVolume);
        }

        $targetExists = $existingTargetSnapshot !== null
            ? isset($existingTargetSnapshot[$targetPath])
            : $this->probeFileOrDirectory($targetVolume, $targetFs, $targetPath)['exists'];
        if ($targetExists) {
            throw new FileManagerException(sprintf('Target "%s" already exists in destination.', PathNormalizer::basenameUtf8($targetPath)), 'errors.target_exists', ['%name%' => PathNormalizer::basenameUtf8($targetPath)]);
        }

        if (!$isCopy) {
            ($usageGuard ?? $this->usageGuard)?->assertAllowed($profile, $sourceVolume, $cleanSource, $isFolder, 'move');
        }

        return [
            'cleanSource' => $cleanSource,
            'targetPath' => $targetPath,
            'isFolder' => $isFolder,
            'noOp' => false,
            'size' => $probe['size'],
        ];
    }

    /**
     * @param array<string, array{exists: bool, size: int, lastModified: int}> $prefetchedHeads
     *
     * @return array{cleanPath: string, isFolder: bool, canonicals: list<string>, paths: list<string>, totalBytes: ?int, rawEntries: list<array{attr: StorageAttributes, path: string}>|null}
     */
    private function validateDeleteCandidate(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $path,
        bool $checkPurgeOnChildren,
        ?AssetUsageGuardService $usageGuard = null,
        array $prefetchedHeads = [],
        bool $alreadyAuthorized = false,
    ): array {
        $cleanPath = $this->pathNormalizer->normalize($path);
        if (!$alreadyAuthorized) {
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            $this->fileSecurityGuard->assertNotTrashAncestor($cleanPath, $profile);
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name);
            $this->assertGranted($profile, FileManagerPermissions::DELETE, $cleanPath, $volume->name);

            if ($checkPurgeOnChildren) {
                $this->assertGranted($profile, FileManagerPermissions::TRASH_PURGE, $cleanPath, $volume->name);
            }
        }

        if ($cleanPath === '') {
            throw new FileManagerException('Cannot delete root directory.', 'errors.cannot_delete_root');
        }

        $probe = $this->probeFileOrDirectory($volume, $filesystem, $cleanPath, $prefetchedHeads[$cleanPath] ?? null);
        if (!$probe['exists']) {
            throw new FileManagerException(sprintf('Item "%s" does not exist.', $cleanPath), 'errors.item_not_found', ['%path%' => $cleanPath]);
        }
        $isFolder = $probe['isFolder'];

        ($usageGuard ?? $this->usageGuard)?->assertDeletable($profile, $volume, $cleanPath, $isFolder);
        $summary = ['canonicals' => [], 'paths' => [], 'totalBytes' => $probe['size'], 'rawEntries' => null];
        if ($isFolder) {
            $summary = $this->validateDirectoryContentsForDelete($filesystem, $cleanPath, $profile, $volume, $checkPurgeOnChildren);
        }

        return [
            'cleanPath' => $cleanPath,
            'isFolder' => $isFolder,
            'canonicals' => $summary['canonicals'],
            'paths' => $summary['paths'],
            'totalBytes' => $summary['totalBytes'],
            'rawEntries' => $summary['rawEntries'],
        ];
    }

    /**
     * Pre-authorizes and validates path safety for every transfer source BEFORE issuing batch S3 snapshots or HeadObject calls.
     *
     * @param array{cleanTargetDir: string, sourceVolume: VolumeConfig, targetVolume: VolumeConfig, sourceFs: FilesystemOperator, targetFs: FilesystemOperator, permission: string, sameVolume: bool} $context
     * @param list<string>                                                                                                                                                                            $sourcePaths
     *
     * @return list<string>
     */
    private function assertTransferBatchAuthorized(
        ProfileConfig $profile,
        array $context,
        array $sourcePaths,
        bool $isCopy,
    ): array {
        $cleanSources = [];
        foreach ($sourcePaths as $sourcePath) {
            $cleanSource = $this->pathNormalizer->normalize($sourcePath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanSource, $profile);
            if (!$isCopy) {
                $this->fileSecurityGuard->assertNotTrashAncestor($cleanSource, $profile);
            }
            if ($cleanSource === '') {
                throw new FileManagerException('Cannot move or copy root directory.', 'errors.cannot_move_root');
            }
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanSource, $context['sourceVolume']->name);
            $this->assertGranted($profile, $context['permission'], $cleanSource, $context['sourceVolume']->name, $context['cleanTargetDir']);
            $cleanSources[] = $cleanSource;
        }

        return $cleanSources;
    }

    /**
     * Pre-authorizes and validates path safety for every delete target BEFORE issuing batch S3 HeadObject probes.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function assertDeleteBatchAuthorized(
        ProfileConfig $profile,
        VolumeConfig $volume,
        array $paths,
        bool $checkPurgeOnChildren,
    ): array {
        $cleanPaths = [];
        foreach ($paths as $path) {
            $cleanPath = $this->pathNormalizer->normalize($path);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            $this->fileSecurityGuard->assertNotTrashAncestor($cleanPath, $profile);
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name);
            $this->assertGranted($profile, FileManagerPermissions::DELETE, $cleanPath, $volume->name);
            if ($checkPurgeOnChildren) {
                $this->assertGranted($profile, FileManagerPermissions::TRASH_PURGE, $cleanPath, $volume->name);
            }
            if ($cleanPath === '') {
                throw new FileManagerException('Cannot delete root directory.', 'errors.cannot_delete_root');
            }
            $cleanPaths[] = $cleanPath;
        }

        return $cleanPaths;
    }

    /**
     * Probes existence, kind (file vs folder), and optional byte size with minimal cloud I/O:
     * on AwsS3 volumes, a single `HeadObject` (or pre-fetched batch head) confirms files + size without a wasted `directoryExists()` `ListObjectsV2`.
     *
     * @param array{exists: bool, size: int, lastModified: int}|null $prefetchedHead
     *
     * @return array{exists: bool, isFolder: bool, size: ?int}
     */
    private function probeFileOrDirectory(VolumeConfig $volume, FilesystemOperator $fs, string $cleanPath, ?array $prefetchedHead = null): array
    {
        if (!$volume->isLocalFilesystem() && $volume->driver === 'AwsS3' && $this->storageFactory !== null) {
            $head = $prefetchedHead;
            if ($head === null) {
                try {
                    $head = $this->storageFactory->headS3Object($volume, $cleanPath, $fs);
                } catch (Throwable) {
                    $head = null;
                }
            }
            if ($head !== null) {
                if ($head['exists']) {
                    return ['exists' => true, 'isFolder' => false, 'size' => $head['size']];
                }

                return $fs->directoryExists($cleanPath)
                    ? ['exists' => true, 'isFolder' => true, 'size' => null]
                    : ['exists' => false, 'isFolder' => false, 'size' => null];
            }
        }

        if ($fs->directoryExists($cleanPath)) {
            return ['exists' => true, 'isFolder' => true, 'size' => null];
        }

        return $fs->fileExists($cleanPath)
            ? ['exists' => true, 'isFolder' => false, 'size' => null]
            : ['exists' => false, 'isFolder' => false, 'size' => null];
    }

    private function requiresQuotaCheck(ProfileConfig $profile): bool
    {
        return $this->quotaChecker !== null && $profile->storageQuota !== null && trim($profile->storageQuota) !== '';
    }

    private function measureTransferBytes(
        FilesystemOperator $sourceFs,
        string $cleanSource,
        bool $isFolder,
    ): int {
        $bytes = 0;
        if (!$isFolder) {
            try {
                return $sourceFs->fileSize($cleanSource);
            } catch (Throwable) {
                return 0;
            }
        }

        $count = 0;
        foreach ($sourceFs->listContents($cleanSource, true) as $attr) {
            if (++$count > self::MAX_RECURSIVE_COPY_ITEMS) {
                break;
            }
            if ($attr instanceof FileAttributes) {
                $itemBytes = max(0, (int) ($attr->fileSize() ?? 0));
                $bytes = ($itemBytes > PHP_INT_MAX - $bytes) ? PHP_INT_MAX : ($bytes + $itemBytes);
            }
        }

        return $bytes;
    }

    private function assertNotMovingFolderIntoSelf(
        VolumeConfig $sourceVolume,
        VolumeConfig $targetVolume,
        string $cleanSource,
        string $targetPath,
        bool $sameVolume,
    ): void {
        $caseInsensitive = $sourceVolume->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin');
        if ($sameVolume) {
            $cmpSource = $caseInsensitive ? PathNormalizer::foldCaseInsensitivePath($cleanSource) : $cleanSource;
            $cmpTarget = $caseInsensitive ? PathNormalizer::foldCaseInsensitivePath($targetPath) : $targetPath;
            if ($cmpTarget === $cmpSource || str_starts_with($cmpTarget, $cmpSource . '/')) {
                throw new FileManagerException('Cannot move or copy a folder into itself.', 'errors.cannot_move_into_self');
            }

            return;
        }

        if (!$sourceVolume->isLocalFilesystem() && !$targetVolume->isLocalFilesystem()) {
            if (
                strtolower($sourceVolume->driver) === 'flysystemservice'
                && strtolower($targetVolume->driver) === 'flysystemservice'
            ) {
                $srcService = trim((string) ($sourceVolume->driverOptions['service'] ?? ''));
                $dstService = trim((string) ($targetVolume->driverOptions['service'] ?? ''));
                if ($srcService !== '' && $srcService === $dstService) {
                    $srcPrefix = trim(str_replace('\\', '/', (string) ($sourceVolume->driverOptions['prefix'] ?? '')), '/');
                    $dstPrefix = trim(str_replace('\\', '/', (string) ($targetVolume->driverOptions['prefix'] ?? '')), '/');
                    $physSrc = $srcPrefix !== '' ? $srcPrefix . '/' . $cleanSource : $cleanSource;
                    $physDst = $dstPrefix !== '' ? $dstPrefix . '/' . $targetPath : $targetPath;
                    if ($physDst === $physSrc || str_starts_with($physDst, $physSrc . '/')) {
                        throw new FileManagerException('Cannot move or copy a folder into itself.', 'errors.cannot_move_into_self');
                    }

                    return;
                }
            }

            $srcCanonical = $this->pathNormalizer->buildCanonicalKey($sourceVolume, $cleanSource);
            $dstCanonical = $this->pathNormalizer->buildCanonicalKey($targetVolume, $targetPath);
            if ($dstCanonical === $srcCanonical || str_starts_with($dstCanonical, $srcCanonical . '/')) {
                throw new FileManagerException('Cannot move or copy a folder into itself.', 'errors.cannot_move_into_self');
            }

            return;
        }

        if (
            !$sourceVolume->isLocalFilesystem()
            || !$targetVolume->isLocalFilesystem()
            || $sourceVolume->path === null
            || $targetVolume->path === null
        ) {
            return;
        }

        $srcRoot = @realpath($sourceVolume->path);
        $dstRoot = @realpath($targetVolume->path);
        if (!is_string($srcRoot) || !is_string($dstRoot)) {
            return;
        }

        $absSrc = str_replace('\\', '/', rtrim($srcRoot, '/\\')) . '/' . $cleanSource;
        $absDst = str_replace('\\', '/', rtrim($dstRoot, '/\\')) . '/' . $targetPath;
        $cmpSrc = $caseInsensitive ? PathNormalizer::foldCaseInsensitivePath($absSrc) : $absSrc;
        $cmpDst = $caseInsensitive ? PathNormalizer::foldCaseInsensitivePath($absDst) : $absDst;
        if ($cmpDst === $cmpSrc || str_starts_with($cmpDst, $cmpSrc . '/')) {
            throw new FileManagerException('Cannot move or copy a folder into itself.', 'errors.cannot_move_into_self');
        }
    }

    private function isCloudPathReserved(ProfileConfig $profile, VolumeConfig $volume, string $targetPath): bool
    {
        if ($volume->isLocalFilesystem()) {
            return false;
        }

        $dir = PathNormalizer::dirnameUtf8($targetPath);
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $dir, $profile->basePath);

        return CloudPathReservationStore::isFileReserved($canonicalDirKey, $targetPath);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function reserveCloudDirectoryCreation(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $newPath,
        string $safeName,
        bool $ifNotExists,
    ): ?array {
        $dir = PathNormalizer::dirnameUtf8($newPath);
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $dir, $profile->basePath);
        $entryKey = CloudPathReservationStore::normalizeEntryKey($newPath);

        $leaseId = CloudPathReservationStore::acquireDirectoryLease(
            $canonicalDirKey,
            $newPath,
            600,
            static function (array $fileReserved, array $dirReserved) use ($filesystem, $newPath, $safeName, $ifNotExists, $entryKey): bool {
                if (isset($fileReserved[$entryKey]) || $filesystem->fileExists($newPath)) {
                    throw new FileManagerException(sprintf('Folder "%s" already exists.', $safeName), 'errors.folder_exists', ['%name%' => $safeName]);
                }

                if ($filesystem->directoryExists($newPath)) {
                    if ($ifNotExists) {
                        return false;
                    }

                    throw new FileManagerException(sprintf('Folder "%s" already exists.', $safeName), 'errors.folder_exists', ['%name%' => $safeName]);
                }

                if (isset($dirReserved[$entryKey]) && !$ifNotExists) {
                    throw new FileManagerException(sprintf('Folder "%s" already exists.', $safeName), 'errors.folder_exists', ['%name%' => $safeName]);
                }

                return true;
            },
        );

        return $leaseId !== null ? [$canonicalDirKey, $leaseId] : null;
    }

    /**
     * @param callable(): bool     $existsCheck
     * @param array<string, mixed> $errorParams
     *
     * @return array{0: string, 1: string, 2: ?string}|null
     */
    private function reserveCloudPathIfRemote(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $targetPath,
        callable $existsCheck,
        string $errorMessage,
        string $errorKey,
        array $errorParams = [],
        bool $isFolder = false,
    ): ?array {
        if ($volume->isLocalFilesystem()) {
            return null;
        }

        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($targetPath), $profile->basePath);
        $entryKey = CloudPathReservationStore::normalizeEntryKey($targetPath);

        if ($isFolder) {
            $leaseId = CloudPathReservationStore::acquireDirectoryLease(
                $canonicalDirKey,
                $targetPath,
                600,
                static function (array $fileReserved, array $dirReserved) use ($existsCheck, $errorMessage, $errorKey, $errorParams, $entryKey): bool {
                    if (isset($fileReserved[$entryKey]) || isset($dirReserved[$entryKey]) || $existsCheck()) {
                        throw new FileManagerException($errorMessage, $errorKey, $errorParams);
                    }

                    return true;
                },
            );

            return [$canonicalDirKey, $targetPath, $leaseId];
        }

        CloudPathReservationStore::withLockedReservations(
            $canonicalDirKey,
            static function (array &$reserved, int $now) use ($existsCheck, $errorMessage, $errorKey, $errorParams, $entryKey): void {
                if (isset($reserved[$entryKey]) || $existsCheck()) {
                    throw new FileManagerException($errorMessage, $errorKey, $errorParams);
                }
                $reserved[$entryKey] = $now + 600;
            },
        );

        return [$canonicalDirKey, $targetPath, null];
    }

    /**
     * @param list<array{
     *     cleanSource: string,
     *     targetPath: string,
     *     isFolder: bool,
     *     noOp: bool,
     *     size: ?int,
     *     planned: list<array{attr: StorageAttributes, src: string, dest: string}>|null,
     *     childPaths: list<string>
     * }> $validatedItems
     *
     * @return array{0: string, 1: list<array{path: string, leaseId: ?string}>}|null
     */
    private function reserveCloudPathsBatchIfRemote(
        ProfileConfig $profile,
        VolumeConfig $targetVolume,
        string $cleanTargetDir,
        array $validatedItems,
        FilesystemOperator $targetFs,
    ): ?array {
        if ($targetVolume->isLocalFilesystem() || $validatedItems === []) {
            return null;
        }

        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($targetVolume, $cleanTargetDir, $profile->basePath);

        /** @var list<array{path: string, leaseId: ?string}> $reservedEntries */
        $reservedEntries = CloudPathReservationStore::withLockedTypedReservations(
            $canonicalDirKey,
            function (array &$reserved, int $now, array $dirLeases, callable $acquireDirLease) use ($targetVolume, $cleanTargetDir, $targetFs, $validatedItems): array {
                $lockedTargetSnapshot = count($validatedItems) >= 2
                    ? $this->snapshotDirectoryChildren($targetFs, $cleanTargetDir)
                    : null;
                $lockedTargetHeads = [];
                if ($lockedTargetSnapshot === null && count($validatedItems) >= 2) {
                    $lockedTargetHeads = $this->prefetchBatchS3Heads($targetVolume, $targetFs, array_column($validatedItems, 'targetPath'));
                }

                foreach ($validatedItems as $item) {
                    $targetPath = $item['targetPath'];
                    $entryKey = CloudPathReservationStore::normalizeEntryKey($targetPath);
                    $targetTaken = isset($reserved[$entryKey])
                        || (
                            $lockedTargetSnapshot !== null
                                ? isset($lockedTargetSnapshot[$targetPath])
                                : $this->probeFileOrDirectory($targetVolume, $targetFs, $targetPath, $lockedTargetHeads[$targetPath] ?? null)['exists']
                        );
                    if ($targetTaken) {
                        throw new FileManagerException(sprintf('Target "%s" already exists in destination.', PathNormalizer::basenameUtf8($targetPath)), 'errors.target_exists', ['%name%' => PathNormalizer::basenameUtf8($targetPath)]);
                    }
                }

                $entries = [];
                foreach ($validatedItems as $item) {
                    $targetPath = $item['targetPath'];
                    if ($item['isFolder']) {
                        $entries[] = ['path' => $targetPath, 'leaseId' => $acquireDirLease($targetPath, 600)];
                    } else {
                        $reserved[CloudPathReservationStore::normalizeEntryKey($targetPath)] = $now + 600;
                        $entries[] = ['path' => $targetPath, 'leaseId' => null];
                    }
                }

                return $entries;
            },
        );

        return [$canonicalDirKey, $reservedEntries];
    }

    /**
     * @param array{0: string, 1: string, 2: ?string}|null $reservation
     */
    private function releaseCloudReservation(?array $reservation): void
    {
        if ($reservation === null) {
            return;
        }

        if ($reservation[2] !== null) {
            CloudPathReservationStore::releaseDirectoryLease($reservation[0], $reservation[1], $reservation[2]);
        } else {
            CloudPathReservationStore::release($reservation[0], $reservation[1]);
        }
    }

    /**
     * @param array{0: string, 1: list<array{path: string, leaseId: ?string}>}|null $batchReservation
     */
    private function releaseCloudReservationsBatch(?array $batchReservation): void
    {
        if ($batchReservation === null) {
            return;
        }

        $filePaths = [];
        $dirLeases = [];
        foreach ($batchReservation[1] as $entry) {
            if ($entry['leaseId'] !== null) {
                $dirLeases[] = ['path' => $entry['path'], 'leaseId' => $entry['leaseId']];
            } else {
                $filePaths[] = $entry['path'];
            }
        }

        CloudPathReservationStore::releaseBatch($batchReservation[0], $filePaths, $dirLeases);
    }

    private function copyStream(
        FilesystemOperator $sourceFs,
        FilesystemOperator $targetFs,
        string $sourcePath,
        string $targetPath,
    ): void {
        $stream = $sourceFs->readStream($sourcePath);
        try {
            $targetFs->writeStream($targetPath, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
