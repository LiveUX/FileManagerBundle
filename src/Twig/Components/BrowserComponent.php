<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Twig\Components;

use League\Flysystem\FilesystemException;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Model\DirectoryListing;
use LiveUX\FileManagerBundle\Model\FileItem;
use LiveUX\FileManagerBundle\Model\FolderItem;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\AssetUsageGuardService;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Theme\FileManagerThemes;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Throwable;
use WeakMap;
use ZipArchive;

#[AsTwigComponent('LiveUX:FileManager:Browser', template: '@LiveUXFileManager/components/Browser.html.twig')]
final class BrowserComponent
{
    private const array ALLOWED_TYPE_FILTERS = ['all', 'folder', 'image', 'doc', 'video'];

    /**
     * Complete set of translation keys consumed by browser JS modules (full catalog served by `/api/i18n`
     * and by `getI18nJson()` for backwards compatibility).
     *
     * @var list<string>
     */
    public const array ALL_JS_I18N_KEYS = [
        'actions.open', 'actions.preview', 'actions.upload', 'actions.upload_here',
        'actions.upload_to_folder', 'actions.new_folder', 'actions.new_subfolder',
        'actions.rename', 'actions.clone', 'actions.move', 'actions.move_verb',
        'actions.copy_verb', 'actions.cut', 'actions.paste', 'actions.paste_into_folder', 'actions.select_all',
        'actions.pin', 'actions.unpin', 'actions.apply', 'actions.create', 'actions.delete',
        'actions.download', 'actions.download_zip', 'actions.cancel', 'actions.close', 'actions.ok',
        'actions.save', 'actions.refresh', 'actions.back', 'actions.forward', 'actions.up',
        'actions.copy_url', 'actions.copied', 'actions.share_link', 'actions.customize',
        'actions.edit_metadata', 'actions.edit_image_metadata', 'actions.clear_filters',
        'actions.extract_zip', 'actions.restore', 'actions.edit_image', 'actions.import_url',
        'actions.ai_suggest', 'actions.ai_generating',
        'actions.delete_permanent', 'actions.empty_trash', 'actions.browse_files',
        'actions.retry', 'actions.pause', 'actions.resume', 'actions.pause_all', 'actions.cancel_all',
        'actions.confirm_cancel_upload', 'actions.keep_uploading',
        'actions.reset_default', 'actions.fullscreen', 'actions.exit_fullscreen',
        'sidebar.pinned',
        'search.target_folder', 'search.recursive_results',
        'sort.title', 'sort.field_name', 'sort.field_size', 'sort.field_date',
        'sort.field_type', 'sort.asc', 'sort.desc', 'sort.limit',
        'volumes.root_suffix',
        'inspector.title', 'inspector.empty', 'inspector.selected_count',
        'inspector.size', 'inspector.type', 'inspector.created',
        'inspector.modified', 'inspector.dimensions', 'inspector.path', 'inspector.item_count',
        'trash.title', 'trash.empty', 'trash.back',
        'trash.confirm_purge_title', 'trash.confirm_purge_message',
        'trash.confirm_empty_title', 'trash.confirm_empty_message',
        'settings.about', 'settings.color_scheme', 'settings.color_scheme_auto', 'settings.color_scheme_light',
        'settings.color_scheme_dark', 'settings.folder_style', 'settings.folder_style_tile', 'settings.folder_style_card',
        'settings.item_size', 'settings.tree_lines', 'settings.thumbnails', 'settings.cache_title',
        'settings.cache_dir', 'settings.cache_profile', 'settings.cache_thumbs', 'settings.github',
        'filters.all', 'ui.cache_tag',
        'shortcuts.title', 'shortcuts.group_files', 'shortcuts.group_navigation',
        'shortcuts.group_selection', 'shortcuts.group_view',
        'shortcuts.new_folder', 'shortcuts.upload', 'shortcuts.rename', 'shortcuts.move',
        'shortcuts.duplicate', 'shortcuts.metadata', 'shortcuts.edit_image', 'shortcuts.copy_url',
        'shortcuts.share_link', 'shortcuts.delete', 'shortcuts.search', 'shortcuts.arrows',
        'shortcuts.open_or_select', 'shortcuts.preview', 'shortcuts.up', 'shortcuts.back',
        'shortcuts.forward', 'shortcuts.refresh', 'shortcuts.clipboard', 'shortcuts.paste_upload',
        'shortcuts.multi_select', 'shortcuts.close', 'shortcuts.toggle_view',
        'shortcuts.toggle_sidebar', 'shortcuts.fullscreen', 'shortcuts.toggle_trash',
        'empty.folder', 'empty.filtered', 'empty.drop_hint', 'empty.folder_label', 'empty.subfolder_label',
        'footer.hint', 'footer.selected_multi', 'footer.selected_single', 'footer.selected_folder',
        'dropzone.target',
        'modals.location', 'modals.target', 'modals.folder_name', 'modals.new_name',
        'modals.clone_title', 'modals.clone_name', 'modals.color_palette',
        'modals.color_custom', 'modals.color_default_label', 'modals.folder_icon_label', 'modals.folder_icon_none',
        'modals.about_tagline', 'modals.about_developer', 'modals.about_role', 'modals.about_license',
        'modals.upload_title',
        'modals.upload_drop_title', 'modals.upload_drop_hint', 'modals.upload_chunk_hint', 'modals.upload_max_size',
        'modals.upload_image_constraints',
        'modals.cancel_upload_title', 'modals.cancel_upload_single', 'modals.cancel_upload_all',
        'modals.delete_title', 'modals.delete_single', 'modals.delete_multi',
        'modals.delete_anyway', 'modals.usage_checking', 'modals.usage_none',
        'modals.usage_warn_title', 'modals.usage_block_title', 'modals.usage_block_hint',
        'modals.usage_truncated', 'modals.usage_open_record', 'modals.usage_check_failed',
        'modals.move_confirm_title', 'modals.move_confirm_message', 'modals.copy_confirm_message',
        'modals.tab_device', 'modals.tab_url', 'modals.url_placeholder', 'modals.url_hint',
        'modals.edit_image_title', 'modals.rotate_left', 'modals.rotate_right', 'modals.flip_h',
        'modals.flip_v', 'modals.crop_free', 'modals.crop_hint', 'modals.crop_reset',
        'modals.resize_width', 'modals.resize_height', 'modals.output_format', 'modals.output_quality',
        'modals.save_copy', 'modals.save_overwrite',
        'modals.file_meta_title', 'modals.meta_alt', 'modals.meta_alt_placeholder',
        'modals.meta_title', 'modals.meta_caption', 'modals.meta_tags', 'modals.meta_tags_placeholder',
        'modals.focal_point', 'modals.focal_point_hint', 'modals.focal_point_reset',
        'modals.share_title', 'modals.share_duration', 'modals.share_inline', 'modals.share_generate',
        'modals.share_expires_at', 'modals.share_copy', 'modals.share_hint',
        'modals.share_ttl_15m', 'modals.share_ttl_1h', 'modals.share_ttl_24h', 'modals.share_ttl_7d', 'modals.share_ttl_30d',
        'inspector.alt', 'inspector.focal_point',
        'preview.truncated', 'preview.loading', 'preview.prev', 'preview.next',
        'preview.zoom_out', 'preview.zoom_reset', 'preview.zoom_in',
        'quota.details_title', 'quota.used', 'quota.remaining',
        'quota.unlimited', 'quota.files_folders', 'quota.by_type', 'quota.top_folders',
        'quota.largest_files', 'quota.root_folder', 'quota.trash_usage', 'quota.capped_notice',
        'quota.cat_image', 'quota.cat_video', 'quota.cat_doc', 'quota.cat_archive', 'quota.cat_other', 'quota.empty_storage',
        'messages.saved', 'messages.clipboard_copied', 'messages.clipboard_cut', 'messages.upload_paused', 'messages.restoring_last_dir',
        'errors.network', 'errors.load_dir', 'errors.load_trash',
        'errors.access_denied', 'errors.action_failed', 'errors.zip_failed', 'errors.upload_failed',
        'errors.upload_network', 'errors.cloud_cors_failed', 'errors.file_too_large', 'errors.file_type_denied',
        'errors.image_too_small', 'errors.image_too_large_dim', 'errors.image_aspect_ratio',
        'errors.preview_unsupported', 'errors.overwrite_format_mismatch', 'errors.folder_drop_truncated',
        'actions.more', 'modals.clone_default_name',
        'units.b', 'units.kb', 'units.mb', 'units.gb',
        'pagination.first', 'pagination.prev', 'pagination.next', 'pagination.last',
        'colors.blue', 'colors.sky', 'colors.cyan', 'colors.teal', 'colors.emerald',
        'colors.green', 'colors.lime', 'colors.amber', 'colors.orange', 'colors.red',
        'colors.rose', 'colors.pink', 'colors.fuchsia', 'colors.purple', 'colors.violet',
        'colors.indigo', 'colors.slate', 'colors.charcoal',
        'ui.stats', 'ui.cache_hit', 'ui.cache_disk', 'ui.file_label', 'ui.page_label',
        'ui.auto_placeholder', 'ui.new_folder_placeholder', 'ui.min_label', 'ui.max_label',
        'ui.key_enter', 'ui.key_delete', 'ui.key_space', 'ui.key_backspace', 'ui.key_multi_select', 'ui.key_esc',
    ];

    /**
     * Minimal first-paint translation keys embedded inline in SSR HTML when `/api/i18n` is available;
     * secondary modal/context-menu/editor/lightbox keys hydrate once via cacheable GET `/api/i18n`.
     *
     * @var list<string>
     */
    public const array CORE_SSR_I18N_KEYS = [
        'actions.more', 'actions.clear_filters', 'actions.upload', 'actions.new_folder',
        'actions.fullscreen', 'actions.exit_fullscreen',
        'empty.folder', 'empty.filtered', 'empty.drop_hint', 'empty.folder_label',
        'footer.hint', 'footer.selected_multi', 'footer.selected_single', 'footer.selected_folder',
        'inspector.title', 'inspector.empty', 'inspector.selected_count',
        'sidebar.pinned',
        'sort.field_name', 'sort.field_size', 'sort.field_date', 'sort.field_type', 'sort.asc', 'sort.desc',
        'search.recursive_results',
        'dropzone.target',
        'pagination.first', 'pagination.prev', 'pagination.next', 'pagination.last',
        'units.b', 'units.kb', 'units.mb', 'units.gb',
        'ui.cache_hit', 'ui.cache_disk', 'ui.file_label', 'ui.page_label', 'ui.key_enter',
        'messages.restoring_last_dir',
        'errors.network', 'errors.load_dir', 'errors.action_failed',
    ];

    /**
     * Static SSR chrome labels rendered in base Twig partials; translated in one batched `transMany()`
     * call per render instead of ~58 individual Twig filter dispatches.
     *
     * @var list<string>
     */
    public const array CHROME_SSR_I18N_KEYS = [
        'title',
        'actions.back', 'actions.cancel', 'actions.close', 'actions.copy_verb', 'actions.delete',
        'actions.download_zip', 'actions.forward', 'actions.fullscreen', 'actions.move_verb',
        'actions.new_folder', 'actions.paste_here', 'actions.refresh', 'actions.select',
        'actions.up', 'actions.upload',
        'dropzone.title',
        'filters.all', 'filters.doc', 'filters.folder', 'filters.image', 'filters.label', 'filters.video',
        'footer.hint',
        'inspector.empty', 'inspector.selected_count', 'inspector.title',
        'quota.click_hint', 'quota.label',
        'search.folders', 'search.placeholder', 'search.recursive_toggle',
        'settings.title',
        'shortcuts.search',
        'sidebar.collapse_all', 'sidebar.expand_all', 'sidebar.pinned', 'sidebar.title', 'sidebar.toggle',
        'sort.asc', 'sort.desc', 'sort.field_date', 'sort.field_name', 'sort.field_size',
        'sort.field_type', 'sort.limit', 'sort.title',
        'trash.title',
        'ui.breadcrumbs_label', 'ui.cache_disk', 'ui.cache_hit', 'ui.key_backspace', 'ui.key_esc',
        'ui.select_volume', 'ui.view_grid', 'ui.view_list',
        'volumes.local', 'volumes.network',
    ];

    /**
     * Default JS capability values mirrored in `browser_controller.js` (`DEFAULT_CAPABILITIES`).
     * `getSparseJsCapabilities()` emits only keys that diverge from this map (~600 bytes saved per SSR render).
     *
     * @var array<string, bool>
     */
    private const array DEFAULT_JS_CAPABILITIES = [
        'upload' => true,
        'remoteImport' => false,
        'editImage' => true,
        'createFolder' => true,
        'rename' => true,
        'clone' => true,
        'move' => true,
        'copy' => true,
        'delete' => true,
        'usageGuard' => false,
        'trashRestore' => true,
        'trashPurge' => true,
        'download' => true,
        'share' => false,
        'downloadZip' => true,
        'extractZip' => false,
        'clearCache' => true,
        'cacheEnabled' => true,
        'foldersFirst' => true,
        'editMetadata' => true,
        'aiEnrich' => false,
        'trashEnabled' => true,
        'showFolderTree' => true,
        'showFolderItemCount' => true,
        'showQuota' => true,
        'showQuotaDetails' => true,
        'showHistoryButtons' => true,
        'showUpButton' => true,
        'showRefreshButton' => true,
        'showSearch' => true,
        'showViewToggle' => true,
        'showSizeSlider' => true,
        'showPagination' => true,
        'showPerPageSelector' => true,
        'showSort' => true,
        'showFullscreenButton' => true,
        'showFooter' => true,
        'showContextNav' => true,
        'inspectorOnFolder' => false,
        'allowContextMenu' => true,
        'allowPdfPreview' => true,
        'allowVideoPreview' => true,
        'allowDragMove' => true,
        'allowDropzoneUpload' => true,
        'confirmDelete' => true,
    ];

