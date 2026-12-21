<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Twig\Components;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Theme\FileManagerThemes;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use Stringable;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Throwable;

/**
 * Lightweight, modal-less drag-and-drop file upload & personal library selector component.
 *
 * Embed directly inside forms or LiveComponents:
 *   <twig:LiveUX:FileManager:Dropzone profile="uye_baski" :showLibrary="true" :multiple="false" name="baski_dosya" />
 */
#[AsTwigComponent('LiveUX:FileManager:Dropzone', template: '@LiveUXFileManager/components/Dropzone.html.twig')]
final class DropzoneComponent implements ResetInterface
{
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
        'dropzone_widget.refresh' => 'Refresh',
        'dropzone_widget.library_empty' => 'No uploaded files yet.',
        'dropzone_widget.library_loading' => 'Loading files...',
        'dropzone_widget.library_error' => 'Could not load files.',
        'dropzone_widget.max_files_reached' => 'Maximum %max% files allowed.',
        'dropzone_widget.access_denied' => 'Sign in to upload or select files.',
        'dropzone_widget.readonly_notice' => 'Read-only field.',
        'dropzone_widget.queued' => 'Pending upload',
        'dropzone_widget.uploaded_pending_submit' => 'Uploaded',
        'dropzone_widget.upload_partial_error' => 'Some files failed to upload. Please fix or remove failed files and try again.',
        'dropzone_widget.uploading_before_submit' => 'Uploading files before submitting...',
        'errors.upload_failed' => 'Upload failed.',
        'errors.upload_network' => 'Network error during upload.',
        'errors.cloud_cors_failed' => 'Direct cloud upload failed.',
        'errors.file_too_large' => '"%name%" (%actual%) exceeds maximum allowed size (%max%).',
        'errors.file_type_denied' => 'File type "%type%" is not allowed for "%name%".',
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

    /** @var string|array<int|string, mixed>|null */
    public string|array|null $value = null;

    public bool $multiple = false;

    public int $maxFiles = 0;

    public bool $showLibrary = false;

    public bool $autoUpload = true;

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

    /** @var array<string, string|bool|int|float|null> */
    public array $inputAttr = [];

    private ?string $generatedId = null;

    private ?ProfileConfig $cachedProfile = null;

    private ?string $cachedProfileName = null;

    private ?VolumeConfig $cachedVolume = null;

    private ?string $cachedVolumeRequest = null;

    private bool $volumeResolved = false;

    private ?string $cachedCleanPath = null;

    private ?string $cachedRawPath = null;

    private bool $volumeAccessDenied = false;

    private bool $pathAccessDenied = false;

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
        private readonly FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function reset(): void
    {
        $this->generatedId = null;
        $this->cachedProfile = null;
        $this->cachedProfileName = null;
        $this->cachedVolume = null;
        $this->cachedVolumeRequest = null;
        $this->volumeResolved = false;
        $this->cachedCleanPath = null;
        $this->cachedRawPath = null;
        $this->volumeAccessDenied = false;
        $this->pathAccessDenied = false;
    }

    public function getInputId(): string
    {
        if (is_string($this->id) && trim($this->id) !== '') {
            return trim($this->id);
        }

        return $this->generatedId ??= 'liveux-fm-dz-' . bin2hex(random_bytes(4));
    }

    public function getProfileConfig(): ProfileConfig
    {
        if ($this->cachedProfile !== null && $this->cachedProfileName === $this->profile) {
            return $this->cachedProfile;
        }

        $this->cachedProfile = $this->configProvider->getProfile($this->profile);
        $this->cachedProfileName = $this->profile;
        $this->cachedVolume = null;
        $this->cachedVolumeRequest = null;
        $this->volumeResolved = false;
        $this->cachedCleanPath = null;
        $this->cachedRawPath = null;
        $this->volumeAccessDenied = false;
        $this->pathAccessDenied = false;

        return $this->cachedProfile;
    }

