<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Command;

use League\Flysystem\FilesystemException;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'file-manager:thumbs:clear',
    description: 'Clears generated thumbnail cache globally, for a specific profile/volume/path, or removes orphaned thumbnails.',
)]
final class ThumbnailClearCommand extends Command
{
    public function __construct(
        private readonly ConfigProviderInterface $configProvider,
        private readonly ThumbnailManager $thumbnailManager,
        private readonly ProfileFileScanner $scanner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::OPTIONAL, 'Optional profile name to clear (clears all profiles if omitted)')
            ->addOption('volume', null, InputOption::VALUE_REQUIRED, 'Optional volume name filter')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Optional subfolder path filter')
            ->addOption('orphans', null, InputOption::VALUE_NONE, 'Only remove orphaned thumbnails whose original image no longer exists')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview how many thumbnails would be deleted without removing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profileArg = $input->getArgument('profile');
        $volumeOpt = $input->getOption('volume');
        $pathOpt = $input->getOption('path');
        $orphansOnly = (bool) $input->getOption('orphans');
        $dryRun = (bool) $input->getOption('dry-run');

        $profileName = is_string($profileArg) && trim($profileArg) !== '' ? trim($profileArg) : null;
        $volumeFilter = is_string($volumeOpt) && trim($volumeOpt) !== '' ? trim($volumeOpt) : null;
        $subPath = is_string($pathOpt) ? trim($pathOpt) : '';

        try {
            $profiles = $this->scanner->resolveTargetProfiles($profileName);
        } catch (FileManagerException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        if ($orphansOnly) {
            if ($volumeFilter !== null || $subPath !== '') {
                $io->error('Cannot combine --orphans with --volume or --path filters (orphan cleanup scans full cache directories).');

                return Command::FAILURE;
            }
            try {
                $deleted = $this->clearOrphansForProfiles($profiles, $dryRun, $io);
            } catch (FileManagerException|FilesystemException $e) {
                $io->error((new CloudErrorClassifier())->sanitizeDiagnosticText($e->getMessage()));

                return Command::FAILURE;
            }
            $this->reportSummary($io, $deleted, $dryRun, 'orphaned thumbnail');

            return Command::SUCCESS;
        }

        try {
            $deleted = $this->clearThumbnails($profiles, $profileName, $volumeFilter, $subPath, $dryRun, $io);
        } catch (FileManagerException|FilesystemException $e) {
            $io->error((new CloudErrorClassifier())->sanitizeDiagnosticText($e->getMessage()));

            return Command::FAILURE;
        }

        $this->reportSummary($io, $deleted, $dryRun, 'cached thumbnail');

        return Command::SUCCESS;
    }

    /**
     * @param list<ProfileConfig> $profiles
     */
    private function clearThumbnails(
        array $profiles,
        ?string $profileName,
        ?string $volumeFilter,
        string $subPath,
        bool $dryRun,
        SymfonyStyle $io,
    ): int {
        $hasScopedFilter = $volumeFilter !== null || $subPath !== '';
        if ($subPath !== '') {
            (new PathNormalizer())->normalize($subPath);
        }

        $dirShareCounts = $this->countCacheDirUsage();
        $wholeDirCandidates = [];
        $clearedDirs = [];
        $deleted = 0;
        $matchedAnyVolume = false;

        foreach ($profiles as $profile) {
            if (!$profile->isThumbnailEnabled()) {
                continue;
            }
            $cacheDir = (string) ($profile->thumbnail['cache_dir'] ?? '');
            if ($cacheDir === '') {
                continue;
            }

            $normalizedDir = $this->normalizeDirKey($cacheDir);
            $isSharedDir = $this->isDirShared($normalizedDir, $dirShareCounts);
            $canWipeWholeDir = !$hasScopedFilter && ($profileName === null || !$isSharedDir);

            if ($canWipeWholeDir) {
                $matchedAnyVolume = true;
                $wholeDirCandidates[$normalizedDir] = $cacheDir;
                continue;
            }

            try {
                $targetVolumes = $this->scanner->resolveTargetVolumes($profile, $volumeFilter);
            } catch (FileManagerException $e) {
                if ($profileName === null && $volumeFilter !== null) {
                    continue;
                }

                throw $e;
            }

            $matchedAnyVolume = true;
            $deleted += $this->clearScopedProfileThumbnails($profile, $targetVolumes, $subPath, $dryRun, $io);
        }

        if ($wholeDirCandidates !== []) {
            uksort($wholeDirCandidates, static fn (int|string $a, int|string $b): int => strlen((string) $a) <=> strlen((string) $b));
            foreach ($wholeDirCandidates as $normalizedDir => $cacheDir) {
                $normalizedDirStr = (string) $normalizedDir;
                if (!isset($clearedDirs[$normalizedDirStr]) && !$this->isCoveredByClearedDir($normalizedDirStr, $clearedDirs)) {
                    $clearedDirs[$normalizedDirStr] = true;
                    $deleted += $this->thumbnailManager->clearCacheDir($cacheDir, $dryRun);
                }
            }
        }

        if ($volumeFilter !== null && !$matchedAnyVolume) {
            throw new FileManagerException(sprintf('Volume "%s" is not attached to any matched profile.', $volumeFilter));
        }

        return $deleted;
    }

