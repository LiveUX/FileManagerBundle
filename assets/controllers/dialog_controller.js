import { Controller } from '@hotwired/stimulus';
import { ensureFileManagerGlobal } from '../js/file_manager_api.js';
import { isSafeSameOriginPath as checkSafeSameOriginPath, isRtlLocale as checkRtlLocale, resolveBcp47Locale as canonicalBcp47Locale, ensureLazyThemeCss, waitForStylesheetLink } from '../js/url_guard_module.js';

const ALLOWED_MODES = new Set(['modal', 'offcanvas']);
const ALLOWED_POSITIONS = new Set(['start', 'end', 'top', 'bottom']);
const ALLOWED_MOBILE_MODES = new Set(['auto', 'fullscreen', 'sheet']);
const EXTRA_BUILTIN_ICON_SETS = new Set(['windows11', 'macos', 'linux', 'minimal', 'vscode']);

/**
 * Native HTML5 <dialog> Top Layer host controller (Lazy-Loaded).
 * Zero overhead on page load — fetches the browser UI only on first open().
 */
export default class extends Controller {
    static targets = ['dialog', 'body'];
    static values = {
        frameUrl: String,
        profile: { type: String, default: 'default' },
        errorMessage: { type: String, default: 'Failed to load File Manager.' },
        closeLabel: { type: String, default: 'Close' },
        loadingLabel: { type: String, default: 'Loading preview…' },
        zIndex: { type: Number, default: 1050 },
    };

