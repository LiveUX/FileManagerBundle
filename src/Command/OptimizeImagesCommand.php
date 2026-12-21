<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Command;

use League\Flysystem\FilesystemException;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\ImageOptimizer;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use WeakMap;

#[AsCommand(
    name: 'file-manager:images:optimize',
    description: 'Retroactively optimizes existing raster images (JPEG/PNG/WebP) according to profile image_optimization settings.',
)]
final class OptimizeImagesCommand extends Command
{
    private const int MAX_SOURCE_BYTES = 26_214_400; // 25 MB safety cap
    private const array OPTIMIZABLE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    private readonly FileSecurityGuard $securityGuard;

    /** @var WeakMap<ProfileConfig, array{scope: string, volumes: list<VolumeConfig>}>|null */
    private ?WeakMap $profileVolumesCache = null;

    public function __construct(
        private readonly VolumeRegistry $volumeRegistry,
        private readonly ImageOptimizer $imageOptimizer,
        private readonly ThumbnailManager $thumbnailManager,
        private readonly DirectoryCacheManager $cacheManager,
        private readonly ProfileFileScanner $scanner,
        private readonly ?FolderMetadataStorageInterface $metadataStorage = null,
        private readonly PathNormalizer $pathNormalizer = new PathNormalizer(),
    ) {
        parent::__construct();
        $this->securityGuard = new FileSecurityGuard();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::OPTIONAL, 'Optional profile name (processes all profiles if omitted)')
            ->addOption('volume', null, InputOption::VALUE_REQUIRED, 'Optional volume name filter')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Optional subfolder path filter')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Optimize even when image_optimization.enabled is false on the profile')
            ->addOption('allow-webp-rename', null, InputOption::VALUE_NONE, 'Allow converting .jpg/.png filenames to .webp (may break existing DB URLs if not updated)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of images to process in this run')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulate optimization and display estimated savings without modifying files');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $diag = $this->imageOptimizer->getDiagnostics();
        if (!$diag['available']) {
            $io->warning('Neither PHP Imagick nor GD extension is available on this server. Image optimization skipped safely.');

            return Command::SUCCESS;
        }

        $this->profileVolumesCache = null;
        $profileArg = $input->getArgument('profile');
        $volumeOpt = $input->getOption('volume');
        $pathOpt = $input->getOption('path');
        $limitOpt = $input->getOption('limit');

        $profileName = is_string($profileArg) && trim($profileArg) !== '' ? trim($profileArg) : null;
        $volumeFilter = is_string($volumeOpt) && trim($volumeOpt) !== '' ? trim($volumeOpt) : null;
        $subPath = is_string($pathOpt) ? trim($pathOpt) : '';
        $force = (bool) $input->getOption('force');
        $allowWebpRename = (bool) $input->getOption('allow-webp-rename');
        $dryRun = (bool) $input->getOption('dry-run');
        $limit = 0;
        if ($limitOpt !== null) {
            $rawLimit = is_string($limitOpt) ? trim($limitOpt) : '';
            $limitDigits = ltrim($rawLimit, '0');
            $parsedLimit = $limitDigits !== '' ? filter_var($limitDigits, FILTER_VALIDATE_INT) : false;
            if (!ctype_digit($rawLimit) || $parsedLimit === false || $parsedLimit < 1) {
                $io->error(sprintf('Invalid --limit value "%s". Expected a positive integer.', (string) $limitOpt));

                return Command::FAILURE;
            }
            $limit = $parsedLimit;
        }

        try {
            $profiles = $this->scanner->resolveTargetProfiles($profileName);
        } catch (FileManagerException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->title(sprintf('LiveUX FileManager — Batch Image Optimization (driver=%s)', $diag['driver']));

        $rows = [];
        $totalOptimized = 0;
        $totalSkipped = 0;
        $totalSavedBytes = 0;
        $processedGlobal = 0;
        $matchedVolumes = 0;
        $seenPhysicalVolumes = [];

        foreach ($profiles as $profile) {
            $enabled = ($profile->imageOptimization['enabled'] ?? false) === true;
            if (!$enabled && !$force) {
                $io->note(sprintf('Skipping profile "%s" (image_optimization.enabled is false; pass --force to override).', $profile->name));
                continue;
            }

            $effectiveProfile = $this->buildEffectiveProfile($profile, $allowWebpRename);

            try {
                $volumes = $this->scanner->resolveTargetVolumes($profile, $volumeFilter);
            } catch (FileManagerException $e) {
                if ($profileName === null && $volumeFilter !== null) {
                    continue;
                }
                $io->error($e->getMessage());

                return Command::FAILURE;
            }

            foreach ($volumes as $volume) {
                ++$matchedVolumes;
                if ($this->scanner->volumeUsesUserIdToken($profile, $volume->name)) {
                    $io->note(sprintf('Skipping volume "%s" on profile "%s" (uses runtime {user_id} token).', $volume->name, $profile->name));
                    continue;
                }
                if ($this->scanner->volumeUsesDateTokens($profile, $volume->name)) {
                    $io->warning(sprintf('Volume "%s" on profile "%s" uses dynamic date tokens; only the current date path is optimized.', $volume->name, $profile->name));
                }
                $physKey = $this->buildPhysicalVolumeDedupKey($volume);
                if ($profileName === null && isset($seenPhysicalVolumes[$physKey])) {
                    continue;
                }
                $seenPhysicalVolumes[$physKey] = true;
                $volumeOptimizedCount = 0;
                try {
                    $stats = $this->optimizeVolume(
                        $io,
                        $profile,
                        $effectiveProfile,
                        $volume,
                        $subPath,
                        $dryRun,
                        $limit,
                        $processedGlobal,
                        $volumeOptimizedCount,
                    );
                } catch (FileManagerException|FilesystemException $e) {
                    if (!$dryRun && $volumeOptimizedCount > 0) {
                        $this->invalidateVolumeAndOverlaps($profile, $volume);
                    }
                    $io->error((new CloudErrorClassifier())->sanitizeDiagnosticText($e->getMessage()));

                    return Command::FAILURE;
                } catch (Throwable $e) {
                    if (!$dryRun && $volumeOptimizedCount > 0) {
                        $this->invalidateVolumeAndOverlaps($profile, $volume);
                    }

                    throw $e;
                }
                $rows[] = [
                    $profile->name,
                    $volume->name,
                    $stats['optimized'],
                    $stats['skipped'],
                    $this->scanner->formatBytes($stats['savedBytes']),
                ];
                $totalOptimized += $stats['optimized'];
                $totalSkipped += $stats['skipped'];
                $totalSavedBytes += $stats['savedBytes'];

                if (!$dryRun && $stats['optimized'] > 0) {
                    $this->invalidateVolumeAndOverlaps($profile, $volume);
                }

                if ($limit > 0 && $processedGlobal >= $limit) {
                    break 2;
                }
            }
        }

        if ($volumeFilter !== null && $matchedVolumes === 0) {
            $io->error(sprintf('Volume "%s" is not attached to any matched profile.', $volumeFilter));

            return Command::FAILURE;
        }

        if ($rows !== []) {
            $io->table(['Profile', 'Volume', 'Optimized', 'Skipped', 'Space Saved'], $rows);
        }

        $prefix = $dryRun ? '[Dry-Run] ' : '';
        $io->success(sprintf(
            '%sDone: %d optimized, %d skipped, %s saved.',
            $prefix,
            $totalOptimized,
            $totalSkipped,
            $this->scanner->formatBytes($totalSavedBytes),
        ));

        return Command::SUCCESS;
    }

    /**
     * @return array{optimized: int, skipped: int, savedBytes: int}
     */
    private function optimizeVolume(
        SymfonyStyle $io,
        ProfileConfig $originalProfile,
        ProfileConfig $effectiveProfile,
        VolumeConfig $volume,
        string $subPath,
        bool $dryRun,
        int $limit,
        int &$processedGlobal,
        int &$volumeOptimizedCount = 0,
    ): array {
        $filesystem = $this->volumeRegistry->getStorageFactory()->create($volume);
        $stats = ['optimized' => 0, 'skipped' => 0, 'savedBytes' => 0];
        $bar = $io->createProgressBar();
        $bar->start();

        $allTargetProfiles = $this->resolveAllProfilesSafely();
        $storageFactory = $this->volumeRegistry->getStorageFactory();
        $canBatchCloud = !$volume->isLocalFilesystem()
            && $storageFactory instanceof FlysystemStorageFactory
            && $storageFactory->canRunS3CommandPool($volume, $filesystem);
        $allowRename = ($effectiveProfile->imageOptimization['convert_to_webp'] ?? false) === true;

        $writtenPaths = [];
        /** @var list<array{old: string, new: string, exact?: bool}> $pendingLocalRelocations */
        $pendingLocalRelocations = [];
        /** @var list<array{path: string, canonical: string, extension: string, size: int}> $cloudChunk */
        $cloudChunk = [];
        $primaryException = null;
        try {
            foreach ($this->scanner->iterateRasterImages($originalProfile, $volume, $subPath, self::OPTIMIZABLE_EXTENSIONS) as $img) {
                if ($limit > 0 && $processedGlobal >= $limit) {
                    break;
                }
                if (isset($writtenPaths[$img['path']])) {
                    continue;
                }

                if ($img['size'] > self::MAX_SOURCE_BYTES) {
                    ++$stats['skipped'];
                    $bar->advance();
                    continue;
                }

                if ($canBatchCloud) {
                    $cloudChunk[] = $img;
                    $maxChunkSize = $limit > 0 ? min(12, max(1, $limit - $processedGlobal)) : 12;
                    if (count($cloudChunk) >= $maxChunkSize) {
                        $this->processCloudOptimizeChunk(
                            $filesystem,
                            $storageFactory,
                            $originalProfile,
                            $effectiveProfile,
                            $volume,
                            $cloudChunk,
                            $dryRun,
                            $allowRename,
                            $writtenPaths,
                            $allTargetProfiles,
                            $limit,
                            $processedGlobal,
                            $stats,
                            $bar,
                        );
                        $cloudChunk = [];
                    }
                    continue;
                }

                $saved = $this->optimizeSingleImage($filesystem, $originalProfile, $effectiveProfile, $volume, $img, $dryRun, $allowRename, $writtenPaths, $allTargetProfiles, $pendingLocalRelocations);
                if (count($pendingLocalRelocations) >= 50) {
                    $this->flushLocalMetadataRelocations($pendingLocalRelocations);
                }
                if ($saved !== null) {
                    ++$processedGlobal;
                    ++$stats['optimized'];
                    $stats['savedBytes'] += max(0, $saved);
                } else {
                    ++$stats['skipped'];
                }
                $bar->advance();
            }

            if ($cloudChunk !== [] && ($limit <= 0 || $processedGlobal < $limit) && $storageFactory instanceof FlysystemStorageFactory) {
                $this->processCloudOptimizeChunk(
                    $filesystem,
                    $storageFactory,
                    $originalProfile,
                    $effectiveProfile,
                    $volume,
                    $cloudChunk,
                    $dryRun,
                    $allowRename,
                    $writtenPaths,
                    $allTargetProfiles,
                    $limit,
                    $processedGlobal,
                    $stats,
                    $bar,
                );
            }
        } catch (Throwable $e) {
            $primaryException = $e;

            throw $e;
        } finally {
            $volumeOptimizedCount = $stats['optimized'];
            try {
                $this->flushLocalMetadataRelocations($pendingLocalRelocations);
            } catch (Throwable $flushError) {
                $io->warning((new CloudErrorClassifier())->sanitizeDiagnosticText($flushError->getMessage()));
                if ($primaryException === null) {
                    throw $flushError;
                }
            }
        }

        $bar->finish();
        $io->newLine(2);

        return $stats;
    }

    /**
     * @param list<array{path: string, canonical: string, extension: string, size: int}> $chunk
     * @param array<string, bool>                                                        $writtenPaths
     * @param list<ProfileConfig>                                                        $allTargetProfiles
     * @param array{optimized: int, skipped: int, savedBytes: int}                       $stats
     */
    private function processCloudOptimizeChunk(
        \League\Flysystem\FilesystemOperator $filesystem,
        FlysystemStorageFactory $storageFactory,
        ProfileConfig $originalProfile,
        ProfileConfig $effectiveProfile,
        VolumeConfig $volume,
        array $chunk,
        bool $dryRun,
        bool $allowRename,
        array &$writtenPaths,
        array $allTargetProfiles,
        int $limit,
        int &$processedGlobal,
        array &$stats,
        \Symfony\Component\Console\Helper\ProgressBar $bar,
    ): void {
        $targets = [];
        $tempFilesByPath = [];
        foreach ($chunk as $img) {
            $tmp = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_opt_');
            if ($tmp === false) {
                continue;
            }
            $tempFilesByPath[$img['path']] = $tmp;
            $targets[] = [
                'path' => $img['path'],
                'tempFile' => $tmp,
                'maxBytes' => self::MAX_SOURCE_BYTES,
            ];
        }

        /** @var list<array{img: array{path: string, canonical: string, extension: string, size: int}, targetPath: string, resultPath: string, contentType: string, renamed: bool, savedBytes: int}> $ready */
        $ready = [];
        /** @var array<string, true> $plannedTargets */
        $plannedTargets = [];
        $prefetchedWebpProbes = $allowRename ? $this->prefetchChunkWebpTargetHeads($storageFactory, $volume, $filesystem, $chunk) : ['heads' => [], 'dirs' => []];
        $prefetchedWebpHeads = $prefetchedWebpProbes['heads'];
        $prefetchedWebpDirs = $prefetchedWebpProbes['dirs'];
        try {
            $batch = count($targets) >= 2
                ? $storageFactory->batchDownloadS3ObjectsToTemp($volume, $targets, $filesystem, 6)
                : ['files' => [], 'oversized' => []];

            foreach ($chunk as $img) {
                if ($limit > 0 && ($processedGlobal + count($ready)) >= $limit) {
                    break;
                }
                if (isset($writtenPaths[$img['path']])) {
                    $bar->advance();
                    continue;
                }
                if (isset($batch['oversized'][$img['path']])) {
                    ++$stats['skipped'];
                    $bar->advance();
                    continue;
                }
                $tempFile = $tempFilesByPath[$img['path']] ?? null;
                $originalSize = isset($batch['files'][$img['path']]) ? $batch['files'][$img['path']] : null;
                if ($tempFile === null || $originalSize === null) {
                    if ($tempFile !== null) {
                        $originalSize = $this->copyBoundedStreamToTemp($filesystem, $img['path'], $tempFile);
                    }
                }
                if ($tempFile === null || $originalSize === null || $originalSize <= 0 || $originalSize > self::MAX_SOURCE_BYTES) {
                    ++$stats['skipped'];
                    $bar->advance();
                    continue;
                }

                $prepared = $this->prepareOptimizedTempFile(
                    $filesystem,
                    $originalProfile,
                    $effectiveProfile,
                    $img,
                    $tempFile,
                    $originalSize,
                    $allowRename,
                    $plannedTargets,
                    $writtenPaths,
                    $prefetchedWebpHeads,
                    $prefetchedWebpDirs,
                );
                if ($prepared === null) {
                    ++$stats['skipped'];
                    $bar->advance();
                    continue;
                }

                $plannedTargets[$prepared['targetPath']] = true;
                if ($dryRun) {
                    if ($allowRename && $prepared['renamed'] && $prepared['targetPath'] !== $img['path']) {
                        $writtenPaths[$prepared['targetPath']] = true;
                    }
                    ++$processedGlobal;
                    ++$stats['optimized'];
                    $stats['savedBytes'] += $prepared['savedBytes'];
                    $bar->advance();
                    continue;
                }

                $ready[] = $prepared + ['img' => $img];
                $bar->advance();
            }

            if (!$dryRun && $ready !== []) {
                $this->commitCloudOptimizedBatch($filesystem, $storageFactory, $originalProfile, $volume, $ready, $writtenPaths, $allTargetProfiles, $processedGlobal, $stats);
            }
        } finally {
            foreach ($tempFilesByPath as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /**
     * @param list<array{path: string, canonical: string, extension: string, size: int}> $chunk
     *
     * @return array{heads: array<string, array{exists: bool, size: int, lastModified: int}>, dirs: array<string, bool>}
     */
    private function prefetchChunkWebpTargetHeads(
        FlysystemStorageFactory $storageFactory,
        VolumeConfig $volume,
        \League\Flysystem\FilesystemOperator $filesystem,
        array $chunk,
    ): array {
        $candidateTargets = [];
        foreach ($chunk as $img) {
            if (strtolower($img['extension']) === 'webp') {
                continue;
            }
            $filename = PathNormalizer::basenameUtf8($img['path']);
            $dot = strrpos($filename, '.');
            if ($dot === false || $dot === 0) {
                continue;
            }
            $webpName = substr($filename, 0, $dot) . '.webp';
            $dir = PathNormalizer::dirnameUtf8($img['path']);
            $target = $dir === '' ? $webpName : $dir . '/' . $webpName;
            $candidateTargets[$target] = $target;
        }
        if (count($candidateTargets) < 2) {
            return ['heads' => [], 'dirs' => []];
        }

        $targetList = array_values($candidateTargets);
        $heads = $storageFactory->batchHeadS3Objects($volume, $targetList, $filesystem, 6);
        $missingHeadDirs = [];
        foreach ($targetList as $candidate) {
            if (!isset($heads[$candidate]) || !$heads[$candidate]['exists']) {
                $missingHeadDirs[] = $candidate;
            }
        }
        $dirs = count($missingHeadDirs) >= 2
            ? $storageFactory->batchCheckS3DirectoriesExist($volume, $missingHeadDirs, $filesystem, 6)
            : [];

        return ['heads' => $heads, 'dirs' => $dirs];
    }

    /**
     * @param list<array{img: array{path: string, canonical: string, extension: string, size: int}, targetPath: string, resultPath: string, contentType: string, renamed: bool, savedBytes: int}> $ready
     * @param array<string, bool>                                                                                                                                                                 $writtenPaths
     * @param list<ProfileConfig>                                                                                                                                                                 $allTargetProfiles
     * @param array{optimized: int, skipped: int, savedBytes: int}                                                                                                                                $stats
     */
    private function commitCloudOptimizedBatch(
        \League\Flysystem\FilesystemOperator $filesystem,
        FlysystemStorageFactory $storageFactory,
        ProfileConfig $originalProfile,
        VolumeConfig $volume,
        array $ready,
        array &$writtenPaths,
        array $allTargetProfiles,
        int &$processedGlobal,
        array &$stats,
    ): void {
        $objects = [];
        foreach ($ready as $entry) {
            $objects[] = [
                'path' => $entry['targetPath'],
                'sourceFile' => $entry['resultPath'],
                'contentType' => $entry['contentType'],
            ];
        }
        $written = count($objects) >= 2 ? $storageFactory->batchWriteS3Objects($volume, $objects, $filesystem, 6) : [];
        $persisted = [];
        $sourcesToDelete = [];
        foreach ($ready as $entry) {
            $ok = isset($written[$entry['targetPath']]);
            if (!$ok) {
                $outStream = @fopen($entry['resultPath'], 'rb');
                if ($outStream !== false) {
                    try {
                        $filesystem->writeStream($entry['targetPath'], $outStream);
                        $ok = true;
                    } catch (Throwable) {
                        $ok = false;
                    } finally {
                        if (is_resource($outStream)) {
                            fclose($outStream);
                        }
                    }
                }
            }
            if (!$ok) {
                ++$stats['skipped'];
                continue;
            }
            if ($entry['renamed'] && $entry['targetPath'] !== $entry['img']['path']) {
                $writtenPaths[$entry['targetPath']] = true;
                $sourcesToDelete[] = $entry['img']['path'];
            }
            ++$processedGlobal;
            ++$stats['optimized'];
            $stats['savedBytes'] += $entry['savedBytes'];
            $persisted[] = $entry;
        }

        $deletedMap = count($sourcesToDelete) >= 2
            ? $storageFactory->batchDeleteS3Objects($volume, $sourcesToDelete, $filesystem)
            : [];
        /** @var list<array{old: string, new: string, exact?: bool}> $relocations */
        $relocations = [];
        foreach ($persisted as $entry) {
            $img = $entry['img'];
            if ($entry['renamed'] && $entry['targetPath'] !== $img['path']) {
                $oldDeleted = isset($deletedMap[$img['path']]);
                if (!$oldDeleted) {
                    try {
                        $filesystem->delete($img['path']);
                        $oldDeleted = true;
                    } catch (Throwable) {
                    }
                }
                $newCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $entry['targetPath'], $originalProfile->basePath);
                if ($oldDeleted) {
                    $this->appendMetadataRelocationsAcrossProfiles($relocations, $originalProfile, $volume, $img['path'], $img['canonical'], $entry['targetPath'], $newCanonical, $allTargetProfiles);
                }
                $this->deleteThumbnailAcrossProfiles($originalProfile, $newCanonical, $volume, $entry['targetPath'], $allTargetProfiles);
            }
            $this->deleteThumbnailAcrossProfiles($originalProfile, $img['canonical'], $volume, $img['path'], $allTargetProfiles);
        }

        if ($relocations !== [] && $this->metadataStorage !== null) {
            if (method_exists($this->metadataStorage, 'relocatePrefixes')) {
                $this->metadataStorage->relocatePrefixes($relocations);
            } else {
                foreach ($relocations as $rel) {
                    $this->metadataStorage->relocatePrefix($rel['old'], $rel['new']);
                }
            }
        }
    }

    /**
     * @param array{path: string, canonical: string, extension: string, size: int} $img
     * @param array<string, true>                                                  $plannedTargets
     * @param array<string, bool>                                                  $writtenPaths
     * @param array<string, array{exists: bool, size: int, lastModified: int}>     $prefetchedTargetHeads
     * @param array<string, bool>                                                  $prefetchedTargetDirs
     *
     * @return array{targetPath: string, resultPath: string, contentType: string, renamed: bool, savedBytes: int}|null
     */
    private function prepareOptimizedTempFile(
        \League\Flysystem\FilesystemOperator $filesystem,
        ProfileConfig $originalProfile,
        ProfileConfig $effectiveProfile,
        array $img,
        string $tempFile,
        int $originalSize,
        bool $allowRename,
        array $plannedTargets = [],
        array $writtenPaths = [],
        array $prefetchedTargetHeads = [],
        array $prefetchedTargetDirs = [],
    ): ?array {
        try {
            $origInfo = @getimagesize($tempFile);
            $origW = is_array($origInfo) ? (int) $origInfo[0] : 0;
            $origH = is_array($origInfo) ? (int) $origInfo[1] : 0;

            $mime = $this->detectSourceMime($tempFile, $origInfo, $img['extension']);
            $filename = PathNormalizer::basenameUtf8($img['path']);
            $result = $this->imageOptimizer->optimizeIfEnabled(
                $tempFile,
                $filename,
                $mime,
                $effectiveProfile,
                is_array($origInfo) ? $origInfo : null,
            );

            if (!$result['optimized'] && ($result['metadataStripped'] ?? false) !== true) {
                return null;
            }

            if (isset($result['width'], $result['height']) && $result['width'] > 0 && $result['height'] > 0) {
                $newW = $result['width'];
                $newH = $result['height'];
            } else {
                $newInfo = @getimagesize($result['path']);
                $newW = is_array($newInfo) ? (int) $newInfo[0] : $origW;
                $newH = is_array($newInfo) ? (int) $newInfo[1] : $origH;
            }
            $resized = ($newW !== $origW || $newH !== $origH);
            $renamed = $result['filename'] !== $filename;

            if ($renamed && !$allowRename) {
                return null;
            }

            if ($result['size'] >= $originalSize && !$resized && !$renamed) {
                return null;
            }

            $dir = PathNormalizer::dirnameUtf8($img['path']);
            $targetPath = $dir === '' ? $result['filename'] : $dir . '/' . $result['filename'];

            $securityGuard = $this->securityGuard;
            $securityGuard->assertSafeFilename($result['filename']);
            if ($renamed && $targetPath !== $img['path']) {
                if (isset($plannedTargets[$targetPath]) || isset($writtenPaths[$targetPath])) {
                    return null;
                }
                $targetMime = strtolower(trim(explode(';', $result['mime'], 2)[0]));
                if ($securityGuard->matchesMimeList($targetMime, $originalProfile->uploadDeny)) {
                    return null;
                }
                if ($originalProfile->uploadAllow !== [] && !$securityGuard->matchesMimeList($targetMime, $originalProfile->uploadAllow)) {
                    return null;
                }
                if ($securityGuard->isPathIgnored($targetPath, $originalProfile)) {
                    return null;
                }
                $prefetchedHead = $prefetchedTargetHeads[$targetPath] ?? null;
                $prefetchedDir = $prefetchedTargetDirs[$targetPath] ?? null;
                if ($prefetchedHead !== null) {
                    if ($prefetchedHead['exists'] || ($prefetchedDir ?? $filesystem->directoryExists($targetPath))) {
                        return null;
                    }
                } elseif ($filesystem->fileExists($targetPath) || ($prefetchedDir ?? $filesystem->directoryExists($targetPath))) {
                    return null;
                }
            }

            return [
                'targetPath' => $targetPath,
                'resultPath' => $result['path'],
                'contentType' => $result['mime'],
                'renamed' => $renamed,
                'savedBytes' => max(0, $originalSize - $result['size']),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array{path: string, canonical: string, extension: string, size: int} $img
     * @param array<string, bool>                                                  $writtenPaths
     * @param list<ProfileConfig>|null                                             $allTargetProfiles
     * @param list<array{old: string, new: string, exact?: bool}>                  $pendingLocalRelocations
     */
    private function optimizeSingleImage(
        \League\Flysystem\FilesystemOperator $filesystem,
        ProfileConfig $originalProfile,
        ProfileConfig $effectiveProfile,
        VolumeConfig $volume,
        array $img,
        bool $dryRun,
        bool $allowRename = false,
        array &$writtenPaths = [],
        ?array $allTargetProfiles = null,
        array &$pendingLocalRelocations = [],
    ): ?int {
        $tempFile = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_opt_');
        if ($tempFile === false) {
            return null;
        }

        try {
            $localReal = $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $img['path']);
            if ($localReal !== null) {
                $localSize = @filesize($localReal);
                if (!is_int($localSize) || $localSize <= 0 || $localSize > self::MAX_SOURCE_BYTES || !@copy($localReal, $tempFile)) {
                    return null;
                }
                $originalSize = $localSize;
            } else {
                $originalSize = $this->copyBoundedStreamToTemp($filesystem, $img['path'], $tempFile);
            }
            if ($originalSize === null || $originalSize <= 0 || $originalSize > self::MAX_SOURCE_BYTES) {
                return null;
            }

            $prepared = $this->prepareOptimizedTempFile($filesystem, $originalProfile, $effectiveProfile, $img, $tempFile, $originalSize, $allowRename, [], $writtenPaths);
            if ($prepared === null) {
                return null;
            }

            if ($dryRun) {
                if ($allowRename && $prepared['renamed'] && $prepared['targetPath'] !== $img['path']) {
                    $writtenPaths[$prepared['targetPath']] = true;
                }
            } else {
                $outStream = fopen($prepared['resultPath'], 'rb');
                if ($outStream === false) {
                    return null;
                }
                try {
                    $filesystem->writeStream($prepared['targetPath'], $outStream);
                } finally {
                    if (is_resource($outStream)) {
                        fclose($outStream);
                    }
                }
                if ($allowRename && $prepared['renamed'] && $prepared['targetPath'] !== $img['path']) {
                    $writtenPaths[$prepared['targetPath']] = true;
                }

                if ($prepared['renamed'] && $prepared['targetPath'] !== $img['path']) {
                    try {
                        $filesystem->delete($img['path']);
                    } catch (Throwable) {
                        try {
                            $filesystem->delete($prepared['targetPath']);
                        } catch (Throwable) {
                        }
                        unset($writtenPaths[$prepared['targetPath']]);

                        return null;
                    }
                    $newCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $prepared['targetPath'], $originalProfile->basePath);
                    if ($this->metadataStorage !== null) {
                        $this->appendMetadataRelocationsAcrossProfiles(
                            $pendingLocalRelocations,
                            $originalProfile,
                            $volume,
                            $img['path'],
                            $img['canonical'],
                            $prepared['targetPath'],
                            $newCanonical,
                            $allTargetProfiles,
                        );
                    }
                    $this->deleteThumbnailAcrossProfiles($originalProfile, $newCanonical, $volume, $prepared['targetPath'], $allTargetProfiles);
                }

                $this->deleteThumbnailAcrossProfiles($originalProfile, $img['canonical'], $volume, $img['path'], $allTargetProfiles);
            }

            return $prepared['savedBytes'];
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * @param list<array{old: string, new: string, exact?: bool}> $pendingLocalRelocations
     */
    private function flushLocalMetadataRelocations(array &$pendingLocalRelocations): void
    {
        if ($pendingLocalRelocations === [] || $this->metadataStorage === null) {
            $pendingLocalRelocations = [];

            return;
        }

        if (method_exists($this->metadataStorage, 'relocatePrefixes')) {
            $this->metadataStorage->relocatePrefixes($pendingLocalRelocations);
        } else {
            foreach ($pendingLocalRelocations as $reloc) {
                $this->metadataStorage->relocatePrefix($reloc['old'], $reloc['new']);
            }
        }

        $pendingLocalRelocations = [];
    }

    private function invalidateVolumeAndOverlaps(ProfileConfig $profile, VolumeConfig $mutatedVolume): void
    {
        $mutatedRoot = $this->pathNormalizer->buildCanonicalKey($mutatedVolume, '', $profile->basePath);
        $mutatedScope = $this->cacheManager->resolveVolumeScopeForRoot($mutatedRoot);
        $this->cacheManager->invalidateVolumeScope($mutatedScope);

        $seenScopes = [$mutatedScope => true];
        foreach ($this->scanner->resolveTargetProfiles(null) as $otherProfile) {
            try {
                $otherVolumes = $this->volumeRegistry->getVolumesForProfile($otherProfile);
            } catch (Throwable) {
                $otherVolumes = [];
            }

            foreach ($otherVolumes as $otherVolume) {
                if (!$this->volumesOverlap($mutatedVolume, $otherVolume)) {
                    continue;
                }
                $otherRoot = $this->pathNormalizer->buildCanonicalKey($otherVolume, '', $otherProfile->basePath);
                $otherScope = $this->cacheManager->resolveVolumeScopeForRoot($otherRoot);
                if (!isset($seenScopes[$otherScope])) {
                    $seenScopes[$otherScope] = true;
                    $this->cacheManager->invalidateVolumeScope($otherScope);
                }
            }

            $this->invalidateDynamicTemplatesForProfile($otherProfile, $mutatedVolume);
        }
    }

    private function invalidateDynamicTemplatesForProfile(ProfileConfig $otherProfile, VolumeConfig $mutatedVolume): void
    {
        try {
            $rawVolumes = $this->volumeRegistry->getRawVolumesForProfile($otherProfile);
        } catch (Throwable) {
            return;
        }

        if ($mutatedVolume->isLocalFilesystem() && $mutatedVolume->path !== null) {
            $mutatedNorm = $this->normalizeComparablePath($mutatedVolume->path);
            if ($mutatedNorm === '') {
                return;
            }
            foreach ($rawVolumes as $rawVol) {
                if (!$rawVol->isLocalFilesystem() || !is_string($rawVol->path)) {
                    continue;
                }
                $hasToken = str_contains($rawVol->path, '{');
                if (!$hasToken && !$otherProfile->isUserScopeEnabled()) {
                    continue;
                }
                if (!$hasToken) {
                    $scopePrefix = trim(str_replace('\\', '/', (string) ($otherProfile->userScope['prefix'] ?? '')), '/');
                    $effectiveBase = $scopePrefix !== '' ? rtrim($rawVol->path, '/\\') . '/' . $scopePrefix : rtrim($rawVol->path, '/\\');
                    $normBase = $this->normalizeComparablePath($effectiveBase);
                    if (
                        $normBase !== ''
                        && ($normBase === $mutatedNorm || str_starts_with($normBase, $mutatedNorm . '/') || str_starts_with($mutatedNorm, $normBase . '/'))
                    ) {
                        $this->cacheManager->invalidateProfile($otherProfile->name);

                        return;
                    }
                    continue;
                }
                if ($this->localDynamicTemplateOverlaps($rawVol->path, $mutatedNorm)) {
                    $this->cacheManager->invalidateProfile($otherProfile->name);

                    return;
                }
            }

            return;
        }

        if (strtolower($mutatedVolume->driver) === 'awss3') {
            $mutBucket = trim((string) ($mutatedVolume->driverOptions['bucket'] ?? ''));
            if ($mutBucket === '') {
                return;
            }
            $mutEp = PathNormalizer::normalizeS3Endpoint((string) ($mutatedVolume->driverOptions['endpoint'] ?? ''));
            $mutPref = trim(str_replace('\\', '/', (string) ($mutatedVolume->driverOptions['prefix'] ?? '')), '/');
            foreach ($rawVolumes as $rawVol) {
                if (strtolower($rawVol->driver) !== 'awss3') {
                    continue;
                }
                $candBucket = trim((string) ($rawVol->driverOptions['bucket'] ?? ''));
                $candEp = PathNormalizer::normalizeS3Endpoint((string) ($rawVol->driverOptions['endpoint'] ?? ''));
                $rawPref = (string) ($rawVol->driverOptions['prefix'] ?? '');
                $hasToken = str_contains($rawPref, '{');
                if ($candBucket !== $mutBucket || $candEp !== $mutEp || (!$hasToken && !$otherProfile->isUserScopeEnabled())) {
                    continue;
                }
                if (!$hasToken) {
                    $scopePrefix = trim(str_replace('\\', '/', (string) ($otherProfile->userScope['prefix'] ?? '')), '/');
                    $basePrefix = trim(str_replace('\\', '/', $rawPref), '/');
                    $staticPref = $basePrefix !== '' && $scopePrefix !== ''
                        ? $basePrefix . '/' . $scopePrefix
                        : ($basePrefix !== '' ? $basePrefix : $scopePrefix);
                    if (
                        $mutPref === ''
                        || $staticPref === ''
                        || $staticPref === $mutPref
                        || str_starts_with($staticPref, $mutPref . '/')
                        || str_starts_with($mutPref, $staticPref . '/')
                    ) {
                        $this->cacheManager->invalidateProfile($otherProfile->name);

                        return;
                    }
                    continue;
                }
                $rawBeforeToken = str_replace('\\', '/', explode('{', $rawPref, 2)[0]);
                $endsWithSlash = str_ends_with($rawBeforeToken, '/');
                $staticPref = trim($rawBeforeToken, '/');
                if (
                    $mutPref === ''
                    || $staticPref === ''
                    || $staticPref === $mutPref
                    || str_starts_with($staticPref, $mutPref . '/')
                    || ($endsWithSlash ? str_starts_with($mutPref, $staticPref . '/') : str_starts_with($mutPref, $staticPref))
                ) {
                    $this->cacheManager->invalidateProfile($otherProfile->name);

                    return;
                }
            }

            return;
        }

        if (strtolower($mutatedVolume->driver) === 'flysystemservice') {
            $mutService = trim((string) ($mutatedVolume->driverOptions['service'] ?? ''));
            if ($mutService === '') {
                return;
            }
            $mutPref = trim(str_replace('\\', '/', (string) ($mutatedVolume->driverOptions['prefix'] ?? '')), '/');
            foreach ($rawVolumes as $rawVol) {
                if (strtolower($rawVol->driver) !== 'flysystemservice') {
                    continue;
                }
                $candService = trim((string) ($rawVol->driverOptions['service'] ?? ''));
                $rawPref = (string) ($rawVol->driverOptions['prefix'] ?? '');
                $hasToken = str_contains($rawPref, '{');
                if ($candService !== $mutService || (!$hasToken && !$otherProfile->isUserScopeEnabled())) {
                    continue;
                }
                if (!$hasToken) {
                    $scopePrefix = trim(str_replace('\\', '/', (string) ($otherProfile->userScope['prefix'] ?? '')), '/');
                    $basePrefix = trim(str_replace('\\', '/', $rawPref), '/');
                    $staticPref = $basePrefix !== '' && $scopePrefix !== ''
                        ? $basePrefix . '/' . $scopePrefix
                        : ($basePrefix !== '' ? $basePrefix : $scopePrefix);
                    if (
                        $mutPref === ''
                        || $staticPref === ''
                        || $staticPref === $mutPref
                        || str_starts_with($staticPref, $mutPref . '/')
                        || str_starts_with($mutPref, $staticPref . '/')
                    ) {
                        $this->cacheManager->invalidateProfile($otherProfile->name);

                        return;
                    }
                    continue;
                }
                $rawBeforeToken = str_replace('\\', '/', explode('{', $rawPref, 2)[0]);
                $endsWithSlash = str_ends_with($rawBeforeToken, '/');
                $staticPref = trim($rawBeforeToken, '/');
                if (
                    $mutPref === ''
                    || $staticPref === ''
                    || $staticPref === $mutPref
                    || str_starts_with($staticPref, $mutPref . '/')
                    || ($endsWithSlash ? str_starts_with($mutPref, $staticPref . '/') : str_starts_with($mutPref, $staticPref))
                ) {
                    $this->cacheManager->invalidateProfile($otherProfile->name);

                    return;
                }
            }
        }
    }

    private function localDynamicTemplateOverlaps(string $rawTemplatePath, string $mutatedNorm): bool
    {
        $rawBeforeToken = explode('{', $rawTemplatePath, 2)[0];
        $endsWithSep = str_ends_with($rawBeforeToken, '/') || str_ends_with($rawBeforeToken, '\\');
        if ($endsWithSep) {
            $normPrefix = $this->normalizeComparablePath($rawBeforeToken);

            return $normPrefix !== ''
                && ($normPrefix === $mutatedNorm || str_starts_with($normPrefix, $mutatedNorm . '/') || str_starts_with($mutatedNorm, $normPrefix . '/'));
        }

        $slashed = str_replace('\\', '/', $rawBeforeToken);
        $lastSlash = strrpos($slashed, '/');
        $dirPart = $lastSlash !== false ? substr($slashed, 0, $lastSlash) : '';
        $leafPrefix = $lastSlash !== false ? substr($slashed, $lastSlash + 1) : $slashed;
        if (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') {
            $leafPrefix = PathNormalizer::foldCaseInsensitivePath($leafPrefix);
        }
        $normDir = $dirPart !== '' ? $this->normalizeComparablePath($dirPart) : '';

        return $normDir !== ''
            && ($normDir === $mutatedNorm || str_starts_with($normDir, $mutatedNorm . '/') || str_starts_with($mutatedNorm, $normDir . '/' . $leafPrefix));
    }

    private function buildPhysicalVolumeDedupKey(VolumeConfig $volume): string
    {
        $driver = strtolower($volume->driver);
        $serviceId = trim((string) ($volume->driverOptions['service'] ?? ''));

        return match ($driver) {
            'localfilesystem' => 'local|' . ($volume->path !== null ? $this->normalizeComparablePath($volume->path) : ''),
            'awss3' => implode('|', [
                'awss3',
                PathNormalizer::normalizeS3Endpoint((string) ($volume->driverOptions['endpoint'] ?? '')),
                trim((string) ($volume->driverOptions['bucket'] ?? '')),
                trim(str_replace('\\', '/', (string) ($volume->driverOptions['prefix'] ?? '')), '/'),
            ]),
            'flysystemservice' => implode('|', [
                'flysystemservice',
                $serviceId !== '' ? $serviceId : $volume->name,
                trim(str_replace('\\', '/', (string) ($volume->driverOptions['prefix'] ?? '')), '/'),
            ]),
            default => $driver . '|' . $volume->name,
        };
    }

    private function volumesOverlap(VolumeConfig $a, VolumeConfig $b): bool
    {
        if ($a->isLocalFilesystem() && $b->isLocalFilesystem() && $a->path !== null && $b->path !== null) {
            $normA = $this->normalizeComparablePath($a->path);
            $normB = $this->normalizeComparablePath($b->path);

            return $normA !== '' && $normB !== ''
                && ($normA === $normB || str_starts_with($normB, $normA . '/') || str_starts_with($normA, $normB . '/'));
        }

        if (strtolower($a->driver) === 'awss3' && strtolower($b->driver) === 'awss3') {
            $bucketA = trim((string) ($a->driverOptions['bucket'] ?? ''));
            $bucketB = trim((string) ($b->driverOptions['bucket'] ?? ''));
            $epA = PathNormalizer::normalizeS3Endpoint((string) ($a->driverOptions['endpoint'] ?? ''));
            $epB = PathNormalizer::normalizeS3Endpoint((string) ($b->driverOptions['endpoint'] ?? ''));
            if ($bucketA === '' || $bucketA !== $bucketB || $epA !== $epB) {
                return false;
            }
            $prefA = trim(str_replace('\\', '/', (string) ($a->driverOptions['prefix'] ?? '')), '/');
            $prefB = trim(str_replace('\\', '/', (string) ($b->driverOptions['prefix'] ?? '')), '/');

            return $prefA === '' || $prefB === '' || $prefA === $prefB
                || str_starts_with($prefB, $prefA . '/')
                || str_starts_with($prefA, $prefB . '/');
        }

        if (strtolower($a->driver) === 'flysystemservice' && strtolower($b->driver) === 'flysystemservice') {
            $serviceA = trim((string) ($a->driverOptions['service'] ?? ''));
            $serviceB = trim((string) ($b->driverOptions['service'] ?? ''));

            return $serviceA !== '' && $serviceA === $serviceB;
        }

        return false;
    }

    private function normalizeComparablePath(string $path): string
    {
        $real = @realpath($path);
        if (is_string($real)) {
            $resolved = $real;
        } else {
            $forwardRaw = rtrim(str_replace('\\', '/', $path), '/');
            $resolved = $forwardRaw;
            $cursor = $forwardRaw;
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
                    $resolved = rtrim(str_replace('\\', '/', $parentReal), '/') . '/' . implode('/', array_reverse($tail));
                    break;
                }
            }
        }
        $forward = rtrim(str_replace('\\', '/', $resolved), '/');

        return (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') ? PathNormalizer::foldCaseInsensitivePath($forward) : $forward;
    }

    private function copyBoundedStreamToTemp(
        \League\Flysystem\FilesystemOperator $filesystem,
        string $path,
        string $tempFile,
    ): ?int {
        $in = $filesystem->readStream($path);
        if (!is_resource($in)) {
            return null;
        }
        $out = @fopen($tempFile, 'wb');
        if ($out === false) {
            fclose($in);

            return null;
        }

        $total = 0;
        try {
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    return null;
                }
                if ($chunk === '') {
                    if (feof($in)) {
                        break;
                    }

                    return null;
                }
                $len = strlen($chunk);
                $total += $len;
                if ($total > self::MAX_SOURCE_BYTES) {
                    return null;
                }
                $written = fwrite($out, $chunk);
                if ($written === false || $written !== $len) {
                    return null;
                }
            }

            return $total;
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * @return list<ProfileConfig>
     */
    private function resolveAllProfilesSafely(): array
    {
        try {
            return $this->scanner->resolveTargetProfiles(null);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param list<array{old: string, new: string, exact?: bool}> $relocations
     * @param list<ProfileConfig>|null                            $allTargetProfiles
     */
    private function appendMetadataRelocationsAcrossProfiles(
        array &$relocations,
        ProfileConfig $triggerProfile,
        VolumeConfig $volume,
        string $oldRelativePath,
        string $oldCanonical,
        string $newRelativePath,
        string $newCanonical,
        ?array $allTargetProfiles = null,
    ): void {
        $seen = [];
        foreach ($relocations as $existing) {
            $seen[$existing['old'] . "\0" . $existing['new']] = true;
        }
        $addPair = static function (string $oldKey, string $newKey) use (&$relocations, &$seen): void {
            if ($oldKey === '' || $newKey === '' || $oldKey === $newKey) {
                return;
            }
            $sig = $oldKey . "\0" . $newKey;
            if (!isset($seen[$sig])) {
                $seen[$sig] = true;
                $relocations[] = ['old' => $oldKey, 'new' => $newKey, 'exact' => true];
            }
        };

        $addPair($oldCanonical, $newCanonical);
        $isLocalOrSharedService = $volume->isLocalFilesystem() || strtolower($volume->driver) === 'flysystemservice';
        try {
            $profiles = $allTargetProfiles ?? $this->scanner->resolveTargetProfiles(null);
            foreach ($profiles as $profile) {
                if ($isLocalOrSharedService) {
                    $pairs = $this->pathNormalizer->resolveEquivalentCanonicalRelocations(
                        $volume,
                        $oldRelativePath,
                        $volume,
                        $newRelativePath,
                        $profile->basePath,
                        $this->resolveProfileVolumesSafely($profile),
                    );
                    foreach ($pairs as $pair) {
                        $addPair($pair['old'], $pair['new']);
                    }
                } elseif ($profile->basePath !== $triggerProfile->basePath) {
                    $addPair(
                        $this->pathNormalizer->buildCanonicalKey($volume, $oldRelativePath, $profile->basePath),
                        $this->pathNormalizer->buildCanonicalKey($volume, $newRelativePath, $profile->basePath),
                    );
                }
            }
        } catch (Throwable) {
        }
    }

    /**
     * @param list<ProfileConfig>|null $allTargetProfiles
     */
    private function deleteThumbnailAcrossProfiles(
        ProfileConfig $triggerProfile,
        string $canonical,
        ?VolumeConfig $volume = null,
        ?string $relativePath = null,
        ?array $allTargetProfiles = null,
    ): void {
        $this->deleteLocalOrCanonicalThumbnails($triggerProfile, $canonical, $volume, $relativePath, true);
        try {
            $profiles = $allTargetProfiles ?? $this->scanner->resolveTargetProfiles(null);
            foreach ($profiles as $other) {
                if ($other->name === $triggerProfile->name) {
                    continue;
                }
                if ($volume !== null && $relativePath !== null && ($volume->isLocalFilesystem() || strtolower($volume->driver) === 'flysystemservice')) {
                    $this->deleteLocalOrCanonicalThumbnails($other, $canonical, $volume, $relativePath, false);
                    continue;
                }
                $targetCanonical = ($volume !== null && $relativePath !== null && $other->basePath !== $triggerProfile->basePath)
                    ? $this->pathNormalizer->buildCanonicalKey($volume, $relativePath, $other->basePath)
                    : $canonical;
                $this->thumbnailManager->deleteCachedThumbnail($other, $targetCanonical);
            }
        } catch (Throwable) {
        }
    }

    private function deleteLocalOrCanonicalThumbnails(
        ProfileConfig $profile,
        string $fallbackCanonical,
        ?VolumeConfig $volume,
        ?string $relativePath,
        bool $includeFallback,
    ): void {
        $isLocal = $volume !== null && $relativePath !== null && $volume->isLocalFilesystem();
        $isSharedService = $volume !== null && $relativePath !== null && strtolower($volume->driver) === 'flysystemservice';
        if (!$isLocal && !$isSharedService) {
            $this->thumbnailManager->deleteCachedThumbnail($profile, $fallbackCanonical);

            return;
        }

        $profileVolumes = $this->resolveProfileVolumesSafely($profile);
        $keys = $isLocal
            ? $this->pathNormalizer->resolveLocalCanonicalKeysForTarget($volume, $relativePath, $profile->basePath, $profileVolumes)
            : $this->pathNormalizer->resolveFlysystemServiceCanonicalKeysForTarget($volume, $relativePath, $profile->basePath, $profileVolumes);
        if ($includeFallback && !in_array($fallbackCanonical, $keys, true)) {
            $keys[] = $fallbackCanonical;
        }
        foreach ($keys as $key) {
            $this->thumbnailManager->deleteCachedThumbnail($profile, $key);
        }
    }

    /**
     * @return list<VolumeConfig>
     */
    private function resolveProfileVolumesSafely(ProfileConfig $profile): array
    {
        $scope = $this->volumeRegistry->getDynamicScopeKey($profile);
        $this->profileVolumesCache ??= new WeakMap();
        if (isset($this->profileVolumesCache[$profile]) && $this->profileVolumesCache[$profile]['scope'] === $scope) {
            return $this->profileVolumesCache[$profile]['volumes'];
        }

        try {
            $volumes = $this->volumeRegistry->getVolumesForProfile($profile);
            $this->profileVolumesCache[$profile] = ['scope' => $scope, 'volumes' => $volumes];

            return $volumes;
        } catch (Throwable) {
            return [];
        }
    }

    private function buildEffectiveProfile(ProfileConfig $profile, bool $allowWebpRename): ProfileConfig
    {
        $opt = $profile->imageOptimization;
        $opt['enabled'] = true;
        if (!$allowWebpRename) {
            $opt['convert_to_webp'] = false;
        }

        return $profile->withImageOptimization($opt);
    }

    /**
     * @param array<int|string, mixed>|false $imageInfo
     */
    private function detectSourceMime(string $tempFile, array|false $imageInfo, string $ext): string
    {
        if (is_array($imageInfo) && is_string($imageInfo['mime'] ?? null) && $imageInfo['mime'] !== '') {
            $detected = strtolower(trim(explode(';', $imageInfo['mime'], 2)[0]));
            if ($detected !== '') {
                return $detected;
            }
        }

        $guessed = \Symfony\Component\Mime\MimeTypes::getDefault()->guessMimeType($tempFile);
        if (is_string($guessed) && $guessed !== '' && $guessed !== 'application/octet-stream') {
            return strtolower(trim(explode(';', $guessed, 2)[0]));
        }

        return $this->extensionToMime($ext);
    }

    private function extensionToMime(string $ext): string
    {
        return match (strtolower($ext)) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }
}
