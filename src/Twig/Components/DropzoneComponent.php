<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Twig\Components;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Theme\FileManagerThemes;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Throwable;

/**
 * Lightweight, modal-less drag-and-drop file upload & personal library selector component.
 *
 * Embed directly inside forms or LiveComponents:
 *   <twig:LiveUX:FileManager:Dropzone profile="uye_baski" :showLibrary="true" :multiple="false" name="baski_dosya" />
 */
#[AsTwigComponent('LiveUX:FileManager:Dropzone', template: '@LiveUXFileManager/components/Dropzone.html.twig')]
final class DropzoneComponent
{
    private const array RTL_LOCALES = ['ar', 'he', 'fa', 'ur'];

    private const array ALLOWED_RETURN_TYPES = ['path', 'url', 'json'];

    private const array ALLOWED_VARIANTS = ['default', 'compact', 'minimal', 'card', 'avatar'];

    private const array I18N_FALLBACKS = [
        'dropzone_widget.tab_upload' => 'Upload',
        'dropzone_widget.tab_library' => 'My Files',
        'dropzone_widget.drop_title' => 'Drop file here or click to upload',
        'dropzone_widget.drop_title_multi' => 'Drop files here or click to upload',
        'dropzone_widget.drop_hint' => 'Max %max%',
        'dropzone_widget.uploading' => 'Uploading...',
        'dropzone_widget.cancel_upload' => 'Cancel',
        'dropzone_widget.remove' => 'Remove',
        'dropzone_widget.clear' => 'Clear',
        'dropzone_widget.select' => 'Select',
        'dropzone_widget.selected' => 'Selected',
        'dropzone_widget.refresh' => 'Refresh',
        'dropzone_widget.library_empty' => 'No uploaded files yet.',
        'dropzone_widget.library_loading' => 'Loading files...',
        'dropzone_widget.library_error' => 'Could not load files.',
        'dropzone_widget.max_files_reached' => 'Maximum %max% files allowed.',
        'dropzone_widget.readonly_notice' => 'Read-only field.',
        'dropzone_widget.access_denied' => 'Sign in to upload or select files.',
        'errors.upload_failed' => 'Upload failed.',
        'errors.upload_network' => 'Network error during upload.',
        'errors.cloud_cors_failed' => 'Direct cloud upload failed.',
        'errors.file_too_large' => 'File exceeds the maximum allowed size (%max%).',
        'errors.file_type_denied' => 'This file type is not allowed.',
        'errors.access_denied' => 'Access denied.',
        'units.b' => 'B',
        'units.kb' => 'KB',
        'units.mb' => 'MB',
        'units.gb' => 'GB',
    ];

    public string $profile = 'default';

    public ?string $volume = null;

    public string $path = '';

    public string $name = '';

    public ?string $id = null;

    /** @var string|list<string>|null */
    public string|array|null $value = null;

    public bool $multiple = false;

    public int $maxFiles = 0;

    public bool $showLibrary = false;

    public string $returnType = 'path';

    public string $variant = 'default';

    public ?string $locale = null;

    public ?string $theme = null;

    public ?string $colorScheme = null;

    public ?string $label = null;

    public ?string $libraryLabel = null;

    public bool $disabled = false;

    public bool $readonly = false;

    public string $class = '';

    private static int $instanceCounter = 0;

    private ?int $instanceId = null;

    private ?ProfileConfig $cachedProfile = null;

    private ?string $cachedProfileName = null;

    private ?VolumeConfig $cachedVolume = null;

    private bool $volumeResolved = false;

    private bool $accessDenied = false;

    private readonly FileManagerAuthorizer $authorizer;