    public string $profile = 'default';
    public ?string $volume = null;
    public string $path = '';
    public int $page = 1;
    public int $perPage = 24;
    public string $viewMode = 'grid';
    public string $typeFilter = 'all';
    public string $search = '';
    public string $sortBy = 'name';
    public string $sortDirection = 'asc';
    public bool $multiple = false;
    public string $mode = 'inline';
    public bool $thumbnailsEnabled = true;
    public string $thumbFit = 'contain';
    public bool $treeLines = true;
    public ?string $iconSet = null;
    public ?string $locale = null;
    public ?string $theme = null;
    public bool $omitShared = false;

    public const int HYBRID_CLIENT_THRESHOLD = 500;

    private ?ProfileConfig $cachedProfile = null;
    private ?VolumeConfig $cachedActiveVolume = null;
    private ?string $cachedActiveVolumeKey = null;
    private ?DirectoryListing $cachedListing = null;
    private ?DirectoryListing $cachedFullListing = null;
    private ?string $initialStorageError = null;
    private ?string $cachedResolvedLocale = null;
    private ?string $cachedResolvedLocaleKey = null;
    private ?bool $cachedIsRtl = null;
    private ?string $cachedResolvedIconSet = null;
    private ?string $cachedResolvedIconSetKey = null;

    /** @var list<int>|null */
    private ?array $cachedPerPageOptions = null;
    private ?string $cachedPerPageOptionsKey = null;

    /**
     * @var list<string|array{path: string, color?: string, icon?: string, pinned?: true, itemCount?: int}>|null
     */
    private ?array $cachedInitialTree = null;

    /** @var array<string, true>|null */
    private ?array $cachedInitialFolderBadgeKeysAll = null;

    /** @var array<string, true>|null */
    private ?array $cachedInitialFolderBadgeKeysBuiltin = null;

    /**
     * @var array<string, string>|null
     */
    private ?array $cachedI18nJson = null;
    private ?string $cachedI18nJsonKey = null;

    /**
     * @var array<string, string>|null
     */
    private ?array $cachedCoreI18nJson = null;
    private ?string $cachedCoreI18nJsonKey = null;

    /**
     * @var array<string, string>|null
     */
    private ?array $cachedChromeLabels = null;
    private ?string $cachedChromeLabelsKey = null;

    /** @var list<FileItem|FolderItem>|null */
    private ?array $cachedInitialSourceItems = null;
    private ?bool $cachedHasInitialFileItems = null;
    private ?bool $cachedHasInitialImageItems = null;
    private ?int $cachedResolvedItemSizePx = null;
    private ?string $cachedResolvedCardAspectRatio = null;

    /**
     * @var array{download: ?string, thumb: ?string, dir: string, publicPrefix: ?string}|null
     */
    private ?array $cachedInitialUrlBases = null;

    /**
     * @var list<array{group: string, labelKey: ?string, showCount: bool, volumes: list<VolumeConfig>}>|null
     */
    private ?array $cachedVolumeSections = null;
    private ?string $cachedVolumeSectionsKey = null;

    /**
     * @var list<VolumeConfig>|null
     */
    private ?array $cachedOrderedVolumes = null;
    private ?string $cachedOrderedVolumesKey = null;

    /**
     * @var array<string, array<string, bool>>
     */
    private array $capabilitiesCache = [];

    /**
     * @var array<string, array{enabled: bool, usedBytes: int, maxBytes: int, remainingBytes: int, percent: float, usedFormatted: string, maxFormatted: string, remainingFormatted: string}>
     */
    private array $quotaSummaryCache = [];

    /**
     * @var array<string, array{local: list<VolumeConfig>, network: list<VolumeConfig>}>
     */
    private array $groupedVolumesCache = [];

    private readonly FileManagerAuthorizer $authorizer;

    private ?ThumbnailManager $resolvedThumbnailManager = null;
    private ?StorageQuotaChecker $resolvedQuotaChecker = null;
    private bool $quotaCheckerResolved = false;
    private ?ShareLinkService $resolvedShareLinkService = null;
    private bool $shareLinkServiceResolved = false;
    private ?AssetEnrichmentService $resolvedAiEnrichmentService = null;
    private bool $aiEnrichmentServiceResolved = false;
    private ?AssetUsageGuardService $resolvedUsageGuardService = null;
    private bool $usageGuardServiceResolved = false;
    private ?CloudErrorClassifier $resolvedCloudErrorClassifier = null;

    private static int $instanceCounter = 0;
    private ?int $instanceId = null;

    /**
     * Worker/request-scoped bundle route URL cache keyed by UrlGeneratorInterface instance and RequestContext base/locale,
     * avoiding 12–16 repeated UrlGenerator::generate() calls per Browser SSR render.
     *
     * @var WeakMap<UrlGeneratorInterface, array<string, array<string, string>>>|null
     */
    private static ?WeakMap $bundleRouteCache = null;

    /**
     * @var WeakMap<UrlGeneratorInterface, array<string, array<string, ?string>>>|null
     */
    private static ?WeakMap $staticQueryRouteBaseCache = null;

    public function __construct(
        private readonly ConfigProviderInterface $configProvider,
        private readonly VolumeRegistry $volumeRegistry,
        private readonly DirectoryLister $directoryLister,
        private readonly ?TrashManager $trashManager,
        private readonly ?ThumbnailManager $thumbnailManager,
        private readonly ?ZipArchiveService $zipArchiveService,
        private readonly PathNormalizer $pathNormalizer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly IconSetRegistry $iconSetRegistry,
        private readonly CsrfRequestValidator $csrfValidator,
        private readonly ?TranslatorInterface $translator = null,
        ?AuthorizationCheckerInterface $authChecker = null,
        private readonly FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private readonly ?StorageQuotaChecker $quotaChecker = null,
        private readonly ?ShareLinkService $shareLinkService = null,
        private readonly ?AssetEnrichmentService $aiEnrichmentService = null,
        private readonly ?AssetUsageGuardService $usageGuardService = null,
        private readonly ?MessageTranslator $messageTranslator = null,
        private readonly ?CloudErrorClassifier $cloudErrorClassifier = null,
        private readonly ?ContainerInterface $lazyServices = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    private function isTrashFeatureEnabled(ProfileConfig $config): bool
    {
        return $this->trashManager !== null
            ? $this->trashManager->isEnabled($config)
            : (($config->trash['enabled'] ?? true) === true);
    }

    private function isZipExtensionAvailable(): bool
    {
        return $this->zipArchiveService !== null
            ? $this->zipArchiveService->isZipArchiveAvailable()
            : class_exists(ZipArchive::class);
    }

    private function isZipDownloadAvailableForProfile(ProfileConfig $config): bool
    {
        return $this->zipArchiveService !== null
            ? $this->zipArchiveService->isAvailableForProfile($config)
            : ((($config->zip['enabled'] ?? true) === true) && class_exists(ZipArchive::class));
    }

    private function isZipExtractAvailableForProfile(ProfileConfig $config): bool
    {
        return $this->zipArchiveService !== null
            ? $this->zipArchiveService->isExtractAvailableForProfile($config)
            : ((($config->zip['allow_extract'] ?? false) === true) && class_exists(ZipArchive::class));
    }

    private function getThumbnailManager(): ?ThumbnailManager
    {
        if ($this->thumbnailManager !== null) {
            return $this->thumbnailManager;
        }
        if ($this->resolvedThumbnailManager === null && $this->lazyServices !== null && $this->lazyServices->has('thumbnailManager')) {
            $svc = $this->lazyServices->get('thumbnailManager');
            $this->resolvedThumbnailManager = $svc instanceof ThumbnailManager ? $svc : null;
        }

        return $this->resolvedThumbnailManager;
    }

    private function getQuotaChecker(): ?StorageQuotaChecker
    {
        if ($this->quotaChecker !== null) {
            return $this->quotaChecker;
        }
        if ($this->quotaCheckerResolved) {
            return $this->resolvedQuotaChecker;
        }
        $this->quotaCheckerResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('quotaChecker')) {
            $svc = $this->lazyServices->get('quotaChecker');
            $this->resolvedQuotaChecker = $svc instanceof StorageQuotaChecker ? $svc : null;
        }

        return $this->resolvedQuotaChecker;
    }

    private function getShareLinkService(): ?ShareLinkService
    {
        if ($this->shareLinkService !== null) {
            return $this->shareLinkService;
        }
        if ($this->shareLinkServiceResolved) {
            return $this->resolvedShareLinkService;
        }
        $this->shareLinkServiceResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('shareLinkService')) {
            $svc = $this->lazyServices->get('shareLinkService');
            $this->resolvedShareLinkService = $svc instanceof ShareLinkService ? $svc : null;
        }

