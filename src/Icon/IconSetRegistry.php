<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Icon;

use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Loads SVG icon sets from resources/icons/<set_name>/ (or an explicitly configured custom directory path)
 * across three namespaces:
 *   - icons  (file & folder icons: folder, file, pdf, excel, word, zip, video, audio, code)
 *   - ui     (all toolbar, sidebar, context menu, inspector & modal chrome icons — overridable via <dir>/ui/<key>.svg)
 *   - badges (folder badge overlay icons — overridable & extensible via <dir>/badges/<key>.svg).
 */
final class IconSetRegistry implements ResetInterface
{
    private const array BUILTIN_SETS = ['classic', 'windows11', 'macos', 'linux', 'minimal', 'vscode'];
    private const array FILE_ICON_KEYS = ['folder', 'file', 'pdf', 'excel', 'word', 'zip', 'video', 'audio', 'code'];
    private const array UI_ICON_KEYS = [
        'menu', 'back', 'forward', 'up', 'refresh', 'search', 'search_deep',
        'grid', 'list', 'trash', 'new_folder', 'upload', 'download',
        'fullscreen', 'exit_fullscreen', 'settings', 'close', 'open',
        'preview', 'edit_image', 'tag', 'archive', 'link', 'share',
        'move', 'duplicate', 'cut', 'copy', 'paste', 'color',
        'select_all', 'sort', 'rename', 'star', 'disk', 'cloud',
        'aws_s3', 'cloudflare_r2', 'supabase', 'backblaze_b2', 'minio', 'gcs', 'sftp',
        'cloud_upload', 'quota', 'more', 'sun', 'moon', 'sparkles',
    ];
    public const array BADGE_ICON_KEYS = [
        'image', 'video', 'doc', 'bag', 'star', 'lock', 'pen',
        'cart', 'users', 'tag', 'archive', 'code', 'heart', 'globe',
    ];

    /**
     * @var array<string, array{
     *     name: string,
     *     defaultFolderColor: string,
     *     icons: array<string, string>,
     *     ui: array<string, string>,
     *     badges: array<string, string>
     * }>
     */
    private array $cache = [];

    /** @var array<string, string> */
    private array $inlineRenderCache = [];

    /** @var array<string, bool> */
    private array $builtinSubdirExistsCache = [];

    /** @var array<string, array<string, string>> */
    private array $builtinSharedMapCache = [];

    /** @var array<string, array<string, string>> */
    private array $builtinSingleIconCache = [];

    /** @var array<string, array{defaultFolderColor: string}> */
    private array $metaCache = [];