    /**
     * @param list<VolumeConfig> $targetVolumes
     */
    private function clearScopedProfileThumbnails(
        ProfileConfig $profile,
        array $targetVolumes,
        string $subPath,
        bool $dryRun,
        ?SymfonyStyle $io = null,
    ): int {
        $deleted = 0;
        foreach ($targetVolumes as $volume) {
            if ($this->scanner->volumeUsesUserIdToken($profile, $volume->name)) {
                $io?->note(sprintf(
                    'Skipped profile "%s" volume "%s": uses user_scope / {user_id} isolation.',
                    $profile->name,
                    $volume->name,
                ));
                continue;
            }
            if ($this->scanner->volumeUsesDateTokens($profile, $volume->name)) {
                $io?->warning(sprintf(
                    'Profile "%s" volume "%s" uses dynamic date tokens; only the current date path is scanned.',
                    $profile->name,
                    $volume->name,
                ));
            }
            foreach ($this->scanner->iterateRasterImages($profile, $volume, $subPath, FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS) as $img) {
                if ($this->thumbnailManager->deleteCachedThumbnailIfPresent($profile, $img['canonical'], $dryRun)) {
                    ++$deleted;
                }
            }
        }

        return $deleted;
    }

    /**
     * @param list<ProfileConfig> $targetProfiles
     */
    private function clearOrphansForProfiles(array $targetProfiles, bool $dryRun, SymfonyStyle $io): int
    {
        $rawTargetDirs = [];
        foreach ($targetProfiles as $profile) {
            if (!$profile->isThumbnailEnabled()) {
                continue;
            }
            $cacheDir = (string) ($profile->thumbnail['cache_dir'] ?? '');
            if ($cacheDir !== '') {
                $rawTargetDirs[$this->normalizeDirKey($cacheDir)] = $cacheDir;
            }
        }

        if ($rawTargetDirs === []) {
            return 0;
        }

        uksort($rawTargetDirs, static fn (int|string $a, int|string $b): int => strlen((string) $a) <=> strlen((string) $b));
        $targetDirs = [];
        $keptTargetKeys = [];
        foreach ($rawTargetDirs as $dirKey => $cacheDir) {
            $dirKeyStr = (string) $dirKey;
            if (!$this->isCoveredByClearedDir($dirKeyStr, $keptTargetKeys)) {
                $targetDirs[$dirKeyStr] = $cacheDir;
                $keptTargetKeys[$dirKeyStr] = true;
            }
        }

        // Two-pass grouping: first mark ALL cache directories shared by thumbnail-enabled profiles with
        // dynamic tokens so static profiles sharing an unsafe dir never trigger unnecessary volume/S3 scans.
        $unsafeDirs = [];
        /** @var list<array{profile: ProfileConfig, cacheDir: string, matchedTargets: list<string>}> $safeProfiles */
        $safeProfiles = [];
        foreach ($this->configProvider->getProfileNames() as $name) {
            $profile = $this->configProvider->getProfile($name);
            if (!$profile->isThumbnailEnabled()) {
                continue;
            }
            $cacheDir = (string) ($profile->thumbnail['cache_dir'] ?? '');
            $dirKey = $cacheDir !== '' ? $this->normalizeDirKey($cacheDir) : '';
            if ($dirKey === '') {
                continue;
            }
            $matchedTargets = $this->findOverlappingDirKeys($dirKey, $targetDirs);
            if ($matchedTargets === []) {
                continue;
            }

            if ($this->profileUsesDynamicVolumeTokens($profile)) {
                foreach ($matchedTargets as $targetKey) {
                    $unsafeDirs[$targetKey] = $profile->name;
                }
                continue;
            }

            $safeProfiles[] = [
                'profile' => $profile,
                'cacheDir' => $cacheDir,
                'matchedTargets' => $matchedTargets,
            ];
        }

        /** @var array<string, array{representative: ProfileConfig, volume: VolumeConfig, profiles: array<string, ProfileConfig>}> $scanGroups */
        $scanGroups = [];
        /** @var array<string, array{rawPrefix: string, realPrefix: string}> $resolvedCachePrefixes */
        $resolvedCachePrefixes = [];

        foreach ($safeProfiles as $entry) {
            $hasSafeTarget = false;
            foreach ($entry['matchedTargets'] as $targetKey) {
                if (!isset($unsafeDirs[$targetKey])) {
                    $hasSafeTarget = true;
                    break;
                }
            }
            if (!$hasSafeTarget) {
                continue;
            }

            $profile = $entry['profile'];
            $cacheDir = $entry['cacheDir'];
            $rawNorm = rtrim(str_replace('\\', '/', $cacheDir), '/');
            $realDir = realpath($cacheDir);
            $realNorm = rtrim(str_replace('\\', '/', is_string($realDir) ? $realDir : $cacheDir), '/');
            $resolvedCachePrefixes[$profile->name] = ['rawPrefix' => $rawNorm, 'realPrefix' => $realNorm];

            foreach ($this->scanner->resolveTargetVolumes($profile, null) as $volume) {
                $volScanKey = $this->buildOrphanVolumeScanKey($profile, $volume);
                if (!isset($scanGroups[$volScanKey])) {
                    $scanGroups[$volScanKey] = [
                        'representative' => $profile,
                        'volume' => $volume,
                        'profiles' => [],
                    ];
                }
                $scanGroups[$volScanKey]['profiles'][$profile->name] = $profile;
            }
        }

        // Collect existing cached thumbnail files once per target dir (O(cached_thumbs) RAM, single walk).
        $existingCacheFiles = [];
        /** @var array<string, array<string, true>> $existingByDir */
        $existingByDir = [];
        foreach ($targetDirs as $dirKey => $cacheDir) {
            if (isset($unsafeDirs[$dirKey])) {
                continue;
            }
            $dirFiles = $this->thumbnailManager->collectManagedCacheFiles($cacheDir);
            $existingByDir[$dirKey] = $dirFiles;
            foreach ($dirFiles as $cachedKey => $flag) {
                $existingCacheFiles[$cachedKey] = $flag;
            }
        }

        $validPaths = [];
        if ($existingCacheFiles !== []) {
            foreach ($scanGroups as $group) {
                $this->collectValidOrphanPathsForGroup(
                    $group['representative'],
                    $group['volume'],
                    array_values($group['profiles']),
                    $resolvedCachePrefixes,
                    $existingCacheFiles,
                    $validPaths,
                );
            }
        }

        $deleted = 0;
        foreach ($targetDirs as $dirKey => $cacheDir) {
            if (isset($unsafeDirs[$dirKey])) {
                $io->warning(sprintf(
                    'Skipping orphan cleanup for "%s": profile "%s" uses user_scope or dynamic path tokens ({user_id}/{Y}/{m}/{d}) and cannot be safely enumerated in CLI.',
                    $cacheDir,
                    $unsafeDirs[$dirKey],
                ));
                continue;
            }
            $deleted += $this->thumbnailManager->purgeOrphansFromIndex($cacheDir, $existingByDir[$dirKey] ?? [], $validPaths, $dryRun);
        }

        return $deleted;
    }

