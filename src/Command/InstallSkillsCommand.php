<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Command;

use LiveUX\FileManagerBundle\Security\PathNormalizer;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Installs LiveUX FileManagerBundle AI Agent Skills (SKILL.md) into the host project's
 * coding-agent directory (.agents/skills, .claude/skills, .cursor/skills, .github/skills).
 */
#[AsCommand(
    name: 'file-manager:skills:install',
    description: 'Installs LiveUX FileManagerBundle AI Agent Skills (SKILL.md) for Antigravity, Claude Code, Cursor, Copilot, and Codex.',
)]
final class InstallSkillsCommand extends Command
{
    /** @var array<string, string> */
    private const array TARGET_MAP = [
        'agents' => '.agents/skills',
        'claude' => '.claude/skills',
        'cursor' => '.cursor/skills',
        'copilot' => '.github/skills',
    ];

    public function __construct(
        private readonly string $bundleSkillsDir,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'target',
                't',
                InputOption::VALUE_REQUIRED,
                'Target AI agent root: agents (.agents/skills), claude (.claude/skills), cursor (.cursor/skills), copilot (.github/skills), or all',
                'agents',
            )
            ->addOption(
                'dir',
                null,
                InputOption::VALUE_REQUIRED,
                'Custom destination directory (overrides --target)',
            )
            ->addOption(
                'only',
                null,
                InputOption::VALUE_REQUIRED,
                'Comma-separated skill names or short suffixes (e.g. "setup,security")',
            )
            ->addOption(
                'symlink',
                null,
                InputOption::VALUE_NONE,
                'Create symlinks instead of copying files (falls back to copy if OS denies symlink privilege)',
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Overwrite existing skill directories in the target location',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Preview skills and destinations without writing files',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $availableSkills = $this->discoverBundleSkills();
        if ($availableSkills === []) {
            $io->error(sprintf('No skills found in bundle directory "%s".', $this->bundleSkillsDir));

            return Command::FAILURE;
        }

        $onlyOption = $input->getOption('only');
        $selectedSkills = $this->filterSkills($availableSkills, is_string($onlyOption) ? $onlyOption : null);
        if ($selectedSkills === []) {
            $io->error(sprintf(
                'No bundle skills matched --only="%s". Available: %s',
                (string) $onlyOption,
                implode(', ', array_keys($availableSkills)),
            ));

            return Command::FAILURE;
        }

        $destinations = $this->resolveDestinations($input, $io);
        if ($destinations === null) {
            return Command::FAILURE;
        }

        $useSymlink = (bool) $input->getOption('symlink');
        $force = (bool) $input->getOption('force');
        $dryRun = (bool) $input->getOption('dry-run');

        foreach ($destinations as $destRoot) {
            try {
                $this->assertNoSymlinkedAncestors($destRoot);
            } catch (RuntimeException $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }
            foreach ($selectedSkills as $skillName => $sourceDir) {
                $targetPath = $destRoot . DIRECTORY_SEPARATOR . (string) $skillName;
                if ($this->pathsOverlap($sourceDir, $targetPath) || $this->pathsOverlap($this->bundleSkillsDir, $targetPath)) {
                    $io->error(sprintf(
                        'Refusing to install skill "%s" into "%s" because the destination overlaps the bundle source directory.',
                        (string) $skillName,
                        $this->formatDisplayPath($targetPath),
                    ));

                    return Command::FAILURE;
                }
            }
        }

        $installed = 0;
        $skipped = 0;
        $rows = [];

        foreach ($destinations as $destRoot) {
            foreach ($selectedSkills as $skillName => $sourceDir) {
                $skillNameStr = (string) $skillName;
                $targetPath = $destRoot . DIRECTORY_SEPARATOR . $skillNameStr;
                try {
                    $status = $this->installSingleSkill($sourceDir, $targetPath, $useSymlink, $force, $dryRun);
                } catch (RuntimeException $e) {
                    $io->error($e->getMessage());

                    return Command::FAILURE;
                }
                if ($status === 'skipped') {
                    ++$skipped;
                } else {
                    ++$installed;
                }
                $rows[] = [$skillNameStr, $this->formatDisplayPath($targetPath), $status];
            }
        }

        $io->title('LiveUX FileManagerBundle — AI Agent Skills');
        $io->table(['Skill', 'Destination', 'Status'], $rows);

        if ($dryRun) {
            $io->note(sprintf('Dry run complete: %d skill(s) would be installed, %d skipped.', $installed, $skipped));

            return Command::SUCCESS;
        }

        $io->success(sprintf('Processed %d skill(s) installed, %d skipped.', $installed, $skipped));

        return Command::SUCCESS;
    }