    public function __construct(
        private readonly string $bundleIconsDir,
        private readonly SvgSanitizer $svgSanitizer = new SvgSanitizer(),
        private readonly ?CacheItemPoolInterface $cachePool = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function getAvailableSets(): array
    {
        return self::BUILTIN_SETS;
    }

    /**
     * @return list<string>
     */
    public function getUiIconKeys(): array
    {
        return self::UI_ICON_KEYS;
    }

    /**
     * @return list<string>
     */
    public function getBadgeIconKeys(): array
    {
        return self::BADGE_ICON_KEYS;
    }

    public function isBuiltinSet(string $iconSet): bool
    {
        return in_array(trim($iconSet), self::BUILTIN_SETS, true);
    }

    /** @var array<string, array{ui: array<string, true>, badges: array<string, true>}> */
    private array $customOverrideKeysCache = [];

    /**
     * @return array{
     *     name: string,
     *     defaultFolderColor: string,
     *     icons: array<string, string>,
     *     ui: array<string, string>,
     *     badges: array<string, string>
     * }
     */
    public function getIconSetPayload(string $iconSet = 'classic', bool $allowCustomDirectory = false): array
    {
        $normalized = trim($iconSet) !== '' ? trim($iconSet) : 'classic';
        $isBuiltin = $this->isBuiltinSet($normalized);
        $cacheKey = $isBuiltin
            ? 'builtin:' . $normalized
            : ($allowCustomDirectory ? 'custom:' . $normalized : 'builtin:classic');
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        [$dir, $isCustom] = $this->resolveSetDirectory($normalized, $allowCustomDirectory);
        $poolKey = null;
        $customFingerprint = null;
        if ($this->cachePool !== null) {
            if ($isCustom) {
                // Deterministic pool key per custom directory prevents orphaned PSR-6 entries on edits
                // while verifying the embedded directory fingerprint for immediate invalidation.
                $customFingerprint = $this->buildCustomDirectoryFingerprint($dir);
                $poolKey = 'liveux_fm_iconset_custom_' . md5(FileManagerBundle::VERSION . '|' . $dir);
            } else {
                $poolKey = 'liveux_fm_iconset_' . md5(FileManagerBundle::VERSION . '|' . $dir);
            }
            try {
                $item = $this->cachePool->getItem($poolKey);
                if ($item->isHit()) {
                    $cached = $item->get();
                    if (
                        $isCustom
                        && is_array($cached)
                        && ($cached['fingerprint'] ?? null) === $customFingerprint
                        && is_array($cached['payload'] ?? null)
                        && isset($cached['payload']['icons'], $cached['payload']['ui'], $cached['payload']['badges'])
                    ) {
                        /** @var array{name: string, defaultFolderColor: string, icons: array<string, string>, ui: array<string, string>, badges: array<string, string>} $payloadCached */
                        $payloadCached = $cached['payload'];
                        /** @var array<string, true> $cachedUiOverrides */
                        $cachedUiOverrides = is_array($cached['customUiKeys'] ?? null) ? $cached['customUiKeys'] : [];
                        /** @var array<string, true> $cachedBadgeOverrides */
                        $cachedBadgeOverrides = is_array($cached['customBadgeKeys'] ?? null) ? $cached['customBadgeKeys'] : [];
                        $this->customOverrideKeysCache[$cacheKey] = [
                            'ui' => $cachedUiOverrides,
                            'badges' => $cachedBadgeOverrides,
                        ];

                        return $this->cache[$cacheKey] = $payloadCached;
                    }
                    if (!$isCustom && is_array($cached) && isset($cached['icons'], $cached['ui'], $cached['badges'])) {
                        /** @var array{name: string, defaultFolderColor: string, icons: array<string, string>, ui: array<string, string>, badges: array<string, string>} $cached */
                        return $this->cache[$cacheKey] = $cached;
                    }
                }
            } catch (Throwable) {
            }
        }

        $fallbackFileDir = $this->bundleIconsDir . DIRECTORY_SEPARATOR . 'classic';
        $fallbackUiDir = $this->bundleIconsDir . DIRECTORY_SEPARATOR . '_ui';
        $fallbackBadgeDir = $this->bundleIconsDir . DIRECTORY_SEPARATOR . '_folder_badges';

        $meta = $this->readMeta($dir, $fallbackFileDir, $isCustom);
        $icons = $this->loadIconMap(self::FILE_ICON_KEYS, $dir, $fallbackFileDir, $isCustom);
        $customUiKeys = [];
        $customBadgeKeys = [];
        $ui = $this->loadExtensibleMap(self::UI_ICON_KEYS, $dir . DIRECTORY_SEPARATOR . 'ui', $fallbackUiDir, $isCustom, $customUiKeys, 'ui');
        $badges = $this->loadExtensibleMap(self::BADGE_ICON_KEYS, $dir . DIRECTORY_SEPARATOR . 'badges', $fallbackBadgeDir, $isCustom, $customBadgeKeys, 'badges');

        $payload = [
            'name' => $isCustom ? PathNormalizer::basenameUtf8($dir) : ($this->isBuiltinSet($normalized) ? $normalized : 'classic'),
            'defaultFolderColor' => $meta['defaultFolderColor'],
            'icons' => $icons,
            'ui' => $ui,
            'badges' => $badges,
        ];

        if ($isCustom) {
            $this->customOverrideKeysCache[$cacheKey] = [
                'ui' => $customUiKeys,
                'badges' => $customBadgeKeys,
            ];
        }

        if ($this->cachePool !== null && $poolKey !== null) {
            try {
                $item = $this->cachePool->getItem($poolKey);
                $item->set($isCustom ? [
                    'fingerprint' => $customFingerprint ?? $this->buildCustomDirectoryFingerprint($dir),
                    'payload' => $payload,
                    'customUiKeys' => $customUiKeys,
                    'customBadgeKeys' => $customBadgeKeys,
                ] : $payload);
                $item->expiresAfter($isCustom ? 3600 : 86400);
                $this->cachePool->save($item);
            } catch (Throwable) {
            }
        }

        if (count($this->cache) >= 32) {
            foreach (array_keys($this->cache) as $existingKey) {
                if (str_starts_with($existingKey, 'custom:')) {
                    unset($this->cache[$existingKey]);
                }
            }
            foreach (array_keys($this->metaCache) as $metaKey) {
                if (str_starts_with($metaKey, 'custom:')) {
                    unset($this->metaCache[$metaKey]);
                }
            }
            $this->customOverrideKeysCache = [];
        }

        return $this->cache[$cacheKey] = $payload;
    }

    /**
     * Reads only the requested built-in folder badge SVGs (from the shared PSR-6/in-memory badge map)
     * without loading all 75 icon files for a built-in icon set.
     *
     * @param list<string> $keys
     *
     * @return array<string, string>
     */
    public function getBuiltinBadgeIcons(string $iconSet, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $result = [];
        if ($this->cachePool === null && !isset($this->builtinSharedMapCache['badges'])) {
            foreach ($keys as $key) {
                $svg = $this->readBuiltinSingleSharedIcon('badges', '_folder_badges', $key);
                if ($svg !== '') {
                    $result[$key] = $svg;
                }
            }

            return $result;
        }

        $shared = $this->getBuiltinSharedIconMap('badges', '_folder_badges');
        foreach ($keys as $key) {
            if (isset($shared[$key]) && $shared[$key] !== '') {
                $result[$key] = $shared[$key];
            }
        }

        return $result;
    }

    public function getBuiltinDefaultFolderColor(string $iconSet): string
    {
        $normalized = $this->isBuiltinSet($iconSet) ? trim($iconSet) : 'classic';
        $dir = $this->bundleIconsDir . DIRECTORY_SEPARATOR . $normalized;
        $fallbackDir = $this->bundleIconsDir . DIRECTORY_SEPARATOR . 'classic';

        return $this->readMeta($dir, $fallbackDir, false)['defaultFolderColor'];
    }

    /**
     * Returns sanitized custom override key maps for `ui/` and `badges/` subdirectories of a custom
     * icon set from cache (0 extra syscalls) so SSR payloads only inline valid custom overrides.
     *
     * @return array{ui: array<string, true>, badges: array<string, true>}
     */
    public function getCustomOverrideKeySets(string $iconSet): array
    {
        $normalized = trim($iconSet) !== '' ? trim($iconSet) : 'classic';
        if ($this->isBuiltinSet($normalized)) {
            return ['ui' => [], 'badges' => []];
        }

        $cacheKey = 'custom:' . $normalized;
        if (!isset($this->customOverrideKeysCache[$cacheKey])) {
            $this->getIconSetPayload($normalized, true);
        }

        return $this->customOverrideKeysCache[$cacheKey] ?? ['ui' => [], 'badges' => []];
    }

    private function buildCustomDirectoryFingerprint(string $dir): string
    {
        $parts = [$dir];
        foreach (['', 'ui', 'badges'] as $sub) {
            $scanDir = $sub === '' ? $dir : $dir . DIRECTORY_SEPARATOR . $sub;
            if (!is_dir($scanDir)) {
                continue;
            }
            $entries = @scandir($scanDir);
            if (!is_array($entries)) {
                continue;
            }
            sort($entries);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (PathNormalizer::extensionUtf8($entry) !== 'svg' && $entry !== 'meta.json') {
                    continue;
                }
                $full = $scanDir . DIRECTORY_SEPARATOR . $entry;
                $stat = @stat($full);
                if (is_array($stat)) {
                    $parts[] = $sub . '/' . $entry . ':' . $stat['mtime'] . ':' . $stat['size'];
                }
            }
        }

        return implode('|', $parts);
    }