    public function getResolvedVolume(): ?VolumeConfig
    {
        $requested = is_string($this->volume) && trim($this->volume) !== '' ? trim($this->volume) : null;
        if ($this->volumeResolved && $this->cachedVolumeRequest === $requested && $this->cachedProfileName === $this->profile) {
            return $this->cachedVolume;
        }

        $profile = $this->getProfileConfig();
        $this->volumeResolved = true;
        $this->cachedVolumeRequest = $requested;
        $this->volumeAccessDenied = false;

        try {
            $this->cachedVolume = $this->volumeRegistry->getVolumeForProfile($profile, $requested);
        } catch (FileManagerException) {
            $this->volumeAccessDenied = true;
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

    public function getPublicUrlPrefix(): string
    {
        $resolved = $this->getResolvedVolume();
        if ($resolved === null || $resolved->private) {
            return '';
        }

        return rtrim((string) ($resolved->urlPrefix ?? ''), '/');
    }

    public function getCleanPath(): string
    {
        if ($this->cachedCleanPath !== null && $this->cachedRawPath === $this->path && $this->cachedProfileName === $this->profile) {
            return $this->cachedCleanPath;
        }

        $profile = $this->getProfileConfig();
        $this->cachedRawPath = $this->path;
        $this->pathAccessDenied = false;
        if (trim($this->path) === '') {
            $this->cachedCleanPath = '';

            return '';
        }

        try {
            $clean = $this->pathNormalizer->normalize($this->path);
            $this->fileSecurityGuard->assertAccessiblePath($clean, $profile);
            $this->cachedCleanPath = $clean;

            return $clean;
        } catch (FileManagerException) {
            $this->pathAccessDenied = true;
            $this->cachedCleanPath = '';

            return '';
        }
    }

    public function isAccessDenied(): bool
    {
        $this->getResolvedVolume();
        $this->getCleanPath();

        return $this->volumeAccessDenied || $this->pathAccessDenied;
    }

    public function canView(): bool
    {
        $volume = $this->getResolvedVolume();
        $cleanPath = $this->getCleanPath();
        if ($this->volumeAccessDenied || $this->pathAccessDenied || $volume === null) {
            return false;
        }

        return $this->authorizer->isPathAndAncestorsGranted(
            $this->getProfileConfig(),
            FileManagerPermissions::VIEW,
            $cleanPath,
            $volume->name,
        );
    }

    public function hasUploadPermission(): bool
    {
        if (!$this->canView()) {
            return false;
        }

        $profile = $this->getProfileConfig();
        if ($profile->getPermissionRule('upload') === false) {
            return false;
        }

        $volume = $this->getResolvedVolume();
        if ($volume === null) {
            return false;
        }

        return $this->authorizer->isPathAndAncestorsGranted(
            $profile,
            FileManagerPermissions::UPLOAD,
            $this->getCleanPath(),
            $volume->name,
        );
    }

    public function canUpload(): bool
    {
        if ($this->disabled || $this->readonly) {
            return false;
        }

        return $this->hasUploadPermission();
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
        return MessageTranslator::toBcp47($this->getResolvedLocale());
    }

    public function isRtl(): bool
    {
        return MessageTranslator::isRtlLocale($this->getResolvedLocale());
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

    public function isLibraryRecursive(): bool
    {
        $subfolder = $this->getProfileConfig()->uploadSubfolder;

        return is_string($subfolder) && trim($subfolder) !== '';
    }

    /**
     * Returns safe HTML attributes forwarded to the hidden `<input>` (e.g. `data-model` for LiveComponent).
     *
     * @return array<string, string>
     */
    public function getSafeInputAttributes(): array
    {
        $safe = [];
        foreach ($this->inputAttr as $attrName => $attrVal) {
            $key = strtolower(trim((string) $attrName));
            if ($key === '' || $attrVal === null || $attrVal === false) {
                continue;
            }
            if (!str_starts_with($key, 'data-') && !str_starts_with($key, 'aria-') && !in_array($key, ['required', 'form'], true)) {
                continue;
            }
            if (preg_match('/^[a-z][a-z0-9:._-]{0,63}\z/', $key) !== 1) {
                continue;
            }
            if (
                $key === 'data-liveux--file-manager-bundle--dropzone-target'
                || str_starts_with($key, 'data-liveux--file-manager-bundle--dropzone-')
                || $key === 'data-controller'
                || $key === 'data-action'
                || $key === 'data-live-action-param'
                || $key === 'data-fm-readonly'
            ) {
                continue;
            }
            if (!is_scalar($attrVal) && !$attrVal instanceof Stringable) {
                continue;
            }
            $safe[$key] = $attrVal === true
                ? (($key === 'data-model' || str_starts_with($key, 'data-model:')) ? '' : $key)
                : (string) $attrVal;
        }

        return $safe;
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

    public function getServerMaxUploadLabel(): string
    {
        $volume = $this->getResolvedVolume();
        if ($volume !== null && $volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '') {
            $volBytes = ByteSizeParser::parse($volume->uploadMaxSize);
            if ($volBytes > 0) {
                return trim($volume->uploadMaxSize);
            }
        }

        if ($this->getMaxUploadBytes() <= 0) {
            return '';
        }

        return trim($this->getProfileConfig()->uploadMaxSize);
    }

    public function getMaxUploadLabel(): string
    {
        $volume = $this->getResolvedVolume();
        if ($volume !== null && $volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '') {
            $volBytes = ByteSizeParser::parse($volume->uploadMaxSize);
            if ($volBytes > 0) {
                return trim($volume->uploadMaxSize);
            }
        }

        $direct = $this->getDirectUploadConfig();
        if ($direct['enabled'] && $direct['maxSize'] > 0) {
            $rawDirect = trim((string) ($this->getProfileConfig()->directUpload['max_size'] ?? '5G'));

            return $rawDirect !== '' && ByteSizeParser::parse($rawDirect) > 0 ? $rawDirect : '5G';
        }

        return $this->getServerMaxUploadLabel();
    }

    /**
     * @return array{enabled: bool, size: int}
     */
    public function getChunkConfig(): array
    {
        $profile = $this->getProfileConfig();
        $enabled = ($profile->chunkUpload['enabled'] ?? true) === true;
        $rawSize = ByteSizeParser::parse((string) ($profile->chunkUpload['chunk_size'] ?? '2M'));
        $configured = $rawSize > 0 ? $rawSize : 2097152;
        $serverLimits = array_filter([
            ByteSizeParser::parse((string) ini_get('upload_max_filesize')),
            ByteSizeParser::parse((string) ini_get('post_max_size')),
        ], static fn (int $bytes): bool => $bytes > 0);
        if ($serverLimits !== []) {
            $safeServerChunk = (int) floor(min($serverLimits) * 0.80);
            $size = $safeServerChunk >= 262144
                ? max(262144, min($configured, $safeServerChunk))
                : max(1, min($configured, $safeServerChunk));
        } else {
            $size = max(262144, $configured);
        }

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
        $volMax = ($volume !== null && $volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '')
            ? ByteSizeParser::parse($volume->uploadMaxSize)
            : 0;
        $rawMax = ByteSizeParser::parse((string) ($cfg['max_size'] ?? '5G'));
        $maxSize = $volMax > 0 ? $volMax : ($rawMax > 0 ? $rawMax : 5368709120);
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
            'rollbackUrl' => $this->generateRouteSafe('liveux_file_manager_upload_rollback'),
            'actionUrl' => $this->generateRouteSafe('liveux_file_manager_api_action'),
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
            if ($this->getResolvedReturnType() === 'json') {
                return $this->value === [] ? '' : (json_encode($this->value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
            }

            $clean = [];
            foreach ($this->value as $entry) {
                if (!is_string($entry)) {
                    continue;
                }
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

            return json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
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
