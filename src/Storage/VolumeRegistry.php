<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Storage;

use DateTimeImmutable;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use Symfony\Contracts\Service\ResetInterface;
use WeakMap;

final class VolumeRegistry implements ResetInterface
{
    private const int MAX_DYNAMIC_MEMO_PER_VOLUME = 64;

    /** @var WeakMap<ProfileConfig, VolumeConfig> */
    private WeakMap $implicitVolumeMemo;

    /**
     * Resolved dynamic volumes keyed by raw volume instance, then `userId|Y-m-d`.
     *
     * @var WeakMap<VolumeConfig, array<string, VolumeConfig>>
     */
    private WeakMap $dynamicVolumeMemo;

    /**
     * Memoized list of all resolved volumes keyed by dynamic scope signature.
     *
     * @var array<string, list<VolumeConfig>>
     */
    private array $allResolvedVolumesMemo = [];

    public function __construct(
        private readonly ConfigProviderInterface $configProvider,
        private readonly StorageFactoryInterface $storageFactory,
        private readonly DynamicPathResolver $pathResolver = new DynamicPathResolver(),
    ) {
        $this->implicitVolumeMemo = new WeakMap();
        $this->dynamicVolumeMemo = new WeakMap();
    }

    public function reset(): void
    {
        $this->implicitVolumeMemo = new WeakMap();
        $this->dynamicVolumeMemo = new WeakMap();
        $this->allResolvedVolumesMemo = [];
    }

    public function getDynamicScopeKey(?ProfileConfig $profile = null): string
    {
        $base = $this->pathResolver->getCurrentUserId() . '|' . date('Y-m-d');
        if ($profile === null || !$profile->isUserScopeEnabled()) {
            return $base;
        }
        if ($this->pathResolver->canBypassUserScope($profile)) {
            return $base . '|bypass:' . $profile->name;
        }

        try {
            $tenantKey = $this->pathResolver->getCurrentUserKeyForProfile($profile) ?? 'bypass';
        } catch (AccessDeniedException) {
            $tenantKey = 'anon_denied';
        }

        return $base . '|scope:' . $profile->name . ':' . $tenantKey;
    }

    /**
     * Resolves dynamic tokens and optional profile `user_scope` isolation on an already-fetched
     * raw volume (from `getRawVolumeForProfile()`) so callers needing both raw and resolved
     * definitions avoid a second profile/config lookup.
     */
    public function resolveRawVolume(VolumeConfig $rawVolume, ?ProfileConfig $profile = null, ?DateTimeImmutable $fixedDate = null): VolumeConfig
    {
        return $this->resolveDynamicVolume($rawVolume, $fixedDate, null, $profile);
    }

    public function getStorageFactory(): StorageFactoryInterface
    {
        return $this->storageFactory;
    }

    public function isManagedLocalVolume(VolumeConfig $volume): bool
    {
        return $volume->isLocalFilesystem()
            && $volume->path !== null
            && $volume->path !== ''
            && $this->storageFactory instanceof FlysystemStorageFactory;
    }

    public function resolveManagedLocalFileDirect(
        VolumeConfig $volume,
        string $cleanPath,
        ?string $resolvedRootReal = null,
    ): ?string {
        if (!$this->isManagedLocalVolume($volume) || $volume->path === null) {
            return null;
        }

        return PathNormalizer::resolveConfinedLocalFile($volume->path, $cleanPath, $resolvedRootReal);
    }

    public function resolveManagedLocalDirectoryDirect(
        VolumeConfig $volume,
        string $cleanDir = '',
        ?string $resolvedRootReal = null,
    ): ?string {
        if (!$this->isManagedLocalVolume($volume) || $volume->path === null) {
            return null;
        }

        return PathNormalizer::resolveConfinedLocalDirectory($volume->path, $cleanDir, $resolvedRootReal);
    }

    public function isManagedLocalFilesystem(VolumeConfig $volume, FilesystemOperator $filesystem): bool
    {
        return $volume->isLocalFilesystem()
            && $volume->path !== null
            && $volume->path !== ''
            && $this->storageFactory instanceof FlysystemStorageFactory
            && $this->storageFactory->isManagedLocalFilesystem($filesystem);
    }