    /**
     * Renders a sized, CSP-safe inline SVG icon from the active icon set for Twig templates.
     */
    public function renderInlineIcon(
        string $key,
        string $iconSet = 'classic',
        int $size = 14,
        string $group = 'ui',
        string $class = '',
        bool $allowCustomDirectory = true,
        string $fallbackKey = '',
    ): string {
        $boundedSize = max(8, min(128, $size));
        $normalizedSet = trim($iconSet) !== '' ? trim($iconSet) : 'classic';
        $setKey = $this->isBuiltinSet($normalizedSet)
            ? 'builtin:' . $normalizedSet
            : ($allowCustomDirectory ? 'custom:' . $normalizedSet : 'builtin:classic');
        $renderKey = $setKey . '|' . $group . '|' . $key . '|' . $fallbackKey . '|' . $boundedSize . '|' . $class;
        if (isset($this->inlineRenderCache[$renderKey])) {
            return $this->inlineRenderCache[$renderKey];
        }

        $svg = $this->resolveInlineSvgMarkup($key, $normalizedSet, $setKey, $group, $allowCustomDirectory, $fallbackKey);
        $rendered = $svg === '' ? '' : $this->applySvgAttributes($svg, $boundedSize, $class);
        if (count($this->inlineRenderCache) >= 256) {
            $this->inlineRenderCache = [];
        }

        return $this->inlineRenderCache[$renderKey] = $rendered;
    }

