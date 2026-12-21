<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Command;

use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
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
    name: 'file-manager:stats',
    description: 'Displays storage usage, file/folder counts, quota status, thumbnail cache size, and trash stats per profile.',
)]
final class StorageStatsCommand extends Command
{
    public function __construct(
        private readonly ProfileFileScanner $scanner,
        private readonly StorageQuotaChecker $quotaChecker,
        private readonly ThumbnailManager $thumbnailManager,
        private readonly TrashManager $trashManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::OPTIONAL, 'Optional profile name (shows all profiles if omitted)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output statistics as machine-readable JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profileArg = $input->getArgument('profile');
        $asJson = (bool) $input->getOption('json');
        $profileName = is_string($profileArg) && trim($profileArg) !== '' ? trim($profileArg) : null;

        try {
            $profiles = $this->scanner->resolveTargetProfiles($profileName);
        } catch (FileManagerException $e) {
            if ($asJson) {
                $output->writeln(json_encode(['error' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            } else {
                $io->error($e->getMessage());
            }

            return Command::FAILURE;
        }

        $report = [];
        $tableRows = [];

        try {
            foreach ($profiles as $profile) {
                foreach ($this->scanner->resolveTargetVolumes($profile, null) as $volume) {
                    if ($this->scanner->volumeUsesUserIdToken($profile, $volume->name)) {
                        if (!$asJson) {
                            $io->note(sprintf('Skipping volume "%s" on profile "%s" (uses runtime {user_id} token).', $volume->name, $profile->name));
                        }
                        continue;
                    }
                    if ($this->scanner->volumeUsesDateTokens($profile, $volume->name) && !$asJson) {
                        $io->note(sprintf('Volume "%s" on profile "%s" uses date tokens ({Y}/{m}/{d}): scanning current period only.', $volume->name, $profile->name));
                    }
                    $thumbFiles = 0;
                    $thumbBytes = 0;
                    $thumbCacheDir = rtrim(trim((string) ($profile->thumbnail['cache_dir'] ?? '')), '/\\');
                    $thumbCallback = ($profile->isThumbnailEnabled() && $thumbCacheDir !== '' && is_dir($thumbCacheDir))
                        ? function (array $img) use ($profile, &$thumbFiles, &$thumbBytes): void {
                            foreach ($this->thumbnailManager->getCandidateCachedPaths($profile, $img['canonical']) as $cachedPath) {
                                if (is_file($cachedPath)) {
                                    ++$thumbFiles;
                                    $cachedSize = max(0, (int) @filesize($cachedPath));
                                    $thumbBytes = ($cachedSize > PHP_INT_MAX - $thumbBytes) ? PHP_INT_MAX : ($thumbBytes + $cachedSize);
                                    break;
                                }
                            }
                        }
                    : null;
                    $storage = $this->scanner->scanStorageSummary(
                        $profile,
                        $volume,
                        $thumbCallback,
                        FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS,
                    );
                    $thumbStats = ['files' => $thumbFiles, 'bytes' => $thumbBytes];
                    $trashEntries = $this->trashManager->isEnabled($profile)
                        ? $this->trashManager->listTrash($profile, $volume->name)
                        : [];
                    $trashBytes = 0;
                    foreach ($trashEntries as $entry) {
                        $trashBytes = ($entry->size > PHP_INT_MAX - $trashBytes)
                            ? PHP_INT_MAX
                            : ($trashBytes + $entry->size);
                    }
                    $usedTotalBytes = ($trashBytes > PHP_INT_MAX - $storage['bytes'])
                        ? PHP_INT_MAX
                        : ($storage['bytes'] + $trashBytes);
                    // Reuse already-scanned active + trash bytes to avoid a second full recursive storage scan on cold cache.
                    $quota = $this->quotaChecker->buildSummaryFromUsedBytes($profile, $usedTotalBytes);

                    $report[] = [
                        'profile' => $profile->name,
                        'volume' => $volume->name,
                        'files' => $storage['files'],
                        'folders' => $storage['folders'],
                        'bytes' => $storage['bytes'],
                        'sizeFormatted' => $this->scanner->formatBytes($storage['bytes']),
                        'quota' => $quota,
                        'thumbnails' => [
                            'files' => $thumbStats['files'],
                            'bytes' => $thumbStats['bytes'],
                            'sizeFormatted' => $this->scanner->formatBytes($thumbStats['bytes']),
                        ],
                        'trash' => [
                            'items' => count($trashEntries),
                            'bytes' => $trashBytes,
                            'sizeFormatted' => $this->scanner->formatBytes($trashBytes),
                        ],
                    ];

                    $quotaLabel = $quota['enabled']
                        ? sprintf('%s / %s (%.1f%%)', $quota['usedFormatted'], $quota['maxFormatted'], $quota['percent'])
                        : 'Unlimited';

                    $tableRows[] = [
                        $profile->name,
                        $volume->name,
                        $storage['files'],
                        $storage['folders'],
                        $this->scanner->formatBytes($storage['bytes']),
                        $quotaLabel,
                        sprintf('%d (%s)', $thumbStats['files'], $this->scanner->formatBytes($thumbStats['bytes'])),
                        sprintf('%d (%s)', count($trashEntries), $this->scanner->formatBytes($trashBytes)),
                    ];
                }
            }
        } catch (Throwable $e) {
            $safeMessage = (new CloudErrorClassifier())->sanitizeDiagnosticText($e->getMessage());
            if ($asJson) {
                $output->writeln(json_encode(['error' => $safeMessage], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            } else {
                $io->error($safeMessage);
            }

            return Command::FAILURE;
        }

        if ($asJson) {
            $output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $io->title('LiveUX FileManager — Storage & Cache Statistics');
        $io->table(
            ['Profile', 'Volume', 'Files', 'Folders', 'Active Size', 'Quota (incl. Trash)', 'Thumbnails Cached', 'Trash'],
            $tableRows,
        );

        return Command::SUCCESS;
    }
}