    connect() {
        ensureFileManagerGlobal();
        this.pendingResolve = null;
        this.loadedKey = null;
        this.fetchController = null;
        this.isDisconnected = false;
        this.backdropMouseDown = false;
        this.previousActiveElement = null;
        this.initialDialogDir = this.hasDialogTarget !== false && this.dialogTarget
            ? (this.dialogTarget.getAttribute?.('dir') || this.dialogTarget.dir || '')
            : '';
        this.initialDialogLang = this.hasDialogTarget !== false && this.dialogTarget
            ? (this.dialogTarget.getAttribute?.('lang') || this.dialogTarget.lang || '')
            : '';
        const safeZ = Math.max(1, Number(this.zIndexValue) || 1050);
        if (this.element?.style && typeof this.element.style.setProperty === 'function') {
            this.element.style.setProperty('--liveux-fm-z-base', String(safeZ));
        }
        this.boundOpen = this.handleGlobalOpen.bind(this);
        this.boundSelected = this.handleSelected.bind(this);
        this.boundBeforeCache = this.handleBeforeCache.bind(this);
        window.addEventListener('liveux:file-manager:open', this.boundOpen);
        this.element.addEventListener('liveux:file-manager:selected', this.boundSelected);
        if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
            document.addEventListener('turbo:before-cache', this.boundBeforeCache);
        }
        if (typeof CustomEvent === 'function' && typeof window.dispatchEvent === 'function') {
            window.dispatchEvent(new CustomEvent('liveux:file-manager:dialog-ready'));
        }
    }

    disconnect() {
        this.isDisconnected = true;
        this._openToken = (this._openToken || 0) + 1;
        this.previousActiveElement = null;
        if (this.hasDialogTarget !== false && this.dialogTarget?.open && typeof this.dialogTarget.close === 'function') {
            try { this.dialogTarget.close(); } catch (_) { }
        }
        this.syncScrollLock(false);
        if (this.fetchController) {
            this.fetchController.abort();
            this.fetchController = null;
        }
        if (this.pendingResolve) {
            this.pendingResolve([]);
            this.pendingResolve = null;
        }
        window.removeEventListener('liveux:file-manager:open', this.boundOpen);
        this.element.removeEventListener('liveux:file-manager:selected', this.boundSelected);
        if (this.boundBeforeCache && typeof document !== 'undefined' && typeof document.removeEventListener === 'function') {
            document.removeEventListener('turbo:before-cache', this.boundBeforeCache);
        }
    }

    handleBeforeCache() {
        this._openToken = (this._openToken || 0) + 1;
        if (this.fetchController) {
            try { this.fetchController.abort(); } catch (_) {}
            this.fetchController = null;
        }
        if (this.pendingResolve) {
            this.pendingResolve([]);
            this.pendingResolve = null;
        }
        this.previousActiveElement = null;
        this.loadedKey = null;
        this.loadedShellKey = null;
        if (this.hasDialogTarget !== false && this.dialogTarget) {
            if (this.dialogTarget.open && typeof this.dialogTarget.close === 'function') {
                try { this.dialogTarget.close(); } catch (_) {}
            }
            this.dialogTarget.removeAttribute?.('open');
            this.dialogTarget.removeAttribute?.('data-fullscreen');
            this.dialogTarget.removeAttribute?.('data-fm-color-scheme');
        }
        if (this.hasBodyTarget !== false && this.bodyTarget) {
            if (typeof this.bodyTarget.replaceChildren === 'function') {
                this.bodyTarget.replaceChildren();
            } else {
                this.bodyTarget.innerHTML = '';
            }
        }
        this.syncScrollLock(false);
    }

    onDialogFocusIn(event) {
        event?.stopPropagation?.();
    }

    onDialogKeydown(event) {
        if (event?.key === 'Escape') {
            event.stopPropagation?.();
        }
    }

    isBrowserCssLoaded() {
        if (typeof document === 'undefined') {
            return true;
        }
        // Check mounted <link> tags FIRST to avoid forcing synchronous getComputedStyle() recalc on click.
        if (typeof document.querySelectorAll === 'function') {
            const links = document.querySelectorAll('link[rel="stylesheet"][href*="file-manager-bundle/styles/"]');
            let hasSplitBundleCss = false;
            for (const link of links) {
                const href = String(link.getAttribute?.('href') || link.href || '');
                if (href.includes('file-manager-bundle/styles/core') || (href.includes('file-manager-bundle/styles/browser') && !href.includes('browser-overlays'))) {
                    return true;
                }
                hasSplitBundleCss = true;
            }
            if (hasSplitBundleCss) {
                return false;
            }
        } else if (typeof document.querySelector === 'function') {
            if (document.querySelector('link[rel="stylesheet"][href*="file-manager-bundle/styles/core"], link[rel="stylesheet"][href*="file-manager-bundle/styles/browser"]:not([href*="browser-overlays"])')) {
                return true;
            }
            if (document.querySelector('link[rel="stylesheet"][href*="file-manager-bundle/styles/"]')) {
                return false;
            }
        }
        try {
            if (typeof window !== 'undefined' && typeof window.getComputedStyle === 'function' && document.documentElement) {
                const cs = window.getComputedStyle(document.documentElement);
                if (cs.getPropertyValue('--liveux-fm-browser-css').trim() === '1' || cs.getPropertyValue('--liveux-fm-core-css').trim() === '1') {
                    return true;
                }
            }
        } catch (_) {}
        return false;
    }

    loadRuntimeModule() {
        if (this._runtimeModule) {
            return Promise.resolve(this._runtimeModule);
        }
        if (!this._runtimeModulePromise) {
            this._runtimeModulePromise = import('../js/dialog_runtime_module.js').then((mod) => {
                this._runtimeModule = mod;
                return mod;
            }).catch((err) => {
                this._runtimeModulePromise = null;
                throw err;
            });
        }
        return this._runtimeModulePromise;
    }

    syncScrollLock(locked) {
        if (typeof document === 'undefined' || !document.documentElement?.classList) {
            return;
        }
        if (locked) {
            document.documentElement.classList.add('liveux-fm-scroll-lock');
            return;
        }
        const stillOpen = typeof document.querySelector === 'function'
            ? document.querySelector('dialog.liveux-fm-dialog[open]')
            : null;
        if (!stillOpen) {
            document.documentElement.classList.remove('liveux-fm-scroll-lock');
        }
    }

    async handleGlobalOpen(event) {
        if (event?.defaultPrevented) {
            return;
        }
        if (typeof event?.preventDefault === 'function') {
            event.preventDefault();
        }

        if (this.pendingResolve) {
            this.pendingResolve([]);
            this.pendingResolve = null;
        }

        const detail = event?.detail || {};
        this.pendingResolve = typeof detail.resolve === 'function' ? detail.resolve : null;

        const rawMode = String(detail.mode || 'modal');
        const rawPos = String(detail.position || 'end');
        const rawMobileMode = String(detail.mobileMode || '').trim().toLowerCase();
        const mode = ALLOWED_MODES.has(rawMode) ? rawMode : 'modal';
        const position = ALLOWED_POSITIONS.has(rawPos) ? rawPos : 'end';
        const explicitMobileMode = ALLOWED_MOBILE_MODES.has(rawMobileMode) ? rawMobileMode : '';
        const profile = String(detail.profile || this.profileValue || 'default');
        const volume = String(detail.volume || '');
        const path = String(detail.path || '');
        const multiple = Boolean(detail.multiple);
        const iconSet = String(detail.iconSet || '');
        const locale = String(detail.locale || '');
        const theme = String(detail.theme || '');
        const type = this.resolveTypeFilter(detail.type, detail.filetype);

        if (this.hasDialogTarget === false || !this.dialogTarget) {
            if (this.pendingResolve) {
                const resolve = this.pendingResolve;
                this.pendingResolve = null;
                resolve([]);
            }
            return;
        }
        const browserCssAlreadyLoaded = this._browserCssPrewarmed ? true : this.isBrowserCssLoaded();
        const openToken = (this._openToken = (this._openToken || 0) + 1);
        const dialog = this.dialogTarget;
        this._closeHandled = false;
        if (!dialog.open && typeof document !== 'undefined' && document.activeElement && !dialog.contains?.(document.activeElement)) {
            this.previousActiveElement = document.activeElement;
        }
        dialog.removeAttribute('data-fullscreen');
        dialog.setAttribute('data-mode', mode);
        dialog.setAttribute('data-position', position);
        dialog.setAttribute('data-mobile-mode', explicitMobileMode || 'auto');
        this.applyDialogLocale(locale);

        if (dialog.open && typeof dialog.matches === 'function') {
            try {
                if (!dialog.matches(':modal')) {
                    dialog.close?.();
                }
            } catch (_) {}
        }
        if (!dialog.open) {
            try {
                dialog.showModal();
            } catch (_) {
                const r = this.pendingResolve;
                this.pendingResolve = null;
                if (typeof r === 'function') {
                    r([]);
                }
                this.syncScrollLock(false);
                return;
            }
        }
        this.syncScrollLock(true);

        if (!this.isSafeSameOriginPath(this.frameUrlValue)) {
            this.renderError(this.errorMessageValue);
            return;
        }

        const shellKey = `${profile}|${iconSet}|${locale}|${theme}`;
        const cacheKey = `${profile}|${volume}|${path}|${mode}|${multiple ? '1' : '0'}|${iconSet}|${locale}|${theme}|${type}`;
        const innerBrowser = this.hasBodyTarget !== false
            ? this.bodyTarget?.querySelector?.('[data-controller~="liveux--file-manager-bundle--browser"]')
            : null;
        const explicitVolumeMismatch = volume === '' && innerBrowser?.dataset?.explicitVolume === '1';
        const canReuseShell = Boolean(
            innerBrowser
            && !explicitVolumeMismatch
            && (this.loadedKey === cacheKey || (this.loadedShellKey === shellKey && innerBrowser.dataset?.fmHydrated === '1')),
        );
        if (canReuseShell) {
            if (this._runtimeModule) {
                this._runtimeModule.syncDialogFromInnerBrowser(dialog, innerBrowser, explicitMobileMode, locale);
            } else {
                const mod = await this.loadRuntimeModule().catch(() => null);
                if (this.isDisconnected || this._openToken !== openToken || !dialog.open) {
                    return;
                }
                mod?.syncDialogFromInnerBrowser(dialog, innerBrowser, explicitMobileMode, locale);
            }
            innerBrowser?.dispatchEvent?.(new CustomEvent('liveux:file-manager:dialog-opened', {
                detail: { profile, volume, explicitVolume: volume !== '', path, type, multiple, mode, locale },
            }));
            this.focusDialogInitial();
            return;
        }

        if (this.fetchController) {
            this.fetchController.abort();
        }
        const controller = new AbortController();
        this.fetchController = controller;
        dialog.removeAttribute?.('data-fm-color-scheme');
        this.loadedKey = null;
        this.loadedShellKey = null;
        this.renderLoading();

        let effectiveVolume = volume;
        let effectivePath = path;
        let usedRememberedLocation = false;
        const cachedProfDefaults = typeof window !== 'undefined'
            ? window.__liveuxFmSharedAssets?.profileDefaults?.[profile]
            : null;
        if (volume === '' && path === '' && profile !== '' && cachedProfDefaults?.rememberLastDir !== false) {
            try {
                const rememberedVol = String(window.localStorage?.getItem(`liveux_fm_last_vol:${profile}`) || '').trim();
                const rememberedDir = rememberedVol !== ''
                    ? String(window.localStorage?.getItem(`liveux_fm_last_dir:${profile}:${rememberedVol}`) || '').trim()
                    : '';
                if (rememberedVol !== '' && /^[a-zA-Z0-9._-]{1,64}$/.test(rememberedVol) && !rememberedDir.includes('..')) {
                    effectiveVolume = rememberedVol;
                    effectivePath = rememberedDir;
                    usedRememberedLocation = true;
                }
            } catch (_) {}
        }

        const buildDialogUrl = (reqVol, reqPath) => {
            const params = new URLSearchParams({
                profile, mode, multiple: multiple ? '1' : '0',
                volume: reqVol, path: reqPath, iconSet, locale, theme, type,
            });
            try {
                const shared = window.__liveuxFmSharedAssets;
                const profDef = shared?.profileDefaults?.[profile];
                const currentDocLang = typeof document !== 'undefined' ? String(document.documentElement?.lang || '').trim() : '';
                const docLangMatches = Boolean(locale) || (currentDocLang !== '' && Boolean(profDef) && String(profDef.docLang || '').trim() === currentDocLang);
                const effLocale = locale || (docLangMatches ? (profDef?.locale || '') : '');
                const effIconSet = iconSet || profDef?.iconSet || '';
                const i18nSharedKey = `${profile}|${effLocale}`;
                const cachedI18n = shared?.i18n?.[i18nSharedKey] || shared?.i18n?.[effLocale];
                const hasModalSafeI18n = Boolean(
                    shared?.fullI18n?.[effLocale]
                    || (cachedI18n?.['footer.hint'] && (!type || type === 'all' || (cachedI18n?.['empty.filtered'] && cachedI18n?.['actions.clear_filters'])))
                );
                if (effLocale && effIconSet && hasModalSafeI18n && shared?.iconSets?.[effIconSet]) {
                    params.set('omitShared', '1');
                }
            } catch (_) {}
            const sep = this.frameUrlValue.includes('?') ? '&' : '?';
            return `${this.frameUrlValue}${sep}${params.toString()}`;
        };

        // Start /dialog fetch, runtime module, browser_controller.js, browser.css, builtin icons, and theme CSS
        // simultaneously on tick 0 so cold dialog opens eliminate 1-2 serial RTTs.
        const fetchPromise = fetch(buildDialogUrl(effectiveVolume, effectivePath), {
            signal: controller.signal,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        const runtimePromise = this.loadRuntimeModule();
        const effIconSet = iconSet || cachedProfDefaults?.iconSet || '';
        if (EXTRA_BUILTIN_ICON_SETS.has(effIconSet) && !this._builtinIconsPrewarmed) {
            this._builtinIconsPrewarmed = true;
            import('../js/builtin_icons_module.js').catch(() => { this._builtinIconsPrewarmed = false; });
        }
        if (!this._browserModulePrewarmed) {
            this._browserModulePrewarmed = true;
            import('../controllers/browser_controller.js').catch(() => { this._browserModulePrewarmed = false; });
        }
        if (!this._browserCssPrewarmed) {
            this._browserCssPrewarmed = true;
            if (!browserCssAlreadyLoaded) {
                this._browserCssPromise = import('../styles/browser.css')
                    .then(() => waitForStylesheetLink(
                        (href) => href.includes('file-manager-bundle/styles/browser') && !href.includes('browser-overlays'),
                        180,
                    ))
                    .catch(() => {
                        this._browserCssPrewarmed = false;
                    })
                    .finally(() => {
                        this._browserCssPromise = null;
                    });
            }
        }
        const themeCssPromise = (theme && theme !== 'bootstrap5') ? ensureLazyThemeCss(theme) : null;

        try {
            const [res, mod] = await Promise.all([fetchPromise, runtimePromise]);
            await mod.completeDialogResponse(this, res, {
                dialog, controller, profile, volume, path, iconSet, locale, theme, type,
                explicitMobileMode, cacheKey, shellKey, usedRememberedLocation, effectiveVolume,
                buildDialogUrl, browserCssAlreadyLoaded, themeCssPromise,
            });
        } catch (err) {
            const wasAborted = controller.signal.aborted;
            if (!wasAborted) {
                try { controller.abort(); } catch (_) {}
            }
            if (err?.name === 'AbortError' || wasAborted || this.fetchController !== controller || this.isDisconnected || this.hasBodyTarget === false || !this.bodyTarget) {
                return;
            }
            this.renderError(err?.message || this.errorMessageValue);
        } finally {
            if (this.fetchController === controller) {
                this.fetchController = null;
            }
        }
    }

    open(options = {}) {
        return this.handleGlobalOpen({ detail: options });
    }

    resolveBcp47Locale(rawLocale) {
        return canonicalBcp47Locale(rawLocale);
    }

    isRtlLocale(rawLocale) {
        return checkRtlLocale(rawLocale);
    }

    applyDialogLocale(rawLocale) {
        if (this.hasDialogTarget === false || !this.dialogTarget) {
            return;
        }
        const dialog = this.dialogTarget;
        const trimmed = String(rawLocale || '').trim();
        const docEl = typeof document !== 'undefined' ? document.documentElement : null;
        const dir = trimmed
            ? (this.isRtlLocale(trimmed) ? 'rtl' : 'ltr')
            : (String(this.initialDialogDir || docEl?.getAttribute?.('dir') || docEl?.dir || 'ltr').toLowerCase() === 'rtl' ? 'rtl' : 'ltr');
        const bcp = this.resolveBcp47Locale(trimmed || this.initialDialogLang || docEl?.getAttribute?.('lang') || docEl?.lang || '');
        dialog.dir = dir;
        dialog.setAttribute?.('dir', dir);
        if (bcp) {
            dialog.lang = bcp;
            dialog.setAttribute?.('lang', bcp);
        }
    }

    resolveTypeFilter(rawType, rawFiletype) {
        const direct = String(rawType || '').trim().toLowerCase();
        if (['all', 'folder', 'image', 'doc', 'video'].includes(direct)) {
            return direct;
        }
        const ft = String(rawFiletype || '').trim().toLowerCase();
        if (ft === 'image') {
            return 'image';
        }
        if (ft === 'media') {
            return 'video';
        }
        return 'all';
    }

    createFallbackCloseButton() {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'liveux-fm-dialog-fallback-close';
        const label = this.closeLabelValue || 'Close';
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        btn.textContent = '✕';
        if (typeof btn.addEventListener === 'function') {
            btn.addEventListener('click', () => this.close());
        }
        return btn;
    }

    renderLoading() {
        if (this.hasBodyTarget === false || !this.bodyTarget) {
            return;
        }
        const loadingLabel = this.loadingLabelValue || 'Loading preview…';
        if (typeof document !== 'undefined' && typeof document.createElement === 'function' && typeof this.bodyTarget.appendChild === 'function') {
            this.bodyTarget.innerHTML = '';
            const wrap = document.createElement('div');
            wrap.className = 'liveux-fm-dialog-loading';
            const closeBtn = this.createFallbackCloseButton();
            const spinner = document.createElement('span');
            spinner.className = 'liveux-fm-spinner is-lg';
            spinner.setAttribute('role', 'status');
            spinner.setAttribute('aria-label', loadingLabel);
            wrap.appendChild(closeBtn);
            wrap.appendChild(spinner);
            this.bodyTarget.appendChild(wrap);
            return;
        }
        this.bodyTarget.innerHTML = '<div class="liveux-fm-dialog-loading"><span class="liveux-fm-spinner is-lg" role="status" aria-label="Loading preview…"></span></div>';
    }

    renderError(message) {
        if (this.hasBodyTarget === false || !this.bodyTarget) {
            return;
        }
        const errCard = document.createElement('div');
        errCard.className = 'liveux-fm-dialog-error';
        errCard.textContent = message || this.errorMessageValue;
        const closeBtn = this.createFallbackCloseButton();
        if (typeof errCard.appendChild === 'function') {
            errCard.appendChild(closeBtn);
        }
        this.bodyTarget.replaceChildren(errCard);
        if (typeof closeBtn.focus === 'function') {
            try {
                closeBtn.focus({ preventScroll: true });
            } catch (_) {
                closeBtn.focus();
            }
        }
    }

    isSafeSameOriginPath(url) {
        return checkSafeSameOriginPath(url);
    }

    handleSelected(event) {
        const files = event.detail?.files || [];
        const resolve = this.pendingResolve;
        this.pendingResolve = null;
        this.close();
        if (resolve) {
            resolve(files);
        }
    }

    onBackdropMouseDown(event) {
        this.backdropMouseDown = this.hasDialogTarget !== false && event.target === this.dialogTarget;
    }

    backdropClick(event) {
        const startedOnBackdrop = this.backdropMouseDown !== false;
        this.backdropMouseDown = false;
        if (startedOnBackdrop && this.hasDialogTarget !== false && event.target === this.dialogTarget) {
            this.close();
        }
    }

    onDialogCancel(event) {
        const innerBrowser = this.hasBodyTarget !== false
            ? this.bodyTarget?.querySelector?.('[data-controller~="liveux--file-manager-bundle--browser"]')
            : null;
        if (innerBrowser && typeof innerBrowser.dispatchEvent === 'function') {
            const cancelEvt = new CustomEvent('liveux:file-manager:dialog-cancel', { cancelable: true });
            const allowed = innerBrowser.dispatchEvent(cancelEvt);
            if (!allowed) {
                event.preventDefault();
            }
        }
    }

    focusDialogInitial() {
        if (this._runtimeModule) {
            this._runtimeModule.focusDialogInitial(this);
            return;
        }
        this.loadRuntimeModule().then((mod) => {
            if (!this.isDisconnected && this.hasDialogTarget !== false && this.dialogTarget?.open) {
                mod.focusDialogInitial(this);
            }
        }).catch(() => {});
    }

    onDialogClose(event = null) {
        // Native HTMLDialogElement dispatches 'close' asynchronously after dialog.close().
        // If caller code immediately reopened the dialog or close() already handled cleanup, ignore duplicates.
        if (event?.type === 'close' && (this._closeHandled || (this.hasDialogTarget !== false && this.dialogTarget && this.dialogTarget.open))) {
            return;
        }
        this._closeHandled = true;
        this._openToken = (this._openToken || 0) + 1;
        const body = this.hasBodyTarget !== false ? this.bodyTarget : null;
        const innerBrowser = body?.querySelector?.('[data-controller~="liveux--file-manager-bundle--browser"]');
        if (innerBrowser && typeof innerBrowser.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
            try {
                innerBrowser.dispatchEvent(new CustomEvent('liveux:file-manager:dialog-closed'));
            } catch (_) { }
        }
        if (body && innerBrowser?.dataset?.fmHydrated !== '1' && typeof body.querySelectorAll === 'function') {
            body.querySelectorAll('video, audio').forEach((media) => {
                try {
                    media.pause?.();
                    media.removeAttribute?.('src');
                    media.querySelectorAll?.('source')?.forEach((s) => s.removeAttribute?.('src'));
                    media.load?.();
                } catch (_) { }
            });
        }
        this.syncScrollLock(false);
        if (this.fetchController) {
            this.fetchController.abort();
            this.fetchController = null;
            this.loadedKey = null;
        }
        if (this.pendingResolve) {
            this.pendingResolve([]);
            this.pendingResolve = null;
        }
        const prev = this.previousActiveElement;
        this.previousActiveElement = null;
        if (prev && prev.isConnected !== false && typeof prev.focus === 'function') {
            try {
                prev.focus({ preventScroll: true });
            } catch (_) {
                try { prev.focus(); } catch (__) { }
            }
        }
    }

    close() {
        if (this.hasDialogTarget !== false && this.dialogTarget && this.dialogTarget.open) {
            this.dialogTarget.close();
        }
        this.onDialogClose();
    }
}