    /**
     * Fast single-file lookup for built-in icon sets so cold SSR renders only touch the ~12 icons
     * actually rendered in Twig instead of scanning and reading all 72 SVG files in the set.
     */
    private function resolveInlineSvgMarkup(
        string $key,
        string $normalizedSet,
        string $setKey,
        string $group,
        bool $allowCustomDirectory,
        string $fallbackKey,
    ): string {
        if (isset($this->cache[$setKey]) || !$this->isBuiltinSet($normalizedSet)) {
            $payload = $this->getIconSetPayload($normalizedSet, $allowCustomDirectory);
            $bucket = match ($group) {
                'icons' => $payload['icons'],
                'badges' => $payload['badges'],
                default => $payload['ui'],
            };
            $svg = $bucket[$key] ?? '';
            if ($svg === '' && $fallbackKey !== '') {
                $svg = $bucket[$fallbackKey] ?? '';
            }

            return $svg;
        }

        $svg = $this->readBuiltinSingleIcon($normalizedSet, $group, $key);
        if ($svg === '' && $fallbackKey !== '') {
            $svg = $this->readBuiltinSingleIcon($normalizedSet, $group, $fallbackKey);
        }

        return $svg;
    }

    private function readBuiltinSingleIcon(string $builtinSet, string $group, string $key): string
    {
        if (preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $key) !== 1) {
            return '';
        }
        $setDir = $this->bundleIconsDir . DIRECTORY_SEPARATOR . $builtinSet;
        if ($group === 'icons') {
            if (!in_array($key, self::FILE_ICON_KEYS, true)) {
                return '';
            }

            return $this->readSvg($setDir, $this->bundleIconsDir . DIRECTORY_SEPARATOR . 'classic', $key, false);
        }

        $subDirName = $group === 'badges' ? 'badges' : 'ui';
        $fallbackDirName = $group === 'badges' ? '_folder_badges' : '_ui';
        $setSubDir = $setDir . DIRECTORY_SEPARATOR . $subDirName;
        if (!isset($this->builtinSubdirExistsCache[$setSubDir])) {
            $this->builtinSubdirExistsCache[$setSubDir] = is_dir($setSubDir);
        }
        if ($this->builtinSubdirExistsCache[$setSubDir]) {
            return $this->readSvg($setSubDir, $this->bundleIconsDir . DIRECTORY_SEPARATOR . $fallbackDirName, $key, false);
        }

        // Without a PSR-6 pool, lazily read only the requested icon file instead of eagerly
        // scanning all 49 `_ui` or 14 `_folder_badges` files on disk.
        $bucketKey = $group === 'badges' ? 'badges' : 'ui';
        if ($this->cachePool === null && !isset($this->builtinSharedMapCache[$bucketKey])) {
            return $this->readBuiltinSingleSharedIcon($bucketKey, $fallbackDirName, $key);
        }

