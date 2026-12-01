import { Controller } from '@hotwired/stimulus';
import { openFileManager, ensureFileManagerGlobal } from '../js/file_manager_api.js';
import {
    SAFE_DATA_IMAGE_RE as PICKER_SAFE_DATA_IMAGE_RE,
    isSafeUrl as checkSafeUrl,
    isSafeRelativePath as checkSafeRelativePath,
    escapeHtml as escapeHtmlText,
    isCoreCssLoaded,
    ensureLazyThemeCss,
    waitForStylesheetLink,
} from '../js/url_guard_module.js';

const IMAGE_REGEX = /\.(jpe?g|png|gif|webp|avif|svg|bmp|ico)$/i;
const STRIP_CONTROL_RE = /[\u0000-\u001F\u007F-\u009F\u200B\u200E\u200F\u2028-\u202E\u2060\u2066-\u2069\uFEFF\u061C]+/g;
const QUERY_HASH_TAIL_RE = /[?#].*$/;
const PATH_SPLIT_RE = /[\\/]/;
const URL_PROTO_RE = /^https?:\/\//i;
const URL_ROOT_RE = /^\/(?![\/\\])/;
const URL_SCHEME_RE = /^[a-z][a-z0-9+.-]*:/i;
const URL_HAS_PATH_PARAM_RE = /[?&]path=/i;
const sharedSafeUrlCache = new Map();
let sharedGraphemeSegmenter = null;

function getGraphemeSegmenter() {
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
 * Stimulus controller for FileManagerPickerType (Single & Multiple Gallery)
 * supporting all 9 visual themes (including unstyled) and 5 visual variants (compact, card, dropzone, avatar, input).
 */
export default class extends Controller {
    static targets = ['input', 'singlePreview', 'fileLabel', 'clearBtn', 'galleryGrid', 'countLabel', 'dropzone'];
    static values = {
        profile: { type: String, default: 'default' },
        locale: { type: String, default: '' },
        volume: { type: String, default: '' },
        theme: { type: String, default: 'bootstrap5' },
        variant: { type: String, default: 'compact' },
        multiple: { type: Boolean, default: false },
        maxFiles: { type: Number, default: 0 },
        mode: { type: String, default: 'modal' },
        position: { type: String, default: 'end' },
        mobileMode: { type: String, default: '' },
        returnType: { type: String, default: 'url' },
        preview: { type: Boolean, default: true },
        previewUrlPrefix: { type: String, default: '' },
        thumbUrl: { type: String, default: '' },
        fileLabel: { type: String, default: 'FILE' },
        placeholder: { type: String, default: 'No file selected…' },
        buttonLabel: { type: String, default: 'Select' },
        removeLabel: { type: String, default: 'Remove' },
        movePrevLabel: { type: String, default: 'Previous' },
        moveNextLabel: { type: String, default: 'Next' },
    };

    connect() {
        ensureFileManagerGlobal();
        this.isDisconnected = false;
        this.isRendering = false;
        this.syncScheduled = false;
        this.lastSyncedSignature = null;
        this.liveRoot = null;
        this.liveComponent = null;
        this.boundSyncView = () => {
            this._lastDisabled = null;
            this.scheduleSync();
        };
        this.boundLiveConnect = (e) => {
            if (this.liveRoot && e?.target && e.target !== this.liveRoot) {
                return;
            }
            const comp = e?.detail?.component || this.liveRoot?.__component;
            this.bindLiveComponentHook(comp);
            this.scheduleSync();
        };

        this.boundFormReset = () => {
            queueMicrotask(() => {
                if (!this.isDisconnected) {
                    this.syncView(true);
                }
            });
        };
        this._boundForm = null;
        this._gallerySyncQueued = false;
        this._lastDisabled = null;
        this._galleryRaw = null;
        this._galleryParsed = null;
        this.bindFormReset(this.hasInputTarget ? this.inputTarget : null);
        this.ensureThemeCssLoaded(this.themeValue);

        this.syncView(true);
        this.attachLiveAndMorphObservers();
        this._connected = true;
    }

    themeValueChanged(val) {
        if (this._connected) {
            this.ensureThemeCssLoaded(val);
        }
    }

    ensureThemeCssLoaded(theme) {
        return ensureLazyThemeCss(theme);
    }

    bindFormReset(inputEl) {
        const nextForm = inputEl?.form || null;
        if (nextForm === this._boundForm) {
            return;
        }
        if (this._boundForm && this.boundFormReset && typeof this._boundForm.removeEventListener === 'function') {
            this._boundForm.removeEventListener('reset', this.boundFormReset);
        }
        this._boundForm = nextForm;
        if (nextForm && this.boundFormReset && typeof nextForm.addEventListener === 'function') {
            nextForm.addEventListener('reset', this.boundFormReset);
        }
    }

    disconnect() {
        this.isDisconnected = true;
        this._connected = false;
        this._gallerySyncQueued = false;
        this._lastDisabled = null;
        this._galleryRaw = null;
        this._galleryParsed = null;
        this.bindFormReset(null);
        if (this.mutationObserver) {
            this.mutationObserver.disconnect();
            this.mutationObserver = null;
        }
        if (this.liveRoot && this.boundLiveConnect) {
            this.liveRoot.removeEventListener('live:connect', this.boundLiveConnect);
        }
        if (this.liveComponent && typeof this.liveComponent.off === 'function' && this.boundSyncView) {
            try {
                this.liveComponent.off('render:finished', this.boundSyncView);
            } catch (_) { }
        }
        this.liveRoot = null;
        this.liveComponent = null;
        this.detachGalleryReorder();
    }

    inputTargetConnected(el) {
        this._lastDisabled = null;
        this.bindFormReset(el);
        if (this.mutationObserver && el) {
            this.mutationObserver.observe(el, {
                attributes: true,
                attributeFilter: ['value', 'disabled'],
            });
        }
        if (this._connected) {
            this.scheduleSync();
        }
    }

    galleryGridTargetConnected(el) {
        if (this.mutationObserver && el) {
            this.mutationObserver.observe(el, { childList: true });
        }
        if (this._connected) {
            this.scheduleSync();
        }
    }

    galleryGridTargetDisconnected() {
        this.detachGalleryReorder();
    }

    singlePreviewTargetConnected(el) {
        if (this.mutationObserver && el) {
            this.mutationObserver.observe(el, { childList: true });
        }
        if (this._connected) {
            this.scheduleSync();
        }
    }

    attachLiveAndMorphObservers() {
        if (!this.element || typeof this.element.closest !== 'function') {
            return;
        }

        // 1. Symfony UX LiveComponent / LiveCollectionType hook (Idiomorph re-renders)
        const liveRoot = this.element.closest('[data-controller~="live"]');
        if (liveRoot) {
            this.liveRoot = liveRoot;
            if (liveRoot.__component) {
                this.bindLiveComponentHook(liveRoot.__component);
            }
            liveRoot.addEventListener('live:connect', this.boundLiveConnect);
        }

        // 2. Lightweight MutationObserver fallback ONLY when inside a morphing container or input value/disabled changes
        if (typeof MutationObserver === 'function') {
            this.mutationObserver = new MutationObserver(() => {
                if (this.isRendering || !this.needsDomSync()) {
                    return;
                }
                this.scheduleSync();
            });
            if (this.hasInputTarget) {
                this.mutationObserver.observe(this.inputTarget, {
                    attributes: true,
                    attributeFilter: ['value', 'disabled'],
                });
            }
            if (this.hasGalleryGridTarget) {
                this.mutationObserver.observe(this.galleryGridTarget, { childList: true });
            }
            if (this.hasSinglePreviewTarget) {
                this.mutationObserver.observe(this.singlePreviewTarget, { childList: true });
            }
        }
    }

    bindLiveComponentHook(component) {
        if (!component || component === this.liveComponent || typeof component.on !== 'function') {
            return;
        }
        if (this.liveComponent && typeof this.liveComponent.off === 'function' && this.boundSyncView) {
            try {
                this.liveComponent.off('render:finished', this.boundSyncView);
            } catch (_) { }
        }
        this.liveComponent = component;
        component.on('render:finished', this.boundSyncView);
    }

    isDisabled() {
        if (!this.hasInputTarget) {
            return false;
        }
        const input = this.inputTarget;
        return Boolean(
            input.disabled
            || (typeof input.matches === 'function' && input.matches(':disabled')),
        );
    }

    onDropzoneKeydown(event) {
        if (event.isComposing || event.keyCode === 229) {
            return;
        }
        if (event.target !== event.currentTarget) {
            // Enter/Space on inner Select/Clear buttons must keep their native behaviour.
            return;
        }
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.open();
        }
    }

    computeViewSignature(preDisabled = null, preVal = null) {
        const currentVal = preVal !== null ? preVal : String(this.inputTarget.value ?? '');
        const disabled = preDisabled !== null ? Boolean(preDisabled) : this.isDisabled();
        return `${disabled ? '1' : '0'}|${this.multipleValue ? '1' : '0'}|${this.variantValue || ''}|${this.previewValue ? '1' : '0'}|${Number(this.maxFilesValue) || 0}|${currentVal}`;
    }

    needsDomSync(preDisabled = null, preVal = null, preSig = null) {
        if (!this.hasInputTarget) {
            return false;
        }
        const currentVal = preVal !== null ? preVal : String(this.inputTarget.value ?? '');
        const disabled = preDisabled !== null ? Boolean(preDisabled) : this.isDisabled();
        const sig = preSig !== null ? preSig : this.computeViewSignature(disabled, currentVal);
        if (sig !== this.lastSyncedSignature) {
            return true;
        }
        if (!this.multipleValue && this.hasClearBtnTarget && this.clearBtnTarget.disabled !== (disabled || currentVal.trim() === '')) {
            return true;
        }
        if (this.multipleValue && this.hasGalleryGridTarget) {
            return this.galleryGridTarget.dataset?.fmSynced !== sig;
        }
        if (!this.multipleValue && this.hasSinglePreviewTarget) {
            return this.singlePreviewTarget.dataset?.fmSynced !== sig;
        }
        return false;
    }

    scheduleSync() {
        if (this.syncScheduled || this.isDisconnected) {
            return;
        }
        this.syncScheduled = true;
        queueMicrotask(() => {
            this.syncScheduled = false;
            if (!this.isDisconnected && this.hasInputTarget && this.needsDomSync()) {
                this.syncView(false);
            }
        });
    }

    syncView(force = false) {
        if (!this.hasInputTarget) {
            return;
        }
        const inputEl = this.inputTarget;
        const currentVal = String(inputEl.value ?? '');
        const disabled = this.isDisabled();
        const sig = this.computeViewSignature(disabled, currentVal);
        if (!force && !this.needsDomSync(disabled, currentVal, sig)) {
            return;
        }
        const singlePreviewEl = !this.multipleValue && this.hasSinglePreviewTarget ? this.singlePreviewTarget : null;
        const clearBtnEl = !this.multipleValue && this.hasClearBtnTarget ? this.clearBtnTarget : null;
        // Skip redundant initial mount DOM rewrite when SSR already rendered the exact empty/default single picker state.
        if (
            force
            && !this.multipleValue
            && !disabled
            && currentVal.trim() === ''
            && this.lastSyncedSignature === null
            && (
                (this.variantValue === 'input'
                    && (!clearBtnEl || clearBtnEl.disabled)
                    && !inputEl.getAttribute?.('dir'))
                || (
                    singlePreviewEl
                    && Boolean(singlePreviewEl.firstElementChild)
                    && !singlePreviewEl.querySelector?.('img')
                    && !singlePreviewEl.style?.minHeight
                    && !singlePreviewEl.classList?.contains?.('is-img-preview')
                    && (!clearBtnEl || clearBtnEl.disabled)
                )
            )
        ) {
            if (singlePreviewEl?.dataset) {
                singlePreviewEl.dataset.fmSynced = sig;
            }
            this.lastSyncedSignature = sig;
            return;
        }
        this.isRendering = true;
        try {
            if (this.element?.classList) {
                this.element.classList.toggle('is-disabled', disabled);
            }
            if (this.multipleValue) {
                if (this._galleryModule) {
                    this._galleryModule.renderGallery(this, disabled);
                    const galleryEl = this.hasGalleryGridTarget ? this.galleryGridTarget : null;
                    if (galleryEl?.dataset) {
                        galleryEl.dataset.fmSynced = sig;
                    }
                    this.lastSyncedSignature = sig;
                } else if (!this._gallerySyncQueued) {
                    this._gallerySyncQueued = true;
                    this.loadGalleryModule().then(() => {
                        this._gallerySyncQueued = false;
                        if (!this.isDisconnected && this.multipleValue && this.needsDomSync()) {
                            this.syncView(false);
                        }
                    }).catch(() => {
                        this._gallerySyncQueued = false;
                    });
                }
            } else {
                this.renderSinglePreview(disabled);
                if (singlePreviewEl?.dataset) {
                    singlePreviewEl.dataset.fmSynced = sig;
                }
                this.lastSyncedSignature = sig;
            }
        } finally {
            // Drain mutation records caused by our own innerHTML write BEFORE re-enabling observer!
            if (this.mutationObserver && typeof this.mutationObserver.takeRecords === 'function') {
                this.mutationObserver.takeRecords();
            }
            this.isRendering = false;
        }
    }

    notifyInputUpdated() {
        if (!this.hasInputTarget) {
            return;
        }
        this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    async open() {
        if (!this.hasInputTarget || this.isDisabled()) {
            return;
        }
        if (this.multipleValue && this.maxFilesValue > 0 && this.readGalleryValues().length >= this.maxFilesValue) {
            return;
        }
        const openFn = (typeof window !== 'undefined' && typeof window.LiveUXFileManager?.open === 'function')
            ? window.LiveUXFileManager.open
            : openFileManager;

        const files = await openFn({
            profile: this.profileValue,
            locale: this.localeValue || '',
            volume: this.volumeValue || null,
            theme: this.themeValue || '',
            mode: this.modeValue,
            position: this.positionValue,
            mobileMode: this.mobileModeValue || '',
            multiple: this.multipleValue,
        });

        if (this.isDisconnected || this.isDisabled() || !this.hasInputTarget || !Array.isArray(files) || files.length === 0) {
            return;
        }

        const pickedValues = files
            .map((f) => (this.returnTypeValue === 'path' ? f.path : (f.url || f.path)))
            .filter((val) => {
                if (typeof val !== 'string' || val.trim() === '') {
                    return false;
                }
                if (this.returnTypeValue === 'path') {
                    return this.isSafeRelativePath(val);
                }
                if (/^data:/i.test(val.trim())) {
                    return false;
                }
                return this.isSafeUrl(val);
            })
            .map((val) => val.trim());

        if (pickedValues.length === 0) {
            return;
        }

        if (this.multipleValue) {
            const current = this.readGalleryValues();
            const seen = new Set(current);
            const merged = [...current];
            for (const val of pickedValues) {
                if (!seen.has(val)) {
                    seen.add(val);
                    merged.push(val);
                }
            }
            const capped = this.maxFilesValue > 0 ? merged.slice(0, this.maxFilesValue) : merged;
            this.writeGalleryValues(capped);
            this.syncView();
        } else {
            this.inputTarget.value = pickedValues[0];
            this.notifyInputUpdated();
            this.syncView();
            this.dispatchChanged([pickedValues[0]]);
        }
    }

    clearSingle() {
        if (!this.hasInputTarget || this.isDisabled()) {
            return;
        }
        this.inputTarget.value = '';
        this.notifyInputUpdated();
        this.syncView();
        this.dispatchChanged([]);
    }

    removeGalleryItem(event) {
        if (!this.hasInputTarget || this.isDisabled()) {
            return;
        }
        const idx = parseInt(event.currentTarget.dataset.index, 10);
        const list = this.readGalleryValues();
        if (!Number.isNaN(idx) && idx >= 0 && idx < list.length) {
            const hadFocusInsideGrid = typeof document !== 'undefined'
                && this.hasGalleryGridTarget
                && Boolean(this.galleryGridTarget.contains?.(document.activeElement));
            list.splice(idx, 1);
            this.writeGalleryValues(list);
            if (!this.removeGalleryDomInPlace(idx, list.length)) {
                this.syncView();
            }
            if (hadFocusInsideGrid) {
                this._restoreGalleryFocusAfterRemove(idx, list.length);
            }
        }
    }

    _restoreGalleryFocusAfterRemove(removedIndex, remainingCount) {
        if (remainingCount > 0 && this.hasGalleryGridTarget) {
            const targetIdx = Math.min(removedIndex, remainingCount - 1);
            const item = this.galleryGridTarget.querySelector?.(`[data-reorder-index="${targetIdx}"]`);
            const focusTarget = item?.querySelector?.('.liveux-fm-picker-remove') || item;
            if (typeof focusTarget?.focus === 'function') {
                focusTarget.focus();
                return;
            }
        }
        const fallback = this.element?.querySelector?.('[data-picker-action="open"]:not([disabled]), .liveux-fm-picker-add:not([disabled]), .liveux-fm-picker-avatar-add:not([disabled])')
            || (this.hasDropzoneTarget && !this.dropzoneTarget.classList?.contains('liveux-fm-hidden') ? this.dropzoneTarget : null)
            || this.element?.querySelector?.('button:not([disabled])');
        fallback?.focus?.();
    }

    safeDecodeUriComponent(str) {
        try {
            return decodeURIComponent(str);
        } catch (_) {
            return str;
        }
    }

    decodeQueryParam(rawParam) {
        const normalized = String(rawParam || '').replace(/\+/g, '%20');
        try {
            return decodeURIComponent(normalized);
        } catch (_) {
            return normalized
                .replace(/%2f/gi, '/')
                .replace(/%5c/gi, '/')
                .split('/')
                .map((part) => this.safeDecodeUriComponent(part))
                .join('/');
        }
    }

    isUrlValue(raw) {
        return URL_PROTO_RE.test(raw)
            || URL_ROOT_RE.test(raw)
            || URL_SCHEME_RE.test(raw)
            || URL_HAS_PATH_PARAM_RE.test(raw);
    }

    _extractQueryPathParam(queryOnly) {
        if (!queryOnly) {
            return null;
        }
        for (const pair of queryOnly.split('&')) {
            const eq = pair.indexOf('=');
            if (eq <= 0 || eq === pair.length - 1) {
                continue;
            }
            const k = pair.slice(0, eq);
            if (k.trimStart().toLowerCase() === 'path') {
                return pair.slice(eq + 1);
            }
            if (k.includes('%') || k.includes('+')) {
                try {
                    if (decodeURIComponent(k.replace(/\+/g, '%20')).trimStart().toLowerCase() === 'path') {
                        return pair.slice(eq + 1);
                    }
                } catch (_) {}
            }
        }
        return null;
    }

    extractFilename(val) {
        const raw = String(val || '').trim();
        if (!raw) {
            return '';
        }
        if (!this.isUrlValue(raw)) {
            const noQuery = raw.replace(QUERY_HASH_TAIL_RE, '');
            const parts = noQuery.split(PATH_SPLIT_RE).filter(Boolean);
            return parts.length > 0 ? parts[parts.length - 1] : noQuery;
        }

        const stripControls = (name) => String(name ?? '')
            .replace(STRIP_CONTROL_RE, '')
            .trim();

        const qIdx = raw.indexOf('?');
        const rawPathParam = qIdx >= 0 ? this._extractQueryPathParam(raw.slice(qIdx + 1).split('#')[0]) : null;
        if (rawPathParam) {
            const decodedPath = this.decodeQueryParam(rawPathParam);
            const parts = decodedPath.split(PATH_SPLIT_RE).filter(Boolean);
            if (parts.length > 0) {
                return stripControls(parts[parts.length - 1]);
            }
        }

        try {
            const parsed = new URL(raw, 'http://localhost');
            const queryPath = parsed.searchParams.get('path');
            if (queryPath) {
                const seg = queryPath.split(PATH_SPLIT_RE).filter(Boolean).pop();
                if (seg) {
                    return stripControls(seg);
                }
            }
            const seg = (parsed.pathname || '').split('/').filter(Boolean).pop();
            if (seg) {
                return stripControls(this.safeDecodeUriComponent(seg));
            }
        } catch (_) {
            const noQuery = raw.split(/[?#]/)[0];
            const seg = noQuery.split('/').filter(Boolean).pop();
            if (seg) {
                return stripControls(this.safeDecodeUriComponent(seg));
            }
        }
        return stripControls(raw);
    }

    extractExtensionFromName(name) {
        const fallback = this.fileLabelValue || 'FILE';
        const dot = name.lastIndexOf('.');
        if (dot <= 0 || dot === name.length - 1) {
            return fallback;
        }
        const rawExt = name.slice(dot + 1).toUpperCase();
        const segmenter = getGraphemeSegmenter();
        if (segmenter) {
            try {
                const segs = Array.from(segmenter.segment(rawExt), (s) => s.segment);
                return segs.slice(0, 5).join('') || fallback;
            } catch (_) { }
        }
        return Array.from(rawExt).slice(0, 5).join('') || fallback;
    }

    extractExtension(val) {
        return this.extractExtensionFromName(this.extractFilename(val));
    }

    isImageValue(val, precomputedName = null) {
        const raw = String(val || '').trim();
        if (!raw) {
            return false;
        }
        if (PICKER_SAFE_DATA_IMAGE_RE.test(raw)) {
            return true;
        }
        const name = precomputedName !== null ? precomputedName : this.extractFilename(raw);
        if (IMAGE_REGEX.test(name)) {
            return true;
        }
        if (this.isUrlValue(raw)) {
            return IMAGE_REGEX.test(raw.split('#')[0].split('?')[0]);
        }
        return false;
    }

    renderSinglePreview(preDisabled = null) {
        const hasInput = this.hasInputTarget;
        const inputEl = hasInput !== false ? this.inputTarget : null;
        const val = (inputEl?.value || '').trim();
        const filename = val ? this.extractFilename(val) : '';
        const disabled = preDisabled !== null ? Boolean(preDisabled) : this.isDisabled();

        if (this.hasClearBtnTarget) {
            this.clearBtnTarget.disabled = disabled || val === '';
        }
        if (this._lastDisabled !== disabled) {
            this._lastDisabled = disabled;
            if (this.element && typeof this.element.querySelectorAll === 'function') {
                this.element.querySelectorAll('button[data-action*="picker#open"]').forEach((btn) => {
                    btn.disabled = disabled;
                });
            }
        }
        if (this.hasDropzoneTarget) {
            const dz = this.dropzoneTarget;
            if (dz.getAttribute?.('role') === 'button') {
                dz.setAttribute('aria-disabled', disabled ? 'true' : 'false');
                dz.setAttribute('tabindex', disabled ? '-1' : '0');
            }
        }
        if (hasInput && inputEl && inputEl.type !== 'hidden') {
            if (val) {
                inputEl.setAttribute('dir', 'ltr');
            } else {
                inputEl.removeAttribute('dir');
            }
        }
        if (this.hasFileLabelTarget) {
            const labelEl = this.fileLabelTarget;
            labelEl.textContent = filename || this.placeholderValue;
            labelEl.title = val || '';
            if (val) {
                labelEl.setAttribute('dir', 'ltr');
            } else {
                labelEl.removeAttribute('dir');
            }
        }
        const previewEl = this.hasSinglePreviewTarget ? this.singlePreviewTarget : null;
        if (!previewEl) {
            return;
        }
        if (previewEl.getAttribute?.('role') === 'button') {
            previewEl.setAttribute('aria-disabled', disabled ? 'true' : 'false');
            previewEl.setAttribute('tabindex', disabled ? '-1' : '0');
        }
        // Clear SSR dropzone min-height reservation once JS owns rendering so CSS :has(img) controls height.
        if (previewEl.style && previewEl.style.minHeight) {
            previewEl.style.minHeight = '';
        }
        previewEl.classList?.remove?.('is-img-preview');

        const variant = this.variantValue;
        if (!val) {
            if (variant === 'avatar') {
                previewEl.innerHTML = '<span class="liveux-fm-muted" aria-hidden="true">👤</span>';
            } else if (variant === 'dropzone') {
                previewEl.innerHTML = '<svg width="28" height="28" class="liveux-fm-picker-dz-icon-bare" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16.5V9.75m0 0 3 3m-3-3-3 3M6.75 19.5a4.5 4.5 0 0 1-1.41-8.775 5.25 5.25 0 0 1 10.233-2.33 3 3 0 0 1 3.758 3.848A3.752 3.752 0 0 1 18 19.5H6.75Z"/></svg>';
            } else {
                previewEl.innerHTML = '<span class="liveux-fm-muted liveux-fm-text-sm" aria-hidden="true">🖼️</span>';
            }
            return;
        }

        const singleImgSrc = (this.previewValue !== false && this.isImageValue(val, filename)) ? this.previewSrc(val) : '';
        if (singleImgSrc !== '') {
            const imgClass = variant === 'dropzone'
                ? 'liveux-fm-picker-preview-img is-dropzone'
                : (variant === 'avatar' ? 'liveux-fm-picker-preview-img is-cover' : 'liveux-fm-picker-preview-img');
            previewEl.innerHTML = `<img src="${this.escapeAttr(singleImgSrc)}" alt="${this.escapeAttr(filename)}" class="${imgClass}" loading="lazy" decoding="async">`;
        } else {
            const ext = this.extractExtensionFromName(filename);
            previewEl.innerHTML = `<span class="liveux-fm-badge is-neutral liveux-fm-mono">${this.escapeHtml(ext)}</span>`;
        }
    }

    ensurePickerGalleryCssLoaded() {
        if (typeof document === 'undefined') {
            return Promise.resolve();
        }
        if (typeof window !== 'undefined' && window.__liveuxFmPickerGalleryCssLoaded) {
            return window.__liveuxFmPickerGalleryCssPromise || Promise.resolve();
        }
        if (typeof document.querySelector === 'function') {
            const existingLink = document.querySelector('link[rel="stylesheet"][href*="file-manager-bundle/styles/core"], link[rel="stylesheet"][href*="file-manager-bundle/styles/picker-gallery"]');
            if (existingLink) {
                if (typeof window !== 'undefined') {
                    window.__liveuxFmPickerGalleryCssLoaded = true;
                }
                if (existingLink.sheet === null) {
                    const p = waitForStylesheetLink(
                        (href) => href.includes('file-manager-bundle/styles/core') || href.includes('file-manager-bundle/styles/picker-gallery'),
                        180,
                    ).finally(() => {
                        if (typeof window !== 'undefined' && window.__liveuxFmPickerGalleryCssPromise === p) {
                            window.__liveuxFmPickerGalleryCssPromise = null;
                        }
                    });
                    if (typeof window !== 'undefined') {
                        window.__liveuxFmPickerGalleryCssPromise = p;
                    }
                    return p;
                }
                return Promise.resolve();
            }
            const hasSplitPicker = Boolean(document.querySelector('link[rel="stylesheet"][href*="file-manager-bundle/styles/picker"]:not([href*="picker-gallery"])'));
            if (!hasSplitPicker) {
                try {
                    if (typeof window !== 'undefined' && typeof window.getComputedStyle === 'function' && document.documentElement) {
                        const cs = window.getComputedStyle(document.documentElement);
                        if (cs.getPropertyValue('--liveux-fm-core-css').trim() === '1' || cs.getPropertyValue('--liveux-fm-picker-gallery-css').trim() === '1') {
                            window.__liveuxFmPickerGalleryCssLoaded = true;
                            return Promise.resolve();
                        }
                    }
                } catch (_) {}
            }
        } else if (isCoreCssLoaded()) {
            if (typeof window !== 'undefined') {
                window.__liveuxFmPickerGalleryCssLoaded = true;
            }
            return Promise.resolve();
        }
        if (typeof window !== 'undefined') {
            window.__liveuxFmPickerGalleryCssLoaded = true;
        }
        const p = import('../styles/picker-gallery.css')
            .then(() => waitForStylesheetLink((href) => href.includes('file-manager-bundle/styles/picker-gallery'), 180))
            .catch(() => {
                if (typeof window !== 'undefined') {
                    window.__liveuxFmPickerGalleryCssLoaded = false;
                }
            })
            .finally(() => {
                if (typeof window !== 'undefined' && window.__liveuxFmPickerGalleryCssPromise === p) {
                    window.__liveuxFmPickerGalleryCssPromise = null;
                }
            });
        if (typeof window !== 'undefined') {
            window.__liveuxFmPickerGalleryCssPromise = p;
        }
        return p;
    }

    loadGalleryModule() {
        if (this._galleryModule) {
            return Promise.resolve(this._galleryModule);
        }
        if (!this._galleryModulePromise) {
            const cssPromise = this.multipleValue ? this.ensurePickerGalleryCssLoaded() : null;
            const modPromise = import('../js/picker_gallery_module.js');
            this._galleryModulePromise = (cssPromise ? Promise.all([modPromise, cssPromise]).then(([mod]) => mod) : modPromise)
                .then((mod) => {
                    this._galleryModule = mod;
                    return mod;
                }).catch((err) => {
                    this._galleryModulePromise = null;
                    throw err;
                });
        }
        return this._galleryModulePromise;
    }

    _callGallery(fnName, ...args) {
        if (this._galleryModule) {
            return this._galleryModule[fnName](this, ...args);
        }
        return this.loadGalleryModule().then((mod) => {
            if (!this.isDisconnected) {
                mod[fnName](this, ...args);
            }
        }).catch(() => {});
    }

    renderGallery() { return this._callGallery('renderGallery'); }

    moveGalleryItem(event) {
        if (this._galleryModule) {
            return this._galleryModule.moveGalleryItem(this, event);
        }
        const btn = event?.currentTarget || null;
        event?.preventDefault?.();
        event?.stopPropagation?.();
        const inputSnapshot = this.hasInputTarget ? String(this.inputTarget.value ?? '') : null;
        return this.loadGalleryModule().then((mod) => {
            if (
                !this.isDisconnected
                && this.multipleValue
                && (!btn || btn.isConnected !== false)
                && (inputSnapshot === null || !this.hasInputTarget || String(this.inputTarget.value ?? '') === inputSnapshot)
            ) {
                mod.moveGalleryItem(this, { currentTarget: btn });
            }
        }).catch(() => {});
    }

    reorderGalleryItem(fromIndex, toIndex, restoreFocus = false) {
        if (this._galleryModule) {
            return this._galleryModule.reorderGalleryItem(this, fromIndex, toIndex, restoreFocus);
        }
        const inputSnapshot = this.hasInputTarget ? String(this.inputTarget.value ?? '') : null;
        return this.loadGalleryModule().then((mod) => {
            if (
                !this.isDisconnected
                && this.multipleValue
                && (inputSnapshot === null || !this.hasInputTarget || String(this.inputTarget.value ?? '') === inputSnapshot)
            ) {
                mod.reorderGalleryItem(this, fromIndex, toIndex, restoreFocus);
            }
        }).catch(() => {});
    }

    tryMoveGalleryDomInPlace(fromIndex, toIndex, totalCount) {
        return this._galleryModule
            ? this._galleryModule.tryMoveGalleryDomInPlace(this, fromIndex, toIndex, totalCount)
            : false;
    }

    removeGalleryDomInPlace(removedIndex, remainingCount = null) {
        return this._galleryModule
            ? this._galleryModule.removeGalleryDomInPlace(this, removedIndex, remainingCount)
            : false;
    }

    detachGalleryReorder() {
        this._galleryModule?.detachGalleryReorder(this);
    }

    bindGalleryReorder(enableDrag = true) { return this._callGallery('bindGalleryReorder', enableDrag); }

    readGalleryValues() {
        if (!this.hasInputTarget) {
            return [];
        }
        const raw = this.inputTarget.value || '[]';
        if (this._galleryRaw === raw && Array.isArray(this._galleryParsed)) {
            return this._galleryParsed.slice();
        }
        try {
            const parsed = JSON.parse(raw);
            const clean = Array.isArray(parsed) ? parsed.filter((v) => typeof v === 'string' && v !== '') : [];
            this._galleryRaw = raw;
            this._galleryParsed = clean;
            return clean.slice();
        } catch (_) {
            this._galleryRaw = raw;
            this._galleryParsed = [];
            return [];
        }
    }

    writeGalleryValues(values) {
        if (!this.hasInputTarget) {
            return;
        }
        const clean = Array.isArray(values) ? values.filter((v) => typeof v === 'string' && v !== '') : [];
        this.inputTarget.value = JSON.stringify(clean);
        this._galleryRaw = this.inputTarget.value || '[]';
        this._galleryParsed = clean;
        this.notifyInputUpdated();
        this.dispatchChanged(clean);
    }

    dispatchChanged(values) {
        if (!this.element || typeof this.element.dispatchEvent !== 'function') {
            return;
        }
        const safeValues = Array.isArray(values) ? values : [];
        this.element.dispatchEvent(new CustomEvent('liveux:file-manager:picker-changed', {
            bubbles: true,
            detail: {
                values: safeValues,
                value: this.multipleValue ? safeValues : (safeValues[0] || ''),
                multiple: this.multipleValue,
            },
        }));
    }

    escapeHtml(str) {
        return escapeHtmlText(str);
    }

    formatCount(num) {
        return this._galleryModule ? this._galleryModule.formatCount(this, num) : String(Number(num) || 0);
    }

    isSafeRelativePath(val) {
        return checkSafeRelativePath(val);
    }

    buildThumbUrl(relPath, versionParam = '') {
        const rawThumbUrl = String(this.thumbUrlValue || '').trim();
        if (!rawThumbUrl || !this.isSafeUrl(rawThumbUrl)) {
            return '';
        }
        const sep = rawThumbUrl.includes('?') ? '&' : '?';
        const prof = encodeURIComponent(this.profileValue || 'default');
        const volPart = this.volumeValue ? `&volume=${encodeURIComponent(this.volumeValue)}` : '';
        const vPart = versionParam ? `&v=${encodeURIComponent(versionParam)}` : '';
        const thumbCandidate = `${rawThumbUrl}${sep}profile=${prof}${volPart}&path=${encodeURIComponent(relPath)}${vPart}`;
        return this.isSafeUrl(thumbCandidate) ? thumbCandidate : '';
    }

    /**
     * Builds a safe URL for <img src>. Real URLs pass through isSafeUrl; relative storage paths
     * (return_type=path, e.g. "products/a.png") are combined with previewUrlPrefixValue (e.g. "/uploads"
     * or an S3 CDN URL) when available, falling back to a root-relative path. Prefers the lightweight
     * /thumb WebP endpoint whenever thumbUrlValue is configured. Returns '' if unsafe.
     */
    previewSrc(val) {
        const raw = String(val ?? '');
        const basePrefix = String(this.previewUrlPrefixValue || '').trim().replace(/\/+$/, '');
        const rawThumbUrl = String(this.thumbUrlValue || '').trim();
        if (this.returnTypeValue !== 'path' && this.isSafeUrl(raw)) {
            const trimmed = raw.trim();
            if (!PICKER_SAFE_DATA_IMAGE_RE.test(trimmed)) {
                const qIdx = trimmed.indexOf('?');
                if (qIdx > 0) {
                    const basePart = trimmed.slice(0, qIdx);
                    const rest = trimmed.slice(qIdx + 1);
                    const queryOnly = rest.split('#')[0];
                    if (this._extractQueryPathParam(queryOnly) !== null) {
                        const isRootRelative = basePart.startsWith('/');
                        let basePathname = basePart;
                        let isSameOrigin = false;
                        const hasBrowserOrigin = typeof window !== 'undefined' && Boolean(window.location?.origin);
                        if (!isRootRelative && /^https?:\/\//i.test(basePart)) {
                            try {
                                const parsed = new URL(basePart);
                                basePathname = parsed.pathname || '';
                                isSameOrigin = hasBrowserOrigin && parsed.origin === window.location.origin;
                            } catch (_) {
                                isSameOrigin = false;
                            }
                        }
                        const configuredThumbBase = rawThumbUrl.split(/[?#]/)[0];
                        const expectedDownloadBase = configuredThumbBase.endsWith('/thumb')
                            ? `${configuredThumbBase.slice(0, -6)}/download`
                            : '';
                        const matchesConfigured = expectedDownloadBase !== '' && (
                            (expectedDownloadBase.startsWith('/') && (
                                (isRootRelative && basePart === expectedDownloadBase)
                                || (isSameOrigin && basePathname === expectedDownloadBase)
                            ))
                            || (/^https?:\/\//i.test(expectedDownloadBase) && basePart === expectedDownloadBase)
                        );
                        const matchesDefault = (basePathname.endsWith('/_liveux-file-manager/download') && (isRootRelative || !hasBrowserOrigin || isSameOrigin))
                            || (basePathname === '/download' && (isRootRelative || isSameOrigin));
                        if (matchesConfigured || matchesDefault) {
                            return `${basePart.slice(0, -9)}/thumb?${rest}`;
                        }
                    }
                }
                if (rawThumbUrl && basePrefix && trimmed.startsWith(`${basePrefix}/`)) {
                    const tail = trimmed.slice(basePrefix.length + 1);
                    const [relRaw, tailQuery = ''] = tail.split('#')[0].split('?');
                    const rawSegs = relRaw.split('/');
                    if (!rawSegs.some((seg) => /%2f|%5c/i.test(seg))) {
                        const decodedRel = rawSegs.map((seg) => this.safeDecodeUriComponent(seg)).join('/');
                        if (this.isSafeRelativePath(decodedRel)) {
                            let vParam = '';
                            if (tailQuery) {
                                try {
                                    vParam = new URLSearchParams(tailQuery).get('v') || '';
                                } catch (_) { }
                            }
                            const thumb = this.buildThumbUrl(decodedRel, vParam);
                            if (thumb !== '') {
                                return thumb;
                            }
                        }
                    }
                }
            }
            return trimmed;
        }
        if (!this.isSafeRelativePath(raw)) {
            return '';
        }
        const s = raw.trim();
        const rawSegments = s.replace(/\\/g, '/').split('/').filter((seg) => seg !== '');
        const cleanRel = rawSegments.join('/');
        const encodedRel = rawSegments.map((seg) => encodeURIComponent(seg)).join('/');
        if (rawThumbUrl && this.isSafeUrl(rawThumbUrl)) {
            const thumb = this.buildThumbUrl(cleanRel);
            if (thumb !== '') {
                return thumb;
            }
        }
        let candidate = `/${encodedRel}`;
        if (basePrefix && this.isSafeUrl(basePrefix)) {
            const strippedPrefix = basePrefix.replace(/^\/+/, '');
            if (basePrefix.startsWith('/') && (cleanRel === strippedPrefix || cleanRel.startsWith(`${strippedPrefix}/`))) {
                candidate = `/${encodedRel}`;
            } else {
                candidate = `${basePrefix}/${encodedRel}`;
            }
        }
        return this.isSafeUrl(candidate) ? candidate : '';
    }

    isSafeUrl(url) {
        return checkSafeUrl(url, sharedSafeUrlCache, 2048);
    }

    escapeAttr(str) {
        return escapeHtmlText(str);
    }
}