        return $this->resolvedShareLinkService;
    }

    private function getAiEnrichmentService(): ?AssetEnrichmentService
    {
        if ($this->aiEnrichmentService !== null) {
            return $this->aiEnrichmentService;
        }
        if ($this->aiEnrichmentServiceResolved) {
            return $this->resolvedAiEnrichmentService;
        }
        $this->aiEnrichmentServiceResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('aiEnrichmentService')) {
            $svc = $this->lazyServices->get('aiEnrichmentService');
            $this->resolvedAiEnrichmentService = $svc instanceof AssetEnrichmentService ? $svc : null;
        }

        return $this->resolvedAiEnrichmentService;
    }

    private function getUsageGuardService(): ?AssetUsageGuardService
    {
        if ($this->usageGuardService !== null) {
            return $this->usageGuardService;
        }
        if ($this->usageGuardServiceResolved) {
            return $this->resolvedUsageGuardService;
        }
        $this->usageGuardServiceResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('usageGuardService')) {
            $svc = $this->lazyServices->get('usageGuardService');
            $this->resolvedUsageGuardService = $svc instanceof AssetUsageGuardService ? $svc : null;
        }

        return $this->resolvedUsageGuardService;
    }

    private function getCloudErrorClassifier(): CloudErrorClassifier
    {
        if ($this->cloudErrorClassifier !== null) {
            return $this->cloudErrorClassifier;
        }
        if ($this->resolvedCloudErrorClassifier !== null) {
            return $this->resolvedCloudErrorClassifier;
        }
        if ($this->lazyServices !== null && $this->lazyServices->has('cloudErrorClassifier')) {
            $svc = $this->lazyServices->get('cloudErrorClassifier');
            if ($svc instanceof CloudErrorClassifier) {
                return $this->resolvedCloudErrorClassifier = $svc;
            }
        }

        return $this->resolvedCloudErrorClassifier = new CloudErrorClassifier();
    }

    public function mount(
        string $profile = 'default',
        ?string $volume = null,
        string $path = '',
        bool $multiple = false,
        string $mode = 'inline',
        ?string $iconSet = null,
        ?string $locale = null,
        ?string $theme = null,
        ?string $typeFilter = null,
        bool $omitShared = false,
    ): void {
        $this->profile = $profile;
        $this->cachedProfile = null;
        $this->cachedActiveVolume = null;
        $this->cachedActiveVolumeKey = null;
        $this->cachedListing = null;
        $this->cachedFullListing = null;
        $this->cachedInitialTree = null;
        $this->cachedInitialFolderBadgeKeysAll = null;
        $this->cachedInitialFolderBadgeKeysBuiltin = null;
        $this->cachedInitialUrlBases = null;
        $this->cachedInitialUrlBasesNoThumb = null;
        $this->cachedInitialSourceItems = null;
        $this->cachedHasInitialFileItems = null;
        $this->cachedHasInitialImageItems = null;
        $this->cachedResolvedItemSizePx = null;
        $this->cachedResolvedCardAspectRatio = null;
        $this->cachedChromeLabels = null;
        $this->cachedChromeLabelsKey = null;
        $this->cachedVolumeSections = null;
        $this->cachedVolumeSectionsKey = null;
        $this->groupedVolumesCache = [];
        $this->capabilitiesCache = [];
        $this->quotaSummaryCache = [];
        $this->cachedResolvedLocale = null;
        $this->cachedResolvedLocaleKey = null;
        $this->cachedIsRtl = null;
        $this->cachedResolvedIconSet = null;
        $this->cachedResolvedIconSetKey = null;
        $this->cachedPerPageOptions = null;
        $this->cachedPerPageOptionsKey = null;
        $this->initialStorageError = null;
        $this->cachedI18nJson = null;
        $this->cachedI18nJsonKey = null;
        $this->cachedCoreI18nJson = null;
        $this->cachedCoreI18nJsonKey = null;
        $this->cachedOrderedVolumes = null;
        $this->cachedOrderedVolumesKey = null;
        $this->page = 1;
        $this->search = '';
        $this->multiple = $multiple;
        $this->mode = $mode;
        $this->omitShared = $omitShared;
        $this->iconSet = ($iconSet !== null && $this->iconSetRegistry->isBuiltinSet($iconSet)) ? trim($iconSet) : null;
        $this->locale = ($locale !== null && MessageTranslator::isValidLocaleString($locale)) ? trim($locale) : null;
        $this->theme = FileManagerThemes::sanitizeDynamic($theme);
        $config = $this->getProfileConfig();

        $activeVol = $this->volumeRegistry->getVolumeForProfile($config, $volume);
        $this->volume = $activeVol->name;
        $this->path = $this->pathNormalizer->normalize($path);
        $this->fileSecurityGuard->assertAccessiblePath($this->path, $config);
        $this->authorizer->assertPathAndAncestorsGranted($config, FileManagerPermissions::VIEW, $this->path, $this->volume);

        $cleanType = is_string($typeFilter) ? strtolower(trim($typeFilter)) : 'all';
        $this->typeFilter = in_array($cleanType, self::ALLOWED_TYPE_FILTERS, true) ? $cleanType : 'all';
        $this->perPage = (int) ($config->ui['per_page'] ?? 24);
        $this->viewMode = (string) ($config->ui['default_view'] ?? 'grid');
        $this->sortBy = $config->sortBy;
        $this->sortDirection = $config->sortDirection;
        $this->thumbnailsEnabled = $config->isThumbnailEnabled();
        $this->thumbFit = (string) ($config->thumbnail['fit'] ?? 'contain');
        $this->treeLines = ($config->ui['tree_lines'] ?? true) === true;
    }

    public function getProfileConfig(): ProfileConfig
    {
        if ($this->cachedProfile === null || $this->cachedProfile->name !== $this->profile) {
            $this->cachedProfile = $this->configProvider->getProfile($this->profile);
        }

        return $this->cachedProfile;
    }

    public function getActiveVolume(): VolumeConfig
    {
        $cacheKey = $this->profile . '|' . ($this->volume ?? '');
        if ($this->cachedActiveVolume !== null && $this->cachedActiveVolumeKey === $cacheKey) {
            return $this->cachedActiveVolume;
        }

        $this->cachedActiveVolumeKey = $cacheKey;

        return $this->cachedActiveVolume = $this->volumeRegistry->getVolumeForProfile($this->getProfileConfig(), $this->volume);
    }

    /**
     * @return array{local: list<VolumeConfig>, network: list<VolumeConfig>}
     */
    public function getGroupedVolumes(): array
    {
        $cacheKey = $this->profile . '|' . ($this->volume ?? '');
        if (isset($this->groupedVolumesCache[$cacheKey])) {
            return $this->groupedVolumesCache[$cacheKey];
        }

        $profile = $this->getProfileConfig();
        $raw = $this->volumeRegistry->getGroupedVolumes($profile);
        $filtered = [
            'local' => array_values(array_filter(
                $raw['local'],
                fn (VolumeConfig $v): bool => $this->isVolumeViewGranted($profile, $v->name),
            )),
            'network' => array_values(array_filter(
                $raw['network'],
                fn (VolumeConfig $v): bool => $this->isVolumeViewGranted($profile, $v->name),
            )),
        ];
        $this->groupedVolumesCache[$cacheKey] = $filtered;

        return $filtered;
    }

    public function getVolumeOrder(): string
    {
        $raw = $this->getProfileConfig()->ui['volume_order'] ?? 'local_first';

        return is_string($raw) && in_array($raw, ['local_first', 'network_first', 'configured'], true)
            ? $raw
            : 'local_first';
    }

    /**
     * Returns sidebar volume sections ordered according to `ui.volume_order`.
     *
     * @return list<array{group: string, labelKey: ?string, showCount: bool, volumes: list<VolumeConfig>}>
     */
    public function getVolumeSections(): array
    {
        $cacheKey = $this->profile . '|' . ($this->volume ?? '');
        if ($this->cachedVolumeSections !== null && $this->cachedVolumeSectionsKey === $cacheKey) {
            return $this->cachedVolumeSections;
        }

        $order = $this->getVolumeOrder();
        if ($order === 'configured') {
            $profile = $this->getProfileConfig();
            $all = array_values(array_filter(
                $this->volumeRegistry->getVolumesForProfile($profile),
                fn (VolumeConfig $v): bool => $this->isVolumeViewGranted($profile, $v->name),
            ));

            $sections = $all !== [] ? [[
                'group' => 'configured',
                'labelKey' => null,
                'showCount' => false,
                'volumes' => $all,
            ]] : [];
            $this->cachedVolumeSectionsKey = $cacheKey;

            return $this->cachedVolumeSections = $sections;
        }

        $grouped = $this->getGroupedVolumes();
        $localSection = $grouped['local'] !== [] ? [
            'group' => 'local',
            'labelKey' => 'volumes.local',
            'showCount' => false,
            'volumes' => $grouped['local'],
        ] : null;
        $networkSection = $grouped['network'] !== [] ? [
            'group' => 'network',
            'labelKey' => 'volumes.network',
            'showCount' => true,
            'volumes' => $grouped['network'],
        ] : null;

        $ordered = $order === 'network_first'
            ? [$networkSection, $localSection]
            : [$localSection, $networkSection];

        $this->cachedVolumeSectionsKey = $cacheKey;

        return $this->cachedVolumeSections = array_values(array_filter($ordered, static fn (?array $section): bool => $section !== null));
    }

    /**
     * Returns all profile volumes in the exact display order matching `ui.volume_order`.
     *
     * @return list<VolumeConfig>
     */
    public function getOrderedVolumes(): array
    {
        $cacheKey = $this->profile . '|' . ($this->volume ?? '');
        if ($this->cachedOrderedVolumes !== null && $this->cachedOrderedVolumesKey === $cacheKey) {
            return $this->cachedOrderedVolumes;
        }

        $list = [];
        foreach ($this->getVolumeSections() as $section) {
            foreach ($section['volumes'] as $volume) {
                $list[] = $volume;
            }
        }

        $this->cachedOrderedVolumesKey = $cacheKey;

        return $this->cachedOrderedVolumes = $list;
    }

    public function getInitialStorageError(): ?string
    {
        return $this->initialStorageError;
    }

    public function getListing(): DirectoryListing
    {
        if ($this->cachedListing === null) {
            $profile = $this->getProfileConfig();
            if ($this->page === 1 && trim($this->search) === '' && $this->sortBy === $profile->sortBy && $this->sortDirection === $profile->sortDirection) {
                $full = $this->getFullInitialDirectoryListing();
                $safePerPage = max(1, $this->perPage);
                if (!$full->serverPaginated) {
                    $matched = $this->filterListingItemsByType($full->items, $this->typeFilter);
                    $total = count($matched);
                    $slice = array_slice($matched, 0, $safePerPage);
                    $totalPages = max(1, (int) ceil($total / $safePerPage));
                    $this->cachedListing = new DirectoryListing(
                        items: $slice,
                        total: $total,
                        page: 1,
                        perPage: $safePerPage,
                        totalPages: $totalPages,
                        fromCache: $full->fromCache,
                        durationMs: $full->durationMs,
                    );
                } else {
                    $this->cachedListing = $full;
                }
            } else {
                try {
                    $this->cachedListing = $this->directoryLister->list(
                        profile: $profile,
                        volumeName: $this->volume,
                        path: $this->path,
                        page: $this->page,
                        perPage: $this->perPage,
                        typeFilter: $this->typeFilter,
                        search: $this->search,
                        sortBy: $this->sortBy,
                        sortDirection: $this->sortDirection,
                    );
                } catch (FileManagerException $e) {
                    throw $e;
                } catch (FilesystemException|RuntimeException $e) {
                    $this->recordInitialStorageError($e, 'ssr_list');
                    $this->cachedListing = new DirectoryListing(
                        items: [],
                        total: 0,
                        page: 1,
                        perPage: max(1, $this->perPage),
                        totalPages: 1,
                        fromCache: false,
                        durationMs: 0.0,
                    );
                }
            }
        }

        return $this->cachedListing;
    }

    /**
     * @param list<FolderItem|FileItem> $items
     *
     * @return list<FolderItem|FileItem>
     */
    private function filterListingItemsByType(array $items, string $typeFilter): array
    {
        $type = strtolower(trim($typeFilter));
        if ($type === '' || $type === 'all') {
            return $items;
        }

        $filtered = [];
        foreach ($items as $item) {
            if ($item instanceof FolderItem) {
                if ($type === 'folder') {
                    $filtered[] = $item;
                }
                continue;
            }
            if ($type !== 'folder' && $item->category === $type) {
                $filtered[] = $item;
            }
        }

        return $filtered;
    }

    public function isInitialServerPaginated(): bool
    {
        return $this->getFullInitialDirectoryListing()->serverPaginated;
    }

    public function getInitialTotalCount(): int
    {
        return $this->getListing()->total;
    }

    /**
     * Compact SSR item payload omitting redundant download/thumb URLs and formatted size strings;
     * reconstructed in O(n) on the client via `expandCompactItems()` using `getInitialUrlBasesJson()`.
     *
     * @return list<array<string, mixed>>
     */
    public function getInitialCompactItemsJson(): array
    {
        $sourceItems = $this->resolveInitialSourceItems();
        if ($sourceItems === []) {
            return [];
        }

        if (!$this->hasInitialFileItems($sourceItems)) {
            // Folder-only directories need zero download/thumb URL bases; emit explicit `path` and skip UrlGenerator probes.
            $items = [];
            foreach ($sourceItems as $item) {
                if (!$item instanceof FolderItem) {
                    continue;
                }
                $row = [
                    'kind' => 'folder',
                    'name' => $item->name,
                    'path' => $item->path,
                    'lastModified' => $item->lastModified,
                ];
                if ($item->metadata->color !== null) {
                    $row['color'] = $item->metadata->color;
                }
                if ($item->metadata->icon !== null) {
                    $row['icon'] = $item->metadata->icon;
                }
                if ($item->metadata->pinned) {
                    $row['pinned'] = true;
                }
                if ($item->itemCount !== null) {
                    $row['itemCount'] = $item->itemCount;
                }
                $items[] = $row;
            }

            return $items;
        }

        $hasImages = $this->hasInitialImageItems($sourceItems);
        $urlBases = $this->resolveInitialUrlBases($hasImages);
        if ($urlBases['download'] === null || ($hasImages && $urlBases['thumb'] === null)) {
            return $this->getInitialItemsJson();
        }

        $items = [];
        $baseDir = is_string($urlBases['dir']) ? $urlBases['dir'] : '';
        $encodedDirPrefix = $baseDir !== ''
            ? implode('/', array_map('rawurlencode', explode('/', ltrim($baseDir, '/'))))
            : '';
        $publicPrefix = is_string($urlBases['publicPrefix']) && $urlBases['publicPrefix'] !== '' ? $urlBases['publicPrefix'] : null;

        foreach ($sourceItems as $item) {
            $expectedPath = $baseDir !== '' ? $baseDir . '/' . $item->name : $item->name;
            if ($item instanceof FolderItem) {
                $row = [
                    'kind' => 'folder',
                    'name' => $item->name,
                    'lastModified' => $item->lastModified,
                ];
                if ($item->path !== $expectedPath) {
                    $row['path'] = $item->path;
                }
                if ($item->metadata->color !== null) {
                    $row['color'] = $item->metadata->color;
                }
                if ($item->metadata->icon !== null) {
                    $row['icon'] = $item->metadata->icon;
                }
                if ($item->metadata->pinned) {
                    $row['pinned'] = true;
                }
                if ($item->itemCount !== null) {
                    $row['itemCount'] = $item->itemCount;
                }
                $items[] = $row;
                continue;
            }

            $row = [
                'name' => $item->name,
                'size' => $item->size,
                'lastModified' => $item->lastModified,
            ];
            $derivedExt = PathNormalizer::extensionUtf8($item->name);
            if ($item->extension !== $derivedExt) {
                $row['extension'] = $item->extension;
            }
            if ($item->category !== DirectoryLister::detectCategoryForExtension($item->extension)) {
                $row['category'] = $item->category;
            }
            if ($item->path !== $expectedPath) {
                $row['path'] = $item->path;
            }
            if ($item->createdAt !== null && $item->createdAt !== $item->lastModified) {
                $row['createdAt'] = $item->createdAt;
            }
            if ($item->publicUrl !== null) {
                $expectedPublicUrl = null;
                if ($publicPrefix !== null) {
                    $encodedPath = ($item->path === $expectedPath)
                        ? ($encodedDirPrefix !== '' ? $encodedDirPrefix . '/' . rawurlencode($item->name) : rawurlencode($item->name))
                        : implode('/', array_map('rawurlencode', explode('/', ltrim($item->path, '/'))));
                    $expectedPublicUrl = $publicPrefix . '/' . $encodedPath;
                }
                if ($expectedPublicUrl === null || $item->publicUrl !== $expectedPublicUrl) {
                    $row['url'] = $item->publicUrl;
                }
            }
            $metaArr = $item->metadata?->toFileMetaArray();
            if ($metaArr !== null) {
                $row['meta'] = $metaArr;
            }
            $items[] = $row;
        }

        return $items;
    }

    /** @var array{download: ?string, thumb: ?string, dir: string, publicPrefix: ?string}|null */
    private ?array $cachedInitialUrlBasesNoThumb = null;

    /**
     * @return array{download: ?string, thumb: ?string, dir: string, publicPrefix: ?string}
     */
    public function getInitialUrlBasesJson(): array
    {
        return $this->resolveInitialUrlBases(true);
    }

    /**
     * @return array{download: ?string, thumb: ?string, dir: string, publicPrefix: ?string}
     */
    private function resolveInitialUrlBases(bool $needThumb): array
    {
        if ($this->cachedInitialUrlBases !== null) {
            return $this->cachedInitialUrlBases;
        }
        if (!$needThumb && $this->cachedInitialUrlBasesNoThumb !== null) {
            return $this->cachedInitialUrlBasesNoThumb;
        }

        $activeVol = $this->getActiveVolume();
        $publicPrefix = (!$activeVol->private && is_string($activeVol->urlPrefix) && trim($activeVol->urlPrefix) !== '')
            ? rtrim(trim($activeVol->urlPrefix), '/')
            : null;
        $download = $this->cachedInitialUrlBasesNoThumb !== null
            ? $this->cachedInitialUrlBasesNoThumb['download']
            : $this->probeStaticQueryRouteBase('liveux_file_manager_download');

        if (!$needThumb) {
            return $this->cachedInitialUrlBasesNoThumb = [
                'download' => $download,
                'thumb' => null,
                'dir' => $this->path,
                'publicPrefix' => $publicPrefix,
            ];
        }

        return $this->cachedInitialUrlBases = [
            'download' => $download,
            'thumb' => $this->probeStaticQueryRouteBase('liveux_file_manager_thumb'),
            'dir' => $this->path,
            'publicPrefix' => $publicPrefix,
        ];
    }

    /**
     * Trimmed initial URL bases omitting empty `dir`, null `publicPrefix`, and unused `thumb` for smaller SSR HTML.
     *
     * @return array<string, string|bool|null>
     */
    public function getCompactInitialUrlBasesJson(): array
    {
        $hasImages = $this->hasInitialImageItems($this->resolveInitialSourceItems());
        $bases = $this->resolveInitialUrlBases($hasImages);
        $compact = [
            'download' => $bases['download'],
        ];
        if ($hasImages && $bases['thumb'] !== null) {
            $compact['thumb'] = $bases['thumb'];
        }
        if ($bases['dir'] !== '') {
            $compact['dir'] = $bases['dir'];
        }
        if ($bases['publicPrefix'] !== null) {
            $compact['publicPrefix'] = $bases['publicPrefix'];
        }
        if (!$this->getActiveVolume()->isLocalFilesystem()) {
            $compact['noCreatedAt'] = true;
        }

        return $compact;
    }

    /**
     * Emits `initial-url-bases-value` only when compact item reconstruction actually uses it
     * (skips probing UrlGenerator and saves ~185 B HTML on empty or folder-only directories).
     */
    public function shouldEmitInitialUrlBases(): bool
    {
        $sourceItems = $this->resolveInitialSourceItems();
        if (!$this->hasInitialFileItems($sourceItems)) {
            return false;
        }

        $hasImages = $this->hasInitialImageItems($sourceItems);
        $bases = $this->resolveInitialUrlBases($hasImages);

        return $bases['download'] !== null && (!$hasImages || $bases['thumb'] !== null);
    }

    /**
     * @param list<FileItem|FolderItem> $sourceItems
     */
    private function hasInitialImageItems(array $sourceItems): bool
    {
        if ($this->cachedHasInitialImageItems !== null) {
            return $this->cachedHasInitialImageItems;
        }

        foreach ($sourceItems as $item) {
            if ($item instanceof FileItem && $item->isImage()) {
                return $this->cachedHasInitialImageItems = true;
            }
        }

        return $this->cachedHasInitialImageItems = false;
    }

    /**
     * @return list<FileItem|FolderItem>
     */
    private function resolveInitialSourceItems(): array
    {
        if ($this->cachedInitialSourceItems !== null) {
            return $this->cachedInitialSourceItems;
        }

        $vol = $this->volume ?? $this->getActiveVolume()->name;
        $fullListing = $this->getFullInitialDirectoryListing($vol);

        return $this->cachedInitialSourceItems = $fullListing->serverPaginated
            ? $this->getListing()->items
            : $fullListing->items;
    }

    /**
     * @param list<FileItem|FolderItem> $sourceItems
     */
    private function hasInitialFileItems(array $sourceItems): bool
    {
        if ($this->cachedHasInitialFileItems !== null) {
            return $this->cachedHasInitialFileItems;
        }

        foreach ($sourceItems as $item) {
            if ($item instanceof FileItem) {
                return $this->cachedHasInitialFileItems = true;
            }
        }

        return $this->cachedHasInitialFileItems = false;
    }

    /**
     * Elides the 55-entry default `upload_deny` array from SSR HTML (mirrored in `upload_engine_module.js`),
     * emitting it only when customized in bundle/profile configuration.
     */
    public function shouldEmitUploadDeny(): bool
    {
        $deny = $this->getProfileConfig()->uploadDeny;

        return $deny !== Configuration::DEFAULT_UPLOAD_DENY;
    }

    /**
     * Returns the cacheable `/api/i18n` URL for lazy secondary translation hydration,
     * or null when the route is not mounted (falling back to full inline `getI18nJson()`).
     */
    public function getI18nUrl(): ?string
    {
        try {
            $url = $this->urlGenerator->generate('liveux_file_manager_api_i18n', [
                'locale' => $this->getResolvedLocale(),
                'v' => FileManagerBundle::VERSION,
            ]);

            return $url !== '' ? $url : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Initial listing serialized for instant 0ms client-side view toggles (grid/list, thumbnails).
     * Automatically bounds SSR JSON to the first page when the directory exceeds HYBRID_CLIENT_THRESHOLD.
     *
     * @return list<array<string, mixed>>
     */
    public function getInitialItemsJson(): array
    {
        $items = [];
        $vol = $this->volume ?? $this->getActiveVolume()->name;
        $fullListing = $this->getFullInitialDirectoryListing($vol);
        $sourceItems = $fullListing->serverPaginated
            ? $this->getListing()->items
            : $fullListing->items;
        $urlBases = $this->getInitialUrlBasesJson();
        $downloadBase = $urlBases['download'];
        $thumbBase = $urlBases['thumb'];

        foreach ($sourceItems as $item) {
            if ($item instanceof FolderItem) {
                $items[] = [
                    'kind' => 'folder',
                    'name' => $item->name,
                    'path' => $item->path,
                    'color' => $item->metadata->color,
                    'icon' => $item->metadata->icon,
                    'pinned' => $item->metadata->pinned,
                    'lastModified' => $item->lastModified,
                    'itemCount' => $item->itemCount,
                ];
                continue;
            }

            $inlineUrl = $item->publicUrl ?? ($downloadBase !== null
                ? $downloadBase . '?' . http_build_query([
                    'profile' => $this->profile,
                    'volume' => $vol,
                    'path' => $item->path,
                    'inline' => 1,
                ], '', '&', PHP_QUERY_RFC3986)
                : $this->urlGenerator->generate('liveux_file_manager_download', [
                    'profile' => $this->profile,
                    'volume' => $vol,
                    'path' => $item->path,
                    'inline' => 1,
                ]));

            $downloadUrl = $downloadBase !== null
                ? $downloadBase . '?' . http_build_query([
                    'profile' => $this->profile,
                    'volume' => $vol,
                    'path' => $item->path,
                ], '', '&', PHP_QUERY_RFC3986)
                : $this->urlGenerator->generate('liveux_file_manager_download', [
                    'profile' => $this->profile,
                    'volume' => $vol,
                    'path' => $item->path,
                ]);

            $thumbUrl = null;
            if ($item->isImage()) {
                $thumbUrl = $thumbBase !== null
                    ? $thumbBase . '?' . http_build_query([
                        'profile' => $this->profile,
                        'volume' => $vol,
                        'path' => $item->path,
                        'v' => $item->lastModified,
                    ], '', '&', PHP_QUERY_RFC3986)
                    : $this->urlGenerator->generate('liveux_file_manager_thumb', [
                        'profile' => $this->profile,
                        'volume' => $vol,
                        'path' => $item->path,
                        'v' => $item->lastModified,
                    ]);
            }

            $items[] = [
                'kind' => 'file',
                'name' => $item->name,
                'path' => $item->path,
                'size' => $item->size,
                'sizeFormatted' => $item->formatSize(),
                'extension' => $item->extension,
                'category' => $item->category,
                'lastModified' => $item->lastModified,
                'createdAt' => $item->createdAt,
                'isImage' => $item->isImage(),
                'url' => $inlineUrl,
                'downloadUrl' => $downloadUrl,
                'thumbUrl' => $thumbUrl,
                'meta' => $item->metadata?->toFileMetaArray(),
            ];
        }

        return $items;
    }

    private function buildUrlGeneratorContextKey(): ?string
    {
        $ctx = $this->urlGenerator->getContext();
        $params = $ctx->getParameters();
        $paramsKey = '';
        if ($params !== []) {
            ksort($params);
            $encoded = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($encoded)) {
                return null;
            }
            $paramsKey = $encoded;
        }

        return $ctx->getScheme() . '|' . $ctx->getHost() . '|' . $ctx->getHttpPort() . '|' . $ctx->getHttpsPort() . '|' . $ctx->getBaseUrl() . '|' . $paramsKey;
    }

    private function resolveBundleRouteUrl(string $routeName): string
    {
        $ctxKey = $this->buildUrlGeneratorContextKey();
        if ($ctxKey === null) {
            return $this->urlGenerator->generate($routeName);
        }

        self::$bundleRouteCache ??= new WeakMap();
        $byGenerator = self::$bundleRouteCache[$this->urlGenerator] ?? [];
        if (isset($byGenerator[$ctxKey][$routeName])) {
            return $byGenerator[$ctxKey][$routeName];
        }

        $url = $this->urlGenerator->generate($routeName);
        if (count($byGenerator) >= 16 && !isset($byGenerator[$ctxKey])) {
            $byGenerator = [];
        }
        $byGenerator[$ctxKey][$routeName] = $url;
        self::$bundleRouteCache[$this->urlGenerator] = $byGenerator;

        return $url;
    }

    /**
     * Computes `list` plus only those sibling API URLs whose generated route diverges from
     * `{apiPrefix}/{canonicalSuffix}`, cached across renders per UrlGeneratorInterface + RequestContext.
     *
     * @return array{list: string, apiPrefix: string, overrides: array<string, string>}
     */
    public function getApiUrlsForTemplate(
        bool $needTree,
        bool $needTrash,
        bool $needUpload,
        bool $needPresign,
        bool $needImageEdit,
        bool $needZip,
    ): array {
        $listUrl = $this->resolveBundleRouteUrl('liveux_file_manager_api_list');
        $apiPrefix = str_ends_with($listUrl, '/api/list') ? substr($listUrl, 0, -9) : '';
        $overrides = [];

        $candidates = [
            'preview-text' => ['liveux_file_manager_api_preview_text', '/api/preview-text', true],
            'action' => ['liveux_file_manager_api_action', '/api/action', true],
            'tree' => ['liveux_file_manager_api_tree', '/api/tree', $needTree],
            'trash' => ['liveux_file_manager_api_trash', '/api/trash', $needTrash],
            'upload' => ['liveux_file_manager_upload', '/upload', $needUpload],
            'presign' => ['liveux_file_manager_upload_presign', '/upload/presign', $needUpload && $needPresign],
            'presign-complete' => ['liveux_file_manager_upload_presign_complete', '/upload/presign/complete', $needUpload && $needPresign],
            'presign-abort' => ['liveux_file_manager_upload_presign_abort', '/upload/presign/abort', $needUpload && $needPresign],
            'image-edit' => ['liveux_file_manager_image_edit', '/image-edit', $needImageEdit],
            'zip' => ['liveux_file_manager_zip', '/zip', $needZip],
        ];

        foreach ($candidates as $attrKey => [$routeName, $suffix, $needed]) {
            if (!$needed) {
                continue;
            }
            $url = $this->resolveBundleRouteUrl($routeName);
            if ($apiPrefix === '' || $url !== ($apiPrefix . $suffix)) {
                $overrides[$attrKey] = $url;
            }
        }

        return [
            'list' => $listUrl,
            'apiPrefix' => $apiPrefix,
            'overrides' => $overrides,
        ];
    }

    private function probeStaticQueryRouteBase(string $routeName): ?string
    {
        $ctxKey = $this->buildUrlGeneratorContextKey();
        $byGenerator = [];
        if ($ctxKey !== null) {
            self::$staticQueryRouteBaseCache ??= new WeakMap();
            $byGenerator = self::$staticQueryRouteBaseCache[$this->urlGenerator] ?? [];
            if (isset($byGenerator[$ctxKey]) && array_key_exists($routeName, $byGenerator[$ctxKey])) {
                return $byGenerator[$ctxKey][$routeName];
            }
        }

        $result = null;
        try {
            $base = $this->urlGenerator->generate($routeName);
            if ($base !== '' && !str_contains($base, '?')) {
                $probe = $this->urlGenerator->generate($routeName, [
                    'profile' => '__p__',
                    'volume' => '__v__',
                    'path' => '__k__',
                ]);
                if ($probe === ($base . '?profile=__p__&volume=__v__&path=__k__')) {
                    $result = $base;
                }
            }
        } catch (Throwable) {
            $result = null;
        }

        if ($ctxKey !== null) {
            if (count($byGenerator) >= 16 && !isset($byGenerator[$ctxKey])) {
                $byGenerator = [];
            }
            $byGenerator[$ctxKey][$routeName] = $result;
            self::$staticQueryRouteBaseCache[$this->urlGenerator] = $byGenerator;
        }

        return $result;
    }

    public function getInstanceId(): int
    {
        return $this->instanceId ??= ++self::$instanceCounter;
    }

    public function getCsrfToken(): string
    {
        if (($this->getProfileConfig()->security['csrf_protection'] ?? true) !== true) {
            return '';
        }

        return $this->csrfValidator->getTokenValue();
    }

    /**
     * Returns the minimal direct-upload / per-volume upload limit payload for `Browser.html.twig`:
     * - When `direct_upload.enabled` is true AND at least one profile volume uses `AwsS3`, returns the full config.
     * - Otherwise, if any volume specifies a custom `upload_max_size`, returns only `['enabled' => false, 'volumeMaxSizes' => ...]`.
     * - Otherwise returns `null` so the attribute and 3 presign route probes are skipped completely.
     *
     * @return array<string, mixed>|null
     */
    public function getEffectiveDirectUploadPayload(): ?array
    {
        $cfg = $this->getDirectUploadConfig();
        $hasS3Volume = in_array('AwsS3', $cfg['volumeDrivers'], true);
        if ($cfg['enabled'] && $hasS3Volume) {
            return $cfg;
        }
        if ($cfg['volumeMaxSizes'] !== []) {
            return [
                'enabled' => false,
                'volumeMaxSizes' => $cfg['volumeMaxSizes'],
            ];
        }

        return null;
    }

    /**
     * @return array{enabled: bool, multipartEnabled: bool, minSize: int, maxSize: int, multipartThreshold: int, partSize: int, fallbackToServer: bool, volumeDrivers: array<string, string>, volumeMaxSizes: array<string, array{bytes: int, label: string}>, serverSideImages?: bool}
     */
    public function getDirectUploadConfig(): array
    {
        $profile = $this->getProfileConfig();
        $cfg = $profile->directUpload;
        $strictDedup = ($profile->duplicateDetection['enabled'] ?? false) === true
            && in_array((string) ($profile->duplicateDetection['policy'] ?? 'warn'), ['reject', 'reuse'], true);
        $serverSideImages = $this->requiresServerSideImagePipeline($profile);
        $imageOnlyAllow = $profile->uploadAllow !== []
            && array_reduce(
                $profile->uploadAllow,
                static fn (bool $carry, string $pattern): bool => $carry && str_starts_with(strtolower(trim($pattern)), 'image/'),
                true,
            );
        $enabled = !$strictDedup && !($serverSideImages && $imageOnlyAllow) && ($cfg['enabled'] ?? false) === true;
        $multipartEnabled = ($cfg['multipart_enabled'] ?? true) === true;
        $minSize = max(0, ByteSizeParser::parse((string) ($cfg['min_size'] ?? '5M')));
        $rawMax = ByteSizeParser::parse((string) ($cfg['max_size'] ?? '5G'));
        $maxSize = $rawMax > 0 ? $rawMax : 5368709120;
        $rawThreshold = ByteSizeParser::parse((string) ($cfg['multipart_threshold'] ?? '20M'));
        $multipartThreshold = max(5242880, $rawThreshold > 0 ? $rawThreshold : 20971520);
        $rawPart = ByteSizeParser::parse((string) ($cfg['part_size'] ?? '10M'));
        $partSize = max(5242880, min(5368709120, $rawPart > 0 ? $rawPart : 10485760));
        $fallback = ($cfg['fallback_to_server'] ?? true) === true;

        $drivers = [];
        $volumeMaxSizes = [];
        foreach ($this->getOrderedVolumes() as $vol) {
            $drivers[$vol->name] = $vol->driver;
            if ($vol->uploadMaxSize !== null && trim($vol->uploadMaxSize) !== '') {
                $volBytes = ByteSizeParser::parse($vol->uploadMaxSize);
                if ($volBytes > 0) {
                    $volumeMaxSizes[$vol->name] = [
                        'bytes' => $volBytes,
                        'label' => trim($vol->uploadMaxSize),
                    ];
                }
            }
        }

        $result = [
            'enabled' => $enabled,
            'multipartEnabled' => $multipartEnabled,
            'minSize' => $minSize,
            'maxSize' => $maxSize,
            'multipartThreshold' => $multipartThreshold,
            'partSize' => $partSize,
            'fallbackToServer' => $fallback,
            'volumeDrivers' => $drivers,
            'volumeMaxSizes' => $volumeMaxSizes,
        ];
        if ($enabled && $serverSideImages) {
            $result['serverSideImages'] = true;
        }

        return $result;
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

    /**
     * @return array{name: string, defaultFolderColor: string, icons: array<string, string>, ui: array<string, string>, badges: array<string, string>, builtin?: string}
     */
    public function getIconSetJson(): array
    {
        if ($this->omitShared) {
            return [
                'name' => $this->getPublicIconSetName(),
                'defaultFolderColor' => '',
                'icons' => [],
                'ui' => [],
                'badges' => [],
            ];
        }

        $resolvedName = $this->getResolvedIconSet();
        if ($this->iconSetRegistry->isBuiltinSet($resolvedName)) {
            // Built-in sets are synthesized parametrically in JS with zero DOMParser overhead,
            // and only referenced built-in folder badge SVGs are read (avoiding 75-file cold reads).
            $badgeKeys = array_map('strval', array_keys($this->collectInitialFolderBadgeKeys(true)));

            return [
                'name' => $resolvedName,
                'defaultFolderColor' => $this->iconSetRegistry->getBuiltinDefaultFolderColor($resolvedName),
                'icons' => [],
                'ui' => [],
                'badges' => $this->iconSetRegistry->getBuiltinBadgeIcons($resolvedName, $badgeKeys),
                'builtin' => $resolvedName,
            ];
        }

        $payload = $this->iconSetRegistry->getIconSetPayload($resolvedName, true);
        // For custom directories, keep ONLY custom overrides (fallback built-in UI/badge SVGs load lazily in JS).
        $overrides = $this->iconSetRegistry->getCustomOverrideKeySets($resolvedName);
        $payload['ui'] = array_intersect_key($payload['ui'], $overrides['ui']);
        $initialBadges = $this->filterBuiltinBadgesForInitialView($payload['badges']);
        $customBadges = array_intersect_key($payload['badges'], $overrides['badges']);
        $payload['badges'] = $initialBadges + $customBadges;

        return $payload;
    }

    /**
     * Wraps `icons`, `ui`, and `badges` maps as `stdClass` objects for HTML JSON serialization so
     * numeric custom icon filenames (`0.svg`, `1.svg`) always encode as JSON objects `{}` rather than lists `[]`.
     *
     * @return array{name: string, defaultFolderColor: string, icons: object, ui: object, badges: object, builtin?: string}
     */
    public function getIconSetAttributeJson(): array
    {
        $payload = $this->getIconSetJson();
        $result = [
            'name' => $payload['name'],
            'defaultFolderColor' => $payload['defaultFolderColor'],
            'icons' => (object) $payload['icons'],
            'ui' => (object) $payload['ui'],
            'badges' => (object) $payload['badges'],
        ];
        if (isset($payload['builtin'])) {
            $result['builtin'] = $payload['builtin'];
        }

        return $result;
    }

    /**
     * Retains only built-in folder badge SVGs actually referenced in the initial directory/tree SSR view;
     * unused built-in badges load lazily on demand via `folder_badges_module.js`.
     *
     * @param array<string, string> $badges
     *
     * @return array<string, string>
     */
    private function filterBuiltinBadgesForInitialView(array $badges): array
    {
        if ($badges === []) {
            return [];
        }

        $usedKeys = $this->collectInitialFolderBadgeKeys(false);
        if ($usedKeys === []) {
            return [];
        }

        return array_intersect_key($badges, $usedKeys);
    }

    /**
     * Built-in icon sets synthesize folder & file SVGs parametrically in JS without DOMParser.
     * Elides `data-...-icon-set-value` (and skips reading all 72 SVGs on cold PHP workers)
     * whenever the active set is built-in and no initial folder carries a valid built-in badge icon.
     */
    public function shouldEmitIconSetJson(): bool
    {
        if ($this->omitShared) {
            return false;
        }

        $resolved = $this->getResolvedIconSet();
        if (!$this->iconSetRegistry->isBuiltinSet($resolved)) {
            return true;
        }

        return $this->collectInitialFolderBadgeKeys(true) !== [];
    }

    /**
     * Collects folder badge keys referenced across initial tree, full listing, and active sliced listing.
     *
     * @return array<string, true>
     */
    private function collectInitialFolderBadgeKeys(bool $onlyBuiltinKeys): array
    {
        if ($onlyBuiltinKeys && $this->cachedInitialFolderBadgeKeysBuiltin !== null) {
            return $this->cachedInitialFolderBadgeKeysBuiltin;
        }
        if (!$onlyBuiltinKeys && $this->cachedInitialFolderBadgeKeysAll !== null) {
            return $this->cachedInitialFolderBadgeKeysAll;
        }

        $usedKeys = [];
        if (is_array($this->cachedInitialTree)) {
            foreach ($this->cachedInitialTree as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $icon = $node['icon'] ?? null;
                if (is_string($icon) && $icon !== '') {
                    $usedKeys[$icon] = true;
                }
            }
        }
        if ($this->cachedFullListing !== null) {
            foreach ($this->cachedFullListing->items as $item) {
                if ($item instanceof FolderItem && is_string($item->metadata->icon) && $item->metadata->icon !== '') {
                    $usedKeys[$item->metadata->icon] = true;
                }
            }
        }
        if ($this->cachedListing !== null && $this->cachedListing !== $this->cachedFullListing) {
            foreach ($this->cachedListing->items as $item) {
                if ($item instanceof FolderItem && is_string($item->metadata->icon) && $item->metadata->icon !== '') {
                    $usedKeys[$item->metadata->icon] = true;
                }
            }
        }

        $this->cachedInitialFolderBadgeKeysAll = $usedKeys;
        if ($usedKeys !== []) {
            $allowed = array_fill_keys(IconSetRegistry::BADGE_ICON_KEYS, true);
            $this->cachedInitialFolderBadgeKeysBuiltin = array_intersect_key($usedKeys, $allowed);
        } else {
            $this->cachedInitialFolderBadgeKeysBuiltin = [];
        }

        return $onlyBuiltinKeys ? $this->cachedInitialFolderBadgeKeysBuiltin : $this->cachedInitialFolderBadgeKeysAll;
    }

    public function getResolvedIconSet(): string
    {
        $cacheKey = $this->profile . '|' . ($this->iconSet ?? '');
        if ($this->cachedResolvedIconSet !== null && $this->cachedResolvedIconSetKey === $cacheKey) {
            return $this->cachedResolvedIconSet;
        }

        if ($this->iconSet !== null && $this->iconSetRegistry->isBuiltinSet($this->iconSet)) {
            $this->cachedResolvedIconSetKey = $cacheKey;

            return $this->cachedResolvedIconSet = $this->iconSet;
        }

        $configured = (string) ($this->getProfileConfig()->ui['icon_set'] ?? 'classic');
        $resolved = trim($configured) !== '' ? trim($configured) : 'classic';
        $this->cachedResolvedIconSetKey = $cacheKey;

        return $this->cachedResolvedIconSet = $resolved;
    }

    /**
     * Public-safe identifier emitted into SSR HTML attributes so custom icon directories
     * never expose absolute server filesystem paths to clients.
     */
    public function getPublicIconSetName(): string
    {
        $resolved = $this->getResolvedIconSet();
        if ($this->iconSetRegistry->isBuiltinSet($resolved)) {
            return $resolved;
        }

        $trimmed = rtrim(str_replace('\\', '/', $resolved), '/');
        $base = PathNormalizer::basenameUtf8($trimmed);

        return 'custom:' . substr(md5($resolved), 0, 8) . ($base !== '' ? '-' . $base : '');
    }

    public function getResolvedColorScheme(): string
    {
        $raw = $this->getProfileConfig()->ui['color_scheme'] ?? 'auto';

        return is_string($raw) && in_array($raw, ['auto', 'light', 'dark'], true) ? $raw : 'auto';
    }

    public function getResolvedItemSizePx(): int
    {
        if ($this->cachedResolvedItemSizePx !== null) {
            return $this->cachedResolvedItemSizePx;
        }

        $raw = $this->getProfileConfig()->ui['item_size'] ?? 'md';
        if (is_int($raw)) {
            return $this->cachedResolvedItemSizePx = max(96, min(320, $raw));
        }

        $str = is_string($raw) ? strtolower(trim($raw)) : 'md';
        if (ctype_digit($str)) {
            return $this->cachedResolvedItemSizePx = max(96, min(320, (int) $str));
        }

        return $this->cachedResolvedItemSizePx = match ($str) {
            'xs' => 108,
            'sm' => 132,
            'lg' => 204,
            'xl' => 260,
            default => 158,
        };
    }

    public function getResolvedCardAspectRatio(): string
    {
        if ($this->cachedResolvedCardAspectRatio !== null) {
            return $this->cachedResolvedCardAspectRatio;
        }

        $raw = $this->getProfileConfig()->ui['card_aspect_ratio'] ?? '4/3';

        return $this->cachedResolvedCardAspectRatio = is_string($raw) && in_array($raw, ['1/1', '4/3', '16/9', '3/4'], true) ? $raw : '4/3';
    }

    public function getResolvedFolderStyle(): string
    {
        $raw = $this->getProfileConfig()->ui['folder_style'] ?? 'tile';

        return $raw === 'card' ? 'card' : 'tile';
    }

    /**
     * @return array{minWidth: ?int, minHeight: ?int, maxWidth: ?int, maxHeight: ?int, aspectRatio: ?string, aspectRatioTolerance: float, imageOptEnabled: bool}
     */
    public function getImageConstraintsJson(): array
    {
        $cfg = $this->getProfileConfig()->imageConstraints;
        $minW = is_int($cfg['min_width'] ?? null) && $cfg['min_width'] > 0 ? $cfg['min_width'] : null;
        $minH = is_int($cfg['min_height'] ?? null) && $cfg['min_height'] > 0 ? $cfg['min_height'] : null;
        $maxW = is_int($cfg['max_width'] ?? null) && $cfg['max_width'] > 0 ? $cfg['max_width'] : null;
        $maxH = is_int($cfg['max_height'] ?? null) && $cfg['max_height'] > 0 ? $cfg['max_height'] : null;
        $ratio = is_string($cfg['aspect_ratio'] ?? null) && trim($cfg['aspect_ratio']) !== '' ? trim($cfg['aspect_ratio']) : null;
        $tol = is_numeric($cfg['aspect_ratio_tolerance'] ?? null) ? max(0.0, min(0.5, (float) $cfg['aspect_ratio_tolerance'])) : 0.05;

        return [
            'minWidth' => $minW,
            'minHeight' => $minH,
            'maxWidth' => $maxW,
            'maxHeight' => $maxH,
            'aspectRatio' => $ratio,
            'aspectRatioTolerance' => $tol,
            'imageOptEnabled' => ($this->getProfileConfig()->imageOptimization['enabled'] ?? false) === true,
        ];
    }

    public function isBuiltinTheme(string $theme): bool
    {
        return FileManagerThemes::isBuiltin($theme);
    }

    public function getResolvedLocale(): string
    {
        $cacheKey = $this->profile . '|' . ($this->locale ?? '');
        if ($this->cachedResolvedLocale !== null && $this->cachedResolvedLocaleKey === $cacheKey) {
            return $this->cachedResolvedLocale;
        }

        $candidates = [
            $this->locale,
            $this->getProfileConfig()->locale,
            $this->translator?->getLocale(),
        ];

        $resolved = 'en';
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && MessageTranslator::isValidLocaleString($candidate)) {
                $resolved = trim($candidate);
                break;
            }
        }

        $this->cachedResolvedLocaleKey = $cacheKey;
        $this->cachedIsRtl = null;

        return $this->cachedResolvedLocale = $resolved;
    }

    public function getResolvedBcp47Locale(): string
    {
        return MessageTranslator::toBcp47($this->getResolvedLocale());
    }

    public function isRtl(): bool
    {
        $locale = $this->getResolvedLocale();

        return $this->cachedIsRtl ??= MessageTranslator::isRtlLocale($locale);
    }

    public function getResolvedTheme(): string
    {
        if ($this->theme !== null && FileManagerThemes::isSafeThemeToken($this->theme)) {
            return trim($this->theme);
        }

        return $this->getProfileConfig()->theme;
    }

    public function getBundleVersion(): string
    {
        return FileManagerBundle::VERSION;
    }

    public function getResolvedZIndex(): int
    {
        $raw = $this->getProfileConfig()->ui['z_index'] ?? 1050;

        return is_int($raw) && $raw >= 1 ? $raw : 1050;
    }

    public function getResolvedMobileDialogMode(): string
    {
        $raw = $this->getProfileConfig()->ui['mobile_dialog_mode'] ?? 'auto';

        return in_array($raw, ['auto', 'fullscreen', 'sheet'], true) ? $raw : 'auto';
    }

    public function getResolvedContextMenuSize(): string
    {
        $raw = $this->getProfileConfig()->ui['context_menu_size'] ?? 'compact';

        return in_array($raw, ['compact', 'normal', 'comfortable'], true) ? $raw : 'compact';
    }

    public function getFolderOpenOn(): string
    {
        return ($this->getProfileConfig()->ui['folder_open_on'] ?? 'dblclick') === 'click' ? 'click' : 'dblclick';
    }

    public function getThumbnailLazyLoad(): bool
    {
        return ($this->getProfileConfig()->thumbnail['lazy_load'] ?? true) === true;
    }

    public function getThumbnailFormatLabel(): string
    {
        $fmt = strtolower(trim((string) ($this->getProfileConfig()->thumbnail['format'] ?? 'webp')));

        return match ($fmt) {
            'jpg', 'jpeg' => 'JPEG',
            'png' => 'PNG',
            default => 'WebP',
        };
    }

    /**
     * @return list<int>
     */
    public function getPerPageOptions(): array
    {
        $cacheKey = $this->profile . '|' . $this->perPage;
        if ($this->cachedPerPageOptions !== null && $this->cachedPerPageOptionsKey === $cacheKey) {
            return $this->cachedPerPageOptions;
        }

        $raw = $this->getProfileConfig()->ui['per_page_options'] ?? [24, 48, 96];
        $options = [];

        if (is_array($raw)) {
            foreach ($raw as $value) {
                $intVal = is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
                if ($intVal >= 1 && $intVal <= 500) {
                    $options[$intVal] = $intVal;
                }
            }
        }

        if ($options === []) {
            $options = [24 => 24, 48 => 48, 96 => 96];
        }

        $options[$this->perPage] = $this->perPage;
        ksort($options);

        $this->cachedPerPageOptionsKey = $cacheKey;

        return $this->cachedPerPageOptions = array_values($options);
    }

    /**
     * Full translated key map passed once to Stimulus so JS renders zero hardcoded strings.
     *
     * @return array<string, string>
     */
    public function getI18nJson(): array
    {
        if ($this->omitShared) {
            return [];
        }

        $locale = $this->getResolvedLocale();
        $caps = $this->resolveI18nCapabilities($this->getCapabilities());
        $capMask = $this->buildI18nCapabilityMask($caps);
        $cacheKey = $this->profile . '|' . $locale . '|' . $capMask . '|' . $this->viewMode . '|' . $this->typeFilter;
        if ($this->cachedI18nJson !== null && $this->cachedI18nJsonKey === $cacheKey) {
            return $this->cachedI18nJson;
        }

        $activeKeys = $this->filterI18nKeysByCapabilities(self::ALL_JS_I18N_KEYS, $caps);
        $translator = $this->messageTranslator ?? new MessageTranslator($this->translator);
        $this->cachedI18nJsonKey = $cacheKey;

        return $this->cachedI18nJson = $translator->transMany($activeKeys, $locale);
    }

    /**
     * Batched static SSR chrome translations for base Twig partials (1 catalogue lookup vs ~58 filter calls).
     *
     * @return array<string, string>
     */
    public function getChromeLabels(): array
    {
        $locale = $this->getResolvedLocale();
        $cacheKey = $this->profile . '|' . $locale;
        if ($this->cachedChromeLabels !== null && $this->cachedChromeLabelsKey === $cacheKey) {
            return $this->cachedChromeLabels;
        }

        $translator = $this->messageTranslator ?? new MessageTranslator($this->translator);
        $this->cachedChromeLabelsKey = $cacheKey;

        return $this->cachedChromeLabels = $translator->transMany(self::CHROME_SSR_I18N_KEYS, $locale);
    }

    /**
     * Minimal first-paint i18n subset emitted inline when lazy `/api/i18n` hydration is available.
     *
     * @return array<string, string>
     */
    public function getCoreI18nJson(): array
    {
        if ($this->omitShared) {
            return [];
        }

        $locale = $this->getResolvedLocale();
        $caps = $this->resolveI18nCapabilities($this->getCapabilities());
        $capMask = $this->buildI18nCapabilityMask($caps);
        $ui = $this->getProfileConfig()->ui;
        $inspectorAlways = ($ui['inspector_mode'] ?? 'on_select') === 'always';
        $showPerfBadge = !empty($caps['showPerfBadge']);
        $listReachable = !empty($caps['showViewToggle']) || $this->viewMode === 'list';
        $inlineFooterActive = $this->mode === 'inline' && !empty($caps['showFooter']);
        $folderCardReachable = $this->getResolvedFolderStyle() === 'card';
        $cacheKey = $this->profile . '|' . ($this->volume ?? '') . '|' . $this->path . '|' . $locale . '|' . $capMask
            . '|' . $this->mode . '|' . $this->viewMode . '|' . $this->typeFilter
            . '|' . ($inspectorAlways ? '1' : '0') . ($showPerfBadge ? '1' : '0') . ($folderCardReachable ? '1' : '0');
        if ($this->cachedCoreI18nJson !== null && $this->cachedCoreI18nJsonKey === $cacheKey) {
            return $this->cachedCoreI18nJson;
        }

        $activeKeys = $this->filterI18nKeysByCapabilities(self::CORE_SSR_I18N_KEYS, $caps);
        $coreSkip = [];
        if ($this->mode === 'inline') {
            $coreSkip['footer.hint'] = true;
            $coreSkip['footer.selected_multi'] = true;
            $coreSkip['footer.selected_single'] = true;
            $coreSkip['footer.selected_folder'] = true;
        }
        if (!$inlineFooterActive) {
            $coreSkip['inspector.selected_count'] = true;
        }
        if (!$showPerfBadge) {
            $coreSkip['ui.cache_hit'] = true;
            $coreSkip['ui.cache_disk'] = true;
        }
        if (!$inspectorAlways) {
            $coreSkip['inspector.title'] = true;
            $coreSkip['inspector.empty'] = true;
        }
        if (!$listReachable) {
            $coreSkip['sort.field_name'] = true;
            $coreSkip['sort.field_size'] = true;
            $coreSkip['sort.field_date'] = true;
            $coreSkip['sort.field_type'] = true;
            if (!$folderCardReachable) {
                $coreSkip['empty.folder_label'] = true;
            }
        }
        if (empty($caps['showPagination'])) {
            $coreSkip['ui.key_enter'] = true;
        }
        if (empty($caps['showSearch']) && empty($caps['showTypeFilter']) && $this->typeFilter === 'all') {
            $coreSkip['actions.clear_filters'] = true;
            $coreSkip['empty.filtered'] = true;
        }
        if ($coreSkip !== []) {
            $activeKeys = array_values(array_filter(
                $activeKeys,
                static fn (string $k): bool => !isset($coreSkip[$k]),
            ));
        }

        $translator = $this->messageTranslator ?? new MessageTranslator($this->translator);

        $this->cachedCoreI18nJsonKey = $cacheKey;

        return $this->cachedCoreI18nJson = $translator->transMany($activeKeys, $locale);
    }

    /**
     * When Symfony Voter is enabled on a profile, a path-specific read-only denial at the initial
     * directory must NOT strip Voter-dynamic i18n groups (upload, editImage, editMetadata, share,
     * trash, aiEnrich) from the shared `profile|locale` browser cache used by `omitShared=1`.
     * Static profile-config disables (`permissions: { upload: false }`, `trash.enabled: false`, etc.)
     * still strip those groups cleanly.
     *
     * @param array<string, bool> $caps
     *
     * @return array<string, bool>
     */
    private function resolveI18nCapabilities(array $caps): array
    {
        $config = $this->getProfileConfig();
        if (!$config->isVoterEnabled()) {
            return $caps;
        }

        $canEverUpload = $config->getPermissionRule('upload') !== false;
        $metadataEnabled = $config->isMetadataEnabled();
        $canEverEditMetadata = $metadataEnabled && $config->getPermissionRule('edit_metadata') !== false;

        $caps['upload'] = ($caps['upload'] ?? false) || $canEverUpload;
        $caps['remoteImport'] = ($caps['remoteImport'] ?? false) || ($canEverUpload && (($config->security['allow_remote_url_import'] ?? false) === true));
        $caps['allowDropzoneUpload'] = ($caps['allowDropzoneUpload'] ?? false) || ($canEverUpload && (($config->ui['allow_dropzone_upload'] ?? true) === true));
        $caps['editImage'] = ($caps['editImage'] ?? false) || $canEverUpload;
        $caps['createFolder'] = ($caps['createFolder'] ?? false) || $config->getPermissionRule('create_folder') !== false;
        $caps['rename'] = ($caps['rename'] ?? false) || $config->getPermissionRule('rename') !== false;
        $caps['clone'] = ($caps['clone'] ?? false) || $config->getPermissionRule('clone') !== false;
        $caps['move'] = ($caps['move'] ?? false) || $config->getPermissionRule('move') !== false;
        $caps['copy'] = ($caps['copy'] ?? false) || $config->getPermissionRule('copy') !== false;
        $caps['delete'] = ($caps['delete'] ?? false) || $config->getPermissionRule('delete') !== false;
        $caps['download'] = ($caps['download'] ?? false) || $config->getPermissionRule('download') !== false;
        $caps['clearCache'] = ($caps['clearCache'] ?? false) || (
            $config->getPermissionRule('clear_cache') !== false
            && ((($config->cache['enabled'] ?? true) === true) || $config->isThumbnailEnabled())
        );
        $caps['downloadZip'] = ($caps['downloadZip'] ?? false) || ($this->isZipDownloadAvailableForProfile($config) && $config->getPermissionRule('download_zip') !== false);
        $caps['extractZip'] = ($caps['extractZip'] ?? false) || ($this->isZipExtractAvailableForProfile($config) && $config->getPermissionRule('extract_zip') !== false);
        $caps['editMetadata'] = ($caps['editMetadata'] ?? false) || $canEverEditMetadata;
        $caps['aiEnrich'] = ($caps['aiEnrich'] ?? false) || (
            $canEverEditMetadata
            && (($config->ai['enabled'] ?? false) === true)
            && ($this->getAiEnrichmentService()?->isAvailableForProfile($config) ?? false)
            && $config->getPermissionRule('ai_enrich') !== false
        );
        $caps['share'] = ($caps['share'] ?? false) || (
            (($config->share['enabled'] ?? true) === true)
            && ($this->getShareLinkService()?->isAvailableForProfile($config) ?? false)
            && $config->getPermissionRule('share') !== false
        );
        $caps['trashEnabled'] = ($caps['trashEnabled'] ?? false) || (
            $this->isTrashFeatureEnabled($config)
            && (
                $config->getPermissionRule('delete') !== false
                || $config->getPermissionRule('trash_restore') !== false
                || $config->getPermissionRule('trash_purge') !== false
            )
        );

        return $caps;
    }

    /**
     * @param array<string, mixed> $caps
     */
    private function buildI18nCapabilityMask(array $caps): string
    {
        $ui = $this->getProfileConfig()->ui;
        $flags = [
            !empty($caps['trashEnabled']) ? '1' : '0',
            !empty($caps['showQuota']) ? '1' : '0',
            !empty($caps['showQuotaDetails']) ? '1' : '0',
            !empty($caps['aiEnrich']) ? '1' : '0',
            !empty($caps['share']) ? '1' : '0',
            !empty($caps['editImage']) ? '1' : '0',
            !empty($caps['upload']) ? '1' : '0',
            !empty($caps['remoteImport']) ? '1' : '0',
            !empty($caps['allowDropzoneUpload']) ? '1' : '0',
            !empty($caps['usageGuard']) ? '1' : '0',
            !empty($caps['editMetadata']) ? '1' : '0',
            !empty($caps['showSettingsButton']) ? '1' : '0',
            !empty($caps['clearCache']) ? '1' : '0',
            !empty($caps['downloadZip']) ? '1' : '0',
            !empty($caps['extractZip']) ? '1' : '0',
            !empty($caps['createFolder']) ? '1' : '0',
            !empty($caps['move']) || !empty($caps['copy']) ? '1' : '0',
            !empty($caps['delete']) ? '1' : '0',
            !empty($caps['clone']) ? '1' : '0',
            !empty($caps['rename']) ? '1' : '0',
            !empty($caps['download']) ? '1' : '0',
            !empty($caps['showSort']) ? '1' : '0',
            !empty($caps['showViewToggle']) ? '1' : '0',
            $this->viewMode === 'list' ? '1' : '0',
            !empty($caps['showPagination']) ? '1' : '0',
            !empty($caps['showPerPageSelector']) ? '1' : '0',
            !empty($caps['showFooter']) ? '1' : '0',
            $this->mode === 'inline' ? '1' : '0',
            !empty($caps['showSearch']) ? '1' : '0',
            !empty($caps['showFolderTree']) ? '1' : '0',
            !empty($caps['showRefreshButton']) ? '1' : '0',
            !empty($caps['showFullscreenButton']) ? '1' : '0',
            ($ui['inspector_mode'] ?? 'on_select') === 'hidden' ? '0' : '1',
            ($ui['keyboard_shortcuts'] ?? true) ? '1' : '0',
            ($ui['remember_last_dir'] ?? true) ? '1' : '0',
            ($this->getProfileConfig()->directUpload['enabled'] ?? false) === true ? '1' : '0',
            $this->hasAnyImageConstraintBound() ? '1' : '0',
            ($this->getProfileConfig()->chunkUpload['enabled'] ?? true) === true ? '1' : '0',
            ($ui['confirm_move'] ?? true) === true ? '1' : '0',
            !empty($caps['confirmDelete']) ? '1' : '0',
        ];

        return implode('', $flags);
    }

    private function hasAnyImageConstraintBound(): bool
    {
        $c = $this->getProfileConfig()->imageConstraints;

        return ($c['min_width'] ?? null) !== null
            || ($c['min_height'] ?? null) !== null
            || ($c['max_width'] ?? null) !== null
            || ($c['max_height'] ?? null) !== null
            || ($c['aspect_ratio'] ?? null) !== null;
    }

    /**
     * Strips capability-disabled translation groups from the SSR JSON payload so read-only
     * and minimal profiles never serialize unused editor/upload/trash/share/AI/quota strings.
     *
     * @param list<string>         $keys
     * @param array<string, mixed> $caps
     *
     * @return list<string>
     */
    private function filterI18nKeysByCapabilities(array $keys, array $caps): array
    {
        $disabledPrefixes = [];
        $disabledExact = [];

        $this->collectWriteI18nExclusions($caps, $disabledPrefixes, $disabledExact);
        $this->collectUiI18nExclusions($caps, $disabledPrefixes, $disabledExact);

        if ($disabledPrefixes === [] && $disabledExact === []) {
            return $keys;
        }

        $filtered = [];
        foreach ($keys as $key) {
            if (isset($disabledExact[$key])) {
                continue;
            }
            $skip = false;
            foreach ($disabledPrefixes as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    $skip = true;
                    break;
                }
            }
            if (!$skip) {
                $filtered[] = $key;
            }
        }

        return $filtered;
    }

    /**
     * @param array<string, mixed> $caps
     * @param list<string>         $disabledPrefixes
     * @param array<string, true>  $disabledExact
     */
    private function collectWriteI18nExclusions(array $caps, array &$disabledPrefixes, array &$disabledExact): void
    {
        if (empty($caps['trashEnabled'])) {
            $disabledPrefixes[] = 'trash.';
            foreach (['actions.restore', 'actions.delete_permanent', 'actions.empty_trash', 'errors.load_trash', 'shortcuts.toggle_trash'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['aiEnrich'])) {
            $disabledExact['actions.ai_suggest'] = true;
            $disabledExact['actions.ai_generating'] = true;
        }
        if (empty($caps['share'])) {
            $disabledPrefixes[] = 'modals.share_';
            $disabledExact['actions.share_link'] = true;
            $disabledExact['shortcuts.share_link'] = true;
        }
        if (empty($caps['editImage'])) {
            foreach ([
                'actions.edit_image', 'modals.edit_image_title', 'modals.rotate_left', 'modals.rotate_right',
                'modals.flip_h', 'modals.flip_v', 'modals.crop_free', 'modals.crop_hint', 'modals.crop_reset',
                'modals.resize_width', 'modals.resize_height', 'modals.output_format', 'modals.output_quality',
                'modals.save_copy', 'modals.save_overwrite', 'errors.overwrite_format_mismatch', 'shortcuts.edit_image',
            ] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['upload'])) {
            $disabledPrefixes[] = 'modals.upload_';
            $disabledPrefixes[] = 'modals.cancel_upload_';
            $disabledPrefixes[] = 'errors.upload_';
            $disabledPrefixes[] = 'errors.image_';
            foreach ([
                'actions.upload', 'actions.upload_here', 'actions.upload_to_folder', 'actions.import_url',
                'actions.browse_files', 'actions.retry', 'actions.pause', 'actions.resume', 'actions.pause_all',
                'actions.cancel_all', 'actions.confirm_cancel_upload', 'actions.keep_uploading',
                'modals.tab_device', 'modals.tab_url', 'modals.url_placeholder', 'modals.url_hint',
                'messages.upload_paused', 'errors.cloud_cors_failed', 'errors.file_too_large',
                'errors.file_type_denied', 'errors.folder_drop_truncated', 'shortcuts.upload', 'shortcuts.paste_upload',
            ] as $k) {
                $disabledExact[$k] = true;
            }
        } elseif (empty($caps['remoteImport'])) {
            foreach (['actions.import_url', 'modals.tab_device', 'modals.tab_url', 'modals.url_placeholder', 'modals.url_hint'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['usageGuard'])) {
            $disabledPrefixes[] = 'modals.usage_';
            $disabledExact['modals.delete_anyway'] = true;
        }
        if (empty($caps['editMetadata'])) {
            $disabledPrefixes[] = 'modals.meta_';
            $disabledPrefixes[] = 'modals.focal_point';
            $disabledPrefixes[] = 'colors.';
            $disabledPrefixes[] = 'modals.color_';
            $disabledPrefixes[] = 'modals.folder_icon_';
            foreach (['actions.edit_metadata', 'actions.edit_image_metadata', 'actions.customize', 'modals.file_meta_title', 'shortcuts.metadata'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['downloadZip'])) {
            $disabledExact['actions.download_zip'] = true;
            $disabledExact['errors.zip_failed'] = true;
        }
        if (empty($caps['extractZip'])) {
            $disabledExact['actions.extract_zip'] = true;
        }
        if (empty($caps['createFolder'])) {
            foreach (['actions.new_folder', 'actions.new_subfolder', 'modals.folder_name', 'ui.new_folder_placeholder', 'shortcuts.new_folder'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['move']) && empty($caps['copy'])) {
            foreach ([
                'actions.move', 'actions.move_verb', 'actions.copy_verb', 'actions.cut', 'actions.paste',
                'actions.paste_into_folder', 'modals.move_confirm_title', 'modals.move_confirm_message',
                'modals.copy_confirm_message', 'messages.clipboard_copied', 'messages.clipboard_cut',
                'shortcuts.move', 'shortcuts.clipboard',
            ] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['delete'])) {
            foreach (['actions.delete', 'modals.delete_title', 'modals.delete_single', 'modals.delete_multi', 'shortcuts.delete'] as $k) {
                $disabledExact[$k] = true;
            }
        } elseif (empty($caps['confirmDelete']) && empty($caps['usageGuard'])) {
            foreach (['modals.delete_title', 'modals.delete_single', 'modals.delete_multi'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['clone'])) {
            foreach (['actions.clone', 'modals.clone_title', 'modals.clone_name', 'modals.clone_default_name', 'shortcuts.duplicate'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['rename'])) {
            foreach (['actions.rename', 'modals.new_name', 'shortcuts.rename'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['download'])) {
            foreach (['actions.download', 'actions.copy_url', 'shortcuts.copy_url'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['download']) && empty($caps['share'])) {
            $disabledExact['actions.copied'] = true;
        }
        $profile = $this->getProfileConfig();
        if (($profile->directUpload['enabled'] ?? false) !== true) {
            $disabledExact['errors.cloud_cors_failed'] = true;
        }
        if (!$this->hasAnyImageConstraintBound()) {
            foreach (['modals.upload_image_constraints', 'errors.image_too_small', 'errors.image_too_large_dim', 'errors.image_aspect_ratio'] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (($profile->chunkUpload['enabled'] ?? true) !== true) {
            $disabledExact['modals.upload_chunk_hint'] = true;
        }
        if (($profile->ui['confirm_move'] ?? true) !== true) {
            foreach (['modals.move_confirm_title', 'modals.move_confirm_message', 'modals.copy_confirm_message'] as $k) {
                $disabledExact[$k] = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $caps
     * @param list<string>         $disabledPrefixes
     * @param array<string, true>  $disabledExact
     */
    private function collectUiI18nExclusions(array $caps, array &$disabledPrefixes, array &$disabledExact): void
    {
        $ui = $this->getProfileConfig()->ui;
        if (empty($caps['showQuota']) || empty($caps['showQuotaDetails'])) {
            $disabledPrefixes[] = 'quota.';
            $disabledExact['ui.stats'] = true;
        }
        if (empty($caps['showSettingsButton'])) {
            $disabledPrefixes[] = 'modals.about_';
            $disabledPrefixes[] = 'settings.';
            $disabledExact['filters.all'] = true;
            $disabledExact['ui.cache_tag'] = true;
            $disabledExact['ui.stats'] = true;
        } elseif (empty($caps['clearCache'])) {
            $disabledPrefixes[] = 'settings.cache_';
            $disabledExact['filters.all'] = true;
            $disabledExact['ui.cache_tag'] = true;
        }
        if (($ui['inspector_mode'] ?? 'on_select') === 'hidden') {
            foreach ([
                'inspector.title', 'inspector.empty', 'inspector.size', 'inspector.type', 'inspector.created',
                'inspector.modified', 'inspector.dimensions', 'inspector.path', 'inspector.item_count',
                'inspector.alt', 'inspector.focal_point',
            ] as $k) {
                $disabledExact[$k] = true;
            }
        }
        if (empty($caps['showSort'])) {
            foreach (['sort.title', 'sort.asc', 'sort.desc'] as $k) {
                $disabledExact[$k] = true;
            }
            // Keep sort.field_* labels whenever list view is active or reachable via view toggle
            // because renderListHeader() renders static column headers even when sorting is disabled.
            if (empty($caps['showViewToggle']) && $this->viewMode !== 'list') {
                foreach (['sort.field_name', 'sort.field_size', 'sort.field_date', 'sort.field_type'] as $k) {
                    $disabledExact[$k] = true;
                }
            }
        }
        if (empty($caps['showPagination'])) {
            $disabledPrefixes[] = 'pagination.';
            $disabledExact['ui.page_label'] = true;
            $disabledExact['sort.limit'] = true;
        } elseif (empty($caps['showPerPageSelector'])) {
            $disabledExact['sort.limit'] = true;
        }
        if (empty($caps['showPerfBadge']) && empty($caps['clearCache'])) {
            $disabledExact['ui.cache_hit'] = true;
            $disabledExact['ui.cache_disk'] = true;
        }
        if (empty($caps['showFooter'])) {
            $disabledPrefixes[] = 'footer.';
        }
        if (empty($caps['allowContextMenu'])) {
            $disabledExact['actions.more'] = true;
        }
        if ($this->mode === 'inline' && empty($caps['showSearch']) && empty($caps['showTypeFilter']) && $this->typeFilter === 'all') {
            $disabledExact['actions.clear_filters'] = true;
            $disabledExact['empty.filtered'] = true;
        }
        if (empty($caps['showSearch'])) {
            $disabledExact['search.recursive_results'] = true;
            $disabledExact['shortcuts.search'] = true;
        }
        if (empty($caps['showFolderTree'])) {
            $disabledExact['sidebar.pinned'] = true;
            $disabledExact['shortcuts.toggle_sidebar'] = true;
        }
        if (empty($caps['showRefreshButton'])) {
            $disabledExact['shortcuts.refresh'] = true;
        }
        if (empty($caps['showViewToggle'])) {
            $disabledExact['shortcuts.toggle_view'] = true;
        }
        if (empty($caps['showFullscreenButton'])) {
            $disabledExact['actions.fullscreen'] = true;
            $disabledExact['actions.exit_fullscreen'] = true;
            $disabledExact['shortcuts.fullscreen'] = true;
        }
        if (empty($caps['allowDropzoneUpload'])) {
            $disabledExact['dropzone.target'] = true;
            $disabledExact['empty.drop_hint'] = true;
        }
        if (($ui['keyboard_shortcuts'] ?? true) === false) {
            $disabledPrefixes[] = 'shortcuts.';
            if (empty($caps['showPagination'])) {
                $disabledExact['ui.key_enter'] = true;
            }
        }
        if (($ui['remember_last_dir'] ?? true) === false) {
            $disabledExact['messages.restoring_last_dir'] = true;
        }
    }

    /**
     * Full folder tree embedded once so sidebar collapse/expand is 0ms with zero AJAX calls.
     * Plain folders without metadata/counts serialize as bare path strings (`"docs/2026"` instead of
     * `{"path":"docs/2026"}`, saving 9 bytes/folder); expanded in `normalizeTreeFolders()`.
     *
     * @return list<string|array{path: string, color?: string, icon?: string, pinned?: true, itemCount?: int}>
     */
    public function getInitialTreeJson(): array
    {
        $profile = $this->getProfileConfig();
        if (
            ($profile->ui['show_folder_tree'] ?? true) === false
            || !$this->authorizer->isGranted($profile, FileManagerPermissions::VIEW, '', $this->volume)
        ) {
            return [];
        }

        if ($this->cachedInitialTree === null) {
            try {
                $rawTree = $this->directoryLister->listFullTree($profile, $this->volume);
                $compact = [];
                foreach ($rawTree as $node) {
                    if ($node['color'] === null && $node['icon'] === null && !$node['pinned'] && $node['itemCount'] === null) {
                        $compact[] = $node['path'];
                        continue;
                    }
                    $row = [
                        'path' => $node['path'],
                    ];
                    if ($node['color'] !== null) {
                        $row['color'] = $node['color'];
                    }
                    if ($node['icon'] !== null) {
                        $row['icon'] = $node['icon'];
                    }
                    if ($node['pinned']) {
                        $row['pinned'] = true;
                    }
                    if ($node['itemCount'] !== null) {
                        $row['itemCount'] = $node['itemCount'];
                    }
                    $compact[] = $row;
                }
                $this->cachedInitialTree = $compact;
                $this->cachedInitialFolderBadgeKeysAll = null;
                $this->cachedInitialFolderBadgeKeysBuiltin = null;
            } catch (FileManagerException $e) {
                throw $e;
            } catch (FilesystemException|RuntimeException $e) {
                $this->recordInitialStorageError($e, 'ssr_tree');
                $this->cachedInitialTree = [];
            }
        }

        return $this->cachedInitialTree;
    }

    private function getFullInitialDirectoryListing(?string $volumeName = null): DirectoryListing
    {
        if ($this->cachedFullListing === null) {
            $profile = $this->getProfileConfig();
            $targetVolumeName = $volumeName ?? $this->volume;
            $targetVolume = $this->volumeRegistry->getVolumeForProfile($profile, $targetVolumeName);

            // On cloud volumes, warm the single-pass tree scan FIRST so __tree__, __quota__,
            // and up to 250 subfolder listings are populated in 1 ListObjectsV2 call instead of 2.
            if (
                !$targetVolume->isLocalFilesystem()
                && $targetVolumeName === $this->volume
                && ($profile->ui['show_folder_tree'] ?? true) !== false
            ) {
                $this->getInitialTreeJson();
                if ($this->initialStorageError !== null) {
                    return $this->cachedFullListing = new DirectoryListing(
                        items: [],
                        total: 0,
                        page: 1,
                        perPage: max(1, $this->perPage),
                        totalPages: 1,
                        fromCache: false,
                        durationMs: 0.0,
                    );
                }
            }

            try {
                $this->cachedFullListing = $this->directoryLister->list(
                    profile: $profile,
                    volumeName: $targetVolumeName,
                    path: $this->path,
                    page: 1,
                    perPage: self::HYBRID_CLIENT_THRESHOLD,
                    typeFilter: $this->typeFilter,
                    search: '',
                    sortBy: $this->sortBy,
                    sortDirection: $this->sortDirection,
                    hybridLimit: self::HYBRID_CLIENT_THRESHOLD,
                    hybridFallbackPerPage: max(1, $this->perPage),
                );
            } catch (FileManagerException $e) {
                throw $e;
            } catch (FilesystemException|RuntimeException $e) {
                $this->recordInitialStorageError($e, 'ssr_list');
                $this->cachedFullListing = new DirectoryListing(
                    items: [],
                    total: 0,
                    page: 1,
                    perPage: max(1, $this->perPage),
                    totalPages: 1,
                    fromCache: false,
                    durationMs: 0.0,
                );
            }
        }

        return $this->cachedFullListing;
    }

    private function recordInitialStorageError(Throwable $exception, string $operation): void
    {
        $classified = $this->getCloudErrorClassifier()->classifyAndLog($exception, $operation, $this->volume);
        if ($this->initialStorageError === null) {
            $translator = $this->messageTranslator ?? new MessageTranslator($this->translator);
            $this->initialStorageError = $translator->trans(
                $classified['translationKey'],
                [],
                $this->getResolvedLocale(),
                $classified['fallbackMessage'],
            );
        }
    }

    /**
     * @return list<FolderItem>
     */
    public function getRootFolders(?string $volumeName = null): array
    {
        return $this->directoryLister->listSubfolders($this->getProfileConfig(), $volumeName ?? $this->volume, '');
    }

    /**
     * @return array<string, bool>
     */
    public function getCapabilities(): array
    {
        $cacheKey = $this->profile . '|' . ($this->volume ?? '') . '|' . $this->path;
        if (isset($this->capabilitiesCache[$cacheKey])) {
            return $this->capabilitiesCache[$cacheKey];
        }

        $config = $this->getProfileConfig();

        $canUpload = $this->isAllowed(FileManagerPermissions::UPLOAD);
        $canMove = $this->isAllowed(FileManagerPermissions::MOVE);
        $canDelete = $this->isAllowed(FileManagerPermissions::DELETE);
        $trashFeatureEnabled = $this->isTrashFeatureEnabled($config);
        $canTrashRestore = $trashFeatureEnabled && $this->isAllowed(FileManagerPermissions::TRASH_RESTORE);
        $canTrashPurge = $trashFeatureEnabled && $this->isAllowed(FileManagerPermissions::TRASH_PURGE);
        $metadataEnabled = $config->isMetadataEnabled();
        $canEditMetadata = $metadataEnabled && $this->isAllowed(FileManagerPermissions::EDIT_METADATA);
        $cacheOrThumbEnabled = (($config->cache['enabled'] ?? true) === true) || $config->isThumbnailEnabled();
        $shareFeatureEnabled = (($config->share['enabled'] ?? true) === true)
            && ($this->getShareLinkService()?->isAvailableForProfile($config) ?? false);
        $usageGuardEnabled = (($config->usageGuard['enabled'] ?? false) === true)
            && ($this->getUsageGuardService()?->isEnabledForProfile($config) ?? false);
        $aiFeatureEnabled = $canEditMetadata
            && (($config->ai['enabled'] ?? false) === true)
            && ($this->getAiEnrichmentService()?->isAvailableForProfile($config) ?? false);

        $capabilities = [
            'upload' => $canUpload,
            'remoteImport' => $canUpload && (($config->security['allow_remote_url_import'] ?? false) === true),
            'editImage' => $canUpload,
            'createFolder' => $this->isAllowed(FileManagerPermissions::CREATE_FOLDER),
            'rename' => $this->isAllowed(FileManagerPermissions::RENAME),
            'clone' => $this->isAllowed(FileManagerPermissions::CLONE),
            'move' => $canMove,
            'copy' => $this->isAllowed(FileManagerPermissions::COPY),
            'delete' => $canDelete,
            'usageGuard' => $usageGuardEnabled,
            'trashRestore' => $canTrashRestore,
            'trashPurge' => $canTrashPurge,
            'download' => $this->isAllowed(FileManagerPermissions::DOWNLOAD),
            'share' => $shareFeatureEnabled && $this->isAllowed(FileManagerPermissions::SHARE),
            'downloadZip' => $this->isZipDownloadAvailableForProfile($config) && $this->isAllowed(FileManagerPermissions::DOWNLOAD_ZIP),
            'extractZip' => $this->isZipExtractAvailableForProfile($config) && $this->isAllowed(FileManagerPermissions::EXTRACT_ZIP),
            'clearCache' => $cacheOrThumbEnabled && $this->isAllowed(FileManagerPermissions::CLEAR_CACHE),
            'cacheEnabled' => ($config->cache['enabled'] ?? true) === true,
            'foldersFirst' => $config->foldersFirst,
            'editMetadata' => $canEditMetadata,
            'aiEnrich' => $aiFeatureEnabled && $this->isAllowed(FileManagerPermissions::AI_ENRICH),
            'trashEnabled' => $trashFeatureEnabled && ($canDelete || $canTrashRestore || $canTrashPurge),
            'showFolderTree' => ($config->ui['show_folder_tree'] ?? true) === true,
            'showFolderItemCount' => ($config->ui['show_folder_item_count'] ?? true) === true,
            'showQuota' => ($config->ui['show_quota'] ?? true) === true,
            'showQuotaDetails' => ($config->ui['show_quota'] ?? true) === true && ($config->ui['show_quota_details'] ?? true) === true,
            'showPerfBadge' => ($config->ui['show_perf_badge'] ?? false) === true,
            'showNavButtons' => ($config->ui['show_nav_buttons'] ?? true) === true,
            'showHistoryButtons' => ($config->ui['show_history_buttons'] ?? true) === true,
            'showUpButton' => ($config->ui['show_up_button'] ?? true) === true,
            'showRefreshButton' => ($config->ui['show_refresh_button'] ?? true) === true,
            'showBreadcrumbs' => ($config->ui['show_breadcrumbs'] ?? true) === true,
            'showSearch' => ($config->ui['show_search'] ?? true) === true,
            'showTypeFilter' => ($config->ui['show_type_filter'] ?? true) === true,
            'showViewToggle' => ($config->ui['show_view_toggle'] ?? true) === true,
            'showSizeSlider' => ($config->ui['show_size_slider'] ?? true) === true,
            'showPagination' => ($config->ui['show_pagination'] ?? true) === true,
            'showPerPageSelector' => ($config->ui['show_per_page_selector'] ?? true) === true,
            'showSort' => ($config->ui['show_sort'] ?? true) === true,
            'showFullscreenButton' => ($config->ui['show_fullscreen_button'] ?? true) === true,
            'showSettingsButton' => ($config->ui['show_settings_button'] ?? true) === true,
            'showFooter' => ($config->ui['show_footer'] ?? true) === true,
            'showContextNav' => ($config->ui['show_context_nav'] ?? true) === true,
            'inspectorOnFolder' => ($config->ui['inspector_on_folder'] ?? false) === true,
            'allowContextMenu' => ($config->ui['allow_context_menu'] ?? true) === true,
            'allowPdfPreview' => ($config->ui['allow_pdf_preview'] ?? true) !== false,
            'allowVideoPreview' => ($config->ui['allow_video_preview'] ?? true) !== false,
            'allowDragMove' => ($config->ui['allow_drag_move'] ?? true) === true && $canMove,
            'allowDropzoneUpload' => ($config->ui['allow_dropzone_upload'] ?? true) === true && $canUpload,
            'confirmDelete' => ($config->ui['confirm_delete'] ?? true) === true,
            'doubleClickToSelect' => ($config->ui['double_click_to_select'] ?? true) === true,
        ];
        $this->capabilitiesCache[$cacheKey] = $capabilities;

        return $capabilities;
    }

    /**
     * Trims Twig-only display toggles from the serialized JS `capabilities` JSON attribute.
     *
     * @return array<string, bool>
     */
    public function getJsCapabilities(): array
    {
        $caps = $this->getCapabilities();
        unset(
            $caps['showPerfBadge'],
            $caps['showNavButtons'],
            $caps['showBreadcrumbs'],
            $caps['showTypeFilter'],
            $caps['showSettingsButton'],
            $caps['doubleClickToSelect'],
        );

        return $caps;
    }

    /**
     * Emits only JS capability flags that diverge from DEFAULT_JS_CAPABILITIES,
     * paired with `data-fm-caps-sparse="1"` in Browser.html.twig (~600 bytes saved per SSR render).
     *
     * @return array<string, bool>
     */
    public function getSparseJsCapabilities(): array
    {
        $sparse = [];
        foreach ($this->getJsCapabilities() as $key => $value) {
            if (!array_key_exists($key, self::DEFAULT_JS_CAPABILITIES) || self::DEFAULT_JS_CAPABILITIES[$key] !== $value) {
                $sparse[$key] = $value;
            }
        }

        return $sparse;
    }

    /**
     * @return array{activeDriver: string, imagick: bool, gd: bool, webp: bool, zip: bool, php: string}
     */
    public function getDiagnostics(): array
    {
        $thumbManager = $this->getThumbnailManager();
        $thumb = $thumbManager !== null
            ? $thumbManager->getDiagnostics()
            : ['activeDriver' => 'none', 'imagick' => false, 'gd' => false, 'webp' => false];

        return [
            ...$thumb,
            'zip' => $this->isZipExtensionAvailable(),
            'php' => PHP_VERSION,
        ];
    }

    /**
     * @return list<array{label: string, path: string}>
     */
    public function getBreadcrumbs(): array
    {
        if ($this->path === '') {
            return [];
        }

        $crumbs = [];
        $acc = '';
        foreach (explode('/', $this->path) as $segment) {
            if ($segment === '') {
                continue;
            }
            $acc = $acc === '' ? $segment : $acc . '/' . $segment;
            $crumbs[] = ['label' => $segment, 'path' => $acc];
        }

        return $crumbs;
    }

    public function getUploadMaxSizeBytes(): int
    {
        return ByteSizeParser::parse($this->getProfileConfig()->uploadMaxSize);
    }

    public function getUploadMaxSizeLabel(): string
    {
        return $this->getProfileConfig()->uploadMaxSize;
    }

    /**
     * Computes a safe chunk size automatically bounded by PHP's upload_max_filesize and post_max_size
     * (85% headroom for multipart overhead) so large files never fail on low PHP limits.
     */
    public function getEffectiveChunkSizeBytes(): int
    {
        $rawChunk = $this->getProfileConfig()->chunkUpload['chunk_size'] ?? '2M';
        $configured = is_int($rawChunk) ? $rawChunk : ByteSizeParser::parse((string) $rawChunk);
        if ($configured <= 0) {
            $configured = 2097152;
        }

        $serverLimits = array_filter([
            ByteSizeParser::parse((string) ini_get('upload_max_filesize')),
            ByteSizeParser::parse((string) ini_get('post_max_size')),
        ], static fn (int $bytes): bool => $bytes > 0);

        if ($serverLimits === []) {
            return $configured;
        }

        $safeServerChunk = (int) floor(min($serverLimits) * 0.80);

        return max(262144, min($configured, $safeServerChunk));
    }

    public function getUploadAcceptAttribute(): string
    {
        $allow = $this->getProfileConfig()->uploadAllow;

        return $allow !== [] ? implode(',', $allow) : '';
    }

    public function getParallelUploads(): int
    {
        return max(1, min(10, (int) ($this->getProfileConfig()->chunkUpload['parallel_uploads'] ?? 3)));
    }

    public function getMaxRetries(): int
    {
        return max(0, min(10, (int) ($this->getProfileConfig()->chunkUpload['max_retries'] ?? 3)));
    }

    /**
     * @return array{enabled: bool, usedBytes: int, maxBytes: int, remainingBytes: int, percent: float, usedFormatted: string, maxFormatted: string, remainingFormatted: string}
     */
    public function getQuotaSummary(): array
    {
        $cacheKey = $this->profile . '|' . ($this->volume ?? '');
        if (isset($this->quotaSummaryCache[$cacheKey])) {
            return $this->quotaSummaryCache[$cacheKey];
        }

        $profile = $this->getProfileConfig();
        $quotaChecker = ($profile->storageQuota !== null && trim($profile->storageQuota) !== '' && ($profile->ui['show_quota'] ?? true) !== false)
            ? $this->getQuotaChecker()
            : null;
        if (
            $quotaChecker === null
            || !$this->authorizer->isGranted($profile, FileManagerPermissions::VIEW, '', $this->volume)
        ) {
            $empty = [
                'enabled' => false,
                'usedBytes' => 0,
                'maxBytes' => 0,
                'remainingBytes' => 0,
                'percent' => 0.0,
                'usedFormatted' => '0 B',
                'maxFormatted' => '',
                'remainingFormatted' => '',
            ];
            $this->quotaSummaryCache[$cacheKey] = $empty;

            return $empty;
        }

        try {
            $summary = $quotaChecker->getQuotaSummary($profile, $this->volume);
        } catch (FileManagerException $e) {
            throw $e;
        } catch (FilesystemException|RuntimeException $e) {
            $this->recordInitialStorageError($e, 'ssr_quota');
            $summary = [
                'enabled' => false,
                'usedBytes' => 0,
                'maxBytes' => 0,
                'remainingBytes' => 0,
                'percent' => 0.0,
                'usedFormatted' => '0 B',
                'maxFormatted' => '',
                'remainingFormatted' => '',
            ];
        }
        $this->quotaSummaryCache[$cacheKey] = $summary;

        return $summary;
    }

    private function isAllowed(string $attribute): bool
    {
        $path = $this->directoryLister->hasExternalVoters() ? $this->path : '';

        return $this->authorizer->isPathAndAncestorsGranted($this->getProfileConfig(), $attribute, $path, $this->volume);
    }

    private function isVolumeViewGranted(ProfileConfig $profile, string $volumeName): bool
    {
        if ($this->volume !== null && $volumeName === $this->volume) {
            return true;
        }

        return $this->authorizer->isGranted($profile, FileManagerPermissions::VIEW, '', $volumeName);
    }
}