    /**
     * @return array<string, string> skill name => absolute source directory
     */
    private function discoverBundleSkills(): array
    {
        if (!is_dir($this->bundleSkillsDir)) {
            return [];
        }

        $entries = scandir($this->bundleSkillsDir);
        if ($entries === false) {
            return [];
        }

        $skills = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (preg_match('/^[a-z0-9-]+$/', $entry) !== 1) {
                continue;
            }
            $dir = $this->bundleSkillsDir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($dir) && is_file($dir . DIRECTORY_SEPARATOR . 'SKILL.md')) {
                $skills[$entry] = $dir;
            }
        }

        ksort($skills);

        return $skills;
    }

    /**
     * @param array<string, string> $availableSkills
     *
     * @return array<string, string>
     */
    private function filterSkills(array $availableSkills, ?string $onlyOption): array
    {
        if ($onlyOption === null || trim($onlyOption) === '') {
            return $availableSkills;
        }

        $tokens = array_values(array_filter(
            array_map(static fn (string $v): string => strtolower(trim($v)), explode(',', $onlyOption)),
            static fn (string $v): bool => $v !== '',
        ));

        $matched = [];
        foreach ($availableSkills as $name => $dir) {
            $nameStr = (string) $name;
            foreach ($tokens as $token) {
                if (str_contains($nameStr, $token)) {
                    $matched[$nameStr] = $dir;
                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * @return list<string>|null
     */
    private function resolveDestinations(InputInterface $input, SymfonyStyle $io): ?array
    {
        $customDir = $input->getOption('dir');
        if (is_string($customDir) && trim($customDir) !== '') {
            $resolved = $this->resolveCustomDirectory(trim($customDir));
            if ($resolved === null) {
                $io->error('Invalid --dir option: path must resolve to a subdirectory inside the project directory without ".." traversal.');

                return null;
            }

            return [$resolved];
        }

        $targetOpt = strtolower(trim((string) $input->getOption('target')));
        if ($targetOpt === 'all') {
            $all = [];
            foreach (self::TARGET_MAP as $relPath) {
                $all[] = $this->joinPath($this->projectDir, $relPath);
            }

            return $all;
        }

        if (!array_key_exists($targetOpt, self::TARGET_MAP)) {
            $io->error(sprintf(
                'Unknown --target "%s". Allowed values: %s, all.',
                $targetOpt,
                implode(', ', array_keys(self::TARGET_MAP)),
            ));

            return null;
        }

        return [$this->joinPath($this->projectDir, self::TARGET_MAP[$targetOpt])];
    }

    private function resolveCustomDirectory(string $rawDir): ?string
    {
        $normalized = str_replace('\\', '/', $rawDir);
        if (preg_match('#(^|/)\.\.(/|$)#', $normalized) === 1 || str_contains($normalized, "\0")) {
            return null;
        }

        $isAbsolute = str_starts_with($normalized, '/')
            || preg_match('/^[a-zA-Z]:\//', $normalized) === 1;

        $rawCombined = $isAbsolute
            ? $normalized
            : rtrim(str_replace('\\', '/', $this->projectDir), '/') . '/' . ltrim($normalized, '/');
        $canonicalSlashes = $this->collapseSingleDotSegments($rawCombined);
        $candidate = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $canonicalSlashes), DIRECTORY_SEPARATOR);

        $projectPrefix = $this->normalizeComparablePath(rtrim($this->projectDir, '/\\')) . '/';
        $candidateComparable = $this->normalizeComparablePath($candidate);
        if (!str_starts_with($candidateComparable, $projectPrefix) || $candidateComparable === rtrim($projectPrefix, '/')) {
            return null;
        }

        return $candidate;
    }

    private function collapseSingleDotSegments(string $slashPath): string
    {
        $prefix = '';
        $rest = $slashPath;
        if (preg_match('/^([a-zA-Z]:\/|\/)/', $slashPath, $m) === 1) {
            $prefix = $m[1];
            $rest = substr($slashPath, strlen($prefix));
        }

        $clean = [];
        foreach (explode('/', $rest) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $clean[] = $segment;
        }

        return $prefix . implode('/', $clean);
    }

    private function normalizeComparablePath(string $path): string
    {
        $clean = rtrim(str_replace('\\', '/', $path), '/');
        if (\PHP_OS_FAMILY === 'Windows' || \PHP_OS_FAMILY === 'Darwin') {
            return PathNormalizer::foldCaseInsensitivePath($clean);
        }

        return $clean;
    }

    private function pathsOverlap(string $sourceDir, string $targetPath): bool
    {
        $sourceComparable = $this->normalizeComparablePath(realpath($sourceDir) ?: $sourceDir);
        $targetComparable = $this->resolveComparableTargetPath($targetPath);

        return $targetComparable === $sourceComparable
            || str_starts_with($targetComparable, $sourceComparable . '/')
            || str_starts_with($sourceComparable, $targetComparable . '/');
    }

    private function resolveComparableTargetPath(string $targetPath): string
    {
        $cursor = $targetPath;
        $suffix = [];

        if (is_link($cursor) || $this->isWindowsDirectoryJunction($cursor)) {
            $suffix[] = PathNormalizer::basenameUtf8(str_replace('\\', '/', $cursor));
            $cursor = dirname($cursor);
        }

        for ($depth = 0; $depth < 64; ++$depth) {
            if (file_exists($cursor)) {
                break;
            }
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $suffix[] = PathNormalizer::basenameUtf8(str_replace('\\', '/', $cursor));
            $cursor = $parent;
        }

        $base = realpath($cursor) ?: $cursor;
        $resolved = $suffix === []
            ? $base
            : rtrim($base, '/\\') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, array_reverse($suffix));

        return $this->normalizeComparablePath($resolved);
    }

    private function installSingleSkill(
        string $sourceDir,
        string $targetPath,
        bool $useSymlink,
        bool $force,
        bool $dryRun,
    ): string {
        if ($this->pathsOverlap($sourceDir, $targetPath) || $this->pathsOverlap($this->bundleSkillsDir, $targetPath)) {
            throw new RuntimeException(sprintf('Refusing to install skill into "%s" because it overlaps source directory "%s".', $targetPath, $sourceDir));
        }

        $exists = is_dir($targetPath) || is_file($targetPath) || is_link($targetPath);
        if ($exists && !$force) {
            return 'skipped';
        }

        if ($dryRun) {
            return $exists ? 'would overwrite' : ($useSymlink ? 'would symlink' : 'would copy');
        }

        $parentDir = dirname($targetPath);
        $this->assertNoSymlinkedAncestors($parentDir);
        if (!is_dir($parentDir) && !@mkdir($parentDir, 0775, true) && !is_dir($parentDir)) {
            throw new RuntimeException(sprintf('Unable to create destination directory "%s".', $parentDir));
        }

        if ($useSymlink) {
            if ($exists) {
                $backupPath = $parentDir . DIRECTORY_SEPARATOR . '.' . basename($targetPath) . '.bak.' . bin2hex(random_bytes(4));
                if (!@rename($targetPath, $backupPath)) {
                    throw new RuntimeException(sprintf('Unable to replace existing skill "%s".', $targetPath));
                }
                if (@symlink($sourceDir, $targetPath)) {
                    $this->removePath($backupPath);

                    return 'symlinked';
                }
                try {
                    $this->copyDirectory($sourceDir, $targetPath);
                    $this->removePath($backupPath);

                    return 'copied (symlink fallback)';
                } catch (Throwable $e) {
                    $this->removePath($targetPath);
                    if (!@rename($backupPath, $targetPath)) {
                        throw new RuntimeException(sprintf('Unable to restore existing skill "%s" after failed replacement; backup kept at "%s".', $targetPath, $backupPath), 0, $e);
                    }

                    throw $e;
                }
            }
            if (@symlink($sourceDir, $targetPath)) {
                return 'symlinked';
            }
        }

        if ($exists) {
            $tmpPath = $parentDir . DIRECTORY_SEPARATOR . '.' . basename($targetPath) . '.tmp.' . bin2hex(random_bytes(4));
            $backupPath = $parentDir . DIRECTORY_SEPARATOR . '.' . basename($targetPath) . '.bak.' . bin2hex(random_bytes(4));
            try {
                $this->copyDirectory($sourceDir, $tmpPath);
            } catch (Throwable $e) {
                $this->removePath($tmpPath);

                throw $e;
            }
            if (!@rename($targetPath, $backupPath)) {
                $this->removePath($tmpPath);
                throw new RuntimeException(sprintf('Unable to replace existing skill "%s".', $targetPath));
            }
            if (!@rename($tmpPath, $targetPath)) {
                $this->removePath($tmpPath);
                if (!@rename($backupPath, $targetPath)) {
                    throw new RuntimeException(sprintf('Unable to finalize skill "%s" and could not restore backup kept at "%s".', $targetPath, $backupPath));
                }
                throw new RuntimeException(sprintf('Unable to finalize skill "%s".', $targetPath));
            }
            $this->removePath($backupPath);

            return 'overwritten';
        }

        try {
            $this->copyDirectory($sourceDir, $targetPath);
        } catch (Throwable $e) {
            $this->removePath($targetPath);

            throw $e;
        }

        return $useSymlink ? 'copied (symlink fallback)' : 'copied';
    }

    private function copyDirectory(string $source, string $destination): void
    {
        if (!is_dir($destination) && !@mkdir($destination, 0775, true) && !is_dir($destination)) {
            throw new RuntimeException(sprintf('Unable to create directory "%s".', $destination));
        }

        $entries = scandir($source);
        if ($entries === false) {
            throw new RuntimeException(sprintf('Unable to read directory "%s".', $source));
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $srcPath = $source . DIRECTORY_SEPARATOR . $entry;
            if (is_link($srcPath)) {
                continue;
            }
            $dstPath = $destination . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($srcPath)) {
                $this->copyDirectory($srcPath, $dstPath);
            } elseif (!copy($srcPath, $dstPath)) {
                throw new RuntimeException(sprintf('Unable to copy "%s" to "%s".', $srcPath, $dstPath));
            }
        }
    }

    private function removePath(string $path): void
    {
        if (is_link($path)) {
            // On Windows, directory symlinks (including dangling ones) require rmdir() rather than unlink().
            if (!@unlink($path)) {
                @rmdir($path);
            }

            return;
        }

        if (is_file($path)) {
            @unlink($path);

            return;
        }

        if ($this->isWindowsDirectoryJunction($path)) {
            @rmdir($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->removePath($path . DIRECTORY_SEPARATOR . $entry);
            }
        }

        @rmdir($path);
    }

    private function isWindowsDirectoryJunction(string $path): bool
    {
        if (\PHP_OS_FAMILY !== 'Windows' || (!file_exists($path) && !is_dir($path))) {
            return false;
        }

        $realPath = realpath($path);
        if ($realPath === false) {
            return true;
        }

        $parent = dirname($path);
        $realParent = realpath($parent);
        $expected = ($realParent !== false ? $realParent : $parent) . DIRECTORY_SEPARATOR . PathNormalizer::basenameUtf8(str_replace('\\', '/', $path));

        return $this->normalizeComparablePath($realPath) !== $this->normalizeComparablePath($expected);
    }

    private function assertNoSymlinkedAncestors(string $directory): void
    {
        $realProject = realpath($this->projectDir);
        if ($realProject === false) {
            throw new RuntimeException(sprintf('Unable to resolve canonical project directory "%s".', $this->projectDir));
        }

        $projectComparable = $this->normalizeComparablePath($this->projectDir);
        $realProjectComparable = $this->normalizeComparablePath($realProject);
        $cursor = $directory;
        $reachedProjectRoot = false;

        for ($depth = 0; $depth < 64; ++$depth) {
            $cursorComparable = $this->normalizeComparablePath($cursor);
            if ($cursorComparable === $projectComparable) {
                $reachedProjectRoot = true;
                break;
            }
            if ($cursorComparable === '' || !str_starts_with($cursorComparable, $projectComparable . '/')) {
                break;
            }
            if (is_link($cursor)) {
                throw new RuntimeException(sprintf('Refusing to write through symlinked ancestor directory "%s".', $cursor));
            }
            if (file_exists($cursor)) {
                $realCursor = realpath($cursor);
                $expectedComparable = $realProjectComparable . substr($cursorComparable, strlen($projectComparable));
                if ($realCursor === false || $this->normalizeComparablePath($realCursor) !== $expectedComparable) {
                    throw new RuntimeException(sprintf('Refusing to write through redirected ancestor directory "%s".', $cursor));
                }
            }
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
        }

        if (!$reachedProjectRoot) {
            throw new RuntimeException(sprintf('Refusing to write to directory "%s": ancestor validation did not reach project root.', $directory));
        }
    }

    private function joinPath(string $base, string $relative): string
    {
        $cleanBase = rtrim($base, '/\\');
        $cleanRel = str_replace('/', DIRECTORY_SEPARATOR, ltrim($relative, '/\\'));

        return $cleanBase . DIRECTORY_SEPARATOR . $cleanRel;
    }

    private function formatDisplayPath(string $absolutePath): string
    {
        $prefix = rtrim($this->projectDir, '/\\') . DIRECTORY_SEPARATOR;
        if (str_starts_with($absolutePath, $prefix)) {
            return str_replace('\\', '/', substr($absolutePath, strlen($prefix)));
        }

        return str_replace('\\', '/', $absolutePath);
    }
}
