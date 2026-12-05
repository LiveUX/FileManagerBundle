<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Twig\Extension;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LogicException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Lightweight Twig extension that delegates to lazy {@see FileManagerTwigRuntime} in production DI
 * (zero eager bundle service construction on non-FileManager pages), while remaining 100% backwards-compatible
 * when instantiated directly with a {@see UrlGeneratorInterface} in unit tests or custom Twig setups.
 */
final class FileManagerTwigExtension extends AbstractExtension
{
    private readonly ?FileManagerTwigRuntime $runtime;

    public function __construct(
        ?UrlGeneratorInterface $urlGenerator = null,
        ?IconSetRegistry $iconSetRegistry = null,
        ?MessageTranslator $messageTranslator = null,
        ?ConfigProviderInterface $configProvider = null,
        ?VolumeRegistry $volumeRegistry = null,
        ?PathNormalizer $pathNormalizer = null,
    ) {
        $this->runtime = $urlGenerator !== null
            ? new FileManagerTwigRuntime(
                $urlGenerator,
                $iconSetRegistry,
                $messageTranslator,
                $configProvider,
                $volumeRegistry,
                $pathNormalizer ?? new PathNormalizer(),
            )
            : null;
    }

    public function getFilters(): array
    {
        if ($this->runtime !== null) {
            return [
                new TwigFilter('liveux_fm_trans', [$this, 'translate']),
                new TwigFilter('liveux_fm_json_attr', [self::class, 'encodeJsonAttribute'], ['is_safe' => ['html']]),
            ];
        }

        return [
            new TwigFilter('liveux_fm_trans', [FileManagerTwigRuntime::class, 'translate']),
            new TwigFilter('liveux_fm_json_attr', [self::class, 'encodeJsonAttribute'], ['is_safe' => ['html']]),
        ];
    }

    /**
     * Encodes structured data for a single-quoted HTML attribute (`data-x='...'`), escaping `'`, `<`, `>`, `&`
     * as JSON `\u00xx` sequences while leaving `"` literal (saving ~5 bytes per JSON key/value over `&quot;`).
     *
     * @internal ONLY safe inside single-quoted HTML attributes (`data-x='{{ val|liveux_fm_json_attr }}'`).
     *           Never use inside double-quoted HTML attributes (`"..."`).
     */
    public static function encodeJsonAttribute(mixed $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_HEX_APOS | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return is_string($encoded) ? $encoded : 'null';
    }

    public function getFunctions(): array
    {
        if ($this->runtime !== null) {
            return [
                new TwigFunction('liveux_fm_thumb_url', [$this, 'getThumbnailUrl']),
                new TwigFunction('liveux_fm_download_url', [$this, 'getDownloadUrl']),
                new TwigFunction('liveux_fm_icon', [$this, 'renderIcon'], ['is_safe' => ['html']]),
                new TwigFunction('liveux_fm_trans', [$this, 'translate']),
                new TwigFunction('liveux_fm_describe_field_item', [$this, 'describeFieldItem']),
                new TwigFunction('liveux_fm_normalize_field_items', [$this, 'normalizeFieldItems']),
                new TwigFunction('liveux_fm_bcp47_locale', [$this, 'getBcp47Locale']),
                new TwigFunction('liveux_fm_is_rtl', [$this, 'isRtlLocale']),
            ];
        }

        return [
            new TwigFunction('liveux_fm_thumb_url', [FileManagerTwigRuntime::class, 'getThumbnailUrl']),
            new TwigFunction('liveux_fm_download_url', [FileManagerTwigRuntime::class, 'getDownloadUrl']),
            new TwigFunction('liveux_fm_icon', [FileManagerTwigRuntime::class, 'renderIcon'], ['is_safe' => ['html']]),
            new TwigFunction('liveux_fm_trans', [FileManagerTwigRuntime::class, 'translate']),
            new TwigFunction('liveux_fm_describe_field_item', [FileManagerTwigRuntime::class, 'describeFieldItem']),
            new TwigFunction('liveux_fm_normalize_field_items', [$this, 'normalizeFieldItems']),
            new TwigFunction('liveux_fm_bcp47_locale', [$this, 'getBcp47Locale']),
            new TwigFunction('liveux_fm_is_rtl', [$this, 'isRtlLocale']),
        ];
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
     * @return list<mixed>
     */
    public function normalizeFieldItems(mixed $rawValue): array
    {
        return $this->runtime !== null
            ? $this->runtime->normalizeFieldItems($rawValue)
            : FileManagerTwigRuntime::normalizeFieldItemsValue($rawValue);
    }

    /**
     * @param array<string, int|string> $params
     */
    public function translate(string $key, array $params = [], ?string $locale = null): string
    {
        return $this->requireRuntime()->translate($key, $params, $locale);
    }

    public function getThumbnailUrl(string $profile, ?string $volume, string $path): string
    {
        return $this->requireRuntime()->getThumbnailUrl($profile, $volume, $path);
    }

    public function getDownloadUrl(string $profile, ?string $volume, string $path, bool $inline = false): string
    {
        return $this->requireRuntime()->getDownloadUrl($profile, $volume, $path, $inline);
    }

    public function renderIcon(
        string $key,
        string $iconSet = 'classic',
        int $size = 14,
        string $class = '',
        string $group = 'ui',
        string $fallbackKey = '',
    ): string {
        return $this->requireRuntime()->renderIcon($key, $iconSet, $size, $class, $group, $fallbackKey);
    }

    /**
     * @return array{name: string, href: ?string, imgSrc: ?string}
     */
    public function describeFieldItem(
        mixed $rawItem,
        string $profile = 'default',
        ?string $volume = null,
        bool $preview = true,
        bool $preferThumbnail = false,
    ): array {
        return $this->requireRuntime()->describeFieldItem($rawItem, $profile, $volume, $preview, $preferThumbnail);
    }

    private function requireRuntime(): FileManagerTwigRuntime
    {
        if ($this->runtime === null) {
            throw new LogicException('FileManagerTwigExtension was constructed in lazy Twig runtime mode; invoke FileManagerTwigRuntime directly or pass a UrlGeneratorInterface.');
        }

        return $this->runtime;
    }

    /**
     * @internal kept for backwards-compatibility with reflection/unit checks targeting the extension class
     */
    // @phpstan-ignore method.unused
    private static function isSafeAbsoluteOrRootUrl(string $url): bool
    {
        return FileManagerTwigRuntime::isSafeAbsoluteOrRootUrl($url);
    }
}
