<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Command;

use League\Flysystem\FilesystemException;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Service\TrashManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'file-manager:trash:purge',
    description: 'Permanently purges expired items from FileManager trash bins globally or for a specific profile/volume.',
)]
final class TrashPurgeCommand extends Command
{
    public function __construct(
        private readonly TrashManager $trashManager,
        private readonly ProfileFileScanner $scanner,
        private readonly ?CacheInvalidationListener $cacheInvalidationListener = null,
        private readonly ?MetadataSyncListener $metadataSyncListener = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::OPTIONAL, 'Optional profile name (processes all profiles if omitted)')
            ->addOption('volume', null, InputOption::VALUE_REQUIRED, 'Optional volume name filter')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Override retention days (e.g. 0 to purge all)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview how many expired trash items would be purged without deleting');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profileArg = $input->getArgument('profile');
        $volumeOpt = $input->getOption('volume');
        $daysOpt = $input->getOption('days');
        $dryRun = (bool) $input->getOption('dry-run');

        $profileName = is_string($profileArg) && trim($profileArg) !== '' ? trim($profileArg) : null;
        $volumeFilter = is_string($volumeOpt) && trim($volumeOpt) !== '' ? trim($volumeOpt) : null;
        $overrideDays = null;
        if ($daysOpt !== null) {
            $rawDays = is_string($daysOpt) ? trim($daysOpt) : '';
            if (!ctype_digit($rawDays)) {
                $io->error(sprintf('Invalid --days value "%s". Expected a non-negative integer.', (string) $daysOpt));

                return Command::FAILURE;
            }
            $digits = ltrim($rawDays, '0');
            if ($digits === '') {
                $overrideDays = 0;
            } elseif (strlen($digits) > 18) {
                $io->error(sprintf('Invalid --days value "%s". Value exceeds maximum allowed retention days.', (string) $daysOpt));

                return Command::FAILURE;
            } else {
                $maxDays = intdiv(PHP_INT_MAX, 86400);
                $overrideDays = min((int) $digits, $maxDays);
            }
        }

        try {
            $profiles = $this->scanner->resolveTargetProfiles($profileName);
        } catch (FileManagerException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $totalPurged = 0;
        $matchedVolumes = 0;
        $pathNormalizer = new PathNormalizer();
        /** @var array<string, array{profile: ProfileConfig, volumeName: string, retentionDays: int}> $targets */
        $targets = [];

        foreach ($profiles as $profile) {
            if (!$this->trashManager->isEnabled($profile)) {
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

            $rawTrashDir = is_string($profile->trash['directory'] ?? null) ? $profile->trash['directory'] : '.trash';
            $trashDir = $this->normalizeTrashDirectory($rawTrashDir, $pathNormalizer);
            $retentionDays = max(0, (int) ($profile->trash['retention_days'] ?? 30));
            foreach ($volumes as $volume) {
                ++$matchedVolumes;
                if ($this->scanner->volumeUsesUserIdToken($profile, $volume->name)) {
                    $io->note(sprintf('Skipping volume "%s" on profile "%s" (uses runtime {user_id} token).', $volume->name, $profile->name));
                    continue;
                }
                if ($this->scanner->volumeUsesDateTokens($profile, $volume->name)) {
                    $io->warning(sprintf(
                        'Volume "%s" on profile "%s" uses date tokens ({Y}/{m}/{d}): only the current period directory is scanned; historical periods must be purged separately.',
                        $volume->name,
                        $profile->name,
                    ));
                }
                $physicalKey = $this->buildPhysicalTrashKey($volume, $trashDir);
                if ($profileName !== null) {
                    $physicalKey .= '|' . $profile->name . '|' . $volume->name;
                }
                // When multiple profiles share the same physical trash directory, preserve the longest retention_days.
                if (!isset($targets[$physicalKey]) || $retentionDays > $targets[$physicalKey]['retentionDays']) {
                    $targets[$physicalKey] = [
                        'profile' => $profile,
                        'volumeName' => $volume->name,
                        'retentionDays' => $retentionDays,
                    ];
                }
            }
        }

        try {
            foreach ($targets as $target) {
                if ($dryRun) {
                    $totalPurged += $this->countExpiredEntries($target['profile'], $target['volumeName'], $overrideDays);
                    continue;
                }
                $purge = fn (): int => $this->trashManager->purgeExpired($target['profile'], $target['volumeName'], $overrideDays);
                $wrappedPurge = $this->metadataSyncListener !== null
                    ? fn (): int => $this->metadataSyncListener->runInBatch($purge)
                    : $purge;
                $totalPurged += $this->cacheInvalidationListener !== null
                    ? $this->cacheInvalidationListener->runInBatch($wrappedPurge)
                    : $wrappedPurge();
            }
        } catch (FileManagerException|FilesystemException $e) {
            $io->error((new CloudErrorClassifier())->sanitizeDiagnosticText($e->getMessage()));

            return Command::FAILURE;
        }

        if ($volumeFilter !== null && $matchedVolumes === 0) {
            $io->error(sprintf('Volume "%s" is not attached to any matched trash-enabled profile.', $volumeFilter));

            return Command::FAILURE;
        }

        if ($dryRun) {
            $io->note(sprintf('[Dry-Run] Would permanently purge %d expired item(s) from trash.', $totalPurged));

            return Command::SUCCESS;
        }

        $io->success(sprintf('Purged %d expired item(s) from trash.', $totalPurged));

        return Command::SUCCESS;
    }

    private function countExpiredEntries(ProfileConfig $profile, string $volumeName, ?int $overrideDays): int
    {
        $days = min(max(0, $overrideDays ?? (int) ($profile->trash['retention_days'] ?? 30)), intdiv(PHP_INT_MAX, 86400));
        $cutoff = time() - ($days * 86400);
        $count = 0;

        foreach ($this->trashManager->listTrash($profile, $volumeName) as $entry) {
            if ($days <= 0 || $entry->deletedAt <= $cutoff) {
                ++$count;
            }
        }

        return $count;
    }

    private function normalizePhysicalPath(?string $rawPath): string
    {
        if ($rawPath === null || trim($rawPath) === '') {
            return '';
        }
        $real = @realpath($rawPath);
        $resolved = is_string($real) ? $real : $rawPath;
        $forward = rtrim(str_replace('\\', '/', $resolved), '/');

        return (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') ? PathNormalizer::foldCaseInsensitivePath($forward) : $forward;
    }

    private function normalizeTrashDirectory(string $rawTrashDir, PathNormalizer $pathNormalizer): string
    {
        try {
            $normalized = $pathNormalizer->normalize($rawTrashDir);
        } catch (Throwable) {
            $normalized = trim(str_replace('\\', '/', $rawTrashDir), '/');
        }

        return $normalized !== '' ? $normalized : '.trash';
    }

    private function buildPhysicalTrashKey(VolumeConfig $volume, string $trashDir): string
    {
        $trashKey = ($volume->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin'))
            ? PathNormalizer::foldCaseInsensitivePath($trashDir)
            : $trashDir;
        $driver = strtolower($volume->driver);
        $serviceId = trim((string) ($volume->driverOptions['service'] ?? ''));
        $physicalId = match ($driver) {
            'localfilesystem' => 'local|' . $this->normalizePhysicalPath($volume->path),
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

        return $physicalId . '|' . $trashKey;
    }
}