    private function buildOrphanVolumeScanKey(ProfileConfig $profile, VolumeConfig $volume): string
    {
        $endpoint = is_string($volume->driverOptions['endpoint'] ?? null)
            ? PathNormalizer::normalizeS3Endpoint($volume->driverOptions['endpoint'])
            : '';
        $service = is_string($volume->driverOptions['service'] ?? null)
            ? trim($volume->driverOptions['service'])
            : '';
        $trashDir = is_string($profile->trash['directory'] ?? null)
            ? trim($profile->trash['directory'])
            : '.trash';
        $physicalLocation = $volume->isLocalFilesystem()
            ? (string) ($volume->path ?? '')
            : implode('|', [
                (string) ($volume->driverOptions['bucket'] ?? ''),
                (string) ($volume->driverOptions['prefix'] ?? ''),
                $endpoint,
                $service,
            ]);

        return $volume->driver
            . '|' . $physicalLocation
            . '|' . trim(str_replace('\\', '/', $profile->basePath), '/')
            . '|' . ($profile->ignoreDotFiles ? '1' : '0')
            . '|' . $trashDir
            . '|' . json_encode($profile->excludePatterns, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Streams a volume once and marks matching existing cache files as valid without storing all
     * source canonicals in RAM or issuing per-image `is_file()`/`realpath()` syscalls.
     *
     * @param list<ProfileConfig>                                         $profiles
     * @param array<string, array{rawPrefix: string, realPrefix: string}> $resolvedCachePrefixes
     * @param array<string, true>                                         $existingCacheFiles
     * @param array<string, true>                                         $validPaths
     */
    private function collectValidOrphanPathsForGroup(
        ProfileConfig $representative,
        VolumeConfig $volume,
        array $profiles,
        array $resolvedCachePrefixes,
        array $existingCacheFiles,
        array &$validPaths,
    ): void {
        foreach ($this->scanner->iterateRasterImages($representative, $volume, '', FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS) as $img) {
            $canonical = $img['canonical'];
            foreach ($profiles as $profile) {
                $prefixInfo = $resolvedCachePrefixes[$profile->name] ?? null;
                foreach ($this->thumbnailManager->getCandidateCachedPaths($profile, $canonical) as $candidatePath) {
                    $normalized = str_replace('\\', '/', $candidatePath);
                    if (
                        $prefixInfo !== null
                        && $prefixInfo['rawPrefix'] !== $prefixInfo['realPrefix']
                        && str_starts_with($normalized, $prefixInfo['rawPrefix'] . '/')
                    ) {
                        $normalized = $prefixInfo['realPrefix'] . substr($normalized, strlen($prefixInfo['rawPrefix']));
                    }
                    if (isset($existingCacheFiles[$normalized])) {
                        $validPaths[$normalized] = true;
                    }
                }
            }
        }
    }

    private function profileUsesDynamicVolumeTokens(ProfileConfig $profile): bool
    {
        if ($profile->isUserScopeEnabled()) {
            return true;
        }

        if ($profile->volumes === []) {
            $prefix = is_string($profile->driverOptions['prefix'] ?? null) ? $profile->driverOptions['prefix'] : '';

            return DynamicPathResolver::containsDynamicTokens($profile->path)
                || DynamicPathResolver::containsDynamicTokens($prefix);
        }

        foreach ($profile->volumes as $volName) {
            $rawVol = $this->configProvider->getVolume($volName);
            $prefix = is_string($rawVol->driverOptions['prefix'] ?? null) ? $rawVol->driverOptions['prefix'] : '';
            if (
                ($rawVol->path !== null && DynamicPathResolver::containsDynamicTokens($rawVol->path))
                || DynamicPathResolver::containsDynamicTokens($prefix)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, int>
     */
    private function countCacheDirUsage(): array
    {
        $counts = [];
        foreach ($this->configProvider->getProfileNames() as $name) {
            $profile = $this->configProvider->getProfile($name);
            if (!$profile->isThumbnailEnabled()) {
                continue;
            }
            $dir = (string) ($profile->thumbnail['cache_dir'] ?? '');
            if ($dir === '') {
                continue;
            }
            $key = $this->normalizeDirKey($dir);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    private function normalizeDirKey(string $dir): string
    {
        $real = realpath($dir);
        $normalized = str_replace('\\', '/', rtrim($real !== false ? $real : $dir, '/\\'));

        return (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin')
            ? PathNormalizer::foldCaseInsensitivePath($normalized)
            : $normalized;
    }

    /**
     * @param array<string, int> $dirShareCounts
     */
    private function isDirShared(string $normalizedDir, array $dirShareCounts): bool
    {
        if (($dirShareCounts[$normalizedDir] ?? 0) > 1) {
            return true;
        }

        foreach (array_keys($dirShareCounts) as $otherDir) {
            $otherDirStr = (string) $otherDir;
            if ($otherDirStr !== $normalizedDir && $this->dirsOverlap($normalizedDir, $otherDirStr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $clearedDirs
     */
    private function isCoveredByClearedDir(string $normalizedDir, array $clearedDirs): bool
    {
        foreach (array_keys($clearedDirs) as $cleared) {
            $clearedStr = (string) $cleared;
            if ($clearedStr !== '' && str_starts_with($normalizedDir . '/', $clearedStr . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $targetDirs
     *
     * @return list<string>
     */
    private function findOverlappingDirKeys(string $dirKey, array $targetDirs): array
    {
        $matches = [];
        foreach (array_keys($targetDirs) as $targetKey) {
            $targetKeyStr = (string) $targetKey;
            if ($targetKeyStr === $dirKey || $this->dirsOverlap($dirKey, $targetKeyStr)) {
                $matches[] = $targetKeyStr;
            }
        }

        return $matches;
    }

    private function dirsOverlap(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }

        return str_starts_with($a . '/', $b . '/') || str_starts_with($b . '/', $a . '/');
    }

    private function reportSummary(SymfonyStyle $io, int $count, bool $dryRun, string $label): void
    {
        if ($dryRun) {
            $io->note(sprintf('[Dry-Run] Would remove %d %s file(s).', $count, $label));

            return;
        }

        $io->success(sprintf('Removed %d %s file(s).', $count, $label));
    }
}