    public function resolveManagedLocalFile(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanPath,
        ?string $resolvedRootReal = null,
    ): ?string {
        if (!$this->isManagedLocalFilesystem($volume, $filesystem) || $volume->path === null) {
            return null;
        }

        return PathNormalizer::resolveConfinedLocalFile($volume->path, $cleanPath, $resolvedRootReal);
    }

    public function resolveManagedLocalDirectory(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanDir = '',
        ?string $resolvedRootReal = null,
    ): ?string {
        if (!$this->isManagedLocalFilesystem($volume, $filesystem) || $volume->path === null) {
            return null;
        }

        return PathNormalizer::resolveConfinedLocalDirectory($volume->path, $cleanDir, $resolvedRootReal);
    }

    /**
     * @return array{local: list<VolumeConfig>, network: list<VolumeConfig>}
     */
    public function getGroupedVolumes(ProfileConfig $profile): array
    {
        $grouped = ['local' => [], 'network' => []];

        foreach ($this->getVolumesForProfile($profile) as $volume) {
            if ($volume->isNetwork()) {
                $grouped['network'][] = $volume;
            } else {
                $grouped['local'][] = $volume;
            }
        }

        return $grouped;
    }

    /**
     * Returns raw (unresolved) volume definitions for inspecting dynamic placeholders (e.g. CLI orphan protection).
     *
     * @return list<VolumeConfig>
     */
    public function getRawVolumesForProfile(ProfileConfig $profile): array
    {
        if ($profile->volumes === []) {
            return [$this->createImplicitVolume($profile)];
        }

        $volumes = [];
        foreach ($profile->volumes as $volumeName) {
            $volumes[] = $this->configProvider->getVolume($volumeName);
        }

        return $volumes;
    }

    /**
     * Returns all globally configured and implicit profile volumes with dynamic tokens resolved for physical-path overlap checks.
     *
     * @return list<VolumeConfig>
     */
    public function getAllResolvedVolumes(?DateTimeImmutable $fixedDate = null): array
    {
        $snapshotDate = $fixedDate ?? new DateTimeImmutable();
        $configuredVolumes = $this->configProvider->getVolumes();
        $profileNames = $this->configProvider->getProfileNames();
        $memoKey = $this->pathResolver->getCurrentUserId() . '|' . $snapshotDate->format('Y-m-d');
        $profiles = [];
        foreach ($profileNames as $profileName) {
            $profile = $this->configProvider->getProfile($profileName);
            $profiles[] = $profile;
            if ($profile->isUserScopeEnabled()) {
                if ($this->pathResolver->canBypassUserScope($profile)) {
                    $memoKey .= '|' . $profile->name . ':bypass';
                } else {
                    try {
                        $tenantKey = $this->pathResolver->getCurrentUserKeyForProfile($profile) ?? 'bypass';
                    } catch (AccessDeniedException) {
                        $tenantKey = 'anon_denied';
                    }
                    $memoKey .= '|' . $profile->name . ':' . $tenantKey;
                }
            }
        }
        if (isset($this->allResolvedVolumesMemo[$memoKey])) {
            return $this->allResolvedVolumesMemo[$memoKey];
        }

        $volumes = [];
        $seen = [];
        $addVolume = static function (VolumeConfig $resolved) use (&$volumes, &$seen): void {
            $prefix = is_string($resolved->driverOptions['prefix'] ?? null) ? $resolved->driverOptions['prefix'] : '';
            $bucket = is_string($resolved->driverOptions['bucket'] ?? null) ? $resolved->driverOptions['bucket'] : '';
            $service = is_string($resolved->driverOptions['service'] ?? null) ? $resolved->driverOptions['service'] : '';
            $endpoint = PathNormalizer::normalizeS3Endpoint((string) (is_string($resolved->driverOptions['endpoint'] ?? null) ? $resolved->driverOptions['endpoint'] : ''));
            $key = $resolved->name . "\0" . $resolved->driver . "\0" . ($resolved->path ?? '') . "\0" . $prefix . "\0" . $bucket . "\0" . $service . "\0" . $endpoint;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $volumes[] = $resolved;
            }
        };