        // Fast PSR-6 + in-memory shared map for built-in `_ui` / `_folder_badges` icons: eliminates
        // 18–21 failing `is_file()` probes and repeated per-icon disk reads on cold PHP-FPM requests.
        $sharedMap = $this->getBuiltinSharedIconMap($group, $fallbackDirName);
        if (isset($sharedMap[$key])) {
            return $sharedMap[$key];
        }

        return $this->readBuiltinSingleSharedIcon($bucketKey, $fallbackDirName, $key);
    }

    private function readBuiltinSingleSharedIcon(string $bucketKey, string $fallbackDirName, string $key): string
    {
        $allowedKeys = $bucketKey === 'badges' ? self::BADGE_ICON_KEYS : self::UI_ICON_KEYS;
        if (!in_array($key, $allowedKeys, true)) {
            return '';
        }

        if (isset($this->builtinSingleIconCache[$bucketKey][$key])) {
            return $this->builtinSingleIconCache[$bucketKey][$key];
        }

        $fallbackFile = $this->bundleIconsDir . DIRECTORY_SEPARATOR . $fallbackDirName . DIRECTORY_SEPARATOR . $key . '.svg';
        if (!is_file($fallbackFile)) {
            return $this->builtinSingleIconCache[$bucketKey][$key] = '';
        }
        $content = @file_get_contents($fallbackFile);

        return $this->builtinSingleIconCache[$bucketKey][$key] = is_string($content) ? $this->minifyBuiltinSvg($content) : '';
    }

    /**
     * @return array<string, string>
     */
    private function getBuiltinSharedIconMap(string $group, string $fallbackDirName, bool $useCachePool = true): array
    {
        $bucketKey = $group === 'badges' ? 'badges' : 'ui';
        if (isset($this->builtinSharedMapCache[$bucketKey])) {
            return $this->builtinSharedMapCache[$bucketKey];
        }

        $poolKey = 'liveux_fm_shared_' . $bucketKey . '_' . hash('xxh128', FileManagerBundle::VERSION . '|' . $this->bundleIconsDir);
        if ($useCachePool && $this->cachePool !== null) {
            try {
                $item = $this->cachePool->getItem($poolKey);
                if ($item->isHit()) {
                    $cached = $item->get();
                    if (is_array($cached)) {
                        /** @var array<string, string> $cached */
                        return $this->builtinSharedMapCache[$bucketKey] = $cached;
                    }
                }
            } catch (Throwable) {
            }
        }

        $keys = $bucketKey === 'badges' ? self::BADGE_ICON_KEYS : self::UI_ICON_KEYS;
        $fallbackDir = $this->bundleIconsDir . DIRECTORY_SEPARATOR . $fallbackDirName;
        $map = [];
        foreach ($keys as $k) {
            $path = $fallbackDir . DIRECTORY_SEPARATOR . $k . '.svg';
            if (!is_file($path)) {
                $map[$k] = '';
                continue;
            }
            $raw = @file_get_contents($path);
            $map[$k] = is_string($raw) ? $this->minifyBuiltinSvg($raw) : '';
        }

        if ($useCachePool && $this->cachePool !== null) {
            try {
                $item = $this->cachePool->getItem($poolKey);
                $item->set($map);
                $item->expiresAfter(86400);
                $this->cachePool->save($item);
            } catch (Throwable) {
            }
        }

        return $this->builtinSharedMapCache[$bucketKey] = $map;
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, string>
     */
    private function loadIconMap(array $keys, string $dir, string $fallbackDir, bool $sanitizeCustom): array
    {
        $customFilesByLower = [];
        if ($sanitizeCustom && is_dir($dir)) {
            $entries = @scandir($dir);
            if (is_array($entries)) {
                sort($entries);
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..' || PathNormalizer::extensionUtf8($entry) !== 'svg') {
                        continue;
                    }
                    $lowerStem = strtolower(PathNormalizer::stemUtf8($entry));
                    if (!isset($customFilesByLower[$lowerStem])) {
                        $customFilesByLower[$lowerStem] = $dir . DIRECTORY_SEPARATOR . $entry;
                    }
                }
            }
        }

        $map = [];
        foreach ($keys as $key) {
            $usedCustom = false;
            $svg = $this->readSvg($dir, $fallbackDir, $key, $sanitizeCustom, $usedCustom);
            if ($sanitizeCustom && !$usedCustom && isset($customFilesByLower[strtolower($key)])) {
                $content = $this->readBoundedCustomSvgFile($customFilesByLower[strtolower($key)]);
                if ($content !== null && trim($content) !== '') {
                    $sanitized = $this->svgSanitizer->sanitize($content);
                    if ($sanitized !== '') {
                        $svg = $sanitized;
                    }
                }
            }
            $map[$key] = $svg;
        }

        return $map;
    }

    /**
     * Loads built-in icons plus any extra *.svg files inside a custom icon set subdirectory (ui/ or badges/).
     *
     * @param list<string>        $builtinKeys
     * @param array<string, true> $customKeysOut
     *
     * @return array<string, string>
     */
    private function loadExtensibleMap(
        array $builtinKeys,
        string $customSubDir,
        string $fallbackDir,
        bool $isCustom,
        array &$customKeysOut = [],
        string $bucketKey = '',
    ): array {
        // Built-in sets (and custom sets without ui/ or badges/ overrides) reuse the cached shared map in 1 is_dir() instead of 189 disk syscalls.
        if ((!$isCustom || !is_dir($customSubDir)) && ($bucketKey === 'ui' || $bucketKey === 'badges')) {
            return $this->getBuiltinSharedIconMap($bucketKey, basename($fallbackDir), useCachePool: true);
        }

        $map = [];
        $customKeysLower = [];
        foreach ($builtinKeys as $key) {
            $usedCustom = false;
            $map[$key] = $this->readSvg($customSubDir, $fallbackDir, $key, $isCustom, $usedCustom);
            if ($isCustom && $usedCustom) {
                $customKeysOut[$key] = true;
                $customKeysLower[strtolower($key)] = true;
            }
        }

        $entries = @scandir($customSubDir);
        if (!is_array($entries)) {
            return $map;
        }
        sort($entries);

        $extraCount = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || PathNormalizer::extensionUtf8($entry) !== 'svg') {
                continue;
            }
            $slug = PathNormalizer::stemUtf8($entry);
            if (preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $slug) !== 1) {
                continue;
            }
            $slugLower = strtolower($slug);
            if (isset($customKeysLower[$slugLower])) {
                continue;
            }
            // Match builtin keys case-insensitively (e.g. menu.SVG or Menu.svg on case-sensitive filesystems)
            $targetKey = isset($map[$slugLower]) ? $slugLower : $slug;
            $isExtra = !isset($map[$targetKey]);
            if ($isExtra && $extraCount >= 200) {
                continue;
            }
            $filePath = $customSubDir . DIRECTORY_SEPARATOR . $entry;
            $content = $this->readBoundedCustomSvgFile($filePath);
            if ($content !== null && trim($content) !== '') {
                $sanitized = $this->svgSanitizer->sanitize($content);
                if ($sanitized !== '') {
                    $map[$targetKey] = $sanitized;
                    $customKeysOut[$targetKey] = true;
                    $customKeysLower[$slugLower] = true;
                    if ($isExtra) {
                        ++$extraCount;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function resolveSetDirectory(string $iconSet, bool $allowCustomDirectory): array
    {
        if ($this->isBuiltinSet($iconSet)) {
            $builtinPath = $this->bundleIconsDir . DIRECTORY_SEPARATOR . $iconSet;
            if (is_dir($builtinPath)) {
                return [$builtinPath, false];
            }
        }

        if (
            $allowCustomDirectory
            && (str_contains($iconSet, '/') || str_contains($iconSet, '\\'))
            && is_dir($iconSet)
        ) {
            return [$iconSet, true];
        }

        return [$this->bundleIconsDir . DIRECTORY_SEPARATOR . 'classic', false];
    }

    /**
     * @return array{defaultFolderColor: string}
     */
    private function readMeta(string $dir, string $fallbackDir, bool $isCustom): array
    {
        $metaKey = ($isCustom ? 'custom:' : 'builtin:') . $dir . "\0" . $fallbackDir;
        if (isset($this->metaCache[$metaKey])) {
            return $this->metaCache[$metaKey];
        }

        $path = $dir . DIRECTORY_SEPARATOR . 'meta.json';
        $exists = is_file($path);
        if (!$exists && $fallbackDir !== $dir) {
            $path = $fallbackDir . DIRECTORY_SEPARATOR . 'meta.json';
            $exists = is_file($path);
        }

        $resolved = ['defaultFolderColor' => '#2563eb'];
        if ($exists) {
            $metaSize = @filesize($path);
            $raw = (is_int($metaSize) && $metaSize > 0 && $metaSize <= 65536) ? @file_get_contents($path, false, null, 0, 65537) : false;
            $decoded = (is_string($raw) && strlen($raw) <= 65536) ? json_decode($raw, true) : null;
            $color = is_array($decoded) && is_string($decoded['defaultFolderColor'] ?? null) ? trim($decoded['defaultFolderColor']) : '';
            if ($color !== '' && preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1) {
                $resolved = ['defaultFolderColor' => $color];
            }
        }

        return $this->metaCache[$metaKey] = $resolved;
    }

    private function readSvg(string $dir, string $fallbackDir, string $key, bool $sanitize, bool &$usedCustom = false): string
    {
        $usedCustom = false;
        $customFile = $dir . DIRECTORY_SEPARATOR . $key . '.svg';
        $content = $sanitize ? $this->readBoundedCustomSvgFile($customFile) : (is_file($customFile) ? (@file_get_contents($customFile) ?: null) : null);
        if (is_string($content)) {
            $resolved = $sanitize ? $this->svgSanitizer->sanitize($content) : $this->minifyBuiltinSvg($content);
            if ($resolved !== '') {
                $usedCustom = $sanitize;

                return $resolved;
            }
        }

        $fallbackFile = $fallbackDir . DIRECTORY_SEPARATOR . $key . '.svg';
        if ($fallbackFile === $customFile || !is_file($fallbackFile)) {
            return '';
        }

        $fallbackContent = file_get_contents($fallbackFile);

        return is_string($fallbackContent) ? $this->minifyBuiltinSvg($fallbackContent) : '';
    }

    private function minifyBuiltinSvg(string $svg): string
    {
        $trimmed = trim($svg);
        if ($trimmed === '') {
            return '';
        }
        // Bundled SVGs are already single-line minified on disk; skip 2x regex passes on the fast-path.
        if (!str_contains($trimmed, "\n") && !str_contains($trimmed, "\r") && !str_contains($trimmed, '  ') && !str_contains($trimmed, "\t")) {
            return $trimmed;
        }

        $compact = preg_replace('/>\s+</', '><', $trimmed) ?? $trimmed;

        return preg_replace('/\s{2,}/', ' ', $compact) ?? $compact;
    }

    private function readBoundedCustomSvgFile(string $filePath): ?string
    {
        if (!is_file($filePath)) {
            return null;
        }

        $size = @filesize($filePath);
        if (!is_int($size) || $size <= 0 || $size > 262144) {
            return null;
        }

        $content = @file_get_contents($filePath, false, null, 0, 262145);
        if (!is_string($content) || strlen($content) > 262144) {
            return null;
        }

        return $content;
    }

    public function reset(): void
    {
        // Retain immutable built-in SVG caches across FrankenPHP / RoadRunner worker requests,
        // while evicting custom icon directory entries so on-disk brand icon edits take effect immediately.
        foreach (array_keys($this->cache) as $key) {
            if (str_starts_with($key, 'custom:')) {
                unset($this->cache[$key]);
            }
        }
        foreach (array_keys($this->inlineRenderCache) as $key) {
            if (str_starts_with($key, 'custom:')) {
                unset($this->inlineRenderCache[$key]);
            }
        }
        foreach (array_keys($this->metaCache) as $key) {
            if (str_starts_with($key, 'custom:')) {
                unset($this->metaCache[$key]);
            }
        }
        $this->customOverrideKeysCache = [];
    }

    private function applySvgAttributes(string $svg, int $size, string $class): string
    {
        $trimmed = trim($svg);
        $safeClass = trim($class) === '' ? '' : (preg_replace('/[^a-zA-Z0-9 _-]/', '', trim($class)) ?? '');

        // Fast non-regex path for clean built-in `<svg ...>` roots without pre-existing width/height/class/aria-hidden.
        if (str_starts_with($trimmed, '<svg ') || str_starts_with($trimmed, '<svg>')) {
            $gtPos = strpos($trimmed, '>');
            if ($gtPos !== false) {
                $openTagAttrs = substr($trimmed, 4, $gtPos - 4);
                $lowerAttrs = strtolower($openTagAttrs);
                if (
                    !str_contains($lowerAttrs, 'width=')
                    && !str_contains($lowerAttrs, 'height=')
                    && !str_contains($lowerAttrs, 'class=')
                    && !str_contains($lowerAttrs, 'aria-hidden=')
                    && !str_contains($openTagAttrs, ' =')
                    && !str_contains($openTagAttrs, "\t=")
                    && preg_match('/(?:^|\s)(?:width|height|class|aria-hidden)\s*=/i', $openTagAttrs) !== 1
                    && !str_ends_with(rtrim($openTagAttrs), '/')
                ) {
                    $cleanAttrs = str_replace(
                        [' xmlns="http://www.w3.org/2000/svg"', " xmlns='http://www.w3.org/2000/svg'"],
                        '',
                        $openTagAttrs,
                    );
                    $extraAttr = sprintf(' width="%d" height="%d" aria-hidden="true"', $size, $size);
                    if ($safeClass !== '') {
                        $tokens = array_values(array_unique(array_filter(explode(' ', $safeClass), static fn (string $t): bool => $t !== '')));
                        if ($tokens !== []) {
                            $extraAttr .= sprintf(' class="%s"', htmlspecialchars(implode(' ', $tokens), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                        }
                    }

                    return '<svg' . $extraAttr . $cleanAttrs . substr($trimmed, $gtPos);
                }
            }
        }

        // Only modify the root <svg ...> opening tag so inner elements (e.g. <rect width=".." height="..">) remain intact.
        $result = preg_replace_callback(
            '/^<((?:[a-zA-Z_][\w.-]*:)?svg)(?=[\s\/>])([^>]*)>/i',
            static function (array $matches) use ($size, $safeClass): string {
                $tagName = $matches[1];
                $attrs = $matches[2];
                $mergedClasses = [];
                if (preg_match('/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attrs, $cm) === 1) {
                    $rawExisting = $cm[1] !== '' ? $cm[1] : ($cm[2] ?? '');
                    $cleanExisting = preg_replace('/[^a-zA-Z0-9 _-]/', '', $rawExisting) ?? '';
                    foreach (preg_split('/\s+/', trim($cleanExisting)) ?: [] as $token) {
                        if ($token !== '') {
                            $mergedClasses[$token] = $token;
                        }
                    }
                }
                foreach (preg_split('/\s+/', trim($safeClass)) ?: [] as $token) {
                    if ($token !== '') {
                        $mergedClasses[$token] = $token;
                    }
                }

                $rootAttrs = preg_replace('/\s+(?:width|height|aria-hidden|class)\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', '', $attrs) ?? $attrs;
                // HTML5 inline <svg> automatically resolves the SVG namespace; stripping redundant xmlns trims ~35 bytes per icon.
                $rootAttrs = preg_replace('/\s+xmlns\s*=\s*(?:"http:\/\/www\.w3\.org\/2000\/svg"|\'http:\/\/www\.w3\.org\/2000\/svg\')/i', '', $rootAttrs) ?? $rootAttrs;
                $extraAttr = sprintf(' width="%d" height="%d" aria-hidden="true"', $size, $size);
                if ($mergedClasses !== []) {
                    $extraAttr .= sprintf(' class="%s"', htmlspecialchars(implode(' ', $mergedClasses), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                }

                return '<' . $tagName . $extraAttr . $rootAttrs . '>';
            },
            $trimmed,
            1,
        );

        return is_string($result) ? $result : $trimmed;
    }
}
