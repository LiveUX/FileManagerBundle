<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Twig\Extension;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\RemoteUrlImporter;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Psr\Container\ContainerInterface;
use Stringable;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Lazy Twig runtime backing all `liveux_fm_*` functions and filters.
 * Instantiated on demand only when a template actually invokes a FileManager Twig helper,
 * avoiding eager DI construction of bundle services on unrelated host pages.
 */
final class FileManagerTwigRuntime implements RuntimeExtensionInterface, ResetInterface
{
    private const array PREVIEW_IMAGE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico',
    ];

    private readonly FileSecurityGuard $securityGuard;

    private ?MessageTranslator $fallbackTranslator = null;

    /** @var array<string, string> */
    private array $endpointPathCache = [];

    /** @var array<string, ?string> */
    private array $endpointOriginCache = [];

    /** @var array<string, ?string> */
    private array $staticQueryRouteBaseCache = [];

    /** @var array<string, string> */
    private array $thumbUrlBaseCache = [];

    /** @var array<string, string> */
    private array $downloadUrlBaseCache = [];

    /** @var array<string, ?ProfileConfig> */
    private array $profileConfigCache = [];

    /** @var array<string, ?string> */
    private array $publicUrlPrefixCache = [];

    /** @var array<string, list<array{prefix: string, volume: string}>> */
    private array $allPublicUrlPrefixesCache = [];

    /** @var array<string, bool> */
    private array $thumbnailEnabledCache = [];

    /** @var array<string, array{name: string, href: ?string, imgSrc: ?string}> */
    private array $describedItemCache = [];

    private const int MAX_DESCRIBED_CACHE_ENTRIES = 512;

    private ?IconSetRegistry $resolvedIconSetRegistry = null;
    private bool $iconSetRegistryResolved = false;

    private ?MessageTranslator $resolvedMessageTranslator = null;
    private bool $messageTranslatorResolved = false;

    private ?ConfigProviderInterface $resolvedConfigProvider = null;
    private bool $configProviderResolved = false;

    private ?VolumeRegistry $resolvedVolumeRegistry = null;
    private bool $volumeRegistryResolved = false;

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ?IconSetRegistry $iconSetRegistry = null,
        private readonly ?MessageTranslator $messageTranslator = null,
        private readonly ?ConfigProviderInterface $configProvider = null,
        private readonly ?VolumeRegistry $volumeRegistry = null,
        private readonly PathNormalizer $pathNormalizer = new PathNormalizer(),
        ?FileSecurityGuard $securityGuard = null,
        private readonly ?ContainerInterface $lazyServices = null,
    ) {
        $this->securityGuard = $securityGuard ?? new FileSecurityGuard();
    }

    private function getIconSetRegistry(): ?IconSetRegistry
    {
        if ($this->iconSetRegistry !== null) {
            return $this->iconSetRegistry;
        }
        if ($this->iconSetRegistryResolved) {
            return $this->resolvedIconSetRegistry;
        }
        $this->iconSetRegistryResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('iconSetRegistry')) {
            $svc = $this->lazyServices->get('iconSetRegistry');
            $this->resolvedIconSetRegistry = $svc instanceof IconSetRegistry ? $svc : null;
        }

        return $this->resolvedIconSetRegistry;
    }

    private function getMessageTranslator(): ?MessageTranslator
    {
        if ($this->messageTranslator !== null) {
            return $this->messageTranslator;
        }
        if ($this->messageTranslatorResolved) {
            return $this->resolvedMessageTranslator;
        }
        $this->messageTranslatorResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('messageTranslator')) {
            $svc = $this->lazyServices->get('messageTranslator');
            $this->resolvedMessageTranslator = $svc instanceof MessageTranslator ? $svc : null;
        }

        return $this->resolvedMessageTranslator;
    }

    private function getConfigProvider(): ?ConfigProviderInterface
    {
        if ($this->configProvider !== null) {
            return $this->configProvider;
        }
        if ($this->configProviderResolved) {
            return $this->resolvedConfigProvider;
        }
        $this->configProviderResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('configProvider')) {
            $svc = $this->lazyServices->get('configProvider');
            $this->resolvedConfigProvider = $svc instanceof ConfigProviderInterface ? $svc : null;
        }

        return $this->resolvedConfigProvider;
    }

    private function getVolumeRegistry(): ?VolumeRegistry
    {
        if ($this->volumeRegistry !== null) {
            return $this->volumeRegistry;
        }
        if ($this->volumeRegistryResolved) {
            return $this->resolvedVolumeRegistry;
        }
        $this->volumeRegistryResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('volumeRegistry')) {
            $svc = $this->lazyServices->get('volumeRegistry');
            $this->resolvedVolumeRegistry = $svc instanceof VolumeRegistry ? $svc : null;
        }

        return $this->resolvedVolumeRegistry;
    }

    public function reset(): void
    {
        $this->fallbackTranslator = null;
        $this->endpointPathCache = [];
        $this->endpointOriginCache = [];
        $this->staticQueryRouteBaseCache = [];
        $this->thumbUrlBaseCache = [];
        $this->downloadUrlBaseCache = [];
        $this->profileConfigCache = [];
        $this->publicUrlPrefixCache = [];
        $this->allPublicUrlPrefixesCache = [];
        $this->thumbnailEnabledCache = [];
        $this->describedItemCache = [];
    }

    private function resolveRequestContextKey(): string
    {
        try {
            $ctx = $this->urlGenerator->getContext();

            return $ctx->getScheme() . '|' . $ctx->getHost() . '|' . $ctx->getHttpPort() . '|' . $ctx->getHttpsPort() . '|' . $ctx->getBaseUrl() . '|' . (string) ($ctx->getParameter('_locale') ?? '');
        } catch (Throwable) {
            return '';
        }
    }

    private function resolveDynamicScopeKey(?string $profileName = null): string
    {
        $profile = $profileName !== null ? $this->resolveProfileConfig($profileName) : null;

        return $this->getVolumeRegistry()?->getDynamicScopeKey($profile) ?? '';
    }

    private function resolveProfileConfig(string $profileName): ?ProfileConfig
    {
        if (array_key_exists($profileName, $this->profileConfigCache)) {
            return $this->profileConfigCache[$profileName];
        }

        $configProvider = $this->getConfigProvider();
        if ($configProvider === null || !$configProvider->hasProfile($profileName)) {
            return $this->profileConfigCache[$profileName] = null;
        }

        try {
            return $this->profileConfigCache[$profileName] = $configProvider->getProfile($profileName);
        } catch (Throwable) {
            return $this->profileConfigCache[$profileName] = null;
        }
    }

    public function getBcp47Locale(?string $locale = null): string
    {
        return MessageTranslator::toBcp47($locale);
    }

    public function isRtlLocale(?string $locale = null): bool
    {
        return MessageTranslator::isRtlLocale($locale);
    }

    /**
     * Normalizes EasyAdmin / Twig field values (iterables, JSON array strings like `'["a.jpg"]'`, `'[]'`, or scalars).
     *
     * @return list<mixed>
     */
    public function normalizeFieldItems(mixed $rawValue): array
    {
        return self::normalizeFieldItemsValue($rawValue);
    }

    /**
     * @return list<mixed>
     */
    public static function normalizeFieldItemsValue(mixed $rawValue): array
    {
        if ($rawValue === null || $rawValue === '' || $rawValue === []) {
            return [];
        }

        if (is_iterable($rawValue)) {
            $list = [];
            foreach ($rawValue as $item) {
                if ($item !== null && $item !== '') {
                    $list[] = $item;
                }
            }

            return $list;
        }

        if (is_string($rawValue)) {
            $trimmed = trim($rawValue);
            if ($trimmed === '' || $trimmed === '[]') {
                return [];
            }
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true, 8);
                if (is_array($decoded)) {
                    return array_values(array_filter($decoded, static fn (mixed $v): bool => $v !== null && $v !== ''));
                }
            }
        }

        return [$rawValue];
    }

    /**
     * Translates a bundle key with guaranteed English ("en") fallback.
     *
     * @param array<string, int|string> $params
     */
    public function translate(string $key, array $params = [], ?string $locale = null): string
    {
        $translator = $this->getMessageTranslator() ?? ($this->fallbackTranslator ??= new MessageTranslator());

        return $translator->trans($key, $params, $locale);
    }

    public function getThumbnailUrl(string $profile, ?string $volume, string $path): string
    {
        $ctxKey = $this->resolveRequestContextKey();
        $prefixKey = $ctxKey . "\0" . $profile . "\0" . ($volume ?? "\x01");
        if (isset($this->thumbUrlBaseCache[$prefixKey])) {
            return $this->thumbUrlBaseCache[$prefixKey] . rawurlencode($path);
        }

        $base = $this->resolveStaticQueryRouteBase('liveux_file_manager_thumb', $ctxKey);
        if ($base !== null) {
            $prefix = $base . '?profile=' . rawurlencode($profile)
                . ($volume !== null ? '&volume=' . rawurlencode($volume) : '')
                . '&path=';
            if (count($this->thumbUrlBaseCache) >= 64) {
                $this->thumbUrlBaseCache = array_slice($this->thumbUrlBaseCache, -32, null, true);
            }
            $this->thumbUrlBaseCache[$prefixKey] = $prefix;

            return $prefix . rawurlencode($path);
        }

        return $this->urlGenerator->generate('liveux_file_manager_thumb', [
            'profile' => $profile,
            'volume' => $volume,
            'path' => $path,
        ]);
    }

    public function getDownloadUrl(string $profile, ?string $volume, string $path, bool $inline = false): string
    {
        $ctxKey = $this->resolveRequestContextKey();
        $prefixKey = $ctxKey . "\0" . $profile . "\0" . ($volume ?? "\x01");
        if (isset($this->downloadUrlBaseCache[$prefixKey])) {
            return $this->downloadUrlBaseCache[$prefixKey] . rawurlencode($path) . '&inline=' . ($inline ? '1' : '0');
        }

        $base = $this->resolveStaticQueryRouteBase('liveux_file_manager_download', $ctxKey);
        if ($base !== null) {
            $prefix = $base . '?profile=' . rawurlencode($profile)
                . ($volume !== null ? '&volume=' . rawurlencode($volume) : '')
                . '&path=';
            if (count($this->downloadUrlBaseCache) >= 64) {
                $this->downloadUrlBaseCache = array_slice($this->downloadUrlBaseCache, -32, null, true);
            }
            $this->downloadUrlBaseCache[$prefixKey] = $prefix;

            return $prefix . rawurlencode($path) . '&inline=' . ($inline ? '1' : '0');
        }

        return $this->urlGenerator->generate('liveux_file_manager_download', [
            'profile' => $profile,
            'volume' => $volume,
            'path' => $path,
            'inline' => $inline ? 1 : 0,
        ]);
    }

    private function resolveStaticQueryRouteBase(string $routeName, ?string $ctxKey = null): ?string
    {
        $cacheKey = ($ctxKey ?? $this->resolveRequestContextKey()) . "\0" . $routeName;
        if (array_key_exists($cacheKey, $this->staticQueryRouteBaseCache)) {
            return $this->staticQueryRouteBaseCache[$cacheKey];
        }
        if (count($this->staticQueryRouteBaseCache) >= 32) {
            $this->staticQueryRouteBaseCache = array_slice($this->staticQueryRouteBaseCache, -16, null, true);
        }

        try {
            $base = $this->urlGenerator->generate($routeName);
            if ($base === '' || str_contains($base, '?')) {
                return $this->staticQueryRouteBaseCache[$cacheKey] = null;
            }
            $probe = $this->urlGenerator->generate($routeName, [
                'profile' => '__p__',
                'volume' => '__v__',
                'path' => '__k__',
            ]);

            return $this->staticQueryRouteBaseCache[$cacheKey] = $probe === ($base . '?profile=__p__&volume=__v__&path=__k__')
                ? $base
                : null;
        } catch (Throwable) {
            return $this->staticQueryRouteBaseCache[$cacheKey] = null;
        }
    }

    public function renderIcon(
        string $key,
        string $iconSet = 'classic',
        int $size = 14,
        string $class = '',
        string $group = 'ui',
        string $fallbackKey = '',
    ): string {
        $iconRegistry = $this->getIconSetRegistry();
        if ($iconRegistry === null) {
            return '';
        }

        return $iconRegistry->renderInlineIcon($key, $iconSet, $size, $group, $class, true, $fallbackKey);
    }

    /**
     * Safely extracts UTF-8 display name, safe link URL, and preview image URL for EasyAdmin / Twig displays.
     *
     * @return array{name: string, href: ?string, imgSrc: ?string}
     */
    public function describeFieldItem(
        mixed $rawItem,
        string $profile = 'default',
        ?string $volume = null,
        bool $preview = true,
        bool $preferThumbnail = false,
    ): array {
        if (!is_string($rawItem) && !is_int($rawItem) && !is_float($rawItem) && !$rawItem instanceof Stringable) {
            return ['name' => '', 'href' => null, 'imgSrc' => null];
        }

        $itemStr = trim((string) $rawItem);
        if ($itemStr === '' || UnicodeHelper::hasForbiddenControls($itemStr)) {
            return ['name' => $itemStr !== '' ? self::sanitizeDisplayName($itemStr) : '', 'href' => null, 'imgSrc' => null];
        }

        $cacheKey = $itemStr . "\0" . $profile . "\0" . ($volume ?? "\x01") . "\0" . ($preview ? '1' : '0') . ($preferThumbnail ? '1' : '0') . "\0" . $this->resolveRequestContextKey() . "\0" . $this->resolveDynamicScopeKey($profile);
        if (isset($this->describedItemCache[$cacheKey])) {
            return $this->describedItemCache[$cacheKey];
        }

        if (str_starts_with($itemStr, '/')) {
            $baseBeforeQuery = explode('?', explode('#', $itemStr, 2)[0], 2)[0];
            if (self::isSafeRootRelativeUrl($baseBeforeQuery) && !self::hasDangerousRootRelativeSegments($baseBeforeQuery)) {
                $described = $this->describeUrlFieldItem($itemStr, $preview, $profile, $volume, $preferThumbnail, true);
            } else {
                $decoded = UnicodeHelper::toNfc(str_replace('\\', '/', self::scrubUtf8(rawurldecode($baseBeforeQuery))));
                $leaf = PathNormalizer::basenameUtf8($decoded);
                $described = ['name' => self::sanitizeDisplayName($leaf !== '' ? $leaf : $itemStr), 'href' => null, 'imgSrc' => null];
            }
        } elseif (self::isSafeAbsoluteOrRootUrl($itemStr)) {
            $described = $this->describeUrlFieldItem($itemStr, $preview, $profile, $volume, $preferThumbnail, false);
        } elseif (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*:#', $itemStr) === 1) {
            $decoded = UnicodeHelper::toNfc(str_replace('\\', '/', self::scrubUtf8(rawurldecode(explode('?', explode('#', $itemStr, 2)[0], 2)[0]))));
            $leaf = PathNormalizer::basenameUtf8($decoded);
            $described = ['name' => self::sanitizeDisplayName($leaf !== '' ? $leaf : $itemStr), 'href' => null, 'imgSrc' => null];
        } else {
            $described = $this->describeRelativePathFieldItem($itemStr, $profile, $volume, $preview, $preferThumbnail);
        }

        if (count($this->describedItemCache) >= self::MAX_DESCRIBED_CACHE_ENTRIES) {
            $this->describedItemCache = array_slice($this->describedItemCache, -256, null, true);
        }

        return $this->describedItemCache[$cacheKey] = $described;
    }

    /**
     * @return array{name: string, href: ?string, imgSrc: ?string}
     */
    private function describeUrlFieldItem(
        string $itemStr,
        bool $preview,
        string $profileName = 'default',
        ?string $volumeName = null,
        bool $preferThumbnail = false,
        bool $validatedRootRelative = false,
    ): array {
        $noHash = explode('#', $itemStr, 2)[0];
        $parts = explode('?', $noHash, 2);
        $basePart = $parts[0];
        $queryPart = $parts[1] ?? '';

        $isRootRelative = $validatedRootRelative || (str_starts_with($basePart, '/') && self::isSafeRootRelativeUrl($basePart));
        $urlPathSource = $basePart;
        if (!$isRootRelative && preg_match('#^https?://#i', $basePart) === 1) {
            $parsedPath = parse_url($basePart, PHP_URL_PATH);
            $urlPathSource = is_string($parsedPath) ? $parsedPath : '';
        }
        $normalizedCheckPath = $urlPathSource !== '' ? '/' . ltrim($urlPathSource, '/') : '';
        if (
            (str_contains($itemStr, '%') && preg_match('/%25(?:0[0-9a-f]|1[0-9a-f]|7f|2f|5c|2e)/i', $itemStr) === 1)
            || (!$validatedRootRelative && $normalizedCheckPath !== '' && self::hasDangerousRootRelativeSegments($normalizedCheckPath))
        ) {
            $decodedBase = UnicodeHelper::toNfc(str_replace('\\', '/', self::scrubUtf8(rawurldecode($normalizedCheckPath))));
            $leaf = PathNormalizer::basenameUtf8($decodedBase);

            return ['name' => self::sanitizeDisplayName($leaf !== '' ? $leaf : $itemStr), 'href' => null, 'imgSrc' => null];
        }

        $queryPathValues = self::extractRawQueryPathValues($queryPart);
        $hasInvalidQueryPath = $queryPathValues === null || count($queryPathValues) > 1;
        $anyQueryPath = is_array($queryPathValues) ? ($queryPathValues[0] ?? '') : '';

        $isDownloadEndpoint = false;
        $isShareEndpoint = false;
        if ($anyQueryPath !== '' && !$hasInvalidQueryPath) {
            $trimmedEndpointPath = rtrim($normalizedCheckPath, '/');
            if ($trimmedEndpointPath !== '') {
                $downloadRoutePath = $this->resolveBundleEndpointPath('liveux_file_manager_download', '/_liveux-file-manager/download');
                $isDownloadEndpoint = ($trimmedEndpointPath === $downloadRoutePath || $trimmedEndpointPath === '/_liveux-file-manager/download')
                    && $this->matchesBundleEndpointOrigin('liveux_file_manager_download', $basePart, $isRootRelative);
                if (!$isDownloadEndpoint) {
                    $shareRoutePath = $this->resolveBundleEndpointPath('liveux_file_manager_share', '/_liveux-file-manager/share');
                    $isShareEndpoint = ($trimmedEndpointPath === $shareRoutePath || $trimmedEndpointPath === '/_liveux-file-manager/share')
                        && $this->matchesBundleEndpointOrigin('liveux_file_manager_share', $basePart, $isRootRelative);
                }
            }
        }
        $rawQueryPath = ($isDownloadEndpoint || $isShareEndpoint) ? $anyQueryPath : '';

        $isAsciiUrlPath = !str_contains($urlPathSource, '%')
            && !str_contains($urlPathSource, '\\')
            && UnicodeHelper::isPrintableAscii($urlPathSource);
        $decodedUrlPath = $isAsciiUrlPath
            ? $urlPathSource
            : UnicodeHelper::toNfc(str_replace('\\', '/', self::scrubUtf8(rawurldecode($urlPathSource))));
        $decodedPath = $rawQueryPath !== ''
            ? rawurldecode(str_replace('+', ' ', $rawQueryPath))
            : $decodedUrlPath;
        $cleanPath = $rawQueryPath !== ''
            ? UnicodeHelper::toNfc(str_replace('\\', '/', self::scrubUtf8($decodedPath)))
            : $decodedUrlPath;
        $rawUrlLeaf = PathNormalizer::basenameUtf8($decodedUrlPath);
        $fileName = $rawQueryPath !== '' ? PathNormalizer::basenameUtf8($cleanPath) : $rawUrlLeaf;
        if ($fileName === '') {
            $fileName = self::scrubUtf8($itemStr);
        }

        $sameLeaf = $rawUrlLeaf === $fileName;
        $rawUrlPlainExt = PathNormalizer::extensionUtf8($rawUrlLeaf);
        $rawLeafPlainExt = $sameLeaf ? $rawUrlPlainExt : PathNormalizer::extensionUtf8($fileName);

        $isCleanAsciiUrlLeaf = UnicodeHelper::isPrintableAscii($rawUrlLeaf) && !str_contains($rawUrlLeaf, ' ');
        $foldedUrlLeaf = $isCleanAsciiUrlLeaf
            ? rtrim($rawUrlLeaf, '.')
            : UnicodeHelper::trimEdgeInvisiblesAndDots(UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($rawUrlLeaf))));
        if ($sameLeaf) {
            $foldedFileLeaf = $foldedUrlLeaf;
            $isCleanAsciiFileLeaf = $isCleanAsciiUrlLeaf;
        } else {
            $isCleanAsciiFileLeaf = UnicodeHelper::isPrintableAscii($fileName) && !str_contains($fileName, ' ');
            $foldedFileLeaf = $isCleanAsciiFileLeaf
                ? rtrim($fileName, '.')
                : UnicodeHelper::trimEdgeInvisiblesAndDots(UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($fileName))));
        }

        $ext = $foldedFileLeaf === $rawUrlLeaf ? $rawUrlPlainExt : PathNormalizer::extensionUtf8($foldedFileLeaf);
        $urlExt = $sameLeaf ? $ext : ($foldedUrlLeaf === $rawUrlLeaf ? $rawUrlPlainExt : PathNormalizer::extensionUtf8($foldedUrlLeaf));
        $isDownload = $rawQueryPath !== '' && $isDownloadEndpoint;
        $isShare = $rawQueryPath !== '' && $isShareEndpoint;
        $hasUnsafeQueryPath = $hasInvalidQueryPath || self::hasAnyUnsafeQueryPath($queryPathValues ?? [], !$isDownload && !$isShare);
        $hasDoubleActiveExt = FileSecurityGuard::hasDoubleActiveExtension($foldedFileLeaf)
            || (!$sameLeaf && FileSecurityGuard::hasDoubleActiveExtension($foldedUrlLeaf));
        $hasLeadingDotBlocked = FileSecurityGuard::findLeadingDotBlockedExtension(strtolower($foldedFileLeaf)) !== null
            || (!$sameLeaf && FileSecurityGuard::findLeadingDotBlockedExtension(strtolower($foldedUrlLeaf)) !== null);
        $hasBlockedExt = self::isBlockedDocumentExtension($ext)
            || (!$sameLeaf && self::isBlockedDocumentExtension($urlExt))
            || $hasDoubleActiveExt
            || $hasLeadingDotBlocked;
        $hasActiveDoc = self::isActiveDocumentExtension($ext)
            || FileSecurityGuard::isSvgFilename($foldedFileLeaf)
            || (!$sameLeaf && (self::isActiveDocumentExtension($urlExt) || FileSecurityGuard::isSvgFilename($foldedUrlLeaf)));

        $urlLeafDirty = $rawUrlLeaf !== '' && ($isCleanAsciiUrlLeaf
            ? str_ends_with($rawUrlLeaf, '.')
            : (UnicodeHelper::hasEdgeInvisibleOrTrailingDot($rawUrlLeaf) || str_ends_with($rawUrlLeaf, ' ') || str_ends_with($rawUrlLeaf, '.') || ($rawUrlPlainExt !== '' && UnicodeHelper::visibleSkeleton($rawUrlPlainExt) !== $rawUrlPlainExt)));
        $fileLeafDirty = $sameLeaf
            ? $urlLeafDirty
            : ($fileName !== '' && ($isCleanAsciiFileLeaf
                ? str_ends_with($fileName, '.')
                : (UnicodeHelper::hasEdgeInvisibleOrTrailingDot($fileName) || str_ends_with($fileName, ' ') || str_ends_with($fileName, '.') || ($rawLeafPlainExt !== '' && UnicodeHelper::visibleSkeleton($rawLeafPlainExt) !== $rawLeafPlainExt))));
        $hasDirtyLeaf = $hasUnsafeQueryPath || $urlLeafDirty || $fileLeafDirty;
        $hasSpoofedActiveUrlExt = $urlExt !== '' && $urlExt !== $rawUrlPlainExt && self::isActiveDocumentExtension($urlExt);

        $canPreviewImg = $preview
            && !$hasDirtyLeaf
            && !$hasSpoofedActiveUrlExt
            && !$hasBlockedExt
            && in_array($ext, self::PREVIEW_IMAGE_EXTENSIONS, true)
            && !($ext === 'svg' && $isShare)
            && !($urlExt !== 'svg' && self::isActiveDocumentExtension($urlExt) && !$isDownload);

        $imgSrc = null;
        if ($canPreviewImg) {
            if ($isDownload && ($ext === 'svg' || ($preferThumbnail && $this->isThumbnailEnabledForProfile($profileName)))) {
                $thumbRoutePath = $this->resolveBundleEndpointPath('liveux_file_manager_thumb', '/_liveux-file-manager/thumb');
                $origin = '';
                if (!$isRootRelative && preg_match('~^(https?://[^/?#]+)~i', $basePart, $originMatch) === 1) {
                    $origin = $originMatch[1];
                }
                $imgSrc = $origin . $thumbRoutePath . '?' . $queryPart;
            } elseif ($preferThumbnail && !$isDownload && !$isShare && $ext !== 'svg') {
                $imgSrc = $this->tryResolveThumbnailUrlForPublicUrl($basePart, $profileName, $volumeName) ?? $itemStr;
            } else {
                $imgSrc = $itemStr;
            }
        }

        // Only safe non-blocked files (plus sanitized/attachment-forced SVG on bundle /download & /share) get a clickable href.
        $allowHref = !$hasDirtyLeaf && !$hasBlockedExt && (!$hasActiveDoc || $isDownload || $isShare);

        return [
            'name' => self::sanitizeDisplayName($fileName),
            'href' => $allowHref ? $itemStr : null,
            'imgSrc' => $imgSrc,
        ];
    }

    private function resolveBundleEndpointPath(string $routeName, string $fallbackPath): string
    {
        $cacheKey = $this->resolveRequestContextKey() . "\0" . $routeName;
        if (isset($this->endpointPathCache[$cacheKey])) {
            return $this->endpointPathCache[$cacheKey];
        }
        if (count($this->endpointPathCache) >= 32) {
            $this->endpointPathCache = array_slice($this->endpointPathCache, -16, null, true);
        }

        try {
            $generated = $this->urlGenerator->generate($routeName);
            $parsed = parse_url($generated, PHP_URL_PATH);
            if (is_string($parsed) && $parsed !== '') {
                return $this->endpointPathCache[$cacheKey] = '/' . trim($parsed, '/');
            }
        } catch (Throwable) {
        }

        return $this->endpointPathCache[$cacheKey] = $fallbackPath;
    }

    /**
     * Prevents third-party origins (e.g. `https://attacker.example/_liveux-file-manager/download?path=x.svg`)
     * from spoofing bundle attachment-forced endpoints and bypassing the active-SVG href guard.
     */
    private function matchesBundleEndpointOrigin(string $routeName, string $basePart, bool $isRootRelative): bool
    {
        if ($isRootRelative) {
            return true;
        }

        $candidateOrigin = self::extractNormalizedOrigin($basePart);
        if ($candidateOrigin === null) {
            return false;
        }

        $cacheKey = $this->resolveRequestContextKey() . "\0" . $routeName;
        if (!array_key_exists($cacheKey, $this->endpointOriginCache)) {
            if (count($this->endpointOriginCache) >= 32) {
                $this->endpointOriginCache = array_slice($this->endpointOriginCache, -16, null, true);
            }
            try {
                $absoluteUrl = $this->urlGenerator->generate($routeName, [], UrlGeneratorInterface::ABSOLUTE_URL);
                $this->endpointOriginCache[$cacheKey] = self::extractNormalizedOrigin($absoluteUrl);
            } catch (Throwable) {
                $this->endpointOriginCache[$cacheKey] = null;
            }
        }

        $expectedOrigin = $this->endpointOriginCache[$cacheKey];

        return $expectedOrigin !== null && $expectedOrigin === $candidateOrigin;
    }

    private static function extractNormalizedOrigin(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = isset($parts['scheme']) && is_string($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host = isset($parts['host']) && is_string($parts['host']) ? strtolower($parts['host']) : '';
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }

        $port = isset($parts['port']) && is_int($parts['port']) ? $parts['port'] : null;
        $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);

        return $scheme . '://' . $host . ($port !== null && !$isDefaultPort ? ':' . $port : '');
    }

    private static function isBlockedDocumentExtension(string $ext): bool
    {
        return FileSecurityGuard::isBlockedExtension($ext);
    }

    private static function isSafeRootRelativeUrl(string $pathOnly): bool
    {
        if (!str_starts_with($pathOnly, '/') || str_contains($pathOnly, '\\')) {
            return false;
        }
        if (!str_contains($pathOnly, '%') && UnicodeHelper::isPrintableAscii($pathOnly)) {
            $second = $pathOnly[1] ?? '';

            return $second !== '/' && $second !== ' ';
        }
        if (preg_match('/^\/(?![\/\\\\\s]|%2[fF]|%5[cC]|%25(?:2[fF]|5[cC]))/', $pathOnly) !== 1) {
            return false;
        }

        $decoded = rawurldecode($pathOnly);

        return !str_starts_with($decoded, '//')
            && !str_starts_with($decoded, '/\\')
            && !str_contains($decoded, '\\');
    }

    /**
     * @return ?list<string>
     */
    private static function extractRawQueryPathValues(string $queryPart): ?array
    {
        return PathNormalizer::extractQueryPathValues($queryPart);
    }

    /**
     * @param list<string> $queryPathValues
     */
    private static function hasAnyUnsafeQueryPath(array $queryPathValues, bool $blockActiveLeafExt): bool
    {
        foreach ($queryPathValues as $rawQPath) {
            if ($rawQPath === '') {
                continue;
            }
            $decodedQPath = UnicodeHelper::toNfc(str_replace('\\', '/', self::scrubUtf8(rawurldecode(str_replace('+', ' ', $rawQPath)))));
            if (
                self::hasDangerousRootRelativeSegments('/' . ltrim($rawQPath, '/'))
                || ($decodedQPath !== '' && self::hasDangerousRootRelativeSegments('/' . ltrim($decodedQPath, '/')))
            ) {
                return true;
            }
            if ($decodedQPath !== '') {
                $qLeaf = PathNormalizer::basenameUtf8($decodedQPath);
                $qFolded = UnicodeHelper::trimEdgeInvisiblesAndDots(UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($qLeaf))));
                if (
                    FileSecurityGuard::hasDoubleActiveExtension($qFolded)
                    || FileSecurityGuard::findLeadingDotBlockedExtension(strtolower($qFolded)) !== null
                ) {
                    return true;
                }
                if ($blockActiveLeafExt) {
                    $qExt = PathNormalizer::extensionUtf8($qFolded);
                    if (($qExt !== '' && self::isActiveDocumentExtension($qExt)) || FileSecurityGuard::isSvgFilename($qFolded)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private static function hasDangerousRootRelativeSegments(string $basePart): bool
    {
        if (!str_contains($basePart, '%') && !str_contains($basePart, '\\') && UnicodeHelper::isPrintableAscii($basePart)) {
            if (str_starts_with($basePart, '//') || str_contains($basePart, '?')) {
                return true;
            }
            foreach (explode('/', ltrim($basePart, '/')) as $seg) {
                $trimmed = ltrim($seg, ' ');
                if ($trimmed !== '' && $trimmed[0] === '.') {
                    return true;
                }
                if ($trimmed !== '' && FileSecurityGuard::isBlockedFilenameSegment(strtolower(rtrim($trimmed, '. ')))) {
                    return true;
                }
            }

            return false;
        }

        $decodedOnce = UnicodeHelper::toNfc(str_replace('\\', '/', self::scrubUtf8(rawurldecode($basePart))));
        $candidates = [$decodedOnce];
        if (str_contains($decodedOnce, '%')) {
            $decodedTwice = UnicodeHelper::toNfc(str_replace('\\', '/', self::scrubUtf8(rawurldecode($decodedOnce))));
            if ($decodedTwice !== $decodedOnce) {
                $candidates[] = $decodedTwice;
            }
        }
        foreach ($candidates as $candidate) {
            if (str_contains($candidate, '?')) {
                return true;
            }
            $isAscii = UnicodeHelper::isPrintableAscii($candidate);
            if ($isAscii) {
                if (str_starts_with($candidate, '//')) {
                    return true;
                }
                foreach (explode('/', ltrim($candidate, '/')) as $seg) {
                    $trimmed = ltrim($seg, ' ');
                    if ($trimmed !== '' && $trimmed[0] === '.') {
                        return true;
                    }
                    if ($trimmed !== '' && FileSecurityGuard::isBlockedFilenameSegment(strtolower(rtrim($trimmed, '. ')))) {
                        return true;
                    }
                }
                continue;
            }
            if (
                UnicodeHelper::hasForbiddenControls($candidate)
                || preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1
                || str_starts_with($candidate, '//')
                || preg_match('/[\x{FF0F}\x{2215}\x{2044}\x{FF3C}]/u', $candidate) === 1
            ) {
                return true;
            }
            foreach (explode('/', ltrim($candidate, '/')) as $seg) {
                if ($seg === '') {
                    continue;
                }
                $folded = mb_strtolower(UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($seg))), 'UTF-8');
                if ($folded === '.' || $folded === '..' || $folded === '.trash' || str_starts_with($folded, '.')) {
                    return true;
                }
                if (FileSecurityGuard::isBlockedFilenameSegment(rtrim($folded, '. '))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Strips C0/C1 controls, line/paragraph separators, and BiDi override/isolate controls
     * from display names so legacy/tampered URLs cannot visually spoof extensions in badges.
     */
    private static function sanitizeDisplayName(string $raw): string
    {
        if (UnicodeHelper::isPrintableAscii($raw) || UnicodeHelper::isSafePrecomposedUtf8($raw)) {
            return trim($raw);
        }

        $scrubbed = self::scrubUtf8($raw);
        $clean = preg_replace('/[\x00-\x1F\x7F\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{061C}\x{200E}\x{200F}\x{E0000}-\x{E007F}]+/u', '', $scrubbed);

        return is_string($clean) ? trim($clean) : trim($scrubbed);
    }

    private static function isActiveDocumentExtension(string $ext): bool
    {
        return $ext === 'svg' || FileSecurityGuard::isBlockedExtension($ext);
    }

    private function hasSpoofedRelativeLeaf(string $fileName): bool
    {
        if (
            UnicodeHelper::isPrintableAsciiNoSpace($fileName)
            || (UnicodeHelper::isSafePrecomposedUtf8($fileName) && !str_contains($fileName, ' '))
        ) {
            return $fileName !== '' && str_ends_with($fileName, '.');
        }

        if (UnicodeHelper::hasEdgeInvisibleOrTrailingDot($fileName) || str_ends_with($fileName, ' ') || str_ends_with($fileName, '.')) {
            return true;
        }

        $rawPlainExt = PathNormalizer::extensionUtf8($fileName);
        if ($rawPlainExt !== '' && UnicodeHelper::visibleSkeleton($rawPlainExt) !== $rawPlainExt) {
            return true;
        }

        $foldedLeaf = UnicodeHelper::trimEdgeInvisiblesAndDots(
            UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($fileName))),
        );
        $foldedExt = PathNormalizer::extensionUtf8($foldedLeaf);

        return $foldedExt !== '' && $foldedExt !== $rawPlainExt && self::isActiveDocumentExtension($foldedExt);
    }

    /**
     * @return array{name: string, href: ?string, imgSrc: ?string}
     */
    private function describeRelativePathFieldItem(
        string $itemStr,
        string $profileName,
        ?string $volumeName,
        bool $preview,
        bool $preferThumbnail = false,
    ): array {
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $itemStr) === 1) {
            $fallback = PathNormalizer::basenameUtf8(str_replace('\\', '/', self::scrubUtf8($itemStr)));

            return ['name' => self::sanitizeDisplayName($fallback !== '' ? $fallback : self::scrubUtf8($itemStr)), 'href' => null, 'imgSrc' => null];
        }

        try {
            $cleanRel = $this->pathNormalizer->normalize($itemStr);
        } catch (Throwable) {
            $fallback = PathNormalizer::basenameUtf8(str_replace('\\', '/', self::scrubUtf8($itemStr)));

            return ['name' => self::sanitizeDisplayName($fallback !== '' ? $fallback : self::scrubUtf8($itemStr)), 'href' => null, 'imgSrc' => null];
        }

        if ($cleanRel === '') {
            return ['name' => self::sanitizeDisplayName(self::scrubUtf8($itemStr)), 'href' => null, 'imgSrc' => null];
        }

        $fileName = PathNormalizer::basenameUtf8($cleanRel);
        $safeDisplayName = self::sanitizeDisplayName($fileName);
        try {
            $isAsciiRel = UnicodeHelper::isPrintableAscii($cleanRel);
            foreach (explode('/', $cleanRel) as $seg) {
                if (($isAsciiRel || UnicodeHelper::isSafePrecomposedUtf8($seg)) && !str_contains($seg, ' ')) {
                    if ($seg !== '' && $seg[0] === '.') {
                        return ['name' => $safeDisplayName, 'href' => null, 'imgSrc' => null];
                    }
                    continue;
                }
                $foldedLower = mb_strtolower(UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($seg))), 'UTF-8');
                if ($foldedLower === '.trash' || str_starts_with($foldedLower, '.')) {
                    return ['name' => $safeDisplayName, 'href' => null, 'imgSrc' => null];
                }
            }
            $profileConfig = $this->resolveProfileConfig($profileName);
            if ($profileConfig !== null) {
                $this->securityGuard->assertAccessiblePath($cleanRel, $profileConfig);
            }
            $this->securityGuard->assertSafeFilename($fileName);
            if ($this->hasSpoofedRelativeLeaf($fileName)) {
                return ['name' => $safeDisplayName, 'href' => null, 'imgSrc' => null];
            }
        } catch (Throwable) {
            return ['name' => $safeDisplayName, 'href' => null, 'imgSrc' => null];
        }

        $ext = PathNormalizer::extensionUtf8($fileName);
        $isImg = in_array($ext, self::PREVIEW_IMAGE_EXTENSIONS, true);
        $isActiveDoc = self::isActiveDocumentExtension($ext);

        $publicUrl = $this->resolvePublicUrlForRelativePath($cleanRel, $profileName, $volumeName);
        $href = $isActiveDoc ? null : $publicUrl;
        $imgSrc = null;

        if ($href === null) {
            try {
                $href = $this->getDownloadUrl($profileName, $volumeName, $cleanRel, $isImg && !$isActiveDoc);
            } catch (Throwable) {
                $href = $isActiveDoc ? null : $publicUrl;
            }
        }

        if ($preview && $isImg) {
            $useThumb = $isActiveDoc
                || $publicUrl === null
                || ($preferThumbnail && $this->isThumbnailEnabledForProfile($profileName));
            if (!$useThumb) {
                $imgSrc = $publicUrl;
            } else {
                try {
                    $imgSrc = $this->getThumbnailUrl($profileName, $volumeName, $cleanRel);
                } catch (Throwable) {
                    $imgSrc = $isActiveDoc ? null : $publicUrl;
                }
            }
        }

        return [
            'name' => $safeDisplayName,
            'href' => $href,
            'imgSrc' => $imgSrc,
        ];
    }

    private function tryResolveThumbnailUrlForPublicUrl(string $basePart, string $profileName, ?string $volumeName): ?string
    {
        if (!$this->isThumbnailEnabledForProfile($profileName)) {
            return null;
        }

        $matchedPrefix = null;
        $matchedVolume = $volumeName;
        if ($volumeName !== null && $volumeName !== '') {
            $prefix = $this->resolvePublicUrlPrefix($profileName, $volumeName);
            if ($prefix !== null && str_starts_with($basePart, $prefix . '/')) {
                $matchedPrefix = $prefix;
            }
        } else {
            foreach ($this->resolveAllPublicUrlPrefixes($profileName) as $candidate) {
                if (str_starts_with($basePart, $candidate['prefix'] . '/')) {
                    $matchedPrefix = $candidate['prefix'];
                    $matchedVolume = $candidate['volume'];
                    break;
                }
            }
        }

        if ($matchedPrefix === null) {
            return null;
        }

        $rawRel = rawurldecode(substr($basePart, strlen($matchedPrefix) + 1));
        if ($rawRel === '') {
            return null;
        }

        try {
            $cleanRel = $this->pathNormalizer->normalize($rawRel);
            if ($cleanRel === '') {
                return null;
            }
            $profileConfig = $this->resolveProfileConfig($profileName);
            if ($profileConfig !== null) {
                $this->securityGuard->assertAccessiblePath($cleanRel, $profileConfig);
            }
            $this->securityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($cleanRel));

            return $this->getThumbnailUrl($profileName, $matchedVolume, $cleanRel);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Returns all public volume URL prefixes attached to `$profileName`, sorted longest-prefix-first
     * so multi-volume EasyAdmin index tables resolve `/thumb` for non-default public volumes too.
     *
     * @return list<array{prefix: string, volume: string}>
     */
    private function resolveAllPublicUrlPrefixes(string $profileName): array
    {
        $cacheKey = $profileName . "\0" . $this->resolveDynamicScopeKey($profileName);
        if (isset($this->allPublicUrlPrefixesCache[$cacheKey])) {
            return $this->allPublicUrlPrefixesCache[$cacheKey];
        }
        if (count($this->allPublicUrlPrefixesCache) >= 64) {
            $this->allPublicUrlPrefixesCache = array_slice($this->allPublicUrlPrefixesCache, -32, null, true);
        }
        $profile = $this->resolveProfileConfig($profileName);
        $volumeRegistry = $this->getVolumeRegistry();
        if ($profile === null || $volumeRegistry === null) {
            return $this->allPublicUrlPrefixesCache[$cacheKey] = [];
        }

        try {
            $entries = [];
            foreach ($volumeRegistry->getVolumesForProfile($profile) as $volume) {
                if ($volume->private || $volume->urlPrefix === null || trim($volume->urlPrefix) === '') {
                    continue;
                }
                $prefix = rtrim(trim($volume->urlPrefix), '/');
                if ($prefix !== '' && self::isSafeAbsoluteOrRootUrl($prefix)) {
                    $entries[] = ['prefix' => $prefix, 'volume' => $volume->name];
                }
            }
            usort($entries, static fn (array $a, array $b): int => strlen($b['prefix']) <=> strlen($a['prefix']));

            return $this->allPublicUrlPrefixesCache[$cacheKey] = $entries;
        } catch (Throwable) {
            return $this->allPublicUrlPrefixesCache[$cacheKey] = [];
        }
    }

    private function isThumbnailEnabledForProfile(string $profileName): bool
    {
        if (isset($this->thumbnailEnabledCache[$profileName])) {
            return $this->thumbnailEnabledCache[$profileName];
        }
        $profile = $this->resolveProfileConfig($profileName);
        if ($profile === null) {
            return $this->thumbnailEnabledCache[$profileName] = false;
        }

        return $this->thumbnailEnabledCache[$profileName] = $profile->isThumbnailEnabled();
    }

    private function resolvePublicUrlForRelativePath(string $cleanRel, string $profileName, ?string $volumeName): ?string
    {
        $prefix = $this->resolvePublicUrlPrefix($profileName, $volumeName);
        if ($prefix === null) {
            return null;
        }

        $encoded = implode('/', array_map('rawurlencode', explode('/', $cleanRel)));

        return $prefix . '/' . $encoded;
    }

    private function resolvePublicUrlPrefix(string $profileName, ?string $volumeName): ?string
    {
        $cacheKey = $profileName . "\0" . ($volumeName ?? "\x01") . "\0" . $this->resolveDynamicScopeKey($profileName);
        if (array_key_exists($cacheKey, $this->publicUrlPrefixCache)) {
            return $this->publicUrlPrefixCache[$cacheKey];
        }
        if (count($this->publicUrlPrefixCache) >= 64) {
            $this->publicUrlPrefixCache = array_slice($this->publicUrlPrefixCache, -32, null, true);
        }

        $profile = $this->resolveProfileConfig($profileName);
        $volumeRegistry = $this->getVolumeRegistry();
        if ($profile === null || $volumeRegistry === null) {
            return $this->publicUrlPrefixCache[$cacheKey] = null;
        }

        try {
            $volume = $volumeRegistry->getVolumeForProfile($profile, $volumeName);
            if ($volume->private || $volume->urlPrefix === null || trim($volume->urlPrefix) === '') {
                return $this->publicUrlPrefixCache[$cacheKey] = null;
            }

            $prefix = rtrim(trim($volume->urlPrefix), '/');
            if (!self::isSafeAbsoluteOrRootUrl($prefix)) {
                return $this->publicUrlPrefixCache[$cacheKey] = null;
            }

            return $this->publicUrlPrefixCache[$cacheKey] = $prefix;
        } catch (Throwable) {
            return $this->publicUrlPrefixCache[$cacheKey] = null;
        }
    }

    /**
     * @internal
     */
    public static function isSafeAbsoluteOrRootUrl(string $url): bool
    {
        if (str_starts_with($url, '/')) {
            return self::isSafeRootRelativeUrl($url) && !self::hasDangerousRootRelativeSegments(explode('?', explode('#', $url, 2)[0], 2)[0]);
        }

        if (preg_match('#^https?://#i', $url) !== 1) {
            return false;
        }

        $beforeQuery = explode('?', explode('#', $url, 2)[0], 2)[0];
        if (str_contains($beforeQuery, '\\')) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return RemoteUrlImporter::isSafeRemoteHostLiteral((string) ($parts['host'] ?? ''));
    }

    private static function scrubUtf8(string $value): string
    {
        return mb_scrub($value, 'UTF-8');
    }
}