        foreach ($configuredVolumes as $raw) {
            $addVolume($this->resolveDynamicVolume($raw, $snapshotDate));
        }

        foreach ($profiles as $profile) {
            if ($profile->volumes === []) {
                $implicit = $this->createImplicitVolume($profile);
                if ($profile->isUserScopeEnabled()) {
                    try {
                        $addVolume($this->resolveDynamicVolume($implicit, $snapshotDate, null, $profile));
                    } catch (AccessDeniedException) {
                        $addVolume($this->resolveDynamicVolume($implicit, $snapshotDate));
                    }
                } else {
                    $addVolume($this->resolveDynamicVolume($implicit, $snapshotDate));
                }
                continue;
            }
            if ($profile->isUserScopeEnabled()) {
                foreach ($profile->volumes as $volName) {
                    if (isset($configuredVolumes[$volName])) {
                        try {
                            $addVolume($this->resolveDynamicVolume($configuredVolumes[$volName], $snapshotDate, null, $profile));
                        } catch (AccessDeniedException) {
                            // Unscoped base volume is already included above when unauthenticated.
                        }
                    }
                }
            }
        }

        if (count($this->allResolvedVolumesMemo) >= self::MAX_DYNAMIC_MEMO_PER_VOLUME) {
            array_shift($this->allResolvedVolumesMemo);
        }
        $this->allResolvedVolumesMemo[$memoKey] = $volumes;

