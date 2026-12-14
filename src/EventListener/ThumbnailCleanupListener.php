<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\EventListener;

use League\Flysystem\FileAttributes;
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
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

final class ThumbnailCleanupListener implements EventSubscriberInterface, ResetInterface
{
    private const int MAX_FOLDER_SCAN = 5000;

    /** @var array<string, list<ProfileConfig>> */
    private array $uniqueThumbnailProfilesCache = [];

    /** @var WeakMap<ProfileConfig, array{scope: string, volumes: list<VolumeConfig>}>|null */
    private ?WeakMap $targetProfileVolumesCache = null;

    public function __construct(
        private readonly ThumbnailManager $thumbnailManager,
        private readonly ?ConfigProviderInterface $configProvider = null,
        private readonly ?VolumeRegistry $volumeRegistry = null,
        private readonly PathNormalizer $pathNormalizer = new PathNormalizer(),
    ) {
    }

    public function reset(): void
    {
        $this->uniqueThumbnailProfilesCache = [];
        $this->targetProfileVolumesCache = null;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            FileDeletedEvent::class => 'onFileDeleted',
            FolderDeletedEvent::class => 'onFolderDeleted',
            FileUploadedEvent::class => 'onFileUploaded',
            ItemRenamedEvent::class => 'onItemRenamed',
            ItemMovedEvent::class => 'onItemMoved',
            ItemClonedEvent::class => 'onItemCloned',
            TrashRestoredEvent::class => 'onTrashRestored',
            TrashPurgedEvent::class => 'onTrashPurged',
        ];
    }

    public function onFileDeleted(FileDeletedEvent $event): void
    {
        if (!$this->isThumbnailCandidatePath($event->path)) {
            return;
        }
        $this->deleteAcrossProfiles($event->profile, $event->canonicalPath, $event->volume, $event->path);
    }

    public function onFolderDeleted(FolderDeletedEvent $event): void
    {
        $targets = $this->resolveUniqueThumbnailProfiles($event->profile);
        $this->deleteAcrossTargets($targets, $event->canonicalPath, $event->profile, $event->volume, $event->path);
        foreach ($event->deletedChildCanonicalPaths as $idx => $childCanonical) {
            if ($childCanonical !== '') {
                $childRelPath = $event->deletedChildPaths[$idx] ?? null;
                $this->deleteAcrossTargets(
                    $targets,
                    $childCanonical,
                    $childRelPath !== null ? $event->profile : null,
                    $childRelPath !== null ? $event->volume : null,
                    $childRelPath,
                );
            }
        }
        if ($event->volume->isNetwork() && count($event->deletedChildCanonicalPaths) >= self::MAX_FOLDER_SCAN) {
            $this->purgeAllCachedThumbnailsForTargets($targets);
        }
    }

    public function onFileUploaded(FileUploadedEvent $event): void
    {
        if (!$this->isThumbnailCandidatePath($event->path)) {
            return;
        }

        $this->deleteAcrossProfiles($event->profile, $event->canonicalPath, $event->volume, $event->path);
    }

    public function onItemRenamed(ItemRenamedEvent $event): void
    {
        if (!$event->isFolder) {
            if ($this->isThumbnailCandidatePath($event->path)) {
                $this->deleteAcrossProfiles($event->profile, $event->canonicalPath, $event->volume, $event->path);
            }
            if ($this->isThumbnailCandidatePath($event->newPath)) {
                $this->deleteAcrossProfiles($event->profile, $event->newCanonicalPath, $event->volume, $event->newPath);
            }

            return;
        }

        $this->cleanupFolderTransition($event->profile, $event->volume, $event->path, $event->volume, $event->newPath, true, $event->childPaths, $event->childPathsScanned);
    }

    public function onItemMoved(ItemMovedEvent $event): void
    {
        if (!$event->isFolder) {
            if (!$event->isCopy && $this->isThumbnailCandidatePath($event->path)) {
                $this->deleteAcrossProfiles($event->profile, $event->canonicalPath, $event->volume, $event->path);
            }
            if ($this->isThumbnailCandidatePath($event->targetPath)) {
                $this->deleteAcrossProfiles($event->profile, $event->targetCanonicalPath, $event->targetVolume, $event->targetPath);
            }

            return;
        }

        $this->cleanupFolderTransition($event->profile, $event->volume, $event->path, $event->targetVolume, $event->targetPath, !$event->isCopy, $event->childPaths, $event->childPathsScanned);
    }

    public function onItemCloned(ItemClonedEvent $event): void
    {
        if (!$event->isFolder) {
            if ($this->isThumbnailCandidatePath($event->clonedPath)) {
                $this->deleteAcrossProfiles($event->profile, $event->clonedCanonicalPath, $event->volume, $event->clonedPath);
            }

            return;
        }

        $this->cleanupFolderTransition($event->profile, $event->volume, $event->path, $event->volume, $event->clonedPath, false, $event->childPaths, $event->childPathsScanned);
    }

    private function isThumbnailCandidatePath(string $path): bool
    {
        $ext = PathNormalizer::extensionUtf8($path);

        return $ext === '' || in_array($ext, FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS, true);
    }

    public function onTrashRestored(TrashRestoredEvent $event): void
    {
        $targets = $this->resolveUniqueThumbnailProfiles($event->profile);
        if ($event->isFolder !== true) {
            $this->deleteAcrossTargets($targets, $event->canonicalPath, $event->profile, $event->volume, $event->path);
            if ($event->originalCanonicalPath !== null && $event->originalCanonicalPath !== '') {
                $this->deleteAcrossTargets($targets, $event->originalCanonicalPath);
            }
        }
        if ($event->isFolder === false) {
            return;
        }
        if ($event->isFolder === null && $this->volumeRegistry !== null) {
            try {
                $fs = $this->volumeRegistry->getFilesystem($event->profile, $event->volume->name);
                if ($fs->fileExists($event->path)) {
                    return;
                }
            } catch (Throwable) {
            }
        }
        if ($event->childPaths !== []) {
            $this->cleanupKnownChildThumbnails($targets, $event->profile, $event->volume, $event->childPaths);

            return;
        }
        if ($event->childPathsScanned) {
            return;
        }
        $this->cleanupLiveFolderThumbnails($event->profile, $event->volume, $event->path);
    }

    /**
     * @param list<ProfileConfig> $targets
     * @param list<string>        $childPaths
     */
    private function cleanupKnownChildThumbnails(
        array $targets,
        ProfileConfig $triggerProfile,
        VolumeConfig $volume,
        array $childPaths,
    ): void {
        foreach ($childPaths as $childPath) {
            if ($childPath === '' || !$this->isThumbnailCandidatePath($childPath)) {
                continue;
            }
            $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $childPath, $triggerProfile->basePath);
            $this->deleteAcrossTargets($targets, $canonical, $triggerProfile, $volume, $childPath);
        }
    }

    public function onTrashPurged(TrashPurgedEvent $event): void
    {
        if ($event->originalCanonicalPath !== null && $event->originalCanonicalPath !== '') {
            $rootCanonical = $this->pathNormalizer->buildCanonicalKey($event->volume, '', $event->profile->basePath);
            $prefix = PathNormalizer::buildCanonicalChildPrefix($rootCanonical);
            $origRelPath = str_starts_with($event->originalCanonicalPath, $prefix)
                ? ltrim(substr($event->originalCanonicalPath, strlen($prefix)), '/')
                : null;
            $this->deleteAcrossProfiles(
                $event->profile,
                $event->originalCanonicalPath,
                $origRelPath !== null && $origRelPath !== '' ? $event->volume : null,
                $origRelPath !== null && $origRelPath !== '' ? $origRelPath : null,
            );
        }
    }

    private function deleteAcrossProfiles(
        ProfileConfig $triggerProfile,
        string $canonicalPath,
        ?VolumeConfig $volume = null,
        ?string $path = null,
    ): void {
        $this->deleteAcrossTargets($this->resolveUniqueThumbnailProfiles($triggerProfile), $canonicalPath, $triggerProfile, $volume, $path);
    }

    /**
     * Resolves and deduplicates thumbnail target profiles once per batch to avoid N*P
     * profile hydrations and redundant filesystem unlinks when profiles share thumbnail settings.
     *
     * @return list<ProfileConfig>
     */
    private function resolveUniqueThumbnailProfiles(ProfileConfig $triggerProfile): array
    {
        $thumb = $triggerProfile->thumbnail;
        $triggerKey = $triggerProfile->name
            . '|' . $triggerProfile->basePath
            . '|' . $triggerProfile->driver
            . '|' . implode(',', $triggerProfile->volumes)
            . '|' . ($triggerProfile->volumes === [] ? $triggerProfile->path : '')
            . '|' . ((($thumb['enabled'] ?? true) === true) ? '1' : '0')
            . '|' . (string) ($thumb['driver'] ?? 'auto')
            . '|' . (string) ($thumb['cache_dir'] ?? '')
            . '|' . (string) ($thumb['width'] ?? 320)
            . '|' . (string) ($thumb['height'] ?? 240)
            . '|' . (string) ($thumb['fit'] ?? 'contain')
            . '|' . (string) ($thumb['quality'] ?? 80)
            . '|' . (string) ($thumb['format'] ?? 'webp')
            . '|' . ($triggerProfile->isUserScopeEnabled() ? '1' : '0')
            . '|' . (string) ($triggerProfile->userScope['prefix'] ?? '')
            . '|' . (string) ($triggerProfile->userScope['segment_prefix'] ?? '')
            . '|' . (string) ($triggerProfile->userScope['strategy'] ?? 'id');
        if (isset($this->uniqueThumbnailProfilesCache[$triggerKey])) {
            return $this->uniqueThumbnailProfilesCache[$triggerKey];
        }

        $targets = [];
        $seen = [];

        $addIfUnique = static function (ProfileConfig $profile) use (&$targets, &$seen): void {
            $thumb = $profile->thumbnail;
            if (($thumb['enabled'] ?? true) !== true || ($thumb['driver'] ?? 'auto') === 'none') {
                return;
            }
            $cacheDir = rtrim(trim((string) ($thumb['cache_dir'] ?? '')), '/\\');
            if ($cacheDir === '') {
                return;
            }
            $sig = implode('|', [
                $cacheDir,
                (string) ($thumb['width'] ?? 320),
                (string) ($thumb['height'] ?? 240),
                (string) ($thumb['fit'] ?? 'contain'),
                (string) ($thumb['quality'] ?? 80),
                (string) ($thumb['format'] ?? 'webp'),
                $profile->basePath,
                $profile->driver,
                implode(',', $profile->volumes),
                $profile->volumes === []
                    ? (strtolower($profile->driver) === 'flysystemservice' ? $profile->name : $profile->path)
                    : '',
                $profile->isUserScopeEnabled() ? '1' : '0',
                (string) ($profile->userScope['prefix'] ?? ''),
                (string) ($profile->userScope['segment_prefix'] ?? ''),
                (string) ($profile->userScope['strategy'] ?? 'id'),
            ]);
            if (isset($seen[$sig])) {
                return;
            }
            $seen[$sig] = true;
            $targets[] = $profile;
        };

        $addIfUnique($triggerProfile);
        if ($this->configProvider === null) {
            return $this->uniqueThumbnailProfilesCache[$triggerKey] = $targets;
        }

        foreach ($this->configProvider->getProfileNames() as $name) {
            if ($name === $triggerProfile->name) {
                continue;
            }
            try {
                $addIfUnique($this->configProvider->getProfile($name));
            } catch (Throwable) {
                continue;
            }
        }

        if (count($this->uniqueThumbnailProfilesCache) >= 16) {
            $this->uniqueThumbnailProfilesCache = [];
        }

        return $this->uniqueThumbnailProfilesCache[$triggerKey] = $targets;
    }

    /**
     * @param list<ProfileConfig> $targets
     */
    private function deleteAcrossTargets(
        array $targets,
        string $canonicalPath,
        ?ProfileConfig $triggerProfile = null,
        ?VolumeConfig $volume = null,
        ?string $path = null,
    ): void {
        foreach ($targets as $targetProfile) {
            if ($volume !== null && $path !== null && $volume->isLocalFilesystem()) {
                $keys = $this->pathNormalizer->resolveLocalCanonicalKeysForTarget(
                    $volume,
                    $path,
                    $targetProfile->basePath,
                    $this->resolveTargetProfileVolumes($targetProfile),
                );
                if ($triggerProfile !== null && $targetProfile->name === $triggerProfile->name && !in_array($canonicalPath, $keys, true)) {
                    $keys[] = $canonicalPath;
                }
                foreach ($keys as $key) {
                    $this->thumbnailManager->deleteCachedThumbnail($targetProfile, $key);
                }
                continue;
            }

            if ($volume !== null && $path !== null && strtolower($volume->driver) === 'flysystemservice') {
                $keys = $this->pathNormalizer->resolveFlysystemServiceCanonicalKeysForTarget(
                    $volume,
                    $path,
                    $targetProfile->basePath,
                    $this->resolveTargetProfileVolumes($targetProfile),
                );
                if ($triggerProfile !== null && $targetProfile->name === $triggerProfile->name && !in_array($canonicalPath, $keys, true)) {
                    $keys[] = $canonicalPath;
                }
                foreach ($keys as $key) {
                    $this->thumbnailManager->deleteCachedThumbnail($targetProfile, $key);
                }
                continue;
            }

            $key = $canonicalPath;
            if (
                $volume !== null
                && $path !== null
                && $triggerProfile !== null
                && $targetProfile->basePath !== $triggerProfile->basePath
            ) {
                $key = $this->pathNormalizer->buildCanonicalKey($volume, $path, $targetProfile->basePath);
            }
            $this->thumbnailManager->deleteCachedThumbnail($targetProfile, $key);
        }
    }

    /**
     * @return list<VolumeConfig>
     */
    private function resolveTargetProfileVolumes(ProfileConfig $profile): array
    {
        $scope = $this->volumeRegistry?->getDynamicScopeKey($profile) ?? '';
        $this->targetProfileVolumesCache ??= new WeakMap();
        if (isset($this->targetProfileVolumesCache[$profile]) && $this->targetProfileVolumesCache[$profile]['scope'] === $scope) {
            return $this->targetProfileVolumesCache[$profile]['volumes'];
        }

        if ($this->volumeRegistry !== null) {
            $resolved = [];
            $seen = [];
            try {
                foreach ($this->volumeRegistry->getVolumesForProfile($profile) as $vol) {
                    $sig = $vol->driver . "\0" . $vol->name . "\0" . ($vol->path ?? '') . "\0" . (string) ($vol->driverOptions['prefix'] ?? '');
                    $seen[$sig] = true;
                    $resolved[] = $vol;
                }
            } catch (Throwable) {
            }
            if ($profile->isUserScopeEnabled()) {
                try {
                    foreach ($this->volumeRegistry->getRawVolumesForProfile($profile) as $rawVol) {
                        if (
                            ($rawVol->path !== null && str_contains($rawVol->path, '{'))
                            || (is_string($rawVol->driverOptions['prefix'] ?? null) && str_contains($rawVol->driverOptions['prefix'], '{'))
                        ) {
                            continue;
                        }
                        $sig = $rawVol->driver . "\0" . $rawVol->name . "\0" . ($rawVol->path ?? '') . "\0" . (string) ($rawVol->driverOptions['prefix'] ?? '');
                        if (!isset($seen[$sig])) {
                            $seen[$sig] = true;
                            $resolved[] = $rawVol;
                        }
                    }
                } catch (Throwable) {
                }
            }
            if ($resolved !== []) {
                $this->targetProfileVolumesCache[$profile] = ['scope' => $scope, 'volumes' => $resolved];

                return $resolved;
            }
        }

        if ($this->configProvider === null) {
            $this->targetProfileVolumesCache[$profile] = ['scope' => $scope, 'volumes' => []];

            return [];
        }

        if ($profile->volumes === []) {
            $resolved = [new VolumeConfig(
                name: $profile->name,
                label: $profile->name,
                group: $profile->driver === 'LocalFileSystem' ? 'local' : 'network',
                driver: $profile->driver,
                path: $profile->path,
                urlPrefix: $profile->urlPrefix,
                private: $profile->private,
                driverOptions: $profile->driverOptions,
            )];
            $this->targetProfileVolumesCache[$profile] = ['scope' => $scope, 'volumes' => $resolved];

            return $resolved;
        }

        $volumes = [];
        foreach ($profile->volumes as $volName) {
            try {
                $volumes[] = $this->configProvider->getVolume($volName);
            } catch (Throwable) {
            }
        }
        $this->targetProfileVolumesCache[$profile] = ['scope' => $scope, 'volumes' => $volumes];

        return $volumes;
    }

    /**
     * Fail-closed purge when a network folder mutation exceeds MAX_FOLDER_SCAN raster files
     * so stale cached cloud thumbnails cannot be disclosed after move/delete.
     *
     * @param list<ProfileConfig> $targets
     */
    private function purgeAllCachedThumbnailsForTargets(array $targets): void
    {
        $clearedDirs = [];
        foreach ($targets as $targetProfile) {
            $cacheDir = rtrim(trim((string) ($targetProfile->thumbnail['cache_dir'] ?? '')), '/\\');
            if ($cacheDir === '' || isset($clearedDirs[$cacheDir])) {
                continue;
            }
            $clearedDirs[$cacheDir] = true;
            $this->thumbnailManager->clearCacheDir($cacheDir);
        }
    }

    /**
     * @param list<string> $knownNewChildPaths
     */
    private function cleanupFolderTransition(
        ProfileConfig $profile,
        VolumeConfig $oldVolume,
        string $oldFolderPath,
        VolumeConfig $newVolume,
        string $newFolderPath,
        bool $deleteOld = true,
        array $knownNewChildPaths = [],
        bool $knownChildPathsScanned = false,
    ): void {
        if ($this->volumeRegistry === null && $knownNewChildPaths === []) {
            return;
        }

        $cleanOldFolder = $this->pathNormalizer->normalize($oldFolderPath);
        $cleanNewFolder = $this->pathNormalizer->normalize($newFolderPath);
        $targets = $this->resolveUniqueThumbnailProfiles($profile);
        if ($targets === []) {
            return;
        }

        try {
            $rasterCount = 0;
            $truncated = false;

            if ($knownNewChildPaths !== []) {
                foreach ($knownNewChildPaths as $childNewPath) {
                    $ext = PathNormalizer::extensionUtf8($childNewPath);
                    if (!in_array($ext, FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS, true)) {
                        continue;
                    }
                    if (++$rasterCount > self::MAX_FOLDER_SCAN) {
                        $truncated = true;
                        break;
                    }
                    $this->deleteTransitionChildThumbnails($targets, $profile, $oldVolume, $cleanOldFolder, $newVolume, $cleanNewFolder, $childNewPath, $deleteOld);
                }
            } elseif (!$knownChildPathsScanned && $this->volumeRegistry !== null) {
                $fs = $this->volumeRegistry->getFilesystem($profile, $newVolume->name);
                if ($newVolume->isLocalFilesystem() && !$fs->directoryExists($cleanNewFolder)) {
                    return;
                }

                foreach ($fs->listContents($cleanNewFolder, true) as $attr) {
                    if (!$attr instanceof FileAttributes) {
                        continue;
                    }
                    try {
                        $childNewPath = $this->pathNormalizer->normalize($attr->path());
                    } catch (\LiveUX\FileManagerBundle\Exception\InvalidPathException) {
                        continue;
                    }
                    $ext = PathNormalizer::extensionUtf8($childNewPath);
                    if (!in_array($ext, FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS, true)) {
                        continue;
                    }
                    if (++$rasterCount > self::MAX_FOLDER_SCAN) {
                        $truncated = true;
                        break;
                    }
                    $this->deleteTransitionChildThumbnails($targets, $profile, $oldVolume, $cleanOldFolder, $newVolume, $cleanNewFolder, $childNewPath, $deleteOld);
                }
            }

            if ($truncated && ($oldVolume->isNetwork() || $newVolume->isNetwork())) {
                $this->purgeAllCachedThumbnailsForTargets($targets);
            }
        } catch (Throwable) {
            // Best-effort cleanup must never abort completed folder operations.
        }
    }

    /**
     * @param list<ProfileConfig> $targets
     */
    private function deleteTransitionChildThumbnails(
        array $targets,
        ProfileConfig $profile,
        VolumeConfig $oldVolume,
        string $cleanOldFolder,
        VolumeConfig $newVolume,
        string $cleanNewFolder,
        string $childNewPath,
        bool $deleteOld,
    ): void {
        if ($deleteOld) {
            $rel = ltrim(substr($childNewPath, strlen($cleanNewFolder)), '/');
            $childOldPath = $this->pathNormalizer->join($cleanOldFolder, $rel);
            $oldCanonical = $this->pathNormalizer->buildCanonicalKey($oldVolume, $childOldPath, $profile->basePath);
            $this->deleteAcrossTargets($targets, $oldCanonical, $profile, $oldVolume, $childOldPath);
        }

        $newCanonical = $this->pathNormalizer->buildCanonicalKey($newVolume, $childNewPath, $profile->basePath);
        $this->deleteAcrossTargets($targets, $newCanonical, $profile, $newVolume, $childNewPath);
    }

    private function cleanupLiveFolderThumbnails(ProfileConfig $profile, VolumeConfig $volume, string $folderPath): void
    {
        $this->cleanupFolderTransition($profile, $volume, $folderPath, $volume, $folderPath, false);
    }
}
