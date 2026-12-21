import { Controller } from '@hotwired/stimulus';
import {
    isSafeHttpOrPathUrl as checkSafeHttpOrPathUrl,
    isSafeUrl as checkSafeUrl,
    escapeHtml as escapeHtmlText,
    isRtlLocale as checkRtlLocale,
    resolveBcp47Locale as canonicalBcp47Locale,
    isCoreCssLoaded,
    ensureLazyThemeCss,
    waitForStylesheetLink,
} from '../js/url_guard_module.js';
import {
    hasUnsafeCssValue as checkUnsafeCssValue,
    CSS_WS_RE as SVG_CSS_WS_RE,
    SAFE_HASH_REF_RE as SVG_SAFE_HASH_REF_RE,
} from '../js/css_sanitizer_module.js';

const CTRL = 'liveux--file-manager-bundle--browser';
const HYDRATED_INITIAL_STATE = typeof WeakMap === 'function' ? new WeakMap() : null;
const DEFAULT_CAPABILITIES = Object.freeze({
    upload: true,
    remoteImport: false,
    editImage: true,
    createFolder: true,
    rename: true,
    clone: true,
    move: true,
    copy: true,
    delete: true,
    usageGuard: false,
    trashRestore: true,
    trashPurge: true,
    download: true,
    share: false,
    downloadZip: true,
    extractZip: false,
    clearCache: true,
    cacheEnabled: true,
    foldersFirst: true,
    editMetadata: true,
    aiEnrich: false,
    trashEnabled: true,
    showFolderTree: true,
    showFolderItemCount: true,
    showQuota: true,
    showQuotaDetails: true,
    showHistoryButtons: true,
    showUpButton: true,
    showRefreshButton: true,
    showSearch: true,
    showViewToggle: true,
    showSizeSlider: true,
    showPagination: true,
    showPerPageSelector: true,
    showSort: true,
    showFullscreenButton: true,
    showFooter: true,
    showContextNav: true,
    inspectorOnFolder: false,
    allowContextMenu: true,
    allowPdfPreview: true,
    allowVideoPreview: true,
    allowDragMove: true,
    allowDropzoneUpload: true,
    confirmDelete: true,
});

const TEXT_PREVIEW_EXTENSIONS = new Set([
    'txt', 'md', 'markdown', 'json', 'yaml', 'yml',
    'csv', 'css', 'scss', 'ts', 'sql', 'log', 'toml',
]);
const VIDEO_PREVIEW_EXTENSIONS = new Set(['mp4', 'webm', 'ogv', 'mov', 'm4v']);
const AUDIO_PREVIEW_EXTENSIONS = new Set(['mp3', 'wav', 'ogg', 'm4a', 'flac', 'aac']);
const PDF_PREVIEW_EXTENSIONS = new Set(['pdf']);
const FILE_TYPE_MAP = {
    pdf: 'pdf',
    xls: 'excel', xlsx: 'excel', csv: 'excel', ods: 'excel',
    doc: 'word', docx: 'word', rtf: 'word', odt: 'word',
    zip: 'zip', rar: 'zip', '7z': 'zip', tar: 'zip', gz: 'zip',
    mp4: 'video', webm: 'video', ogv: 'video', mov: 'video', avi: 'video', mkv: 'video', m4v: 'video',
    mp3: 'audio', wav: 'audio', ogg: 'audio', m4a: 'audio', flac: 'audio', aac: 'audio',
    js: 'code', ts: 'code', php: 'code', html: 'code', css: 'code', json: 'code', xml: 'code', yaml: 'code', yml: 'code', sql: 'code', md: 'code',
};
const ALPHA_EXTENSIONS = new Set(['png', 'webp', 'gif', 'svg', 'avif', 'ico']);
const EDITABLE_RASTER_EXTENSIONS = new Set(['jpg', 'jpeg', 'png', 'webp']);
const IMAGE_CATEGORY_EXTS = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico']);
const VIDEO_CATEGORY_EXTS = new Set(['mp4', 'webm', 'ogv', 'mov', 'avi', 'mkv', 'm4v']);
const CARD_ASPECT_FACTORS = Object.freeze({ '1/1': '1', '3/4': '1.3333', '16/9': '0.5625', '4/3': '0.75' });
const allowedTags = new Set(['svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'title', 'desc', 'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'symbol']);
const SVG_CSS_PRESENTATION_ATTRS = new Set([
    'filter', 'fill', 'stroke', 'clip-path', 'mask', 'cursor',
    'marker', 'marker-start', 'marker-mid', 'marker-end', 'background',
]);
const SVG_URI_ATTRS = new Set(['href', 'xlink:href', 'src', 'srcset', 'imagesrcset', 'poster', 'srcdoc', 'action', 'formaction', 'ping']);
const UI_ICON_ALIAS_MAP = {
    newFolder: 'new_folder',
    editImage: 'edit_image',
    selectAll: 'select_all',
    limit: 'grid',
    delete: 'trash',
};
const INLINE_UI_FALLBACK_PATHS = {
    fullscreen: '<path d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15"/>',
    exit_fullscreen: '<path d="M9 9V4.5M9 9H4.5M9 9 3.75 3.75M9 15v4.5M9 15H4.5M9 15l-5.25 5.25M15 9h4.5M15 9V4.5M15 9l5.25-5.25M15 15h4.5M15 15v4.5m0-4.5 5.25 5.25"/>',
};
const MORE_ICON_SVG = '<svg width="14" height="14" fill="currentColor" viewBox="0 0 20 20"><path d="M6 10a2 2 0 1 1-4 0 2 2 0 0 1 4 0Zm6 0a2 2 0 1 1-4 0 2 2 0 0 1 4 0Zm6 0a2 2 0 1 1-4 0 2 2 0 0 1 4 0Z"/></svg>';
const BUILTIN_BADGE_KEYS = new Set(['image', 'video', 'doc', 'bag', 'star', 'lock', 'pen', 'cart', 'users', 'tag', 'archive', 'code', 'heart', 'globe']);
const BUILTIN_ICON_SET_NAMES = new Set(['classic', 'windows11', 'macos', 'linux', 'minimal', 'vscode']);
const CLASSIC_FOLDER_BODY = '<path d="M6 12a4 4 0 0 1 4-4h10.2a4 4 0 0 1 2.83 1.17l2.8 2.83H38a4 4 0 0 1 4 4v20a4 4 0 0 1-4 4H10a4 4 0 0 1-4-4V12Z" fill="currentColor"/><path d="M6 18h36v18a4 4 0 0 1-4 4H10a4 4 0 0 1-4-4V18Z" fill="#fff" fill-opacity="0.12"/>';
const BUILTIN_DEFAULT_COLORS = {
    classic: '#2563eb',
    windows11: '#eab308',
    macos: '#38bdf8',
    linux: '#f97316',
    minimal: '#64748b',
    vscode: '#eab308',
};
let extraBuiltinIconsMod = null;
let extraBuiltinIconsPromise = null;
const sharedBuiltinFolderSvgCache = new Map();
const sharedBuiltinFileSvgCache = new Map();
const BUILTIN_FILE_META = {
    file: ['#475569', 'FILE'],
    pdf: ['#dc2626', 'PDF'],
    word: ['#2563eb', 'DOC'],
    excel: ['#16a34a', 'XLS'],
    zip: ['#ca8a04', 'ZIP'],
    video: ['#7c3aed', 'MP4'],
    audio: ['#db2777', 'MP3'],
    code: ['#0891b2', 'CODE'],
};
function synthesizeBuiltinFileSvg(setName, iconKey, size) {
    if (!BUILTIN_ICON_SET_NAMES.has(setName)) {
        return '';
    }
    const resolvedSet = (setName === 'classic' || extraBuiltinIconsMod) ? setName : 'classic';
    const cacheKey = `${resolvedSet}|${iconKey}|${size}`;
    if (sharedBuiltinFileSvgCache.has(cacheKey)) {
        return sharedBuiltinFileSvgCache.get(cacheKey);
    }
    const meta = Object.prototype.hasOwnProperty.call(BUILTIN_FILE_META, iconKey) ? BUILTIN_FILE_META[iconKey] : BUILTIN_FILE_META.file;
    const [c, lbl] = meta;
    const body = resolvedSet === 'classic'
        ? `<path d="M12 6h16l10 10v25a3 3 0 0 1-3 3H12a3 3 0 0 1-3-3V9a3 3 0 0 1 3-3Z" fill="#fff" stroke="${c}" stroke-width="2"/><path d="M28 6v10h10" stroke="${c}" stroke-width="2" stroke-linejoin="round"/><rect x="12" y="25" width="24" height="12" rx="3" fill="${c}"/><text x="24" y="33.5" text-anchor="middle" fill="#fff" font-family="ui-monospace,monospace" font-size="7.8" font-weight="700">${lbl}</text>`
        : extraBuiltinIconsMod.synthesizeExtraBuiltinFileBody(resolvedSet, c, lbl);
    if (!body) {
        return '';
    }
    const svg = `<svg width="${size}" height="${size}" viewBox="0 0 48 48" fill="none">${body}</svg>`;
    if (sharedBuiltinFileSvgCache.size >= 128) {
        sharedBuiltinFileSvgCache.clear();
    }
    sharedBuiltinFileSvgCache.set(cacheKey, svg);
    return svg;
}
const extraUiFallbackPaths = Object.create(null);
const extraFolderBadgePaths = Object.create(null);
const sharedSvgSanitizeCache = new Map();
const sharedSvgTemplateCache = new Map();
const sharedIconSetSvgCache = typeof WeakMap === 'function' ? new WeakMap() : null;
let sharedGraphemeSegmenter = null;

function getSharedGraphemeSegmenter() {
    if (sharedGraphemeSegmenter === null && typeof Intl !== 'undefined' && typeof Intl.Segmenter === 'function') {
        try {
            sharedGraphemeSegmenter = new Intl.Segmenter(undefined, { granularity: 'grapheme' });
        } catch (_) {
            sharedGraphemeSegmenter = false;
        }
    }
    return sharedGraphemeSegmenter || null;
}

/**
 * High-performance In-Memory FileManager Controller:
 * - Full folder tree loaded once -> 0ms expand/collapse at any depth (ZERO AJAX)
 * - Per-folder client-side cache (dirCache) -> 0ms filter, search, sort, paginate, view, contain/cover, tree lines, thumbnails (ZERO AJAX)
 * - Bulletproof delegated Context Menu (right-click + "..." button) on cards, list rows & sidebar folders
 * - Sleek inline modals (New Folder, Rename, Clone, Folder Color, About) & Lightbox preview
 * - Chunked multi-file upload + OS Drag&Drop + Ctrl+V paste upload + Drag&Drop internal Move/Copy
 */
export default class extends Controller {
    static targets = [
        'shell', 'sidebar', 'treeTitleLabel', 'treeSearchWrap', 'pinnedFolders', 'tree',
        'quotaBox', 'quotaText', 'quotaBar', 'quotaPercent', 'quotaPill', 'quotaPillText', 'settingsQuotaBadge',
        'sidebarTrashBtn', 'inspector', 'footerStatus', 'confirmSelectionBtn',
        'searchInput', 'recursiveSearchBtn', 'fileInput', 'uploadQueue', 'contextMenu',
        'newFolderBtn', 'uploadBtn',
        'settingsPopover', 'settingsCachePill', 'folderStyleButtons', 'itemSizeSlider', 'itemSizeLabel', 'colorSchemeButtons', 'bulkBar', 'bulkCount',
        'clipboardBar', 'clipboardCount', 'clipboardLabel', 'clipboardPasteBtn',
        'contentArea', 'dropOverlay', 'dropOverlayPath', 'breadcrumbs', 'backBtn', 'forwardBtn', 'upBtn', 'perfBadge', 'spinner', 'statusBanner',
        'volumeSelect', 'typeFilters', 'viewButtons', 'trashBtn',
        'paginationBar', 'totalCount', 'pagerGroup',
        'perPageSelect', 'sortBySelect', 'sortDirBtn', 'fullscreenBtn',
        'lightbox', 'lightboxStage', 'lightboxCaption', 'lightboxCounter', 'lightboxControls',
        'modalBackdrop', 'modalTitle', 'modalBody',
    ];

    static values = {
        profile: { type: String, default: 'default' },
        locale: { type: String, default: 'en' },
        volume: String,
        volumeLabel: String,
        path: String,
        page: { type: Number, default: 1 },
        perPage: { type: Number, default: 24 },
        perPageOptions: { type: Array, default: [24, 48, 96] },
        folderOpenOn: { type: String, default: 'dblclick' },
        viewMode: { type: String, default: 'grid' },
        multiple: { type: Boolean, default: false },
        mode: { type: String, default: 'inline' },
        typeFilter: { type: String, default: 'all' },
        sortBy: { type: String, default: 'name' },
        sortDir: { type: String, default: 'asc' },
        thumbnailsEnabled: { type: Boolean, default: true },
        lazyLoad: { type: Boolean, default: true },
        thumbFit: { type: String, default: 'contain' },
        treeLines: { type: Boolean, default: true },
        showTree: { type: Boolean, default: true },
        inspectorMode: { type: String, default: 'on_select' },
        colorScheme: { type: String, default: 'auto' },
        itemSize: { type: Number, default: 158 },
        cardAspectRatio: { type: String, default: '4/3' },
        folderStyle: { type: String, default: 'tile' },
        imageConstraints: { type: Object, default: {} },
        listUrl: String,
        treeUrl: String,
        trashUrl: String,
        previewTextUrl: { type: String, default: '' },
        actionUrl: String,
        i18nUrl: { type: String, default: '' },
        uploadUrl: String,
        presignUrl: { type: String, default: '' },
        presignCompleteUrl: { type: String, default: '' },
        presignAbortUrl: { type: String, default: '' },
        directUpload: { type: Object, default: {} },
        imageEditUrl: { type: String, default: '' },
        zipUrl: String,
        csrfToken: { type: String, default: '' },
        uploadMaxSize: { type: Number, default: 10485760 },
        uploadMaxSizeLabel: { type: String, default: '10M' },
        chunkSize: { type: Number, default: 2097152 },
        chunkEnabled: { type: Boolean, default: true },
        parallelUploads: { type: Number, default: 3 },
        maxRetries: { type: Number, default: 3 },
        initialQuota: { type: Object, default: {} },
        uploadAllow: { type: Array, default: [] },
        uploadDeny: { type: Array, default: [] },
        rememberLastDir: { type: Boolean, default: true },
        doubleClickToSelect: { type: Boolean, default: true },
        keyboardShortcuts: { type: Boolean, default: true },
        confirmMove: { type: Boolean, default: true },
        initialItems: { type: Array, default: [] },
        initialUrlBases: { type: Object, default: {} },
        initialServerPaginated: { type: Boolean, default: false },
        initialTotal: { type: Number, default: 0 },
        initialTree: { type: Array, default: [] },
        initialError: { type: String, default: '' },
        capabilities: { type: Object, default: {} },
        i18n: { type: Object, default: {} },
        iconSet: { type: Object, default: {} },
        iconSetName: { type: String, default: 'classic' },
        bundleVersion: { type: String, default: '' },
        zIndex: { type: Number, default: 1050 },
    };

    _lsGet(key) {
        try {
            return localStorage.getItem(key);
        } catch (_) {
            return null;
        }
    }

    connect() {
        for (const k of 'dirCache dirMeta dirEtags treeCache treeEtags selectedMap _cardDomByPath _activeItemsByPath _sessionTreePersistTimers _prefetchInFlight _safeUrlCache _serverPageCache _serverPageEtags'.split(' ')) {
            this[k] = new Map();
        }
        for (const k of 'expandedFolders _prevSelectedPaths _prevCutPaths'.split(' ')) {
            this[k] = new Set();
        }
        this._bgTreeAbortControllers = new Map();
        this._bgTreeSeq = 0;
        this._treeLoadToken = 0;
        this._activeTreeVol = null;
        this._bgTreeLoadTokens = new Map();
        for (const k of 'serverSearchTimer treeByParentCache _activeItemsSourceRef _viewFilterCache _lastPagerSig _boundPagerGroupEl _pagerHandlers _formatBytesCache _formatDateCache _disconnectCleanups _recursiveSearchCache _clientSearchTimer _activeTreeRow _activePinnedRow _modalActionAbortController _boundContentEl _contentHandlers _boundTreeEl _treeHandlers _boundPinnedEl _pinnedHandlers clipboard lastSelectedPath dragging recursiveItems recursiveTimer _collator _collatorLocale lastActionError abortController _activeDirFetchKey searchAbortController navRollbackBase lightboxAbortController imageDimsCache _inspectorImageProbe _searchRenderRaf _treeRenderRaf _editorRenderRaf togglingPinPaths _hoverPrefetchTimer _treeSearchTimer _lightboxNextPreloadImg _activeDropOverlayKey _prefetchControllers _itemSizeRaf _itemSizeSaveTimer _treeScrollRaf _modalCloseCleanups _visibleTreeRowsCache _visibleTreeRowsTree _boundExternalDragCleanup prevBodyOverflow mobileBreakpointMql inspectorBreakpointMql _idlePrewarmHandle boundPaste boundOutsideClick boundContextMenu boundBeforeCache _keydownTarget boundDialogDocKeydown'.split(' ')) {
            this[k] = null;
        }
        Object.assign(this, {
            _sidebarTreeDirty: false, _sidebarTreeRendered: false, _autoDirApplied: false,
            _fullscreenListenerAttached: false, _needsPostReconnectFetch: false,
            _pendingTrashEnter: false, _pendingFullscreen: false, _idlePrewarmUsesRic: false,
            trashMode: false, isFullscreen: false, recursiveSearch: false, modalBackdropMouseDown: false,
            isDisconnected: false, zipDownloading: false, isPasting: false, isExtractingZip: false,
            isTogglingPin: false, needsPostUploadRefresh: false,
            activeUploads: 0, externalDragDepth: 0, historyIndex: 0, totalPages: 1, navToken: 0,
            dirRequestToken: 0, searchRequestToken: 0, lightboxIndex: 0, lightboxZoom: 1,
            _lightboxOpenToken: 0, _statusBannerToken: 0, _filterActionToken: 0, _trashToggleToken: 0, _refreshToken: 0,
            _modalOpenToken: 0, _fsToken: 0, _nativeFsToken: 0,
            searchQuery: '', rawSearchQuery: '', treeSearchQuery: '',
            renderedPaths: [], currentDisplayedItems: [], uploadJobs: [], lightboxItems: [],
            history: [{ volume: this.volumeValue, path: this.pathValue }],
            dragInstanceToken: `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`,
            svgSanitizeCache: sharedSvgSanitizeCache,
            _jsonValueCache: Object.create(null),
            _jsonValueOverrides: Object.create(null),
        });

        const safeZ = Math.max(1, Number(this.zIndexValue) || 1050);
        if (safeZ !== 1050 && this.element?.style?.setProperty) {
            this.element.style.setProperty('--liveux-fm-z-base', String(safeZ));
        }
        const ds = this.element?.dataset;
        this.explicitVolumeRequested = Boolean(ds?.explicitVolume === '1' || (ds?.requestedVolume && ds.requestedVolume !== ''));
        const firstProfileVol = this.getAvailableVolumeNames?.().values?.().next?.().value || '';
        this.defaultVolume = firstProfileVol || this.volumeValue || '';
        this.initialVolume = ds?.requestedVolume || this.volumeValue || '';
        this.initialPath = ds?.requestedPath ?? this.pathValue ?? '';
        this.initialTypeFilter = ds?.requestedType || this.typeFilterValue || 'all';

        // Seed in-memory caches from initial SSR payload (ZERO extra startup requests!)
        // Read one-shot JSON hydration values ONCE and drop raw DOM attributes afterwards.
        this._deriveMissingApiUrls();
        const caps = this.getCapabilities();
        const initialKey = this.cacheKey(this.volumeValue, this.pathValue);
        const hasInitialItemsAttr = Boolean(this.element?.hasAttribute?.(`data-${CTRL}-initial-items-value`));
        const alreadyHydrated = Boolean(ds?.fmHydrated === '1');
        const rawRestoredSnapshot = !hasInitialItemsAttr && alreadyHydrated && this.element
            ? HYDRATED_INITIAL_STATE?.get(this.element) || null
            : null;
        const restoredSnapshot = rawRestoredSnapshot
            && rawRestoredSnapshot.volume === this.volumeValue
            && rawRestoredSnapshot.path === this.pathValue
            && (
                !this.initialServerPaginatedValue
                || (
                    rawRestoredSnapshot.page === Math.max(1, this.pageValue || 1)
                    && rawRestoredSnapshot.perPage === Math.max(1, this.perPageValue || 24)
                    && rawRestoredSnapshot.sortBy === (this.sortByValue || 'name')
                    && rawRestoredSnapshot.sortDir === (this.sortDirValue || 'asc')
                    && rawRestoredSnapshot.typeFilter === (this.typeFilterValue || 'all')
                )
            )
            ? rawRestoredSnapshot
            : null;
        if (!hasInitialItemsAttr && alreadyHydrated && !restoredSnapshot) {
            // Turbo Drive restored a cached DOM snapshot after connect() already stripped initial-*-value attributes.
            this._needsPostReconnectFetch = true;
        } else {
            const rawInitialItemsVal = restoredSnapshot ? restoredSnapshot.items : this.initialItemsValue;
            const rawInitialItems = Array.isArray(rawInitialItemsVal) ? rawInitialItemsVal : [];
            const rawInitialBasesVal = restoredSnapshot ? restoredSnapshot.urlBases : this.initialUrlBasesValue;
            const initialBases = rawInitialBasesVal && typeof rawInitialBasesVal === 'object' ? rawInitialBasesVal : null;
            const initialItems = (initialBases && (initialBases.download || initialBases.thumb))
                ? this.expandCompactItems(rawInitialItems, initialBases, this.volumeValue)
                : rawInitialItems;
            if (!this.initialServerPaginatedValue && initialItems.length > 1) {
                const initFoldersFirst = caps.foldersFirst !== false;
                initialItems._fmServerSortedSig = `${this.sortByValue || 'name'}:${this.sortDirValue || 'asc'}:${initFoldersFirst ? '1' : '0'}:${this.localeValue || ''}`;
            }
            this.setDirCache(initialKey, initialItems);
            if (this.initialServerPaginatedValue) {
                const perPage = Math.max(1, this.perPageValue || 24);
                const total = Math.max(initialItems.length, Number(this.initialTotalValue) || 0);
                this.dirMeta.set(initialKey, {
                    serverPaginated: true,
                    total,
                    page: Math.max(1, this.pageValue || 1),
                    perPage,
                    totalPages: Math.max(1, Math.ceil(total / perPage)),
                    sortBy: this.sortByValue || 'name',
                    sortDir: this.sortDirValue || 'asc',
                    typeFilter: this.typeFilterValue || 'all',
                    search: '',
                });
            }
            const rawInitialTree = restoredSnapshot ? restoredSnapshot.tree : this.initialTreeValue;
            const hasInitialTree = Array.isArray(rawInitialTree) && rawInitialTree.length > 0;
            if (hasInitialTree || (caps.showFolderTree !== false && this.showTreeValue !== false)) {
                const normalizedInitial = this.normalizeTreeFolders(rawInitialTree);
                this.treeCache.set(this.volumeValue, normalizedInitial);
                if (hasInitialTree) {
                    this.persistSessionTree(this.volumeValue, rawInitialTree, '');
                }
            }
            if (hasInitialItemsAttr && this.element) {
                HYDRATED_INITIAL_STATE?.set(this.element, {
                    volume: this.volumeValue,
                    path: this.pathValue,
                    page: Math.max(1, this.pageValue || 1),
                    perPage: Math.max(1, this.perPageValue || 24),
                    sortBy: this.sortByValue || 'name',
                    sortDir: this.sortDirValue || 'asc',
                    typeFilter: this.typeFilterValue || 'all',
                    items: rawInitialItems,
                    urlBases: initialBases,
                    tree: Array.isArray(rawInitialTree) ? rawInitialTree : [],
                });
                if (ds) {
                    ds.fmHydrated = '1';
                }
                for (const attr of ['initial-items', 'initial-tree', 'initial-url-bases']) {
                    this.element.removeAttribute?.(`data-${CTRL}-${attr}-value`);
                }
            }
        }

        const hasSettings = caps.showSettingsButton === true || (caps.showSettingsButton !== false && this.hasSettingsPopoverTarget);
        this.syncSharedAssetCache();
        this.boundKeydown = this.onKeydown.bind(this);
        this.boundFullscreenChange = this.onNativeFullscreenChange.bind(this);
        this.boundPointerFocus = this.onRootPointerDown.bind(this);
        this.boundHoverPrefetchOver = this.onFolderHoverOver.bind(this);
        this.boundHoverPrefetchOut = this.onFolderHoverOut.bind(this);
        this.boundDialogCancel = this.onDialogCancel.bind(this);
        this.boundDialogOpened = this.onDialogOpened.bind(this);
        this.boundDialogClosed = this.onDialogClosed.bind(this);
        this.boundBeforeCache = this.onTurboBeforeCache.bind(this);

        if (this.element?.classList?.contains?.('is-fullscreen')) {
            this.element.classList.remove('is-fullscreen');
        }
        if (this.hasStatusBannerTarget && !this.initialErrorValue) {
            this.statusBannerTarget.hidden = true;
            this.statusBannerTarget.classList?.add?.('liveux-fm-hidden');
        }
        if (this.hasUploadQueueTarget) {
            this.uploadQueueTarget.innerHTML = '';
            this.uploadQueueTarget.classList?.add?.('liveux-fm-hidden');
        }
        if (this.hasBulkBarTarget) {
            this.bulkBarTarget.hidden = true;
            this.bulkBarTarget.classList?.add?.('liveux-fm-hidden');
        }
        if (this.hasClipboardBarTarget) {
            this.clipboardBarTarget.hidden = true;
            this.clipboardBarTarget.classList?.add?.('liveux-fm-hidden');
        }
        if (this.hasInspectorTarget && this.inspectorModeValue === 'on_select' && !this.inspectorTarget.hidden) {
            this.inspectorTarget.hidden = true;
            this.inspectorTarget.classList?.add?.('liveux-fm-hidden');
            this.inspectorTarget.innerHTML = '';
        }
        if (this.hasRecursiveSearchBtnTarget) {
            this.recursiveSearchBtnTarget.classList?.remove?.('is-active');
            this.recursiveSearchBtnTarget.setAttribute?.('aria-pressed', 'false');
        }
        if (this.hasSearchInputTarget && this.searchInputTarget.value) {
            this.searchInputTarget.value = '';
        }
        if (this.hasTreeSearchWrapTarget && this.treeSearchWrapTarget.value) {
            this.treeSearchWrapTarget.value = '';
        }
        if (this.hasTrashBtnTarget && this.trashBtnTarget.classList?.contains?.('liveux-fm-btn-danger')) {
            this.syncTrashButton();
            this.syncTrashToolbarState();
        }
        this.element?.querySelector?.('[data-fm-restore-banner]')?.remove?.();

        const hostDialog = this.element?.closest?.('dialog');
        this._keydownTarget = (hostDialog && typeof hostDialog.addEventListener === 'function') ? hostDialog : document;
        this._keydownTarget.addEventListener('keydown', this.boundKeydown);
        if (hostDialog && this._keydownTarget === hostDialog && typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
            this.boundDialogDocKeydown = (e) => {
                if (!hostDialog.open || (e.target && hostDialog.contains?.(e.target))) {
                    return;
                }
                const targetDialog = e.target?.closest?.('dialog[open]');
                if ((targetDialog && targetDialog !== hostDialog) || !this.isFileManagerActive()) {
                    return;
                }
                this.onKeydown(e);
                if (
                    e.key === 'Escape'
                    && (
                        e.defaultPrevented
                        || (typeof document !== 'undefined' && (e.target === document.body || e.target === document.documentElement))
                    )
                ) {
                    e.stopPropagation?.();
                }
            };
            document.addEventListener('keydown', this.boundDialogDocKeydown, true);
        }
        if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
            document.addEventListener('turbo:before-cache', this.boundBeforeCache);
        }
        if (caps.upload || caps.copy || caps.move) {
            this.boundPaste = this.onPaste.bind(this);
            document.addEventListener('paste', this.boundPaste);
        }
        if (caps.allowContextMenu !== false || hasSettings) {
            this.boundOutsideClick = this.onOutsideClick.bind(this);
            document.addEventListener('click', this.boundOutsideClick);
        }
        if (caps.allowContextMenu !== false) {
            this.boundContextMenu = this.onDelegatedContextMenu.bind(this);
            this.element.addEventListener('contextmenu', this.boundContextMenu);
        }
        for (const [ev, prop] of [
            ['pointerdown', 'boundPointerFocus'],
            ['pointerover', 'boundHoverPrefetchOver'], ['pointerout', 'boundHoverPrefetchOut'],
            ['liveux:file-manager:dialog-cancel', 'boundDialogCancel'],
            ['liveux:file-manager:dialog-opened', 'boundDialogOpened'],
            ['liveux:file-manager:dialog-closed', 'boundDialogClosed'],
        ]) {
            this.element.addEventListener(ev, this[prop]);
        }

        const profKey = this.profileValue || 'default';
        if (this.hasSidebarTarget) {
            const savedW = parseInt(this._lsGet('liveux_fm_sidebar_width') || '', 10);
            if (!Number.isNaN(savedW) && savedW >= 175 && savedW <= 480) {
                this.sidebarTarget.style.width = `${savedW}px`;
            }
        }

        const defaultItemSize = Math.max(96, Math.min(320, Number(this.itemSizeValue) || 158));
        this.activeItemSize = defaultItemSize;
        let hasSavedItemSize = false;
        if (caps.showSizeSlider !== false) {
            const savedSize = parseInt(this._lsGet(`liveux_fm_item_size:${profKey}`) || '', 10);
            if (!Number.isNaN(savedSize) && savedSize >= 96 && savedSize <= 320 && savedSize !== defaultItemSize) {
                this.activeItemSize = savedSize;
                hasSavedItemSize = true;
            }
        }
        if (hasSavedItemSize || defaultItemSize !== 158 || (this.cardAspectRatioValue && this.cardAspectRatioValue !== '4/3')) {
            this.syncItemSizeUi();
        }
        this.ensureThemeCssLoaded();
        const activeBuiltinSet = this.getIconSet?.()?.builtin || this.iconSetNameValue || '';
        if (activeBuiltinSet && activeBuiltinSet !== 'classic' && BUILTIN_ICON_SET_NAMES.has(activeBuiltinSet)) {
            this.ensureBuiltinIconsLoaded();
        }

        const hasOverlayCapabilities = Boolean(
            caps.upload || caps.trashEnabled || caps.allowContextMenu || hasSettings
            || caps.createFolder || caps.rename || caps.delete || caps.move || caps.copy
            || caps.editImage || caps.editMetadata || caps.share
            || caps.showFullscreenButton || caps.showQuotaDetails
            || this.inspectorModeValue !== 'hidden',
        );
        if (hasOverlayCapabilities && !this.isConstrainedNetwork() && typeof document !== 'undefined') {
            const runIdlePrewarm = () => {
                this._idlePrewarmHandle = null;
                if (this.isDisconnected) {
                    return;
                }
                this.ensureOverlayCssLoaded();
                void this.ensureFullI18nLoaded();
            };
            if (typeof window !== 'undefined' && typeof window.requestIdleCallback === 'function') {
                this._idlePrewarmUsesRic = true;
                this._idlePrewarmHandle = window.requestIdleCallback(runIdlePrewarm, { timeout: 2500 });
            } else if (typeof setTimeout === 'function' && (this.i18nUrlValue || typeof document.querySelector === 'function')) {
                this._idlePrewarmHandle = setTimeout(runIdlePrewarm, 1500);
            }
        }

        const defaultFolderStyle = this.folderStyleValue === 'card' ? 'card' : 'tile';
        this.activeFolderStyle = defaultFolderStyle;
        const savedFolderStyle = this._lsGet(`liveux_fm_folder_style:${profKey}`);
        if ((savedFolderStyle === 'tile' || savedFolderStyle === 'card') && savedFolderStyle !== defaultFolderStyle) {
            this.activeFolderStyle = savedFolderStyle;
            this.syncFolderStyleUi();
        }
        if (this.activeFolderStyle === 'card' && !this.getI18n()['empty.folder_label'] && (this.i18nUrlValue || '').trim() !== '') {
            this.ensureFullI18nLoaded().then(() => {
                if (!this.isDisconnected && !this.trashMode && !this.navRollbackBase && this.activeFolderStyle === 'card') {
                    this.applyClientView();
                }
            }).catch(() => {});
        }

        const defaultColorScheme = ['auto', 'light', 'dark'].includes(this.colorSchemeValue) ? this.colorSchemeValue : 'auto';
        this.activeColorScheme = defaultColorScheme;
        const savedScheme = this._lsGet(`liveux_fm_color_scheme:${profKey}`) || this._lsGet('liveux_fm_color_scheme');
        const hasSavedColorScheme = (savedScheme === 'auto' || savedScheme === 'light' || savedScheme === 'dark') && savedScheme !== defaultColorScheme;
        if (hasSavedColorScheme) {
            this.activeColorScheme = savedScheme;
        }
        if (hasSavedColorScheme || Boolean(this.element?.closest?.('dialog'))) {
            this.syncColorSchemeUi();
        }

        this.boundMobileBreakpointChange = (e) => {
            if (e?.matches) {
                this.closeMobileSidebar();
            }
        };
        this.boundInspectorBreakpointChange = (e) => {
            if (this.isDisconnected) {
                return;
            }
            if (!e?.matches) {
                this.renderInspector();
            } else if (this.hasInspectorTarget) {
                this.cancelInspectorImageProbe();
                this.releaseMediaElements(this.inspectorTarget);
            }
        };
        if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
            if (caps.showFolderTree !== false && this.hasSidebarTarget) {
                const mobMql = window.matchMedia('(max-width: 767.98px)');
                if (mobMql?.addEventListener) {
                    mobMql.addEventListener('change', this.boundMobileBreakpointChange);
                    this.mobileBreakpointMql = mobMql;
                }
            }
            if (this.inspectorModeValue !== 'hidden' && this.hasInspectorTarget) {
                const inspMql = window.matchMedia('(max-width: 991.98px)');
                if (inspMql?.addEventListener) {
                    inspMql.addEventListener('change', this.boundInspectorBreakpointChange);
                    this.inspectorBreakpointMql = inspMql;
                }
            }
        }

        if (this.hasSidebarTarget && this.isMobileViewport()) {
            this.showTreeValue = false;
            this.sidebarTarget.classList.add('liveux-fm-hidden');
        }

        if (this.hasShellTarget) {
            this.shellTarget.dataset.sidebarOpen = this.hasSidebarTarget && !this.sidebarTarget.classList.contains('liveux-fm-hidden') ? 'true' : 'false';
        }
        this.syncSidebarToggleAria();

        if (this.pathValue && caps.showFolderTree !== false) {
            let acc = '';
            this.pathValue.split('/').filter(Boolean).forEach((seg) => {
                acc = acc ? `${acc}/${seg}` : seg;
                this.expandedFolders.add(`${this.volumeValue}::${acc}`);
            });
        }

        this.ensureDelegatedSurfaceListeners();
        this.syncLocaleAttributes();
        this.syncSortDirButton();
        const savedLocationProbe = (this.rememberLastDirValue && this.profileValue && !this.pathValue)
            ? this.probeSavedLocation(true)
            : null;
        const dialogRequestedBlankPath = !this.rememberLastDirValue && Boolean(this.profileValue)
            && ds?.requestedPath === '' && this.pathValue !== '';
        const dialogRequestedBlankVol = !this.rememberLastDirValue && Boolean(this.profileValue)
            && ds?.requestedVolume === '' && Boolean(this.defaultVolume) && this.volumeValue !== this.defaultVolume;
        const needsBlankReset = Boolean((dialogRequestedBlankPath || dialogRequestedBlankVol) && this.listUrlValue);
        const shouldDeferRootRender = Boolean(savedLocationProbe?.hasRestorable) || needsBlankReset;
        const willRestoreDifferentVolume = Boolean(
            (savedLocationProbe?.hasRestorable && !this.explicitVolumeRequested && savedLocationProbe.targetVol && savedLocationProbe.targetVol !== this.volumeValue)
            || dialogRequestedBlankVol,
        );
        if (!willRestoreDifferentVolume) {
            this.renderSidebarTree(false);
        }
        this.renderQuota(this.initialQuotaValue);
        const hasMatchingSsrBreadcrumbs = Boolean(
            this.hasBreadcrumbsTarget
            && this.breadcrumbsTarget.dataset?.fmSsrPath === (this.pathValue || '')
            && (this.breadcrumbsTarget.childElementCount > 0 || Boolean(this.breadcrumbsTarget.innerHTML)),
        );
        if (!hasMatchingSsrBreadcrumbs) {
            this.renderBreadcrumbs(this.buildBreadcrumbs(this.pathValue));
        }
        this.syncNavButtons();
        if (this._needsPostReconnectFetch && this.listUrlValue) {
            this._needsPostReconnectFetch = false;
            if (!shouldDeferRootRender) {
                this.refreshDirectoryAndTree({ allowFallback: true });
            }
        } else if (!shouldDeferRootRender) {
            this.applyClientView();
        }

        if (this.initialErrorValue) {
            this.showStatus(this.initialErrorValue, 'danger');
        }

        if (savedLocationProbe?.hasRestorable) {
            if (this.listUrlValue) {
                this.prefetchDirectory(savedLocationProbe.targetVol, savedLocationProbe.savedDir, { priority: 'high', allowFallback: true });
            }
            this.restoreLastVisitedLocation(true);
        } else if (!this.rememberLastDirValue && this.profileValue) {
            this.clearLastLocation();
            if (needsBlankReset) {
                Promise.resolve(this.navigateTo('', dialogRequestedBlankVol ? this.defaultVolume : this.volumeValue, false, { silent: true, allowFallback: true }))
                    .then((ok) => {
                        if (ok === false && !this.isDisconnected) {
                            this.applyClientView();
                        }
                    })
                    .catch(() => {
                        if (!this.isDisconnected) {
                            this.applyClientView();
                        }
                    });
            }
        }
    }

    _registerDisconnectCleanup(key, fn) {
        if (!this._disconnectCleanups) {
            this._disconnectCleanups = new Map();
        }
        if (typeof fn === 'function') {
            this._disconnectCleanups.set(key, fn);
        }
    }

    cancelPendingImages(root) {
        if (!root || typeof root.querySelectorAll !== 'function') {
            return;
        }
        root.querySelectorAll('img').forEach((img) => {
            if (img.complete === false) {
                try {
                    img.removeAttribute?.('src');
                    img.removeAttribute?.('srcset');
                } catch (_) { }
            }
        });
    }

    createDelegatedEvent(e, el) {
        return {
            currentTarget: el,
            target: e.target,
            relatedTarget: e.relatedTarget,
            dataTransfer: e.dataTransfer,
            shiftKey: Boolean(e.shiftKey),
            ctrlKey: Boolean(e.ctrlKey),
            metaKey: Boolean(e.metaKey),
            altKey: Boolean(e.altKey),
            key: e.key,
            keyCode: e.keyCode,
            isComposing: Boolean(e.isComposing),
            preventDefault: () => e.preventDefault?.(),
            stopPropagation: () => e.stopPropagation?.(),
        };
    }

    _bindEvents(el, elProp, handlersProp, handlers) {
        if (!el || typeof el.addEventListener !== 'function') {
            return;
        }
        for (const [ev, fn] of Object.entries(handlers)) {
            el.addEventListener(ev, fn, ev === 'error');
        }
        this[elProp] = el;
        this[handlersProp] = handlers;
    }

    _detachEvents(elProp, handlersProp) {
        const el = this[elProp];
        const handlers = this[handlersProp];
        if (el && handlers && typeof el.removeEventListener === 'function') {
            for (const [ev, fn] of Object.entries(handlers)) {
                el.removeEventListener(ev, fn, ev === 'error');
            }
        }
        this[elProp] = null;
        this[handlersProp] = null;
    }

    _folderDropHandlers(resolveTarget) {
        return {
            dragover: (e) => { const n = resolveTarget(e); if (n) { this.onFolderDragOver(this.createDelegatedEvent(e, n)); } },
            dragleave: (e) => { const n = resolveTarget(e); if (n) { this.onFolderDragLeave(this.createDelegatedEvent(e, n)); } },
            drop: (e) => { const n = resolveTarget(e); if (n) { this.onFolderDrop(this.createDelegatedEvent(e, n)); } },
        };
    }

    ensureDelegatedSurfaceListeners() {
        const caps = this.getCapabilities();
        const allowDragMove = caps.allowDragMove !== false;
        const allowDrop = allowDragMove || Boolean(caps.upload && caps.allowDropzoneUpload !== false);
        if (this.hasContentAreaTarget && this.contentAreaTarget && this._boundContentEl !== this.contentAreaTarget) {
            this._detachEvents('_boundContentEl', '_contentHandlers');
            const el = this.contentAreaTarget;
            if (typeof el.addEventListener === 'function') {
                const matchCard = (e, sel) => {
                    const n = e.target?.closest?.(sel);
                    return (n && el.contains(n) && !n.hasAttribute?.('data-action')) ? n : null;
                };
                const handlers = {
                    click: (e) => {
                        const trashBtn = e.target?.closest?.('[data-fm-trash-action]');
                        if (trashBtn && el.contains(trashBtn)) {
                            const action = trashBtn.dataset.fmTrashAction;
                            if (action === 'restore') {
                                this.restoreTrash(this.createDelegatedEvent(e, trashBtn));
                            } else if (action === 'purge') {
                                this.purgeTrash(this.createDelegatedEvent(e, trashBtn));
                            } else if (action === 'more') {
                                this.renderTrash(this._lastTrashEntries || [], (this._trashVisibleLimit || 100) + 100);
                            }
                            return;
                        }
                        const actBtn = e.target?.closest?.('[data-fm-action]');
                        if (actBtn && el.contains(actBtn)) {
                            const action = actBtn.dataset.fmAction;
                            if (action === 'more') {
                                this.openContextFromButton(this.createDelegatedEvent(e, actBtn));
                            } else if (action === 'sort-col') {
                                this.sortByColumn(this.createDelegatedEvent(e, actBtn));
                            } else if (action === 'clear-filters') {
                                this.clearFilters();
                            } else if (action === 'open-upload') {
                                this.openUploadModal();
                            } else if (action === 'open-new-folder') {
                                this.openNewFolderModal();
                            }
                            return;
                        }
                        const cb = e.target?.closest?.('input[type="checkbox"][data-fm-card-check]');
                        if (cb && el.contains(cb)) {
                            this.toggleCheckbox(this.createDelegatedEvent(e, cb));
                            return;
                        }
                        const folderCard = matchCard(e, '[data-fm-folder-card]');
                        if (folderCard) {
                            this.onFolderClick(this.createDelegatedEvent(e, folderCard));
                            return;
                        }
                        const fileCard = matchCard(e, '[data-fm-file-card]');
                        if (fileCard) {
                            this.selectFile(this.createDelegatedEvent(e, fileCard));
                        }
                    },
                    dblclick: (e) => {
                        const folderCard = matchCard(e, '[data-fm-folder-card]');
                        if (folderCard) {
                            this.onFolderDblClick(this.createDelegatedEvent(e, folderCard));
                            return;
                        }
                        const fileCard = matchCard(e, '[data-fm-file-card]');
                        if (fileCard) {
                            this.doubleClickFile(this.createDelegatedEvent(e, fileCard));
                        }
                    },
                    error: (e) => {
                        const img = e.target;
                        if (!img || img.tagName !== 'IMG' || !el.contains(img) || typeof document === 'undefined' || typeof document.createElement !== 'function') {
                            return;
                        }
                        const card = img.closest?.('[data-fm-file-card]');
                        const rawName = String(card?.dataset?.name || img.getAttribute?.('alt') || '');
                        const dotIdx = rawName.lastIndexOf('.');
                        const ext = dotIdx > 0 ? rawName.slice(dotIdx + 1) : '';
                        if (img.classList?.contains('liveux-fm-list-thumb')) {
                            const span = document.createElement('span');
                            span.className = 'liveux-fm-list-thumb-icon';
                            span.innerHTML = this.renderFileTypeSvg(ext, 22);
                            img.replaceWith(span);
                        } else if (img.parentElement?.classList?.contains('liveux-fm-stage')) {
                            img.parentElement.classList.remove('is-checker');
                            img.parentElement.innerHTML = this.renderFileTypeSvg(ext);
                        }
                    },
                };
                if (allowDragMove) {
                    handlers.dragstart = (e) => {
                        const card = matchCard(e, '[data-fm-file-card], [data-fm-folder-card]');
                        if (card) { this.onItemDragStart(this.createDelegatedEvent(e, card)); }
                    };
                    handlers.dragend = (e) => {
                        const card = matchCard(e, '[data-fm-file-card], [data-fm-folder-card]');
                        if (card) { this.onItemDragEnd(this.createDelegatedEvent(e, card)); }
                    };
                }
                if (allowDrop) {
                    Object.assign(handlers, this._folderDropHandlers((e) => matchCard(e, '[data-fm-folder-card]')));
                }
                this._bindEvents(el, '_boundContentEl', '_contentHandlers', handlers);
            }
        }
        if (this.hasTreeTarget && this.treeTarget && this._boundTreeEl !== this.treeTarget) {
            this._detachEvents('_boundTreeEl', '_treeHandlers');
            this.bindTreeSurfaceListeners(this.treeTarget, '_boundTreeEl', '_treeHandlers', allowDrop);
        }
        if (this.hasPinnedFoldersTarget && this.pinnedFoldersTarget && this._boundPinnedEl !== this.pinnedFoldersTarget) {
            this._detachEvents('_boundPinnedEl', '_pinnedHandlers');
            this.bindTreeSurfaceListeners(this.pinnedFoldersTarget, '_boundPinnedEl', '_pinnedHandlers', allowDrop);
        }
        if (this.hasBreadcrumbsTarget && this.breadcrumbsTarget && this._boundBreadcrumbsEl !== this.breadcrumbsTarget) {
            this._detachEvents('_boundBreadcrumbsEl', '_breadcrumbsHandlers');
            const el = this.breadcrumbsTarget;
            const resolveLink = (e) => {
                const link = e.target?.closest?.('.liveux-fm-crumb-link');
                return (link && el.contains(link) && !link.hasAttribute?.('data-action')) ? link : null;
            };
            const crumbHandlers = {
                click: (e) => {
                    const link = resolveLink(e);
                    if (link) {
                        e.preventDefault?.();
                        this.navigate(this.createDelegatedEvent(e, link));
                    }
                },
            };
            if (allowDrop) {
                Object.assign(crumbHandlers, this._folderDropHandlers(resolveLink));
            }
            this._bindEvents(el, '_boundBreadcrumbsEl', '_breadcrumbsHandlers', crumbHandlers);
        }
    }

    bindTreeSurfaceListeners(el, elProp, handlersProp, allowDrop = true) {
        const resolveRow = (e) => {
            const row = e.target?.closest?.('[data-tree-node]');
            return (row && el.contains(row) && !row.hasAttribute?.('data-action')) ? row : null;
        };
        const handlers = {
            click: (e) => {
                const chevron = e.target?.closest?.('.liveux-fm-tree-chevron');
                if (chevron && el.contains(chevron) && !chevron.hasAttribute?.('data-action')) {
                    this.toggleTreeBranch(this.createDelegatedEvent(e, chevron));
                    return;
                }
                const row = resolveRow(e);
                if (row) { this.navigate(this.createDelegatedEvent(e, row)); }
            },
            keydown: (e) => { const row = resolveRow(e); if (row) { this.onTreeRowKeydown(this.createDelegatedEvent(e, row)); } },
        };
        if (allowDrop) {
            Object.assign(handlers, this._folderDropHandlers(resolveRow));
        }
        this._bindEvents(el, elProp, handlersProp, handlers);
    }

    detachDelegatedSurfaceListeners() {
        this._detachEvents('_boundContentEl', '_contentHandlers');
        this._detachEvents('_boundTreeEl', '_treeHandlers');
        this._detachEvents('_boundPinnedEl', '_pinnedHandlers');
        this._detachEvents('_boundBreadcrumbsEl', '_breadcrumbsHandlers');
    }

    _getApiUrl(prop) {
        const explicit = String(this[prop] || '').trim();
        return explicit || this._derivedApiUrls?.[prop] || '';
    }

    _deriveMissingApiUrls() {
        this._derivedApiUrls = Object.create(null);
        const rawList = String(this.listUrlValue || '').trim();
        if (!rawList) {
            return;
        }
        const qIdx = rawList.indexOf('?');
        const listPath = qIdx >= 0 ? rawList.slice(0, qIdx) : rawList;
        if (!listPath.endsWith('/api/list')) {
            return;
        }
        const basePrefix = listPath.slice(0, -9);
        const caps = this.getCapabilities();
        const directUpload = this.getDirectUpload();
        const allowTree = this.showTreeValue !== false || caps.showFolderTree !== false || caps.move === true || caps.copy === true;
        const allowDirect = caps.upload !== false && directUpload.enabled === true;
        const specs = [
            ['treeUrlValue', '/api/tree', allowTree],
            ['trashUrlValue', '/api/trash', caps.trashEnabled !== false],
            ['previewTextUrlValue', '/api/preview-text', true],
            ['actionUrlValue', '/api/action', true],
            ['uploadUrlValue', '/upload', caps.upload !== false],
            ['imageEditUrlValue', '/image-edit', caps.editImage !== false],
            ['zipUrlValue', '/zip', caps.downloadZip !== false],
            ['presignUrlValue', '/upload/presign', allowDirect],
            ['presignCompleteUrlValue', '/upload/presign/complete', allowDirect],
            ['presignAbortUrlValue', '/upload/presign/abort', allowDirect],
        ];
        for (const [prop, suffix, allowed] of specs) {
            if (allowed && !String(this[prop] || '').trim()) {
                this._derivedApiUrls[prop] = `${basePrefix}${suffix}`;
            }
        }
    }

    disconnect() {
        this.isDisconnected = true;
        this.needsPostUploadRefresh = false;
        this._pendingTrashEnter = false;
        this._pendingFullscreen = false;
        for (const tk of '_dialogOpenToken _trashToggleToken _filterActionToken _refreshToken _modalOpenToken _lightboxOpenToken _statusBannerToken _fsToken _nativeFsToken _pinnedRenderToken _settingsToken _clipboardToken'.split(' ')) {
            this[tk] = (this[tk] || 0) + 1;
        }
        this._flushPendingSessionTrees();
        this._cancelSessionTreePersistTimer();
        this._invalidateTreeRowsCache();
        this._resetModalState();
        if (this._idlePrewarmHandle !== null && this._idlePrewarmHandle !== undefined) {
            if (this._idlePrewarmUsesRic && typeof window !== 'undefined' && typeof window.cancelIdleCallback === 'function') {
                window.cancelIdleCallback(this._idlePrewarmHandle);
            } else {
                clearTimeout(this._idlePrewarmHandle);
            }
            this._idlePrewarmHandle = null;
        }
        this.cancelSearchTimers();
        for (const t of 'recursiveTimer _treeSearchTimer statusTimer _itemSizeSaveTimer _hoverPrefetchTimer _marqueeResetTimer'.split(' ')) {
            clearTimeout(this[t]);
            this[t] = null;
        }
        for (const r of '_treeScrollRaf _searchRenderRaf _treeRenderRaf _editorRenderRaf _itemSizeRaf _colorPreviewRaf'.split(' ')) {
            this.cancelScheduledRender?.(r);
        }
        if (this._lightboxNextPreloadImg) {
            try { this._lightboxNextPreloadImg.removeAttribute?.('src'); } catch (_) { }
            this._lightboxNextPreloadImg = null;
        }
        this._prefetchControllers?.forEach?.((c) => { try { c.abort(); } catch (_) {} });
        for (const k of '_prefetchControllers _prefetchInFlight _prefetchMeta _safeUrlCache _serverPageCache _serverPageEtags _recursiveSearchCache _formatBytesCache _cardDomByPath _activeItemsByPath _prevSelectedPaths _prevCutPaths treeByParentCache dirCache dirMeta dirEtags treeCache treeEtags expandedFolders selectedMap imageDimsCache _intlCache _formatDateCache _pendingSessionTrees'.split(' ')) {
            this[k]?.clear?.();
        }
        if (this.svgSanitizeCache && this.svgSanitizeCache !== sharedSvgSanitizeCache) {
            this.svgSanitizeCache.clear();
        }
        for (const k of '_activeItemsSourceRef _viewFilterCache _lastPagerSig _lastFocusedBeforeModal _lastFocusedBeforeCtxMenu _lastFocusedBeforeLightbox _ctxMenuReturnFocus _settingsReturnFocus _activeTreeRow _activePinnedRow _lastTrashEntries _jsonValueCache _jsonValueOverrides _compactFileProto _postUploadScopes recursiveItems _availableVolumeNames _folderSvgCache _folderSvgCacheIconSet _fileTypeSvgCache _fileTypeSvgCacheIconSet _pendingSessionTrees imageDimsCache'.split(' ')) {
            this[k] = null;
        }
        this._postUploadCreatedDirs = false;
        this.currentDisplayedItems = [];
        this.lightboxItems = [];
        this.history = [];
        this.detachPagerListeners();
        this.detachDelegatedSurfaceListeners();
        if (this._disconnectCleanups) {
            for (const fn of this._disconnectCleanups.values()) {
                try { fn(); } catch (_) { }
            }
            this._disconnectCleanups.clear();
        }
        this.runActiveDragCleanup();
        this.dragging = null;
        this.hideDropOverlay();
        this._abortTreeFetches();
        for (const k of 'abortController trashAbortController searchAbortController zipAbortController'.split(' ')) {
            if (this[k]) {
                try { this[k].abort(); } catch (_) { }
                this[k] = null;
            }
        }
        this.cancelLightboxTextFetch();
        this._loadingScopes?.clear?.();
        if (this.hasSpinnerTarget) {
            this.spinnerTarget.classList.add('liveux-fm-hidden');
        }
        if (Array.isArray(this.uploadJobs) && this.uploadJobs.length > 0) {
            const jobsToClean = this.uploadJobs.slice();
            this.uploadJobs = [];
            this._abortDisconnectedUploadJobs(jobsToClean);
        }
        this._derivedApiUrls = null;
        this.cancelInspectorImageProbe();
        this.cancelPendingImages(this.element);
        this.releaseMediaElements(this.element);
        if (this._keydownTarget && this.boundKeydown && typeof this._keydownTarget.removeEventListener === 'function') {
            this._keydownTarget.removeEventListener('keydown', this.boundKeydown);
        }
        this._keydownTarget = null;
        if (this.boundDialogDocKeydown && typeof document !== 'undefined' && typeof document.removeEventListener === 'function') {
            document.removeEventListener('keydown', this.boundDialogDocKeydown, true);
        }
        this.boundDialogDocKeydown = null;
        if (typeof document !== 'undefined' && typeof document.removeEventListener === 'function') {
            for (const [ev, prop] of [['paste', 'boundPaste'], ['click', 'boundOutsideClick'], ['turbo:before-cache', 'boundBeforeCache']]) {
                if (this[prop]) {
                    document.removeEventListener(ev, this[prop]);
                }
            }
            this._detachFullscreenListener();
        }
        for (const [ev, prop] of [
            ['pointerover', 'boundHoverPrefetchOver'], ['pointerout', 'boundHoverPrefetchOut'],
            ['contextmenu', 'boundContextMenu'], ['pointerdown', 'boundPointerFocus'],
            ['liveux:file-manager:dialog-cancel', 'boundDialogCancel'],
            ['liveux:file-manager:dialog-opened', 'boundDialogOpened'],
            ['liveux:file-manager:dialog-closed', 'boundDialogClosed'],
        ]) {
            if (this[prop]) {
                this.element?.removeEventListener?.(ev, this[prop]);
            }
        }
        for (const [mqlKey, fnKey] of [['mobileBreakpointMql', 'boundMobileBreakpointChange'], ['inspectorBreakpointMql', 'boundInspectorBreakpointChange']]) {
            if (this[mqlKey]?.removeEventListener) {
                this[mqlKey].removeEventListener('change', this[fnKey]);
                this[mqlKey] = null;
            }
        }
        for (const [hasKey, targetKey] of [
            ['hasContextMenuTarget', 'contextMenuTarget'],
            ['hasSettingsPopoverTarget', 'settingsPopoverTarget'],
            ['hasLightboxTarget', 'lightboxTarget'],
            ['hasModalBackdropTarget', 'modalBackdropTarget'],
        ]) {
            if (this[hasKey]) {
                this[targetKey].classList.remove('is-open');
                this[targetKey].hidden = true;
            }
        }
        if (this.hasLightboxTarget) {
            this.lightboxTarget.classList.add('liveux-fm-hidden');
        }
        this.element?.classList?.remove?.('is-fullscreen');
        this.isFullscreen = false;
        this.usingNativeFullscreen = false;
        if (typeof document !== 'undefined' && document.fullscreenElement === this.element && typeof document.exitFullscreen === 'function') {
            Promise.resolve(document.exitFullscreen()).catch(() => { });
        }
        if (this.prevBodyOverflow !== null && typeof document !== 'undefined' && document.body) {
            document.body.style.overflow = this.prevBodyOverflow;
            this.prevBodyOverflow = null;
        }
    }

    releaseMediaElements(root) {
        if (!root || typeof root.querySelectorAll !== 'function') {
            return;
        }
        root.querySelectorAll('video, audio').forEach((media) => {
            try {
                media.pause?.();
                media.removeAttribute?.('src');
                media.querySelectorAll?.('source')?.forEach((s) => s.removeAttribute?.('src'));
                media.load?.();
            } catch (_) { }
        });
    }

    _closeTopOverlay(restoreFocus = true) {
        if (this.isContextMenuOpen()) {
            this.hideContextMenu(restoreFocus);
            return true;
        }
        if (this.isSettingsPopoverOpen()) {
            this.closeSettingsPopover(restoreFocus);
            return true;
        }
        if (this.isModalOpen()) {
            this.closeModal();
            return true;
        }
        if (this.isLightboxOpen()) {
            this.closeLightbox();
            return true;
        }
        if (this.isMobileSidebarOpen()) {
            this.closeMobileSidebar();
            return true;
        }
        return false;
    }

    onDialogCancel(event) {
        if (this._closeTopOverlay(true)) {
            event.preventDefault();
        }
    }

    ensureThemeCssLoaded() {
        if (typeof document === 'undefined' || !this.element || typeof this.element.querySelector !== 'function') {
            return Promise.resolve();
        }
        const themeEl = this.element.querySelector('[data-liveux-theme]');
        const theme = (themeEl?.getAttribute?.('data-liveux-theme') || '').trim();
        return ensureLazyThemeCss(theme);
    }

    ensureOverlayCssLoaded() {
        if (typeof document === 'undefined') {
            return Promise.resolve();
        }
        const win = typeof window !== 'undefined' ? window : null;
        if (win?.__liveuxFmOverlayCssLoaded) {
            return win.__liveuxFmOverlayCssPromise || Promise.resolve();
        }
        const markLoaded = () => { if (win) { win.__liveuxFmOverlayCssLoaded = true; } };
        const trackPromise = (p) => {
            const wrapped = p.finally(() => {
                if (win && win.__liveuxFmOverlayCssPromise === wrapped) {
                    win.__liveuxFmOverlayCssPromise = null;
                }
            });
            if (win) {
                win.__liveuxFmOverlayCssPromise = wrapped;
            }
            return wrapped;
        };
        if (typeof document.querySelector === 'function') {
            const existingLink = document.querySelector('link[rel="stylesheet"][href*="file-manager-bundle/styles/core"], link[rel="stylesheet"][href*="file-manager-bundle/styles/browser-overlays"]');
            if (existingLink) {
                markLoaded();
                return existingLink.sheet === null
                    ? trackPromise(waitForStylesheetLink((href) => href.includes('file-manager-bundle/styles/core') || href.includes('file-manager-bundle/styles/browser-overlays'), 200))
                    : Promise.resolve();
            }
            if (!document.querySelector('link[rel="stylesheet"][href*="file-manager-bundle/styles/browser"]:not([href*="browser-overlays"]), link[rel="stylesheet"][href*="file-manager-bundle/styles/picker"], link[rel="stylesheet"][href*="file-manager-bundle/styles/dialog"]')) {
                try {
                    const cs = win?.getComputedStyle && document.documentElement ? win.getComputedStyle(document.documentElement) : null;
                    if (cs && (cs.getPropertyValue('--liveux-fm-core-css').trim() === '1' || cs.getPropertyValue('--liveux-fm-overlays-css').trim() === '1')) {
                        markLoaded();
                        return Promise.resolve();
                    }
                } catch (_) {}
            }
        } else if (isCoreCssLoaded()) {
            markLoaded();
            return Promise.resolve();
        }
        markLoaded();
        return trackPromise(
            import('../styles/browser-overlays.css')
                .then(() => waitForStylesheetLink((href) => href.includes('file-manager-bundle/styles/browser-overlays'), 200))
                .catch(() => { if (win) { win.__liveuxFmOverlayCssLoaded = false; } }),
        );
    }

    loadActionRuntime() {
        return this._loadLazy('_actionRuntimePromise', () => import('../js/action_runtime_module.js'), '_actionRuntimeModule', { overlayCss: false, i18n: false });
    }

    ensureFullI18nLoaded() {
        const url = (this.i18nUrlValue || '').trim();
        if (!url || this._fullI18nHydrated || !this.isSafeHttpOrPathUrl(url) || (this._fullI18nFailedAt && (Date.now() - this._fullI18nFailedAt) < 30000)) {
            return Promise.resolve();
        }
        if (this._fullI18nPromise) {
            return this._fullI18nPromise;
        }
        this._fullI18nPromise = this.loadActionRuntime()
            .then((mod) => mod.ensureFullI18nLoaded(this, url))
            .catch(() => {})
            .finally(() => { this._fullI18nPromise = null; });
        return this._fullI18nPromise;
    }

    _loadLazy(promiseKey, importer, modKey = null, { overlayCss = true, i18n = true } = {}) {
        const overlayReady = typeof window !== 'undefined' && Boolean(window.__liveuxFmOverlayCssLoaded) && !window.__liveuxFmOverlayCssPromise;
        const overlayCssWait = (overlayCss && !overlayReady) ? this.ensureOverlayCssLoaded() : null;
        if (!this[promiseKey]) {
            const i18nWait = (i18n && !this._fullI18nHydrated && Boolean(this.i18nUrlValue)) ? this.ensureFullI18nLoaded() : null;
            const loadP = (i18nWait || overlayCssWait)
                ? Promise.all([importer(), i18nWait, overlayCssWait]).then(([mod]) => mod)
                : importer();
            this[promiseKey] = loadP.then((mod) => {
                if (modKey) {
                    this[modKey] = mod;
                }
                return mod;
            }).catch((err) => {
                this[promiseKey] = null;
                throw err;
            });
            return this[promiseKey];
        }
        const needI18n = i18n && !this._fullI18nHydrated && Boolean(this.i18nUrlValue);
        if (needI18n || overlayCssWait) {
            return Promise.all([this[promiseKey], needI18n ? this.ensureFullI18nLoaded() : null, overlayCssWait]).then(([mod]) => mod);
        }
        return this[promiseKey];
    }

    _callMod(modKey, loaderName, fnName, ...args) {
        if (this[modKey]) {
            return this[modKey][fnName](this, ...args);
        }
        return this[loaderName]().then((mod) => {
            if (!this.isDisconnected) {
                return mod[fnName](this, ...args);
            }
            return undefined;
        }).catch(() => undefined);
    }

    async _callLazy(loaderName, fnName, ...args) {
        try {
            const mod = await this[loaderName]();
            if (this.isDisconnected) {
                return undefined;
            }
            return await mod[fnName](this, ...args);
        } catch (_) {
            if (!this.isDisconnected) {
                this.showStatus?.(this.t('errors.action_failed'), 'danger');
            }
            return undefined;
        }
    }

    async _tryLoad(loaderName, silent = false) {
        try {
            return await this[loaderName]();
        } catch (_) {
            if (!silent && !this.isDisconnected) {
                this.showStatus?.(this.t('errors.action_failed'), 'danger');
            }
            return null;
        }
    }

    loadNavigationAsyncModule() {
        return this._loadLazy('_navigationAsyncModulePromise', () => import('../js/navigation_async_module.js'), '_navigationAsyncModule', { overlayCss: false, i18n: false });
    }

    loadSidebarAsyncModule() {
        if (this._sidebarAsyncModule) {
            return Promise.resolve(this._sidebarAsyncModule);
        }
        return this._loadLazy('_sidebarAsyncModulePromise', () => import('../js/sidebar_async_module.js'), '_sidebarAsyncModule', { overlayCss: false, i18n: false }).then((mod) => {
            const pending = this._pendingSessionTrees;
            this._pendingSessionTrees = null;
            if (pending) {
                const now = Date.now();
                pending.forEach((entry, vol) => {
                    if (entry && Array.isArray(entry.folders) && (now - Number(entry.ts || 0)) <= 60000) {
                        mod.persistSessionTree(this, vol, entry.folders, entry.etag || '');
                    }
                });
            }
            return mod;
        });
    }

    async onDialogOpened(event) {
        const openToken = (this._dialogOpenToken = (this._dialogOpenToken || 0) + 1);
        this._filterActionToken = (this._filterActionToken || 0) + 1;
        this._trashToggleToken = (this._trashToggleToken || 0) + 1;
        this._refreshToken = (this._refreshToken || 0) + 1;
        this._pendingTrashEnter = false;
        if (this.trashAbortController) {
            try {
                this.trashAbortController.abort();
            } catch (_) { }
            this.trashAbortController = null;
            if (!this.isDisconnected) {
                this.setLoading(false, 'trash');
            }
        }
        this.navToken = (this.navToken || 0) + 1;
        this.dirRequestToken = (this.dirRequestToken || 0) + 1;
        if (this.abortController) {
            try {
                this.abortController.abort();
            } catch (_) { }
            this.abortController = null;
        }
        this._abortTreeFetches();
        if (!this.isDisconnected) {
            this.setLoading(false, 'dir');
        }
        this._restoreNavRollbackBase(false, false);
        this._pendingFullscreen = false;
        this._fsToken = (this._fsToken || 0) + 1;
        this._nativeFsToken = (this._nativeFsToken || 0) + 1;
        this._modalOpenToken = (this._modalOpenToken || 0) + 1;
        this._lightboxOpenToken = (this._lightboxOpenToken || 0) + 1;
        // Perform synchronous visual cleanup immediately before awaiting the lazy module so stale
        // modals, lightboxes, menus, or selections never flash on reopen or steal dialog focus.
        this.cancelSearchTimers();
        this.cancelRecursiveSearch();
        clearTimeout(this._treeSearchTimer);
        this._treeSearchTimer = null;
        this.cancelScheduledRender?.('_treeRenderRaf');
        this.runActiveDragCleanup();
        this.dragging = null;
        this.hideDropOverlay();
        this.hideContextMenu();
        this.closeLightbox();
        this.closeModal();
        if (this.isMobileViewport()) {
            this.closeMobileSidebar();
        }
        this.closeSettingsPopover();
        this.isFullscreen = false;
        this.syncFullscreenButton();
        if ((this.selectedMap && this.selectedMap.size > 0) || (this._prevSelectedPaths && this._prevSelectedPaths.size > 0)) {
            this.clearSelection();
        }

        const mod = await this._tryLoad('loadNavigationAsyncModule');
        if (!mod || this.isDisconnected || this._dialogOpenToken !== openToken) {
            return;
        }
        return mod.onDialogOpened(this, event, openToken);
    }

    isSinglePickerMode() {
        return Boolean(this.modeValue && this.modeValue !== 'inline' && this.multipleValue === false);
    }

    syncTrashUi() {
        this.syncTrashButton();
        this.syncActiveTreeNode();
        this.syncClipboardUi();
        this.syncTrashToolbarState();
    }

    syncTrashToolbarState() {
        const inTrash = Boolean(this.trashMode);
        if (this.hasNewFolderBtnTarget) {
            this.newFolderBtnTarget.disabled = inTrash;
        }
        if (this.hasUploadBtnTarget) {
            this.uploadBtnTarget.disabled = inTrash;
        }
        if (this.hasSortBySelectTarget) {
            this.sortBySelectTarget.disabled = inTrash;
        }
        if (this.hasSortDirBtnTarget) {
            this.sortDirBtnTarget.disabled = inTrash;
        }
    }

    // Trash is only ever active after trash_module.js loaded (enterTrashMode lives there).
    exitTrashAndRestoreView() {
        return this._callMod('_trashModule', 'loadTrashModule', 'exitTrashAndRestoreView');
    }

    registerDragCleanup(fn) {
        this.runActiveDragCleanup();
        this.activeDragCleanup = typeof fn === 'function' ? fn : null;
    }

    runActiveDragCleanup() {
        if (typeof this.activeDragCleanup === 'function') {
            const fn = this.activeDragCleanup;
            this.activeDragCleanup = null;
            try {
                fn();
            } catch (_) { }
        }
    }

    cacheKey(volume, path) {
        return `${volume || ''}::${path || ''}`;
    }

    setDirCache(key, items) {
        if (!this.dirCache) {
            this.dirCache = new Map();
        }
        if (this.dirCache.has(key)) {
            this.dirCache.delete(key);
        }
        while (this.dirCache.size >= 64) {
            const oldestKey = this.dirCache.keys().next().value;
            if (oldestKey === undefined) {
                break;
            }
            this.dirCache.delete(oldestKey);
            this.dirMeta?.delete?.(oldestKey);
            this.dirEtags?.delete?.(oldestKey);
        }
        this.dirCache.set(key, items);
    }

    _memoJsonValue(propName, attrSuffix, fallback) {
        if (this._jsonValueOverrides && Object.prototype.hasOwnProperty.call(this._jsonValueOverrides, propName)) {
            return this._jsonValueOverrides[propName];
        }
        if (this.element && typeof this.element.getAttribute === 'function') {
            const raw = this.element.getAttribute(`data-${CTRL}-${attrSuffix}-value`);
            if (raw !== null) {
                if (!this._jsonValueCache) {
                    this._jsonValueCache = Object.create(null);
                }
                const cached = this._jsonValueCache[propName];
                if (cached && cached.raw === raw) {
                    return cached.val;
                }
                try {
                    const parsed = JSON.parse(raw);
                    this._jsonValueCache[propName] = { raw, val: parsed };
                    return parsed;
                } catch (_) {
                    this._jsonValueCache[propName] = { raw, val: fallback };
                    return fallback;
                }
            }
        }
        const val = this[propName];
        return val ?? fallback;
    }

    getI18n() {
        return this._memoJsonValue('i18nValue', 'i18n', {}) || {};
    }

    getIconSet() {
        return this._memoJsonValue('iconSetValue', 'icon-set', {}) || {};
    }

    getCapabilities() {
        const raw = this._memoJsonValue('capabilitiesValue', 'capabilities', {}) || {};
        if (this.element?.dataset?.fmCapsSparse !== '1') {
            return raw;
        }
        if (this._mergedCapsRawRef === raw && this._mergedCapsCache) {
            return this._mergedCapsCache;
        }
        this._mergedCapsRawRef = raw;
        this._mergedCapsCache = { ...DEFAULT_CAPABILITIES, ...raw };
        return this._mergedCapsCache;
    }

    getDirectUpload() {
        return this._memoJsonValue('directUploadValue', 'direct-upload', {}) || {};
    }

    getImageConstraints() {
        return this._memoJsonValue('imageConstraintsValue', 'image-constraints', {}) || {};
    }

    getPerPageOptions() {
        const opts = this._memoJsonValue('perPageOptionsValue', 'per-page-options', [24, 48, 96]);
        return Array.isArray(opts) ? opts : [24, 48, 96];
    }

    t(key, params = null) {
        const dict = this.getI18n();
        const raw = Object.prototype.hasOwnProperty.call(dict, key) ? dict[key] : key;
        const text = typeof raw === 'string' ? raw : String(key);
        if (!params) {
            return text;
        }
        const entries = Object.entries(params);
        if (entries.length === 0) {
            return text;
        }
        const tokenMap = Object.create(null);
        for (const [k, v] of entries) {
            const token = k.startsWith('%') && k.endsWith('%') ? k : `%${k}%`;
            tokenMap[token] = String(v ?? '');
        }
        return text.replace(/%[a-zA-Z0-9_]+%/g, (match) => (
            Object.prototype.hasOwnProperty.call(tokenMap, match) ? tokenMap[match] : match
        ));
    }

    bcp47Locale(rawLocale = this.localeValue) {
        const resolved = canonicalBcp47Locale(rawLocale);
        return resolved || undefined;
    }

    isRtlLocale(rawLocale = this.localeValue) {
        return checkRtlLocale(rawLocale);
    }

    isRtl() {
        const dirEl = this.element?.closest?.('[dir]');
        const explicitDir = String(dirEl?.getAttribute?.('dir') || dirEl?.dir || '').toLowerCase();
        if (explicitDir === 'rtl') {
            if (dirEl === this.element && this._autoDirApplied && this.localeValue) {
                const parentDirEl = this.element?.parentElement?.closest?.('[dir]');
                const parentDir = String(parentDirEl?.getAttribute?.('dir') || parentDirEl?.dir || '').toLowerCase();
                if (parentDir === 'rtl') {
                    return true;
                }
                return this.isRtlLocale(this.localeValue);
            }
            return true;
        }
        if (explicitDir === 'ltr' && !(dirEl === this.element && this._autoDirApplied && this.localeValue)) {
            return false;
        }
        return this.isRtlLocale(this.localeValue);
    }

    syncLocaleAttributes() {
        if (!this.element) {
            return;
        }
        const dirVal = this.isRtl() ? 'rtl' : 'ltr';
        this.element.dir = dirVal;
        this.element.setAttribute?.('dir', dirVal);
        this._autoDirApplied = true;
        const bcp = this.bcp47Locale();
        if (bcp) {
            this.element.lang = bcp;
            this.element.setAttribute?.('lang', bcp);
        }
    }

    getCollator() {
        const rawLoc = String(this.localeValue || '');
        if (this._collator && this._collatorLocale === rawLoc) {
            return this._collator;
        }
        const bcp = this.bcp47Locale(rawLoc);
        try {
            this._collator = new Intl.Collator(bcp, { numeric: true, sensitivity: 'base' });
        } catch (_) {
            this._collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
        }
        this._collatorLocale = rawLoc;
        return this._collator;
    }

    foldSearch(val) {
        const s = String(val || '');
        if (s === '' || /^[\x20-\x7E]*$/.test(s)) {
            return s.toLowerCase();
        }
        return s
            .normalize('NFC')
            .replace(/[\uFF01-\uFF5E]/g, (ch) => String.fromCharCode(ch.charCodeAt(0) - 0xFEE0))
            .replace(/^[#＃]/, '#')
            .toLowerCase()
            .replace(/\u0307/g, '')
            .replace(/ı/g, 'i')
            .replace(/ß/g, 'ss')
            .replace(/ς/g, 'σ');
    }

    parseLocalizedInt(raw) {
        const normalized = String(raw ?? '')
            .replace(/[\uFF10-\uFF19]/g, (ch) => String(ch.charCodeAt(0) - 0xFF10))
            .replace(/[\u0660-\u0669]/g, (ch) => String(ch.charCodeAt(0) - 0x0660))
            .replace(/[\u06F0-\u06F9]/g, (ch) => String(ch.charCodeAt(0) - 0x06F0))
            .replace(/[\u0966-\u096F]/g, (ch) => String(ch.charCodeAt(0) - 0x0966))
            .replace(/[\u09E6-\u09EF]/g, (ch) => String(ch.charCodeAt(0) - 0x09E6))
            .replace(/[\u0E50-\u0E59]/g, (ch) => String(ch.charCodeAt(0) - 0x0E50))
            .replace(/[\s\u00A0\u202F\u066C,.'’]/g, '');

        return parseInt(normalized, 10);
    }

    isRecursiveQueryReady(query = this.searchQuery) {
        const clean = String(query || '').replace(/^[#＃]+/, '').trim();
        return clean.length >= 2 || /[^\u0000-\u007F]/.test(clean);
    }

    unitLabel(key, fallback) {
        const dict = this.getI18n();
        if (Object.prototype.hasOwnProperty.call(dict, key) && typeof dict[key] === 'string' && dict[key].trim() !== '') {
            return dict[key];
        }
        return fallback;
    }

    _cacheSet(prop, key, val, max = 512, evict = 128) {
        const map = this[prop] || (this[prop] = new Map());
        if (map.size >= max) {
            if (evict >= max) {
                map.clear();
            } else {
                let removed = 0;
                for (const k of map.keys()) {
                    map.delete(k);
                    if (++removed >= evict) {
                        break;
                    }
                }
            }
        }
        map.set(key, val);
        return val;
    }

    _getIntl(cacheKey, factory) {
        if (this._intlCache?.has(cacheKey)) {
            return this._intlCache.get(cacheKey);
        }
        let fmt = null;
        try { fmt = factory(); } catch (_) { }
        return this._cacheSet('_intlCache', cacheKey, fmt, 32, 32);
    }

    getNumberFormatter(decimals = 0, useGrouping = true) {
        const bcp = this.bcp47Locale();
        return this._getIntl(`num:${bcp || 'default'}:${decimals}:${useGrouping ? 1 : 0}`, () => (
            decimals > 0
                ? new Intl.NumberFormat(bcp, { minimumFractionDigits: decimals, maximumFractionDigits: decimals, useGrouping })
                : new Intl.NumberFormat(bcp, { useGrouping })
        ));
    }

    getDateTimeFormatter(dateStyle = 'short', timeStyle = 'short', legacyNumeric = false) {
        const bcp = this.bcp47Locale();
        return this._getIntl(`dt:${bcp || 'default'}:${legacyNumeric ? 'legacy' : `${dateStyle}:${timeStyle}`}`, () => (
            legacyNumeric
                ? new Intl.DateTimeFormat(bcp, { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
                : new Intl.DateTimeFormat(bcp, { dateStyle, timeStyle })
        ));
    }

    formatNumber(num, useGrouping = true) {
        const val = Number(num);
        if (!Number.isFinite(val)) {
            return '0';
        }
        const fmt = this.getNumberFormatter(0, useGrouping);
        return fmt ? fmt.format(val) : String(val);
    }

    formatDateTime(timestamp, dateStyle = 'short', timeStyle = 'short') {
        const raw = Number(timestamp);
        if (!Number.isFinite(raw) || raw <= 0) {
            return '—';
        }
        const ms = raw > 1e12 ? raw : raw * 1000;
        const date = new Date(ms);
        if (Number.isNaN(date.getTime())) {
            return '—';
        }
        const fmt = this.getDateTimeFormatter(dateStyle, timeStyle, false);
        if (fmt) {
            try {
                return fmt.format(date);
            } catch (_) { }
        }
        const pad = (n) => String(n).padStart(2, '0');
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
    }

    syncSortDirButton() {
        if (!this.hasSortDirBtnTarget) {
            return;
        }
        const dir = (this.sortDir || this.sortDirValue) === 'desc' ? 'desc' : 'asc';
        const label = this.t(dir === 'desc' ? 'sort.desc' : 'sort.asc');
        this.sortDirBtnTarget.textContent = dir === 'asc' ? '↑' : '↓';
        this.sortDirBtnTarget.title = label;
        this.sortDirBtnTarget.setAttribute?.('aria-label', label);
    }

    stopPropagation(event) {
        event.stopPropagation();
    }

    // Backdrop close requires mousedown AND click to both target the backdrop itself
    // (prevents closing when a text selection drag started inside the card ends on the backdrop).
    onModalBackdropMouseDown(event) {
        this.modalBackdropMouseDown = Boolean(event) && event.target === event.currentTarget;
    }

    consumeBackdropGesture(event) {
        const startedOnBackdrop = this.modalBackdropMouseDown === true;
        this.modalBackdropMouseDown = false;
        return startedOnBackdrop && Boolean(event) && event.target === event.currentTarget;
    }

    closeModalFromBackdrop(event) {
        if (this.consumeBackdropGesture(event)) {
            this.closeModal();
        }
    }

    closeLightboxFromBackdrop(event) {
        if (this.consumeBackdropGesture(event)) {
            this.closeLightbox();
        }
    }

    // =========================================================================
    // 0ms Client-Side UI Toggles (ZERO HTTP Requests)
    // =========================================================================
    isMobileViewport() {
        if (this.mobileBreakpointMql) {
            return Boolean(this.mobileBreakpointMql.matches);
        }
        return typeof window !== 'undefined'
            && typeof window.matchMedia === 'function'
            && window.matchMedia('(max-width: 767.98px)').matches;
    }

    isMobileSidebarOpen() {
        return Boolean(
            this.isMobileViewport()
            && this.hasSidebarTarget
            && this.showTreeValue
            && !this.sidebarTarget.classList.contains('liveux-fm-hidden'),
        );
    }

    closeMobileSidebar() {
        if (!this.hasSidebarTarget) {
            return;
        }
        const hadFocusInside = typeof document !== 'undefined'
            && Boolean(document.activeElement && this.sidebarTarget.contains?.(document.activeElement));
        this.showTreeValue = false;
        this.sidebarTarget.classList.add('liveux-fm-hidden');
        if (this.hasShellTarget) {
            this.shellTarget.dataset.sidebarOpen = 'false';
        }
        this.syncSidebarToggleAria();
        if (hadFocusInside) {
            this._restoreSidebarFocus();
        }
    }

    _restoreSidebarFocus() {
        const toggleBtn = Array.from(this.element?.querySelectorAll?.('[data-action*="#toggleSidebar"]') || [])
            .find((el) => this._isFocusTargetVisible(el));
        if (toggleBtn) {
            toggleBtn.focus?.({ preventScroll: true });
        } else {
            this.restoreRootFocus?.();
        }
    }

    syncSidebarToggleAria() {
        const open = this.hasSidebarTarget && !this.sidebarTarget.classList.contains('liveux-fm-hidden') ? 'true' : 'false';
        this.element?.querySelectorAll?.('[data-action*="#toggleSidebar"]')?.forEach?.((btn) => {
            btn.setAttribute?.('aria-expanded', open);
        });
    }

    toggleSidebar() {
        if (!this.hasSidebarTarget) {
            return;
        }
        const hadFocusInside = typeof document !== 'undefined'
            && Boolean(document.activeElement && this.sidebarTarget.contains?.(document.activeElement));
        this.showTreeValue = !this.showTreeValue;
        this.sidebarTarget.classList.toggle('liveux-fm-hidden', !this.showTreeValue);
        if (this.hasShellTarget) {
            this.shellTarget.dataset.sidebarOpen = this.showTreeValue ? 'true' : 'false';
        }
        this.syncSidebarToggleAria();
        if (this.showTreeValue) {
            this.renderSidebarTree(false, { force: true });
            if (!this.treeCache.has(this.volumeValue)) {
                this.refreshFullTree(true);
            }
        } else if (hadFocusInside) {
            this._restoreSidebarFocus();
        }
    }

    onItemSizeInput(event) {
        const val = parseInt(event?.currentTarget?.value, 10);
        if (!Number.isNaN(val)) {
            return this._callMod('_crudModalsModule', 'loadCrudModalsModule', 'onItemSizeInput', val);
        }
    }

    syncItemSizeUi() {
        const px = Math.max(96, Math.min(320, this.activeItemSize || 158));
        const listThumb = Math.max(22, Math.min(54, Math.round(px * 0.2)));
        if (this.hasShellTarget) {
            this.shellTarget.dataset.sizeTier = px <= 132 ? 'compact' : 'normal';
            this.shellTarget.style.setProperty('--liveux-fm-card-min', `${px}px`);
            this.shellTarget.style.setProperty('--liveux-fm-list-thumb', `${listThumb}px`);
            if (this.cardAspectRatioValue) {
                this.shellTarget.style.setProperty('--liveux-fm-card-aspect', this.cardAspectRatioValue);
                const aspectFactor = Object.prototype.hasOwnProperty.call(CARD_ASPECT_FACTORS, this.cardAspectRatioValue)
                    ? CARD_ASPECT_FACTORS[this.cardAspectRatioValue]
                    : '0.75';
                this.shellTarget.style.setProperty('--liveux-fm-card-aspect-factor', aspectFactor);
            }
        }
        if (this.hasItemSizeSliderTarget) {
            this.itemSizeSliderTarget.value = String(px);
        }
        if (this.hasItemSizeLabelTarget) {
            this.itemSizeLabelTarget.textContent = `${px}px`;
        }
    }

    setFolderStyle(event) {
        return this._callMod('_crudModalsModule', 'loadCrudModalsModule', 'setFolderStyle', event?.currentTarget?.dataset?.folderStyle);
    }

    syncFolderStyleUi() {
        if (this.hasShellTarget) {
            this.shellTarget.dataset.folderStyle = this.activeFolderStyle;
        }
        if (this.hasFolderStyleButtonsTarget) {
            this.folderStyleButtonsTarget.querySelectorAll('button').forEach((btn) => {
                const active = btn.dataset.folderStyle === this.activeFolderStyle;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        }
    }

    setColorScheme(event) {
        return this._callMod('_crudModalsModule', 'loadCrudModalsModule', 'setColorScheme', event?.currentTarget?.dataset?.scheme);
    }

    syncColorSchemeUi() {
        const scheme = this.activeColorScheme || 'auto';
        if (this.element) {
            this.element.setAttribute('data-fm-color-scheme', scheme);
            const dialog = this.element.closest?.('dialog');
            if (dialog) {
                dialog.setAttribute('data-fm-color-scheme', scheme);
            }
        }
        if (this.hasColorSchemeButtonsTarget) {
            this.colorSchemeButtonsTarget.querySelectorAll('button').forEach((btn) => {
                const active = btn.dataset.scheme === scheme;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        }
    }

    cancelSearchTimers() {
        if (this.serverSearchTimer) {
            clearTimeout(this.serverSearchTimer);
            this.serverSearchTimer = null;
        }
        if (this._clientSearchTimer) {
            clearTimeout(this._clientSearchTimer);
            this._clientSearchTimer = null;
        }
        this.cancelScheduledRender?.('_searchRenderRaf');
    }

    cancelRecursiveSearch() {
        if (this.recursiveTimer) {
            clearTimeout(this.recursiveTimer);
            this.recursiveTimer = null;
        }
        if (this.searchAbortController) {
            this.searchAbortController.abort();
            this.searchAbortController = null;
            if (!this.isDisconnected) {
                this.setLoading(false, 'search');
            }
        }
        this.searchRequestToken = (this.searchRequestToken || 0) + 1;
        this.recursiveItems = null;
    }

    clearFilters() {
        return this._callFilterNav('clearFilters');
    }

    _trackPreDrag(onMove, onEnd) {
        let cancelled = false;
        const detach = () => {
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', cancel);
            window.removeEventListener('blur', cancel);
        };
        const cancel = (endEvt = null) => {
            if (cancelled) {
                return;
            }
            cancelled = true;
            detach();
            onEnd?.(endEvt);
        };
        this.registerDragCleanup(() => cancel(null));
        document.addEventListener('mousemove', onMove);
        document.addEventListener('mouseup', cancel, { once: true });
        window.addEventListener('blur', cancel, { once: true });
        return { isCancelled: () => cancelled, detach, cancel };
    }

    startSidebarResize(event) {
        if (this._dragDropModule) {
            this._dragDropModule.handleSidebarResize(this, event);
            return;
        }
        if (!this.hasSidebarTarget || (typeof event?.button === 'number' && event.button !== 0)) {
            return;
        }
        event.preventDefault();
        const meta = { resizer: event.currentTarget, startX: event.clientX, startWidth: this.sidebarTarget.getBoundingClientRect().width, dirFactor: this.isRtl() ? -1 : 1 };
        let latestClientX = meta.startX;
        const tracker = this._trackPreDrag(
            (e) => { latestClientX = e.clientX; },
            (endEvt) => {
                if (endEvt && latestClientX !== meta.startX && !this.isDisconnected && this.hasSidebarTarget) {
                    const finalW = Math.min(480, Math.max(175, Math.round(meta.startWidth + (latestClientX - meta.startX) * meta.dirFactor)));
                    this.sidebarTarget.style.width = `${finalW}px`;
                    try { localStorage.setItem('liveux_fm_sidebar_width', String(finalW)); } catch (_) { }
                }
            },
        );
        this.loadDragDropModule({ i18n: false }).then((mod) => {
            tracker.detach();
            if (!tracker.isCancelled() && !this.isDisconnected) {
                mod.startSidebarResize(this, { ...meta, latestClientX });
            }
        }).catch(() => tracker.cancel(null));
    }

    closeSettingsPopover(restoreFocus = false) {
        this._settingsToken = (this._settingsToken || 0) + 1;
        if (!this.isSettingsPopoverOpen()) {
            return;
        }
        if (this.hasSettingsPopoverTarget) {
            const settingsHadFocus = typeof document !== 'undefined' && Boolean(this.settingsPopoverTarget.contains?.(document.activeElement));
            this.settingsPopoverTarget.classList.remove('is-open');
            this.settingsPopoverTarget.hidden = true;
            if (settingsHadFocus && !restoreFocus) {
                this._settingsReturnFocus = { el: this.element?.querySelector?.('[data-action*="#toggleSettings"]') || null, at: Date.now() };
            }
        }
        const trigger = this.element?.querySelector?.('[data-action*="#toggleSettings"]');
        trigger?.setAttribute?.('aria-expanded', 'false');
        if (restoreFocus && trigger && typeof trigger.focus === 'function') {
            try {
                trigger.focus({ preventScroll: true });
            } catch (_) {
                trigger.focus();
            }
        }
    }

    async toggleSettings(event) {
        event.stopPropagation();
        this.hideContextMenu();
        if (!this.hasSettingsPopoverTarget) {
            return;
        }
        const pop = this.settingsPopoverTarget;
        const trigger = event.currentTarget;
        if (pop.classList.contains('is-open')) {
            this.closeSettingsPopover();
            return;
        }
        const token = (this._settingsToken = (this._settingsToken || 0) + 1);
        const mod = await this._tryLoad('loadCrudModalsModule');
        if (!mod || this.isDisconnected || token !== this._settingsToken) {
            return;
        }
        mod.openSettingsPopover(this, trigger);
    }

    toggleTreeLines(event) {
        return this._callMod('_crudModalsModule', 'loadCrudModalsModule', 'toggleTreeLines', Boolean(event?.currentTarget?.checked));
    }

    toggleThumbnails(event) {
        return this._callMod('_crudModalsModule', 'loadCrudModalsModule', 'toggleThumbnails', Boolean(event?.currentTarget?.checked));
    }

    setViewMode(event) {
        const view = event.currentTarget.dataset.view || 'grid';
        if (this.viewModeValue === view) {
            return;
        }
        this.viewModeValue = view;
        if (this.hasViewButtonsTarget) {
            this.viewButtonsTarget.querySelectorAll('button').forEach((btn) => {
                const isActive = btn.dataset.view === view;
                btn.classList.toggle('is-active', isActive);
                btn.setAttribute?.('aria-pressed', isActive ? 'true' : 'false');
            });
        }
        if (!this.trashMode && !this.navRollbackBase) {
            this.applyClientView();
        }
    }

    _cancelPendingTrashEnter() {
        if (!this._pendingTrashEnter || this.trashMode) {
            return;
        }
        this._pendingTrashEnter = false;
        this._trashToggleToken = (this._trashToggleToken || 0) + 1;
        if (this.trashAbortController) {
            try {
                this.trashAbortController.abort();
            } catch (_) { }
            this.trashAbortController = null;
            if (!this.isDisconnected) {
                this.setLoading(false, 'trash');
            }
        }
    }

    async _callFilterNav(fnName, getArgs = null, reportError = true) {
        this._cancelPendingTrashEnter();
        const token = (this._filterActionToken = (this._filterActionToken || 0) + 1);
        const startNav = this.navToken || 0;
        const startTrash = Boolean(this.trashMode);
        try {
            const mod = this._navigationAsyncModule || await this.loadNavigationAsyncModule();
            if (this.isDisconnected || token !== this._filterActionToken || (this.navToken || 0) !== startNav || Boolean(this.trashMode) !== startTrash) {
                return undefined;
            }
            const args = typeof getArgs === 'function' ? getArgs() : [];
            return await mod[fnName](this, ...args);
        } catch (_) {
            if (reportError && !this.isDisconnected) {
                this.showStatus?.(this.t('errors.action_failed'), 'danger');
            }
            return undefined;
        }
    }

    setTypeFilter(event) {
        const filter = event?.currentTarget?.value || event?.currentTarget?.dataset?.filter || 'all';
        this.typeFilterValue = filter;
        this.pageValue = 1;
        if (this.hasTypeFiltersTarget) {
            if (this.typeFiltersTarget.tagName === 'SELECT') {
                this.typeFiltersTarget.value = filter;
            } else {
                this.typeFiltersTarget.querySelectorAll('button').forEach((btn) => {
                    const active = btn.dataset.filter === filter;
                    btn.classList.toggle('is-active', active);
                    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
                });
            }
        }
        return this._callFilterNav('setTypeFilter', () => [filter]);
    }

    toggleRecursiveSearch() {
        const next = !this.recursiveSearch;
        this.recursiveSearch = next;
        this.pageValue = 1;
        if (this.hasRecursiveSearchBtnTarget) {
            this.recursiveSearchBtnTarget.classList.toggle('is-active', next);
            this.recursiveSearchBtnTarget.setAttribute?.('aria-pressed', next ? 'true' : 'false');
        }
        return this._callFilterNav('toggleRecursiveSearch', () => [next]);
    }

    cancelScheduledRender(rafProp) {
        const handle = this[rafProp];
        if (handle !== null && handle !== undefined) {
            if (typeof cancelAnimationFrame === 'function') {
                cancelAnimationFrame(handle);
            }
            this[rafProp] = null;
        }
    }

    scheduleCoalescedRender(rafProp, callback) {
        this.cancelScheduledRender(rafProp);
        if (typeof requestAnimationFrame === 'function') {
            this[rafProp] = requestAnimationFrame(() => {
                this[rafProp] = null;
                if (!this.isDisconnected) {
                    callback();
                }
            });
            return;
        }
        callback();
    }

    onSearchInput(event) {
        if (event?.isComposing) {
            return;
        }
        const inputEl = event?.currentTarget || (this.hasSearchInputTarget ? this.searchInputTarget : null);
        const capturedValue = String(inputEl?.value ?? '');
        const trimmed = capturedValue.trim();
        this.rawSearchQuery = trimmed.normalize('NFC').replace(/^＃/, '#');
        this.searchQuery = typeof this.foldSearch === 'function' ? this.foldSearch(trimmed) : trimmed.toLowerCase();
        this.pageValue = 1;
        return this._callFilterNav('onSearchInput', () => [
            (inputEl && inputEl.isConnected !== false && typeof inputEl.value === 'string') ? inputEl.value : capturedValue,
        ], false);
    }

    async fetchRecursiveSearch() {
        const wasRecursive = Boolean(this.recursiveSearch);
        const expectedToken = this.searchRequestToken || 0;
        const mod = await this._tryLoad('loadNavigationAsyncModule');
        if (!mod || this.isDisconnected || (wasRecursive && !this.recursiveSearch) || (this.searchRequestToken || 0) !== expectedToken) {
            return;
        }
        return mod.fetchRecursiveSearch(this, expectedToken, wasRecursive);
    }

    _applySortOrPerPageView() {
        if (this.navRollbackBase) {
            return;
        }
        if (
            this.recursiveSearch
            && this.isRecursiveQueryReady()
            && this.recursiveItems === null
            && !this.searchAbortController
            && !this.recursiveTimer
            && this.listUrlValue
        ) {
            if (this.abortController) {
                try {
                    this.abortController.abort();
                } catch (_) { }
                this.abortController = null;
                this.dirRequestToken = (this.dirRequestToken || 0) + 1;
                if (!this.isDisconnected) {
                    this.setLoading(false, 'dir');
                }
            }
            this.ensureOverlayCssLoaded?.();
            this.fetchRecursiveSearch();
            return;
        }
        if (this.isServerPaginatedDirectory()) {
            this.fetchServerPage(1);
            return;
        }
        this.applyClientView();
    }

    setPerPage(event) {
        if (this.trashMode) {
            return;
        }
        this._cancelPendingTrashEnter();
        this._filterActionToken = (this._filterActionToken || 0) + 1;
        this.perPageValue = parseInt(event.currentTarget.value, 10) || 24;
        this.pageValue = 1;
        this._applySortOrPerPageView();
    }

    setSortBy(event) {
        if (this.trashMode) {
            return;
        }
        this._cancelPendingTrashEnter();
        this._filterActionToken = (this._filterActionToken || 0) + 1;
        this.sortByValue = event.currentTarget.value || 'name';
        this.pageValue = 1;
        this._applySortOrPerPageView();
    }

    sortByColumn(event) {
        if (this.trashMode) {
            return;
        }
        const col = event?.currentTarget?.dataset?.sortCol;
        if (!col) {
            return;
        }
        return this._callFilterNav('sortByColumn', () => [col]);
    }

    toggleSortDir() {
        if (this.trashMode) {
            return;
        }
        this._cancelPendingTrashEnter();
        this._filterActionToken = (this._filterActionToken || 0) + 1;
        this.sortDirValue = this.sortDirValue === 'asc' ? 'desc' : 'asc';
        this.syncSortDirButton();
        this.pageValue = 1;
        this._applySortOrPerPageView();
    }

    _detachFullscreenListener() {
        if (this._fullscreenListenerAttached && this.boundFullscreenChange && typeof document !== 'undefined' && typeof document.removeEventListener === 'function') {
            document.removeEventListener('fullscreenchange', this.boundFullscreenChange);
            this._fullscreenListenerAttached = false;
        }
    }

    onNativeFullscreenChange() {
        if (this._navigationAsyncModule) {
            return this._navigationAsyncModule.onNativeFullscreenChange(this);
        }
        if (!this.element || this.element.closest?.('dialog')) {
            return undefined;
        }
        const nativeActive = Boolean(
            typeof document !== 'undefined'
            && document.fullscreenElement
            && (document.fullscreenElement === this.element || this.element.contains?.(document.fullscreenElement)),
        );
        if (!nativeActive && this.usingNativeFullscreen) {
            this._pendingFullscreen = false;
            this._fsToken = (this._fsToken || 0) + 1;
            this._nativeFsToken = (this._nativeFsToken || 0) + 1;
            this.usingNativeFullscreen = false;
            this._detachFullscreenListener();
            this.isFullscreen = false;
            this.element.classList?.remove?.('is-fullscreen');
            if (this.prevBodyOverflow !== null && typeof document !== 'undefined' && document.body?.style) {
                document.body.style.overflow = this.prevBodyOverflow;
                this.prevBodyOverflow = null;
            }
            this.syncFullscreenButton();
        }
        return undefined;
    }

    toggleFullscreen() {
        if (this._navigationAsyncModule) {
            return this._navigationAsyncModule.toggleFullscreen(this);
        }
        if (this._pendingFullscreen) {
            this._pendingFullscreen = false;
            this._fsToken = (this._fsToken || 0) + 1;
            this._nativeFsToken = (this._nativeFsToken || 0) + 1;
            this.usingNativeFullscreen = false;
            this._detachFullscreenListener();
            if (typeof document !== 'undefined' && document.fullscreenElement === this.element && typeof document.exitFullscreen === 'function') {
                Promise.resolve(document.exitFullscreen()).catch(() => { });
            }
            return undefined;
        }
        this._pendingFullscreen = true;
        const fsToken = (this._fsToken = (this._fsToken || 0) + 1);
        this.ensureOverlayCssLoaded?.();
        if (!this.isFullscreen && this.element && !this.element.closest?.('dialog') && typeof this.element.requestFullscreen === 'function') {
            try {
                let ancestor = this.element.parentElement;
                let hasFixedAncestor = false;
                while (ancestor && ancestor !== document.documentElement && ancestor !== document.body) {
                    const cs = typeof getComputedStyle === 'function' ? getComputedStyle(ancestor) : null;
                    if (cs && (
                        (cs.transform && cs.transform !== 'none')
                        || (cs.filter && cs.filter !== 'none')
                        || (cs.perspective && cs.perspective !== 'none')
                        || (cs.backdropFilter && cs.backdropFilter !== 'none')
                        || (cs.contain && (cs.contain.includes('layout') || cs.contain.includes('paint') || cs.contain.includes('strict') || cs.contain.includes('content')))
                    )) {
                        hasFixedAncestor = true;
                        break;
                    }
                    ancestor = ancestor.parentElement;
                }
                if (hasFixedAncestor) {
                    this.usingNativeFullscreen = true;
                    if (!this._fullscreenListenerAttached && typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
                        if (!this.boundFullscreenChange) {
                            this.boundFullscreenChange = this.onNativeFullscreenChange.bind(this);
                        }
                        document.addEventListener('fullscreenchange', this.boundFullscreenChange);
                        this._fullscreenListenerAttached = true;
                    }
                    const nativeFsToken = (this._nativeFsToken = (this._nativeFsToken || 0) + 1);
                    Promise.resolve(this.element.requestFullscreen()).then(() => {
                        if (nativeFsToken !== this._nativeFsToken) {
                            if ((this.isDisconnected || (!this.isFullscreen && !this._pendingFullscreen))
                                && typeof document !== 'undefined'
                                && document.fullscreenElement === this.element
                                && typeof document.exitFullscreen === 'function') {
                                Promise.resolve(document.exitFullscreen()).catch(() => { });
                            }
                            return;
                        }
                        if (this.isDisconnected || (!this.isFullscreen && !this._pendingFullscreen)) {
                            this.usingNativeFullscreen = false;
                            this._detachFullscreenListener();
                            if (typeof document !== 'undefined' && document.fullscreenElement === this.element && typeof document.exitFullscreen === 'function') {
                                Promise.resolve(document.exitFullscreen()).catch(() => { });
                            }
                        }
                    }).catch(() => {
                        if (nativeFsToken !== this._nativeFsToken) {
                            return;
                        }
                        if (typeof document === 'undefined' || document.fullscreenElement !== this.element) {
                            this.usingNativeFullscreen = false;
                            this._detachFullscreenListener();
                        }
                    });
                }
            } catch (_) { }
        }
        return this.loadNavigationAsyncModule().then((mod) => {
            if (this._fsToken !== fsToken) {
                return undefined;
            }
            if (this.isDisconnected) {
                this._pendingFullscreen = false;
                return undefined;
            }
            this._pendingFullscreen = false;
            return mod.toggleFullscreen(this);
        }).catch(() => {
            if (this._fsToken === fsToken) {
                this._pendingFullscreen = false;
                this._nativeFsToken = (this._nativeFsToken || 0) + 1;
                this.usingNativeFullscreen = false;
                this._detachFullscreenListener();
                if (typeof document !== 'undefined' && document.fullscreenElement === this.element && typeof document.exitFullscreen === 'function') {
                    Promise.resolve(document.exitFullscreen()).catch(() => { });
                }
                if (!this.isDisconnected) {
                    this.showStatus?.(this.t('errors.action_failed'), 'danger');
                }
            }
            return undefined;
        });
    }

    syncFullscreenButton() {
        if (!this.hasFullscreenBtnTarget) {
            return;
        }
        const label = this.isFullscreen ? this.t('actions.exit_fullscreen') : this.t('actions.fullscreen');
        this.fullscreenBtnTarget.title = this.keyboardShortcutsValue !== false ? `${label} (F)` : label;
        this.fullscreenBtnTarget.setAttribute?.('aria-label', label);
        this.fullscreenBtnTarget.setAttribute?.('aria-pressed', this.isFullscreen ? 'true' : 'false');
        this.fullscreenBtnTarget.innerHTML = this.uiIcon(this.isFullscreen ? 'exit_fullscreen' : 'fullscreen', 14);
    }

    _getServerPageMetaDriftTarget(cacheKey) {
        const meta = cacheKey ? this.dirMeta?.get?.(cacheKey) : null;
        if (!meta?.serverPaginated || (this.recursiveSearch && this.isRecursiveQueryReady?.())) {
            return null;
        }
        const currentType = this.typeFilterValue || 'all';
        const currentSearch = this.rawSearchQuery || this.searchQuery || '';
        const filterOrSortDrift = (meta.typeFilter || 'all') !== currentType
            || (meta.search || '') !== currentSearch
            || (meta.sortBy || 'name') !== (this.sortByValue || 'name')
            || (meta.sortDir || 'asc') !== (this.sortDirValue || 'asc')
            || Number(meta.perPage || 24) !== Number(this.perPageValue || 24);
        if (filterOrSortDrift) {
            return 1;
        }
        const targetPage = Number(this.pageValue || 1);
        if (Number(meta.page || 1) !== targetPage) {
            return targetPage;
        }
        return null;
    }

    _restoreNavRollbackBase(renderView = false, reconcileServerPage = false) {
        if (!this.navRollbackBase) {
            return false;
        }
        const rb = this.navRollbackBase;
        this.navRollbackBase = null;
        this.volumeValue = rb.volume;
        this.volumeLabelValue = rb.volumeLabel;
        this.pathValue = rb.path;
        if (rb.page !== undefined) {
            this.pageValue = rb.page;
        }
        if (rb.clearedSearch) {
            this.searchQuery = rb.searchQuery || '';
            this.rawSearchQuery = rb.rawSearchQuery || '';
            if (this.hasSearchInputTarget) {
                this.searchInputTarget.value = this.rawSearchQuery;
            }
        }
        this.trashMode = Boolean(rb.trashMode);
        if (Array.isArray(rb.history)) {
            this.history = rb.history.slice();
            this.historyIndex = rb.historyIndex;
        }
        if (this.hasVolumeSelectTarget) {
            this.volumeSelectTarget.value = rb.volume;
        }
        if (this.trashMode && typeof this.syncTrashUi === 'function') {
            this.syncTrashUi();
        } else {
            this.syncTrashButton?.();
            this.syncTrashToolbarState?.();
            if (typeof this.renderBreadcrumbs === 'function' && typeof this.buildBreadcrumbs === 'function') {
                this.renderBreadcrumbs(this.buildBreadcrumbs(rb.path));
            }
        }
        this.syncNavButtons?.();
        this.renderSidebarTree?.();
        if (renderView && !this.trashMode) {
            const cacheKey = typeof this.cacheKey === 'function' ? this.cacheKey(rb.volume, rb.path) : null;
            const driftTargetPage = reconcileServerPage ? this._getServerPageMetaDriftTarget(cacheKey) : null;
            if (driftTargetPage !== null && typeof this.fetchServerPage === 'function') {
                this.pageValue = driftTargetPage;
                this.fetchServerPage(driftTargetPage);
            } else if (cacheKey && this.dirCache?.has?.(cacheKey)) {
                this.applyClientView?.();
            }
            if (reconcileServerPage && this.recursiveSearch && this.isRecursiveQueryReady?.() && this.recursiveItems === null && !this.searchAbortController) {
                this.fetchRecursiveSearch?.();
            }
        }
        return true;
    }

    onDialogClosed() {
        this._dialogOpenToken = (this._dialogOpenToken || 0) + 1;
        this._pendingFullscreen = false;
        this._fsToken = (this._fsToken || 0) + 1;
        this._nativeFsToken = (this._nativeFsToken || 0) + 1;
        this._trashToggleToken = (this._trashToggleToken || 0) + 1;
        this._pendingTrashEnter = false;
        this.navToken = (this.navToken || 0) + 1;
        this.dirRequestToken = (this.dirRequestToken || 0) + 1;
        if (this.abortController) {
            try {
                this.abortController.abort();
            } catch (_) { }
            this.abortController = null;
        }
        this._abortTreeFetches();
        if (!this.isDisconnected) {
            this.setLoading(false, 'dir');
        }
        this._restoreNavRollbackBase(true, false);
        if (this.trashAbortController) {
            try {
                this.trashAbortController.abort();
            } catch (_) { }
            this.trashAbortController = null;
            if (!this.isDisconnected) {
                this.setLoading(false, 'trash');
            }
        }
        this.cancelSearchTimers();
        this.cancelRecursiveSearch();
        clearTimeout(this._hoverPrefetchTimer);
        this._hoverPrefetchTimer = null;
        clearTimeout(this._treeSearchTimer);
        this._treeSearchTimer = null;
        this.cancelScheduledRender?.('_searchRenderRaf');
        this.cancelScheduledRender?.('_treeRenderRaf');
        this.cancelScheduledRender?.('_itemSizeRaf');
        this.cancelScheduledRender?.('_treeScrollRaf');
        clearTimeout(this._itemSizeSaveTimer);
        this._itemSizeSaveTimer = null;
        this._prefetchControllers?.forEach?.((c) => { try { c.abort(); } catch (_) { } });
        this._prefetchControllers?.clear?.();
        this._prefetchInFlight?.clear?.();
        this._filterActionToken = (this._filterActionToken || 0) + 1;
        this._modalOpenToken = (this._modalOpenToken || 0) + 1;
        this._lightboxOpenToken = (this._lightboxOpenToken || 0) + 1;
        this.cancelInspectorImageProbe();
        this.runActiveDragCleanup();
        this.releaseMediaElements(this.element);
        this.closeLightbox();
        this.closeModal();
        this.closeSettingsPopover();
        this.hideContextMenu(false);
    }

    closeDialog() {
        this.onDialogClosed();
        const dialog = this.element.closest('dialog');
        if (dialog && dialog.open) {
            dialog.close();
        }
    }

    // =========================================================================
    // Full In-Memory Sidebar Tree (0ms Expand / Collapse / Search, ZERO AJAX!)
    // =========================================================================
    normalizeTreeFolders(folders) {
        if (!Array.isArray(folders)) {
            return [];
        }
        return folders.map((f) => {
            const isStr = typeof f === 'string';
            const path = isStr ? f : (typeof f?.path === 'string' ? f.path : '');
            const slashIdx = path.lastIndexOf('/');
            const name = !isStr && typeof f?.name === 'string' && f.name !== ''
                ? f.name
                : (slashIdx >= 0 ? path.slice(slashIdx + 1) : path);
            const parent = !isStr && typeof f?.parent === 'string'
                ? f.parent
                : (slashIdx >= 0 ? path.slice(0, slashIdx) : '');
            return {
                ...(isStr ? null : f),
                path,
                name,
                parent,
                color: isStr ? null : (f?.color ?? null),
                icon: isStr ? null : (f?.icon ?? null),
                pinned: isStr ? false : Boolean(f?.pinned),
                itemCount: isStr ? null : (f?.itemCount ?? null),
                // Defer foldSearch() until the user actually searches the sidebar tree.
                _foldedName: !isStr && typeof f?._foldedName === 'string' ? f._foldedName : null,
                _foldedPath: !isStr && typeof f?._foldedPath === 'string' ? f._foldedPath : null,
            };
        });
    }

    onTreeSearchInput(event) {
        if (event?.isComposing) {
            return;
        }
        this.treeSearchQuery = this.foldSearch(String(event?.currentTarget?.value ?? '').trim());
        clearTimeout(this._treeSearchTimer);
        this._treeSearchTimer = null;
        const folderCount = (this.treeCache?.get?.(this.volumeValue) || []).length;
        if (folderCount >= 100 && this.treeSearchQuery !== '') {
            this._treeSearchTimer = setTimeout(() => {
                this._treeSearchTimer = null;
                if (!this.isDisconnected) {
                    this.scheduleCoalescedRender('_treeRenderRaf', () => this.renderSidebarTree(false));
                }
            }, 90);
            return;
        }
        this.scheduleCoalescedRender('_treeRenderRaf', () => this.renderSidebarTree(false));
    }

    expandAllTree() { return this._callMod('_sidebarAsyncModule', 'loadSidebarAsyncModule', 'expandAllTree'); }

    collapseAllTree() { return this._callMod('_sidebarAsyncModule', 'loadSidebarAsyncModule', 'collapseAllTree'); }

    getCachedTreeByParent(volume, allFolders) {
        if (!this.treeByParentCache) {
            this.treeByParentCache = new Map();
        }
        const cacheKey = `${volume || ''}|${this.localeValue || ''}`;
        const existing = this.treeByParentCache.get(cacheKey);
        if (existing && existing.source === allFolders) {
            return existing.byParent;
        }
        const byParent = new Map();
        for (const f of allFolders) {
            const p = f.parent || '';
            let arr = byParent.get(p);
            if (!arr) {
                arr = [];
                byParent.set(p, arr);
            }
            arr.push(f);
        }
        // Defer Intl.Collator sorting per branch until buildTreeUl() actually expands/renders that bucket.
        if (this.treeByParentCache.size >= 16) {
            this.treeByParentCache.clear();
        }
        this.treeByParentCache.set(cacheKey, { source: allFolders, byParent });
        return byParent;
    }

    renderSidebarTree(scrollIntoView = true, options = {}) {
        this.cancelScheduledRender('_treeRenderRaf');
        if (!options?.force && (this.showTreeValue === false || (this.hasSidebarTarget && this.sidebarTarget.classList?.contains?.('liveux-fm-hidden')))) {
            this._sidebarTreeDirty = true;
            return;
        }
        this._sidebarTreeDirty = false;
        this._sidebarTreeRendered = true;
        this._invalidateTreeRowsCache();
        this.ensureDelegatedSurfaceListeners();
        const allFolders = this.treeCache?.get?.(this.volumeValue) || [];
        if (!options?.skipPinned) {
            this.renderPinnedFolders(allFolders);
        }

        if (this.hasTreeSearchWrapTarget) {
            const showSearch = allFolders.length >= 8 || Boolean(this.treeSearchQuery);
            this.treeSearchWrapTarget.hidden = !showSearch;
            this.treeSearchWrapTarget.classList.toggle('liveux-fm-hidden', !showSearch);
            if (this.hasTreeTitleLabelTarget) {
                this.treeTitleLabelTarget.hidden = showSearch;
                this.treeTitleLabelTarget.classList.toggle('liveux-fm-hidden', showSearch);
            }
        }

        if (!this.hasTreeTarget) {
            return;
        }
        const q = this.treeSearchQuery ? this.foldSearch(String(this.treeSearchQuery).trim()) : '';
        let byParent;
        if (q) {
            const MAX_TREE_SEARCH_RESULTS = 200;
            const filtered = [];
            for (const f of allFolders) {
                const foldedName = f._foldedName ?? (f._foldedName = this.foldSearch(f.name));
                const foldedPath = f._foldedPath ?? (f._foldedPath = this.foldSearch(f.path));
                if (foldedName.includes(q) || foldedPath.includes(q)) {
                    filtered.push(f);
                    if (filtered.length >= MAX_TREE_SEARCH_RESULTS) {
                        break;
                    }
                }
            }
            if (filtered.length > 1) {
                const collator = this.getCollator();
                filtered.sort((a, b) => collator.compare(String(a.name || ''), String(b.name || '')));
                filtered._fmSorted = true;
            }
            byParent = new Map([['', filtered]]);
        } else {
            byParent = this.getCachedTreeByParent(this.volumeValue, allFolders);
        }

        this._activeTreeRow = null;
        const prevTreeCtx = this._treeRenderCtx;
        this._treeRenderCtx = { caps: this.getCapabilities(), iconSet: this.getIconSet() };
        try {
            this.treeTarget.querySelectorAll('[data-volume-tree-container]').forEach((box) => {
                if (box.dataset.volumeTreeContainer === this.volumeValue) {
                    box.innerHTML = this.buildTreeUl('', byParent, false);
                } else if (box.innerHTML !== '') {
                    box.innerHTML = '';
                }
            });
        } finally {
            this._treeRenderCtx = prevTreeCtx || null;
        }
        if (!this.trashMode) {
            const vol = this.volumeValue || '';
            const targetPath = this.pathValue || '';
            // Clear any stale .is-active on non-replaced root volume headers only
            this.treeTarget.querySelectorAll?.('.liveux-fm-tree-row.is-active[data-tree-node][data-path=""]')?.forEach((el) => {
                if (el.dataset.volume !== vol || (el.dataset.path || '') !== targetPath) {
                    el.classList?.remove?.('is-active');
                    el.setAttribute?.('aria-selected', 'false');
                }
            });
            const activeRow = this.findTreeNodeRow(this.treeTarget, vol, targetPath);
            if (activeRow) {
                if (!activeRow.classList?.contains?.('is-active')) {
                    activeRow.classList?.add?.('is-active');
                    activeRow.setAttribute?.('aria-selected', 'true');
                }
                this._activeTreeRow = activeRow;
                if (scrollIntoView && typeof activeRow.scrollIntoView === 'function') {
                    this.scheduleCoalescedRender('_treeScrollRaf', () => {
                        if (activeRow.isConnected !== false) {
                            activeRow.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                        }
                    });
                }
            }
            if (this.hasPinnedFoldersTarget) {
                const pinnedRow = this.findTreeNodeRow(this.pinnedFoldersTarget, vol, targetPath);
                if (pinnedRow) {
                    this._activePinnedRow = pinnedRow;
                }
            }
        } else {
            this.syncActiveTreeNode(false);
        }
    }

    _invalidateTreeRowsCache() {
        this._visibleTreeRowsCache = null;
        this._visibleTreeRowsTree = null;
    }

    _getVisibleTreeRows(tree) {
        if (!tree) {
            return [];
        }
        if (
            this._visibleTreeRowsCache
            && this._visibleTreeRowsTree === tree
            && (this._visibleTreeRowsCache.length === 0 || this._visibleTreeRowsCache[0].isConnected !== false)
        ) {
            return this._visibleTreeRowsCache;
        }
        const rows = Array.from(tree.querySelectorAll?.('[role="treeitem"]') || []).filter((r) => this._isFocusTargetVisible(r));
        this._visibleTreeRowsTree = tree;
        this._visibleTreeRowsCache = rows;
        return rows;
    }

    onTreeRowKeydown(event) {
        if (event.isComposing || event.keyCode === 229) {
            return;
        }
        const onChevron = Boolean(event.target?.closest?.('.liveux-fm-tree-chevron'));
        if (event.key === 'Enter' || event.key === ' ') {
            if (onChevron) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            this.navigate(event);
            return;
        }
        if ((/^Arrow(Up|Down|Left|Right)$/.test(event.key || '') || event.key === 'Home' || event.key === 'End') && !event.altKey && !event.ctrlKey && !event.metaKey) {
            event.preventDefault();
            event.stopPropagation?.();
            this._handleTreeArrowKey(event.currentTarget, event.key);
        }
    }

    _handleTreeArrowKey(row, key) {
        if (!row) {
            return;
        }
        if (key === 'ArrowUp' || key === 'ArrowDown' || key === 'Home' || key === 'End') {
            const tree = row.closest?.('[role="tree"]') || (this.hasSidebarTarget ? this.sidebarTarget : null);
            const rows = this._getVisibleTreeRows(tree);
            if (key === 'Home') {
                rows[0]?.focus?.();
                return;
            }
            if (key === 'End') {
                rows[rows.length - 1]?.focus?.();
                return;
            }
            const idx = rows.indexOf(row);
            rows[idx + (key === 'ArrowDown' ? 1 : -1)]?.focus?.();
            return;
        }
        const isExpandKey = (key === 'ArrowRight') !== Boolean(this.isRtl?.());
        const expanded = row.getAttribute?.('aria-expanded');
        const chevron = row.querySelector?.('.liveux-fm-tree-chevron');
        if (chevron && ((isExpandKey && expanded === 'false') || (!isExpandKey && expanded === 'true'))) {
            this.toggleTreeBranch(this.createDelegatedEvent({ stopPropagation() { } }, chevron));
            return;
        }
        const li = row.closest?.('li');
        if (isExpandKey && expanded === 'true') {
            li?.querySelector?.('ul [role="treeitem"]')?.focus?.();
        } else if (!isExpandKey) {
            const parentItem = li?.parentElement?.closest?.('li')?.querySelector?.('[role="treeitem"]');
            if (parentItem) {
                parentItem.focus?.();
            } else if (li) {
                const volRoot = this.hasTreeTarget
                    ? this.findTreeNodeRow(this.treeTarget, typeof row.dataset?.volume === 'string' ? row.dataset.volume : (this.volumeValue || ''), '')
                    : null;
                if (volRoot && volRoot !== row) {
                    volRoot.focus?.();
                } else {
                    const fallbackRoot = row.closest?.('[role="tree"]')?.querySelector?.('[data-tree-node][data-path=""]');
                    if (fallbackRoot && fallbackRoot !== row) {
                        fallbackRoot.focus?.();
                    }
                }
            }
        }
    }

    renderFolderCountHtml(count, variant = 'tile') {
        const caps = (this._renderCtx || this._treeRenderCtx)?.caps || this.getCapabilities();
        if (caps.showFolderItemCount !== true || typeof count !== 'number' || !Number.isFinite(count) || count < 0) {
            return '';
        }
        const safeCount = Math.floor(count);
        const formatted = this.escapeHtml(this.formatNumber(safeCount));
        if (variant === 'text') {
            return formatted;
        }
        if (variant === 'tree') {
            return `<span class="liveux-fm-tree-count" dir="ltr">${formatted}</span>`;
        }
        if (variant === 'list') {
            return `<span class="liveux-fm-muted liveux-fm-mono liveux-fm-shrink-0" dir="ltr" style="font-size:0.72rem;">${formatted}</span>`;
        }
        return `<span class="liveux-fm-folder-count" dir="ltr">${formatted}</span>`;
    }

    renderPinnedFolders(allFolders) {
        const token = (this._pinnedRenderToken = (this._pinnedRenderToken || 0) + 1);
        this._invalidateTreeRowsCache();
        if (!this.hasPinnedFoldersTarget) {
            return;
        }
        if (!Array.isArray(allFolders) || !allFolders.some((f) => Boolean(f?.pinned))) {
            this.pinnedFoldersTarget.classList.add('liveux-fm-hidden');
            this.pinnedFoldersTarget.innerHTML = '';
            this._activePinnedRow = null;
            return;
        }
        if (this._sidebarAsyncModule) {
            this._sidebarAsyncModule.renderPinnedFolders(this, allFolders);
            return;
        }
        const expectedVol = this.volumeValue;
        this.loadSidebarAsyncModule().then((mod) => {
            if (!this.isDisconnected && this._pinnedRenderToken === token && this.volumeValue === expectedVol) {
                mod.renderPinnedFolders(this, allFolders);
                this._invalidateTreeRowsCache();
            }
        }).catch(() => {});
    }

    loadClipboardBulkModule() {
        return this._loadLazy('_clipboardBulkModulePromise', () => import('../js/clipboard_bulk_module.js'), '_clipboardBulkModule', { overlayCss: false });
    }

    toggleFolderPin(path, targetVolume = null) {
        const vol = typeof targetVolume === 'string' ? targetVolume : (this.volumeValue || '');
        return this._callLazy('loadClipboardBulkModule', 'toggleFolderPin', path, vol);
    }

    renderQuota(quota) {
        this._lastQuota = quota;
        const enabled = this.getCapabilities().showQuota !== false && Boolean(quota?.enabled);
        const pct = Math.min(100, Math.max(0, Number(quota?.percent) || 0));
        const usedFmt = typeof quota?.usedBytes === 'number' ? this.formatBytes(quota.usedBytes) : (quota?.usedFormatted || '0 B');
        const maxFmt = typeof quota?.maxBytes === 'number' && quota.maxBytes > 0 ? this.formatBytes(quota.maxBytes) : (quota?.maxFormatted || '');
        const labelText = `${usedFmt} / ${maxFmt}`;
        const isDanger = pct >= 90;
        const isWarning = !isDanger && pct >= 75;
        const setLevel = (el, on = true) => {
            el.classList.toggle('is-danger', on && isDanger);
            el.classList.toggle('is-warning', on && isWarning);
        };

        if (this.hasQuotaBoxTarget) {
            this.quotaBoxTarget.classList.toggle('liveux-fm-hidden', !enabled);
        }
        if (this.hasQuotaPillTarget) {
            this.quotaPillTarget.classList.toggle('liveux-fm-hidden', !enabled);
            setLevel(this.quotaPillTarget, enabled);
        }
        if (this.hasSettingsQuotaBadgeTarget) {
            this.settingsQuotaBadgeTarget.textContent = enabled ? `${this.formatNumber(pct)}%` : this.t('ui.stats');
        }
        if (!enabled) {
            return;
        }
        if (this.hasQuotaTextTarget) {
            this.quotaTextTarget.textContent = labelText;
        }
        if (this.hasQuotaPillTextTarget) {
            this.quotaPillTextTarget.textContent = labelText;
        }
        if (this.hasQuotaPercentTarget) {
            this.quotaPercentTarget.textContent = `${this.formatNumber(pct)}%`;
            setLevel(this.quotaPercentTarget);
        }
        if (this.hasQuotaBarTarget) {
            const barEl = this.quotaBarTarget;
            if (barEl.tagName === 'PROGRESS') {
                barEl.value = pct;
            } else {
                barEl.style.width = `${pct}%`;
                barEl.setAttribute('aria-valuenow', String(pct));
            }
            setLevel(barEl);
        }
    }

    loadSecondaryModals() {
        return this._loadLazy('_secondaryModalsPromise', () => import('../js/secondary_modals_module.js'));
    }

    openQuotaDetailsModal() {
        return this._callLazyModal('loadSecondaryModals', 'openQuotaDetailsModal');
    }

    buildTreeUl(parentPath, byParent, preSorted = false, collator = null, volume = this.volumeValue) {
        const rawList = byParent.get(parentPath) || [];
        if (rawList.length === 0) {
            return '';
        }
        const alreadySorted = preSorted || rawList._fmSorted === true || rawList.length <= 1;
        const activeCollator = alreadySorted ? collator : (collator || this.getCollator());
        if (!alreadySorted && activeCollator) {
            rawList.sort((a, b) => activeCollator.compare(String(a.name || ''), String(b.name || '')));
            rawList._fmSorted = true;
        }
        const list = rawList;

        const targetVol = typeof volume === 'string' ? volume : this.volumeValue;
        const safeVol = this.escapeAttr(targetVol);
        const rows = list.map((f) => {
            const hasChildren = (byParent.get(f.path) || []).length > 0;
            const isExpanded = this.expandedFolders.has(`${targetVol}::${f.path}`);
            const safePath = this.escapeAttr(f.path);
            const safeName = this.escapeHtml(f.name);
            const safeNameAttr = this.escapeAttr(f.name);
            const activeClass = !this.trashMode && targetVol === this.volumeValue && this.pathValue === f.path ? 'is-active' : '';
            const folderSvg = this.renderFolderSvg(15, f.color, false, f.icon || null);

            const chevron = hasChildren
                ? `<button type="button" class="liveux-fm-tree-chevron" tabindex="-1" aria-expanded="${isExpanded ? 'true' : 'false'}" aria-label="${safeNameAttr}" data-folder-path="${safePath}">${isExpanded ? '▾' : '▸'}</button>`
                : '<span class="liveux-fm-tree-spacer" aria-hidden="true"></span>';

            const childrenHtml = hasChildren && isExpanded ? this.buildTreeUl(f.path, byParent, preSorted, activeCollator, targetVol) : '';

            return `<li role="none">
                <div class="liveux-fm-tree-row ${activeClass}"
                     role="treeitem"
                     aria-selected="${activeClass !== '' ? 'true' : 'false'}"${hasChildren ? ` aria-expanded="${isExpanded ? 'true' : 'false'}"` : ''}
                     tabindex="0"
                     title="${safeNameAttr}"
                     data-tree-node="1"
                     data-ctx-kind="folder"
                     data-folder-path="${safePath}"
                     data-path="${safePath}"
                     data-name="${safeNameAttr}"
                     data-color="${this.escapeAttr(f.color || '')}"
                     data-icon="${this.escapeAttr(f.icon || '')}"
                     data-pinned="${f.pinned ? '1' : '0'}"
                     data-volume="${safeVol}">
                    ${chevron}
                    ${folderSvg}
                    <span class="liveux-fm-truncate liveux-fm-grow">${safeName}</span>
                    ${this.renderFolderCountHtml(f.itemCount, 'tree')}
                </div>
                ${childrenHtml}
            </li>`;
        }).join('');

        return `<ul class="liveux-fm-tree-children" role="group">${rows}</ul>`;
    }

    toggleTreeBranch(event) {
        event.stopPropagation();
        this._invalidateTreeRowsCache();
        const btn = event.currentTarget;
        const folderPath = btn?.dataset?.folderPath || '';
        const rawNodeVol = btn?.closest?.('[data-tree-node]')?.dataset?.volume;
        const rawContainerVol = btn?.closest?.('[data-volume-tree-container]')?.dataset?.volumeTreeContainer;
        const rowVol = typeof rawNodeVol === 'string'
            ? rawNodeVol
            : (typeof rawContainerVol === 'string' ? rawContainerVol : this.volumeValue);
        const key = `${rowVol}::${folderPath}`;
        let nowExpanded;
        if (this.expandedFolders.has(key)) {
            this.expandedFolders.delete(key);
            nowExpanded = false;
        } else {
            this.expandedFolders.add(key);
            nowExpanded = true;
        }

        // Incremental 0ms branch patch: toggles only the clicked <li> without rebuilding the whole sidebar tree.
        const li = !this.treeSearchQuery && typeof btn?.closest === 'function' ? btn.closest('li') : null;
        if (li && typeof li.insertAdjacentHTML === 'function') {
            btn.setAttribute?.('aria-expanded', nowExpanded ? 'true' : 'false');
            btn.closest?.('[role="treeitem"]')?.setAttribute?.('aria-expanded', nowExpanded ? 'true' : 'false');
            btn.textContent = nowExpanded ? '▾' : '▸';
            const existingUl = Array.from(li.children || []).find((c) => c.tagName === 'UL' || c.classList?.contains?.('liveux-fm-tree-children'));
            if (!nowExpanded) {
                if (this._activeTreeRow && existingUl?.contains?.(this._activeTreeRow)) {
                    this._activeTreeRow = null;
                }
                existingUl?.remove?.();
            } else {
                const allFolders = this.treeCache.get(rowVol) || [];
                const byParent = this.getCachedTreeByParent(rowVol, allFolders);
                const prevTreeCtx = this._treeRenderCtx;
                this._treeRenderCtx = { caps: this.getCapabilities(), iconSet: this.getIconSet() };
                let subHtml;
                try {
                    subHtml = this.buildTreeUl(folderPath, byParent, false, null, rowVol);
                } finally {
                    this._treeRenderCtx = prevTreeCtx || null;
                }
                existingUl?.remove?.();
                if (subHtml) {
                    li.insertAdjacentHTML('beforeend', subHtml);
                }
                if (!this.trashMode && rowVol === this.volumeValue && this.pathValue && (this.pathValue === folderPath || this.pathValue.startsWith(`${folderPath}/`))) {
                    this.syncActiveTreeNode(false);
                }
            }
            return;
        }

        // Fallback for search mode or minimal test mocks without real DOM <li> support.
        this.renderSidebarTree(false, { skipPinned: true });
        if (this.hasTreeTarget) {
            const chevrons = this.treeTarget.querySelectorAll('.liveux-fm-tree-chevron');
            for (const chev of chevrons) {
                const rawChevVol = chev.closest?.('[data-tree-node]')?.dataset?.volume;
                const chevVol = typeof rawChevVol === 'string' ? rawChevVol : this.volumeValue;
                if ((chev.dataset?.folderPath || '') === folderPath && chevVol === rowVol) {
                    (chev.closest?.('[role="treeitem"]') || chev).focus?.();
                    break;
                }
            }
        }
    }

    findTreeNodeRow(root, volume, path) {
        if (!root) {
            return null;
        }
        if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function' && typeof root.querySelector === 'function') {
            try {
                return root.querySelector(`[data-tree-node][data-volume="${CSS.escape(volume)}"][data-path="${CSS.escape(path)}"]`);
            } catch (_) { }
        }
        if (typeof root.querySelectorAll === 'function') {
            const rows = root.querySelectorAll('[data-tree-node]');
            for (const row of rows) {
                if (row.dataset?.volume === volume && (row.dataset?.path || '') === path) {
                    return row;
                }
            }
        }
        return null;
    }

    syncActiveTreeNode(scrollIntoView = true) {
        const setRow = (row, active) => {
            if (row && row.isConnected !== false) {
                row.classList?.toggle?.('is-active', active);
                row.setAttribute?.('aria-selected', active ? 'true' : 'false');
            }
        };
        const resetSlot = (prop, hasKey, targetKey) => {
            if (this[prop]) {
                setRow(this[prop], false);
                this[prop] = null;
            } else if (this[hasKey]) {
                this[targetKey].querySelectorAll?.('.is-active[data-tree-node]')?.forEach((r) => setRow(r, false));
            }
        };
        resetSlot('_activeTreeRow', 'hasTreeTarget', 'treeTarget');
        resetSlot('_activePinnedRow', 'hasPinnedFoldersTarget', 'pinnedFoldersTarget');
        if (this.trashMode) {
            return;
        }
        const vol = this.volumeValue || '';
        const targetPath = this.pathValue || '';
        const activate = (hasKey, targetKey, prop) => {
            if (!this[hasKey]) {
                return null;
            }
            const row = this.findTreeNodeRow(this[targetKey], vol, targetPath);
            if (row) {
                setRow(row, true);
                this[prop] = row;
            }
            return row;
        };
        const activeRow = activate('hasTreeTarget', 'treeTarget', '_activeTreeRow');
        activate('hasPinnedFoldersTarget', 'pinnedFoldersTarget', '_activePinnedRow');
        if (activeRow && scrollIntoView && typeof activeRow.scrollIntoView === 'function') {
            this.scheduleCoalescedRender('_treeScrollRaf', () => {
                if (activeRow.isConnected !== false) {
                    activeRow.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                }
            });
        }
    }

    async refreshFullTree(force = false, serverRefresh = false, allowHidden = false, targetVolume = null) {
        if (this.isDisconnected) {
            this.treeAbortController = null;
            return;
        }
        const hasExplicitTargetVol = typeof targetVolume === 'string';
        const requestedVol = hasExplicitTargetVol ? targetVolume : this.volumeValue;
        const isBackgroundVol = hasExplicitTargetVol && requestedVol !== this.volumeValue;
        let loadToken;
        if (isBackgroundVol) {
            if (!(this._bgTreeLoadTokens instanceof Map)) {
                this._bgTreeLoadTokens = new Map();
            }
            loadToken = (this._bgTreeLoadTokens.get(requestedVol) || 0) + 1;
            this._bgTreeLoadTokens.set(requestedVol, loadToken);
            if (this._activeTreeVol === requestedVol) {
                this._treeLoadToken = (this._treeLoadToken || 0) + 1;
                if (this.treeAbortController) {
                    try { this.treeAbortController.abort(); } catch (_) { }
                    this.treeAbortController = null;
                }
                this._activeTreeVol = null;
            }
        } else {
            loadToken = (this._treeLoadToken = (this._treeLoadToken || 0) + 1);
            this._activeTreeVol = requestedVol;
            if (this._bgTreeLoadTokens instanceof Map && this._bgTreeLoadTokens.has(requestedVol)) {
                this._bgTreeLoadTokens.set(requestedVol, (this._bgTreeLoadTokens.get(requestedVol) || 0) + 1);
            }
            const staleBgCtrl = this._bgTreeAbortControllers?.get?.(requestedVol);
            if (staleBgCtrl) {
                try { staleBgCtrl.abort(); } catch (_) { }
                this._bgTreeAbortControllers.delete(requestedVol);
            }
        }
        if (!allowHidden && (this.showTreeValue === false || this.hasSidebarTarget === false)) {
            if (isBackgroundVol && this._bgTreeLoadTokens?.get?.(requestedVol) === loadToken) {
                this._bgTreeLoadTokens.delete(requestedVol);
            } else if (!isBackgroundVol && this._activeTreeVol === requestedVol) {
                this._activeTreeVol = null;
            }
            if (force || serverRefresh) {
                this.treeCache.delete(requestedVol);
            }
            return;
        }
        if (!force && !serverRefresh && this.treeCache.has(requestedVol)) {
            if (isBackgroundVol && this._bgTreeLoadTokens?.get?.(requestedVol) === loadToken) {
                this._bgTreeLoadTokens.delete(requestedVol);
            } else if (!isBackgroundVol && this._activeTreeVol === requestedVol) {
                this._activeTreeVol = null;
            }
            if (requestedVol === this.volumeValue) {
                this.renderSidebarTree();
            }
            return;
        }
        if (!this._getApiUrl('treeUrlValue')) {
            if (isBackgroundVol && this._bgTreeLoadTokens?.get?.(requestedVol) === loadToken) {
                this._bgTreeLoadTokens.delete(requestedVol);
            } else if (!isBackgroundVol && this._activeTreeVol === requestedVol) {
                this._activeTreeVol = null;
            }
            return;
        }
        const mod = await this._tryLoad('loadSidebarAsyncModule', true);
        const tokenMatches = isBackgroundVol
            ? (this._bgTreeLoadTokens?.get?.(requestedVol) === loadToken)
            : (this._treeLoadToken === loadToken);
        if (!mod || this.isDisconnected || !tokenMatches || (!hasExplicitTargetVol && this.volumeValue !== requestedVol)) {
            if (isBackgroundVol && this._bgTreeLoadTokens?.get?.(requestedVol) === loadToken) {
                this._bgTreeLoadTokens.delete(requestedVol);
            } else if (!isBackgroundVol && this._activeTreeVol === requestedVol) {
                this._activeTreeVol = null;
            }
            return;
        }
        return mod.refreshFullTree(this, force, serverRefresh, allowHidden, requestedVol, loadToken, hasExplicitTargetVol, isBackgroundVol);
    }

    _abortTreeFetches() {
        this._treeLoadToken = (this._treeLoadToken || 0) + 1;
        this._activeTreeVol = null;
        if (this._bgTreeLoadTokens instanceof Map) {
            this._bgTreeLoadTokens.clear();
        }
        if (this.treeAbortController) {
            try { this.treeAbortController.abort(); } catch (_) { }
            this.treeAbortController = null;
        }
        if (this._bgTreeAbortControllers instanceof Map) {
            for (const c of this._bgTreeAbortControllers.values()) {
                try { c.abort(); } catch (_) { }
            }
            this._bgTreeAbortControllers.clear();
        }
    }

    // =========================================================================
    // Navigation with Client-Side dirCache (0ms on visited folders!)
    // =========================================================================
    async navigate(event) {
        const el = event.currentTarget;
        const targetPath = el.dataset.path ?? el.dataset.folderPath ?? '';
        const targetVolume = typeof el.dataset.volume === 'string' ? el.dataset.volume : this.volumeValue;
        if (this.isMobileSidebarOpen()) {
            this.closeMobileSidebar();
        }
        await this.navigateTo(targetPath, targetVolume);
    }

    async navigateTo(targetPath, targetVolume = this.volumeValue, forceReload = false, options = {}) {
        clearTimeout(this._hoverPrefetchTimer);
        this._hoverPrefetchTimer = null;
        this.hideContextMenu();
        this.closeSettingsPopover();
        this.runActiveDragCleanup();
        this.dragging = null;
        this.hideDropOverlay();
        this.cancelSearchTimers();
        const hadRecursiveState = this.recursiveItems !== null || Boolean(this.recursiveTimer) || Boolean(this.searchAbortController);
        this.cancelRecursiveSearch();
        for (const tk of ['navToken', '_trashToggleToken', '_filterActionToken', '_modalOpenToken', '_lightboxOpenToken']) {
            this[tk] = (this[tk] || 0) + 1;
        }
        this._pendingTrashEnter = false;
        if (this.trashAbortController) {
            try {
                this.trashAbortController.abort();
            } catch (_) { }
            this.trashAbortController = null;
            if (!this.isDisconnected) {
                this.setLoading(false, 'trash');
            }
        }
        const navToken = this.navToken;
        const trashToken = this._trashToggleToken;
        if (
            !this._navigationAsyncModule
            && !forceReload
            && !options.serverRefresh
            && !this.trashMode
            && !this.rawSearchQuery
            && !this.searchQuery
            && this.listUrlValue
            && this.dirCache
        ) {
            this.prefetchDirectory(targetVolume, targetPath, { priority: 'high', allowFallback: Boolean(options.allowFallback) });
        }
        const mod = this._navigationAsyncModule || await this._tryLoad('loadNavigationAsyncModule');
        if (this.isDisconnected || this.navToken !== navToken || this._trashToggleToken !== trashToken) {
            return null;
        }
        if (!mod) {
            return false;
        }
        return mod.navigateTo(this, targetPath, targetVolume, forceReload, options, navToken, hadRecursiveState);
    }

    getAvailableVolumeNames() {
        if (this._availableVolumeNames && this._availableVolumeNames.size > 0) {
            return this._availableVolumeNames;
        }
        const set = new Set();
        // Scan configured profile volume order from DOM BEFORE falling back to `this.volumeValue`
        // so `.values().next().value` reliably yields the profile's true default volume.
        this.element?.querySelectorAll?.('[data-volume-group]')?.forEach((el) => {
            const v = (el.dataset.volumeGroup || '').trim();
            if (v) {
                set.add(v);
            }
        });
        if (this.hasVolumeSelectTarget) {
            Array.from(this.volumeSelectTarget.options).forEach((opt) => {
                const v = (opt.value || '').trim();
                if (v) {
                    set.add(v);
                }
            });
        }
        if (this.volumeValue) {
            set.add(this.volumeValue);
        }
        if (set.size > 0) {
            this._availableVolumeNames = set;
        }
        return set;
    }

    persistLastLocation(volume, path) {
        if (!this.rememberLastDirValue || !this.profileValue) {
            return;
        }
        const vol = volume || '';
        const dir = path || '';
        try {
            if (vol) {
                localStorage.setItem(`liveux_fm_last_dir:${this.profileValue}:${vol}`, dir);
            }
            if (!this.explicitVolumeRequested) {
                localStorage.setItem(`liveux_fm_last_vol:${this.profileValue}`, vol);
                localStorage.setItem(`liveux_fm_last_dir:${this.profileValue}`, dir);
            }
        } catch (_) { }
    }

    clearLastLocation(volume = null) {
        if (!this.profileValue) {
            return;
        }
        const vol = volume ?? this.volumeValue ?? '';
        try {
            if (vol) {
                localStorage.removeItem(`liveux_fm_last_dir:${this.profileValue}:${vol}`);
            }
            if (!this.explicitVolumeRequested) {
                localStorage.removeItem(`liveux_fm_last_vol:${this.profileValue}`);
                localStorage.removeItem(`liveux_fm_last_dir:${this.profileValue}`);
            }
        } catch (_) { }
    }

    probeSavedLocation(cleanInvalid = false) {
        try {
            const savedVol = (localStorage.getItem(`liveux_fm_last_vol:${this.profileValue}`) || '').trim();
            const available = this.getAvailableVolumeNames();
            let targetVol = this.volumeValue;
            if (!this.explicitVolumeRequested && savedVol) {
                if (!available.has(savedVol)) {
                    if (cleanInvalid) {
                        this.clearLastLocation(savedVol);
                    }
                    return { hasRestorable: false, targetVol: this.volumeValue, savedDir: '' };
                }
                targetVol = savedVol;
            }
            const rawScopedDir = localStorage.getItem(`liveux_fm_last_dir:${this.profileValue}:${targetVol || ''}`);
            const rawLegacyDir = (!savedVol || savedVol === targetVol)
                ? localStorage.getItem(`liveux_fm_last_dir:${this.profileValue}`)
                : null;
            const savedDir = String(rawScopedDir !== null ? rawScopedDir : (rawLegacyDir || '')).trim();
            if (savedDir.includes('..')) {
                if (cleanInvalid) {
                    this.clearLastLocation(targetVol);
                }
                return { hasRestorable: false, targetVol: this.volumeValue, savedDir: '' };
            }
            return {
                hasRestorable: targetVol !== this.volumeValue || savedDir !== '',
                targetVol,
                savedDir,
            };
        } catch (_) {
            return { hasRestorable: false, targetVol: this.volumeValue, savedDir: '' };
        }
    }

    async restoreLastVisitedLocation(deferredInitialRender = false) {
        if (this.isDisconnected) {
            return;
        }
        const startNavToken = this.navToken;
        let mod;
        try {
            mod = await this.loadNavigationAsyncModule();
        } catch (_) {
            if (deferredInitialRender && !this.isDisconnected && !this.trashMode && !this._pendingTrashEnter && this.navToken === startNavToken) {
                if (!this._sidebarTreeRendered) {
                    this.renderSidebarTree(false);
                }
                const rootKey = this.cacheKey(this.volumeValue, this.pathValue);
                if (!this.dirCache.has(rootKey) && this.listUrlValue) {
                    this.refreshDirectoryAndTree({ allowFallback: true });
                } else {
                    this.applyClientView();
                }
            }
            return;
        }
        if (this.isDisconnected || this.trashMode || this._pendingTrashEnter || this.navToken !== startNavToken) {
            return;
        }
        return mod.restoreLastVisitedLocation(this, deferredInitialRender);
    }

    async switchVolume(event) {
                    const vol = event.currentTarget.value;
                    await this.navigateTo('', vol);
                }

                canGoBack() {
                    return this.historyIndex > 0;
                }

                canGoForward() {
                    return this.historyIndex < this.history.length - 1;
                }

                canGoUp() {
                    return !this.trashMode && Boolean(this.pathValue);
                }

                syncNavButtons() {
                    if (this.hasBackBtnTarget) {
                        this.backBtnTarget.disabled = !this.canGoBack();
                    }
                    if (this.hasForwardBtnTarget) {
                        this.forwardBtnTarget.disabled = !this.canGoForward();
                    }
                    if (this.hasUpBtnTarget) {
                        this.upBtnTarget.disabled = !this.canGoUp();
                    }
                }

    async goBack() {
                    if (!this.canGoBack()) {
                        return;
                    }
                    const nextIndex = this.historyIndex - 1;
                    const entry = this.history[nextIndex];
                    await this.navigateTo(entry.path, entry.volume, false, { fromHistory: true, targetHistoryIndex: nextIndex });
                }

    async goForward() {
                    if (!this.canGoForward()) {
                        return;
                    }
                    const nextIndex = this.historyIndex + 1;
                    const entry = this.history[nextIndex];
                    await this.navigateTo(entry.path, entry.volume, false, { fromHistory: true, targetHistoryIndex: nextIndex });
                }

    async goUp() {
                    if (!this.canGoUp()) {
                        return;
                    }
                    const parts = this.pathValue.split('/').filter(Boolean);
                    parts.pop();
                    await this.navigateTo(parts.join('/'));
                }

    async refreshCurrent() {
        this._cancelPendingTrashEnter();
        const refreshToken = (this._refreshToken = (this._refreshToken || 0) + 1);
        const startNav = this.navToken;
        const startTrash = Boolean(this.trashMode);
        const startTrashToken = this._trashToggleToken || 0;
        const mod = this._navigationAsyncModule || await this._tryLoad('loadNavigationAsyncModule');
        if (
            !mod
            || this.isDisconnected
            || this._refreshToken !== refreshToken
            || this.navToken !== startNav
            || Boolean(this.trashMode) !== startTrash
            || (this._trashToggleToken || 0) !== startTrashToken
        ) {
            return;
        }
        return mod.refreshCurrent(this);
    }

    async refreshDirectoryAndTree(opts = {}) {
        const startNav = this.navToken;
        const startTrash = Boolean(this.trashMode);
        const mod = this._navigationAsyncModule || await this._tryLoad('loadNavigationAsyncModule');
        if (this.isDisconnected || this.navToken !== startNav || Boolean(this.trashMode) !== startTrash) {
            return null;
        }
        if (!mod) {
            return false;
        }
        return mod.refreshDirectoryAndTree(this, opts);
    }

    _buildListParams(volume, path, { activeType = 'all', activeSearch = '', serverRefresh = false, allowFallback = false, includeTree = false } = {}) {
        const sortBy = this.sortByValue || 'name';
        const sortDir = this.sortDirValue || 'asc';
        const perPage = Math.max(1, this.perPageValue || 24);
        const params = new URLSearchParams({
            profile: this.profileValue,
            volume: volume || '',
            path: path || '',
            locale: this.localeValue || '',
            all: '1',
            compact: '1',
            hybridLimit: '500',
            perPage: String(perPage),
            sortBy,
            sortDir,
        });
        if (activeType !== 'all') {
            params.set('type', activeType);
        }
        if (activeSearch !== '') {
            params.set('search', activeSearch);
        }
        if (serverRefresh) {
            params.set('refresh', '1');
        }
        if (allowFallback) {
            params.set('fallback', '1');
        }
        if (includeTree) {
            params.set('includeTree', '1');
        }
        return { params, sortBy, sortDir, perPage };
    }

    _commitDirectoryData(data, res, { fallbackVol, activeType, activeSearch, sortBy, sortDir, perPage }) {
        const resolvedVol = typeof data.volume === 'string' ? data.volume : fallbackVol;
        const resolvedPath = data.path || '';
        const resolvedItems = this.expandCompactItems(data.items || [], data.urlBases || null, resolvedVol);
        if (!data.serverPaginated && resolvedItems.length > 1) {
            const foldersFirst = this.getCapabilities().foldersFirst !== false;
            resolvedItems._fmServerSortedSig = `${sortBy}:${sortDir}:${foldersFirst ? '1' : '0'}:${this.localeValue || ''}`;
        }
        const resolvedKey = this.cacheKey(resolvedVol, resolvedPath);
        this.setDirCache(resolvedKey, resolvedItems);
        const nextEtag = res.headers?.get?.('ETag');
        if (nextEtag && this.dirEtags) {
            this.dirEtags.set(resolvedKey, nextEtag);
        } else {
            this.dirEtags?.delete?.(resolvedKey);
        }
        const appliedServerFilter = Boolean(data.serverPaginated && data.filterApplied);
        const pageNum = Number(data.page || 1);
        if (this.dirMeta) {
            this.dirMeta.set(resolvedKey, {
                serverPaginated: Boolean(data.serverPaginated),
                total: Number(data.total ?? resolvedItems.length),
                page: pageNum,
                perPage: Number(data.perPage || perPage),
                totalPages: Number(data.totalPages || 1),
                sortBy,
                sortDir,
                typeFilter: appliedServerFilter ? activeType : 'all',
                search: appliedServerFilter ? activeSearch : '',
            });
        }
        const includedTree = Array.isArray(data.tree);
        if (includedTree && this.treeCache) {
            const normalizedTree = this.normalizeTreeFolders(data.tree);
            this.treeCache.set(resolvedVol, normalizedTree);
            this.persistSessionTree?.(resolvedVol, normalizedTree, '');
        }
        this._invalidateHydratedSnapshot(resolvedVol, [resolvedPath], includedTree);
        return { resolvedVol, resolvedPath, resolvedItems, pageNum, includedTree };
    }

    /**
     * @returns {Promise<boolean|null>} true = applied, false = genuine failure, null = superseded or aborted (stale)
     */
    async fetchDirectory(volume, path, silent = false, serverRefresh = false, allowFallback = false, includeTree = false, persistLocation = true) {
        if (this.isDisconnected) {
            return null;
        }
        this.lastFetchFallbackApplied = false;
        this.lastFetchIncludedTree = false;
        if (!this.listUrlValue) {
            return false;
        }
        clearTimeout(this._hoverPrefetchTimer);
        this._hoverPrefetchTimer = null;
        if (this.abortController) {
            this.abortController.abort();
        }
        const controller = new AbortController();
        this.abortController = controller;
        const expectedCacheKey = this.cacheKey(volume || '', path || '');
        const inFlightPrefetch = this._prefetchControllers?.get?.(expectedCacheKey);
        if (inFlightPrefetch) {
            try { inFlightPrefetch.abort(); } catch (_) { }
            this._prefetchControllers.delete(expectedCacheKey);
        }
        this._prefetchInFlight?.delete?.(expectedCacheKey);
        this._prefetchMeta?.delete?.(expectedCacheKey);
        this._activeDirFetchKey = expectedCacheKey;
        const requestToken = (this.dirRequestToken = (this.dirRequestToken || 0) + 1);
        this.setLoading(true, 'dir');
        const activeType = this.typeFilterValue || 'all';
        const activeSearch = this.recursiveSearch ? '' : (this.rawSearchQuery || this.searchQuery || '');
        const listMeta = this._buildListParams(volume, path, { activeType, activeSearch, serverRefresh, allowFallback, includeTree });
        const reqHeaders = { 'X-Requested-With': 'XMLHttpRequest' };
        const cachedEtag = !serverRefresh && !includeTree && !this.dirMeta?.get(expectedCacheKey)?.serverPaginated && this.dirCache.has(expectedCacheKey)
            ? this.dirEtags?.get(expectedCacheKey) : null;
        if (cachedEtag) {
            reqHeaders['If-None-Match'] = cachedEtag;
        }
        const listSep = this.listUrlValue.includes('?') ? '&' : '?';
        const fetchPromise = fetch(`${this.listUrlValue}${listSep}${listMeta.params.toString()}`, { signal: controller.signal, headers: reqHeaders });
        fetchPromise.catch(() => {});
        let mod = this._navigationAsyncModule;
        if (!mod) {
            try {
                mod = await this.loadNavigationAsyncModule();
            } catch (_) {
                controller.abort();
                if (this.abortController === controller) {
                    this.abortController = null;
                    this._activeDirFetchKey = null;
                    this.setLoading(false, 'dir');
                }
                if (!silent && !this.isDisconnected) {
                    this.showStatus?.(this.t('errors.network'), 'danger');
                }
                return false;
            }
        }
        if (this.isDisconnected || this.trashMode || requestToken !== this.dirRequestToken) {
            try { controller.abort(); } catch (_) {}
            if (this.abortController === controller) {
                this.abortController = null;
                this._activeDirFetchKey = null;
                this.setLoading(false, 'dir');
            }
            return null;
        }
        return mod.completeFetchDirectory(this, fetchPromise, controller, {
            volume, path, silent, expectedCacheKey, activeType, activeSearch, requestToken, persistLocation, serverRefresh, allowFallback, includeTree, ...listMeta,
        });
    }

                    isServerPaginatedDirectory() {
                        if (this.trashMode) {
                            return false;
                        }
                        if (this.recursiveSearch && this.isRecursiveQueryReady()) {
                            return false;
                        }
                        const meta = this.dirMeta?.get(this.cacheKey(this.volumeValue, this.pathValue));
                        return Boolean(meta?.serverPaginated);
                    }

                    getCompactFileProto() {
                        if (!this._compactFileProto) {
                            const ctrl = this;
                            const proto = {};
                            Object.defineProperty(proto, 'sizeFormatted', {
                                enumerable: true,
                                configurable: true,
                                get() {
                                    return ctrl.formatBytes(this.size);
                                },
                                set(v) {
                                    Object.defineProperty(this, 'sizeFormatted', {
                                        value: v,
                                        writable: true,
                                        enumerable: true,
                                        configurable: true,
                                    });
                                },
                            });
                            this._compactFileProto = proto;
                        }
                        return this._compactFileProto;
                    }

                    expandCompactItems(items, urlBases, volume) {
                        if (!Array.isArray(items) || items.length === 0) {
                            return [];
                        }
                        const downloadBase = typeof urlBases?.download === 'string' && urlBases.download !== '' ? urlBases.download : null;
                        const thumbBase = typeof urlBases?.thumb === 'string' && urlBases.thumb !== '' ? urlBases.thumb : null;
                        const baseDir = typeof urlBases?.dir === 'string' ? urlBases.dir : '';
                        const publicPrefix = typeof urlBases?.publicPrefix === 'string' && urlBases.publicPrefix !== '' ? urlBases.publicPrefix : null;
                        const profile = this.profileValue || 'default';
                        const vol = typeof volume === 'string' ? volume : (this.volumeValue || '');
                        const basePrefix = new URLSearchParams({ profile, volume: vol }).toString();
                        const downloadPrefix = downloadBase ? `${downloadBase}${downloadBase.includes('?') ? '&' : '?'}${basePrefix}&path=` : null;
                        const thumbPrefix = thumbBase ? `${thumbBase}${thumbBase.includes('?') ? '&' : '?'}${basePrefix}&path=` : null;
                        const fileProto = this.getCompactFileProto();
                        const encodeRfc3986 = (seg) => encodeURIComponent(seg).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`);
                        const encBaseParam = baseDir ? encodeRfc3986(baseDir) : '';
                        const cleanBaseDir = baseDir ? baseDir.replace(/^\/+/, '') : '';
                        const encBaseSegs = cleanBaseDir
                            ? cleanBaseDir.split('/').map(encodeRfc3986).join('/')
                            : '';

                        return items.map((item) => {
                            if (!item || typeof item !== 'object') {
                                return item;
                            }
                            const hasExplicitPath = typeof item.path === 'string';
                            const itemName = String(item.name ?? '');
                            const resolvedPath = hasExplicitPath
                                ? item.path
                                : (baseDir ? `${baseDir}/${itemName}` : itemName);
                            if (item.kind === 'folder') {
                                return {
                                    kind: 'folder',
                                    name: item.name,
                                    path: resolvedPath,
                                    color: item.color ?? null,
                                    icon: item.icon ?? null,
                                    pinned: Boolean(item.pinned),
                                    lastModified: item.lastModified ?? 0,
                                    itemCount: item.itemCount ?? null,
                                };
                            }

                            const dotIdx = itemName.lastIndexOf('.');
                            const derivedExt = (dotIdx > 0 && dotIdx < itemName.length - 1) ? itemName.slice(dotIdx + 1).toLowerCase() : '';
                            const extension = item.extension !== undefined ? (item.extension || '') : derivedExt;
                            const derivedCategory = IMAGE_CATEGORY_EXTS.has(extension)
                                ? 'image'
                                : (VIDEO_CATEGORY_EXTS.has(extension) ? 'video' : 'doc');
                            const category = item.category || derivedCategory;
                            const isImage = item.isImage !== undefined ? Boolean(item.isImage) : (category === 'image');
                            const canUseFastBase = !hasExplicitPath && !itemName.includes('/') && (!baseDir || encBaseSegs !== '');
                            let encItemName = null;
                            const getEncItemName = () => {
                                if (encItemName === null) {
                                    encItemName = encodeRfc3986(itemName);
                                }
                                return encItemName;
                            };
                            let reconstructedPublicUrl = null;
                            if (!item.url && publicPrefix) {
                                if (canUseFastBase) {
                                    reconstructedPublicUrl = encBaseSegs
                                        ? `${publicPrefix}/${encBaseSegs}/${getEncItemName()}`
                                        : `${publicPrefix}/${getEncItemName()}`;
                                } else {
                                    reconstructedPublicUrl = `${publicPrefix}/${resolvedPath.replace(/^\/+/, '').split('/').map(encodeRfc3986).join('/')}`;
                                }
                            }
                            const needsEncPath = (!item.downloadUrl && downloadPrefix)
                                || (!item.url && !reconstructedPublicUrl && downloadPrefix)
                                || (item.thumbUrl === undefined && isImage && thumbPrefix);
                            const encPath = needsEncPath
                                ? (hasExplicitPath
                                    ? encodeRfc3986(resolvedPath)
                                    : (baseDir ? `${encBaseParam}%2F${getEncItemName()}` : getEncItemName()))
                                : '';
                            const downloadUrl = item.downloadUrl
                                || (downloadPrefix ? `${downloadPrefix}${encPath}` : '');
                            const inlineUrl = item.url
                                || reconstructedPublicUrl
                                || (downloadPrefix ? `${downloadPrefix}${encPath}&inline=1` : downloadUrl);
                            const lmVal = item.lastModified ?? 0;
                            const lmParam = typeof lmVal === 'number' ? String(lmVal) : encodeURIComponent(String(lmVal));
                            const thumbUrl = item.thumbUrl !== undefined
                                ? item.thumbUrl
                                : (isImage && thumbPrefix ? `${thumbPrefix}${encPath}&v=${lmParam}` : null);
                            const numSize = Number(item.size || 0);
                            const fileObj = Object.create(fileProto);
                            fileObj.kind = 'file';
                            fileObj.name = item.name;
                            fileObj.path = resolvedPath;
                            fileObj.size = numSize;
                            fileObj.extension = extension;
                            fileObj.category = category;
                            fileObj.lastModified = item.lastModified ?? 0;
                            fileObj.createdAt = item.createdAt !== undefined
                                ? item.createdAt
                                : (urlBases?.noCreatedAt ? null : (item.lastModified ?? null));
                            fileObj.isImage = isImage;
                            fileObj.url = inlineUrl;
                            fileObj.downloadUrl = downloadUrl;
                            fileObj.thumbUrl = thumbUrl;
                            fileObj.meta = item.meta ?? null;
                            if (item.sizeFormatted) {
                                fileObj.sizeFormatted = item.sizeFormatted;
                            }

                            return fileObj;
                        });
                    }

                    async fetchServerPage(targetPage = 1, force = false) {
                        if (this.isDisconnected || this.trashMode || !this.listUrlValue) {
                            return null;
                        }
                        this.cancelSearchTimers();
                        if (this.abortController) {
                            this.abortController.abort();
                            this.abortController = null;
                            this.setLoading(false, 'dir');
                        }
                        const requestToken = (this.dirRequestToken = (this.dirRequestToken || 0) + 1);
                        const guard = {
                            volume: this.volumeValue || '',
                            path: this.pathValue || '',
                            requestToken,
                        };
                        const mod = this._navigationAsyncModule || await this._tryLoad('loadNavigationAsyncModule');
                        if (this.isDisconnected || this.trashMode || this.dirRequestToken !== requestToken) {
                            return null;
                        }
                        if (!mod) {
                            if (!this.abortController) {
                                this.setLoading(false, 'dir');
                            }
                            return false;
                        }
                        return mod.fetchServerPage(this, targetPage, force, guard);
                    }

                    getActiveItemList() {
                        if (this.recursiveSearch && this.isRecursiveQueryReady() && Array.isArray(this.recursiveItems)) {
                            return this.recursiveItems;
                        }
                        return this.dirCache.get(this.cacheKey(this.volumeValue, this.pathValue)) || [];
                    }

                    getActiveItemsByPathMap(rawItems = null) {
                        const list = Array.isArray(rawItems) ? rawItems : this.getActiveItemList();
                        if (this._activeItemsByPath && this._activeItemsSourceRef === list) {
                            return this._activeItemsByPath;
                        }
                        const map = new Map();
                        for (const item of list) {
                            if (item && typeof item.path === 'string') {
                                map.set(item.path, item);
                            }
                        }
                        this._activeItemsByPath = map;
                        this._activeItemsSourceRef = list;
                        return map;
                    }

                    getItemSearchCache(item) {
                        if (!item || typeof item !== 'object') {
                            return null;
                        }
                        if (!this._itemSearchCache) {
                            this._itemSearchCache = new WeakMap();
                        }
                        let cached = this._itemSearchCache.get(item);
                        if (!cached) {
                            const meta = item.meta;
                            cached = {
                                name: this.foldSearch(item.name),
                                tags: Array.isArray(meta?.tags) ? meta.tags.map((tag) => this.foldSearch(tag)) : [],
                                fields: [meta?.alt, meta?.title, meta?.caption]
                                    .filter((field) => typeof field === 'string' && field !== '')
                                    .map((field) => this.foldSearch(field)),
                            };
                            this._itemSearchCache.set(item, cached);
                        }
                        return cached;
                    }

                    itemMatchesSearch(item, query, isFolded = false) {
                        const foldedQuery = isFolded ? String(query || '') : this.foldSearch(query);
                        const tagOnly = foldedQuery.startsWith('#');
                        const needle = tagOnly ? foldedQuery.slice(1).trim() : foldedQuery;
                        if (!needle) {
                            return true;
                        }
                        const cached = this.getItemSearchCache(item);
                        if (!cached) {
                            return false;
                        }
                        if (!tagOnly && cached.name.includes(needle)) {
                            return true;
                        }
                        if (cached.tags.some((tag) => tag.includes(needle))) {
                            return true;
                        }
                        if (tagOnly) {
                            return false;
                        }
                        return cached.fields.some((field) => field.includes(needle));
                    }

                    reconcileFallbackNavigationState(volume, deadPath, fallbackPath) {
                        return this._callLazy('loadNavigationAsyncModule', 'reconcileFallbackNavigationState', volume, deadPath, fallbackPath);
                    }

                    // =========================================================================
                    // 0ms Client-Side Filter, Search, Sort, Paginate & Render
                    // =========================================================================
                    applyClientView() {
                        this.cancelScheduledRender('_searchRenderRaf');
                        this.dragging = null;
                        if (!this.hasContentAreaTarget || this.trashMode) {
                            return;
                        }
                        this.syncNavButtons();

                        const isRecursiveActive = this.recursiveSearch && this.isRecursiveQueryReady() && Array.isArray(this.recursiveItems);
                        const rawItems = this.getActiveItemList();
                        this.getActiveItemsByPathMap(rawItems);
                        const serverMeta = !isRecursiveActive ? this.dirMeta?.get(this.cacheKey(this.volumeValue, this.pathValue)) : null;
                        const isServerPaginated = Boolean(serverMeta?.serverPaginated);
                        const query = this.searchQuery;
                        const typeFilter = this.typeFilterValue;
                        const sortBy = this.sortByValue;
                        const sortDir = this.sortDirValue;
                        const foldersFirst = this.getCapabilities().foldersFirst !== false;
                        const locale = this.localeValue || '';

                        const cached = this._viewFilterCache;
                        const canReuseCacheBase = Boolean(
                            cached
                            && cached.rawItems === rawItems
                            && cached.isRecursiveActive === isRecursiveActive
                            && cached.isServerPaginated === isServerPaginated
                            && cached.query === query
                            && cached.typeFilter === typeFilter
                            && cached.sortBy === sortBy
                            && cached.foldersFirst === foldersFirst
                            && cached.locale === locale,
                        );
                        let filtered;
                        if (canReuseCacheBase && cached.sortDir === sortDir) {
                            filtered = cached.filtered;
                        } else if (canReuseCacheBase && !isServerPaginated && !isRecursiveActive && sortBy === 'name') {
                            // O(N) partition reverse when only sortDir flipped on unique single-directory names
                            if (foldersFirst) {
                                let splitIdx = 0;
                                while (splitIdx < cached.filtered.length && cached.filtered[splitIdx].kind === 'folder') {
                                    splitIdx += 1;
                                }
                                filtered = [
                                    ...cached.filtered.slice(0, splitIdx).reverse(),
                                    ...cached.filtered.slice(splitIdx).reverse(),
                                ];
                            } else {
                                filtered = [...cached.filtered].reverse();
                            }
                            this._viewFilterCache = { ...cached, sortDir, filtered };
                        } else {
                            filtered = isServerPaginated
                                ? [...rawItems]
                                : rawItems.filter((item) => {
                                    if (query && !this.itemMatchesSearch(item, query, true)) {
                                        return false;
                                    }
                                    if (typeFilter === 'all') {
                                        return true;
                                    }
                                    if (typeFilter === 'folder') {
                                        return item.kind === 'folder';
                                    }
                                    return item.kind === 'file' && item.category === typeFilter;
                                });

                            const serverSortedSig = `${sortBy}:${sortDir}:${foldersFirst ? '1' : '0'}:${locale}`;
                            const alreadySortedByServer = !isServerPaginated
                                && !isRecursiveActive
                                && rawItems._fmServerSortedSig === serverSortedSig;
                            if (!isServerPaginated && !alreadySortedByServer && filtered.length > 1) {
                                const dir = sortDir === 'desc' ? -1 : 1;
                                const collator = this.getCollator();
                                filtered.sort((a, b) => {
                                    const aFolder = a.kind === 'folder';
                                    const bFolder = b.kind === 'folder';
                                    if (foldersFirst && aFolder !== bFolder) {
                                        return aFolder ? -1 : 1;
                                    }
                                    let cmp = 0;
                                    if (sortBy === 'size') {
                                        cmp = (a.size || 0) - (b.size || 0);
                                    } else if (sortBy === 'date') {
                                        cmp = (a.lastModified || 0) - (b.lastModified || 0);
                                    } else if (sortBy === 'type') {
                                        cmp = collator.compare(String(a.extension || ''), String(b.extension || ''));
                                        if (cmp === 0) {
                                            cmp = collator.compare(String(a.name || ''), String(b.name || ''));
                                        }
                                    } else {
                                        cmp = collator.compare(String(a.name || ''), String(b.name || ''));
                                    }
                                    return cmp * dir;
                                });
                            }

                            this._viewFilterCache = {
                                rawItems,
                                isRecursiveActive,
                                isServerPaginated,
                                query,
                                typeFilter,
                                sortBy,
                                sortDir,
                                foldersFirst,
                                locale,
                                filtered,
                            };
                        }

                        if (this.selectedMap && this.selectedMap.size > 0) {
                            const useFastUnfilteredCheck = !isRecursiveActive && !query && typeFilter === 'all' && this.selectedMap.size <= 8;
                            const validSet = useFastUnfilteredCheck
                                ? this.getActiveItemsByPathMap(rawItems)
                                : new Set(filtered.map((item) => item.path));
                            for (const selPath of Array.from(this.selectedMap.keys())) {
                                if (!validSet.has(selPath)) {
                                    this.selectedMap.delete(selPath);
                                }
                            }
                            if (this.lastSelectedPath && !validSet.has(this.lastSelectedPath)) {
                                this.lastSelectedPath = null;
                            }
                        }

                        const perPage = Math.max(1, this.perPageValue);
                        const total = isServerPaginated ? Math.max(filtered.length, Number(serverMeta.total || 0)) : filtered.length;
                        this.totalPages = isServerPaginated
                            ? Math.max(1, Number(serverMeta.totalPages || Math.ceil(total / perPage)))
                            : Math.max(1, Math.ceil(total / perPage));
                        this.pageValue = Math.min(Math.max(1, this.pageValue), this.totalPages);
                        const pageItems = isServerPaginated
                            ? filtered
                            : filtered.slice((this.pageValue - 1) * perPage, (this.pageValue - 1) * perPage + perPage);

                        const isTileSplitMode = this.viewModeValue !== 'list' && this.activeFolderStyle !== 'card';
                        let tileFolders = null;
                        let tileFiles = null;
                        if (isTileSplitMode) {
                            tileFolders = [];
                            tileFiles = [];
                            for (let i = 0; i < pageItems.length; i += 1) {
                                const item = pageItems[i];
                                if (item.kind === 'folder') {
                                    tileFolders.push(item);
                                } else {
                                    tileFiles.push(item);
                                }
                            }
                        }

                        this.currentDisplayedItems = filtered;
                        this.renderedPaths = isTileSplitMode
                            ? [...tileFolders, ...tileFiles].map((item) => item.path)
                            : pageItems.map((item) => item.path);
                        this.updatePagination(total, this.pageValue, this.totalPages);

                        const prevActiveEl = typeof document !== 'undefined' ? document.activeElement : null;
                        const hadFocusInsideElement = Boolean(
                            prevActiveEl
                            && prevActiveEl !== document.body
                            && this.element?.contains?.(prevActiveEl),
                        );

                        this.ensureDelegatedSurfaceListeners();
                        if (pageItems.length === 0) {
                            this.cancelPendingImages(this.contentAreaTarget);
                            this._cardDomByPath?.clear?.();
                            this._prevSelectedPaths?.clear?.();
                            this._prevCutPaths?.clear?.();
                            this.contentAreaTarget.innerHTML = this.renderEmptyState();
                            this.syncSelectionUi(false, true);
                            if (hadFocusInsideElement) {
                                const nowActive = typeof document !== 'undefined' ? document.activeElement : null;
                                if (!nowActive || nowActive === document.body || !this.element?.contains?.(nowActive)) {
                                    this.restoreRootFocus();
                                }
                            }
                            return;
                        }

                        const bannerHtml = isRecursiveActive
                            ? `<div class="liveux-fm-muted liveux-fm-text-xs" style="margin-bottom: 10px;">🔎 ${this.escapeHtml(this.t('search.recursive_results', { count: total }))}</div>`
                            : '';

                        const cutSet = (this.clipboard?.mode === 'move' && this.clipboard.volume === this.volumeValue)
                            ? new Set(this.clipboard.paths)
                            : null;
                        this._renderCutSet = cutSet;
                        const renderCaps = this.getCapabilities();
                        const allowDrag = renderCaps.allowDragMove !== false;
                        const allowCtx = renderCaps.allowContextMenu !== false;
                        const moreLabelAttr = this.escapeAttr(this.t('actions.more'));
                        this._renderCtx = {
                            caps: renderCaps,
                            iconSet: this.getIconSet(),
                            allowDrag,
                            allowCtx,
                            moreBtn: allowCtx
                                ? `<button type="button" class="liveux-fm-card-more" title="${moreLabelAttr}" aria-label="${moreLabelAttr}" data-fm-action="more">${MORE_ICON_SVG}</button>`
                                : '',
                            moreRowBtn: allowCtx
                                ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-ghost" title="${moreLabelAttr}" aria-label="${moreLabelAttr}" data-fm-action="more">⋯</button>`
                                : '',
                            safeVol: this.escapeAttr(this.volumeValue),
                            safeThumbFit: this.escapeAttr(this.thumbFitValue),
                            folderLabelHtml: this.escapeHtml(this.t('empty.folder_label')),
                            fileFallbackLabel: this.t('ui.file_label'),
                            thumbRenderCount: 0,
                        };
                        this.cancelPendingImages(this.contentAreaTarget);
                        try {
                            if (this.viewModeValue === 'list') {
                                this.contentAreaTarget.innerHTML = `${bannerHtml}<div class="liveux-fm-list">${this.renderListHeader()}${pageItems.map((item, idx) => this.renderListItem(item, isRecursiveActive, idx)).join('')}</div>`;
                            } else if (this.activeFolderStyle === 'card') {
                                this.contentAreaTarget.innerHTML = `${bannerHtml}<div class="liveux-fm-grid">${pageItems.map((item, idx) => this.renderGridItem(item, isRecursiveActive, idx)).join('')}</div>`;
                            } else {
                                const foldersHtml = tileFolders.length > 0
                                    ? `<div class="liveux-fm-folder-grid">${tileFolders.map((item, idx) => this.renderGridItem(item, isRecursiveActive, idx)).join('')}</div>`
                                    : '';
                                const filesHtml = tileFiles.length > 0
                                    ? `<div class="liveux-fm-grid">${tileFiles.map((item, idx) => this.renderGridItem(item, isRecursiveActive, idx)).join('')}</div>`
                                    : '';
                                this.contentAreaTarget.innerHTML = `${bannerHtml}${foldersHtml}${filesHtml}`;
                            }
                        } finally {
                            this._renderCutSet = null;
                            this._renderCtx = null;
                        }

                        if (!this._cardDomByPath) {
                            this._cardDomByPath = new Map();
                        } else {
                            this._cardDomByPath.clear();
                        }
                        const indexCardEl = (card) => {
                            const p = card?.dataset?.path;
                            if (typeof p !== 'string') {
                                return;
                            }
                            const isFile = card.hasAttribute ? card.hasAttribute('data-fm-file-card') : card.dataset?.ctxKind !== 'folder';
                            const fc = card.firstElementChild;
                            const cb = isFile ? (fc?.tagName === 'INPUT' && fc.type === 'checkbox' ? fc : (card.querySelector?.('input[type="checkbox"]') || null)) : null;
                            this._cardDomByPath.set(p, { card, cb });
                        };
                        const rootChildren = this.contentAreaTarget.children;
                        if (rootChildren?.length > 0 && typeof rootChildren[0]?.children?.length === 'number') {
                            for (const group of rootChildren) {
                                if (group.children) {
                                    for (const child of group.children) {
                                        indexCardEl(child);
                                    }
                                }
                            }
                        } else {
                            this.contentAreaTarget.querySelectorAll?.('[data-fm-file-card], [data-fm-folder-card]')?.forEach(indexCardEl);
                        }
                        this._prevSelectedPaths = new Set(this.selectedMap ? this.selectedMap.keys() : []);
                        this._prevCutPaths = cutSet ? new Set(cutSet) : new Set();
                        this.syncSelectionUi(false, true);
                        if (hadFocusInsideElement) {
                            const nowActive = typeof document !== 'undefined' ? document.activeElement : null;
                            if (!nowActive || nowActive === document.body || !this.element?.contains?.(nowActive)) {
                                this.restoreRootFocus();
                            }
                        }
                    }

                    renderListHeader() {
                        const allowSort = (this._renderCtx?.caps || this.getCapabilities()).showSort !== false;
                        const colEl = (col, key) => {
                            const cls = `liveux-fm-list-col-${col}`;
                            const txt = this.escapeHtml(this.t(key));
                            if (!allowSort) {
                                return `<span class="${cls}">${txt}</span>`;
                            }
                            const cur = this.sortByValue === col;
                            return `<button type="button" class="liveux-fm-list-col-btn ${cls}${cur ? ' is-active' : ''}" data-sort-col="${col}" data-fm-action="sort-col">${txt}${cur ? (this.sortDirValue === 'asc' ? ' ↑' : ' ↓') : ''}</button>`;
                        };
                        return `<div class="liveux-fm-list-header"><span class="liveux-fm-list-col-check"></span><span class="liveux-fm-list-col-thumb"></span>${colEl('name', 'sort.field_name')}${colEl('type', 'sort.field_type')}${colEl('size', 'sort.field_size')}${colEl('date', 'sort.field_date')}<span class="liveux-fm-list-col-act"></span></div>`;
                    }

                    renderEmptyState() {
                        const svg = (sz, sw, d) => `<svg width="${sz}" height="${sz}" fill="none" stroke="currentColor" stroke-width="${sw}" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="${d}"/></svg>`;
                        if (Boolean(this.searchQuery) || (this.typeFilterValue && this.typeFilterValue !== 'all')) {
                            return `<div class="liveux-fm-empty-state"><div class="liveux-fm-empty-icon">${svg(24, 1.6, 'm21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z')}</div><div class="liveux-fm-empty-title">${this.escapeHtml(this.t('empty.filtered'))}</div><div class="liveux-fm-empty-actions"><button type="button" class="liveux-fm-btn" data-fm-action="clear-filters">${this.escapeHtml(this.t('actions.clear_filters'))}</button></div></div>`;
                        }
                        const caps = this.getCapabilities();
                        const btns = [];
                        if (caps.upload) {
                            btns.push(`<button type="button" class="liveux-fm-btn liveux-fm-btn-primary" data-fm-action="open-upload">${svg(13, 2, 'M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5')}<span>${this.escapeHtml(this.t('actions.upload'))}</span></button>`);
                        }
                        if (caps.createFolder) {
                            btns.push(`<button type="button" class="liveux-fm-btn" data-fm-action="open-new-folder">${svg(13, 1.8, 'M12 10.5v6m3-3H9m4.06-7.19-2.12-2.12a1.5 1.5 0 0 0-1.061-.44H4.5A2.25 2.25 0 0 0 2.25 6v12a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9a2.25 2.25 0 0 0-2.25-2.25h-5.379a1.5 1.5 0 0 1-1.06-.44Z')}<span>${this.escapeHtml(this.t('actions.new_folder'))}</span></button>`);
                        }
                        return `<div class="liveux-fm-empty-state"><div class="liveux-fm-empty-icon">${this.renderFolderSvg(26, null, true)}</div><div class="liveux-fm-empty-title">${this.escapeHtml(this.t('empty.folder'))}</div>${caps.upload && caps.allowDropzoneUpload !== false ? `<div class="liveux-fm-empty-hint">${this.escapeHtml(this.t('empty.drop_hint'))}</div>` : ''}${btns.length > 0 ? `<div class="liveux-fm-empty-actions">${btns.join('')}</div>` : ''}</div>`;
                    }

                    ensureBuiltinIconsLoaded() {
                        if (extraBuiltinIconsMod) {
                            return Promise.resolve(extraBuiltinIconsMod);
                        }
                        if (this._builtinIconsPatchPromise) {
                            return this._builtinIconsPatchPromise;
                        }
                        if (!extraBuiltinIconsPromise) {
                            extraBuiltinIconsPromise = import('../js/builtin_icons_module.js').then((mod) => {
                                extraBuiltinIconsMod = mod;
                                return mod;
                            }).catch(() => {
                                extraBuiltinIconsPromise = null;
                                return null;
                            });
                        }
                        this._builtinIconsPatchPromise = extraBuiltinIconsPromise.then((mod) => {
                            mod?.patchPendingBuiltinIcons?.(this, synthesizeBuiltinFileSvg);
                            return mod;
                        }).finally(() => {
                            this._builtinIconsPatchPromise = null;
                        });
                        return this._builtinIconsPatchPromise;
                    }

                    registerFolderBadgeFallbacks(pathsMap) {
                        if (!pathsMap || typeof pathsMap !== 'object') {
                            return;
                        }
                        for (const [k, v] of Object.entries(pathsMap)) {
                            if (typeof v === 'string' && !Object.prototype.hasOwnProperty.call(extraFolderBadgePaths, k)) {
                                extraFolderBadgePaths[k] = v;
                            }
                        }
                    }

                    ensureBuiltinFolderBadgesLoaded() {
                        if (this._folderBadgesPromise) {
                            return this._folderBadgesPromise;
                        }
                        this._folderBadgesPromise = import('../js/folder_badges_module.js').then((mod) => {
                            mod?.patchPendingFolderBadges?.(this, extraFolderBadgePaths);
                        }).catch(() => {
                            this._folderBadgesPromise = null;
                        });
                        return this._folderBadgesPromise;
                    }

                    _getCachedIconSetSvg(iconSet, slotKey, rawSvg, safeSize) {
                        if (!rawSvg) {
                            return '';
                        }
                        if (sharedIconSetSvgCache && iconSet && typeof iconSet === 'object' && (!this.svgSanitizeCache || this.svgSanitizeCache === sharedSvgSanitizeCache)) {
                            let setMap = sharedIconSetSvgCache.get(iconSet);
                            if (!setMap) {
                                setMap = new Map();
                                sharedIconSetSvgCache.set(iconSet, setMap);
                            }
                            const shortKey = `${safeSize}|${slotKey}`;
                            const hit = setMap.get(shortKey);
                            if (hit !== undefined && hit.raw === rawSvg) {
                                return hit.clean;
                            }
                            const clean = this.sanitizeInlineSvg(rawSvg, safeSize);
                            setMap.set(shortKey, { raw: rawSvg, clean });
                            return clean;
                        }
                        return this.sanitizeInlineSvg(rawSvg, safeSize);
                    }

                    renderFolderSvg(size = 48, color = null, inverted = false, icon = null) {
                        const safeSize = Math.max(8, Math.min(256, parseInt(size, 10) || 48));
                        const iconSet = (this._renderCtx || this._treeRenderCtx)?.iconSet || this.getIconSet();
                        const builtinName = iconSet.builtin || (BUILTIN_ICON_SET_NAMES.has(this.iconSetNameValue) ? this.iconSetNameValue : '');
                        const badgeKey = typeof icon === 'string' ? icon.trim() : '';
                        const fCacheKey = `${builtinName}|${safeSize}|${color || ''}|${inverted ? '1' : '0'}|${badgeKey}`;
                        if (this._folderSvgCacheIconSet === iconSet && this._folderSvgCache?.has(fCacheKey)) {
                            return this._folderSvgCache.get(fCacheKey);
                        }
                        const builtinColor = builtinName && Object.prototype.hasOwnProperty.call(BUILTIN_DEFAULT_COLORS, builtinName) ? BUILTIN_DEFAULT_COLORS[builtinName] : '#2563eb';
                        const defaultColor = this.sanitizeHexColor(iconSet.defaultFolderColor) || builtinColor;
                        const effectiveColor = inverted ? 'currentColor' : (this.sanitizeHexColor(color) || defaultColor);
                        const rawSvg = iconSet.icons?.folder || '';
                        let cleanSvg = this._getCachedIconSetSvg(iconSet, 'folder', rawSvg, safeSize);
                        let pendingBuiltinAttr = '';
                        if (!cleanSvg && builtinName && BUILTIN_ICON_SET_NAMES.has(builtinName)) {
                            const extraBody = builtinName === 'classic'
                                ? CLASSIC_FOLDER_BODY
                                : extraBuiltinIconsMod?.EXTRA_BUILTIN_FOLDER_BODIES?.[builtinName];
                            const resolvedSet = extraBody ? builtinName : 'classic';
                            if (!extraBody) {
                                this.ensureBuiltinIconsLoaded();
                                pendingBuiltinAttr = ` data-pending-builtin-folder="${this.escapeAttr(builtinName)}" data-icon-px="${safeSize}"`;
                            }
                            const bKey = `${resolvedSet}|${safeSize}`;
                            cleanSvg = sharedBuiltinFolderSvgCache.get(bKey);
                            if (!cleanSvg) {
                                cleanSvg = `<svg width="${safeSize}" height="${safeSize}" viewBox="0 0 48 48" fill="none">${extraBody || CLASSIC_FOLDER_BODY}</svg>`;
                                if (sharedBuiltinFolderSvgCache.size >= 64) {
                                    sharedBuiltinFolderSvgCache.clear();
                                }
                                sharedBuiltinFolderSvgCache.set(bKey, cleanSvg);
                            }
                        }

                        const baseMarkup = cleanSvg
                            || `<svg width="${safeSize}" height="${safeSize}" viewBox="0 0 24 24" fill="currentColor" class="liveux-fm-shrink-0"><path d="M19.5 21a3 3 0 0 0 3-3v-4.5a3 3 0 0 0-3-3h-15a3 3 0 0 0-3 3V18a3 3 0 0 0 3 3h15ZM1.5 10.146V6a3 3 0 0 1 3-3h5.379a2.25 2.25 0 0 1 1.59.659l2.122 2.121c.14.141.331.22.53.22H19.5a3 3 0 0 1 3 3v1.146A4.483 4.483 0 0 0 19.5 9h-15a4.483 4.483 0 0 0-3 1.146Z"/></svg>`;

                        const badges = iconSet.badges;
                        const rawBadge = badgeKey !== '' && badges && Object.prototype.hasOwnProperty.call(badges, badgeKey)
                            ? badges[badgeKey]
                            : '';
                        const badgePx = Math.max(8, Math.round(safeSize * 0.44));
                        let cleanBadge = rawBadge ? this._getCachedIconSetSvg(iconSet, `b:${badgeKey}`, rawBadge, badgePx) : '';
                        let pendingBadgeAttr = '';
                        if (!cleanBadge && badgeKey !== '' && BUILTIN_BADGE_KEYS.has(badgeKey)) {
                            if (Object.prototype.hasOwnProperty.call(extraFolderBadgePaths, badgeKey)) {
                                cleanBadge = `<svg width="${badgePx}" height="${badgePx}" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true">${extraFolderBadgePaths[badgeKey]}</svg>`;
                            } else {
                                this.ensureBuiltinFolderBadgesLoaded();
                                pendingBadgeAttr = ` data-pending-badge="${this.escapeAttr(badgeKey)}" data-badge-px="${badgePx}"`;
                            }
                        }
                        const badgeHtml = (cleanBadge || pendingBadgeAttr)
                            ? `<span class="liveux-fm-folder-badge ${inverted ? 'is-inverted' : ''}"${pendingBadgeAttr} style="width:${badgePx + 4}px;height:${badgePx + 4}px;">${cleanBadge}</span>`
                            : '';

                        const rendered = `<span class="liveux-fm-folder-icon-wrap liveux-fm-shrink-0"${pendingBuiltinAttr} style="width:${safeSize}px;height:${safeSize}px;color:${this.escapeAttr(effectiveColor)};">${baseMarkup}${badgeHtml}</span>`;
                        if (!pendingBadgeAttr && !pendingBuiltinAttr) {
                            if (this._folderSvgCacheIconSet !== iconSet || !this._folderSvgCache || this._folderSvgCache.size >= 256) {
                                this._folderSvgCache = new Map();
                                this._folderSvgCacheIconSet = iconSet;
                            }
                            this._folderSvgCache.set(fCacheKey, rendered);
                        }
                        return rendered;
                    }

                    renderFileTypeSvg(ext, size = 46) {
                        const safeSize = Math.max(8, Math.min(256, parseInt(size, 10) || 46));
                        const e = String(ext || 'file').toLowerCase();
                        const iconKey = Object.prototype.hasOwnProperty.call(FILE_TYPE_MAP, e) ? FILE_TYPE_MAP[e] : 'file';
                        const iconSet = (this._renderCtx || this._treeRenderCtx)?.iconSet || this.getIconSet();
                        const builtinName = iconSet.builtin || (BUILTIN_ICON_SET_NAMES.has(this.iconSetNameValue) ? this.iconSetNameValue : '');
                        const ftCacheKey = `${builtinName}|${safeSize}|${iconKey}|${e}`;
                        if (this._fileTypeSvgCacheIconSet === iconSet && this._fileTypeSvgCache?.has(ftCacheKey)) {
                            return this._fileTypeSvgCache.get(ftCacheKey);
                        }
                        const icons = iconSet.icons;
                        const resolvedKey = icons && Object.prototype.hasOwnProperty.call(icons, iconKey) ? iconKey : 'file';
                        const rawSvg = (icons && Object.prototype.hasOwnProperty.call(icons, resolvedKey) ? icons[resolvedKey] : '') || '';
                        let cleanSvg = this._getCachedIconSetSvg(iconSet, `f:${resolvedKey}`, rawSvg, safeSize);
                        let pendingFileAttr = '';
                        if (!cleanSvg && builtinName && BUILTIN_ICON_SET_NAMES.has(builtinName)) {
                            if (builtinName !== 'classic' && !extraBuiltinIconsMod) {
                                this.ensureBuiltinIconsLoaded();
                                pendingFileAttr = ` data-pending-builtin-file="${this.escapeAttr(builtinName)}" data-icon-key="${this.escapeAttr(iconKey)}" data-icon-px="${safeSize}"`;
                            }
                            cleanSvg = synthesizeBuiltinFileSvg(builtinName, iconKey, safeSize);
                        }

                        let rendered;
                        if (cleanSvg) {
                            rendered = `<span class="liveux-fm-shrink-0"${pendingFileAttr} style="display:inline-flex;align-items:center;justify-content:center;width:${safeSize}px;height:${safeSize}px;">${cleanSvg}</span>`;
                        } else {
                            let badgeExt = Array.from(e).slice(0, 5).join('');
                            const segmenter = getSharedGraphemeSegmenter();
                            if (segmenter) {
                                try {
                                    badgeExt = Array.from(segmenter.segment(e), (s) => s.segment).slice(0, 5).join('');
                                } catch (_) { }
                            }
                            rendered = `<span class="liveux-fm-badge is-neutral liveux-fm-mono" style="text-transform:uppercase;">${this.escapeHtml(badgeExt)}</span>`;
                        }
                        if (!pendingFileAttr) {
                            if (this._fileTypeSvgCacheIconSet !== iconSet || !this._fileTypeSvgCache || this._fileTypeSvgCache.size >= 128) {
                                this._fileTypeSvgCache = new Map();
                                this._fileTypeSvgCacheIconSet = iconSet;
                            }
                            this._fileTypeSvgCache.set(ftCacheKey, rendered);
                        }
                        return rendered;
                    }

                    supportsAlpha(ext) {
                        return ALPHA_EXTENSIONS.has(String(ext || '').toLowerCase());
                    }

                    isEditableRasterExtension(ext) {
                        return EDITABLE_RASTER_EXTENSIONS.has(String(ext || '').toLowerCase());
                    }

                    _appendVersionParam(url, version) {
                        const raw = String(url || '');
                        if (!raw || !version || /^(?:data|blob):/i.test(raw)) {
                            return raw;
                        }
                        if (/(?:^|[?&])(?:v|X-Amz-Signature|X-Amz-Credential|Signature)=/i.test(raw)) {
                            return raw;
                        }
                        const hashIdx = raw.indexOf('#');
                        const base = hashIdx >= 0 ? raw.slice(0, hashIdx) : raw;
                        const hash = hashIdx >= 0 ? raw.slice(hashIdx) : '';
                        return `${base}${base.includes('?') ? '&' : '?'}v=${encodeURIComponent(String(version))}${hash}`;
                    }

                    resolveInlineImageUrl(item) {
                        if (!item) {
                            return '';
                        }
                        const ver = Number(item.lastModified) > 0 ? item.lastModified : 0;
                        const isSvg = String(item.extension || '').toLowerCase() === 'svg';
                        if (isSvg) {
                            if (this.isSafeUrl(item.thumbUrl)) {
                                return this._appendVersionParam(item.thumbUrl, ver);
                            }
                            return this.isSafeUrl(item.url) ? this._appendVersionParam(item.url, ver) : '';
                        }
                        if (this.isSafeUrl(item.url)) {
                            return this._appendVersionParam(item.url, ver);
                        }
                        return this.isSafeUrl(item.thumbUrl) ? this._appendVersionParam(item.thumbUrl, ver) : '';
                    }

                    _prepItemRender(item, showParentPath) {
                        const ctx = this._renderCtx;
                        const capsFallback = ctx ? null : this.getCapabilities();
                        const allowDrag = ctx ? ctx.allowDrag : (capsFallback.allowDragMove !== false);
                        const allowCtx = ctx ? ctx.allowCtx : (capsFallback.allowContextMenu !== false);
                        const isSelected = Boolean(this.selectedMap?.has?.(item.path));
                        const isCut = Boolean(this._renderCutSet?.has?.(item.path));
                        return {
                            ctx,
                            safePath: this.escapeAttr(item.path),
                            safeName: this.escapeHtml(item.name),
                            safeNameAttr: this.escapeAttr(item.name),
                            allowDrag,
                            allowCtx,
                            safeVol: ctx ? ctx.safeVol : this.escapeAttr(this.volumeValue),
                            parentDir: showParentPath && item.path.includes('/') ? `/${item.path.slice(0, item.path.lastIndexOf('/'))}` : '',
                            isSelected,
                            stateClasses: `${isSelected ? ' is-selected' : ''}${isCut ? ' is-cut' : ''}`,
                        };
                    }

                    _prepFileRender(item, index, ctx) {
                        const showThumb = item.isImage && this.thumbnailsEnabledValue && this.isSafeUrl(item.thumbUrl);
                        const isAboveFold = showThumb && (ctx ? ctx.thumbRenderCount < 8 : index < 8);
                        if (showThumb && ctx) {
                            ctx.thumbRenderCount += 1;
                        }
                        return {
                            safeUrl: this.escapeAttr(this.isSafeUrl(item.url) ? item.url : ''),
                            safeDlUrl: this.escapeAttr(this.isSafeUrl(item.downloadUrl) ? item.downloadUrl : ''),
                            ext: String(item.extension || (ctx ? ctx.fileFallbackLabel : this.t('ui.file_label'))).toUpperCase(),
                            showThumb,
                            loadingAttr: (isAboveFold || this.lazyLoadValue === false) ? 'eager' : 'lazy',
                            priorityAttr: isAboveFold ? 'high' : 'low',
                            sizeLabel: typeof item.size === 'number' ? this.formatBytes(item.size) : (item.sizeFormatted || ''),
                        };
                    }

                    _folderAttrs(allowDrag, safePath, safeNameAttr, safeColor, item, safeVol) {
                        return `draggable="${allowDrag ? 'true' : 'false'}" data-ctx-kind="folder" data-fm-folder-card="1" data-folder-path="${safePath}" data-path="${safePath}" data-name="${safeNameAttr}" data-color="${this.escapeAttr(safeColor)}" data-icon="${this.escapeAttr(item.icon || '')}" data-pinned="${item.pinned ? '1' : '0'}" data-volume="${safeVol}"`;
                    }

                    _fileAttrs(allowDrag, safePath, safeNameAttr, safeUrl, safeDlUrl, item, safeVol) {
                        return `draggable="${allowDrag ? 'true' : 'false'}" data-ctx-kind="file" data-fm-file-card="1" data-path="${safePath}" data-name="${safeNameAttr}" data-url="${safeUrl}" data-download-url="${safeDlUrl}" data-extension="${this.escapeAttr(item.extension || '')}" data-is-image="${item.isImage ? '1' : '0'}" data-volume="${safeVol}"`;
                    }

                    _fileCheckHtml(cls, isSelected, safeNameAttr, safePath, safeUrl) {
                        const uid = this._domUid || (this._domUid = `lfm-${Math.random().toString(36).slice(2, 8)}`);
                        const chkId = `${uid}-c${(this._checkSeq = (this._checkSeq || 0) + 1)}`;
                        return `<input type="checkbox" id="${chkId}" class="liveux-fm-checkbox ${cls}"${isSelected ? ' checked' : ''} aria-label="${safeNameAttr}" data-fm-card-check="1" data-path="${safePath}" data-name="${safeNameAttr}" data-url="${safeUrl}">`;
                    }

                    renderGridItem(item, showParentPath = false, index = 99) {
                        const { ctx, safePath, safeName, safeNameAttr, allowDrag, allowCtx, safeVol, parentDir, isSelected, stateClasses } = this._prepItemRender(item, showParentPath);
                        const moreBtn = ctx
                            ? ctx.moreBtn
                            : (allowCtx
                                ? `<button type="button" class="liveux-fm-card-more" title="${this.escapeAttr(this.t('actions.more'))}" aria-label="${this.escapeAttr(this.t('actions.more'))}" data-fm-action="more">${MORE_ICON_SVG}</button>`
                                : '');
                        const parentBadge = parentDir
                            ? `<div class="liveux-fm-recursive-badge liveux-fm-truncate" dir="ltr" title="${this.escapeAttr(parentDir)}">${this.escapeHtml(parentDir)}</div>`
                            : '';

                        if (item.kind === 'folder') {
                            const safeColor = this.sanitizeHexColor(item.color);
                            const accentStripe = safeColor ? `border-inline-start: 3px solid ${safeColor};` : '';
                            const pinStar = item.pinned
                                ? '<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="color:var(--liveux-fm-warning);flex-shrink:0;"><path d="M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z"/></svg>'
                                : '';
                            const folderAttrs = this._folderAttrs(allowDrag, safePath, safeNameAttr, safeColor, item, safeVol);
                            if (this.activeFolderStyle === 'card') {
                                const folderLabelHtml = ctx ? ctx.folderLabelHtml : this.escapeHtml(this.t('empty.folder_label'));
                                return `<div class="liveux-fm-card liveux-fm-folder-card${stateClasses}" ${folderAttrs}>
                ${moreBtn}
                <div class="liveux-fm-stage">
                    <div class="liveux-fm-folder-card-stage-inner">
                        ${this.renderFolderSvg(56, safeColor, false, item.icon || null)}
                    </div>
                </div>
                <div class="liveux-fm-name" title="${safeNameAttr}">${pinStar ? `${pinStar} ` : ''}${safeName}</div>
                ${parentBadge}
                <div class="liveux-fm-meta-row"><span>${this.renderFolderCountHtml(item.itemCount, 'list')}</span><span>${folderLabelHtml}</span></div>
            </div>`;
                            }
                            return `<div class="liveux-fm-folder-tile${stateClasses}" style="${accentStripe}" ${folderAttrs}>
                ${this.renderFolderSvg(22, safeColor, false, item.icon || null)}
                <div class="liveux-fm-folder-tile-body">
                    <div class="liveux-fm-row-sm liveux-fm-minw-0">
                        <span class="liveux-fm-folder-tile-name" title="${safeNameAttr}">${safeName}</span>
                        ${pinStar}
                    </div>
                    ${parentBadge}
                </div>
                ${this.renderFolderCountHtml(item.itemCount, 'tile')}
                ${moreBtn}
            </div>`;
                        }

                        const { safeUrl, safeDlUrl, ext, showThumb, loadingAttr, priorityAttr, sizeLabel } = this._prepFileRender(item, index, ctx);
                        const stageContent = showThumb
                            ? `<img src="${this.escapeAttr(item.thumbUrl)}" alt="${safeNameAttr}" loading="${loadingAttr}" fetchpriority="${priorityAttr}" decoding="async" draggable="false">`
                            : this.renderFileTypeSvg(item.extension);
                        const useChecker = showThumb && this.supportsAlpha(item.extension);
                        const safeThumbFit = ctx ? ctx.safeThumbFit : this.escapeAttr(this.thumbFitValue);

                        return `<div class="liveux-fm-card${stateClasses}" ${this._fileAttrs(allowDrag, safePath, safeNameAttr, safeUrl, safeDlUrl, item, safeVol)}>
            ${this._fileCheckHtml('liveux-fm-card-check', isSelected, safeNameAttr, safePath, safeUrl)}
            ${moreBtn}
            <div class="liveux-fm-stage ${useChecker ? 'is-checker' : ''}" data-fit="${safeThumbFit}">${stageContent}</div>
            <div class="liveux-fm-name" title="${safeNameAttr}">${safeName}</div>
            ${parentBadge}
            <div class="liveux-fm-meta-row"><span>${this.escapeHtml(sizeLabel)}</span><span class="liveux-fm-mono" style="text-transform:uppercase;">${this.escapeHtml(ext)}</span></div>
        </div>`;
                    }

                    renderListItem(item, showParentPath = false, index = 99) {
                        const { ctx, safePath, safeName, safeNameAttr, allowDrag, allowCtx, safeVol, parentDir, isSelected, stateClasses } = this._prepItemRender(item, showParentPath);
                        const moreRowBtn = ctx
                            ? ctx.moreRowBtn
                            : (allowCtx
                                ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-ghost" title="${this.escapeAttr(this.t('actions.more'))}" aria-label="${this.escapeAttr(this.t('actions.more'))}" data-fm-action="more">⋯</button>`
                                : '');
                        const parentPill = parentDir
                            ? `<span class="liveux-fm-recursive-badge liveux-fm-shrink-0" dir="ltr" title="${this.escapeAttr(parentDir)}">${this.escapeHtml(parentDir)}</span>`
                            : '';
                        const dateLabel = item.lastModified ? this.formatDate(item.lastModified) : '—';

                        if (item.kind === 'folder') {
                            const folderLabelHtml = ctx ? ctx.folderLabelHtml : this.escapeHtml(this.t('empty.folder_label'));
                            return `<div class="liveux-fm-list-row is-clickable${stateClasses}" ${this._folderAttrs(allowDrag, safePath, safeNameAttr, this.sanitizeHexColor(item.color), item, safeVol)}>
                <span class="liveux-fm-list-col-check"></span>
                <span class="liveux-fm-list-thumb-icon">${this.renderFolderSvg(22, item.color, false, item.icon || null)}</span>
                <span class="liveux-fm-strong liveux-fm-truncate liveux-fm-list-col-name">${item.pinned ? '⭐ ' : ''}${safeName}/ ${parentPill}</span>
                <span class="liveux-fm-muted liveux-fm-list-col-type" style="font-size:0.7rem;">${folderLabelHtml}</span>
                <span class="liveux-fm-muted liveux-fm-mono liveux-fm-list-col-size" dir="ltr" style="font-size:0.72rem;">${this.renderFolderCountHtml(item.itemCount, 'text') || '—'}</span>
                <span class="liveux-fm-muted liveux-fm-mono liveux-fm-list-col-date" style="font-size:0.7rem;">${this.escapeHtml(dateLabel)}</span>
                <span class="liveux-fm-list-col-act">${moreRowBtn}</span>
            </div>`;
                        }

                        const { safeUrl, safeDlUrl, ext, showThumb, loadingAttr, priorityAttr, sizeLabel } = this._prepFileRender(item, index, ctx);
                        const thumb = showThumb
                            ? `<img src="${this.escapeAttr(item.thumbUrl)}" alt="${safeNameAttr}" loading="${loadingAttr}" fetchpriority="${priorityAttr}" decoding="async" draggable="false" class="liveux-fm-list-thumb">`
                            : `<span class="liveux-fm-list-thumb-icon">${this.renderFileTypeSvg(item.extension, 22)}</span>`;

                        return `<div class="liveux-fm-list-row is-clickable${stateClasses}" ${this._fileAttrs(allowDrag, safePath, safeNameAttr, safeUrl, safeDlUrl, item, safeVol)}>
            ${this._fileCheckHtml('liveux-fm-list-col-check', isSelected, safeNameAttr, safePath, safeUrl)}
            ${thumb}
            <span class="liveux-fm-truncate liveux-fm-list-col-name">${safeName} ${parentPill}</span>
            <span class="liveux-fm-muted liveux-fm-mono liveux-fm-list-col-type" style="font-size:0.68rem;">${this.escapeHtml(ext)}</span>
            <span class="liveux-fm-muted liveux-fm-mono liveux-fm-list-col-size" style="font-size:0.72rem;">${this.escapeHtml(sizeLabel)}</span>
            <span class="liveux-fm-muted liveux-fm-mono liveux-fm-list-col-date" style="font-size:0.7rem;">${this.escapeHtml(dateLabel)}</span>
            <span class="liveux-fm-list-col-act">${moreRowBtn}</span>
        </div>`;
                    }

                    buildBreadcrumbs(path) {
                        if (!path) {
                            return [];
                        }
                        const crumbs = [];
                        let acc = '';
                        path.split('/').filter(Boolean).forEach((seg) => {
                            acc = acc ? `${acc}/${seg}` : seg;
                            crumbs.push({ label: seg, path: acc });
                        });
                        return crumbs;
                    }

                    renderBreadcrumbs(crumbs) {
                        if (!this.hasBreadcrumbsTarget) {
                            return;
                        }
                        const rootLabel = this.escapeHtml(this.volumeLabelValue || this.volumeValue);
                        const safeVol = this.escapeAttr(this.volumeValue || '');
                        const fullPathTitle = this.escapeAttr(crumbs.map((c) => c.label).join(' / '));
                        const parts = [
                            `<a href="#" class="liveux-fm-crumb-link" title="${rootLabel}"${crumbs.length === 0 ? ' aria-current="location"' : ''} data-path="" data-folder-path="" data-volume="${safeVol}">${rootLabel}</a>`,
                        ];

                        // Smart middle-ellipsis when deep (> 2 levels): Local Uploads › … › parent › current
                        let visibleCrumbs = crumbs;
                        if (crumbs.length > 2) {
                            const collapsedParent = crumbs[crumbs.length - 3];
                            const safeCollapsed = this.escapeAttr(collapsedParent.path);
                            parts.push('<span class="liveux-fm-crumb-sep" aria-hidden="true">›</span>');
                            parts.push(`<a href="#" class="liveux-fm-crumb-link" title="${fullPathTitle}" aria-label="${fullPathTitle}" data-path="${safeCollapsed}" data-folder-path="${safeCollapsed}" data-volume="${safeVol}">…</a>`);
                            visibleCrumbs = crumbs.slice(-2);
                        }

                        visibleCrumbs.forEach((crumb, idx) => {
                            const isLast = idx === visibleCrumbs.length - 1;
                            const safeLabel = this.escapeHtml(crumb.label);
                            const safeAttr = this.escapeAttr(crumb.label);
                            const safePath = this.escapeAttr(crumb.path);
                            parts.push('<span class="liveux-fm-crumb-sep" aria-hidden="true">›</span>');
                            if (isLast) {
                                parts.push(`<span class="liveux-fm-crumb-current" aria-current="location" title="${fullPathTitle || safeAttr}">${safeLabel}</span>`);
                            } else {
                                parts.push(`<a href="#" class="liveux-fm-crumb-link" title="${safeAttr}" data-path="${safePath}" data-folder-path="${safePath}" data-volume="${safeVol}">${safeLabel}</a>`);
                            }
                        });

                        this.breadcrumbsTarget.innerHTML = parts.join('');
                        if (this.breadcrumbsTarget.dataset) {
                            this.breadcrumbsTarget.dataset.fmSsrPath = this.pathValue || '';
                        }
                    }

                    detachPagerListeners() {
                        this._detachEvents('_boundPagerGroupEl', '_pagerHandlers');
                    }

                    updatePagination(total, page, totalPages) {
                        const pagerCaps = this.getCapabilities();
                        const pagerSig = `${total}|${page}|${totalPages}|${this.perPageValue}|${this.localeValue || ''}|${pagerCaps.showFooter !== false ? '1' : '0'}|${pagerCaps.showPerPageSelector !== false ? '1' : '0'}`;
                        if (this._lastPagerSig === pagerSig) {
                            return;
                        }
                        this._lastPagerSig = pagerSig;

                        if (this.hasTotalCountTarget) {
                            if (total === 0) {
                                this.totalCountTarget.textContent = this.formatNumber(0);
                            } else if (totalPages <= 1) {
                                this.totalCountTarget.textContent = this.formatNumber(total);
                            } else {
                                const start = (page - 1) * this.perPageValue + 1;
                                const end = Math.min(total, page * this.perPageValue);
                                this.totalCountTarget.textContent = `${this.formatNumber(start)}–${this.formatNumber(end)} / ${this.formatNumber(total)}`;
                            }
                        }

                        const rawOpts = this.getPerPageOptions();
                        const opts = Array.isArray(rawOpts)
                            ? rawOpts.map((n) => parseInt(n, 10)).filter((n) => !Number.isNaN(n) && n > 0)
                            : [24];
                        const minOpt = opts.length > 0 ? Math.min(...opts) : 24;
                        const showPerPage = total > minOpt;

                        if (this.hasPerPageSelectTarget) {
                            this.perPageSelectTarget.classList.toggle('liveux-fm-hidden', !showPerPage);
                        }

                        if (this.hasPaginationBarTarget) {
                            const showFooter = pagerCaps.showFooter !== false;
                            const isFooterPager = Boolean(this.paginationBarTarget.classList?.contains?.('liveux-fm-footer-pager'));
                            const keepVisible = (!isFooterPager && showFooter) || totalPages > 1 || (showPerPage && pagerCaps.showPerPageSelector !== false);
                            this.paginationBarTarget.classList.toggle('liveux-fm-hidden', !keepVisible);
                        }

                        if (!this.hasPagerGroupTarget) {
                            return;
                        }

                        if (totalPages <= 1) {
                            this.pagerGroupTarget.innerHTML = '';
                            return;
                        }

                        if (this._navigationAsyncModule) {
                            this._navigationAsyncModule.renderMultiPagePager(this, page, totalPages);
                            return;
                        }
                        const pagerToken = (this._pagerRenderToken = (this._pagerRenderToken || 0) + 1);
                        this.loadNavigationAsyncModule().then((mod) => {
                            if (!this.isDisconnected && this._pagerRenderToken === pagerToken && this._lastPagerSig === pagerSig) {
                                mod.renderMultiPagePager(this, page, totalPages);
                            }
                        }).catch(() => {
                            if (this._lastPagerSig === pagerSig) {
                                this._lastPagerSig = null;
                            }
                        });
                    }

                    formatPerfBadgeText(perf) {
                        if (!perf) {
                            return '';
                        }
                        const label = this.t(perf.fromCache ? 'ui.cache_hit' : 'ui.cache_disk');

                        return `${label} • ${perf.durationMs}ms`;
                    }

                    updatePerfBadge(fromCache, durationMs) {
                        this._lastPerfBadge = { fromCache: Boolean(fromCache), durationMs };
                        const text = this.formatPerfBadgeText(this._lastPerfBadge);
                        this._lastPerfBadgeText = text;
                        if (this.hasPerfBadgeTarget) {
                            this.perfBadgeTarget.textContent = text;
                        }
                        if (this.hasSettingsCachePillTarget) {
                            this.settingsCachePillTarget.textContent = text;
                        }
                    }

                    setLoading(loading, scope = 'default') {
                        const scopes = this._loadingScopes || (this._loadingScopes = new Set());
                        if (loading) {
                            scopes.add(scope || 'default');
                        } else if (scope === 'all') {
                            scopes.clear();
                        } else {
                            scopes.delete(scope || 'default');
                        }
                        if (this.hasSpinnerTarget) {
                            this.spinnerTarget.classList.toggle('liveux-fm-hidden', scopes.size === 0);
                        }
                    }

                    showStatus(message, type = 'success') {
                        if (this.isDisconnected) {
                            return;
                        }
                        const safeType = ['success', 'danger', 'warning', 'info'].includes(type) ? type : 'info';
                        if (this.isModalOpen() && this.hasModalBodyTarget && this.modalBodyTarget && typeof document !== 'undefined' && typeof document.createElement === 'function') {
                            const existingModalAlert = this.modalBodyTarget.querySelector?.('[data-fm-modal-alert]');
                            if (safeType === 'danger' || safeType === 'warning') {
                                this.ensureOverlayCssLoaded?.();
                                const alertEl = existingModalAlert || document.createElement('div');
                                alertEl.setAttribute('data-fm-modal-alert', '');
                                alertEl.setAttribute('role', 'alert');
                                alertEl.className = `liveux-fm-banner is-${safeType}`;
                                alertEl.style.margin = '0 0 10px 0';
                                alertEl.textContent = message;
                                if (!existingModalAlert) {
                                    this.modalBodyTarget.prepend?.(alertEl);
                                }
                                return;
                            }
                            existingModalAlert?.remove?.();
                        }
                        if (!this.hasStatusBannerTarget) {
                            return;
                        }
                        const el = this.statusBannerTarget;
                        const statusToken = (this._statusBannerToken = (this._statusBannerToken || 0) + 1);
                        clearTimeout(this.statusTimer);
                        this.statusTimer = null;
                        const isDanger = safeType === 'danger';
                        el.setAttribute?.('role', isDanger ? 'alert' : 'status');
                        el.setAttribute?.('aria-live', isDanger ? 'assertive' : 'polite');
                        el.className = `liveux-fm-banner is-${safeType}`;

                        const revealAndHideLater = () => {
                            if (this.isDisconnected || this._statusBannerToken !== statusToken || !this.hasStatusBannerTarget) {
                                return;
                            }
                            el.textContent = message;
                            el.hidden = false;
                            el.classList?.remove?.('liveux-fm-hidden');
                            clearTimeout(this.statusTimer);
                            this.statusTimer = setTimeout(() => {
                                this._statusBannerToken = (this._statusBannerToken || 0) + 1;
                                if (this.hasStatusBannerTarget) {
                                    this.statusBannerTarget.hidden = true;
                                    this.statusBannerTarget.classList?.add?.('liveux-fm-hidden');
                                }
                            }, 4000);
                            this.statusTimer?.unref?.();
                        };

                        this.ensureOverlayCssLoaded();
                        const pending = typeof window !== 'undefined' ? window.__liveuxFmOverlayCssPromise : null;
                        if (!pending) {
                            revealAndHideLater();
                            return;
                        }
                        el.hidden = true;
                        el.classList?.add?.('liveux-fm-hidden');
                        pending.then(revealAndHideLater, revealAndHideLater);
                    }

                    // =========================================================================
                    // Bulletproof Delegated Context Menu (Right-Click + "..." Button)
                    // =========================================================================
                    onDelegatedContextMenu(event) {
                        if (this.getCapabilities().allowContextMenu === false) {
                            return;
                        }
                        const card = event.target.closest('[data-ctx-kind]');
                        if (card && this.element.contains(card)) {
                            event.preventDefault();
                            event.stopPropagation();
                            this.showContextMenuForElement(card, event.clientX, event.clientY);
                            return;
                        }

                        // Right-click on empty whitespace inside contentArea
                        if (this.hasContentAreaTarget && this.contentAreaTarget.contains(event.target) && !this.trashMode) {
                            event.preventDefault();
                            event.stopPropagation();
                            this.showEmptyAreaContextMenu(event.clientX, event.clientY);
                        }
                    }

                    loadContextMenuModule() {
                        return this._loadLazy('_contextMenuModulePromise', () => import('../js/context_menu_module.js'));
                    }

                    registerUiIconFallbacks(pathsMap) {
                        if (!pathsMap || typeof pathsMap !== 'object') {
                            return;
                        }
                        for (const [k, v] of Object.entries(pathsMap)) {
                            if (typeof v === 'string' && !Object.prototype.hasOwnProperty.call(extraUiFallbackPaths, k)) {
                                extraUiFallbackPaths[k] = v;
                            }
                        }
                    }

                    uiIcon(name, size = 14) {
                        const safeSize = Math.max(8, Math.min(64, parseInt(size, 10) || 14));
                        const resolvedKey = Object.prototype.hasOwnProperty.call(UI_ICON_ALIAS_MAP, name) ? UI_ICON_ALIAS_MAP[name] : name;
                        const iconSet = this.getIconSet();
                        const uiMap = iconSet.ui;
                        const rawSvg = uiMap && Object.prototype.hasOwnProperty.call(uiMap, resolvedKey) ? uiMap[resolvedKey] : '';
                        if (rawSvg) {
                            const clean = this._getCachedIconSetSvg(iconSet, `u:${resolvedKey}`, rawSvg, safeSize);
                            if (clean) {
                                return clean;
                            }
                        }

                        const d = Object.prototype.hasOwnProperty.call(INLINE_UI_FALLBACK_PATHS, resolvedKey)
                            ? INLINE_UI_FALLBACK_PATHS[resolvedKey]
                            : (Object.prototype.hasOwnProperty.call(extraUiFallbackPaths, resolvedKey) ? extraUiFallbackPaths[resolvedKey] : '');
                        return `<svg width="${safeSize}" height="${safeSize}" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true">${d}</svg>`;
                    }

                    ctxIcon(name, size = 14) {
                        return `<span class="liveux-fm-ctx-icon">${this.uiIcon(name, size)}</span>`;
                    }

                    async showEmptyAreaContextMenu(clientX, clientY) {
                        if (!this.hasContextMenuTarget || this.trashMode) {
                            return;
                        }
                        const token = (this._ctxMenuToken = (this._ctxMenuToken || 0) + 1);
                        const mod = await this._tryLoad('loadContextMenuModule');
                        if (!mod || this.isDisconnected || this.trashMode || token !== this._ctxMenuToken) {
                            return;
                        }
                        return mod.showEmptyAreaContextMenu(this, clientX, clientY);
                    }

                    openContextFromButton(event) {
                        event.preventDefault();
                        event.stopPropagation();
                        if (this.getCapabilities().allowContextMenu === false) {
                            return;
                        }
                        const card = event.currentTarget.closest('[data-ctx-kind]');
                        if (!card) {
                            return;
                        }
                        const rect = event.currentTarget.getBoundingClientRect();
                        this.showContextMenuForElement(card, rect.left, rect.bottom + 4);
                    }

                    async showContextMenuForElement(el, clientX, clientY) {
                        if (!this.hasContextMenuTarget || this.trashMode || !el) {
                            return;
                        }
                        const token = (this._ctxMenuToken = (this._ctxMenuToken || 0) + 1);
                        const mod = await this._tryLoad('loadContextMenuModule');
                        if (!mod || this.isDisconnected || this.trashMode || token !== this._ctxMenuToken || el.isConnected === false) {
                            return;
                        }
                        return mod.showContextMenuForElement(this, el, clientX, clientY);
                    }

                    hideContextMenu(restoreFocus = false) {
                        this._ctxMenuToken = (this._ctxMenuToken || 0) + 1;
                        const wasOpen = this.isContextMenuOpen();
                        if (this.hasContextMenuTarget) {
                            this.contextMenuTarget.classList.remove('is-open');
                            this.contextMenuTarget.hidden = true;
                        }
                        if (restoreFocus && wasOpen) {
                            if (this._isFocusTargetVisible?.(this._lastFocusedBeforeCtxMenu) ?? Boolean(this._lastFocusedBeforeCtxMenu?.isConnected)) {
                                this._lastFocusedBeforeCtxMenu.focus?.({ preventScroll: true });
                            } else {
                                this.restoreRootFocus?.();
                            }
                        } else if (wasOpen && this._lastFocusedBeforeCtxMenu) {
                            // Remember the original trigger so a modal opened from a (now hidden) menu item restores focus to it.
                            this._ctxMenuReturnFocus = { el: this._lastFocusedBeforeCtxMenu, at: Date.now() };
                        }
                        this._lastFocusedBeforeCtxMenu = null;
                    }

                    // =========================================================================
                    // Sleek Inline Modals (No Ugly window.prompt!)
                    // =========================================================================
                    _isFocusTargetVisible(el) {
                        return Boolean(el && el.isConnected !== false && !el.hidden && !el.closest?.('[hidden],.liveux-fm-hidden'));
                    }

                    captureModalOpener() {
                        if (typeof document === 'undefined') {
                            return;
                        }
                        const active = document.activeElement;
                        const fresh = (s) => (s && (Date.now() - s.at) < 10000 && this._isFocusTargetVisible(s.el) ? s.el : null);
                        const ctxRet = fresh(this._ctxMenuReturnFocus);
                        const setRet = fresh(this._settingsReturnFocus);
                        this._ctxMenuReturnFocus = this._settingsReturnFocus = null;
                        const inCtx = Boolean(active && this.hasContextMenuTarget && this.contextMenuTarget.contains?.(active));
                        const inSet = Boolean(active && this.hasSettingsPopoverTarget && this.settingsPopoverTarget.contains?.(active));
                        if (inCtx || inSet || !active || active === document.body) {
                            const res = inCtx ? ctxRet : (inSet ? (setRet || this.element?.querySelector?.('[data-action*="#toggleSettings"]') || null) : (ctxRet || setRet));
                            if (res || inCtx || inSet) {
                                this._lastFocusedBeforeModal = res;
                            }
                            return;
                        }
                        this._lastFocusedBeforeModal = this._isFocusTargetVisible(active) ? active : null;
                    }

                    _registerModalCloseCleanup(key, fn) {
                        (this._modalCloseCleanups || (this._modalCloseCleanups = new Map())).set(key, fn);
                    }

                    _runModalCloseCleanups() {
                        if (!this._modalCloseCleanups?.size) {
                            return;
                        }
                        for (const fn of this._modalCloseCleanups.values()) {
                            try { fn(); } catch (_) { }
                        }
                        this._modalCloseCleanups.clear();
                    }

                    _resetModalState() {
                        this.uploadTargetDir = null;
                        this.uploadTargetVolume = null;
                        if (this._modalActionAbortController) {
                            try { this._modalActionAbortController.abort(); } catch (_) { }
                            this._modalActionAbortController = null;
                        }
                        this._runModalCloseCleanups();
                        if (typeof this._editorCleanup === 'function') {
                            try { this._editorCleanup(); } catch (_) { }
                            this._editorCleanup = null;
                        }
                        this.cancelScheduledRender?.('_editorRenderRaf');
                        this.cancelScheduledRender?.('_colorPreviewRaf');
                        if (this._editorImage) {
                            this._editorImage.onload = this._editorImage.onerror = null;
                            this._editorImage = null;
                        }
                        if (this._disconnectCleanups?.has?.('uploadQueue:modal')) {
                            try { this._disconnectCleanups.get('uploadQueue:modal')(); } catch (_) { }
                            this._disconnectCleanups.delete('uploadQueue:modal');
                        }
                    }

                    _showModal(title, content, isNode = false) {
                        if (!this.hasModalBackdropTarget || this.hasModalTitleTarget === false || this.hasModalBodyTarget === false || !this.modalTitleTarget || !this.modalBodyTarget || (isNode && !content)) {
                            return;
                        }
                        this.ensureOverlayCssLoaded();
                        if (this.isModalOpen()) {
                            this._resetModalState();
                        } else {
                            this.captureModalOpener();
                        }
                        this.modalTitleTarget.textContent = title;
                        if (isNode) {
                            this.modalBodyTarget.replaceChildren(content);
                        } else {
                            this.modalBodyTarget.innerHTML = content;
                        }
                        this.modalBackdropTarget.hidden = false;
                        this.modalBackdropTarget.classList.add('is-open');
                        const firstVisible = (sel) => Array.from(this.modalBodyTarget.querySelectorAll?.(sel) || []).find((el) => this._isFocusTargetVisible(el)) || null;
                        const textInput = !isNode ? firstVisible('input[type="text"]:not([disabled])') : null;
                        if (textInput) {
                            textInput.focus?.();
                            textInput.select?.();
                        } else {
                            firstVisible('input:not([type="hidden"]):not([disabled]),select:not([disabled]),textarea:not([disabled]),button:not([disabled]),[tabindex="0"]')?.focus?.();
                        }
                    }

                    openModal(title, bodyHtml) { this._showModal(title, bodyHtml, false); }

                    createModalActionSignal() {
                        if (this._modalActionAbortController) {
                            try { this._modalActionAbortController.abort(); } catch (_) { }
                            this._modalActionAbortController = null;
                        }
                        if (typeof AbortController !== 'function') {
                            return undefined;
                        }
                        this._modalActionAbortController = new AbortController();
                        return this._modalActionAbortController.signal;
                    }

                    _restoreOverlayFocus(prop, allowRestore = true) {
                        const prev = this[prop];
                        this[prop] = null;
                        if (allowRestore && prev && this._isFocusTargetVisible(prev) && typeof prev.focus === 'function') {
                            try { prev.focus({ preventScroll: true }); return; } catch (_) { }
                        }
                        this.restoreRootFocus();
                    }

                    closeModal() {
                        this._modalOpenToken = (this._modalOpenToken || 0) + 1;
                        const wasOpen = this.isModalOpen();
                        this._resetModalState();
                        if (this.hasModalBackdropTarget) {
                            this.modalBackdropTarget.classList.remove('is-open');
                            this.modalBackdropTarget.hidden = true;
                        }
                        if (this.hasModalBodyTarget) {
                            this.modalBodyTarget.innerHTML = '';
                        }
                        if (wasOpen) {
                            this._restoreOverlayFocus('_lastFocusedBeforeModal');
                        }
                    }

                    loadUploadModalModule() {
                        return this._loadLazy('_uploadModalModulePromise', () => import('../js/upload_modal_module.js'), '_uploadModalModule');
                    }

                    async _callLazyModal(loaderName, fnName, ...args) {
                        const token = (this._modalOpenToken = (this._modalOpenToken || 0) + 1);
                        const startNav = this.navToken || 0;
                        try {
                            const mod = await this[loaderName]();
                            if (this.isDisconnected || token !== this._modalOpenToken || (this.navToken || 0) !== startNav) {
                                return undefined;
                            }
                            return await mod[fnName](this, ...args);
                        } catch (_) {
                            if (!this.isDisconnected) {
                                this.showStatus?.(this.t('errors.action_failed'), 'danger');
                            }
                            return undefined;
                        }
                    }

                    openUploadModal(targetOverride = null, targetVolume = null) {
                        void this.loadUploadEngine().catch(() => {});
                        return this._callLazyModal('loadUploadModalModule', 'openUploadModal', targetOverride, targetVolume);
                    }

                    loadImageEditorModule() {
                        return this._loadLazy('_imageEditorModulePromise', () => import('../js/image_editor_module.js'));
                    }

                    openImageEditorModal(path, name, url, downloadUrl = null, volume = null) {
                        const targetVol = typeof volume === 'string' && volume !== '' ? volume : this.volumeValue;
                        const cachedByPath = this._activeItemsByPath?.get?.(path) || null;
                        const matchesTargetVol = (it) => Boolean(it) && ((typeof it.volume === 'string' && it.volume !== '' ? it.volume : this.volumeValue) === targetVol);
                        const foundItem = (matchesTargetVol(cachedByPath) ? cachedByPath : null)
                            || ((this.dirCache && typeof this.getActiveItemList === 'function')
                                ? this.getActiveItemList().find((i) => i.path === path && matchesTargetVol(i)) || null
                                : null);
                        const ext = String(foundItem?.extension || (name || path || '').split('.').pop() || '').toLowerCase();
                        if (!this.isEditableRasterExtension(ext)) {
                            return;
                        }
                        return this._callLazyModal('loadImageEditorModule', 'openImageEditorModal', path, name, url, downloadUrl, targetVol);
                    }

                    loadCrudModalsModule() {
                        return this._loadLazy('_crudModalsModulePromise', () => import('../js/crud_modals_module.js'), '_crudModalsModule');
                    }

                    openNewFolderModal(parentOverride = null, targetVolume = null) {
                        return this._callLazyModal('loadCrudModalsModule', 'openNewFolderModal', parentOverride, targetVolume);
                    }

                    loadMoveModal() {
                        return this._loadLazy('_moveModalPromise', () => import('../js/move_modal_module.js'));
                    }

                    openMoveModal(sourcePathsInput, name, isFolder, targetVolume = null) {
                        return this._callLazyModal('loadMoveModal', 'openMoveModal', sourcePathsInput, name, isFolder, targetVolume);
                    }

                    openRenameModal(path, currentName, targetVolume = null) {
                        return this._callLazyModal('loadCrudModalsModule', 'openRenameModal', path, currentName, targetVolume);
                    }

                    openCloneModal(path, currentName, targetVolume = null) {
                        return this._callLazyModal('loadCrudModalsModule', 'openCloneModal', path, currentName, targetVolume);
                    }

                    async openFolderColorModal(path, name, currentColor, currentIcon = '', targetVolume = null) {
                        void this.ensureBuiltinFolderBadgesLoaded();
                        return this._callLazyModal('loadSecondaryModals', 'openFolderColorModal', path, name, currentColor, currentIcon, targetVolume);
                    }

                    openFileMetadataModal(item) {
                        return this._callLazyModal('loadSecondaryModals', 'openFileMetadataModal', item);
                    }

                    extractZipArchive(path, scope = null) {
                        const sourceVolume = typeof scope?.sourceVolume === 'string' ? scope.sourceVolume : (this.volumeValue || '');
                        const sourceProfile = typeof scope?.sourceProfile === 'string' ? scope.sourceProfile : (this.profileValue || '');
                        return this._callLazy('loadClipboardBulkModule', 'extractZipArchive', path, { sourceVolume, sourceProfile });
                    }

                    openShareLinkModal(item) {
                        return this._callLazyModal('loadSecondaryModals', 'openShareLinkModal', item);
                    }

                    openDeleteModal(paths, label, targetVolume = null) {
                        return this._callLazyModal('loadCrudModalsModule', 'openDeleteModal', paths, label, targetVolume);
                    }

                    openShortcutsModal() {
                        return this._callLazyModal('loadCrudModalsModule', 'openShortcutsModal');
                    }

                    openAbout() {
                        return this._callLazyModal('loadCrudModalsModule', 'openAbout');
                    }

                    openModalFromFragment(title, fragment) {
                        if (fragment) {
                            this._showModal(title, fragment.cloneNode(true), true);
                        }
                    }

                    _cancelSessionTreePersistTimer(volume = null) {
                        if (!this._sessionTreePersistTimers) {
                            return;
                        }
                        const cancelHandle = (handle) => {
                            if (handle?.type === 'idle' && typeof cancelIdleCallback === 'function') {
                                cancelIdleCallback(handle.id);
                            } else if (handle?.id !== undefined) {
                                clearTimeout(handle.id);
                            }
                        };
                        if (volume !== null) {
                            const handle = this._sessionTreePersistTimers.get(volume);
                            if (handle) {
                                cancelHandle(handle);
                                this._sessionTreePersistTimers.delete(volume);
                            }
                            return;
                        }
                        this._sessionTreePersistTimers.forEach(cancelHandle);
                        this._sessionTreePersistTimers.clear();
                    }

                    _getSessionStorage() {
                        try {
                            return typeof sessionStorage !== 'undefined' ? sessionStorage : null;
                        } catch (_) {
                            return null;
                        }
                    }

                    _flushPendingSessionTrees() {
                        const pending = this._pendingSessionTrees;
                        const storage = this._getSessionStorage();
                        if (!pending || pending.size === 0 || !this.profileValue || !storage) {
                            return;
                        }
                        const now = Date.now();
                        const profileKey = this.profileValue;
                        pending.forEach((entry, vol) => {
                            if (!entry || !Array.isArray(entry.folders) || entry.folders.length > 2000 || (now - Number(entry.ts || 0)) > 60000) {
                                return;
                            }
                            try {
                                const compact = entry.folders.map((f) => {
                                    const p = typeof f === 'string' ? f : String(f?.path ?? '');
                                    if (typeof f === 'string' || (!f?.color && !f?.icon && !f?.pinned && typeof f?.itemCount !== 'number')) {
                                        return p;
                                    }
                                    const row = { path: p };
                                    if (f.color) { row.color = f.color; }
                                    if (f.icon) { row.icon = f.icon; }
                                    if (f.pinned) { row.pinned = true; }
                                    if (typeof f.itemCount === 'number') { row.itemCount = f.itemCount; }
                                    return row;
                                });
                                const payload = JSON.stringify({ ts: entry.ts || now, etag: entry.etag || '', folders: compact });
                                if (payload.length <= 150000) {
                                    sessionStorage.setItem(`liveux_fm_swr_tree:${profileKey}:${vol}`, payload);
                                }
                            } catch (_) {}
                        });
                    }

                    persistSessionTree(volume, folders, etag = '') {
                        if (!this.profileValue || !volume || !Array.isArray(folders) || !this._getSessionStorage()) {
                            return;
                        }
                        if (typeof this.getAvailableVolumeNames === 'function' && this.getAvailableVolumeNames().size <= 1) {
                            return;
                        }
                        if (this._sidebarAsyncModule) {
                            this._sidebarAsyncModule.persistSessionTree(this, volume, folders, etag);
                            return;
                        }
                        (this._pendingSessionTrees || (this._pendingSessionTrees = new Map())).set(volume, {
                            folders,
                            etag: etag || '',
                            ts: Date.now(),
                        });
                    }

                    readSessionTree(volume) {
                        if (!this.profileValue || !volume) {
                            return null;
                        }
                        const pending = this._pendingSessionTrees?.get?.(volume);
                        if (pending && Array.isArray(pending.folders)) {
                            if ((Date.now() - Number(pending.ts || 0)) > 60000) {
                                this._pendingSessionTrees.delete(volume);
                            } else {
                                return { folders: pending.folders, etag: pending.etag || '' };
                            }
                        }
                        if (!this._getSessionStorage()) {
                            return null;
                        }
                        try {
                            const raw = sessionStorage.getItem(`liveux_fm_swr_tree:${this.profileValue}:${volume}`);
                            if (!raw) {
                                return null;
                            }
                            const parsed = JSON.parse(raw);
                            if (!parsed || !Array.isArray(parsed.folders) || (Date.now() - Number(parsed.ts || 0)) > 60000) {
                                sessionStorage.removeItem(`liveux_fm_swr_tree:${this.profileValue}:${volume}`);
                                return null;
                            }
                            return parsed;
                        } catch (_) {
                            return null;
                        }
                    }

                    clearSessionTrees() {
                        this._pendingSessionTrees?.clear?.();
                        this._cancelSessionTreePersistTimer();
                        if (!this.profileValue) {
                            return;
                        }
                        try {
                            if (typeof sessionStorage === 'undefined' || sessionStorage.length === 0) {
                                return;
                            }
                            const prefix = `liveux_fm_swr_tree:${this.profileValue}:`;
                            for (let i = sessionStorage.length - 1; i >= 0; i -= 1) {
                                const k = sessionStorage.key(i);
                                if (k && k.startsWith(prefix)) {
                                    sessionStorage.removeItem(k);
                                }
                            }
                        } catch (_) { }
                    }

                    _invalidateHydratedSnapshot(volume = null, dirs = null, tree = false) {
                        if (!this.element || !HYDRATED_INITIAL_STATE) {
                            return;
                        }
                        if (volume === null) {
                            HYDRATED_INITIAL_STATE.delete(this.element);
                            return;
                        }
                        const snap = HYDRATED_INITIAL_STATE.get(this.element);
                        if (snap && volume === snap.volume && (tree || (Array.isArray(dirs) && dirs.some((d) => (d || '') === snap.path)))) {
                            HYDRATED_INITIAL_STATE.delete(this.element);
                        }
                    }

                    invalidateScope(volume, dirs = [], { tree = false, keepDirCache = false, keepTreeCache = false } = {}) {
                        const targetVol = typeof volume === 'string' ? volume : (this.volumeValue || '');
                        for (const dir of dirs) {
                            const key = this.cacheKey(targetVol, dir || '');
                            if (!keepDirCache) {
                                this.dirCache?.delete?.(key);
                                this.dirMeta?.delete?.(key);
                            }
                            this.dirEtags?.delete?.(key);
                            this._prefetchInFlight?.delete?.(key);
                            this._prefetchMeta?.delete?.(key);
                            const activePrefetchCtrl = this._prefetchControllers?.get?.(key);
                            if (activePrefetchCtrl) {
                                try { activePrefetchCtrl.abort(); } catch (_) { }
                                this._prefetchControllers.delete(key);
                            }
                        }
                        if (tree) {
                            if (targetVol === this.volumeValue || targetVol === this._activeTreeVol) {
                                this._treeLoadToken = (this._treeLoadToken || 0) + 1;
                                this._activeTreeVol = null;
                                if (this.treeAbortController) {
                                    try { this.treeAbortController.abort(); } catch (_) { }
                                    this.treeAbortController = null;
                                }
                            }
                            if (this._bgTreeLoadTokens instanceof Map) {
                                this._bgTreeLoadTokens.set(targetVol, (this._bgTreeLoadTokens.get(targetVol) || 0) + 1);
                            }
                            const bgCtrl = this._bgTreeAbortControllers?.get?.(targetVol);
                            if (bgCtrl) {
                                try { bgCtrl.abort(); } catch (_) { }
                                this._bgTreeAbortControllers.delete(targetVol);
                            }
                            if (!keepTreeCache) {
                                this.treeCache?.delete?.(targetVol);
                                this.treeByParentCache?.clear?.();
                            }
                            this.treeEtags?.delete?.(targetVol);
                            this._pendingSessionTrees?.delete?.(targetVol);
                            this._cancelSessionTreePersistTimer(targetVol);
                            if (this.profileValue && targetVol) {
                                try {
                                    if (typeof sessionStorage !== 'undefined') {
                                        sessionStorage.removeItem(`liveux_fm_swr_tree:${this.profileValue}:${targetVol}`);
                                    }
                                } catch (_) { }
                            }
                        } else if (keepTreeCache) {
                            this.treeEtags?.delete?.(targetVol);
                        }
                        this._viewFilterCache = null;
                        this._serverPageCache?.clear?.();
                        this._serverPageEtags?.clear?.();
                        this._recursiveSearchCache?.clear?.();
                        if (!keepDirCache) {
                            this.recursiveItems = null;
                        }
                        this._invalidateHydratedSnapshot(targetVol, dirs, tree);
                    }

                    invalidateClientCaches() {
                        this._abortTreeFetches();
                        clearTimeout(this._hoverPrefetchTimer);
                        this._hoverPrefetchTimer = null;
                        this._prefetchControllers?.forEach?.((c) => {
                            try { c.abort(); } catch (_) {}
                        });
                        this._prefetchControllers?.clear?.();
                        this._prefetchInFlight?.clear?.();
                        this._prefetchMeta?.clear?.();
                        this.dirCache?.clear?.();
                        this.dirMeta?.clear?.();
                        this.treeCache?.clear?.();
                        this.treeByParentCache?.clear?.();
                        this._viewFilterCache = null;
                        this._activeItemsSourceRef = null;
                        this._activeItemsByPath?.clear?.();
                        this.dirEtags?.clear?.();
                        this.treeEtags?.clear?.();
                        this._serverPageCache?.clear?.();
                        this._serverPageEtags?.clear?.();
                        this._recursiveSearchCache?.clear?.();
                        this.clearSessionTrees();
                        this.recursiveItems = null;
                        this._invalidateHydratedSnapshot();
                    }

    // =========================================================================
    // Trash (Lazy Loaded on Click)
    // =========================================================================
                    loadTrashModule() {
                        return this._loadLazy('_trashModulePromise', () => import('../js/trash_module.js'), '_trashModule', { overlayCss: true });
                    }

    async toggleTrash() {
                        if (this.getCapabilities().trashEnabled === false) {
                            return;
                        }
                        this.hideContextMenu();
                        this.closeLightbox();
                        this.closeModal();
                        this.closeSettingsPopover();
                        this.dragging = null;
                        this.hideDropOverlay();
                        this.cancelSearchTimers();
                        this.cancelRecursiveSearch();
                        this._filterActionToken = (this._filterActionToken || 0) + 1;
                        if (this.isMobileSidebarOpen()) {
                            this.closeMobileSidebar();
                        }
                        if (this.trashMode) {
                            this._pendingTrashEnter = false;
                            this._trashToggleToken = (this._trashToggleToken || 0) + 1;
                            await this.exitTrashAndRestoreView();
                            return;
                        }
                        if (this._pendingTrashEnter) {
                            this._pendingTrashEnter = false;
                            this._trashToggleToken = (this._trashToggleToken || 0) + 1;
                            if (this.trashAbortController) {
                                try {
                                    this.trashAbortController.abort();
                                } catch (_) { }
                                this.trashAbortController = null;
                                if (!this.isDisconnected) {
                                    this.setLoading(false, 'trash');
                                }
                            }
                            return;
                        }
                        const token = (this._trashToggleToken = (this._trashToggleToken || 0) + 1);
                        const startNav = this.navToken || 0;
                        this._pendingTrashEnter = true;
                        let prefetched = null;
                        const trashUrl = this._getApiUrl('trashUrlValue');
                        if (!this._trashModule && trashUrl && typeof fetch === 'function') {
                            if (this.trashAbortController) {
                                this.trashAbortController.abort();
                            }
                            const ac = typeof AbortController === 'function' ? new AbortController() : null;
                            this.trashAbortController = ac;
                            const trashVolume = this.navRollbackBase ? this.navRollbackBase.volume : this.volumeValue;
                            const params = new URLSearchParams({
                                profile: this.profileValue,
                                volume: trashVolume,
                                locale: this.localeValue || '',
                            });
                            const trashSep = trashUrl.includes('?') ? '&' : '?';
                            const p = fetch(`${trashUrl}${trashSep}${params.toString()}`, {
                                signal: ac?.signal,
                                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                            });
                            p.catch(() => {});
                            prefetched = { controller: ac, promise: p, volume: trashVolume };
                        }
                        const abortPrefetch = (pf) => {
                            if (pf?.controller && this.trashAbortController === pf.controller) {
                                pf.controller.abort();
                                this.trashAbortController = null;
                            }
                        };
                        try {
                            const mod = await this.loadTrashModule();
                            if (this.isDisconnected || !this._pendingTrashEnter || token !== this._trashToggleToken || (this.navToken || 0) !== startNav) {
                                abortPrefetch(prefetched);
                                return;
                            }
                            return await mod.enterTrashMode(this, prefetched);
                        } catch (_) {
                            abortPrefetch(prefetched);
                            if (!this.isDisconnected) {
                                this.showStatus?.(this.t('errors.action_failed'), 'danger');
                            }
                        } finally {
                            if (this._trashToggleToken === token) {
                                this._pendingTrashEnter = false;
                            }
                        }
                    }

                    fetchTrash() { return this._callLazy('loadTrashModule', 'fetchTrash'); }

                    renderTrash(entries, visibleLimit) { return this._callLazy('loadTrashModule', 'renderTrash', entries, visibleLimit); }

                    syncTrashButton() {
                        const pressed = this.trashMode ? 'true' : 'false';
                        if (this.hasTrashBtnTarget) {
                            this.trashBtnTarget.classList.toggle('liveux-fm-btn-danger', this.trashMode);
                            this.trashBtnTarget.setAttribute('aria-pressed', pressed);
                        }
                        if (this.hasSidebarTrashBtnTarget) {
                            this.sidebarTrashBtnTarget.classList.toggle('is-active', this.trashMode);
                            this.sidebarTrashBtnTarget.setAttribute('aria-pressed', pressed);
                        }
                    }

                    restoreTrash(event) {
                        const btn = event?.currentTarget || null;
                        const trashId = event?.trashId || btn?.dataset?.trashId || '';
                        return this._callLazy('loadTrashModule', 'restoreTrash', { currentTarget: btn, trashId, sourceVolume: this.volumeValue || '', sourceProfile: this.profileValue || '' });
                    }

                    purgeTrash(event) {
                        const btn = event?.currentTarget || null;
                        const trashId = event?.trashId || btn?.dataset?.trashId || '';
                        return this._callLazy('loadTrashModule', 'purgeTrash', { currentTarget: btn, trashId, sourceVolume: this.volumeValue || '', sourceProfile: this.profileValue || '' });
                    }

                    emptyTrash() { return this._callLazy('loadTrashModule', 'emptyTrash', { sourceVolume: this.volumeValue || '', sourceProfile: this.profileValue || '' }); }

                    clearCache(event) {
                        const scope = typeof event === 'string'
                            ? (event || 'dir')
                            : (event?.scope || event?.currentTarget?.dataset?.scope || 'dir');
                        return this._callLazy('loadClipboardBulkModule', 'clearCache', { scope, sourceVolume: this.volumeValue || '', sourceProfile: this.profileValue || '', sourcePath: this.pathValue || '' });
                    }

                    csrfHeaders(extra = {}) {
                        const headers = { 'X-Requested-With': 'XMLHttpRequest', ...extra };
                        if (this.csrfTokenValue) {
                            headers['X-LiveUX-FM-CSRF'] = this.csrfTokenValue;
                        }
                        return headers;
                    }

    async callAction(action, extra = {}, options = {}) {
                        const data = await this.callActionJson(action, extra, options);
                        return Boolean(data && data.ok);
                    }

    async callActionJson(action, extra = {}, options = {}) {
                        const scope = { profile: this.profileValue, volume: this.volumeValue, locale: this.localeValue || '' };
                        const mod = this._actionRuntimeModule || await this.loadActionRuntime().catch(() => null);
                        if (!mod || this.isDisconnected) {
                            return null;
                        }
                        return mod.callActionJson(this, action, { ...scope, ...extra }, options);
                    }

                    // =========================================================================
                    // Universal Lightbox v2 (Image Gallery + Zoom, PDF, Video, Audio, Text/Code)
                    // =========================================================================
                    getPreviewKind(item) {
                        if (!item || item.kind === 'folder') {
                            return null;
                        }
                        if (item.isImage) {
                            return 'image';
                        }
                        const ext = String(item.extension || '').toLowerCase();
                        if (PDF_PREVIEW_EXTENSIONS.has(ext)) {
                            return this.getCapabilities().allowPdfPreview === false ? null : 'pdf';
                        }
                        if (VIDEO_PREVIEW_EXTENSIONS.has(ext)) {
                            return this.getCapabilities().allowVideoPreview === false ? null : 'video';
                        }
                        if (AUDIO_PREVIEW_EXTENSIONS.has(ext)) {
                            return 'audio';
                        }
                        if (TEXT_PREVIEW_EXTENSIONS.has(ext) && this._getApiUrl('previewTextUrlValue')) {
                            return 'text';
                        }
                        return null;
                    }

                    isLightboxOpen() {
                        return this.hasLightboxTarget && !this.lightboxTarget.classList.contains('liveux-fm-hidden');
                    }

                    loadPreviewLightbox() {
                        return this._loadLazy('_previewLightboxPromise', () => import('../js/preview_lightbox_module.js'), '_previewLightboxModule');
                    }

                    async _callLazyLightbox(fnName, ...args) {
                        const token = (this._lightboxOpenToken = (this._lightboxOpenToken || 0) + 1);
                        const startNav = this.navToken || 0;
                        const startTrash = Boolean(this.trashMode);
                        try {
                            const mod = await this.loadPreviewLightbox();
                            if (
                                this.isDisconnected
                                || token !== this._lightboxOpenToken
                                || (this.navToken || 0) !== startNav
                                || Boolean(this.trashMode) !== startTrash
                            ) {
                                return undefined;
                            }
                            return await mod[fnName](this, ...args);
                        } catch (_) {
                            if (!this.isDisconnected) {
                                this.showStatus?.(this.t('errors.action_failed'), 'danger');
                            }
                            return undefined;
                        }
                    }

                    openPreview(itemOrPath) { return this._callLazyLightbox('openPreview', itemOrPath); }

                    openLightbox(url, caption) { return this._callLazyLightbox('openLightbox', url, caption); }

                    cancelLightboxTextFetch() {
                        if (this.lightboxAbortController) {
                            try {
                                this.lightboxAbortController.abort();
                            } catch (_) { }
                            this.lightboxAbortController = null;
                        }
                    }

                    renderLightboxCurrent() { return this._callLazy('loadPreviewLightbox', 'renderLightboxCurrent'); }

                    syncSharedAssetCache() {
                        if (typeof window === 'undefined') {
                            return;
                        }
                        const shared = window.__liveuxFmSharedAssets || (window.__liveuxFmSharedAssets = { i18n: Object.create(null), iconSets: Object.create(null), profileDefaults: Object.create(null) });
                        const ov = this._jsonValueOverrides || (this._jsonValueOverrides = Object.create(null));
                        const localeKey = (this.localeValue || '').trim();
                        const profileKey = (this.profileValue || 'default').trim();
                        const i18nKey = localeKey ? `${profileKey}|${localeKey}` : '';
                        const curI18n = this.getI18n();
                        const curIcons = this.getIconSet();
                        const iconKey = (this.iconSetNameValue || curIcons.name || '').trim();
                        const curI18nLen = curI18n ? Object.keys(curI18n).length : 0;
                        if (i18nKey) {
                            const fullCat = shared.fullI18n?.[localeKey];
                            const prev = shared.i18n[i18nKey];
                            if (fullCat && typeof fullCat === 'object') {
                                ov.i18nValue = shared.i18n[i18nKey] = curI18nLen > 0 ? { ...fullCat, ...curI18n } : { ...fullCat };
                                this._fullI18nHydrated = true;
                            } else if (curI18nLen > 0) {
                                ov.i18nValue = shared.i18n[i18nKey] = (prev && Object.keys(prev).length > 0) ? { ...prev, ...curI18n } : curI18n;
                            } else if (prev || shared.i18n[localeKey]) {
                                ov.i18nValue = prev || shared.i18n[localeKey];
                            }
                        } else if (curI18nLen > 0) {
                            ov.i18nValue = curI18n;
                        }
                        const hasIconPayload = Boolean(curIcons && (curIcons.builtin || curIcons.defaultFolderColor || ['icons', 'ui', 'badges'].some((k) => curIcons[k] && Object.keys(curIcons[k]).length > 0)));
                        if (iconKey) {
                            if (hasIconPayload) {
                                ov.iconSetValue = shared.iconSets[iconKey] = curIcons;
                            } else if (shared.iconSets[iconKey]) {
                                ov.iconSetValue = shared.iconSets[iconKey];
                            } else if (BUILTIN_ICON_SET_NAMES.has(iconKey)) {
                                ov.iconSetValue = shared.iconSets[iconKey] = { name: iconKey, builtin: iconKey, defaultFolderColor: BUILTIN_DEFAULT_COLORS[iconKey] || '#2563eb', icons: {}, ui: {}, badges: {} };
                            }
                        } else if (hasIconPayload) {
                            ov.iconSetValue = curIcons;
                        }
                        if (this._jsonValueCache) {
                            if (ov.i18nValue) { delete this._jsonValueCache.i18nValue; }
                            if (ov.iconSetValue) { delete this._jsonValueCache.iconSetValue; }
                        }
                        if (this.element?.removeAttribute) {
                            if (i18nKey && shared.i18n[i18nKey]) { this.element.removeAttribute(`data-${CTRL}-i18n-value`); }
                            if (iconKey && shared.iconSets[iconKey]) { this.element.removeAttribute(`data-${CTRL}-icon-set-value`); }
                        }
                        if (this.profileValue) {
                            const ds = this.element?.dataset;
                            const isDefLoc = ds?.explicitLocale === '0';
                            const ex = shared.profileDefaults[this.profileValue] || {};
                            const nextLocale = (isDefLoc && localeKey) ? localeKey : (ex.locale || '');
                            const nextIconSet = (ds?.explicitIconSet === '0' && iconKey) ? iconKey : (ex.iconSet || '');
                            if (nextLocale || nextIconSet) {
                                shared.profileDefaults[this.profileValue] = {
                                    locale: nextLocale,
                                    iconSet: nextIconSet,
                                    docLang: (isDefLoc && localeKey) ? (typeof document !== 'undefined' ? (document.documentElement?.lang || '') : '') : (ex.docLang || ''),
                                    rememberLastDir: Boolean(this.rememberLastDirValue),
                                };
                            }
                        }
                        if (Object.keys(this.getI18n()).length === 0 && (this.i18nUrlValue || '').trim() !== '') {
                            this.ensureFullI18nLoaded().then(() => {
                                if (!this.isDisconnected) {
                                    this._formatBytesCache?.clear?.();
                                    this._lastPagerSig = null;
                                    if (!this.trashMode && !this.navRollbackBase) {
                                        this.applyClientView();
                                    }
                                    if (this.hasPinnedFoldersTarget && this.treeCache?.has?.(this.volumeValue)) {
                                        this.renderPinnedFolders(this.treeCache.get(this.volumeValue));
                                    }
                                    if (this._lastQuota) {
                                        this.renderQuota(this._lastQuota);
                                    }
                                    if (this._lastPerfBadge) {
                                        this.updatePerfBadge(this._lastPerfBadge.fromCache, this._lastPerfBadge.durationMs);
                                    }
                                    this.syncSortDirButton();
                                    this.syncFullscreenButton();
                                }
                            }).catch(() => {});
                        }
                    }

                    isConstrainedNetwork() {
                        return typeof navigator !== 'undefined' && (
                            navigator.connection?.saveData === true
                            || navigator.connection?.effectiveType === '2g'
                            || navigator.connection?.effectiveType === 'slow-2g'
                        );
                    }

                    onFolderHoverOver(event) {
                        if (this.isDisconnected || this.trashMode || this.searchAbortController || !this.listUrlValue || event.pointerType === 'touch' || this.isConstrainedNetwork()) {
                            return;
                        }
                        const evTarget = event.target;
                        if (!evTarget) {
                            return;
                        }
                        const sidebarEl = this.hasSidebarTarget ? this.sidebarTarget : null;
                        const contentEl = this.hasContentAreaTarget ? this.contentAreaTarget : null;
                        if (sidebarEl || contentEl) {
                            const inSidebar = Boolean(sidebarEl && (sidebarEl === evTarget || sidebarEl.contains?.(evTarget)));
                            const inContent = Boolean(contentEl && (contentEl === evTarget || contentEl.contains?.(evTarget)));
                            if (!inSidebar && !inContent) {
                                return;
                            }
                        }
                        const target = evTarget.closest?.('[data-tree-node][data-path], [data-fm-folder-card][data-path]');
                        if (!target || (event.relatedTarget && target.contains(event.relatedTarget))) {
                            return;
                        }
                        const targetPath = target.dataset?.path ?? '';
                        const targetVol = typeof target.dataset?.volume === 'string' ? target.dataset.volume : (this.volumeValue || '');
                        if (!targetVol || (targetVol === this.volumeValue && targetPath === this.pathValue)) {
                            return;
                        }
                        const key = this.cacheKey(targetVol, targetPath);
                        if (this.dirCache.has(key) || this._prefetchInFlight?.has(key)) {
                            return;
                        }
                        clearTimeout(this._hoverPrefetchTimer);
                        this._hoverPrefetchTimer = setTimeout(() => {
                            this._hoverPrefetchTimer = null;
                            this.prefetchDirectory(targetVol, targetPath);
                        }, 120);
                    }

                    onFolderHoverOut(event) {
                        if (!this._hoverPrefetchTimer) {
                            return;
                        }
                        const target = event.target?.closest?.('[data-tree-node][data-path], [data-fm-folder-card][data-path]');
                        if (target && (!event.relatedTarget || !target.contains(event.relatedTarget))) {
                            clearTimeout(this._hoverPrefetchTimer);
                            this._hoverPrefetchTimer = null;
                        }
                    }

                    prefetchDirectory(volume, path, options = {}) {
                        if (this.isDisconnected || this.trashMode || !this.listUrlValue) {
                            return;
                        }
                        if (!this._prefetchInFlight) {
                            this._prefetchInFlight = new Map();
                        }
                        if (!this._prefetchControllers) {
                            this._prefetchControllers = new Map();
                        }
                        const key = this.cacheKey(volume, path);
                        if (this.dirCache?.has?.(key) || this._prefetchInFlight.has(key) || (this.abortController && this._activeDirFetchKey === key) || this._prefetchInFlight.size >= 2) {
                            return;
                        }
                        const controller = typeof AbortController === 'function' ? new AbortController() : null;
                        if (controller) {
                            this._prefetchControllers.set(key, controller);
                        }
                        const reqPriority = options?.priority === 'high' ? 'high' : 'low';
                        const allowFallback = Boolean(options?.allowFallback);
                        const runPromise = (async () => {
                            try {
                                const activeType = this.typeFilterValue || 'all';
                                const { params, sortBy, sortDir, perPage } = this._buildListParams(volume, path, {
                                    activeType,
                                    allowFallback,
                                    includeTree: Boolean(this.showTreeValue && !this.treeCache?.has?.(volume)),
                                });
                                const prefetchListSep = this.listUrlValue.includes('?') ? '&' : '?';
                                const res = await fetch(`${this.listUrlValue}${prefetchListSep}${params.toString()}`, {
                                    signal: controller?.signal,
                                    priority: reqPriority,
                                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                                });
                                if (!res.ok || this.isDisconnected || controller?.signal?.aborted) {
                                    return;
                                }
                                const data = await res.json().catch(() => null);
                                if (!data || !data.ok || this.isDisconnected || controller?.signal?.aborted) {
                                    return;
                                }
                                const committed = this._commitDirectoryData(data, res, {
                                    fallbackVol: volume, activeType, activeSearch: '', sortBy, sortDir, perPage,
                                });
                                if (!this._prefetchMeta) {
                                    this._prefetchMeta = new Map();
                                } else if (this._prefetchMeta.size >= 16) {
                                    this._prefetchMeta.clear();
                                }
                                this._prefetchMeta.set(key, {
                                    volume: committed.resolvedVol,
                                    volumeLabel: data.volumeLabel || committed.resolvedVol,
                                    resolvedPath: committed.resolvedPath,
                                    requestedPath: path || '',
                                    fallbackApplied: Boolean(data.fallbackApplied),
                                    breadcrumbs: data.breadcrumbs || null,
                                    quota: data.quota || null,
                                    fromCache: Boolean(data.fromCache),
                                    durationMs: data.durationMs ?? 0,
                                    includedTree: committed.includedTree,
                                });
                            } catch (_) {
                            } finally {
                                if (this._prefetchInFlight?.get(key) === runPromise) {
                                    this._prefetchInFlight.delete(key);
                                }
                                if (controller && this._prefetchControllers?.get?.(key) === controller) {
                                    this._prefetchControllers.delete(key);
                                }
                            }
                        })();
                        this._prefetchInFlight.set(key, runPromise);
                        return runPromise;
                    }

                    _callLightbox(fnName, ...args) { return this._callMod('_previewLightboxModule', 'loadPreviewLightbox', fnName, ...args); }

                    lightboxPrev() { return this._callLightbox('lightboxPrev'); }
                    lightboxNext() { return this._callLightbox('lightboxNext'); }
                    lightboxZoomIn() { return this._callLightbox('lightboxZoomIn'); }
                    lightboxZoomOut() { return this._callLightbox('lightboxZoomOut'); }
                    lightboxZoomReset() { return this._callLightbox('lightboxZoomReset'); }

                    onLightboxStageClick(event) { return this._callLightbox('onLightboxStageClick', event); }

                    closeLightbox() {
                        this._lightboxOpenToken = (this._lightboxOpenToken || 0) + 1;
                        const wasOpen = this.isLightboxOpen();
                        if (!wasOpen && !this.lightboxAbortController && !this._lightboxNextPreloadImg) {
                            return;
                        }
                        this.cancelLightboxTextFetch();
                        if (this._lightboxNextPreloadImg) {
                            try { this._lightboxNextPreloadImg.removeAttribute?.('src'); } catch (_) { }
                            this._lightboxNextPreloadImg = null;
                        }
                        if (this.hasLightboxStageTarget) {
                            this.lightboxStageTarget.classList?.remove?.('is-zoomed');
                            this.releaseMediaElements(this.lightboxStageTarget);
                            this.cancelPendingImages(this.lightboxStageTarget);
                            this.lightboxStageTarget.innerHTML = '';
                        }
                        if (this.hasLightboxTarget) {
                            this.lightboxTarget.classList.add('liveux-fm-hidden');
                            this.lightboxTarget.hidden = true;
                        }
                        if (wasOpen) {
                            this._restoreOverlayFocus('_lastFocusedBeforeLightbox', !this.isModalOpen());
                        }
                    }

                    restoreRootFocus() {
                        if (!this.element?.focus || typeof document === 'undefined' || this.isModalOpen() || this.isLightboxOpen()) {
                            return;
                        }
                        const active = document.activeElement;
                        const inClosedOverlay = Boolean(active && (
                            (this.hasModalBackdropTarget && this.modalBackdropTarget?.contains?.(active))
                            || (this.hasLightboxTarget && this.lightboxTarget?.contains?.(active))
                        ));
                        if (!inClosedOverlay && active && this.element.contains?.(active) && (/^(INPUT|TEXTAREA|SELECT)$/.test((active.tagName || '').toUpperCase()) || active.isContentEditable)) {
                            return;
                        }
                        this.element.focus({ preventScroll: true });
                    }

                    onRootPointerDown(event) {
                        if (event.target?.closest?.('input, textarea, select, option, button, a, label')
                            || /^(INPUT|TEXTAREA|SELECT|OPTION|BUTTON|A|LABEL)$/.test((event.target?.tagName || '').toUpperCase())) {
                            return;
                        }
                        if (this.element?.focus && !this.element.contains(document.activeElement)) {
                            this.element.focus({ preventScroll: true });
                        }
                    }

                    onTurboBeforeCache() {
                        this.navToken = (this.navToken || 0) + 1;
                        this.dirRequestToken = (this.dirRequestToken || 0) + 1;
                        this._refreshToken = (this._refreshToken || 0) + 1;
                        this._abortTreeFetches();
                        for (const k of ['abortController', 'trashAbortController', 'zipAbortController', 'searchAbortController']) {
                            if (this[k]) {
                                try { this[k].abort(); } catch (_) { }
                                this[k] = null;
                            }
                        }
                        clearTimeout(this._hoverPrefetchTimer);
                        this._hoverPrefetchTimer = null;
                        this._prefetchControllers?.forEach?.((c) => { try { c.abort(); } catch (_) { } });
                        this._prefetchControllers?.clear?.();
                        this._prefetchInFlight?.clear?.();
                        this._prefetchMeta?.clear?.();
                        if (this.navRollbackBase) {
                            this._restoreNavRollbackBase?.(false, false);
                        }
                        this._loadingScopes?.clear?.();
                        if (this.hasSpinnerTarget) {
                            this.spinnerTarget.classList.add('liveux-fm-hidden');
                        }
                        this.runActiveDragCleanup();
                        this.dragging = null;
                        this.hideDropOverlay();
                        this.hideContextMenu();
                        this.closeLightbox();
                        this.closeModal();
                        this.closeSettingsPopover();
                        if (this.hasSettingsPopoverTarget) {
                            this.settingsPopoverTarget.innerHTML = '';
                            if (this.settingsPopoverTarget.dataset) {
                                delete this.settingsPopoverTarget.dataset.fmSettingsBuilt;
                            }
                        }
                        if (this.isMobileViewport()) {
                            this.closeMobileSidebar();
                        }
                        this._flushPendingSessionTrees?.();
                        this._cancelSessionTreePersistTimer?.();
                        this._statusBannerToken = (this._statusBannerToken || 0) + 1;
                        clearTimeout(this.statusTimer);
                        this.statusTimer = null;
                        if (this.hasStatusBannerTarget) {
                            this.statusBannerTarget.hidden = true;
                            this.statusBannerTarget.classList?.add?.('liveux-fm-hidden');
                        }
                        if (this.hasBulkBarTarget) {
                            this.bulkBarTarget.hidden = true;
                            this.bulkBarTarget.classList?.add?.('liveux-fm-hidden');
                        }
                        if (this.hasClipboardBarTarget) {
                            this.clipboardBarTarget.hidden = true;
                            this.clipboardBarTarget.classList?.add?.('liveux-fm-hidden');
                        }
                        const hadVisualSelection = Boolean(
                            this.selectedMap?.size > 0
                            || this._prevSelectedPaths?.size > 0
                            || this._prevCutPaths?.size > 0
                            || this.clipboard?.paths?.length > 0,
                        );
                        this.cancelInspectorImageProbe?.();
                        this.clipboard = null;
                        this.lastSelectedPath = null;
                        if (this.selectedMap) {
                            this.selectedMap.clear();
                            if (hadVisualSelection || (this.hasInspectorTarget && (!this.inspectorTarget.hidden || this.inspectorModeValue === 'always'))) {
                                this.syncSelectionUi(false, false);
                            }
                            if (this.hasInspectorTarget && (this.inspectorModeValue === 'on_select' || (this.inspectorModeValue === 'always' && this.isInspectorBreakpointHidden()))) {
                                this.inspectorTarget.innerHTML = '';
                            }
                        } else if (this.hasInspectorTarget && this.inspectorModeValue === 'on_select') {
                            this.releaseMediaElements?.(this.inspectorTarget);
                            this.inspectorTarget.hidden = true;
                            this.inspectorTarget.classList?.add?.('liveux-fm-hidden');
                            this.inspectorTarget.innerHTML = '';
                        }
                        if (this.hasUploadQueueTarget) {
                            this.uploadQueueTarget.innerHTML = '';
                            this.uploadQueueTarget.classList?.add?.('liveux-fm-hidden');
                        }
                        if (this.hasRecursiveSearchBtnTarget) {
                            this.recursiveSearchBtnTarget.classList?.remove?.('is-active');
                            this.recursiveSearchBtnTarget.setAttribute?.('aria-pressed', 'false');
                        }
                        const hadActiveSearch = Boolean(
                            this.searchQuery || this.rawSearchQuery || this.recursiveSearch || this.recursiveItems !== null,
                        );
                        const hadTreeSearch = Boolean(
                            this.treeSearchQuery || (this.hasTreeSearchWrapTarget && this.treeSearchWrapTarget?.value),
                        );
                        this.cancelSearchTimers?.();
                        this.cancelRecursiveSearch?.();
                        if (this._idlePrewarmHandle !== null && this._idlePrewarmHandle !== undefined) {
                            if (this._idlePrewarmUsesRic && typeof window !== 'undefined' && typeof window.cancelIdleCallback === 'function') {
                                window.cancelIdleCallback(this._idlePrewarmHandle);
                            } else {
                                clearTimeout(this._idlePrewarmHandle);
                            }
                            this._idlePrewarmHandle = null;
                        }
                        clearTimeout(this._treeSearchTimer);
                        this._treeSearchTimer = null;
                        clearTimeout(this._itemSizeSaveTimer);
                        this._itemSizeSaveTimer = null;
                        clearTimeout(this._marqueeResetTimer);
                        this._marqueeResetTimer = null;
                        for (const r of '_treeScrollRaf _treeRenderRaf _itemSizeRaf _colorPreviewRaf _editorRenderRaf'.split(' ')) {
                            this.cancelScheduledRender?.(r);
                        }
                        this.recursiveSearch = false;
                        this.searchQuery = '';
                        this.rawSearchQuery = '';
                        this.treeSearchQuery = '';
                        if (this.hasSearchInputTarget) {
                            this.searchInputTarget.value = '';
                        }
                        if (this.hasTreeSearchWrapTarget) {
                            this.treeSearchWrapTarget.value = '';
                        }
                        this._pendingTrashEnter = false;
                        this._trashToggleToken = (this._trashToggleToken || 0) + 1;
                        const wasTrash = Boolean(this.trashMode);
                        const curKey = this.cacheKey?.(this.volumeValue, this.pathValue);
                        const invalidateServerFilteredView = () => {
                            if (curKey) {
                                this.dirCache?.delete?.(curKey);
                                this.dirMeta?.delete?.(curKey);
                                this.dirEtags?.delete?.(curKey);
                            }
                            this.pageValue = 1;
                            this._lastPagerSig = null;
                            if (this.hasPagerGroupTarget) {
                                this.pagerGroupTarget.innerHTML = '';
                            }
                        };
                        const clearContentDom = () => {
                            if (this.hasContentAreaTarget) {
                                this.cancelPendingImages?.(this.contentAreaTarget);
                                this._cardDomByPath?.clear?.();
                                this.contentAreaTarget.innerHTML = '';
                            }
                        };
                        if (wasTrash) {
                            this.trashMode = false;
                            this._lastTrashEntries = null;
                            this.syncTrashButton();
                            this.syncTrashToolbarState();
                            if (hadActiveSearch && this.isServerPaginatedDirectory?.()) {
                                invalidateServerFilteredView();
                            }
                            if (curKey && this.dirCache?.has?.(curKey)) {
                                this.applyClientView();
                            } else {
                                clearContentDom();
                            }
                        } else if (hadActiveSearch) {
                            if (this.isServerPaginatedDirectory?.()) {
                                if (curKey) {
                                    this.dirCache?.delete?.(curKey);
                                    this.dirMeta?.delete?.(curKey);
                                    this.dirEtags?.delete?.(curKey);
                                }
                                this.pageValue = 1;
                                this._lastPagerSig = null;
                                if (this.hasPagerGroupTarget) {
                                    this.pagerGroupTarget.innerHTML = '';
                                }
                                clearContentDom();
                            } else if (curKey && this.dirCache?.has?.(curKey) && this.hasContentAreaTarget) {
                                this.applyClientView?.();
                            }
                        }
                        if (hadTreeSearch && this.treeCache?.has?.(this.volumeValue) && this.hasTreeTarget) {
                            this._sidebarTreeRendered = false;
                            this.renderSidebarTree?.(false);
                        }
                        this.element?.querySelector?.('[data-fm-restore-banner]')?.remove?.();
                        if (this._pendingFullscreen) {
                            this._pendingFullscreen = false;
                            this._fsToken = (this._fsToken || 0) + 1;
                            this._nativeFsToken = (this._nativeFsToken || 0) + 1;
                        }
                        if (this.isFullscreen || this.usingNativeFullscreen || this.element?.classList?.contains?.('is-fullscreen')) {
                            this._nativeFsToken = (this._nativeFsToken || 0) + 1;
                            this.isFullscreen = false;
                            this.usingNativeFullscreen = false;
                            this._detachFullscreenListener();
                            this.element?.classList?.remove?.('is-fullscreen');
                            if (typeof document !== 'undefined' && document.fullscreenElement === this.element && typeof document.exitFullscreen === 'function') {
                                Promise.resolve(document.exitFullscreen()).catch(() => { });
                            }
                            if (this.prevBodyOverflow !== null && typeof document !== 'undefined' && document.body?.style) {
                                document.body.style.overflow = this.prevBodyOverflow;
                                this.prevBodyOverflow = null;
                            }
                            this.syncFullscreenButton();
                        }
                    }

                    isFileManagerActive() {
                        const dialog = this.element?.closest?.('dialog') || null;
                        const openTopDialog = typeof document !== 'undefined' && typeof document.querySelector === 'function'
                            ? document.querySelector('dialog.liveux-fm-dialog[open]')
                            : null;
                        if (openTopDialog && openTopDialog !== dialog) {
                            return false;
                        }
                        const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
                        if (!dialog && activeEl && typeof activeEl.closest === 'function') {
                            const activeBrowser = activeEl.closest('[data-controller~="liveux--file-manager-bundle--browser"]');
                            if (activeBrowser && activeBrowser !== this.element) {
                                return false;
                            }
                        }
                        if (this.isFullscreen === true || this.isLightboxOpen() || this.isModalOpen() || this.isContextMenuOpen()) {
                            return true;
                        }
                        if (dialog) {
                            return dialog.open === true;
                        }
                        return Boolean(this.element && activeEl && this.element.contains?.(activeEl));
                    }

                    isModalOpen() {
                        return Boolean(this.hasModalBackdropTarget && this.modalBackdropTarget.classList.contains('is-open'));
                    }

                    isContextMenuOpen() {
                        return Boolean(this.hasContextMenuTarget && this.contextMenuTarget.classList.contains('is-open'));
                    }

                    isSettingsPopoverOpen() {
                        return Boolean(this.hasSettingsPopoverTarget && this.settingsPopoverTarget.classList.contains('is-open'));
                    }

                    getSingleSelectedItem() {
                        if (this.selectedMap.size !== 1) {
                            return null;
                        }
                        const firstPath = this.selectedMap.keys().next().value;
                        return this.getActiveItemsByPathMap().get(firstPath) || null;
                    }

                    loadKeyboardModule() {
                        return this._loadLazy('_keyboardModulePromise', () => import('../js/keyboard_module.js'), '_keyboardModule', { overlayCss: false, i18n: false });
                    }

                    navigateSelectionByArrow(arrowKey) { return this._callMod('_keyboardModule', 'loadKeyboardModule', 'navigateSelectionByArrow', arrowKey); }

                    onKeydown(event) {
                        if (event.defaultPrevented || event.isComposing || event.keyCode === 229 || !this.isFileManagerActive()) {
                            return;
                        }
                        if (this._keyboardModule) {
                            this._keyboardModule.handleKeydown(this, event);
                            return;
                        }
                        const key = event.key || '';
                        if (/^(Shift|Control|Alt|Meta|CapsLock|AltGraph)$/.test(key)) {
                            return;
                        }
                        const code = String(event.code || '');
                        const codeMatch = /^Key([A-Z])$/.exec(code);
                        const lowerKey = (key === 'ı' || key === 'İ') ? 'i' : ((/^[a-z]$/i.test(key) || !codeMatch) ? key.toLowerCase() : codeMatch[1].toLowerCase());
                        const mod = !(event.getModifierState?.('AltGraph') || (event.ctrlKey && event.altKey)) && Boolean(event.ctrlKey || event.metaKey);
                        const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
                        const activeTag = (activeEl?.tagName || '').toUpperCase();
                        const inTextField = /^(INPUT|TEXTAREA|SELECT)$/.test(activeTag) || Boolean(activeEl?.isContentEditable);
                        const [modalOpen, lightboxOpen, ctxMenuOpen, settingsOpen] = [this.isModalOpen(), this.isLightboxOpen(), this.isContextMenuOpen(), this.isSettingsPopoverOpen()];
                        const hasOpenOverlay = modalOpen || lightboxOpen || ctxMenuOpen || settingsOpen || this.isMobileSidebarOpen();
                        const caps = this.getCapabilities();
                        const shortcuts = this.keyboardShortcutsValue;
                        const plain = !event.shiftKey && !event.altKey;
                        const canFocusSearch = caps.showSearch !== false && this.hasSearchInputTarget;
                        if (key === 'Escape' && hasOpenOverlay) {
                            event.preventDefault?.();
                            this._closeTopOverlay(true);
                            return;
                        }
                        if (key === 'Tab' && (modalOpen || lightboxOpen)) {
                            const container = modalOpen && this.hasModalBackdropTarget
                                ? (this.modalBackdropTarget.querySelector?.('.liveux-fm-modal-card') || this.modalBackdropTarget)
                                : (lightboxOpen && this.hasLightboxTarget ? this.lightboxTarget : null);
                            const f = Array.from(container?.querySelectorAll?.('button:not([disabled]),a[href],input:not([type="hidden"]):not([disabled]),select:not([disabled]),textarea:not([disabled]),video[controls]:not([hidden]):not(.liveux-fm-hidden),audio[controls]:not([hidden]):not(.liveux-fm-hidden),iframe:not([hidden]):not(.liveux-fm-hidden),[tabindex]:not([tabindex="-1"])') || []).filter((el) => this._isFocusTargetVisible(el));
                            if (f.length > 0 && (!container.contains?.(activeEl) || activeEl === f[event.shiftKey ? 0 : f.length - 1])) {
                                event.preventDefault?.();
                                f[event.shiftKey ? f.length - 1 : 0].focus?.({ preventScroll: true });
                            }
                            if (shortcuts) {
                                this.loadKeyboardModule().catch(() => {});
                            }
                            return;
                        }
                        if (key === 'Tab' && ctxMenuOpen) {
                            this.hideContextMenu(true);
                            return;
                        }
                        if (!shortcuts && !ctxMenuOpen) {
                            return;
                        }
                        const selCount = this.selectedMap?.size || 0;
                        const willInterceptEscape = key === 'Escape' && shortcuts && (selCount > 0 || Boolean(this.clipboard?.paths?.length) || (this.isFullscreen && !this.element?.closest?.('dialog')));
                        const isCtrlF = mod && plain && lowerKey === 'f' && canFocusSearch;
                        if (inTextField && !willInterceptEscape && !isCtrlF) {
                            return;
                        }
                        let prePrevented = Boolean(willInterceptEscape || (isCtrlF && shortcuts && !hasOpenOverlay));
                        if (!prePrevented && ctxMenuOpen) {
                            prePrevented = /^(ArrowUp|ArrowDown|ArrowLeft|ArrowRight|Home|End)$/.test(key)
                                || ((key === ' ' || key === 'Spacebar') && activeTag === 'A')
                                || ((key === 'Enter' || key === ' ' || key === 'Spacebar') && Boolean(activeEl?.closest?.('.liveux-fm-ctx-sub > .liveux-fm-ctx-item')));
                        } else if (!prePrevented && lightboxOpen && shortcuts && !mod && !event.altKey) {
                            const onMedia = activeTag === 'VIDEO' || activeTag === 'AUDIO';
                            const isArrow = key === 'ArrowLeft' || key === 'ArrowRight';
                            const isZoomKey = /^(\+|=|-|0)$/.test(key) || /^(Equal|NumpadAdd|Minus|NumpadSubtract|Digit0|Numpad0)$/.test(code);
                            const canNav = !Array.isArray(this.lightboxItems) || this.lightboxItems.length > 1;
                            const hasZoomImg = !this.hasLightboxStageTarget || Boolean(this.lightboxStageTarget?.querySelector?.('.liveux-fm-lightbox-img'));
                            prePrevented = !onMedia && ((isArrow && canNav) || (isZoomKey && hasZoomImg));
                        } else if (!prePrevented && !inTextField && !hasOpenOverlay && shortcuts) {
                            if (event.altKey && !mod) {
                                prePrevented = /^Arrow(Left|Right|Up)$/.test(key);
                            } else if (key === '/') {
                                prePrevented = plain && !mod && canFocusSearch;
                            } else if (plain && !this.trashMode) {
                                const isInteractive = () => Boolean(event.target?.closest?.('button,a,summary,[role="button"],[role="treeitem"],[role="menuitem"]') || /^(BUTTON|A|SUMMARY)$/.test(activeTag) || /^(button|treeitem|menuitem)$/.test(activeEl?.getAttribute?.('role') || ''));
                                prePrevented = key === 'F2' || key === 'Delete'
                                    || (!mod && (key === 'Backspace' ? this.canGoUp() : ((/^Arrow(Up|Down|Left|Right)$/.test(key) || key === 'Home' || key === 'End') || ((key === ' ' || key === 'Spacebar') && selCount === 1 && !isInteractive() && this.selectedMap.values().next().value?.kind !== 'folder'))))
                                    || (mod && (lowerKey === 'a' || ((lowerKey === 'c' || lowerKey === 'x') && selCount > 0 && !(typeof window !== 'undefined' && String(window.getSelection?.() || '')) && Boolean(lowerKey === 'c' ? caps.copy : caps.move))));
                            }
                        }
                        if (prePrevented) {
                            event.preventDefault?.();
                        }
                        const snapNav = this.navToken;
                        const snapTrash = this.trashMode;
                        return this.loadKeyboardModule().then((m) => {
                            if (!this.isDisconnected && this.isFileManagerActive() && this.navToken === snapNav && this.trashMode === snapTrash && (typeof document === 'undefined' || document.activeElement === activeEl) && this.isModalOpen() === modalOpen && this.isLightboxOpen() === lightboxOpen && this.isContextMenuOpen() === ctxMenuOpen && this.isSettingsPopoverOpen() === settingsOpen) {
                                m.handleKeydown(this, event, prePrevented);
                            }
                        }).catch(() => {});
                    }

                    onPaste(event) {
                        if (!this.isFileManagerActive() || this.trashMode || this.isLightboxOpen()) {
                            return;
                        }
                        const activeEl = document.activeElement;
                        if (/^(INPUT|TEXTAREA|SELECT)$/.test((activeEl?.tagName || '').toUpperCase()) || Boolean(activeEl?.isContentEditable)) {
                            return;
                        }
                        const modalOpen = this.isModalOpen();
                        const isUploadModal = Boolean(modalOpen && this.hasModalBodyTarget && this.modalBodyTarget.querySelector('[data-upload-dropzone]'));
                        if (modalOpen && !isUploadModal) {
                            return;
                        }
                        const files = Array.from(event.clipboardData?.files || []);
                        if (files.length > 0 && this.getCapabilities().upload) {
                            event.preventDefault();
                            const pasteDir = isUploadModal && typeof this.uploadTargetDir === 'string' ? this.uploadTargetDir : this.pathValue;
                            const pasteVol = isUploadModal && typeof this.uploadTargetVolume === 'string'
                                ? this.uploadTargetVolume
                                : this.volumeValue;
                            this.enqueueFiles(files, pasteDir, pasteVol);
                        } else if (!isUploadModal && this.clipboard?.paths?.length > 0) {
                            event.preventDefault();
                            this.pasteClipboard();
                        }
                    }

                    _toSelectionEntry(item, path = item.path) {
                        const vol = typeof item.volume === 'string' ? item.volume : this.volumeValue;
                        return item.kind === 'folder'
                            ? { kind: 'folder', path, name: item.name, volume: vol }
                            : { kind: 'file', path, url: item.url || '', name: item.name, volume: vol };
                    }

                    selectRangeTo(targetPath) {
                        if (this.isSinglePickerMode()) {
                            return false;
                        }
                        const fromIdx = this.renderedPaths.indexOf(this.lastSelectedPath);
                        const toIdx = this.renderedPaths.indexOf(targetPath);
                        if (fromIdx < 0 || toIdx < 0) {
                            return false;
                        }
                        const [start, end] = [Math.min(fromIdx, toIdx), Math.max(fromIdx, toIdx)];
                        const itemsByPath = this.getActiveItemsByPathMap();
                        this.selectedMap.clear();
                        for (let idx = start; idx <= end; idx += 1) {
                            const p = this.renderedPaths[idx];
                            const item = itemsByPath.get(p);
                            if (item) {
                                this.selectedMap.set(p, this._toSelectionEntry(item, p));
                            }
                        }
                        return true;
                    }

                    selectAllVisible() {
                        if (this.isSinglePickerMode()) {
                            return;
                        }
                        const itemsByPath = this.getActiveItemsByPathMap();
                        this.selectedMap.clear();
                        this.renderedPaths.forEach((p) => {
                            const item = itemsByPath.get(p);
                            if (item) {
                                this.selectedMap.set(p, this._toSelectionEntry(item, p));
                            }
                        });
                        this.syncSelectionUi();
                    }

                    copyToClipboard(mode, explicitPaths = null, targetVolume = null) {
                        const token = (this._clipboardToken = (this._clipboardToken || 0) + 1);
                        if (this._clipboardBulkModule) {
                            return this._clipboardBulkModule.copyToClipboard(this, mode, explicitPaths, null, targetVolume);
                        }
                        const vol = typeof targetVolume === 'string' ? targetVolume : this.volumeValue;
                        const profileSnapshot = this.profileValue || '';
                        const pathsSnapshot = Array.isArray(explicitPaths) ? explicitPaths.slice() : Array.from(this.selectedMap?.keys?.() || []);
                        const activeMap = vol === this.volumeValue ? this.getActiveItemsByPathMap?.() : null;
                        const kindsSnapshot = Object.create(null);
                        for (const p of pathsSnapshot) {
                            const item = vol === this.volumeValue ? (activeMap?.get?.(p) || this.selectedMap?.get?.(p)) : null;
                            if (item?.kind) {
                                kindsSnapshot[p] = item.kind;
                            } else if (vol !== this.volumeValue) {
                                kindsSnapshot[p] = 'folder';
                            }
                        }
                        const snapshot = { profile: profileSnapshot, volume: vol, paths: pathsSnapshot, kinds: kindsSnapshot };
                        return this.loadClipboardBulkModule().then((mod) => {
                            if (!this.isDisconnected && this._clipboardToken === token) {
                                mod.copyToClipboard(this, mode, pathsSnapshot, snapshot, vol);
                            }
                        }).catch(() => {});
                    }

                    clearClipboard() {
                        this._clipboardToken = (this._clipboardToken || 0) + 1;
                        this.clipboard = null;
                        this.syncSelectionUi();
                    }

                    pruneClipboardPaths(affectedPaths, volume = this.volumeValue, profile = this.profileValue) {
                        if (!this.clipboard || !Array.isArray(this.clipboard.paths) || this.clipboard.paths.length === 0) {
                            return;
                        }
                        return this._callMod('_clipboardBulkModule', 'loadClipboardBulkModule', 'pruneClipboardPaths', affectedPaths, volume, profile);
                    }

    async pasteHere() {
                        await this.pasteClipboard();
                    }

                    syncClipboardUi() {
                        if (!this.hasClipboardBarTarget) {
                            return;
                        }
                        const hasClipboard = Boolean(this.clipboard && this.clipboard.paths.length > 0 && !this.trashMode);
                        const bulkVisible = this.selectedMap.size >= 2;
                        const hideClip = !hasClipboard || bulkVisible;
                        this._setOverlayVisible(this.clipboardBarTarget, !hideClip, () => Boolean(this.clipboard?.paths?.length) && !this.trashMode && this.selectedMap.size < 2);
                        if (!hasClipboard) {
                            return;
                        }
                        if (this._clipboardBulkModule) {
                            this._clipboardBulkModule.renderClipboardBar(this);
                            return;
                        }
                        this.loadClipboardBulkModule().then((mod) => {
                            if (!this.isDisconnected && this.clipboard && this.clipboard.paths.length > 0 && !this.trashMode) {
                                mod.renderClipboardBar(this);
                            }
                        }).catch(() => {});
                    }

                    pasteClipboard(overrideTargetDir = null, overrideTargetVolume = null) {
                        const targetDir = typeof overrideTargetDir === 'string' ? overrideTargetDir : (this.pathValue || '');
                        const targetVol = typeof overrideTargetVolume === 'string' ? overrideTargetVolume : (this.volumeValue || '');
                        return this._callLazy('loadClipboardBulkModule', 'pasteClipboard', targetDir, targetVol);
                    }

                    _applySelectionClick(event, path, entry) {
                        if (!this.isSinglePickerMode() && event.shiftKey && this.lastSelectedPath && this.selectRangeTo(path)) {
                            this.syncSelectionUi();
                            return;
                        }
                        if (!this.isSinglePickerMode() && (event.ctrlKey || event.metaKey)) {
                            if (this.selectedMap.has(path)) {
                                this.selectedMap.delete(path);
                            } else {
                                this.selectedMap.set(path, entry);
                            }
                        } else {
                            this.selectedMap.clear();
                            this.selectedMap.set(path, entry);
                        }
                        this.lastSelectedPath = path;
                        this.syncSelectionUi();
                    }

                    onFolderClick(event) {
                        if (event?.target?.closest?.('button, input')) {
                            return;
                        }
                        if (this.folderOpenOnValue === 'click') {
                            this.navigate(event);
                            return;
                        }
                        const ds = event.currentTarget.dataset;
                        const path = ds.path || ds.folderPath || '';
                        this._applySelectionClick(event, path, { kind: 'folder', path, name: ds.name || '', volume: typeof ds.volume === 'string' ? ds.volume : this.volumeValue });
                    }

                    onFolderDblClick(event) {
                        if (event?.target?.closest?.('button, input')) {
                            return;
                        }
                        this.navigate(event);
                    }

                    selectFile(event) {
                        if (event?.target?.closest?.('button, input')) {
                            return;
                        }
                        const ds = event.currentTarget.dataset;
                        const path = ds.path;
                        this._applySelectionClick(event, path, { kind: 'file', path, url: ds.url || '', name: ds.name || '' });
                    }

                    toggleCheckbox(event) {
                        event.stopPropagation();
                        const cb = event.currentTarget;
                        const path = cb.dataset.path;
                        if (cb.checked) {
                            if (this.isSinglePickerMode()) {
                                this.selectedMap.clear();
                            }
                            this.selectedMap.set(path, { kind: 'file', path, url: cb.dataset.url || '', name: cb.dataset.name || '' });
                            this.lastSelectedPath = path;
                        } else {
                            this.selectedMap.delete(path);
                        }
                        this.syncSelectionUi();
                    }

                    clearSelection() {
                        this.selectedMap.clear();
                        this.syncSelectionUi();
                    }

                    doubleClickFile(event) {
                        if (event?.target?.closest?.('button, input')) {
                            return;
                        }
                        if (event.ctrlKey || event.metaKey || event.shiftKey) {
                            // The two preceding clicks toggled the item; double-click must leave it selected.
                            const dblPath = event.currentTarget?.dataset?.path;
                            if (dblPath && !this.selectedMap.has(dblPath)) {
                                const ds = event.currentTarget.dataset;
                                this.selectedMap.set(dblPath, { kind: 'file', path: dblPath, url: ds.url || '', name: ds.name || '', volume: ds.volume || this.volumeValue || '' });
                                this.lastSelectedPath = dblPath;
                                this.syncSelectionUi();
                            }
                        } else {
                            this.selectFile(event);
                        }
                        const isDialogPicker = Boolean(this.element?.closest?.('dialog'));
                        if (isDialogPicker && this.doubleClickToSelectValue) {
                            this.confirmSelection();
                            return;
                        }
                        const path = event?.currentTarget?.dataset?.path;
                        if (path) {
                            const item = this.getActiveItemsByPathMap().get(path);
                            if (item && this.getPreviewKind(item) !== null) {
                                this.openPreview(item);
                                return;
                            }
                        }
                        if (this.doubleClickToSelectValue) {
                            this.confirmSelection();
                        }
                    }

                    confirmSelection() {
                        const itemsByPath = this.getActiveItemsByPathMap();
                        let files = Array.from(this.selectedMap.values())
                            .filter((item) => item.kind !== 'folder')
                            .map((item) => {
                                const full = itemsByPath.get(item.path);
                                return {
                                    ...item,
                                    isImage: Boolean(full?.isImage),
                                    extension: full?.extension || '',
                                    meta: full?.meta || null,
                                };
                            });
                        if (files.length === 0) {
                            return;
                        }
                        if (this.isSinglePickerMode() && files.length > 1) {
                            files = files.slice(0, 1);
                        }
                        this.element.dispatchEvent(new CustomEvent('liveux:file-manager:selected', {
                            bubbles: true,
                            detail: { files },
                        }));
                    }

                    syncSelectionUi(skipInspector = false, skipCardSync = false) {
                        if (!skipCardSync) {
                            const cutSet = (
            this.clipboard?.mode === 'move'
            && this.clipboard.volume === this.volumeValue
            && (typeof this.clipboard.profile !== 'string' || this.clipboard.profile === (this.profileValue || ''))
        ) ? new Set(this.clipboard.paths) : null;
                            if (this._cardDomByPath?.size > 0) {
                                const diffSet = (prev, next, cls, withCb) => {
                                    for (const p of prev) {
                                        if (!next.has(p)) {
                                            const e = this._cardDomByPath.get(p);
                                            if (e) { e.card.classList.remove(cls); if (withCb && e.cb) { e.cb.checked = false; } }
                                        }
                                    }
                                    for (const p of next) {
                                        if (!prev.has(p)) {
                                            const e = this._cardDomByPath.get(p);
                                            if (e) { e.card.classList.add(cls); if (withCb && e.cb) { e.cb.checked = true; } }
                                        }
                                    }
                                    return next;
                                };
                                this._prevSelectedPaths = diffSet(this._prevSelectedPaths || new Set(), new Set(this.selectedMap ? this.selectedMap.keys() : []), 'is-selected', true);
                                this._prevCutPaths = diffSet(this._prevCutPaths || new Set(), cutSet || new Set(), 'is-cut', false);
                            } else if (this.element?.querySelectorAll) {
                                this.element.querySelectorAll('[data-fm-file-card], [data-fm-folder-card]').forEach((card) => {
                                    const p = card.dataset.path;
                                    const sel = this.selectedMap.has(p);
                                    card.classList.toggle('is-selected', sel);
                                    card.classList.toggle('is-cut', Boolean(cutSet?.has(p)));
                                    const cb = card.querySelector('input[type="checkbox"]');
                                    if (cb) { cb.checked = sel; }
                                });
                            }
                        }
                        const selCount = this.selectedMap.size;
                        if (this.hasBulkBarTarget && this.hasBulkCountTarget) {
                            this.bulkCountTarget.textContent = String(selCount);
                            this._setOverlayVisible(this.bulkBarTarget, selCount >= 2, () => this.selectedMap.size >= 2);
                        }
                        if (this.modeValue !== 'inline' && this.hasConfirmSelectionBtnTarget) {
                            let hasFile = false;
                            for (const item of this.selectedMap.values()) {
                                if (item.kind !== 'folder') { hasFile = true; break; }
                            }
                            this.confirmSelectionBtnTarget.disabled = !hasFile;
                        }
                        this.syncClipboardUi();
                        if (!skipInspector) {
                            this.renderInspector();
                        }
                    }

                    loadDragDropModule(opts) {
                        return this._loadLazy('_dragDropModulePromise', () => import('../js/drag_drop_module.js'), '_dragDropModule', opts);
                    }

                    snapshotDataTransfer(dataTransfer) {
                        if (!dataTransfer) {
                            return { files: [], types: [], entries: [], rawDragPayload: '' };
                        }
                        const items = Array.from(dataTransfer.items || []);
                        const entries = items
                            .map((it) => (typeof it.webkitGetAsEntry === 'function' ? it.webkitGetAsEntry() : null))
                            .filter(Boolean);
                        const files = Array.from(dataTransfer.files || []);
                        const types = Array.from(dataTransfer.types || []);
                        let rawDragPayload = '';
                        if (typeof dataTransfer.getData === 'function') {
                            try {
                                rawDragPayload = dataTransfer.getData('application/x-liveux-fm') || '';
                            } catch (_) {
                                rawDragPayload = '';
                            }
                        }
                        return { files, types, entries, rawDragPayload };
                    }

                    onContentMouseDown(event) {
                        if (this._dragDropModule) {
                            this._dragDropModule.handleContentMouseDown(this, event);
                            return;
                        }
                        if (event.button !== 0 || this.trashMode || this.isSinglePickerMode() || !this.hasContentAreaTarget) {
                            return;
                        }
                        if (event.target.closest('[data-fm-file-card], [data-fm-folder-card], .liveux-fm-list-header, button, input, select, a, label')) {
                            return;
                        }
                        const c = this.contentAreaTarget;
                        const r = c.getBoundingClientRect();
                        const [sx, sy, left, top] = [event.clientX, event.clientY, r.left + (c.clientLeft || 0), r.top + (c.clientTop || 0)];
                        if (sx < left || sx >= left + (c.clientWidth ?? r.width) || sy < top || sy >= top + (c.clientHeight ?? r.height)) {
                            return;
                        }
                        const meta = { startClientX: sx, startClientY: sy, startX: sx - left + (c.scrollLeft || 0), startY: sy - top + (c.scrollTop || 0), additive: Boolean(event.ctrlKey || event.metaKey) };
                        let loading = false;
                        let [lx, ly] = [sx, sy];
                        const tracker = this._trackPreDrag(
                            (m) => {
                                if (this.isDisconnected) { tracker.cancel(null); return; }
                                lx = m.clientX;
                                ly = m.clientY;
                                if (loading || Math.hypot(lx - sx, ly - sy) < 6) {
                                    return;
                                }
                                loading = true;
                                if (document.body?.style) { document.body.style.userSelect = 'none'; }
                                this.loadDragDropModule({ i18n: false }).then((mod) => {
                                    tracker.detach();
                                    if (!tracker.isCancelled() && !this.isDisconnected) {
                                        mod.startMarqueeSelection(this, { ...meta, latestClientX: lx, latestClientY: ly });
                                    } else if (document.body?.style?.userSelect === 'none' && !this.activeDragCleanup) {
                                        document.body.style.userSelect = '';
                                    }
                                }).catch(() => tracker.cancel(null));
                            },
                            () => {
                                if (document.body?.style?.userSelect === 'none' && !this.activeDragCleanup) {
                                    document.body.style.userSelect = '';
                                }
                            },
                        );
                    }

                    onContentAreaClick(event) {
                        if (this.justMarqueeSelected) {
                            return;
                        }
                        if (event.target.closest('[data-fm-file-card], [data-fm-folder-card], .liveux-fm-list-header')) {
                            return;
                        }
                        if (this.selectedMap.size > 0) {
                            this.clearSelection();
                        }
                    }

                    loadInspectorModule() {
                        return this._loadLazy('_inspectorModulePromise', () => import('../js/inspector_module.js'));
                    }

                    cancelInspectorImageProbe() {
                        if (this._inspectorProbeTimer) {
                            clearTimeout(this._inspectorProbeTimer);
                            this._inspectorProbeTimer = null;
                        }
                        if (this._inspectorImageProbe) {
                            this._inspectorImageProbe.onload = null;
                            this._inspectorImageProbe.onerror = null;
                            if (typeof this._inspectorImageProbe.removeAttribute === 'function') {
                                this._inspectorImageProbe.removeAttribute('src');
                            } else {
                                this._inspectorImageProbe.src = '';
                            }
                            this._inspectorImageProbe = null;
                        }
                    }

                    isInspectorBreakpointHidden() {
                        if (this.inspectorBreakpointMql) {
                            return Boolean(this.inspectorBreakpointMql.matches);
                        }
                        return typeof window !== 'undefined'
                            && typeof window.matchMedia === 'function'
                            && window.matchMedia('(max-width: 991.98px)').matches;
                    }

                    isInspectorHidden() {
                        return Boolean(
                            this.isDisconnected
                            || !this.hasInspectorTarget
                            || !this.inspectorTarget
                            || this.inspectorModeValue === 'hidden'
                            || this.inspectorTarget.classList?.contains?.('liveux-fm-hidden')
                            || this.isInspectorBreakpointHidden(),
                        );
                    }

                    async renderInspector() {
                        this.cancelInspectorImageProbe();
                        const renderToken = (this._inspectorRenderToken = (this._inspectorRenderToken || 0) + 1);
                        const selectedPaths = Array.from(this.selectedMap.keys());
                        const activeItem = selectedPaths.length === 1
                            ? this.getActiveItemsByPathMap().get(selectedPaths[0]) || null
                            : null;

                        if (this.hasFooterStatusTarget) {
                            const isInlineStatus = typeof this.footerStatusTarget.closest === 'function'
                                && Boolean(this.footerStatusTarget.closest('.liveux-fm-pagination'));
                            if (this.getCapabilities().showFooter === false) {
                                this.footerStatusTarget.textContent = '';
                            } else if (selectedPaths.length > 1) {
                                this.footerStatusTarget.textContent = isInlineStatus
                                    ? `• ${selectedPaths.length} ${this.t('inspector.selected_count')}`
                                    : this.t('footer.selected_multi', { count: selectedPaths.length });
                            } else if (activeItem && activeItem.kind === 'folder') {
                                this.footerStatusTarget.textContent = isInlineStatus
                                    ? `• ${activeItem.name}`
                                    : this.t('footer.selected_folder', { name: activeItem.name });
                            } else if (activeItem) {
                                const footerSize = typeof activeItem.size === 'number'
                                    ? this.formatBytes(activeItem.size)
                                    : (activeItem.sizeFormatted || '');
                                this.footerStatusTarget.textContent = isInlineStatus
                                    ? `• ${activeItem.name}${footerSize ? ` (${footerSize})` : ''}`
                                    : this.t('footer.selected_single', { name: activeItem.name, size: footerSize });
                            } else {
                                this.footerStatusTarget.textContent = isInlineStatus ? '' : this.t('footer.hint');
                            }
                        }

                        if (!this.hasInspectorTarget || this.inspectorModeValue === 'hidden') {
                            return;
                        }

                        this.releaseMediaElements(this.inspectorTarget);

                        const inspectorOnFolder = this.getCapabilities().inspectorOnFolder === true;
                        const itemsByPath = this.getActiveItemsByPathMap();
                        const folderOnlySelection = !inspectorOnFolder && selectedPaths.length > 0
                            && selectedPaths.every((p) => itemsByPath.get(p)?.kind === 'folder');
                        const hasSelection = selectedPaths.length > 0 && !folderOnlySelection;
                        if (this.inspectorModeValue === 'on_select' && !hasSelection) {
                            this.inspectorTarget.hidden = true;
                            this.inspectorTarget.classList.add('liveux-fm-hidden');
                            return;
                        }

                        if (this.isInspectorBreakpointHidden()) {
                            return;
                        }

                        // Avoid importing inspector_module.js + ui_icons_module.js (21.9 KB min) on startup
                        // in `inspectorMode === 'always'` solely to paint the 2-line empty placeholder.
                        if (!hasSelection) {
                            this.inspectorTarget.innerHTML = `<div class="liveux-fm-section-label">${this.escapeHtml(this.t('inspector.title'))}</div><div class="liveux-fm-empty" style="padding:24px 8px;font-size:0.78rem;">${this.escapeHtml(this.t('inspector.empty'))}</div>`;
                            return;
                        }

                        const mod = await this._tryLoad('loadInspectorModule', true);
                        if (!mod || renderToken !== this._inspectorRenderToken || this.isDisconnected || this.isInspectorBreakpointHidden()) {
                            return;
                        }
                        if (this.inspectorModeValue === 'on_select') {
                            this.inspectorTarget.hidden = false;
                            this.inspectorTarget.classList.remove('liveux-fm-hidden');
                        }
                        mod.renderInspectorPanel(this, selectedPaths, activeItem);
                    }

                    bulkMove() {
                        const entries = Array.from(this.selectedMap.values());
                        if (entries.length === 0) {
                            return;
                        }
                        const paths = entries.map((e) => e.path);
                        const hasFolder = entries.some((e) => e.kind === 'folder');
                        this.openMoveModal(paths, `${paths.length}`, hasFolder);
                    }

                    bulkDelete() {
                        const entries = Array.from(this.selectedMap.values());
                        if (entries.length > 0) {
                            const paths = entries.map((e) => e.path);
                            this.openDeleteModal(paths, entries[0]?.name || paths[0]);
                        }
                    }

                    downloadZip() {
                        return this._callLazy('loadClipboardBulkModule', 'downloadZip');
                    }

                    onFileInputChange(event) {
                        const files = Array.from(event.target.files || []);
                        if (files.length > 0) {
                            const target = typeof this.uploadTargetDir === 'string' ? this.uploadTargetDir : this.pathValue;
                            const targetVol = typeof this.uploadTargetVolume === 'string'
                                ? this.uploadTargetVolume
                                : this.volumeValue;
                            if (!this.isModalOpen()) {
                                this.uploadTargetDir = null;
                                this.uploadTargetVolume = null;
                            }
                            this.enqueueFiles(files, target, targetVol);
                            event.target.value = '';
                        }
                    }

                    isExternalFileDrag(event) {
                        if (this.dragging || this.trashMode) {
                            return false;
                        }
                        const caps = this.getCapabilities();
                        if (!caps.upload || caps.allowDropzoneUpload === false) {
                            return false;
                        }
                        const types = event.dataTransfer?.types;
                        if (!types) {
                            return false;
                        }
                        if (typeof types.includes === 'function') {
                            return types.includes('Files');
                        }
                        if (typeof types.contains === 'function') {
                            return types.contains('Files');
                        }
                        return Array.from(types).includes('Files');
                    }

                    showDropOverlay(targetDir = this.pathValue, targetVolume = this.volumeValue) {
                        if (!this.hasDropOverlayTarget) {
                            return;
                        }
                        const volName = typeof targetVolume === 'string' ? targetVolume : this.volumeValue;
                        const overlayKey = `${volName || ''}::${targetDir || ''}`;
                        this._toggleExtDragWin(true);
                        if (this._activeDropOverlayKey === overlayKey && !this.dropOverlayTarget.hidden) {
                            return;
                        }
                        this._activeDropOverlayKey = overlayKey;
                        const volLabel = volName === this.volumeValue ? (this.volumeLabelValue || volName) : volName;
                        const label = targetDir
                            ? (volName && volName !== this.volumeValue ? `${volLabel}: /${targetDir}` : `/${targetDir}`)
                            : `/ (${volLabel})`;
                        if (this.hasDropOverlayPathTarget) {
                            this.dropOverlayPathTarget.textContent = this.t('dropzone.target', { path: label });
                        }
                        this._setOverlayVisible(this.dropOverlayTarget, true, () => this._activeDropOverlayKey === overlayKey);
                    }

                    _setOverlayVisible(el, visible, stillWanted) {
                        // Overlay bars live in browser-overlays.css: never un-hide them before that sheet applies (FOUC).
                        const reveal = () => {
                            el.hidden = false;
                            el.classList.remove('liveux-fm-hidden');
                        };
                        if (!visible) {
                            el.hidden = true;
                            el.classList.add('liveux-fm-hidden');
                            return;
                        }
                        this.ensureOverlayCssLoaded();
                        const pending = typeof window !== 'undefined' ? window.__liveuxFmOverlayCssPromise : null;
                        if (!pending) {
                            reveal();
                            return;
                        }
                        pending.then(() => {
                            if (!this.isDisconnected && stillWanted()) {
                                reveal();
                            }
                        });
                    }

                    _toggleExtDragWin(attach) {
                        if (typeof window === 'undefined') {
                            return;
                        }
                        if (attach) {
                            if (this._boundExternalDragCleanup || typeof window.addEventListener !== 'function') {
                                return;
                            }
                            this._boundExternalDragCleanup = () => this.hideDropOverlay();
                            for (const ev of ['dragend', 'drop', 'blur']) {
                                window.addEventListener(ev, this._boundExternalDragCleanup, { once: true });
                            }
                            return;
                        }
                        if (!this._boundExternalDragCleanup) {
                            return;
                        }
                        if (typeof window.removeEventListener === 'function') {
                            for (const ev of ['dragend', 'drop', 'blur']) {
                                window.removeEventListener(ev, this._boundExternalDragCleanup);
                            }
                        }
                        this._boundExternalDragCleanup = null;
                    }

                    hideDropOverlay() {
                        this.externalDragDepth = 0;
                        this._activeDropOverlayKey = null;
                        this._isExternalFileDragActive = false;
                        this._toggleExtDragWin(false);
                        if (this.hasDropOverlayTarget) {
                            this.dropOverlayTarget.classList.add('liveux-fm-hidden');
                            this.dropOverlayTarget.hidden = true;
                        }
                        if (this.hasContentAreaTarget) {
                            this.contentAreaTarget.classList.remove('liveux-fm-drop-target');
                        }
                    }

                    onDropZoneDragEnter(event) {
                        if (!this.isExternalFileDrag(event)) {
                            return;
                        }
                        this._isExternalFileDragActive = true;
                        this._toggleExtDragWin(true);
                        event.preventDefault();
                        this.externalDragDepth += 1;
                        this.showDropOverlay(this.pathValue);
                        void this.loadDragDropModule().catch(() => {});
                    }

                    onDropZoneDragOver(event) {
                        const folderCard = event.target?.closest?.('[data-fm-folder-card]');
                        if (folderCard && this.hasContentAreaTarget && this.contentAreaTarget.contains(folderCard)) {
                            return;
                        }
                        const isExternal = (this._isExternalFileDragActive && !this.dragging && !this.trashMode)
                            || this.isExternalFileDrag(event);
                        if (!isExternal) {
                            return;
                        }
                        event.preventDefault();
                        if (event.dataTransfer) {
                            event.dataTransfer.dropEffect = 'copy';
                        }
                        this.showDropOverlay(this.pathValue);
                    }

                    onDropZoneDragLeave() {
                        if (this.externalDragDepth <= 0) {
                            return;
                        }
                        this.externalDragDepth = Math.max(0, this.externalDragDepth - 1);
                        if (this.externalDragDepth === 0) {
                            this.hideDropOverlay();
                        }
                    }

                    onDropZoneDrop(event) {
                        const folderCard = event.target?.closest?.('[data-fm-folder-card]');
                        if (folderCard && this.hasContentAreaTarget && this.contentAreaTarget.contains(folderCard)) {
                            return;
                        }
                        const shouldHandle = this.isExternalFileDrag(event);
                        this.hideDropOverlay();
                        if (!shouldHandle) {
                            return;
                        }
                        event.preventDefault();
                        this.handleDataTransferDrop(event.dataTransfer, this.pathValue);
                    }

                    _abortDisconnectedUploadJobs(jobs) {
                        const presignAbortUrl = this._getApiUrl?.('presignAbortUrlValue') ?? this.presignAbortUrlValue;
                        const actionUrl = this._getApiUrl?.('actionUrlValue') ?? this.actionUrlValue;
                        const csrf = typeof this.csrfHeaders === 'function' ? this.csrfHeaders() : {};
                        for (const job of jobs) {
                            const shouldCleanupServer = !job.directUpload
                                && job.totalChunks > 1
                                && !job.preFlightError
                                && (job.chunkIndex > 0 || job.status === 'uploading' || job.status === 'paused' || Boolean(job.error));
                            job.cancelled = true;
                            job.paused = false;
                            job.status = 'cancelled';
                            this._abortUploadJob(job);
                            if (typeof fetch !== 'function') {
                                continue;
                            }
                            const directToken = job.directMultipart?.completionToken || job.directSingle?.completionToken;
                            if (directToken && presignAbortUrl && this.isSafeHttpOrPathUrl(presignAbortUrl)) {
                                fetch(presignAbortUrl, {
                                    method: 'POST',
                                    keepalive: true,
                                    headers: { 'Content-Type': 'application/json', ...csrf },
                                    body: JSON.stringify({
                                        profile: typeof job.profile === 'string' ? job.profile : (this.profileValue || ''),
                                        volume: typeof job.volume === 'string' ? job.volume : (this.volumeValue || ''),
                                        completionToken: directToken,
                                    }),
                                }).catch(() => {});
                            }
                            if (shouldCleanupServer && actionUrl) {
                                const payload = {
                                    action: 'abortUpload',
                                    profile: typeof job.profile === 'string' ? job.profile : (this.profileValue || ''),
                                    volume: typeof job.volume === 'string' ? job.volume : (this.volumeValue || ''),
                                    uploadId: job.id,
                                    locale: typeof job.locale === 'string' ? job.locale : (this.localeValue || ''),
                                };
                                if (job.targetDir) {
                                    payload.path = job.targetDir;
                                }
                                fetch(actionUrl, {
                                    method: 'POST',
                                    keepalive: true,
                                    headers: { 'Content-Type': 'application/json', ...csrf },
                                    body: JSON.stringify(payload),
                                }).catch(() => {});
                            }
                        }
                    }

    async handleDataTransferDrop(dataTransfer, baseTargetDir, targetVolume = this.volumeValue) {
                        if (!dataTransfer) {
                            return;
                        }
                        // Capture DataTransfer entries/files synchronously before any async import clears them.
                        const snapshot = this.snapshotDataTransfer(dataTransfer);
                        const mod = await this._tryLoad('loadDragDropModule');
                        if (!mod || this.isDisconnected) {
                            return;
                        }
                        return mod.handleDataTransferSnapshot(this, snapshot, baseTargetDir, targetVolume);
                    }

                    checkClientImageConstraints(file) {
                        return this._callMod('_uploadModalModule', 'loadUploadModalModule', 'checkClientImageConstraints', file);
                    }

                    clampUnit(val) {
                        const n = Number(val);
                        return Number.isFinite(n) ? Math.min(1, Math.max(0, n)) : 0.5;
                    }

                    getEffectiveMaxUploadForVolume(volumeName, isDirectUpload = false) {
                        const directCfg = this.getDirectUpload();
                        const volKey = typeof volumeName === 'string' ? volumeName : (this.volumeValue || '');
                        const volOverride = directCfg.volumeMaxSizes && Object.prototype.hasOwnProperty.call(directCfg.volumeMaxSizes, volKey)
                            ? directCfg.volumeMaxSizes[volKey]
                            : null;
                        if (volOverride && Number(volOverride.bytes) > 0) {
                            return {
                                bytes: Number(volOverride.bytes),
                                label: volOverride.label || this.formatBytes(Number(volOverride.bytes)),
                            };
                        }
                        if (isDirectUpload) {
                            const bytes = Number(directCfg.maxSize || this.uploadMaxSizeValue || 0);
                            return {
                                bytes,
                                label: bytes > 0 ? this.formatBytes(bytes) : '',
                            };
                        }
                        const bytes = Number(this.uploadMaxSizeValue || 0);
                        return {
                            bytes,
                            label: this.uploadMaxSizeLabelValue || (bytes > 0 ? this.formatBytes(bytes) : ''),
                        };
                    }

                    async enqueueFiles(files, targetDir, targetVolume = this.volumeValue, options = {}) {
                        if (this.isDisconnected) {
                            return;
                        }
                        const mod = await this._tryLoad('loadUploadEngine');
                        if (!mod || this.isDisconnected) {
                            return;
                        }
                        return mod.enqueueFiles(this, files, targetDir, targetVolume, options);
                    }

                    // Upload jobs only exist once upload_engine_module.js is loaded: orchestration lives there.
                    pumpUploadQueue() {
                        if (!this.isDisconnected && this._uploadEngineModule) {
                            this._uploadEngineModule.pumpUploadQueue(this);
                        }
                    }

                    _abortUploadJob(job) {
                        this._uploadEngineModule?.abortUploadJob(job);
                    }

                    pauseUploadJob(jobId, deferRender = false) { return this._callMod('_uploadEngineModule', 'loadUploadEngine', 'pauseUploadJob', jobId, deferRender); }
                    resumeUploadJob(jobId) { return this._callMod('_uploadEngineModule', 'loadUploadEngine', 'resumeUploadJob', jobId); }
                    cancelUploadJob(jobId) { return this._callMod('_uploadEngineModule', 'loadUploadEngine', 'cancelUploadJob', jobId); }
                    pauseAllUploads() { return this._callMod('_uploadEngineModule', 'loadUploadEngine', 'pauseAllUploads'); }
                    cancelAllUploads() { return this._callMod('_uploadEngineModule', 'loadUploadEngine', 'cancelAllUploads'); }
                    confirmCancelUploadJob(jobId) { return this._callMod('_uploadModalModule', 'loadUploadModalModule', 'confirmCancelUploadJob', jobId); }
                    confirmCancelAllUploads() { return this._callMod('_uploadModalModule', 'loadUploadModalModule', 'confirmCancelAllUploads'); }

                    shouldUseDirectUpload(file, volumeName = this.volumeValue) {
                        return this._uploadEngineModule
                            ? this._uploadEngineModule.shouldUseDirectUpload(this, file, volumeName)
                            : false;
                    }

                    isSafePresignedUploadUrl(rawUrl) {
                        return this._uploadEngineModule
                            ? this._uploadEngineModule.isSafePresignedUploadUrl(rawUrl)
                            : false;
                    }

                    loadUploadEngine() {
                        return this._loadLazy('_uploadEnginePromise', () => import('../js/upload_engine_module.js'), '_uploadEngineModule');
                    }

                    processUploadJob(job) {
                        return this._callMod('_uploadEngineModule', 'loadUploadEngine', 'processUploadJob', job);
                    }

                    maybeFlushPostUploadRefresh() {
                        if (this.isDisconnected || this.activeUploads > 0 || !this.needsPostUploadRefresh) {
                            return Promise.resolve();
                        }
                        return this._callMod('_uploadEngineModule', 'loadUploadEngine', 'maybeFlushPostUploadRefresh');
                    }

                    renderUploadQueue() {
                        if (this._uploadModalModule) {
                            this._uploadModalModule.renderUploadQueue(this);
                            return;
                        }
                        // Nothing can be rendered before upload_modal_module.js loads, so an empty queue needs no reset.
                        if (this.uploadJobs.length === 0 || this._uploadQueueRenderPending) {
                            return;
                        }
                        this._uploadQueueRenderPending = true;
                        return this.loadUploadModalModule().then((mod) => {
                            this._uploadQueueRenderPending = false;
                            if (!this.isDisconnected) {
                                mod.renderUploadQueue(this);
                            }
                        }).catch(() => {
                            this._uploadQueueRenderPending = false;
                        });
                    }

                    getSelectedPathSet() {
                        return this.selectedMap instanceof Map ? new Set(this.selectedMap.keys()) : new Set();
                    }

                    onItemDragStart(event) {
                        if (this.getCapabilities().allowDragMove === false) {
                            event.preventDefault();
                            return;
                        }
                        const el = event.currentTarget;
                        const draggedPath = el.dataset.path || '';
                        const selectedSet = this.getSelectedPathSet();
                        const paths = (draggedPath && selectedSet.size > 1 && selectedSet.has(draggedPath))
                            ? Array.from(selectedSet)
                            : (draggedPath ? [draggedPath] : []);
                        const activeMap = this.getActiveItemsByPathMap();
                        const hasFolder = paths.some((p) => {
                            const item = activeMap?.get?.(p) || this.selectedMap?.get?.(p);
                            return item ? item.kind !== 'file' : el.dataset.ctxKind === 'folder';
                        });
                        const payload = { path: draggedPath, name: el.dataset.name || '', paths, hasFolder, token: this.dragInstanceToken };
                        this.dragging = payload;
                        el.style.opacity = '0.5';
                        if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
                            const detach = () => {
                                el.style.opacity = '';
                                document.removeEventListener('dragend', finishDrag);
                                document.removeEventListener('drop', finishDrag);
                            };
                            const finishDrag = () => {
                                this.dragging = this.activeDragCleanup = null;
                                this.hideDropOverlay();
                                detach();
                                this.element?.querySelectorAll?.('.liveux-fm-drop-target')?.forEach((n) => n.classList.remove('liveux-fm-drop-target'));
                            };
                            this.registerDragCleanup(detach);
                            document.addEventListener('dragend', finishDrag);
                            document.addEventListener('drop', finishDrag);
                        }
                        if (event.dataTransfer) {
                            event.dataTransfer.effectAllowed = 'copyMove';
                            event.dataTransfer.setData('text/plain', paths.join('\n'));
                            event.dataTransfer.setData('application/x-liveux-fm', JSON.stringify(payload));
                        }
                        void this.loadDragDropModule().catch(() => {});
                    }

                    onItemDragEnd(event) {
                        if (event?.currentTarget) {
                            event.currentTarget.style.opacity = '';
                        }
                        this.dragging = null;
                        this.runActiveDragCleanup();
                        this.hideDropOverlay();
                        this.element?.querySelectorAll?.('.liveux-fm-drop-target')?.forEach((n) => n.classList.remove('liveux-fm-drop-target'));
                    }

                    onFolderDragOver(event) {
                        if (this.trashMode) {
                            return;
                        }
                        if (!this.dragging && this.getCapabilities().allowDropzoneUpload === false) {
                            return;
                        }
                        const isExternal = !this.dragging
                            && (this._isExternalFileDragActive || this.isExternalFileDrag(event));
                        if (!this.dragging && !isExternal) {
                            return;
                        }
                        const targetFolder = event.currentTarget.dataset.folderPath ?? event.currentTarget.dataset.path ?? '';
                        const targetVol = typeof event.currentTarget.dataset.volume === 'string' ? event.currentTarget.dataset.volume : this.volumeValue;
                        if (this.dragging) {
                            const caps = this.getCapabilities();
                            const isCopyDrag = Boolean((event.ctrlKey || event.altKey) && caps.copy !== false);
                            const canTransfer = isCopyDrag ? caps.copy !== false : caps.move !== false;
                            const draggedPaths = Array.isArray(this.dragging.paths) && this.dragging.paths.length > 0
                                ? this.dragging.paths
                                : (this.dragging.path ? [this.dragging.path] : []);
                            const sameVol = targetVol === this.volumeValue;
                            const hasValidPath = draggedPaths.some((p) => {
                                if (!p) {
                                    return false;
                                }
                                if (sameVol && (p === targetFolder || targetFolder.startsWith(`${p}/`))) {
                                    return false;
                                }
                                if (!isCopyDrag && sameVol) {
                                    const parent = p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
                                    if (parent === targetFolder) {
                                        return false;
                                    }
                                }
                                return true;
                            });
                            if (!canTransfer || !hasValidPath) {
                                event.preventDefault();
                                event.stopPropagation();
                                if (event.dataTransfer) {
                                    event.dataTransfer.dropEffect = 'none';
                                }
                                event.currentTarget.classList.remove('liveux-fm-drop-target');
                                return;
                            }
                        }
                        event.preventDefault();
                        event.stopPropagation();
                        if (event.dataTransfer) {
                            event.dataTransfer.dropEffect = !this.dragging || ((event.ctrlKey || event.altKey) && this.getCapabilities().copy !== false) ? 'copy' : 'move';
                        }
                        event.currentTarget.classList.add('liveux-fm-drop-target');
                        if (isExternal) {
                            this.showDropOverlay(
                                event.currentTarget.dataset.folderPath ?? event.currentTarget.dataset.path ?? this.pathValue,
                                targetVol,
                            );
                        }
                    }

                    onFolderDragLeave(event) {
                        if (!event.currentTarget.contains(event.relatedTarget)) {
                            event.currentTarget.classList.remove('liveux-fm-drop-target');
                            if (!this.dragging) {
                                if (this.externalDragDepth > 0) {
                                    this.showDropOverlay(this.pathValue, this.volumeValue);
                                } else {
                                    this.hideDropOverlay();
                                }
                            }
                        }
                    }

    async onFolderDrop(event) {
                        event.preventDefault();
                        event.stopPropagation();
                        event.currentTarget.classList.remove('liveux-fm-drop-target');
                        this.hideDropOverlay();

                        if (this.trashMode) {
                            return;
                        }
                        if (!this.dragging && this.getCapabilities().allowDropzoneUpload === false) {
                            return;
                        }

                        // Capture event & DataTransfer fields synchronously before awaiting lazy module.
                        const startNav = this.navToken || 0;
                        const dropCtx = {
                            targetDir: event.currentTarget.dataset.folderPath ?? event.currentTarget.dataset.path ?? '',
                            targetVolume: typeof event.currentTarget.dataset.volume === 'string' ? event.currentTarget.dataset.volume : null,
                            sourceVolume: this.volumeValue,
                            ctrlKey: Boolean(event.ctrlKey),
                            altKey: Boolean(event.altKey),
                            dragItem: this.dragging ? { ...this.dragging } : null,
                            snapshot: this.snapshotDataTransfer(event.dataTransfer),
                        };
                        const isInternalDrag = Boolean(dropCtx.dragItem || dropCtx.snapshot?.rawDragPayload);
                        const modalToken = isInternalDrag ? (this._modalOpenToken = (this._modalOpenToken || 0) + 1) : null;
                        const mod = await this._tryLoad('loadDragDropModule');
                        const hostDialog = this.element?.closest?.('dialog');
                        if (
                            !mod
                            || this.isDisconnected
                            || this.trashMode
                            || (this.navToken || 0) !== startNav
                            || (isInternalDrag && (this._modalOpenToken || 0) !== modalToken)
                            || (hostDialog && !hostDialog.open)
                        ) {
                            this.dragging = null;
                            return;
                        }
                        return mod.handleFolderDropSnapshot(this, dropCtx);
                    }

                    async copyTextToClipboard(text) {
                        if (this.isDisconnected) {
                            return false;
                        }
                        try {
                            const mod = await this.loadClipboardBulkModule();
                            if (this.isDisconnected) {
                                return false;
                            }
                            return await mod.copyTextToClipboard(this, text);
                        } catch (_) {
                            return false;
                        }
                    }

                    onOutsideClick(event) {
                        if (this.isContextMenuOpen() && !this.contextMenuTarget.contains(event.target)) {
                            this.hideContextMenu();
                        }
                        if (this.hasSettingsPopoverTarget && !this.settingsPopoverTarget.contains(event.target)) {
                            this.closeSettingsPopover();
                        }
                    }

                    escapeHtml(str) {
                        return escapeHtmlText(str);
                    }

                    formatBytes(bytes) {
                        const size = Number(bytes) || 0;
                        const cacheKey = `${this.localeValue || ''}|${size}`;
                        if (this._formatBytesCache?.has(cacheKey)) {
                            return this._formatBytesCache.get(cacheKey);
                        }
                        const fmtDec = (val, decimals) => {
                            if (decimals <= 0) {
                                return this.formatNumber(val);
                            }
                            const fmt = this.getNumberFormatter(decimals);
                            return fmt ? fmt.format(val) : val.toFixed(decimals);
                        };
                        let formatted;
                        if (size >= 1073741824) {
                            formatted = `${fmtDec(size / 1073741824, 2)} ${this.unitLabel('units.gb', 'GB')}`;
                        } else if (size >= 1048576) {
                            formatted = `${fmtDec(size / 1048576, 2)} ${this.unitLabel('units.mb', 'MB')}`;
                        } else if (size >= 1024) {
                            formatted = `${fmtDec(size / 1024, 1)} ${this.unitLabel('units.kb', 'KB')}`;
                        } else {
                            formatted = `${fmtDec(size, 0)} ${this.unitLabel('units.b', 'B')}`;
                        }
                        return this._cacheSet('_formatBytesCache', cacheKey, formatted);
                    }

                    formatDate(timestamp) {
                        const raw = Number(timestamp);
                        if (!Number.isFinite(raw) || raw <= 0) {
                            return '—';
                        }
                        const ms = raw > 1e12 ? raw : raw * 1000;
                        const minuteBucket = Math.floor(ms / 60000);
                        const cacheKey = `${this.localeValue || ''}|${minuteBucket}`;
                        if (this._formatDateCache?.has(cacheKey)) {
                            return this._formatDateCache.get(cacheKey);
                        }
                        const date = new Date(ms);
                        if (Number.isNaN(date.getTime())) {
                            return '—';
                        }
                        let formatted = null;
                        const fmt = this.getDateTimeFormatter('short', 'short', true);
                        if (fmt) {
                            try {
                                formatted = fmt.format(date);
                            } catch (_) { }
                        }
                        if (!formatted) {
                            const pad = (n) => String(n).padStart(2, '0');
                            formatted = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
                        }
                        return this._cacheSet('_formatDateCache', cacheKey, formatted);
                    }

                    sanitizeHexColor(val) {
                        const s = String(val ?? '').trim();
                        return /^#[0-9a-f]{6}$/i.test(s) ? s : '';
                    }

                    isSafeHttpOrPathUrl(url) {
                        return checkSafeHttpOrPathUrl(url);
                    }

                    isSafeUrl(url) {
                        return checkSafeUrl(url, this._safeUrlCache, 4096);
                    }

                    sanitizeInlineSvg(rawSvg, size = 46) {
                        const source = String(rawSvg ?? '').trim();
                        if (!source) {
                            return '';
                        }
                        if (!this.svgSanitizeCache) {
                            this.svgSanitizeCache = sharedSvgSanitizeCache;
                        }
                        const safeSize = Math.max(8, Math.min(256, parseInt(size, 10) || 46));
                        const cacheKey = `${safeSize}::${source}`;
                        if (this.svgSanitizeCache.has(cacheKey)) {
                            return this.svgSanitizeCache.get(cacheKey);
                        }

                        // Reuse already-sanitized SVG template across different sizes (14px/15px/22px/46px/56px)
                        // without re-running DOMParser + full tree walk for the exact same icon source.
                        if (this.svgSanitizeCache === sharedSvgSanitizeCache && sharedSvgTemplateCache.has(source)) {
                            const tpl = sharedSvgTemplateCache.get(source);
                            const resized = tpl.replace(/<svg\b((?:"[^"]*"|'[^']*'|[^>"'])*?)(\/?)>/i, (tag, attrs, slash) => {
                                const stripped = attrs
                                    .replace(/\s+(?:width|height)="[^"]*"/gi, '');
                                return `<svg${stripped} width="${safeSize}" height="${safeSize}"${slash}>`;
                            });
                            if (this.svgSanitizeCache.size >= 256) {
                                const oldestKey = this.svgSanitizeCache.keys().next().value;
                                if (oldestKey !== undefined) {
                                    this.svgSanitizeCache.delete(oldestKey);
                                }
                            }
                            this.svgSanitizeCache.set(cacheKey, resized);
                            return resized;
                        }

                        if (typeof DOMParser === 'undefined' || typeof XMLSerializer === 'undefined') {
                            return '';
                        }

                        try {
                            const doc = new DOMParser().parseFromString(source, 'image/svg+xml');
                            const svg = doc.documentElement;
                            const SVG_NS = 'http://www.w3.org/2000/svg';
                            if (!svg || svg.localName !== 'svg' || svg.prefix || svg.namespaceURI !== SVG_NS || doc.querySelector('parsererror')) {
                                return '';
                            }

                            // ALLOWLIST (not denylist): only plain SVG drawing elements in the SVG namespace survive.
                            // This blocks XHTML-namespaced "breakout" tags (<p>, <img>, <div> ...) that the HTML parser
                            // would hoist out of foreign content when the serialized markup is assigned via innerHTML.
                            Array.from(svg.querySelectorAll('*'))
                                .filter((el) => el.namespaceURI !== SVG_NS || !allowedTags.has(String(el.localName || '').toLowerCase()))
                                .forEach((el) => el.remove());

                            // CDATA sections, comments and processing instructions are never needed in an icon and are the
                            // classic carrier for namespace-confusion (mXSS) payloads: drop every non-element, non-text node.
                            const walker = doc.createTreeWalker(svg, 0xFFFFFFFF);
                            const strayNodes = [];
                            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                                if (node.nodeType !== 1 && node.nodeType !== 3) {
                                    strayNodes.push(node);
                                }
                            }
                            strayNodes.forEach((node) => node.parentNode && node.parentNode.removeChild(node));

                            const allNodes = [svg, ...Array.from(svg.querySelectorAll('*'))];
                            allNodes.forEach((el) => {
                                for (const attr of Array.from(el.attributes)) {
                                    const name = attr.name.toLowerCase();
                                    const localName = String(attr.localName || name.split(':').pop() || '').toLowerCase();
                                    const val = attr.value.trim();
                                    if (
                                        name.startsWith('on')
                                        || localName.startsWith('on')
                                        || name.startsWith('data-')
                                        || localName.startsWith('data-')
                                        || name === 'style'
                                        || name === 'xml:base'
                                        || localName === 'base'
                                    ) {
                                        el.removeAttribute(attr.name);
                                        continue;
                                    }
                                    if (/javascript:|vbscript:|data:text\/html/i.test(attr.value.replace(SVG_CSS_WS_RE, ''))) {
                                        el.removeAttribute(attr.name);
                                        continue;
                                    }
                                    if (SVG_CSS_PRESENTATION_ATTRS.has(name) || SVG_CSS_PRESENTATION_ATTRS.has(localName)) {
                                        if (this.hasUnsafeSvgCss(attr.value)) {
                                            el.removeAttribute(attr.name);
                                            continue;
                                        }
                                    }
                                    if (SVG_URI_ATTRS.has(name) || SVG_URI_ATTRS.has(localName)) {
                                        if (name === 'srcdoc' || localName === 'srcdoc' || !SVG_SAFE_HASH_REF_RE.test(val)) {
                                            el.removeAttribute(attr.name);
                                        }
                                    }
                                }
                            });

                            svg.setAttribute('width', String(safeSize));
                            svg.setAttribute('height', String(safeSize));
                            const clean = new XMLSerializer().serializeToString(svg);
                            if (this.svgSanitizeCache === sharedSvgSanitizeCache) {
                                if (sharedSvgTemplateCache.size >= 128) {
                                    const oldestTplKey = sharedSvgTemplateCache.keys().next().value;
                                    if (oldestTplKey !== undefined) {
                                        sharedSvgTemplateCache.delete(oldestTplKey);
                                    }
                                }
                                sharedSvgTemplateCache.set(source, clean);
                            }
                            if (this.svgSanitizeCache) {
                                if (this.svgSanitizeCache.size >= 256) {
                                    const oldestKey = this.svgSanitizeCache.keys().next().value;
                                    if (oldestKey !== undefined) {
                                        this.svgSanitizeCache.delete(oldestKey);
                                    }
                                }
                                this.svgSanitizeCache.set(cacheKey, clean);
                            }
                            return clean;
                        } catch (_) {
                            return '';
                        }
                    }

                    hasUnsafeSvgCss(rawCss) {
                        return checkUnsafeCssValue(rawCss);
                    }

                    escapeAttr(str) {
                        return escapeHtmlText(str);
                    }
                }
