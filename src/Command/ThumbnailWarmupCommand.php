<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Command;

use DateTimeImmutable;
use League\Flysystem\FilesystemException;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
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

#[AsCommand(
    name: 'file-manager:thumbs:warmup',
    description: 'Pre-generates or rebuilds cached thumbnails for all profiles or a specific profile/volume/path.',
    aliases: ['file-manager:thumbs:generate', 'file-manager:thumbs:rebuild'],
)]
final class ThumbnailWarmupCommand extends Command
{
    private const int MAX_SOURCE_BYTES = 26_214_400; // 25 MB safety cap

    public function __construct(
        private readonly VolumeRegistry $volumeRegistry,
        private readonly ThumbnailManager $thumbnailManager,
        private readonly ProfileFileScanner $scanner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::OPTIONAL, 'Optional profile name (processes all profiles if omitted)')
            ->addOption('volume', null, InputOption::VALUE_REQUIRED, 'Optional volume name filter')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Optional subfolder path filter')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Force rebuild existing cached thumbnails')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of images to process in this run')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview how many thumbnails would be generated without writing to disk');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profileArg = $input->getArgument('profile');
        $volumeOpt = $input->getOption('volume');
        $pathOpt = $input->getOption('path');
        $limitOpt = $input->getOption('limit');

        $profileName = is_string($profileArg) && trim($profileArg) !== '' ? trim($profileArg) : null;
        $volumeFilter = is_string($volumeOpt) && trim($volumeOpt) !== '' ? trim($volumeOpt) : null;
        $subPath = is_string($pathOpt) ? trim($pathOpt) : '';
        $force = (bool) $input->getOption('force');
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

        $io->title($force ? 'LiveUX FileManager — Thumbnail Rebuild' : 'LiveUX FileManager — Thumbnail Warmup');

        $rows = [];
        $totals = ['generated' => 0, 'skipped' => 0, 'failed' => 0];
        $processedGlobal = 0;
        $matchedVolumes = 0;

        foreach ($profiles as $profile) {
            $driver = $this->resolveDriverSafely($profile);
            if ($driver === null) {
                $io->warning(sprintf(
                    'Skipping profile "%s": thumbnails disabled or no PHP image driver (Imagick/GD) available.',
                    $profile->name,
                ));
                continue;
            }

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
                try {
                    $stats = $this->processVolume(
                        $io,
                        $profile,
                        $volume->name,
                        $subPath,
                        $force,
                        $dryRun,
                        $limit,
                        $processedGlobal,
                    );
                } catch (FileManagerException|FilesystemException $e) {
                    $io->error((new CloudErrorClassifier())->sanitizeDiagnosticText($e->getMessage()));

                    return Command::FAILURE;
                }
                $rows[] = [$profile->name, $volume->name, $stats['generated'], $stats['skipped'], $stats['failed']];
                $totals['generated'] += $stats['generated'];
                $totals['skipped'] += $stats['skipped'];
                $totals['failed'] += $stats['failed'];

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
            $io->table(['Profile', 'Volume', 'Generated', 'Skipped (Cached)', 'Failed'], $rows);
        }

        $prefix = $dryRun ? '[Dry-Run] ' : '';
        $summary = sprintf(
            '%sDone: %d generated, %d skipped, %d failed.',
            $prefix,
            $totals['generated'],
            $totals['skipped'],
            $totals['failed'],
        );

        if ($totals['failed'] > 0 && $totals['generated'] === 0) {
            $io->error($summary);

            return Command::FAILURE;
        }

        if ($totals['failed'] > 0) {
            $io->warning($summary);

            return Command::SUCCESS;
        }

        $io->success($summary);

        return Command::SUCCESS;
    }

    /**
     * @return array{generated: int, skipped: int, failed: int}
     */
    private function processVolume(
        SymfonyStyle $io,
        ProfileConfig $profile,
        string $volumeName,
        string $subPath,
        bool $force,
        bool $dryRun,
        int $limit,
        int &$processedGlobal,
    ): array {
        $snapshotDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $images = $this->scanner->iterateRasterImages($profile, $volume, $subPath);
        $resolvedLocalRoot = ($volume->isLocalFilesystem() && is_string($volume->path) && $volume->path !== '')
            ? (@realpath($volume->path) ?: null)
            : null;
        $storageFactory = $this->volumeRegistry->getStorageFactory();
        $canBatchCloud = !$dryRun
            && !$volume->isLocalFilesystem()
            && $storageFactory instanceof FlysystemStorageFactory
            && $storageFactory->canRunS3CommandPool($volume, $filesystem);

        $stats = ['generated' => 0, 'skipped' => 0, 'failed' => 0];
        $bar = null;
        /** @var list<array{path: string, canonical: string, extension: string, size: int}> $cloudChunk */
        $cloudChunk = [];

        foreach ($images as $img) {
            if ($bar === null) {
                $bar = $io->createProgressBar();
                $bar->start();
            }
            if ($limit > 0 && $processedGlobal >= $limit) {
                break;
            }

            if (!$force && $this->thumbnailManager->hasCachedThumbnail($profile, $img['canonical'])) {
                ++$stats['skipped'];
                $bar->advance();
                continue;
            }

            if ($img['size'] > self::MAX_SOURCE_BYTES) {
                ++$stats['skipped'];
                $bar->advance();
                continue;
            }

            ++$processedGlobal;
            if ($dryRun) {
                ++$stats['generated'];
                $bar->advance();
                continue;
            }

            if ($canBatchCloud) {
                $cloudChunk[] = $img;
                if (count($cloudChunk) >= 12) {
                    $this->processCloudWarmupChunk($profile, $volume, $filesystem, $storageFactory, $cloudChunk, $force, $stats, $bar);
                    $cloudChunk = [];
                }
                continue;
            }

            $this->warmupSingleImage($profile, $volume, $filesystem, $img, $force, $resolvedLocalRoot, $stats);
            $bar->advance();
        }

        if ($cloudChunk !== [] && $storageFactory instanceof FlysystemStorageFactory) {
            $this->processCloudWarmupChunk($profile, $volume, $filesystem, $storageFactory, $cloudChunk, $force, $stats, $bar);
        }

        if ($bar !== null) {
            $bar->finish();
            $io->newLine(2);
        }

        return $stats;
    }

    /**
     * @param array{path: string, canonical: string, extension: string, size: int} $img
     * @param array{generated: int, skipped: int, failed: int}                     $stats
     */
    private function warmupSingleImage(
        ProfileConfig $profile,
        VolumeConfig $volume,
        \League\Flysystem\FilesystemOperator $filesystem,
        array $img,
        bool $force,
        ?string $resolvedLocalRoot,
        array &$stats,
    ): void {
        try {
            $tempFile = null;
            try {
                if ($force) {
                    $sourceFile = $this->resolveLocalOrStreamTempFile($volume, $filesystem, $img['path'], self::MAX_SOURCE_BYTES, $tempFile, $resolvedLocalRoot);
                    if ($sourceFile === null) {
                        ++$stats['skipped'];

                        return;
                    }
                    $result = $this->thumbnailManager->regenerateFromFile($profile, $img['canonical'], $sourceFile);
                } else {
                    $skipped = false;
                    $generated = $this->thumbnailManager->generateFromLazyFile(
                        $profile,
                        $img['canonical'],
                        function () use ($volume, $filesystem, $img, &$tempFile, $resolvedLocalRoot, &$skipped): ?string {
                            $resolved = $this->resolveLocalOrStreamTempFile($volume, $filesystem, $img['path'], self::MAX_SOURCE_BYTES, $tempFile, $resolvedLocalRoot);
                            if ($resolved === null) {
                                $skipped = true;
                            }

                            return $resolved;
                        },
                    );
                    if ($skipped) {
                        ++$stats['skipped'];

                        return;
                    }
                    $result = $generated['path'];
                }

                if ($result !== null) {
                    ++$stats['generated'];
                } else {
                    ++$stats['failed'];
                }
            } finally {
                if ($tempFile !== null && is_file($tempFile)) {
                    @unlink($tempFile);
                }
            }
        } catch (Throwable) {
            ++$stats['failed'];
        }
    }

    /**
     * @param list<array{path: string, canonical: string, extension: string, size: int}> $chunk
     * @param array{generated: int, skipped: int, failed: int}                           $stats
     */
    private function processCloudWarmupChunk(
        ProfileConfig $profile,
        VolumeConfig $volume,
        \League\Flysystem\FilesystemOperator $filesystem,
        FlysystemStorageFactory $storageFactory,
        array $chunk,
        bool $force,
        array &$stats,
        ?\Symfony\Component\Console\Helper\ProgressBar $bar,
    ): void {
        $targets = [];
        $tempFilesByPath = [];
        foreach ($chunk as $img) {
            $tmp = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_warm_');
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

        try {
            $batch = count($targets) >= 2
                ? $storageFactory->batchDownloadS3ObjectsToTemp($volume, $targets, $filesystem, 6)
                : ['files' => [], 'oversized' => []];
            foreach ($chunk as $img) {
                if (isset($batch['oversized'][$img['path']])) {
                    ++$stats['skipped'];
                    $bar?->advance();
                    continue;
                }
                $prefetched = isset($batch['files'][$img['path']]) ? ($tempFilesByPath[$img['path']] ?? null) : null;
                if ($prefetched !== null && is_file($prefetched)) {
                    try {
                        $result = $force
                            ? $this->thumbnailManager->regenerateFromFile($profile, $img['canonical'], $prefetched)
                            : $this->thumbnailManager->generateFromLazyFile($profile, $img['canonical'], static fn (): string => $prefetched)['path'];
                        if ($result !== null) {
                            ++$stats['generated'];
                        } else {
                            ++$stats['failed'];
                        }
                    } catch (Throwable) {
                        ++$stats['failed'];
                    }
                } else {
                    $this->warmupSingleImage($profile, $volume, $filesystem, $img, $force, null, $stats);
                }
                $bar?->advance();
            }
        } finally {
            foreach ($tempFilesByPath as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    private function resolveDriverSafely(ProfileConfig $profile): ?object
    {
        try {
            return $this->thumbnailManager->resolveDriver($profile);
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveLocalOrStreamTempFile(
        VolumeConfig $volume,
        \League\Flysystem\FilesystemOperator $filesystem,
        string $path,
        int $maxBytes,
        ?string &$tempFileOut,
        ?string $resolvedLocalRoot = null,
    ): ?string {
        $tempFileOut = null;
        $real = $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $path, $resolvedLocalRoot);
        if ($real !== null) {
            $size = @filesize($real);
            if (is_int($size) && $size > 0 && $size <= $maxBytes) {
                return $real;
            }

            return null;
        }

        $stream = $filesystem->readStream($path);
        if (!is_resource($stream)) {
            return null;
        }

        $tmp = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_fm_warm_');
        if ($tmp === false) {
            fclose($stream);

            return null;
        }
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            fclose($stream);
            @unlink($tmp);

            return null;
        }

        $total = 0;
        $failed = false;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    if (feof($stream)) {
                        break;
                    }
                    $failed = true;

                    return null;
                }
                $chunkLen = strlen($chunk);
                $total += $chunkLen;
                if ($total > $maxBytes) {
                    $failed = true;

                    return null;
                }
                $written = fwrite($out, $chunk);
                if (!is_int($written) || $written !== $chunkLen) {
                    $failed = true;

                    return null;
                }
            }
        } catch (Throwable $e) {
            $failed = true;

            throw $e;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
            if ($failed) {
                @unlink($tmp);
            }
        }

        if ($total === 0) {
            @unlink($tmp);

            return null;
        }
        $tempFileOut = $tmp;

        return $tmp;
    }
}
