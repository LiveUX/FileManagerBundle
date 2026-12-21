<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Command;

use League\Flysystem\FilesystemException;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'file-manager:duplicates',
    description: 'Finds duplicate files (identical SHA-256 content) and calculates reclaimable space per profile/volume.',
)]
final class DuplicatesCommand extends Command
{
    public function __construct(
        private readonly ProfileFileScanner $scanner,
        private readonly DuplicateDetector $duplicateDetector,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::OPTIONAL, 'Optional profile name (scans all profiles if omitted)')
            ->addOption('volume', null, InputOption::VALUE_REQUIRED, 'Optional volume name filter')
            ->addOption('min-size', null, InputOption::VALUE_REQUIRED, 'Ignore files smaller than this byte count', '0')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output results as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $profileArg = $input->getArgument('profile');
        $volumeOpt = $input->getOption('volume');
        $minSizeOpt = $input->getOption('min-size');
        $asJson = (bool) $input->getOption('json');

        $profileName = is_string($profileArg) && trim($profileArg) !== '' ? trim($profileArg) : null;
        $volumeFilter = is_string($volumeOpt) && trim($volumeOpt) !== '' ? trim($volumeOpt) : null;
        $rawMinSize = is_string($minSizeOpt) ? trim($minSizeOpt) : '0';
        $minSizeDigits = ltrim($rawMinSize, '0');
        $parsedMinSize = $minSizeDigits === '' ? 0 : filter_var($minSizeDigits, FILTER_VALIDATE_INT);
        if (!ctype_digit($rawMinSize) || $parsedMinSize === false) {
            return $this->fail($io, $output, $asJson, sprintf('Invalid --min-size value "%s". Expected a non-negative integer byte count.', (string) $minSizeOpt));
        }
        $minSize = $parsedMinSize;

        try {
            $profiles = $this->scanner->resolveTargetProfiles($profileName);
        } catch (FileManagerException $e) {
            return $this->fail($io, $output, $asJson, $e->getMessage());
        }

        $report = [];
        $rows = [];
        $totalGroups = 0;
        $totalWastedBytes = 0;
        $matchedVolumes = 0;
        $seenPhysicalVolumes = [];

        foreach ($profiles as $profile) {
            try {
                $volumes = $this->scanner->resolveTargetVolumes($profile, $volumeFilter);
            } catch (FileManagerException $e) {
                if ($profileName === null && $volumeFilter !== null) {
                    continue;
                }

                return $this->fail($io, $output, $asJson, $e->getMessage());
            }

            foreach ($volumes as $volume) {
                ++$matchedVolumes;
                if ($this->scanner->volumeUsesUserIdToken($profile, $volume->name)) {
                    if (!$asJson) {
                        $io->note(sprintf('Skipping volume "%s" on profile "%s" (uses runtime {user_id} token).', $volume->name, $profile->name));
                    }
                    continue;
                }
                $volKey = $this->buildPhysicalVolumeKey($volume);
                if ($profileName === null && isset($seenPhysicalVolumes[$volKey])) {
                    continue;
                }
                $seenPhysicalVolumes[$volKey] = true;
                if ($this->scanner->volumeUsesDateTokens($profile, $volume->name) && !$asJson) {
                    $io->note(sprintf('Volume "%s" on profile "%s" uses date tokens ({Y}/{m}/{d}): scanning current period only.', $volume->name, $profile->name));
                }
                try {
                    $groups = $this->duplicateDetector->findAllDuplicates($profile, $volume->name, $minSize);
                } catch (FileManagerException|FilesystemException $e) {
                    $safeMessage = (new CloudErrorClassifier())->sanitizeDiagnosticText($e->getMessage());

                    return $this->fail($io, $output, $asJson, $safeMessage);
                }
                foreach ($groups as $hash => $entries) {
                    ++$totalGroups;
                    $sizeEach = max(0, (int) ($entries[0]['size'] ?? 0));
                    $dupCount = max(0, count($entries) - 1);
                    $wasted = ($dupCount > 0 && $sizeEach > intdiv(PHP_INT_MAX, $dupCount))
                        ? PHP_INT_MAX
                        : ($sizeEach * $dupCount);
                    $totalWastedBytes = ($wasted > PHP_INT_MAX - $totalWastedBytes)
                        ? PHP_INT_MAX
                        : ($totalWastedBytes + $wasted);
                    $paths = array_map(static fn (array $e): string => $e['path'], $entries);

                    $report[] = [
                        'profile' => $profile->name,
                        'volume' => $volume->name,
                        'sha256' => $hash,
                        'count' => count($entries),
                        'sizeEach' => $sizeEach,
                        'reclaimableBytes' => $wasted,
                        'files' => $paths,
                    ];

                    $rows[] = [
                        $profile->name . ':' . $volume->name,
                        substr($hash, 0, 12),
                        count($entries),
                        $this->scanner->formatBytes($wasted),
                        implode("\n", $paths),
                    ];
                }
            }
        }

        if ($volumeFilter !== null && $matchedVolumes === 0) {
            return $this->fail($io, $output, $asJson, sprintf('Volume "%s" is not attached to any matched profile.', $volumeFilter));
        }

        if ($asJson) {
            $output->writeln(json_encode([
                'groups' => $totalGroups,
                'reclaimableBytes' => $totalWastedBytes,
                'reclaimableFormatted' => $this->scanner->formatBytes($totalWastedBytes),
                'duplicates' => $report,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $io->title('LiveUX FileManager — Duplicate File Report (SHA-256)');
        if ($rows === []) {
            $io->success('No duplicate files found.');

            return Command::SUCCESS;
        }

        $io->table(['Profile:Volume', 'SHA-256', 'Copies', 'Reclaimable', 'Paths'], $rows);
        $io->warning(sprintf(
            'Found %d duplicate group(s) wasting %s of storage.',
            $totalGroups,
            $this->scanner->formatBytes($totalWastedBytes),
        ));

        return Command::SUCCESS;
    }

    private function fail(SymfonyStyle $io, OutputInterface $output, bool $asJson, string $message): int
    {
        if ($asJson) {
            $output->writeln(json_encode(['error' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        } else {
            $io->error($message);
        }

        return Command::FAILURE;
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

    private function buildPhysicalVolumeKey(VolumeConfig $volume): string
    {
        $driver = strtolower($volume->driver);
        $serviceId = trim((string) ($volume->driverOptions['service'] ?? ''));

        return match ($driver) {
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
    }
}