    public function __construct(
        private readonly ConfigProviderInterface $configProvider,
        private readonly VolumeRegistry $volumeRegistry,
        private readonly PathNormalizer $pathNormalizer,
        private readonly CsrfRequestValidator $csrfValidator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly MessageTranslator $messageTranslator = new MessageTranslator(),
        ?FileManagerAuthorizer $authorizer = null,
        ?AuthorizationCheckerInterface $authChecker = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function getInstanceId(): int
    {
        return $this->instanceId ??= ++self::$instanceCounter;
    }

    public function getInputId(): string
    {
        if (is_string($this->id) && trim($this->id) !== '') {
            return trim($this->id);
        }

        return 'liveux-fm-dz-' . $this->getInstanceId();
    }

    public function getProfileConfig(): ProfileConfig
    {
        if ($this->cachedProfile !== null && $this->cachedProfileName === $this->profile) {
            return $this->cachedProfile;
        }

        $this->cachedProfile = $this->configProvider->getProfile($this->profile);
        $this->cachedProfileName = $this->profile;
        $this->cachedVolume = null;
        $this->volumeResolved = false;
        $this->accessDenied = false;

        return $this->cachedProfile;
    }

    public function getResolvedVolume(): ?VolumeConfig
    {
        if ($this->volumeResolved) {
            return $this->cachedVolume;
        }

        $this->volumeResolved = true;
        $profile = $this->getProfileConfig();
        $requested = is_string($this->volume) && trim($this->volume) !== '' ? trim($this->volume) : null;

        try {
            $this->cachedVolume = $this->volumeRegistry->getVolumeForProfile($profile, $requested);
        } catch (AccessDeniedException) {
            $this->accessDenied = true;
            $this->cachedVolume = null;
        } catch (FileManagerException) {
            $this->cachedVolume = null;
        }

        return $this->cachedVolume;
    }

    public function getResolvedVolumeName(): string
    {
        $resolved = $this->getResolvedVolume();
        if ($resolved !== null) {
            return $resolved->name;
        }

        if (is_string($this->volume) && trim($this->volume) !== '') {
            return trim($this->volume);
        }

        $profile = $this->getProfileConfig();

        return $profile->volumes[0] ?? '';
    }

    public function getCleanPath(): string
    {
        if (trim($this->path) === '') {
            return '';
        }

        try {
            return $this->pathNormalizer->normalize($this->path);
        } catch (FileManagerException) {
            return '';
        }
    }

    public function isAccessDenied(): bool
    {
        $this->getResolvedVolume();

        return $this->accessDenied;
    }

    public function canView(): bool
    {
        if ($this->isAccessDenied()) {
            return false;
        }

        $profile = $this->getProfileConfig();

        return $this->authorizer->isGranted(
            $profile,
            FileManagerPermissions::VIEW,
            $this->getCleanPath(),
            $this->getResolvedVolumeName() !== '' ? $this->getResolvedVolumeName() : null,
        );
    }

    public function canUpload(): bool
    {
        if (!$this->canView() || $this->disabled || $this->readonly) {
            return false;
        }

        $profile = $this->getProfileConfig();
        if ($profile->getPermissionRule('upload') === false) {
            return false;
        }

        return $this->authorizer->isGranted(
            $profile,
            FileManagerPermissions::UPLOAD,
            $this->getCleanPath(),
            $this->getResolvedVolumeName() !== '' ? $this->getResolvedVolumeName() : null,
        );
    }

    public function getResolvedReturnType(): string
    {
        $normalized = strtolower(trim($this->returnType));

        return in_array($normalized, self::ALLOWED_RETURN_TYPES, true) ? $normalized : 'path';
    }

    public function getResolvedVariant(): string
    {
        $normalized = strtolower(trim($this->variant));

        return in_array($normalized, self::ALLOWED_VARIANTS, true) ? $normalized : 'default';
    }

    public function getResolvedLocale(): string
    {
        if (is_string($this->locale) && trim($this->locale) !== '') {
            return $this->messageTranslator->resolveEffectiveCatalogLocale(trim($this->locale));
        }

        return $this->messageTranslator->resolveEffectiveCatalogLocale($this->getProfileConfig()->locale);
    }

    public function getBcp47Locale(): string
    {
        return str_replace('_', '-', $this->getResolvedLocale());
    }

    public function isRtl(): bool
    {
        $lang = strtolower(explode('_', str_replace('-', '_', $this->getResolvedLocale()), 2)[0]);

        return in_array($lang, self::RTL_LOCALES, true);
    }

    public function getResolvedTheme(): string
    {
        $raw = is_string($this->theme) && trim($this->theme) !== ''
            ? trim($this->theme)
            : $this->getProfileConfig()->theme;

        return FileManagerThemes::sanitizeDynamic($raw) ?? 'shadcn';
    }

    public function getResolvedColorScheme(): string
    {
        $raw = is_string($this->colorScheme) && trim($this->colorScheme) !== ''
            ? strtolower(trim($this->colorScheme))
            : (is_string($this->getProfileConfig()->ui['color_scheme'] ?? null)
                ? strtolower(trim($this->getProfileConfig()->ui['color_scheme']))
                : 'auto');

        return in_array($raw, ['auto', 'light', 'dark'], true) ? $raw : 'auto';
    }

    public function getCsrfToken(): string
    {
        if (($this->getProfileConfig()->security['csrf_protection'] ?? true) !== true) {
            return '';
        }

        return $this->csrfValidator->getTokenValue();
    }

    public function getAcceptAttribute(): string
    {
        $allow = $this->getProfileConfig()->uploadAllow;
        if ($allow === []) {
            return '';
        }

        $tokens = [];
        foreach ($allow as $entry) {
            $trimmed = strtolower(trim($entry));
            if ($trimmed === '' || $trimmed === '*' || $trimmed === '*/*') {
                return '';
            }
            if (str_contains($trimmed, '/')) {
                $tokens[] = $trimmed;
            } elseif (preg_match('/^\.?[a-z0-9]{1,12}$/', $trimmed) === 1) {
                $tokens[] = str_starts_with($trimmed, '.') ? $trimmed : '.' . $trimmed;
            }
        }

        return implode(',', array_values(array_unique($tokens)));
    }

    public function getMaxUploadBytes(): int
    {
        $volume = $this->getResolvedVolume();
        if ($volume !== null && $volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '') {
            $volBytes = ByteSizeParser::parse($volume->uploadMaxSize);
            if ($volBytes > 0) {
                return $volBytes;
            }
        }

        return max(0, ByteSizeParser::parse($this->getProfileConfig()->uploadMaxSize));
    }

    public function getMaxUploadLabel(): string
    {
        $volume = $this->getResolvedVolume();
        if ($volume !== null && $volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '') {
            return trim($volume->uploadMaxSize);
        }

        return trim($this->getProfileConfig()->uploadMaxSize);
    }

    /**
     * @return array{enabled: bool, size: int}
     */
    public function getChunkConfig(): array
    {
        $profile = $this->getProfileConfig();
        $enabled = ($profile->chunkUpload['enabled'] ?? true) === true;
        $rawSize = ByteSizeParser::parse((string) ($profile->chunkUpload['chunk_size'] ?? '2M'));
        $size = max(262144, $rawSize > 0 ? $rawSize : 2097152);

        return [
            'enabled' => $enabled,
            'size' => $size,
        ];
    }

    /**
     * @return array{enabled: bool, multipartEnabled: bool, minSize: int, maxSize: int, multipartThreshold: int, partSize: int, fallbackToServer: bool, driver: string, serverSideImages: bool}
     */
    public function getDirectUploadConfig(): array
    {
        $profile = $this->getProfileConfig();
        $cfg = $profile->directUpload;
        $volume = $this->getResolvedVolume();
        $driver = $volume !== null ? $volume->driver : 'LocalFileSystem';

        $strictDedup = ($profile->duplicateDetection['enabled'] ?? false) === true
            && in_array((string) ($profile->duplicateDetection['policy'] ?? 'warn'), ['reject', 'reuse'], true);
        $serverSideImages = $this->requiresServerSideImagePipeline($profile);
        $imageOnlyAllow = $profile->uploadAllow !== []
            && array_reduce(
                $profile->uploadAllow,
                static fn (bool $carry, string $pattern): bool => $carry && str_starts_with(strtolower(trim($pattern)), 'image/'),
                true,
            );
        $enabled = $driver === 'AwsS3'
            && !$strictDedup
            && !($serverSideImages && $imageOnlyAllow)
            && ($cfg['enabled'] ?? false) === true;

        $minSize = max(0, ByteSizeParser::parse((string) ($cfg['min_size'] ?? '5M')));
        $rawMax = ByteSizeParser::parse((string) ($cfg['max_size'] ?? '5G'));
        $maxSize = $rawMax > 0 ? $rawMax : 5368709120;
        $rawThreshold = ByteSizeParser::parse((string) ($cfg['multipart_threshold'] ?? '20M'));
        $multipartThreshold = max(5242880, $rawThreshold > 0 ? $rawThreshold : 20971520);
        $rawPart = ByteSizeParser::parse((string) ($cfg['part_size'] ?? '10M'));
        $partSize = max(5242880, min(5368709120, $rawPart > 0 ? $rawPart : 10485760));

        return [
            'enabled' => $enabled,
            'multipartEnabled' => ($cfg['multipart_enabled'] ?? true) === true,
            'minSize' => $minSize,
            'maxSize' => $maxSize,
            'multipartThreshold' => $multipartThreshold,
            'partSize' => $partSize,
            'fallbackToServer' => ($cfg['fallback_to_server'] ?? true) === true,
            'driver' => $driver,
            'serverSideImages' => $enabled && $serverSideImages,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function getEndpoints(): array
    {
        $direct = $this->getDirectUploadConfig();
        $endpoints = [
            'uploadUrl' => $this->generateRouteSafe('liveux_file_manager_upload'),
            'listUrl' => $this->generateRouteSafe('liveux_file_manager_api_list'),
            'thumbUrl' => $this->generateRouteSafe('liveux_file_manager_thumb'),
            'downloadUrl' => $this->generateRouteSafe('liveux_file_manager_download'),
        ];

        if ($direct['enabled']) {
            $endpoints['presignUrl'] = $this->generateRouteSafe('liveux_file_manager_upload_presign');
            $endpoints['presignCompleteUrl'] = $this->generateRouteSafe('liveux_file_manager_upload_presign_complete');
            $endpoints['presignAbortUrl'] = $this->generateRouteSafe('liveux_file_manager_upload_presign_abort');
        }

        return $endpoints;
    }

    public function getInitialValueString(): string
    {
        if ($this->value === null) {
            return '';
        }

        if (is_array($this->value)) {
            $clean = [];
            foreach ($this->value as $entry) {
                $trimmed = trim($entry);
                if ($trimmed !== '') {
                    $clean[] = $trimmed;
                }
            }
            if ($clean === []) {
                return '';
            }
            if (!$this->multiple) {
                return $clean[0];
            }

            return json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        }

        return trim($this->value);
    }

    /**
     * @return array<string, string>
     */
    public function getI18nMap(): array
    {
        $locale = $this->getResolvedLocale();
        $out = [];
        foreach (self::I18N_FALLBACKS as $key => $fallback) {
            $out[$key] = $this->messageTranslator->trans($key, [], $locale, $fallback);
        }

        if (is_string($this->label) && trim($this->label) !== '') {
            $out['dropzone_widget.drop_title'] = trim($this->label);
            $out['dropzone_widget.drop_title_multi'] = trim($this->label);
        }
        if (is_string($this->libraryLabel) && trim($this->libraryLabel) !== '') {
            $out['dropzone_widget.tab_library'] = trim($this->libraryLabel);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function trans(string $key, array $params = []): string
    {
        $fallback = self::I18N_FALLBACKS[$key] ?? $key;

        return $this->messageTranslator->trans($key, $params, $this->getResolvedLocale(), $fallback);
    }

    private function generateRouteSafe(string $routeName): string
    {
        try {
            return $this->urlGenerator->generate($routeName);
        } catch (Throwable) {
            return '';
        }
    }

    private function requiresServerSideImagePipeline(ProfileConfig $profile): bool
    {
        if (($profile->imageOptimization['enabled'] ?? false) === true) {
            return true;
        }
        $constraints = $profile->imageConstraints;
        if ($constraints === []) {
            return false;
        }
        foreach (['min_width', 'min_height', 'max_width', 'max_height'] as $dimKey) {
            $val = $constraints[$dimKey] ?? null;
            if ((is_int($val) && $val > 0) || (is_numeric($val) && (int) $val > 0)) {
                return true;
            }
        }
        $ratio = $constraints['aspect_ratio'] ?? null;

        return is_string($ratio) && trim($ratio) !== '';
    }
}
