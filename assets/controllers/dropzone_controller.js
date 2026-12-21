import { Controller } from '@hotwired/stimulus';
import { escapeHtml as escapeHtmlText, isSafeRelativePath, isSafeUrl } from '../js/url_guard_module.js';

const IMAGE_EXTENSIONS = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'svg', 'tif', 'tiff']);
const FORBIDDEN_PUT_HEADERS = new Set(['host', 'content-length']);
const inFlightLibraryFetches = new Map();

function generateUploadId() {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID().replace(/-/g, '').slice(0, 24);
    }
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 12)}`;
}

function getExtension(name) {
    const clean = String(name || '').split('?')[0].split('#')[0];
    const dot = clean.lastIndexOf('.');
    return dot >= 0 && dot < clean.length - 1 ? clean.slice(dot + 1).toLowerCase() : '';
}

function basenameOf(path, decodePercent = false) {
    const clean = String(path || '').split('?')[0].split('#')[0].replace(/\/+$/, '');
    const slash = clean.lastIndexOf('/');
    const raw = slash >= 0 ? clean.slice(slash + 1) : clean;
    if (!decodePercent || !raw.includes('%')) return raw;
    try {
        return decodeURIComponent(raw);
    } catch (_) {
        return raw;
    }
}

function isSameOriginDownloadUrl(rawUrl, configuredDownloadUrl) {
    const str = String(rawUrl || '').trim();
    if (!str) return false;
    const isRootRelative = str.startsWith('/') && !str.startsWith('//');
    const originBase = (typeof window !== 'undefined' && window.location && window.location.origin && window.location.origin !== 'null')
        ? window.location.origin
        : 'http://localhost';
    try {
        const parsed = new URL(str, originBase);
        if (!isRootRelative && parsed.origin !== originBase) {
            return false;
        }
        const dlStr = String(configuredDownloadUrl || '').trim();
        if (dlStr) {
            const dlParsed = new URL(dlStr, originBase);
            if (parsed.pathname === dlParsed.pathname) {
                return true;
            }
        }
        return parsed.pathname.endsWith('/download');
    } catch (_) {
        return false;
    }
}

function extractQueryPathParam(rawUrl) {
    const str = String(rawUrl || '');
    const qIdx = str.indexOf('?');
    if (qIdx < 0) return '';
    const hashIdx = str.indexOf('#', qIdx);
    const query = hashIdx >= 0 ? str.slice(qIdx + 1, hashIdx) : str.slice(qIdx + 1);
    if (!query) return '';
    try {
        const params = new URLSearchParams(query);
        const val = params.get('path');
        return typeof val === 'string' ? val.trim() : '';
    } catch (_) {
        return '';
    }
}

function isValidPresignedPutUrl(rawUrl) {
    if (typeof rawUrl !== 'string' || rawUrl.trim() === '') return false;
    try {
        const parsed = new URL(rawUrl);
        return (parsed.protocol === 'https:' || parsed.protocol === 'http:')
            && !parsed.username
            && !parsed.password;
    } catch (_) {
        return false;
    }
}

function matchesMimeOrExtRule(file, rule) {
    const r = String(rule || '').split(';')[0].trim().toLowerCase();
    if (!r) return false;
    if (r === '*' || r === '*/*') return true;
    const mime = String(file.type || '').split(';')[0].trim().toLowerCase();
    const ext = getExtension(file.name);
    if (r.includes('/')) {
        if (r.endsWith('/*')) {
            const prefix = r.slice(0, -1);
            return mime !== '' && mime.startsWith(prefix);
        }
        return mime !== '' && mime === r;
    }
    const cleanRuleExt = r.startsWith('.') ? r.slice(1) : r;
    return ext !== '' && ext === cleanRuleExt;
}

export default class extends Controller {
    static targets = [
        'input',
        'fileInput',
        'dropArea',
        'uploadPanel',
        'libraryPanel',
        'libraryGrid',
        'libraryCount',
        'tabUpload',
        'tabLibrary',
        'refreshBtn',
        'progressBox',
        'progressName',
        'progressPct',
        'progressTrack',
        'progressBar',
        'alert',
        'selectedList',
    ];

    static values = {
        profile: { type: String, default: 'default' },
        volume: { type: String, default: '' },
        path: { type: String, default: '' },
        name: { type: String, default: '' },
        multiple: { type: Boolean, default: false },
        maxFiles: { type: Number, default: 0 },
        showLibrary: { type: Boolean, default: false },
        autoUpload: { type: Boolean, default: true },
        recursiveLibrary: { type: Boolean, default: false },
        returnType: { type: String, default: 'path' },
        locale: { type: String, default: 'en' },
        csrfToken: { type: String, default: '' },
        publicUrlPrefix: { type: String, default: '' },
        endpoints: { type: Object, default: {} },
        directUpload: { type: Object, default: {} },
        chunkConfig: { type: Object, default: {} },
        uploadAllow: { type: Array, default: [] },
        uploadDeny: { type: Array, default: [] },
        maxSize: { type: Number, default: 0 },
        maxSizeLabel: { type: String, default: '' },
        canUpload: { type: Boolean, default: true },
        disabled: { type: Boolean, default: false },
        readonly: { type: Boolean, default: false },
        i18n: { type: Object, default: {} },
    };

    connect() {
        this._disconnected = false;
        this._connected = false;
        this._selectedItems = [];
        this._queuedFiles = [];
        this._sessionUploadedItems = [];
        this._queueIdSeq = 0;
        this._submittingForm = false;
        this._bypassSubmitIntercept = false;
        this._rollingBack = false;
        this._libraryItems = [];
        this._libraryTotal = 0;
        this._libraryPage = 1;
        this._libraryTotalPages = 1;
        this._libraryItemsVersion = 0;
        this._libraryRenderedVersion = -1;
        this._libraryRenderedLocked = null;
        this._libraryLoaded = false;
        this._libraryLoading = false;
        this._libraryError = false;
        this._librarySeq = 0;
        this._pendingSiblingItems = [];
        this._activeTab = 'upload';
        this._dragDepth = 0;
        this._uploading = false;
        this._uploadAborted = false;
        this._uploadRunId = 0;
        this._activeXhr = null;
        this._activeAbortController = null;
        this._activePresignToken = null;
        this._activePresignMeta = null;
        this._activeChunkUpload = null;
        this._syncingInput = false;
        this._lastProgressKey = '';
        this._libraryAbort = null;
        this._rollbackAbort = null;
        this._boundForm = null;
        this._boundFormReset = this._handleFormReset.bind(this);
        this._boundFormSubmit = this._handleFormSubmit.bind(this);
        this._initialInputValue = this.hasInputTarget ? String(this.inputTarget.value || '') : '';

        this._hydrateFromInput();
        this._renderSelected();
        this._syncLockState();
        this._observeInput();
        this._bindFormReset(this.hasInputTarget ? this.inputTarget : null);
        this._setProgressVisible(false);
        this._clearAlert();
        if (this.hasDropAreaTarget) {
            this.dropAreaTarget.classList.remove('is-dragover');
        }

        if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
            this._boundBeforeCache = this._handleBeforeCache.bind(this);
            this._boundSiblingUploaded = this._handleSiblingUploaded.bind(this);
            document.addEventListener('turbo:before-cache', this._boundBeforeCache);
            document.addEventListener('liveux-fm:dropzone-uploaded', this._boundSiblingUploaded);
        }
        if (this.element && typeof this.element.addEventListener === 'function') {
            this._boundImgError = this._handleImageError.bind(this);
            this.element.addEventListener('error', this._boundImgError, true);
        }

        if (this.showLibraryValue && !this.canUploadValue && !this._isLocked()) {
            this._activateTab('library', false);
        }
        this._connected = true;
    }

    profileValueChanged() {
        if (!this._connected || this._disconnected) return;
        this._resetLibraryOnScopeChange();
    }

    pathValueChanged() {
        if (!this._connected || this._disconnected) return;
        this._resetLibraryOnScopeChange();
    }

    volumeValueChanged() {
        if (!this._connected || this._disconnected) return;
        this._resetLibraryOnScopeChange();
    }

    canUploadValueChanged() {
        if (!this._connected || this._disconnected) return;
        this._syncLockState();
        this._renderSelected();
        this._renderLibrary();
        this._emitQueueChange();
    }

    disabledValueChanged() {
        if (!this._connected || this._disconnected) return;
        this._syncLockState();
        this._renderSelected();
        this._renderLibrary();
        this._emitQueueChange();
    }

    readonlyValueChanged() {
        if (!this._connected || this._disconnected) return;
        this._syncLockState();
        this._renderSelected();
        this._renderLibrary();
        this._emitQueueChange();
    }

    autoUploadValueChanged() {
        if (!this._connected || this._disconnected) return;
        this._renderSelected();
    }

    inputTargetConnected(el) {
        if (!this._connected || this._disconnected) return;
        if (this._inputObserver) {
            this._inputObserver.disconnect();
            this._inputObserver = null;
        }
        this._initialInputValue = String((el ?? this.inputTarget)?.value || '');
        this._observeInput();
        this._bindFormReset(el ?? this.inputTarget);
        this._syncLockState();
        this._hydrateFromInput();
        this._renderSelected();
        this._renderLibrary();
        this._emitQueueChange();
    }

    inputTargetDisconnected() {
        this._bindFormReset(null);
        if (this._inputObserver) {
            this._inputObserver.disconnect();
            this._inputObserver = null;
        }
    }

    _bindFormReset(inputEl) {
        const nextForm = inputEl?.form || null;
        if (nextForm === this._boundForm) return;
        if (this._boundForm && typeof this._boundForm.removeEventListener === 'function') {
            if (this._boundFormReset) {
                this._boundForm.removeEventListener('reset', this._boundFormReset);
            }
            if (this._boundFormSubmit) {
                this._boundForm.removeEventListener('submit', this._boundFormSubmit);
            }
        }
        this._boundForm = nextForm;
        if (nextForm && typeof nextForm.addEventListener === 'function') {
            if (this._boundFormReset) {
                nextForm.addEventListener('reset', this._boundFormReset);
            }
            if (this._boundFormSubmit) {
                nextForm.addEventListener('submit', this._boundFormSubmit);
            }
        }
    }

    _handleFormReset() {
        if (this._uploading) {
            this.cancelUpload();
        }
        queueMicrotask(() => {
            if (this._disconnected) return;
            this._clearQueuedFiles();
            if (!this.hasInputTarget) {
                this._clearAlert();
                this._renderSelected();
                this._emitQueueChange();
                return;
            }
            const restored = String(this._initialInputValue ?? '');
            this._syncingInput = true;
            this.inputTarget.value = restored;
            this.inputTarget.setAttribute('value', restored);
            if (this._inputObserver) {
                this._inputObserver.takeRecords();
            }
            this._syncingInput = false;
            this._clearAlert();
            this._hydrateFromInput();
            this._renderSelected();
            this._renderLibrary();
            this._emitQueueChange();
        });
    }

    async _handleFormSubmit(event) {
        if (this._bypassSubmitIntercept || this._disconnected) return;
        if (!Array.isArray(this._queuedFiles) || this._queuedFiles.length === 0) return;
        if (this._isLocked() || !this.canUploadValue) return;
        if (event?.defaultPrevented) return;
        const form = this._boundForm || event?.currentTarget || event?.target;
        const hasManualAttr = (el) => (typeof Element !== 'undefined' && el instanceof Element)
            ? Element.prototype.hasAttribute.call(el, 'data-fm-manual-submit')
            : (typeof el?.hasAttribute === 'function' && el.hasAttribute('data-fm-manual-submit'));
        if (hasManualAttr(this.element) || hasManualAttr(form)) {
            return;
        }
        event?.preventDefault?.();
        event?.stopImmediatePropagation?.();
        if (this._submittingForm || this._uploading) return;

        const submitter = event?.submitter || null;
        this._submittingForm = true;
        try {
            const result = await this.uploadPending();
            if (!result.ok || this._disconnected || !form || form.isConnected === false) {
                return;
            }
            this._bypassSubmitIntercept = true;
            try {
                const isNativeForm = typeof HTMLFormElement !== 'undefined' && form instanceof HTMLFormElement;
                const nativeRequestSubmit = isNativeForm && typeof HTMLFormElement.prototype.requestSubmit === 'function'
                    ? HTMLFormElement.prototype.requestSubmit
                    : null;
                const nativeSubmit = isNativeForm && typeof HTMLFormElement.prototype.submit === 'function'
                    ? HTMLFormElement.prototype.submit
                    : null;
                if (nativeRequestSubmit) {
                    if (submitter && submitter.form === form) {
                        try {
                            nativeRequestSubmit.call(form, submitter);
                        } catch (_) {
                            nativeRequestSubmit.call(form);
                        }
                    } else {
                        nativeRequestSubmit.call(form);
                    }
                } else if (typeof form.requestSubmit === 'function') {
                    if (submitter && submitter.form === form) {
                        try {
                            form.requestSubmit(submitter);
                        } catch (_) {
                            form.requestSubmit();
                        }
                    } else {
                        form.requestSubmit();
                    }
                } else if (nativeSubmit) {
                    nativeSubmit.call(form);
                } else if (typeof form.submit === 'function') {
                    form.submit();
                }
            } finally {
                this._bypassSubmitIntercept = false;
            }
        } finally {
            this._submittingForm = false;
        }
    }

    _revokeQueuedPreview(entry) {
        if (entry && typeof entry.previewUrl === 'string' && /^blob:/i.test(entry.previewUrl)) {
            try {
                if (typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
                    URL.revokeObjectURL(entry.previewUrl);
                }
            } catch (_) {}
            entry.previewUrl = '';
        }
    }

    _clearQueuedFiles() {
        if (!Array.isArray(this._queuedFiles)) {
            this._queuedFiles = [];
            return;
        }
        for (const entry of this._queuedFiles) {
            this._revokeQueuedPreview(entry);
        }
        this._queuedFiles = [];
    }

    _emitQueueChange() {
        if (!this.element || typeof this.element.dispatchEvent !== 'function' || this._disconnected) return;
        const pendingCount = Array.isArray(this._queuedFiles) ? this._queuedFiles.length : 0;
        const uploadedCount = Array.isArray(this._selectedItems) ? this._selectedItems.length : 0;
        const totalCount = pendingCount + uploadedCount;
        this.element.dispatchEvent(new CustomEvent('liveux-fm:dropzone-queue-change', {
            bubbles: true,
            composed: true,
            detail: {
                pendingCount,
                uploadedCount,
                totalCount,
                canSubmit: !this._uploading && totalCount > 0 && (pendingCount === 0 || (this.canUploadValue && !this._isLocked())),
                profile: this.profileValue,
                volume: this.volumeValue || '',
                name: this.nameValue || '',
            },
        }));
    }

    getSessionRollbackTokens() {
        if (!Array.isArray(this._sessionUploadedItems)) return [];
        return this._sessionUploadedItems
            .map((entry) => entry?.rollbackToken)
            .filter((tok) => typeof tok === 'string' && tok !== '');
    }

    clearSelection() {
        if (this._isLocked()) return;
        if (this._uploading) {
            this.cancelUpload();
        }
        this._clearQueuedFiles();
        this._selectedItems = [];
        this._clearAlert();
        this._commitValue('clear');
    }

    _resetLibraryOnScopeChange() {
        this._pendingSiblingItems = [];
        if (!this._libraryLoaded && !this._libraryLoading && !this._libraryError) return;
        this._librarySeq += 1;
        this._libraryLoading = false;
        this._libraryError = false;
        this._pendingSiblingItems = [];
        if (this._libraryAbort) {
            try { this._libraryAbort.abort(); } catch (_) {}
            this._libraryAbort = null;
        }
        this._libraryLoaded = false;
        this._libraryItems = [];
        this._libraryTotal = 0;
        this._libraryPage = 1;
        this._libraryTotalPages = 1;
        this._libraryItemsVersion += 1;
        this._updateLibraryBadge();
        if (this._activeTab === 'library' && this.showLibraryValue && !this._disconnected) {
            this.loadLibrary(true);
        }
    }

    disconnect() {
        this._disconnected = true;
        this._connected = false;
        this._uploadAborted = true;
        this._uploading = false;
        this._uploadRunId += 1;
        this._librarySeq += 1;
        this._libraryLoading = false;
        this._pendingSiblingItems = [];
        if (this._boundBeforeCache && typeof document !== 'undefined' && typeof document.removeEventListener === 'function') {
            document.removeEventListener('turbo:before-cache', this._boundBeforeCache);
            this._boundBeforeCache = null;
        }
        if (this._boundSiblingUploaded && typeof document !== 'undefined' && typeof document.removeEventListener === 'function') {
            document.removeEventListener('liveux-fm:dropzone-uploaded', this._boundSiblingUploaded);
            this._boundSiblingUploaded = null;
        }
        if (this._boundImgError && this.element && typeof this.element.removeEventListener === 'function') {
            this.element.removeEventListener('error', this._boundImgError, true);
            this._boundImgError = null;
        }
        this._bindFormReset(null);
        this._clearQueuedFiles();
        this._abortActiveRequests(true);
        if (this._libraryAbort) {
            try { this._libraryAbort.abort(); } catch (_) {}
            this._libraryAbort = null;
        }
        if (this._rollbackAbort) {
            try { this._rollbackAbort.abort(); } catch (_) {}
            this._rollbackAbort = null;
        }
        if (this._inputObserver) {
            this._inputObserver.disconnect();
            this._inputObserver = null;
        }
    }

    _handleBeforeCache() {
        this._uploadAborted = true;
        this._uploading = false;
        this._uploadRunId += 1;
        this._dragDepth = 0;
        this._librarySeq += 1;
        this._rollbackSeq = (this._rollbackSeq || 0) + 1;
        this._clearQueuedFiles();
        this._sessionUploadedItems = [];
        this._submittingForm = false;
        this._bypassSubmitIntercept = false;
        this._rollingBack = false;
        this._abortActiveRequests(true);
        if (this._libraryAbort) {
            try { this._libraryAbort.abort(); } catch (_) {}
            this._libraryAbort = null;
        }
        if (this._rollbackAbort) {
            try { this._rollbackAbort.abort(); } catch (_) {}
            this._rollbackAbort = null;
        }
        this._setProgressVisible(false);
        this._clearAlert();
        this._renderSelected();
        this._emitQueueChange();
        if (this.hasDropAreaTarget) {
            this.dropAreaTarget.classList.remove('is-dragover');
        }
        this._libraryLoaded = false;
        this._libraryLoading = false;
        this._libraryError = false;
        this._libraryItems = [];
        this._libraryTotal = 0;
        this._libraryPage = 1;
        this._libraryTotalPages = 1;
        this._libraryItemsVersion += 1;
        this._libraryRenderedVersion = -1;
        this._pendingSiblingItems = [];
        this._updateLibraryBadge();
        if (this.hasLibraryGridTarget) {
            this.libraryGridTarget.innerHTML = '';
        }
        if (this.showLibraryValue) {
            this._activateTab('upload', false);
        }
    }

    _handleImageError(event) {
        const img = event?.target;
        if (!img || img.tagName !== 'IMG' || typeof document === 'undefined' || typeof document.createElement !== 'function') return;
        const isLib = img.classList?.contains('liveux-fm-dz-lib-img');
        const isSel = img.classList?.contains('liveux-fm-dz-sel-img');
        if (!isLib && !isSel) return;
        const name = String(img.getAttribute?.('alt') || '');
        const ext = (getExtension(name) || 'FILE').toUpperCase().slice(0, 5);
        const span = document.createElement('span');
        span.className = isLib ? 'liveux-fm-dz-lib-ext' : 'liveux-fm-dz-sel-ext';
        span.textContent = ext;
        img.replaceWith(span);
    }

    t(key, params = {}) {
        const text = (this.i18nValue && Object.prototype.hasOwnProperty.call(this.i18nValue, key) && typeof this.i18nValue[key] === 'string')
            ? this.i18nValue[key]
            : key;
        const entries = Object.entries(params);
        if (entries.length === 0) return text;
        const map = Object.create(null);
        const escapedKeys = [];
        for (const [k, v] of entries) {
            map[k] = String(v);
            escapedKeys.push(k.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
        }
        return text.replace(new RegExp(escapedKeys.join('|'), 'g'), (match) => map[match] ?? match);
    }

    _formatBytes(bytes) {
        const n = Number(bytes || 0);
        if (!Number.isFinite(n) || n <= 0) return '';
        const units = [this.t('units.b'), this.t('units.kb'), this.t('units.mb'), this.t('units.gb')];
        let val = n;
        let idx = 0;
        while (val >= 1024 && idx < units.length - 1) {
            val /= 1024;
            idx += 1;
        }
        return `${idx === 0 ? Math.round(val) : val.toFixed(1)} ${units[idx]}`;
    }

    _isLocked() {
        if (this.disabledValue || this.readonlyValue) return true;
        if (this.hasInputTarget) {
            if (this.inputTarget.disabled || this.inputTarget.readOnly) return true;
            const ro = this.inputTarget.getAttribute('data-fm-readonly');
            if (ro === '1' || ro === 'true') return true;
        }
        return false;
    }

    _syncLockState() {
        const locked = this._isLocked();
        const uploadAllowed = this.canUploadValue && !locked;
        this.element.classList.toggle('is-disabled', this.disabledValue || (this.hasInputTarget && this.inputTarget.disabled));
        const roAttr = this.hasInputTarget ? this.inputTarget.getAttribute('data-fm-readonly') : null;
        this.element.classList.toggle('is-readonly', this.readonlyValue || (this.hasInputTarget && (this.inputTarget.readOnly || roAttr === '1' || roAttr === 'true')));
        if (this.hasDropAreaTarget) {
            this.dropAreaTarget.classList.toggle('is-locked', !uploadAllowed);
            this.dropAreaTarget.setAttribute('aria-disabled', uploadAllowed ? 'false' : 'true');
            this.dropAreaTarget.setAttribute('tabindex', uploadAllowed ? '0' : '-1');
        }
        if (this.hasFileInputTarget) {
            this.fileInputTarget.disabled = !uploadAllowed;
        }
    }

    _observeInput() {
        if (!this.hasInputTarget || typeof MutationObserver === 'undefined') return;
        this._inputObserver = new MutationObserver(() => {
            if (this._syncingInput || this._disconnected || !this.hasInputTarget) return;
            this._bindFormReset(this.inputTarget);
            this._syncLockState();
            this._hydrateFromInput();
            this._renderSelected();
            this._renderLibrary();
            this._emitQueueChange();
        });
        this._inputObserver.observe(this.inputTarget, {
            attributes: true,
            attributeFilter: ['value', 'disabled', 'readonly', 'data-fm-readonly', 'form'],
        });
    }

    _hydrateFromInput() {
        if (!this.hasInputTarget) return;
        const raw = String(this.inputTarget.value || '').trim();
        if (!raw) {
            this._selectedItems = [];
            return;
        }

        const mode = this.returnTypeValue || 'path';
        if (mode === 'json') {
            try {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed) || typeof parsed === 'string' || (parsed && typeof parsed === 'object')) {
                    const list = Array.isArray(parsed)
                        ? parsed
                        : [parsed];
                    const effectiveList = this.multipleValue ? list : list.slice(0, 1);
                    const publicPrefix = this.publicUrlPrefixValue || '';
                    this._selectedItems = effectiveList
                        .map((entry) => {
                            if (typeof entry === 'string') {
                                try {
                                    const parsedEntry = JSON.parse(entry);
                                    return (parsedEntry && typeof parsedEntry === 'object')
                                        ? this._normalizeApiItem(parsedEntry, publicPrefix)
                                        : this._hydrateScalarValue(entry);
                                } catch (_) {
                                    return this._hydrateScalarValue(entry);
                                }
                            }
                            return this._normalizeApiItem(entry, publicPrefix);
                        })
                        .filter(Boolean);
                    return;
                }
            } catch (_) {
                // Fall through to scalar hydration if raw is a plain path
            }
        }

        let values = [];
        if (this.multipleValue && raw.startsWith('[')) {
            try {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    values = parsed.map((v) => (typeof v === 'string' ? v.trim() : '')).filter(Boolean);
                }
            } catch (_) {
                values = [raw];
            }
        } else {
            values = [raw];
        }

        const byKey = new Map();
        for (const item of [...this._selectedItems, ...this._libraryItems]) {
            const val = this._formatItemScalar(item);
            if (val) byKey.set(val, item);
            if (item.path) byKey.set(item.path, item);
            if (item.url) byKey.set(item.url, item);
        }

        this._selectedItems = values
            .map((val) => byKey.get(val) || this._hydrateScalarValue(val))
            .filter(Boolean);
    }

    _hydrateScalarValue(val) {
        const clean = String(val || '').trim();
        if (!clean) return null;
        let path = isSafeRelativePath(clean) ? clean : '';
        if (!path && isSafeUrl(clean) && isSameOriginDownloadUrl(clean, this.endpointsValue?.downloadUrl)) {
            const qPath = extractQueryPathParam(clean);
            if (qPath && isSafeRelativePath(qPath)) {
                path = qPath;
            }
        }
        const name = path ? basenameOf(path, false) : basenameOf(clean, true);
        const ext = getExtension(name);
        const isImage = IMAGE_EXTENSIONS.has(ext);
        return {
            path: path || clean,
            name: name || clean,
            extension: ext,
            isImage,
            url: isSafeUrl(clean) ? clean : (path ? this._buildDownloadUrl(path) : ''),
            thumbUrl: path && isImage ? this._buildThumbUrl(path) : (isImage && isSafeUrl(clean) ? clean : ''),
            size: 0,
            sizeFormatted: '',
            lastModified: 0,
        };
    }

    _toJsonObject(item) {
        return {
            path: item.path || '',
            name: item.name || '',
            url: item.url || '',
            thumbUrl: item.thumbUrl || '',
            size: item.size || 0,
        };
    }

    _formatItemScalar(item) {
        if (!item) return '';
        const mode = this.returnTypeValue || 'path';
        if (mode === 'url') {
            return String(item.url || item.downloadUrl || item.path || '');
        }
        if (mode === 'json') {
            return JSON.stringify(this._toJsonObject(item));
        }
        return String(item.path || '');
    }

    _itemsMatch(a, b) {
        if (!a || !b) return false;
        if (a.path && b.path && a.path === b.path) return true;
        if (a.url && b.url && a.url === b.url) return true;
        return this._formatItemScalar(a) === this._formatItemScalar(b);
    }

    _buildThumbUrl(path, version = null, scope = null) {
        const base = this.endpointsValue?.thumbUrl;
        if (!base || !path || !isSafeRelativePath(path)) return '';
        const profile = (scope && typeof scope.profile === 'string') ? scope.profile : this.profileValue;
        const volume = (scope && typeof scope.volume === 'string') ? scope.volume : (this.volumeValue || '');
        const params = new URLSearchParams({
            profile,
            path,
        });
        if (volume) params.set('volume', volume);
        const ver = Number(version || 0);
        if (Number.isFinite(ver) && ver > 0) {
            params.set('v', String(ver));
        }
        const sep = base.includes('?') ? '&' : '?';
        return `${base}${sep}${params.toString()}`;
    }

    _buildDownloadUrl(path, scope = null) {
        const base = this.endpointsValue?.downloadUrl;
        if (!base || !path || !isSafeRelativePath(path)) return '';
        const profile = (scope && typeof scope.profile === 'string') ? scope.profile : this.profileValue;
        const volume = (scope && typeof scope.volume === 'string') ? scope.volume : (this.volumeValue || '');
        const params = new URLSearchParams({
            profile,
            path,
            inline: '1',
        });
        if (volume) params.set('volume', volume);
        const sep = base.includes('?') ? '&' : '?';
        return `${base}${sep}${params.toString()}`;
    }

    switchTab(event) {
        const btn = event.currentTarget;
        const tab = btn?.dataset?.tab === 'library' ? 'library' : 'upload';
        this._activateTab(tab, false);
    }

    onTabKeydown(event) {
        if (event.isComposing || event.keyCode === 229 || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }
        let dirVal = '';
        let cur = this.element;
        while (cur && typeof cur.getAttribute === 'function') {
            const d = String(cur.getAttribute('dir') || '').trim().toLowerCase();
            if (d === 'rtl' || d === 'ltr') {
                dirVal = d;
                break;
            }
            cur = cur.parentElement;
        }
        if (!dirVal && typeof document !== 'undefined') {
            const docDir = String(document.documentElement?.getAttribute?.('dir') || '').trim().toLowerCase();
            if (docDir === 'rtl' || docDir === 'ltr') {
                dirVal = docDir;
            }
        }
        const isRtl = dirVal === 'rtl';
        let targetTab = null;
        if (event.key === 'ArrowRight') {
            targetTab = isRtl ? 'upload' : 'library';
        } else if (event.key === 'ArrowLeft') {
            targetTab = isRtl ? 'library' : 'upload';
        } else if (event.key === 'Home') {
            targetTab = 'upload';
        } else if (event.key === 'End') {
            targetTab = 'library';
        }
        if (!targetTab) return;
        event.preventDefault();
        this._activateTab(targetTab, true);
    }

    _activateTab(tab, focusTab) {
        this._activeTab = tab;

        if (this.hasTabUploadTarget) {
            const active = tab === 'upload';
            this.tabUploadTarget.classList.toggle('is-active', active);
            this.tabUploadTarget.setAttribute('aria-selected', active ? 'true' : 'false');
            this.tabUploadTarget.setAttribute('tabindex', active ? '0' : '-1');
            if (active && focusTab) this.tabUploadTarget.focus();
        }
        if (this.hasTabLibraryTarget) {
            const active = tab === 'library';
            this.tabLibraryTarget.classList.toggle('is-active', active);
            this.tabLibraryTarget.setAttribute('aria-selected', active ? 'true' : 'false');
            this.tabLibraryTarget.setAttribute('tabindex', active ? '0' : '-1');
            if (active && focusTab) this.tabLibraryTarget.focus();
        }
        if (this.hasUploadPanelTarget) {
            this.uploadPanelTarget.hidden = tab !== 'upload';
        }
        if (this.hasLibraryPanelTarget) {
            this.libraryPanelTarget.hidden = tab !== 'library';
        }
        if (this.hasRefreshBtnTarget) {
            this.refreshBtnTarget.hidden = tab !== 'library';
        }

        if (tab === 'library' && !this._libraryLoaded && !this._libraryLoading) {
            this.loadLibrary();
        }
    }

    refreshLibrary() {
        this.loadLibrary(true, 1, true);
    }

    _handleSiblingUploaded(event) {
        if (this._disconnected || !this.showLibraryValue) return;
        if (!this._libraryLoaded && !this._libraryLoading) return;
        const detail = event?.detail;
        if (!detail || detail.sourceElement === this.element || !detail.item) return;
        if (
            detail.profile === this.profileValue
            && (detail.volume || '') === (this.volumeValue || '')
            && (detail.path || '') === (this.pathValue || '')
        ) {
            const normalized = this._normalizeApiItem(detail.item, this.publicUrlPrefixValue || '');
            if (!normalized || normalized.path === '') return;
            if (this._libraryLoaded) {
                this._prependToLibrary(normalized);
            } else {
                this._pendingSiblingItems.push(normalized);
            }
        }
    }

    loadMoreLibrary() {
        if (this._libraryLoading || this._libraryPage >= this._libraryTotalPages) return;
        this.loadLibrary(true, this._libraryPage + 1);
    }

    async loadLibrary(force = false, page = 1, bypassServerCache = false) {
        if (!this.showLibraryValue || !this.hasLibraryGridTarget || this._disconnected) return;
        const listUrl = this.endpointsValue?.listUrl;
        if (!listUrl || !isSafeUrl(listUrl)) return;
        if (this._libraryLoading && !force) return;

        const targetPage = Math.max(1, Number(page) || 1);
        const isAppend = targetPage > 1 && this._libraryLoaded;
        if (this._libraryAbort) {
            try { this._libraryAbort.abort(); } catch (_) {}
            this._libraryAbort = null;
        }
        const seq = ++this._librarySeq;
        this._libraryLoading = true;
        this._libraryError = false;
        if (!isAppend) {
            this.libraryGridTarget.innerHTML = `<div class="liveux-fm-dz-empty">${escapeHtmlText(this.t('dropzone_widget.library_loading'))}</div>`;
        }

        let localAbortCtrl = null;
        try {
            const params = new URLSearchParams({
                profile: this.profileValue,
                path: this.pathValue || '',
                compact: '1',
                filesOnly: '1',
                type: 'file',
                perPage: '48',
                page: String(targetPage),
                sortBy: 'date',
                sortDir: 'desc',
                locale: this.localeValue || 'en',
            });
            if (this.recursiveLibraryValue) params.set('recursive', '1');
            if (this.volumeValue) params.set('volume', this.volumeValue);
            if (bypassServerCache && !isAppend) params.set('refresh', '1');

            const listSep = listUrl.includes('?') ? '&' : '?';
            const requestUrl = `${listUrl}${listSep}${params.toString()}`;
            let data;
            if (!force && !isAppend && inFlightLibraryFetches.has(requestUrl)) {
                data = await inFlightLibraryFetches.get(requestUrl);
            } else {
                const ctrl = ((!force && !isAppend) || typeof AbortController === 'undefined') ? null : new AbortController();
                if (ctrl) {
                    localAbortCtrl = ctrl;
                    this._libraryAbort = ctrl;
                }
                const fetchPromise = fetch(requestUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    signal: ctrl?.signal,
                }).then(async (res) => {
                    if (!res.ok) {
                        throw new Error('library_http_error');
                    }
                    return res.json().then((raw) => (raw && typeof raw === 'object' && !Array.isArray(raw) ? raw : {}));
                });
                if (!force && !isAppend) {
                    inFlightLibraryFetches.set(requestUrl, fetchPromise);
                    fetchPromise.finally(() => {
                        if (inFlightLibraryFetches.get(requestUrl) === fetchPromise) {
                            inFlightLibraryFetches.delete(requestUrl);
                        }
                    }).catch(() => {});
                }
                data = await fetchPromise;
            }
            if (seq !== this._librarySeq || this._disconnected) return;

            const safeData = data && typeof data === 'object' && !Array.isArray(data) ? data : {};
            const rawItems = Array.isArray(safeData.items)
                ? safeData.items
                : (Array.isArray(safeData.files) ? safeData.files : []);
            const publicPrefix = this.publicUrlPrefixValue || '';
            const normalizedPage = rawItems
                .filter((entry) => entry && typeof entry === 'object' && entry.kind !== 'folder')
                .map((entry) => this._normalizeApiItem(entry, publicPrefix))
                .filter((item) => item && item.path !== '');
            const priorPaths = isAppend ? new Set(this._libraryItems.map((it) => it.path)) : new Set();
            if (isAppend) {
                const seen = new Set(priorPaths);
                for (const item of normalizedPage) {
                    if (!seen.has(item.path)) {
                        seen.add(item.path);
                        this._libraryItems.push(item);
                    }
                }
            } else {
                this._libraryItems = normalizedPage;
            }
            const reportedTotal = Number(safeData.total);
            this._libraryTotal = Number.isFinite(reportedTotal) && reportedTotal >= this._libraryItems.length
                ? reportedTotal
                : this._libraryItems.length;
            this._libraryPage = Number.isFinite(Number(safeData.page)) && Number(safeData.page) >= 1 ? Number(safeData.page) : targetPage;
            this._libraryTotalPages = Number.isFinite(Number(safeData.totalPages)) && Number(safeData.totalPages) >= 1 ? Number(safeData.totalPages) : 1;
            this._libraryLoaded = true;
            const prependedPaths = new Set();
            if (this._pendingSiblingItems.length > 0) {
                const queued = this._pendingSiblingItems.splice(0);
                const existingPaths = new Set(this._libraryItems.map((it) => it.path));
                const prepended = new Map();
                for (const pendingItem of queued) {
                    const norm = this._normalizeApiItem(pendingItem, publicPrefix);
                    if (norm && norm.path !== '') {
                        if (!existingPaths.has(norm.path) && !prepended.has(norm.path)) {
                            this._libraryTotal += 1;
                        }
                        prepended.delete(norm.path);
                        prepended.set(norm.path, norm);
                        prependedPaths.add(norm.path);
                    }
                }
                if (prepended.size > 0) {
                    const head = Array.from(prepended.values()).reverse();
                    this._libraryItems = [...head, ...this._libraryItems.filter((it) => !prepended.has(it.path))];
                }
            }
            const firstNewIdx = isAppend
                ? this._libraryItems.findIndex((it) => !priorPaths.has(it.path) && !prependedPaths.has(it.path))
                : 0;
            const hadFocusInMore = isAppend
                && typeof document !== 'undefined'
                && Boolean(document.activeElement?.classList?.contains?.('liveux-fm-dz-lib-more'))
                && Boolean(this.libraryGridTarget?.contains?.(document.activeElement));
            this._libraryItemsVersion += 1;
            this._libraryLoading = false;
            this._libraryError = false;
            this._updateLibraryBadge();
            this._renderLibrary();
            if (hadFocusInMore && this.hasLibraryGridTarget) {
                const cards = this.libraryGridTarget.querySelectorAll?.('.liveux-fm-dz-lib-card') || [];
                const target = (firstNewIdx >= 0 ? cards[firstNewIdx] : null)
                    || this.libraryGridTarget.querySelector?.('.liveux-fm-dz-lib-more')
                    || (cards.length > 0 ? cards[cards.length - 1] : null)
                    || (this.hasRefreshBtnTarget ? this.refreshBtnTarget : null)
                    || (this.hasTabLibraryTarget ? this.tabLibraryTarget : null);
                target?.focus?.({ preventScroll: true });
            }
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (seq !== this._librarySeq || this._disconnected) return;
            if (!isAppend) {
                this._libraryError = true;
                this.libraryGridTarget.innerHTML = `<div class="liveux-fm-dz-empty is-error">${escapeHtmlText(this.t('dropzone_widget.library_error'))}</div>`;
            } else {
                this._showAlert(this.t('dropzone_widget.library_error'));
            }
        } finally {
            if (localAbortCtrl && this._libraryAbort === localAbortCtrl) {
                this._libraryAbort = null;
            }
            if (seq === this._librarySeq && !this._disconnected) {
                this._libraryLoading = false;
            }
        }
    }

    _normalizeApiItem(raw, publicPrefix = '', scope = null) {
        if (!raw || typeof raw !== 'object') return null;
        const path = String(raw.path || '').trim();
        if (!path || !isSafeRelativePath(path)) return null;
        const name = String(raw.name || basenameOf(path));
        const ext = String(raw.extension || getExtension(name)).toLowerCase();
        const isImage = typeof raw.isImage === 'boolean' ? raw.isImage : IMAGE_EXTENSIONS.has(ext);
        const lastModified = Number(raw.lastModified || 0);
        const size = Number(raw.size || 0);
        const sizeFormatted = typeof raw.sizeFormatted === 'string' && raw.sizeFormatted !== ''
            ? raw.sizeFormatted
            : this._formatBytes(size);

        let rawUrl = String(raw.url || '');
        if (!rawUrl && publicPrefix) {
            const encodedPath = path.split('/').map((seg) => encodeURIComponent(seg)).join('/');
            rawUrl = `${publicPrefix.replace(/\/+$/, '')}/${encodedPath}`;
        }
        const url = isSafeUrl(rawUrl) ? rawUrl : this._buildDownloadUrl(path, scope);
        const rawThumb = String(raw.thumbUrl || '');
        const thumbUrl = isSafeUrl(rawThumb) ? rawThumb : (isImage ? this._buildThumbUrl(path, lastModified, scope) : '');

        return {
            path,
            name,
            extension: ext,
            isImage,
            url,
            thumbUrl,
            size,
            sizeFormatted,
            lastModified,
        };
    }

    _updateLibraryBadge() {
        if (!this.hasLibraryCountTarget) return;
        const count = Math.max(Number(this._libraryTotal || 0), this._libraryItems.length);
        this.libraryCountTarget.textContent = String(count);
        this.libraryCountTarget.hidden = count === 0;
    }

    _renderLibrary() {
        if (!this.hasLibraryGridTarget || !this._libraryLoaded || this._libraryLoading || this._libraryError || this._disconnected) return;
        if (this._libraryItems.length === 0) {
            this._libraryRenderedVersion = this._libraryItemsVersion;
            this._libraryRenderedLocked = this._isLocked() || this._uploading;
            this.libraryGridTarget.innerHTML = `<div class="liveux-fm-dz-empty">${escapeHtmlText(this.t('dropzone_widget.library_empty'))}</div>`;
            return;
        }

        const locked = this._isLocked() || this._uploading;
        const selPaths = new Set();
        const selUrls = new Set();
        const selScalars = new Set();
        for (const sel of this._selectedItems) {
            if (!sel) continue;
            if (sel.path) selPaths.add(sel.path);
            if (sel.url) selUrls.add(sel.url);
            selScalars.add(this._formatItemScalar(sel));
        }
        const isItemSelected = (item) => {
            if (!item) return false;
            if (item.path && selPaths.has(item.path)) return true;
            if (item.url && selUrls.has(item.url)) return true;
            return selScalars.has(this._formatItemScalar(item));
        };
        if (
            this._libraryRenderedVersion === this._libraryItemsVersion
            && this._libraryRenderedLocked === locked
            && typeof this.libraryGridTarget.querySelectorAll === 'function'
        ) {
            const cards = this.libraryGridTarget.querySelectorAll('.liveux-fm-dz-lib-card');
            if (cards.length === this._libraryItems.length) {
                for (let idx = 0; idx < this._libraryItems.length; idx += 1) {
                    const card = cards[idx];
                    const item = this._libraryItems[idx];
                    const isSelected = isItemSelected(item);
                    card.classList.toggle('is-selected', isSelected);
                    card.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                    const thumbEl = typeof card.querySelector === 'function' ? card.querySelector('.liveux-fm-dz-lib-thumb') : null;
                    if (thumbEl && typeof thumbEl.querySelector === 'function') {
                        const existingCheck = thumbEl.querySelector('.liveux-fm-dz-lib-check');
                        if (isSelected && !existingCheck && typeof document !== 'undefined' && typeof document.createElement === 'function') {
                            const span = document.createElement('span');
                            span.className = 'liveux-fm-dz-lib-check';
                            span.setAttribute('aria-hidden', 'true');
                            span.innerHTML = '&#10003;';
                            thumbEl.appendChild(span);
                        } else if (!isSelected && existingCheck) {
                            existingCheck.remove();
                        }
                    }
                }
                return;
            }
        }

        const html = this._libraryItems.map((item, idx) => {
            const isSelected = isItemSelected(item);
            const thumb = item.isImage && item.thumbUrl && isSafeUrl(item.thumbUrl)
                ? `<img src="${escapeHtmlText(item.thumbUrl)}" alt="${escapeHtmlText(item.name)}" loading="lazy" class="liveux-fm-dz-lib-img">`
                : `<span class="liveux-fm-dz-lib-ext">${escapeHtmlText((item.extension || 'FILE').toUpperCase().slice(0, 5))}</span>`;

            return `<button type="button" class="liveux-fm-dz-lib-card${isSelected ? ' is-selected' : ''}" data-index="${idx}" data-action="click->liveux--file-manager-bundle--dropzone#selectFromLibrary" ${locked ? 'disabled' : ''} title="${escapeHtmlText(item.name)}" aria-pressed="${isSelected ? 'true' : 'false'}">
                <span class="liveux-fm-dz-lib-thumb">${thumb}${isSelected ? '<span class="liveux-fm-dz-lib-check" aria-hidden="true">&#10003;</span>' : ''}</span>
                <span class="liveux-fm-dz-lib-name">${escapeHtmlText(item.name)}</span>
            </button>`;
        }).join('');

        const remainingLib = Math.max(0, this._libraryTotal - this._libraryItems.length);
        const moreLabel = remainingLib > 0 ? `+ ${remainingLib}` : '…';
        const moreBtn = this._libraryPage < this._libraryTotalPages
            ? `<button type="button" class="liveux-fm-dz-lib-more" aria-label="${escapeHtmlText(`${this.t('dropzone_widget.tab_library')} (${moreLabel})`)}" data-action="click->liveux--file-manager-bundle--dropzone#loadMoreLibrary">${escapeHtmlText(moreLabel)}</button>`
            : '';

        this.libraryGridTarget.innerHTML = html + moreBtn;
        this._libraryRenderedVersion = this._libraryItemsVersion;
        this._libraryRenderedLocked = locked;
    }

    selectFromLibrary(event) {
        if (this._isLocked() || this._uploading) return;
        const idx = Number(event.currentTarget?.dataset?.index);
        if (!Number.isInteger(idx) || idx < 0 || idx >= this._libraryItems.length) return;
        const item = this._libraryItems[idx];
        this._clearAlert();
        this._applySelection(item, 'library');
    }

    openFileDialog(event) {
        if (event && this.hasFileInputTarget && event.target === this.fileInputTarget) return;
        if (event && event.target && typeof event.target.closest === 'function' && event.target.closest('button')) return;
        if (!this.canUploadValue || this._isLocked() || this._uploading) return;
        if (this.hasFileInputTarget) {
            this.fileInputTarget.value = '';
            this.fileInputTarget.click();
        }
    }

    onDropAreaKeydown(event) {
        if (event.key === 'Enter' || event.key === ' ') {
            if (this.hasFileInputTarget && event.target === this.fileInputTarget) return;
            if (event.target && typeof event.target.closest === 'function' && event.target.closest('button')) return;
            event.preventDefault();
            this.openFileDialog(event);
        }
    }

    onDragEnter(event) {
        event.preventDefault();
        if (!this.canUploadValue || this._isLocked() || this._uploading) return;
        this._dragDepth += 1;
        if (this.hasDropAreaTarget) {
            this.dropAreaTarget.classList.add('is-dragover');
        }
    }

    onDragOver(event) {
        event.preventDefault();
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = (this.canUploadValue && !this._isLocked() && !this._uploading) ? 'copy' : 'none';
        }
    }

    onDragLeave(event) {
        event.preventDefault();
        this._dragDepth = Math.max(0, this._dragDepth - 1);
        if (this._dragDepth === 0 && this.hasDropAreaTarget) {
            this.dropAreaTarget.classList.remove('is-dragover');
        }
    }

    onDrop(event) {
        event.preventDefault();
        this._dragDepth = 0;
        if (this.hasDropAreaTarget) {
            this.dropAreaTarget.classList.remove('is-dragover');
        }
        if (!this.canUploadValue || this._isLocked() || this._uploading) return;
        const files = this._extractDroppedFiles(event.dataTransfer);
        if (files.length > 0) {
            this._handleFiles(files);
        }
    }

    _extractDroppedFiles(dataTransfer) {
        if (!dataTransfer) return [];
        const items = dataTransfer.items;
        if (items && items.length > 0) {
            const out = [];
            for (const item of Array.from(items)) {
                if (!item || item.kind !== 'file') continue;
                if (typeof item.webkitGetAsEntry === 'function') {
                    const entry = item.webkitGetAsEntry();
                    if (entry && entry.isDirectory) continue;
                }
                const f = typeof item.getAsFile === 'function' ? item.getAsFile() : null;
                if (f) out.push(f);
            }
            return out;
        }
        return dataTransfer.files ? Array.from(dataTransfer.files) : [];
    }

    onFileInputChange(event) {
        if (!this.canUploadValue || this._isLocked() || this._uploading) return;
        const files = event.target?.files ? Array.from(event.target.files) : [];
        if (files.length > 0) {
            this._handleFiles(files);
        }
        if (this.hasFileInputTarget) {
            this.fileInputTarget.value = '';
        }
    }

    async _handleFiles(files) {
        if (this._uploading) return;
        this._clearAlert();
        const queue = this.multipleValue ? files : files.slice(0, 1);
        const currentTotal = this._selectedItems.length + (Array.isArray(this._queuedFiles) ? this._queuedFiles.length : 0);
        const remaining = (this.multipleValue && this.maxFilesValue > 0)
            ? (this.maxFilesValue - currentTotal)
            : Infinity;

        if (remaining <= 0) {
            this._showAlert(this.t('dropzone_widget.max_files_reached', { '%max%': this.maxFilesValue }));
            return;
        }

        const validFiles = [];
        const errors = [];
        for (const file of queue) {
            const error = this._validateFile(file);
            if (error) {
                errors.push(this.multipleValue && file?.name ? `${file.name}: ${error}` : error);
                if (!this.multipleValue) {
                    this._showAlert(errors.join(' '));
                    return;
                }
                continue;
            }
            if (validFiles.length >= remaining) {
                errors.push(this.t('dropzone_widget.max_files_reached', { '%max%': this.maxFilesValue }));
                break;
            }
            validFiles.push(file);
        }
        if (validFiles.length === 0) {
            if (errors.length > 0) this._showAlert(errors.join(' '));
            return;
        }

        if (this.autoUploadValue === false) {
            this._enqueueFiles(validFiles, errors);
            return;
        }

        const runId = ++this._uploadRunId;
        this._uploading = true;
        this._uploadAborted = false;
        this._setProgressVisible(true);
        this._renderSelected();
        this._renderLibrary();
        this._emitQueueChange();

        const uploadScope = this._captureUploadScope();
        try {
            for (const file of validFiles) {
                if (this._isRunCancelled(runId)) break;
                this._updateProgress(file.name, 0);
                try {
                    const uploaded = await this._uploadSingleFile(file, runId, uploadScope);
                    if (this._isRunCancelled(runId)) break;
                    if (!uploaded) {
                        throw new Error(this.t('errors.upload_failed'));
                    }
                    this._recordSessionUpload(uploaded, uploadScope);
                    if (this._matchesUploadScope(uploadScope)) {
                        this._prependToLibrary(uploaded);
                        if (this._applySelection(uploaded, 'upload') === false) {
                            errors.push(this.t('dropzone_widget.max_files_reached', { '%max%': this.maxFilesValue }));
                        }
                    }
                    this._dispatchUploadedEvent(uploaded, uploadScope);
                } catch (err) {
                    if (this._isRunCancelled(runId)) break;
                    const msg = (err && err.message) ? err.message : this.t('errors.upload_failed');
                    errors.push(this.multipleValue && file?.name ? `${file.name}: ${msg}` : msg);
                    if (!this.multipleValue) break;
                }
            }
            if (errors.length > 0 && !this._uploadAborted && !this._disconnected && this._uploadRunId === runId) {
                this._showAlert(errors.join(' '));
            }
        } finally {
            if (this._uploadRunId === runId) {
                this._uploading = false;
                this._activeXhr = null;
                this._activeAbortController = null;
                this._activePresignToken = null;
                this._activePresignMeta = null;
                this._activeChunkUpload = null;
                if (!this._disconnected) {
                    this._setProgressVisible(false);
                    this._renderSelected();
                    this._renderLibrary();
                }
                this._emitQueueChange();
            }
        }
    }

    _enqueueFiles(validFiles, validationErrors = []) {
        if (!Array.isArray(this._queuedFiles)) {
            this._queuedFiles = [];
        }
        this._bindFormReset(this.hasInputTarget ? this.inputTarget : null);

        let clearedSelected = false;
        if (!this.multipleValue) {
            this._clearQueuedFiles();
            if (this._selectedItems.length > 0) {
                this._selectedItems = [];
                clearedSelected = true;
            }
        }

        for (const file of validFiles) {
            const name = String(file?.name || 'file');
            const ext = getExtension(name);
            const mime = String(file?.type || '').toLowerCase();
            const isImage = IMAGE_EXTENSIONS.has(ext) || mime.startsWith('image/');
            let previewUrl = '';
            if (isImage && typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
                try {
                    previewUrl = URL.createObjectURL(file);
                } catch (_) {
                    previewUrl = '';
                }
            }
            this._queuedFiles.push({
                id: `q-${++this._queueIdSeq}`,
                file,
                name,
                extension: ext,
                isImage,
                size: Number(file?.size) || 0,
                sizeFormatted: this._formatBytes(Number(file?.size) || 0),
                previewUrl,
                error: '',
            });
        }

        if (validationErrors.length > 0) {
            this._showAlert(validationErrors.join(' '));
        }
        if (clearedSelected) {
            this._commitValue('queue');
        } else {
            this._renderSelected();
            this._emitQueueChange();
        }
    }

    _recordSessionUpload(uploaded, scope = null) {
        if (!uploaded) return;
        if (!Array.isArray(this._sessionUploadedItems)) {
            this._sessionUploadedItems = [];
        }
        const token = typeof uploaded._rollbackToken === 'string' ? uploaded._rollbackToken : '';
        const nextScope = scope || this._captureUploadScope();
        const existingIdx = this._sessionUploadedItems.findIndex(
            (entry) => entry?.item
                && (entry.scope?.profile ?? '') === nextScope.profile
                && (entry.scope?.volume ?? '') === nextScope.volume
                && this._itemsMatch(entry.item, uploaded),
        );
        const record = { item: uploaded, rollbackToken: token, scope: nextScope };
        if (existingIdx >= 0) {
            this._sessionUploadedItems[existingIdx] = record;
        } else {
            this._sessionUploadedItems.push(record);
        }
    }

    _captureUploadScope() {
        return {
            profile: this.profileValue,
            volume: this.volumeValue || '',
            path: this.pathValue || '',
            publicUrlPrefix: this.publicUrlPrefixValue || '',
        };
    }

    _matchesUploadScope(scope) {
        if (!scope) return true;
        return scope.profile === this.profileValue
            && scope.volume === (this.volumeValue || '')
            && scope.path === (this.pathValue || '');
    }

    _dispatchUploadedEvent(uploaded, scope = null) {
        const effectiveScope = scope || this._captureUploadScope();
        if (typeof document !== 'undefined' && typeof document.dispatchEvent === 'function') {
            document.dispatchEvent(new CustomEvent('liveux-fm:dropzone-uploaded', {
                detail: {
                    profile: effectiveScope.profile,
                    volume: effectiveScope.volume,
                    path: effectiveScope.path,
                    item: uploaded,
                    sourceElement: this.element,
                },
            }));
        }
    }

    async uploadPending() {
        if (!Array.isArray(this._queuedFiles) || this._queuedFiles.length === 0) {
            return {
                ok: true,
                uploaded: [],
                items: [...this._selectedItems],
                rollbackTokens: this.getSessionRollbackTokens(),
            };
        }
        if (!this.canUploadValue || this._isLocked()) {
            return {
                ok: false,
                error: this.t('dropzone_widget.access_denied'),
                uploaded: [],
                items: [...this._selectedItems],
                remaining: [...this._queuedFiles],
                rollbackTokens: this.getSessionRollbackTokens(),
            };
        }
        if (this._uploading) {
            return {
                ok: false,
                error: this.t('dropzone_widget.uploading'),
                uploaded: [],
                items: [...this._selectedItems],
                remaining: [...this._queuedFiles],
                rollbackTokens: this.getSessionRollbackTokens(),
            };
        }

        this._clearAlert();
        const snapshot = [...this._queuedFiles];
        const newlyUploaded = [];
        const errors = [];
        const runId = ++this._uploadRunId;
        this._uploading = true;
        this._uploadAborted = false;
        this._setProgressVisible(true);
        this._renderSelected();
        this._renderLibrary();
        this._emitQueueChange();

        const uploadScope = this._captureUploadScope();
        try {
            for (const entry of snapshot) {
                if (this._isRunCancelled(runId)) break;
                const currentIdx = this._queuedFiles.findIndex((q) => q.id === entry.id);
                if (currentIdx < 0) continue;

                entry.error = '';
                this._updateProgress(entry.name, 0);
                try {
                    const uploaded = await this._uploadSingleFile(entry.file, runId, uploadScope);
                    if (this._isRunCancelled(runId)) break;
                    if (!uploaded) {
                        throw new Error(this.t('errors.upload_failed'));
                    }
                    const removeIdx = this._queuedFiles.findIndex((q) => q.id === entry.id);
                    if (removeIdx >= 0) {
                        const [doneEntry] = this._queuedFiles.splice(removeIdx, 1);
                        this._revokeQueuedPreview(doneEntry);
                    }
                    this._recordSessionUpload(uploaded, uploadScope);
                    newlyUploaded.push(uploaded);
                    if (this._matchesUploadScope(uploadScope)) {
                        this._prependToLibrary(uploaded);
                        if (this._applySelection(uploaded, 'upload') === false) {
                            errors.push(this.t('dropzone_widget.max_files_reached', { '%max%': this.maxFilesValue }));
                        }
                    }
                    this._dispatchUploadedEvent(uploaded, uploadScope);
                } catch (err) {
                    if (this._isRunCancelled(runId)) break;
                    const msg = (err && err.message) ? err.message : this.t('errors.upload_failed');
                    entry.error = msg;
                    errors.push(this.multipleValue && entry.name ? `${entry.name}: ${msg}` : msg);
                    this._patchQueuedError(entry.id, msg);
                    if (!this.multipleValue) break;
                }
            }
        } finally {
            if (this._uploadRunId === runId) {
                this._uploading = false;
                this._activeXhr = null;
                this._activeAbortController = null;
                this._activePresignToken = null;
                this._activePresignMeta = null;
                this._activeChunkUpload = null;
                if (!this._disconnected) {
                    this._setProgressVisible(false);
                    this._renderSelected();
                    this._renderLibrary();
                }
                this._emitQueueChange();
            }
        }

        const cancelled = this._isRunCancelled(runId);
        if (!cancelled && errors.length === 0 && this._queuedFiles.length === 0) {
            return {
                ok: true,
                uploaded: newlyUploaded,
                items: [...this._selectedItems],
                rollbackTokens: this.getSessionRollbackTokens(),
            };
        }

        const combinedError = errors.length > 0
            ? (newlyUploaded.length > 0 && this._queuedFiles.length > 0
                ? `${this.t('dropzone_widget.upload_partial_error')} ${errors.join(' ')}`
                : errors.join(' '))
            : this.t('errors.upload_failed');

        if (!cancelled && combinedError && !this._disconnected) {
            this._showAlert(combinedError);
        }

        return {
            ok: false,
            aborted: cancelled,
            error: combinedError,
            uploaded: newlyUploaded,
            items: [...this._selectedItems],
            remaining: [...this._queuedFiles],
            rollbackTokens: this.getSessionRollbackTokens(),
        };
    }

    async rollbackSessionUploads() {
        if (this._rollingBack) {
            return { ok: false, deleted: 0, results: [], error: this.t('errors.upload_failed') };
        }
        if (this._uploading) {
            this.cancelUpload();
        }
        const entries = Array.isArray(this._sessionUploadedItems) ? [...this._sessionUploadedItems] : [];
        const withTokens = entries.filter((e) => typeof e?.rollbackToken === 'string' && e.rollbackToken !== '');
        if (withTokens.length === 0) {
            return { ok: true, deleted: 0, results: [] };
        }

        const rollbackUrl = this.endpointsValue?.rollbackUrl;
        if (!rollbackUrl || !isSafeUrl(rollbackUrl)) {
            return { ok: false, deleted: 0, results: [], error: this.t('errors.upload_failed') };
        }

        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (this.csrfTokenValue) {
            headers['X-LiveUX-FM-CSRF'] = this.csrfTokenValue;
        }

        this._rollingBack = true;
        const rollbackSeq = (this._rollbackSeq = (this._rollbackSeq || 0) + 1);
        const rollbackAbort = typeof AbortController === 'function' ? new AbortController() : null;
        this._rollbackAbort = rollbackAbort;
        const BATCH_SIZE = 50;
        const allResults = [];
        const rolledBackTokens = new Set();
        const rolledBackPaths = new Set();
        let totalDeleted = 0;
        let allOk = true;
        let wasAborted = false;
        let lastError = '';

        try {
            const groupsByProfile = new Map();
            for (const entry of withTokens) {
                const entryProfile = (entry.scope && typeof entry.scope.profile === 'string') ? entry.scope.profile : this.profileValue;
                if (!groupsByProfile.has(entryProfile)) {
                    groupsByProfile.set(entryProfile, []);
                }
                groupsByProfile.get(entryProfile).push(entry);
            }

            const matchesVisibleScope = (entry) => {
                if (!entry?.scope) return true;
                return entry.scope.profile === this.profileValue
                    && entry.scope.volume === (this.volumeValue || '');
            };

            for (const [groupProfile, groupEntries] of groupsByProfile.entries()) {
                for (let offset = 0; offset < groupEntries.length; offset += BATCH_SIZE) {
                    if (this._disconnected || rollbackAbort?.signal?.aborted) {
                        allOk = false;
                        wasAborted = true;
                        break;
                    }
                    const chunk = groupEntries.slice(offset, offset + BATCH_SIZE);
                    const res = await fetch(rollbackUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        signal: rollbackAbort?.signal,
                        headers,
                        body: JSON.stringify({
                            profile: groupProfile,
                            rollbackTokens: chunk.map((e) => e.rollbackToken),
                        }),
                    });
                    let jsonValid = true;
                    const data = await res.json().catch(() => {
                        jsonValid = false;
                        return null;
                    });
                    if (this._disconnected || rollbackAbort?.signal?.aborted) {
                        allOk = false;
                        wasAborted = true;
                        break;
                    }
                    const isObj = Boolean(data && typeof data === 'object' && !Array.isArray(data));
                    const chunkResults = isObj && Array.isArray(data.results) ? data.results : [];
                    allResults.push(...chunkResults);
                    totalDeleted += isObj ? Number(data.deleted || 0) : 0;
                    if (!res.ok || !jsonValid || !isObj || data.ok !== true) {
                        allOk = false;
                        if (isObj && typeof data.error === 'string' && data.error !== '') {
                            lastError = data.error;
                        }
                    }

                    for (let i = 0; i < chunk.length; i += 1) {
                        const r = chunkResults[i];
                        if (r && r.ok !== false) {
                            rolledBackTokens.add(chunk[i].rollbackToken);
                            if (matchesVisibleScope(chunk[i])) {
                                const p = r.path || chunk[i].item?.path || '';
                                if (p) rolledBackPaths.add(p);
                            }
                        }
                    }
                    if (chunkResults.length === 0 && res.ok && jsonValid && isObj && data.ok === true) {
                        for (const entry of chunk) {
                            rolledBackTokens.add(entry.rollbackToken);
                            if (matchesVisibleScope(entry) && entry.item?.path) {
                                rolledBackPaths.add(entry.item.path);
                            }
                        }
                    }
                }
                if (this._disconnected || rollbackAbort?.signal?.aborted) {
                    break;
                }
            }

            const out = {
                ok: allOk,
                deleted: totalDeleted,
                results: allResults,
            };
            if (wasAborted) {
                out.aborted = true;
            }
            if (!allOk && lastError) {
                out.error = lastError;
            }
            return out;
        } catch (err) {
            const aborted = Boolean(rollbackAbort?.signal?.aborted || err?.name === 'AbortError');
            return {
                ok: false,
                aborted,
                deleted: totalDeleted,
                results: allResults,
                error: aborted ? '' : ((err && err.message) ? err.message : this.t('errors.upload_network')),
            };
        } finally {
            if (this._rollbackAbort === rollbackAbort) {
                this._rollbackAbort = null;
            }
            if (this._rollbackSeq === rollbackSeq) {
                this._rollingBack = false;
            }
            const skipUiReconcile = this._disconnected || Boolean(rollbackAbort?.signal?.aborted) || this._rollbackSeq !== rollbackSeq;
            if (!skipUiReconcile && (rolledBackTokens.size > 0 || rolledBackPaths.size > 0)) {
                this._sessionUploadedItems = this._sessionUploadedItems.filter(
                    (e) => !e?.rollbackToken || !rolledBackTokens.has(e.rollbackToken),
                );
                const prevSelectedLen = this._selectedItems.length;
                this._selectedItems = this._selectedItems.filter((it) => !rolledBackPaths.has(it.path));
                if (this._libraryLoaded && this._libraryItems.length > 0) {
                    const prevLibLen = this._libraryItems.length;
                    this._libraryItems = this._libraryItems.filter((it) => !rolledBackPaths.has(it.path));
                    const removedLib = prevLibLen - this._libraryItems.length;
                    if (removedLib > 0) {
                        this._libraryTotal = Math.max(0, Number(this._libraryTotal || 0) - removedLib);
                        this._libraryItemsVersion += 1;
                        this._updateLibraryBadge();
                    }
                }
                if (prevSelectedLen !== this._selectedItems.length) {
                    this._commitValue('rollback');
                } else {
                    this._renderSelected();
                    this._renderLibrary();
                    this._emitQueueChange();
                }
            }
        }
    }

    _isDirectUploadEligible(file, checkMaxSize = true) {
        const cfg = this.directUploadValue || {};
        if (!cfg.enabled) return false;
        if (cfg.volumeDrivers && typeof cfg.volumeDrivers === 'object') {
            if (Array.isArray(cfg.volumeDrivers)) {
                return false;
            }
            const vol = this.volumeValue || '';
            if (!Object.prototype.hasOwnProperty.call(cfg.volumeDrivers, vol) || cfg.volumeDrivers[vol] !== 'AwsS3') {
                return false;
            }
        } else if (cfg.driver !== 'AwsS3') {
            return false;
        }
        if (!file || typeof file.size !== 'number' || file.size <= 0) return false;
        const presignUrl = this.endpointsValue?.presignUrl;
        const presignCompleteUrl = this.endpointsValue?.presignCompleteUrl;
        if (!presignUrl || !presignCompleteUrl || !isSafeUrl(presignUrl) || !isSafeUrl(presignCompleteUrl)) return false;
        const ext = getExtension(file.name);
        const mime = String(file.type || '').toLowerCase();
        if (ext === 'svg' || mime.includes('svg')) return false;
        if (file.size < (Number(cfg.minSize) || 0)) return false;
        if (checkMaxSize && Number(cfg.maxSize) > 0 && file.size > Number(cfg.maxSize)) return false;
        if (cfg.serverSideImages && (mime.startsWith('image/') || IMAGE_EXTENSIONS.has(ext))) {
            return false;
        }
        return true;
    }

    _validateFile(file) {
        const directEligible = this._isDirectUploadEligible(file, false);
        const fileName = String(file?.name || '');
        const actualLabel = this._formatBytes(file?.size || 0);
        const typeLabel = String(file?.type || getExtension(fileName) || 'unknown');

        if (directEligible) {
            const directMax = Number(this.directUploadValue?.maxSize || 0);
            if (directMax > 0 && file.size > directMax) {
                return this.t('errors.file_too_large', {
                    '%name%': fileName,
                    '%actual%': actualLabel,
                    '%max%': this._formatBytes(directMax),
                });
            }
        } else if (this.maxSizeValue > 0 && file.size > this.maxSizeValue) {
            const label = this.maxSizeLabelValue || this._formatBytes(this.maxSizeValue);
            return this.t('errors.file_too_large', {
                '%name%': fileName,
                '%actual%': actualLabel,
                '%max%': label,
            });
        }

        const deny = Array.isArray(this.uploadDenyValue) ? this.uploadDenyValue : [];
        for (const rule of deny) {
            if (matchesMimeOrExtRule(file, rule)) {
                return this.t('errors.file_type_denied', { '%name%': fileName, '%type%': typeLabel });
            }
        }

        const allow = Array.isArray(this.uploadAllowValue) ? this.uploadAllowValue : [];
        if (allow.length > 0) {
            const clientMime = String(file?.type || '').split(';')[0].trim().toLowerCase();
            const hasMimeRule = allow.some((rule) => String(rule || '').includes('/'));
            // When the browser omits File.type (common for AVIF/HEIC/WebP/Office files on some OSes),
            // let the server's finfo magic-byte validator decide if MIME rules are configured.
            if (clientMime !== '' || !hasMimeRule) {
                const allowed = allow.some((rule) => matchesMimeOrExtRule(file, rule));
                if (!allowed) {
                    return this.t('errors.file_type_denied', { '%name%': fileName, '%type%': typeLabel });
                }
            }
        }

        return null;
    }

    _isRunCancelled(runId) {
        return this._disconnected || this._uploadAborted || (runId !== undefined && this._uploadRunId !== runId);
    }

    async _uploadSingleFile(file, runId, scope = null) {
        const uploadScope = scope || this._captureUploadScope();
        if (this._isDirectUploadEligible(file, true)) {
            try {
                return await this._uploadDirectS3(file, runId, uploadScope);
            } catch (err) {
                if (this._isRunCancelled(runId)) throw err;
                const fallback = this.directUploadValue?.fallbackToServer !== false;
                if (!fallback || err?.noFallback) {
                    throw err;
                }
                if (this.maxSizeValue > 0 && file.size > this.maxSizeValue) {
                    const label = this.maxSizeLabelValue || this._formatBytes(this.maxSizeValue);
                    throw new Error(this.t('errors.file_too_large', {
                        '%name%': String(file?.name || ''),
                        '%actual%': this._formatBytes(file?.size || 0),
                        '%max%': label,
                    }));
                }
            }
        }

        if (this._isRunCancelled(runId)) throw new Error('aborted');
        const chunkCfg = this.chunkConfigValue || {};
        const chunkSize = Math.max(262144, Number(chunkCfg.size) || 2097152);
        if (chunkCfg.enabled && file.size > chunkSize) {
            return this._uploadChunked(file, chunkSize, runId, uploadScope);
        }

        return this._uploadServerSingle(file, runId, uploadScope);
    }

    async _uploadDirectS3(file, runId, scope = null) {
        if (this._isRunCancelled(runId)) throw new Error('aborted');
        const uploadScope = scope || this._captureUploadScope();
        const uploadProfile = uploadScope.profile;
        const uploadVolume = uploadScope.volume;
        const uploadPath = uploadScope.path;
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (this.csrfTokenValue) headers['X-LiveUX-FM-CSRF'] = this.csrfTokenValue;

        const presignUrl = this.endpointsValue?.presignUrl;
        if (!presignUrl || !isSafeUrl(presignUrl)) {
            throw new Error(this.t('errors.upload_failed'));
        }
        const initCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        this._activeAbortController = initCtrl;
        let initRes;
        try {
            initRes = await fetch(presignUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                signal: initCtrl?.signal,
                body: JSON.stringify({
                    profile: uploadProfile,
                    volume: uploadVolume,
                    path: uploadPath,
                    filename: file.name,
                    size: file.size,
                    mime: file.type || '',
                }),
            });
        } finally {
            if (this._activeAbortController === initCtrl) this._activeAbortController = null;
        }
        const rawInitData = await initRes.json().catch(() => null);
        const isInitObj = Boolean(rawInitData && typeof rawInitData === 'object' && !Array.isArray(rawInitData));
        const initData = isInitObj ? rawInitData : {};
        if (!initRes.ok || !isInitObj || initData.ok !== true) {
            const err = new Error(initData.error || this.t('errors.upload_failed'));
            const canFallback = initData.code === 'errors.direct_upload_unsupported' || initRes.status >= 500 || initRes.status === 404;
            if (!canFallback) err.noFallback = true;
            throw err;
        }

        const token = String(initData.completionToken || '');
        const presignMeta = { token, profile: uploadProfile, volume: uploadVolume };
        if (this._isRunCancelled(runId)) {
            if (token) this._sendPresignAbort(presignMeta, this._disconnected);
            throw new Error('aborted');
        }
        this._activePresignToken = token;
        this._activePresignMeta = presignMeta;
        const completedParts = [];

        try {
            if (initData.mode === 'multipart' && Array.isArray(initData.parts) && initData.parts.length > 0) {
                const partSize = Math.max(5242880, Number(initData.partSize) || 10485760);
                let uploadedBase = 0;
                for (const part of initData.parts) {
                    if (this._isRunCancelled(runId)) throw new Error('aborted');
                    const partNum = Number(part.partNumber);
                    const start = (partNum - 1) * partSize;
                    if (!Number.isInteger(partNum) || partNum < 1 || start >= file.size) {
                        throw new Error(this.t('errors.upload_failed'));
                    }
                    const end = Math.min(file.size, start + partSize);
                    const blob = file.slice(start, end);
                    const partUrl = part.uploadUrl || part.url || '';
                    const etag = await this._putBlobToSignedUrl(
                        partUrl,
                        blob,
                        part.headers || {},
                        (loaded) => {
                            if (this._isRunCancelled(runId)) return;
                            const pct = Math.min(99, Math.round(((uploadedBase + loaded) / Math.max(1, file.size)) * 100));
                            this._updateProgress(file.name, pct);
                        },
                        runId,
                    );
                    if (!etag) {
                        throw new Error(this.t('errors.cloud_cors_failed'));
                    }
                    uploadedBase += blob.size;
                    completedParts.push({ partNumber: partNum, etag });
                }
            } else {
                if (this._isRunCancelled(runId)) throw new Error('aborted');
                const singleUrl = initData.uploadUrl || initData.url || '';
                await this._putBlobToSignedUrl(
                    singleUrl,
                    file,
                    initData.headers || {},
                    (loaded, total) => {
                        if (this._isRunCancelled(runId)) return;
                        const pct = Math.min(99, Math.round((loaded / Math.max(1, total || file.size)) * 100));
                        this._updateProgress(file.name, pct);
                    },
                    runId,
                );
            }

            if (this._isRunCancelled(runId)) throw new Error('aborted');
            const presignCompleteUrl = this.endpointsValue?.presignCompleteUrl;
            if (!presignCompleteUrl || !isSafeUrl(presignCompleteUrl)) {
                throw new Error(this.t('errors.upload_failed'));
            }
            const compCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
            this._activeAbortController = compCtrl;
            let compRes;
            try {
                compRes = await fetch(presignCompleteUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers,
                    signal: compCtrl?.signal,
                    body: JSON.stringify({
                        profile: uploadProfile,
                        volume: uploadVolume,
                        completionToken: token,
                        parts: completedParts.length > 0 ? completedParts : undefined,
                    }),
                });
            } catch (fetchErr) {
                if (this._isRunCancelled(runId)) throw fetchErr;
                // Completion may have succeeded on the server before the network drop: never duplicate via server fallback or prematurely abort.
                if (this._activePresignToken === token) {
                    this._activePresignToken = null;
                    this._activePresignMeta = null;
                }
                const netErr = new Error(this.t('errors.upload_network'));
                netErr.noFallback = true;
                throw netErr;
            } finally {
                if (this._activeAbortController === compCtrl) this._activeAbortController = null;
            }
            let compJsonValid = true;
            const rawCompData = await compRes.json().catch(() => {
                compJsonValid = false;
                return null;
            });
            const isCompObj = Boolean(rawCompData && typeof rawCompData === 'object' && !Array.isArray(rawCompData));
            const compData = isCompObj ? rawCompData : {};
            if (!compRes.ok || !compJsonValid || !isCompObj || compData.ok !== true) {
                if ((compRes.status >= 500 || (compRes.ok && (!compJsonValid || !isCompObj))) && this._activePresignToken === token) {
                    this._activePresignToken = null;
                    this._activePresignMeta = null;
                }
                const err = new Error(compData.error || this.t('errors.upload_failed'));
                err.noFallback = true;
                throw err;
            }
            if (this._activePresignToken === token) {
                this._activePresignToken = null;
                this._activePresignMeta = null;
            }
            if (!this._isRunCancelled(runId)) {
                this._updateProgress(file.name, 100);
            }
            return this._extractUploadedItem(compData, file, uploadScope);
        } catch (err) {
            if (token && this._activePresignToken === token) {
                this._sendPresignAbort(presignMeta, this._disconnected);
                this._activePresignToken = null;
                this._activePresignMeta = null;
            }
            throw err;
        }
    }

    _putBlobToSignedUrl(url, blob, extraHeaders, onProgress, runId) {
        return new Promise((resolve, reject) => {
            if (this._isRunCancelled(runId)) {
                reject(new Error('aborted'));
                return;
            }
            if (!isValidPresignedPutUrl(url)) {
                reject(new Error(this.t('errors.cloud_cors_failed')));
                return;
            }
            const xhr = new XMLHttpRequest();
            this._activeXhr = xhr;
            xhr.open('PUT', url, true);
            for (const [k, v] of Object.entries(extraHeaders || {})) {
                if (typeof v === 'string' && v !== '' && !FORBIDDEN_PUT_HEADERS.has(k.toLowerCase())) {
                    xhr.setRequestHeader(k, v);
                }
            }
            xhr.upload.onprogress = (ev) => {
                if (ev.lengthComputable && typeof onProgress === 'function') {
                    onProgress(ev.loaded, ev.total);
                }
            };
            xhr.onload = () => {
                if (this._activeXhr === xhr) this._activeXhr = null;
                if (xhr.status >= 200 && xhr.status < 300) {
                    resolve(xhr.getResponseHeader('ETag') || xhr.getResponseHeader('etag') || '');
                } else {
                    reject(new Error(this.t('errors.cloud_cors_failed')));
                }
            };
            xhr.onerror = () => {
                if (this._activeXhr === xhr) this._activeXhr = null;
                reject(new Error(this.t('errors.cloud_cors_failed')));
            };
            xhr.onabort = () => {
                if (this._activeXhr === xhr) this._activeXhr = null;
                reject(new Error('aborted'));
            };
            xhr.send(blob);
        });
    }

    _uploadServerSingle(file, runId, scope = null) {
        const uploadScope = scope || this._captureUploadScope();
        const formData = new FormData();
        formData.append('profile', uploadScope.profile);
        if (uploadScope.volume) formData.append('volume', uploadScope.volume);
        formData.append('path', uploadScope.path);
        formData.append('file', file, file.name);

        return this._sendServerFormData(formData, (loaded, total) => {
            if (this._isRunCancelled(runId)) return;
            const pct = Math.min(99, Math.round((loaded / Math.max(1, total || file.size)) * 100));
            this._updateProgress(file.name, pct);
        }, runId).then((data) => {
            if (!this._isRunCancelled(runId)) {
                this._updateProgress(file.name, 100);
            }
            return this._extractUploadedItem(data, file, uploadScope);
        });
    }

    async _uploadChunked(file, chunkSize, runId, scope = null) {
        if (this._isRunCancelled(runId)) throw new Error('aborted');
        const uploadScope = scope || this._captureUploadScope();
        const totalChunks = Math.ceil(file.size / chunkSize);
        const uploadId = generateUploadId();
        let lastData = null;
        const chunkMeta = {
            uploadId,
            profile: uploadScope.profile,
            volume: uploadScope.volume,
            path: uploadScope.path,
        };
        this._activeChunkUpload = chunkMeta;

        try {
            for (let idx = 0; idx < totalChunks; idx += 1) {
                if (this._isRunCancelled(runId)) throw new Error('aborted');
                const start = idx * chunkSize;
                const end = Math.min(file.size, start + chunkSize);
                const slice = file.slice(start, end);
                const formData = new FormData();
                formData.append('profile', chunkMeta.profile);
                if (chunkMeta.volume) formData.append('volume', chunkMeta.volume);
                formData.append('path', chunkMeta.path);
                formData.append('uploadId', uploadId);
                formData.append('chunkIndex', String(idx));
                formData.append('totalChunks', String(totalChunks));
                formData.append('filename', file.name);
                formData.append('file', slice, file.name);

                lastData = await this._sendServerFormData(formData, (loaded) => {
                    if (this._isRunCancelled(runId)) return;
                    const pct = Math.min(99, Math.round(((start + loaded) / Math.max(1, file.size)) * 100));
                    this._updateProgress(file.name, pct);
                }, runId);
            }

            if (lastData?.completed === false) {
                throw new Error(lastData.error || this.t('errors.upload_failed'));
            }
            if (this._activeChunkUpload?.uploadId === uploadId) {
                this._activeChunkUpload = null;
            }
            if (!this._isRunCancelled(runId)) {
                this._updateProgress(file.name, 100);
            }
            return this._extractUploadedItem(lastData || {}, file, uploadScope);
        } catch (err) {
            if (this._activeChunkUpload && this._activeChunkUpload.uploadId === uploadId) {
                this._sendChunkAbort(this._activeChunkUpload, this._disconnected);
                this._activeChunkUpload = null;
            }
            throw err;
        }
    }

    _sendServerFormData(formData, onProgress, runId) {
        return new Promise((resolve, reject) => {
            if (this._isRunCancelled(runId)) {
                reject(new Error('aborted'));
                return;
            }
            const url = this.endpointsValue?.uploadUrl;
            if (!url || !isSafeUrl(url)) {
                reject(new Error(this.t('errors.upload_failed')));
                return;
            }
            const xhr = new XMLHttpRequest();
            this._activeXhr = xhr;
            xhr.open('POST', url, true);
            xhr.withCredentials = true;
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            if (this.csrfTokenValue) {
                xhr.setRequestHeader('X-LiveUX-FM-CSRF', this.csrfTokenValue);
            }
            xhr.upload.onprogress = (ev) => {
                if (ev.lengthComputable && typeof onProgress === 'function') {
                    onProgress(ev.loaded, ev.total);
                }
            };
            xhr.onload = () => {
                if (this._activeXhr === xhr) this._activeXhr = null;
                let parsed = {};
                try { parsed = JSON.parse(xhr.responseText || '{}'); } catch (_) {}
                const isObj = Boolean(parsed && typeof parsed === 'object' && !Array.isArray(parsed));
                const data = isObj ? parsed : {};
                if (xhr.status >= 200 && xhr.status < 300 && isObj && data.ok !== false) {
                    resolve(data);
                } else {
                    reject(new Error(data.error || this.t('errors.upload_failed')));
                }
            };
            xhr.onerror = () => {
                if (this._activeXhr === xhr) this._activeXhr = null;
                reject(new Error(this.t('errors.upload_network')));
            };
            xhr.onabort = () => {
                if (this._activeXhr === xhr) this._activeXhr = null;
                reject(new Error('aborted'));
            };
            xhr.send(formData);
        });
    }

    _extractUploadedItem(data, file, scope = null) {
        const effectiveScope = scope || this._captureUploadScope();
        const candidate = (data && typeof data.item === 'object' && data.item !== null) ? data.item : data;
        const normalized = this._normalizeApiItem({
            path: candidate?.path || data?.path || '',
            name: candidate?.name || file?.name || '',
            extension: candidate?.extension || getExtension(candidate?.name || file?.name || ''),
            isImage: typeof candidate?.isImage === 'boolean' ? candidate.isImage : undefined,
            url: candidate?.url || data?.url || '',
            thumbUrl: candidate?.thumbUrl || data?.thumbUrl || '',
            size: candidate?.size || file?.size || 0,
            sizeFormatted: candidate?.sizeFormatted || '',
            lastModified: candidate?.lastModified || Math.floor(Date.now() / 1000),
        }, typeof effectiveScope.publicUrlPrefix === 'string' ? effectiveScope.publicUrlPrefix : (this.publicUrlPrefixValue || ''), effectiveScope);
        if (normalized && typeof data?.rollbackToken === 'string' && data.rollbackToken !== '') {
            normalized._rollbackToken = data.rollbackToken;
        }
        return normalized;
    }

    cancelUpload() {
        this._uploadAborted = true;
        this._uploading = false;
        this._uploadRunId += 1;
        this._abortActiveRequests(false);
        this._setProgressVisible(false);
        if (!this._disconnected) {
            this._renderSelected();
        }
        this._emitQueueChange();
    }

    _abortActiveRequests(useKeepalive) {
        if (this._activeXhr) {
            try { this._activeXhr.abort(); } catch (_) {}
            this._activeXhr = null;
        }
        if (this._activeAbortController) {
            try { this._activeAbortController.abort(); } catch (_) {}
            this._activeAbortController = null;
        }
        if (this._activePresignToken) {
            this._sendPresignAbort(this._activePresignMeta || this._activePresignToken, useKeepalive);
            this._activePresignToken = null;
            this._activePresignMeta = null;
        }
        if (this._activeChunkUpload) {
            this._sendChunkAbort(this._activeChunkUpload, useKeepalive);
            this._activeChunkUpload = null;
        }
    }

    _sendChunkAbort(chunkMeta, keepalive) {
        const actionUrl = this.endpointsValue?.actionUrl;
        if (!actionUrl || !isSafeUrl(actionUrl) || !chunkMeta?.uploadId) return;
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (this.csrfTokenValue) headers['X-LiveUX-FM-CSRF'] = this.csrfTokenValue;
        try {
            fetch(actionUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: Boolean(keepalive),
                headers,
                body: JSON.stringify({
                    action: 'abortUpload',
                    profile: typeof chunkMeta.profile === 'string' ? chunkMeta.profile : this.profileValue,
                    volume: chunkMeta.volume || '',
                    path: chunkMeta.path || '',
                    uploadId: chunkMeta.uploadId,
                }),
            }).catch(() => {});
        } catch (_) {}
    }

    _sendPresignAbort(tokenOrMeta, keepalive) {
        const abortUrl = this.endpointsValue?.presignAbortUrl;
        const token = typeof tokenOrMeta === 'string' ? tokenOrMeta : String(tokenOrMeta?.token || '');
        if (!abortUrl || !isSafeUrl(abortUrl) || !token) return;
        const profile = (tokenOrMeta && typeof tokenOrMeta === 'object' && typeof tokenOrMeta.profile === 'string') ? tokenOrMeta.profile : this.profileValue;
        const volume = (tokenOrMeta && typeof tokenOrMeta === 'object' && typeof tokenOrMeta.volume === 'string') ? tokenOrMeta.volume : (this.volumeValue || '');
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (this.csrfTokenValue) headers['X-LiveUX-FM-CSRF'] = this.csrfTokenValue;
        try {
            fetch(abortUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: Boolean(keepalive),
                headers,
                body: JSON.stringify({
                    profile,
                    volume,
                    completionToken: token,
                }),
            }).catch(() => {});
        } catch (_) {}
    }

    _prependToLibrary(item) {
        if (!item || !item.path) return;
        if (!this._libraryLoaded) {
            if (this._libraryLoading) {
                this._pendingSiblingItems.push(item);
            }
            return;
        }
        const next = [item];
        let existed = false;
        for (const x of this._libraryItems) {
            if (this._itemsMatch(x, item)) {
                existed = true;
            } else {
                next.push(x);
            }
        }
        this._libraryItems = next;
        if (!existed) {
            this._libraryTotal = Math.max(Number(this._libraryTotal || 0) + 1, this._libraryItems.length);
        }
        this._libraryItemsVersion += 1;
        this._updateLibraryBadge();
        this._renderLibrary();
    }

    _applySelection(item, source) {
        if (!item) return false;
        if (this.multipleValue) {
            const existingIdx = this._selectedItems.findIndex((x) => this._itemsMatch(x, item));
            if (existingIdx >= 0 && source === 'library') {
                this._selectedItems.splice(existingIdx, 1);
            } else if (existingIdx >= 0) {
                this._selectedItems[existingIdx] = item;
            } else {
                const queuedCount = Array.isArray(this._queuedFiles) ? this._queuedFiles.length : 0;
                if (this.maxFilesValue > 0 && (this._selectedItems.length + queuedCount) >= this.maxFilesValue) {
                    this._showAlert(this.t('dropzone_widget.max_files_reached', { '%max%': this.maxFilesValue }));
                    return false;
                }
                this._selectedItems.push(item);
            }
        } else {
            this._clearQueuedFiles();
            this._selectedItems = [item];
        }

        this._commitValue(source);
        return true;
    }

    removeSelected(event) {
        if (this._isLocked() || this._uploading) return;
        const kind = event.currentTarget?.dataset?.kind || 'selected';
        const hadFocus = typeof document !== 'undefined'
            && this.hasSelectedListTarget
            && typeof this.selectedListTarget.contains === 'function'
            && this.selectedListTarget.contains(document.activeElement);

        let focusIdx = 0;
        if (kind === 'queued') {
            const queueId = event.currentTarget?.dataset?.queueId || '';
            const qIdx = this._queuedFiles.findIndex((q) => q.id === queueId);
            if (qIdx < 0) return;
            const [removed] = this._queuedFiles.splice(qIdx, 1);
            this._revokeQueuedPreview(removed);
            focusIdx = this._selectedItems.length + qIdx;
            this._clearAlert();
            this._renderSelected();
            this._emitQueueChange();
        } else {
            const idx = Number(event.currentTarget?.dataset?.index);
            if (!Number.isInteger(idx) || idx < 0 || idx >= this._selectedItems.length) return;
            this._selectedItems.splice(idx, 1);
            focusIdx = idx;
            this._clearAlert();
            this._commitValue('remove');
        }

        if (hadFocus && !this._disconnected) {
            const buttons = typeof this.selectedListTarget.querySelectorAll === 'function'
                ? this.selectedListTarget.querySelectorAll('.liveux-fm-dz-sel-remove')
                : [];
            if (buttons.length > 0) {
                buttons[Math.min(focusIdx, buttons.length - 1)].focus();
            } else if (
                this._activeTab === 'upload'
                && (!this.hasUploadPanelTarget || !this.uploadPanelTarget.hidden)
                && this.hasDropAreaTarget
                && this.canUploadValue
                && !this._isLocked()
                && typeof this.dropAreaTarget.focus === 'function'
            ) {
                this.dropAreaTarget.focus();
            } else if (this._activeTab === 'library' && this.hasLibraryGridTarget && typeof this.libraryGridTarget.querySelector === 'function') {
                const firstCard = this.libraryGridTarget.querySelector('.liveux-fm-dz-lib-card:not([disabled])');
                if (firstCard && typeof firstCard.focus === 'function') {
                    firstCard.focus();
                } else if (this.hasTabLibraryTarget && typeof this.tabLibraryTarget.focus === 'function') {
                    this.tabLibraryTarget.focus();
                }
            } else if (this.hasTabLibraryTarget && typeof this.tabLibraryTarget.focus === 'function') {
                this.tabLibraryTarget.focus();
            }
        }
    }

    _commitValue(source) {
        const mode = this.returnTypeValue || 'path';
        let values;
        let inputValue;

        if (mode === 'json') {
            const objects = this._selectedItems.map((i) => this._toJsonObject(i));
            values = objects;
            inputValue = this.multipleValue
                ? (objects.length > 0 ? JSON.stringify(objects) : '')
                : (objects[0] ? JSON.stringify(objects[0]) : '');
        } else {
            const formatted = this._selectedItems.map((i) => this._formatItemScalar(i)).filter(Boolean);
            values = formatted;
            inputValue = this.multipleValue
                ? (formatted.length > 0 ? JSON.stringify(formatted) : '')
                : (formatted[0] || '');
        }

        if (this.hasInputTarget) {
            this._syncingInput = true;
            this.inputTarget.value = inputValue;
            this.inputTarget.setAttribute('value', inputValue);
            if (this._inputObserver) {
                this._inputObserver.takeRecords();
            }
            this._syncingInput = false;
            this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
            this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
        }

        this._renderSelected();
        this._renderLibrary();
        this._emitQueueChange();

        this.element.dispatchEvent(new CustomEvent('liveux-fm:dropzone-select', {
            bubbles: true,
            composed: true,
            detail: {
                value: inputValue,
                values,
                item: this._selectedItems[0] || null,
                items: [...this._selectedItems],
                profile: this.profileValue,
                volume: this.volumeValue || '',
                name: this.nameValue || '',
                source,
            },
        }));
    }

    _renderSelected() {
        if (!this.hasSelectedListTarget || this._disconnected) return;
        const queuedList = Array.isArray(this._queuedFiles) ? this._queuedFiles : [];
        if (this._selectedItems.length === 0 && queuedList.length === 0) {
            this.selectedListTarget.hidden = true;
            this.selectedListTarget.innerHTML = '';
            return;
        }

        const locked = this._isLocked() || this._uploading;
        const removeLabel = escapeHtmlText(this.t('dropzone_widget.remove'));
        const queuedLabel = escapeHtmlText(this.t('dropzone_widget.queued'));
        const uploadedLabel = escapeHtmlText(this.t('dropzone_widget.uploaded_pending_submit'));
        this.selectedListTarget.hidden = false;

        let isSessionUploadedFast = null;
        if (this.autoUploadValue === false && Array.isArray(this._sessionUploadedItems) && this._sessionUploadedItems.length > 0) {
            const sessionPaths = new Set();
            const sessionUrls = new Set();
            const sessionScalars = new Set();
            for (const entry of this._sessionUploadedItems) {
                const s = entry?.item;
                if (!s) continue;
                if (entry.scope && (entry.scope.profile !== this.profileValue || entry.scope.volume !== (this.volumeValue || ''))) {
                    continue;
                }
                if (s.path) sessionPaths.add(s.path);
                if (s.url) sessionUrls.add(s.url);
                sessionScalars.add(this._formatItemScalar(s));
            }
            isSessionUploadedFast = (it) => {
                if (!it) return false;
                if (it.path && sessionPaths.has(it.path)) return true;
                if (it.url && sessionUrls.has(it.url)) return true;
                return sessionScalars.has(this._formatItemScalar(it));
            };
        }

        const selectedHtml = this._selectedItems.map((item, idx) => {
            const thumb = item.isImage && item.thumbUrl && isSafeUrl(item.thumbUrl)
                ? `<img src="${escapeHtmlText(item.thumbUrl)}" alt="${escapeHtmlText(item.name)}" class="liveux-fm-dz-sel-img">`
                : `<span class="liveux-fm-dz-sel-ext">${escapeHtmlText((item.extension || 'FILE').toUpperCase().slice(0, 5))}</span>`;

            const statusBadge = (isSessionUploadedFast && isSessionUploadedFast(item))
                ? `<span class="liveux-fm-dz-sel-status is-uploaded">&#10003; ${uploadedLabel}</span>`
                : '';

            const removeBtn = locked
                ? ''
                : `<button type="button" class="liveux-fm-dz-sel-remove" data-kind="selected" data-index="${idx}" data-action="click->liveux--file-manager-bundle--dropzone#removeSelected" aria-label="${removeLabel}" title="${removeLabel}">&times;</button>`;

            return `<div class="liveux-fm-dz-sel-item${statusBadge ? ' is-uploaded' : ''}">
                <span class="liveux-fm-dz-sel-thumb">${thumb}</span>
                <span class="liveux-fm-dz-sel-meta">
                    <span class="liveux-fm-dz-sel-name" title="${escapeHtmlText(item.path)}">${escapeHtmlText(item.name)}</span>
                    <span class="liveux-fm-dz-sel-sub">${item.sizeFormatted ? `<span class="liveux-fm-dz-sel-size">${escapeHtmlText(item.sizeFormatted)}</span>` : ''}${statusBadge}</span>
                </span>
                ${removeBtn}
            </div>`;
        }).join('');

        const queuedHtml = queuedList.map((entry) => {
            const safeBlob = typeof entry.previewUrl === 'string' && /^blob:/i.test(entry.previewUrl) ? entry.previewUrl : '';
            const thumb = entry.isImage && safeBlob
                ? `<img src="${escapeHtmlText(safeBlob)}" alt="${escapeHtmlText(entry.name)}" class="liveux-fm-dz-sel-img">`
                : `<span class="liveux-fm-dz-sel-ext">${escapeHtmlText((entry.extension || 'FILE').toUpperCase().slice(0, 5))}</span>`;

            const statusBadge = entry.error
                ? `<span class="liveux-fm-dz-sel-status is-error" title="${escapeHtmlText(entry.error)}">${escapeHtmlText(entry.error)}</span>`
                : `<span class="liveux-fm-dz-sel-status is-queued">${queuedLabel}</span>`;

            const removeBtn = locked
                ? ''
                : `<button type="button" class="liveux-fm-dz-sel-remove" data-kind="queued" data-queue-id="${escapeHtmlText(entry.id)}" data-action="click->liveux--file-manager-bundle--dropzone#removeSelected" aria-label="${removeLabel}" title="${removeLabel}">&times;</button>`;

            return `<div class="liveux-fm-dz-sel-item is-queued${entry.error ? ' is-error' : ''}" data-queue-id="${escapeHtmlText(entry.id)}">
                <span class="liveux-fm-dz-sel-thumb">${thumb}</span>
                <span class="liveux-fm-dz-sel-meta">
                    <span class="liveux-fm-dz-sel-name" title="${escapeHtmlText(entry.name)}">${escapeHtmlText(entry.name)}</span>
                    <span class="liveux-fm-dz-sel-sub">${entry.sizeFormatted ? `<span class="liveux-fm-dz-sel-size">${escapeHtmlText(entry.sizeFormatted)}</span>` : ''}${statusBadge}</span>
                </span>
                ${removeBtn}
            </div>`;
        }).join('');

        this.selectedListTarget.innerHTML = selectedHtml + queuedHtml;
    }

    _patchQueuedError(queueId, message) {
        if (!this.hasSelectedListTarget || typeof this.selectedListTarget.querySelector !== 'function') {
            this._renderSelected();
            return;
        }
        const rawId = String(queueId || '');
        const safeId = typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
            ? CSS.escape(rawId)
            : rawId.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
        const row = this.selectedListTarget.querySelector(`[data-queue-id="${safeId}"]`);
        if (!row) {
            this._renderSelected();
            return;
        }
        row.classList?.add('is-error');
        const statusEl = row.querySelector?.('.liveux-fm-dz-sel-status');
        if (statusEl) {
            statusEl.className = 'liveux-fm-dz-sel-status is-error';
            statusEl.setAttribute?.('title', String(message || ''));
            statusEl.textContent = String(message || '');
            return;
        }
        this._renderSelected();
    }

    _setProgressVisible(visible) {
        if (!visible) {
            this._lastProgressKey = '';
        }
        if (this.hasProgressBoxTarget) {
            this.progressBoxTarget.hidden = !visible;
        }
        if (this.hasDropAreaTarget) {
            this.dropAreaTarget.classList.toggle('is-uploading', Boolean(visible));
            this.dropAreaTarget.setAttribute('aria-busy', visible ? 'true' : 'false');
        }
    }

    _updateProgress(filename, pct) {
        const clamped = Math.max(0, Math.min(100, Number(pct) || 0));
        const key = `${filename || ''}|${clamped}`;
        if (this._lastProgressKey === key) {
            return;
        }
        this._lastProgressKey = key;
        if (this.hasProgressNameTarget) {
            this.progressNameTarget.textContent = filename || this.t('dropzone_widget.uploading');
        }
        if (this.hasProgressPctTarget) {
            this.progressPctTarget.textContent = `${clamped}%`;
        }
        if (this.hasProgressBarTarget) {
            this.progressBarTarget.style.width = `${clamped}%`;
        }
        if (this.hasProgressTrackTarget) {
            this.progressTrackTarget.setAttribute('aria-valuenow', String(clamped));
        }
    }

    _showAlert(message) {
        if (!this.hasAlertTarget) return;
        this.alertTarget.textContent = String(message || '');
        this.alertTarget.hidden = !message;
    }

    _clearAlert() {
        if (!this.hasAlertTarget) return;
        this.alertTarget.textContent = '';
        this.alertTarget.hidden = true;
    }
}