        return $volumes;
    }

    public function hasDynamicOrUserScopedProfiles(): bool
    {
        foreach ($this->configProvider->getProfileNames() as $profileName) {
            $profile = $this->configProvider->getProfile($profileName);
            if ($profile->isUserScopeEnabled()) {
                return true;
            }
            if (str_contains($profile->path, '{')) {
                return true;
            }
        }

        foreach ($this->configProvider->getVolumes() as $volume) {
            if ($volume->path !== null && str_contains($volume->path, '{')) {
                return true;
            }
            $prefix = $volume->driverOptions['prefix'] ?? null;
            if (is_string($prefix) && str_contains($prefix, '{')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns volume definitions with dynamic tokens ({user_id}, {Y}, {m}, {d}) resolved
     * so canonical cache keys, metadata keys, thumbnails, and public URLs are strictly tenant-isolated.
     *
     * @return list<VolumeConfig>
     */
    public function getVolumesForProfile(ProfileConfig $profile): array
    {
        return array_map(
            fn (VolumeConfig $raw): VolumeConfig => $this->resolveDynamicVolume($raw, null, null, $profile),
            $this->getRawVolumesForProfile($profile),
        );
    }

    public function getVolumeForProfile(ProfileConfig $profile, ?string $volumeName = null): VolumeConfig
    {
        return $this->resolveDynamicVolume($this->getRawVolumeForProfile($profile, $volumeName), null, null, $profile);
    }

    public function getRawVolumeForProfile(ProfileConfig $profile, ?string $volumeName = null): VolumeConfig
    {
        if ($profile->volumes === []) {
            $implicit = $this->createImplicitVolume($profile);
            if ($volumeName === null || $volumeName === '' || $volumeName === $implicit->name) {
                return $implicit;
            }

            throw new FileManagerException(sprintf('Volume "%s" is not attached to profile "%s".', $volumeName, $profile->name), 'errors.volume_not_attached', ['%volume%' => $volumeName, '%profile%' => $profile->name]);
        }

        if ($volumeName === null || $volumeName === '') {
            return $this->configProvider->getVolume($profile->volumes[0]);
        }

        if (in_array($volumeName, $profile->volumes, true)) {
            return $this->configProvider->getVolume($volumeName);
        }

        throw new FileManagerException(sprintf('Volume "%s" is not attached to profile "%s".', $volumeName, $profile->name), 'errors.volume_not_attached', ['%volume%' => $volumeName, '%profile%' => $profile->name]);
    }

    public function getVolumeForProfileWithContext(
        ProfileConfig $profile,
        ?string $volumeName = null,
        ?DateTimeImmutable $fixedDate = null,
        ?string $overrideUserId = null,
        ?string $overrideScopeKey = null,
    ): VolumeConfig {
        $raw = $this->getRawVolumeForProfile($profile, $volumeName);

        return $this->resolveDynamicVolume($raw, $fixedDate, $overrideUserId, $profile, $overrideScopeKey);
    }

    public function getFilesystem(ProfileConfig $profile, ?string $volumeName = null): FilesystemOperator
    {
        return $this->storageFactory->create($this->getVolumeForProfile($profile, $volumeName));
    }

    public function getFilesystemWithContext(
        ProfileConfig $profile,
        ?string $volumeName = null,
        ?DateTimeImmutable $fixedDate = null,
        ?string $overrideUserId = null,
        ?string $overrideScopeKey = null,
    ): FilesystemOperator {
        return $this->storageFactory->create(
            $this->getVolumeForProfileWithContext($profile, $volumeName, $fixedDate, $overrideUserId, $overrideScopeKey),
        );
    }

    private function resolveDynamicVolume(
        VolumeConfig $volume,
        ?DateTimeImmutable $fixedDate = null,
        ?string $overrideUserId = null,
        ?ProfileConfig $profile = null,
        ?string $overrideScopeKey = null,
    ): VolumeConfig {
        $hasDynamicPath = $volume->path !== null && DynamicPathResolver::containsDynamicTokens($volume->path);
        $hasDynamicUrl = $volume->urlPrefix !== null && DynamicPathResolver::containsDynamicTokens($volume->urlPrefix);
        $rawPrefix = $volume->driverOptions['prefix'] ?? null;
        $hasDynamicPrefix = is_string($rawPrefix) && DynamicPathResolver::containsDynamicTokens($rawPrefix);
        $effectiveScopeOverride = $overrideScopeKey ?? $overrideUserId;
        $scopeSubpath = $profile !== null && $profile->isUserScopeEnabled()
            ? $this->pathResolver->resolveUserScopeSubpath($profile, $effectiveScopeOverride)
            : null;

        if (!$hasDynamicPath && !$hasDynamicUrl && !$hasDynamicPrefix && $scopeSubpath === null) {
            return $volume;
        }

        if ($fixedDate !== null || $overrideUserId !== null || $overrideScopeKey !== null) {
            $resolved = $this->buildResolvedVolume($volume, $hasDynamicPath, $hasDynamicUrl, $hasDynamicPrefix, $fixedDate, $overrideUserId);

            return $scopeSubpath !== null ? $this->applyUserScopeToVolume($resolved, $scopeSubpath) : $resolved;
        }

        $snapshotDate = new DateTimeImmutable();
        $memoKey = $this->pathResolver->getCurrentUserId()
            . '|' . $snapshotDate->format('Y-m-d')
            . ($scopeSubpath !== null ? '|scope:' . $scopeSubpath : '');
        $perVolume = $this->dynamicVolumeMemo[$volume] ?? [];
        if (isset($perVolume[$memoKey])) {
            return $perVolume[$memoKey];
        }

        $resolved = $this->buildResolvedVolume($volume, $hasDynamicPath, $hasDynamicUrl, $hasDynamicPrefix, $snapshotDate, null);
        if ($scopeSubpath !== null) {
            $resolved = $this->applyUserScopeToVolume($resolved, $scopeSubpath);
        }
        if (count($perVolume) >= self::MAX_DYNAMIC_MEMO_PER_VOLUME) {
            $perVolume = [];
        }
        $perVolume[$memoKey] = $resolved;
        $this->dynamicVolumeMemo[$volume] = $perVolume;

        return $resolved;
    }

    private function applyUserScopeToVolume(VolumeConfig $volume, string $scopeSubpath): VolumeConfig
    {
        $cleanScope = trim(str_replace('\\', '/', $scopeSubpath), '/');
        if ($cleanScope === '') {
            return $volume;
        }

        $newPath = $volume->path;
        if ($volume->isLocalFilesystem() && $newPath !== null && $newPath !== '') {
            $newPath = rtrim($newPath, '/\\') . '/' . $cleanScope;
        }

        $newUrlPrefix = $volume->urlPrefix;
        if ($newUrlPrefix !== null && trim($newUrlPrefix) !== '') {
            $newUrlPrefix = rtrim($newUrlPrefix, '/') . '/' . $cleanScope;
        }

        $options = $volume->driverOptions;
        if (!$volume->isLocalFilesystem()) {
            $existingPrefix = is_string($options['prefix'] ?? null)
                ? trim(str_replace('\\', '/', $options['prefix']), '/')
                : '';
            $options['prefix'] = $existingPrefix !== '' ? $existingPrefix . '/' . $cleanScope : $cleanScope;
        }

        $scopeBasePath = $volume->isLocalFilesystem()
            ? ($volume->scopeBasePath ?? $volume->path)
            : null;
        $userScopeSubpath = null;
        if ($volume->isLocalFilesystem()) {
            $userScopeSubpath = ($volume->userScopeSubpath !== null && $volume->userScopeSubpath !== '')
                ? $volume->userScopeSubpath . '/' . $cleanScope
                : $cleanScope;
        }

        return new VolumeConfig(
            name: $volume->name,
            label: $volume->label,
            group: $volume->group,
            driver: $volume->driver,
            path: $newPath,
            urlPrefix: $newUrlPrefix,
            private: $volume->private,
            driverOptions: $options,
            icon: $volume->icon,
            cacheTtl: $volume->cacheTtl,
            uploadMaxSize: $volume->uploadMaxSize,
            scopeBasePath: $scopeBasePath,
            userScopeSubpath: $userScopeSubpath,
        );
    }

    private function buildResolvedVolume(
        VolumeConfig $volume,
        bool $hasDynamicPath,
        bool $hasDynamicUrl,
        bool $hasDynamicPrefix,
        ?DateTimeImmutable $fixedDate,
        ?string $overrideUserId,
    ): VolumeConfig {
        $options = $volume->driverOptions;
        $rawPrefix = $options['prefix'] ?? null;
        if ($hasDynamicPrefix && is_string($rawPrefix)) {
            $options['prefix'] = $this->pathResolver->resolve($rawPrefix, $fixedDate, $overrideUserId);
        }

        return new VolumeConfig(
            name: $volume->name,
            label: $volume->label,
            group: $volume->group,
            driver: $volume->driver,
            path: $hasDynamicPath && $volume->path !== null ? $this->pathResolver->resolve($volume->path, $fixedDate, $overrideUserId) : $volume->path,
            urlPrefix: $hasDynamicUrl && $volume->urlPrefix !== null ? $this->pathResolver->resolve($volume->urlPrefix, $fixedDate, $overrideUserId) : $volume->urlPrefix,
            private: $volume->private,
            driverOptions: $options,
            icon: $volume->icon,
            cacheTtl: $volume->cacheTtl,
            uploadMaxSize: $volume->uploadMaxSize,
        );
    }

    private function createImplicitVolume(ProfileConfig $profile): VolumeConfig
    {
        if (isset($this->implicitVolumeMemo[$profile])) {
            return $this->implicitVolumeMemo[$profile];
        }

        $group = $profile->driver === 'LocalFileSystem' ? 'local' : 'network';

        $implicit = new VolumeConfig(
            name: $profile->name,
            label: \LiveUX\FileManagerBundle\Util\UnicodeHelper::mbUcfirst(str_replace(['_', '-'], ' ', $profile->name)),
            group: $group,
            driver: $profile->driver,
            path: $profile->path !== '' ? $profile->path : null,
            urlPrefix: $profile->urlPrefix,
            private: $profile->private,
            driverOptions: $profile->driverOptions,
        );
        $this->implicitVolumeMemo[$profile] = $implicit;

        return $implicit;
    }
}
