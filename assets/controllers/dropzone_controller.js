import { Controller } from '@hotwired/stimulus';
import { escapeHtml as escapeHtmlText, isSafeRelativePath, isSafeUrl } from '../js/url_guard_module.js';

const IMAGE_EXTENSIONS = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'svg']);

function generateUploadId() {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID().replace(/-/g, '').slice(0, 24);
    }
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 12)}`;
}

function getExtension(name) {
    const clean = String(name || '').split('?')[0].split('#')[0];
    const dot = clean.lastIndexOf('.');
    return dot > 0 && dot < clean.length - 1 ? clean.slice(dot + 1).toLowerCase() : '';
}

function basenameOf(path) {
    const clean = String(path || '').split('?')[0].replace(/\/+$/, '');
    const slash = clean.lastIndexOf('/');
    return slash >= 0 ? clean.slice(slash + 1) : clean;
}

function matchesMimeOrExtRule(file, rule) {
    const r = String(rule || '').trim().toLowerCase();
    if (!r) return false;
    if (r === '*' || r === '*/*') return true;
    const mime = String(file.type || '').trim().toLowerCase();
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
        returnType: { type: String, default: 'path' },
        locale: { type: String, default: 'en' },
        csrfToken: { type: String, default: '' },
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
        this._selectedItems = [];
        this._libraryItems = [];
        this._libraryLoaded = false;
        this._libraryLoading = false;
        this._activeTab = 'upload';
        this._dragDepth = 0;
        this._uploading = false;
        this._uploadAborted = false;
        this._activeXhr = null;
        this._activeAbortController = null;
        this._activePresignToken = null;
        this._syncingInput = false;
        this._libraryAbort = null;

        this._hydrateFromInput();
        this._renderSelected();
        this._syncLockState();
        this._observeInput();
    }

    disconnect() {
        this._uploadAborted = true;
        this._abortActiveRequests(true);
        if (this._libraryAbort) {
            try { this._libraryAbort.abort(); } catch (_) {}
            this._libraryAbort = null;
        }
        if (this._inputObserver) {
            this._inputObserver.disconnect();
            this._inputObserver = null;
        }
    }

    t(key, params = {}) {
        let text = (this.i18nValue && typeof this.i18nValue[key] === 'string') ? this.i18nValue[key] : key;
        for (const [k, v] of Object.entries(params)) {
            text = text.replaceAll(k, String(v));
        }
        return text;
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
        this.element.classList.toggle('is-readonly', this.readonlyValue || (this.hasInputTarget && (this.inputTarget.readOnly || this.inputTarget.getAttribute('data-fm-readonly') === '1')));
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
            if (this._syncingInput) return;
            this._syncLockState();
            this._hydrateFromInput();
            this._renderSelected();
            this._renderLibrary();
        });
        this._inputObserver.observe(this.inputTarget, {
            attributes: true,
            attributeFilter: ['value', 'disabled', 'readonly', 'data-fm-readonly'],
        });
    }

    _hydrateFromInput() {
        if (!this.hasInputTarget) return;
        const raw = String(this.inputTarget.value || '').trim();
        if (!raw) {
            this._selectedItems = [];
            return;
        }
        let values = [];
        if (this.multipleValue && raw.startsWith('[')) {
            try {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    values = parsed.map((v) => String(v || '').trim()).filter(Boolean);
                }
            } catch (_) {
                values = [raw];
            }
        } else {
            values = [raw];
        }

        const byKey = new Map();
        for (const item of [...this._selectedItems, ...this._libraryItems]) {
            const val = this._formatItemValue(item);
            if (val) byKey.set(val, item);
            if (item.path) byKey.set(item.path, item);
        }

        this._selectedItems = values.map((val) => {
            const existing = byKey.get(val);
            if (existing) return existing;
            const path = isSafeRelativePath(val) ? val : '';
            const name = basenameOf(val);
            const ext = getExtension(name);
            const isImage = IMAGE_EXTENSIONS.has(ext);
            return {
                path: path || val,
                name: name || val,
                extension: ext,
                isImage,
                url: isSafeUrl(val) ? val : (path ? this._buildDownloadUrl(path) : ''),
                thumbUrl: path && isImage ? this._buildThumbUrl(path) : (isImage && isSafeUrl(val) ? val : ''),
                size: 0,
                sizeFormatted: '',
            };
        });
    }

    _formatItemValue(item) {
        if (!item) return '';
        const mode = this.returnTypeValue || 'path';
        if (mode === 'url') {
            return String(item.url || item.downloadUrl || item.path || '');
        }
        if (mode === 'json') {
            return JSON.stringify({
                path: item.path || '',
                name: item.name || '',
                url: item.url || '',
                thumbUrl: item.thumbUrl || '',
                size: item.size || 0,
            });
        }
        return String(item.path || '');
    }

    _buildThumbUrl(path) {
        const base = this.endpointsValue?.thumbUrl;
        if (!base || !path || !isSafeRelativePath(path)) return '';
        const params = new URLSearchParams({
            profile: this.profileValue,
            path,
            w: '160',
            h: '160',
        });
        if (this.volumeValue) params.set('volume', this.volumeValue);
        return `${base}?${params.toString()}`;
    }

    _buildDownloadUrl(path) {
        const base = this.endpointsValue?.downloadUrl;
        if (!base || !path || !isSafeRelativePath(path)) return '';
        const params = new URLSearchParams({
            profile: this.profileValue,
            path,
            inline: '1',
        });
        if (this.volumeValue) params.set('volume', this.volumeValue);
        return `${base}?${params.toString()}`;
    }

    switchTab(event) {
        const btn = event.currentTarget;
        const tab = btn?.dataset?.tab === 'library' ? 'library' : 'upload';
        this._activeTab = tab;

        if (this.hasTabUploadTarget) {
            const active = tab === 'upload';
            this.tabUploadTarget.classList.toggle('is-active', active);
            this.tabUploadTarget.setAttribute('aria-selected', active ? 'true' : 'false');
        }
        if (this.hasTabLibraryTarget) {
            const active = tab === 'library';
            this.tabLibraryTarget.classList.toggle('is-active', active);
            this.tabLibraryTarget.setAttribute('aria-selected', active ? 'true' : 'false');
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
        this.loadLibrary(true);
    }

    async loadLibrary(force = false) {
        if (!this.showLibraryValue || !this.hasLibraryGridTarget) return;
        const listUrl = this.endpointsValue?.listUrl;
        if (!listUrl) return;
        if (this._libraryLoading && !force) return;

        if (this._libraryAbort) {
            try { this._libraryAbort.abort(); } catch (_) {}
        }
        this._libraryAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;
        this._libraryLoading = true;
        this.libraryGridTarget.innerHTML = `<div class="liveux-fm-dz-empty">${escapeHtmlText(this.t('dropzone_widget.library_loading'))}</div>`;

        try {
            const params = new URLSearchParams({
                profile: this.profileValue,
                path: this.pathValue || '',
                compact: '1',
                perPage: '48',
                page: '1',
                sortBy: 'modified',
                sortDir: 'desc',
                locale: this.localeValue || 'en',
            });
            if (this.volumeValue) params.set('volume', this.volumeValue);

            const res = await fetch(`${listUrl}?${params.toString()}`, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: this._libraryAbort?.signal,
            });
            if (!res.ok) {
                throw new Error(this.t('dropzone_widget.library_error'));
            }
            const data = await res.json();
            const rawFiles = Array.isArray(data.files) ? data.files : [];
            this._libraryItems = rawFiles
                .map((f) => this._normalizeApiItem(f))
                .filter((item) => item && item.path !== '');
            this._libraryLoaded = true;
            this._updateLibraryBadge();
            this._renderLibrary();
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            this.libraryGridTarget.innerHTML = `<div class="liveux-fm-dz-empty is-error">${escapeHtmlText(this.t('dropzone_widget.library_error'))}</div>`;
        } finally {
            this._libraryLoading = false;
        }
    }

    _normalizeApiItem(raw) {
        if (!raw || typeof raw !== 'object') return null;
        const path = String(raw.path || raw.p || '').trim();
        if (!path || !isSafeRelativePath(path)) return null;
        const name = String(raw.name || raw.n || basenameOf(path));
        const ext = String(raw.extension || raw.e || getExtension(name)).toLowerCase();
        const isImage = typeof raw.isImage === 'boolean'
            ? raw.isImage
            : (typeof raw.img === 'boolean' ? raw.img : IMAGE_EXTENSIONS.has(ext));
        const rawUrl = String(raw.url || raw.u || '');
        const url = isSafeUrl(rawUrl) ? rawUrl : this._buildDownloadUrl(path);
        const rawThumb = String(raw.thumbUrl || raw.t || '');
        const thumbUrl = isSafeUrl(rawThumb) ? rawThumb : (isImage ? this._buildThumbUrl(path) : '');

        return {
            path,
            name,
            extension: ext,
            isImage,
            url,
            thumbUrl,
            size: Number(raw.size || raw.s || 0),
            sizeFormatted: String(raw.sizeFormatted || raw.sf || ''),
        };
    }

    _updateLibraryBadge() {
        if (!this.hasLibraryCountTarget) return;
        const count = this._libraryItems.length;
        this.libraryCountTarget.textContent = String(count);
        this.libraryCountTarget.hidden = count === 0;
    }

    _renderLibrary() {
        if (!this.hasLibraryGridTarget) return;
        if (!this._libraryLoaded) return;
        if (this._libraryItems.length === 0) {
            this.libraryGridTarget.innerHTML = `<div class="liveux-fm-dz-empty">${escapeHtmlText(this.t('dropzone_widget.library_empty'))}</div>`;
            return;
        }

        const selectedPaths = new Set(this._selectedItems.map((i) => i.path));
        const locked = this._isLocked();
        const html = this._libraryItems.map((item, idx) => {
            const isSelected = selectedPaths.has(item.path);
            const thumb = item.isImage && item.thumbUrl && isSafeUrl(item.thumbUrl)
                ? `<img src="${escapeHtmlText(item.thumbUrl)}" alt="${escapeHtmlText(item.name)}" loading="lazy" class="liveux-fm-dz-lib-img">`
                : `<span class="liveux-fm-dz-lib-ext">${escapeHtmlText((item.extension || 'FILE').toUpperCase().slice(0, 5))}</span>`;

            return `<button type="button" class="liveux-fm-dz-lib-card${isSelected ? ' is-selected' : ''}" data-index="${idx}" data-action="click->liveux--file-manager-bundle--dropzone#selectFromLibrary" ${locked ? 'disabled' : ''} title="${escapeHtmlText(item.name)}" aria-pressed="${isSelected ? 'true' : 'false'}">
                <span class="liveux-fm-dz-lib-thumb">${thumb}${isSelected ? '<span class="liveux-fm-dz-lib-check" aria-hidden="true">&#10003;</span>' : ''}</span>
                <span class="liveux-fm-dz-lib-name">${escapeHtmlText(item.name)}</span>
            </button>`;
        }).join('');

        this.libraryGridTarget.innerHTML = html;
    }

    selectFromLibrary(event) {
        if (this._isLocked()) return;
        const idx = Number(event.currentTarget?.dataset?.index);
        if (!Number.isInteger(idx) || idx < 0 || idx >= this._libraryItems.length) return;
        const item = this._libraryItems[idx];
        this._clearAlert();
        this._applySelection(item, 'library');
    }

    openFileDialog(event) {
        if (event && event.target && event.target.closest('button')) return;
        if (!this.canUploadValue || this._isLocked() || this._uploading) return;
        if (this.hasFileInputTarget) {
            this.fileInputTarget.value = '';
            this.fileInputTarget.click();
        }
    }

    onDropAreaKeydown(event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.openFileDialog();
        }
    }

    onDragEnter(event) {
        event.preventDefault();
        if (!this.canUploadValue || this._isLocked()) return;
        this._dragDepth += 1;
        if (this.hasDropAreaTarget) {
            this.dropAreaTarget.classList.add('is-dragover');
        }
    }

    onDragOver(event) {
        event.preventDefault();
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = (this.canUploadValue && !this._isLocked()) ? 'copy' : 'none';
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
        const files = event.dataTransfer?.files ? Array.from(event.dataTransfer.files) : [];
        if (files.length > 0) {
            this._handleFiles(files);
        }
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
        this._clearAlert();
        let queue = this.multipleValue ? files : files.slice(0, 1);

        if (this.multipleValue && this.maxFilesValue > 0) {
            const remaining = this.maxFilesValue - this._selectedItems.length;
            if (remaining <= 0) {
                this._showAlert(this.t('dropzone_widget.max_files_reached', { '%max%': this.maxFilesValue }));
                return;
            }
            if (queue.length > remaining) {
                queue = queue.slice(0, remaining);
            }
        }

        const validFiles = [];
        for (const file of queue) {
            const error = this._validateFile(file);
            if (error) {
                this._showAlert(error);
                if (!this.multipleValue) return;
                continue;
            }
            validFiles.push(file);
        }
        if (validFiles.length === 0) return;

        this._uploading = true;
        this._uploadAborted = false;
        this._setProgressVisible(true);

        try {
            for (const file of validFiles) {
                if (this._uploadAborted) break;
                this._updateProgress(file.name, 0);
                const uploaded = await this._uploadSingleFile(file);
                if (uploaded && !this._uploadAborted) {
                    this._prependToLibrary(uploaded);
                    this._applySelection(uploaded, 'upload');
                }
            }
        } catch (err) {
            if (!this._uploadAborted) {
                const msg = (err && err.message) ? err.message : this.t('errors.upload_failed');
                this._showAlert(msg);
            }
        } finally {
            this._uploading = false;
            this._activeXhr = null;
            this._activeAbortController = null;
            this._activePresignToken = null;
            this._setProgressVisible(false);
        }
    }

    _validateFile(file) {
        if (this.maxSizeValue > 0 && file.size > this.maxSizeValue) {
            const label = this.maxSizeLabelValue || `${Math.round(this.maxSizeValue / 1048576)}M`;
            return this.t('errors.file_too_large', { '%max%': label });
        }

        const deny = Array.isArray(this.uploadDenyValue) ? this.uploadDenyValue : [];
        for (const rule of deny) {
            if (matchesMimeOrExtRule(file, rule)) {
                return this.t('errors.file_type_denied');
            }
        }

        const allow = Array.isArray(this.uploadAllowValue) ? this.uploadAllowValue : [];
        if (allow.length > 0) {
            const allowed = allow.some((rule) => matchesMimeOrExtRule(file, rule));
            if (!allowed) {
                return this.t('errors.file_type_denied');
            }
        }

        return null;
    }

    _canUseDirectUpload(file) {
        const cfg = this.directUploadValue || {};
        if (!cfg.enabled) return false;
        if (!this.endpointsValue?.presignUrl || !this.endpointsValue?.presignCompleteUrl) return false;
        if (file.size < (Number(cfg.minSize) || 0)) return false;
        if (cfg.maxSize > 0 && file.size > Number(cfg.maxSize)) return false;
        if (cfg.serverSideImages && (String(file.type || '').startsWith('image/') || IMAGE_EXTENSIONS.has(getExtension(file.name)))) {
            return false;
        }
        return true;
    }

    async _uploadSingleFile(file) {
        if (this._canUseDirectUpload(file)) {
            try {
                return await this._uploadDirectS3(file);
            } catch (err) {
                if (this._uploadAborted) throw err;
                const fallback = this.directUploadValue?.fallbackToServer !== false;
                if (!fallback || err?.noFallback) {
                    throw err;
                }
            }
        }

        const chunkCfg = this.chunkConfigValue || {};
        const chunkSize = Math.max(262144, Number(chunkCfg.size) || 2097152);
        if (chunkCfg.enabled && file.size > chunkSize) {
            return this._uploadChunked(file, chunkSize);
        }

        return this._uploadServerSingle(file);
    }

    async _uploadDirectS3(file) {
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (this.csrfTokenValue) headers['X-CSRF-Token'] = this.csrfTokenValue;

        const initCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        this._activeAbortController = initCtrl;
        const initRes = await fetch(this.endpointsValue.presignUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            signal: initCtrl?.signal,
            body: JSON.stringify({
                profile: this.profileValue,
                volume: this.volumeValue || '',
                path: this.pathValue || '',
                filename: file.name,
                size: file.size,
                mime: file.type || 'application/octet-stream',
            }),
        });
        const initData = await initRes.json().catch(() => ({}));
        if (!initRes.ok || !initData.ok) {
            const err = new Error(initData.error || this.t('errors.upload_failed'));
            if (initRes.status === 403 || initRes.status === 413) err.noFallback = true;
            throw err;
        }

        const token = String(initData.completionToken || '');
        this._activePresignToken = token;
        const completedParts = [];

        try {
            if (initData.strategy === 'multipart' && Array.isArray(initData.parts) && initData.parts.length > 0) {
                const partSize = Math.max(5242880, Number(initData.partSize) || 10485760);
                let uploadedBase = 0;
                for (const part of initData.parts) {
                    if (this._uploadAborted) throw new Error('aborted');
                    const partNum = Number(part.partNumber);
                    const start = (partNum - 1) * partSize;
                    const end = Math.min(file.size, start + partSize);
                    const blob = file.slice(start, end);
                    const etag = await this._putBlobToSignedUrl(
                        part.url,
                        blob,
                        part.headers || {},
                        (loaded) => {
                            const pct = Math.min(99, Math.round(((uploadedBase + loaded) / Math.max(1, file.size)) * 100));
                            this._updateProgress(file.name, pct);
                        },
                    );
                    uploadedBase += blob.size;
                    completedParts.push({ partNumber: partNum, etag });
                }
            } else {
                await this._putBlobToSignedUrl(
                    initData.url,
                    file,
                    initData.headers || {},
                    (loaded, total) => {
                        const pct = Math.min(99, Math.round((loaded / Math.max(1, total || file.size)) * 100));
                        this._updateProgress(file.name, pct);
                    },
                );
            }

            const compCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
            this._activeAbortController = compCtrl;
            const compRes = await fetch(this.endpointsValue.presignCompleteUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                signal: compCtrl?.signal,
                body: JSON.stringify({
                    profile: this.profileValue,
                    volume: this.volumeValue || '',
                    completionToken: token,
                    parts: completedParts.length > 0 ? completedParts : undefined,
                }),
            });
            const compData = await compRes.json().catch(() => ({}));
            if (!compRes.ok || !compData.ok) {
                const err = new Error(compData.error || this.t('errors.upload_failed'));
                err.noFallback = true;
                throw err;
            }
            this._activePresignToken = null;
            this._updateProgress(file.name, 100);
            return this._extractUploadedItem(compData, file);
        } catch (err) {
            if (token && this._activePresignToken === token) {
                this._sendPresignAbort(token, false);
                this._activePresignToken = null;
            }
            throw err;
        }
    }

    _putBlobToSignedUrl(url, blob, extraHeaders, onProgress) {
        return new Promise((resolve, reject) => {
            if (!isSafeUrl(url)) {
                reject(new Error(this.t('errors.cloud_cors_failed')));
                return;
            }
            const xhr = new XMLHttpRequest();
            this._activeXhr = xhr;
            xhr.open('PUT', url, true);
            for (const [k, v] of Object.entries(extraHeaders || {})) {
                if (typeof v === 'string' && v !== '') {
                    xhr.setRequestHeader(k, v);
                }
            }
            xhr.upload.onprogress = (ev) => {
                if (ev.lengthComputable && typeof onProgress === 'function') {
                    onProgress(ev.loaded, ev.total);
                }
            };
            xhr.onload = () => {
                this._activeXhr = null;
                if (xhr.status >= 200 && xhr.status < 300) {
                    resolve(xhr.getResponseHeader('ETag') || xhr.getResponseHeader('etag') || '');
                } else {
                    reject(new Error(this.t('errors.cloud_cors_failed')));
                }
            };
            xhr.onerror = () => {
                this._activeXhr = null;
                reject(new Error(this.t('errors.cloud_cors_failed')));
            };
            xhr.onabort = () => {
                this._activeXhr = null;
                reject(new Error('aborted'));
            };
            xhr.send(blob);
        });
    }

    _uploadServerSingle(file) {
        const formData = new FormData();
        formData.append('profile', this.profileValue);
        if (this.volumeValue) formData.append('volume', this.volumeValue);
        formData.append('path', this.pathValue || '');
        formData.append('file', file, file.name);

        return this._sendServerFormData(formData, (loaded, total) => {
            const pct = Math.min(99, Math.round((loaded / Math.max(1, total || file.size)) * 100));
            this._updateProgress(file.name, pct);
        }).then((data) => {
            this._updateProgress(file.name, 100);
            return this._extractUploadedItem(data, file);
        });
    }

    async _uploadChunked(file, chunkSize) {
        const totalChunks = Math.ceil(file.size / chunkSize);
        const uploadId = generateUploadId();
        let lastData = null;

        for (let idx = 0; idx < totalChunks; idx += 1) {
            if (this._uploadAborted) throw new Error('aborted');
            const start = idx * chunkSize;
            const end = Math.min(file.size, start + chunkSize);
            const slice = file.slice(start, end);
            const formData = new FormData();
            formData.append('profile', this.profileValue);
            if (this.volumeValue) formData.append('volume', this.volumeValue);
            formData.append('path', this.pathValue || '');
            formData.append('uploadId', uploadId);
            formData.append('chunkIndex', String(idx));
            formData.append('totalChunks', String(totalChunks));
            formData.append('filename', file.name);
            formData.append('file', slice, file.name);

            lastData = await this._sendServerFormData(formData, (loaded) => {
                const pct = Math.min(99, Math.round(((start + loaded) / Math.max(1, file.size)) * 100));
                this._updateProgress(file.name, pct);
            });
        }

        this._updateProgress(file.name, 100);
        return this._extractUploadedItem(lastData || {}, file);
    }

    _sendServerFormData(formData, onProgress) {
        return new Promise((resolve, reject) => {
            const url = this.endpointsValue?.uploadUrl;
            if (!url) {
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
                xhr.setRequestHeader('X-CSRF-Token', this.csrfTokenValue);
            }
            xhr.upload.onprogress = (ev) => {
                if (ev.lengthComputable && typeof onProgress === 'function') {
                    onProgress(ev.loaded, ev.total);
                }
            };
            xhr.onload = () => {
                this._activeXhr = null;
                let data = {};
                try { data = JSON.parse(xhr.responseText || '{}'); } catch (_) {}
                if (xhr.status >= 200 && xhr.status < 300 && data.ok !== false) {
                    resolve(data);
                } else {
                    reject(new Error(data.error || this.t('errors.upload_failed')));
                }
            };
            xhr.onerror = () => {
                this._activeXhr = null;
                reject(new Error(this.t('errors.upload_network')));
            };
            xhr.onabort = () => {
                this._activeXhr = null;
                reject(new Error('aborted'));
            };
            xhr.send(formData);
        });
    }

    _extractUploadedItem(data, file) {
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
        });
        return normalized;
    }

    cancelUpload() {
        this._uploadAborted = true;
        this._abortActiveRequests(false);
        this._setProgressVisible(false);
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
            this._sendPresignAbort(this._activePresignToken, useKeepalive);
            this._activePresignToken = null;
        }
    }

    _sendPresignAbort(token, keepalive) {
        const abortUrl = this.endpointsValue?.presignAbortUrl;
        if (!abortUrl || !token) return;
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (this.csrfTokenValue) headers['X-CSRF-Token'] = this.csrfTokenValue;
        try {
            fetch(abortUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: Boolean(keepalive),
                headers,
                body: JSON.stringify({
                    profile: this.profileValue,
                    volume: this.volumeValue || '',
                    completionToken: token,
                }),
            }).catch(() => {});
        } catch (_) {}
    }

    _prependToLibrary(item) {
        if (!item || !item.path) return;
        this._libraryItems = [item, ...this._libraryItems.filter((x) => x.path !== item.path)];
        this._updateLibraryBadge();
        if (this._libraryLoaded) {
            this._renderLibrary();
        }
    }

    _applySelection(item, source) {
        if (!item) return;
        if (this.multipleValue) {
            const existingIdx = this._selectedItems.findIndex((x) => x.path === item.path);
            if (existingIdx >= 0 && source === 'library') {
                this._selectedItems.splice(existingIdx, 1);
            } else if (existingIdx < 0) {
                if (this.maxFilesValue > 0 && this._selectedItems.length >= this.maxFilesValue) {
                    this._showAlert(this.t('dropzone_widget.max_files_reached', { '%max%': this.maxFilesValue }));
                    return;
                }
                this._selectedItems.push(item);
            }
        } else {
            this._selectedItems = [item];
        }

        this._commitValue(source);
    }

    removeSelected(event) {
        if (this._isLocked()) return;
        const idx = Number(event.currentTarget?.dataset?.index);
        if (!Number.isInteger(idx) || idx < 0 || idx >= this._selectedItems.length) return;
        this._selectedItems.splice(idx, 1);
        this._clearAlert();
        this._commitValue('remove');
    }

    clearSelection() {
        if (this._isLocked()) return;
        this._selectedItems = [];
        this._clearAlert();
        this._commitValue('clear');
    }

    _commitValue(source) {
        const formatted = this._selectedItems.map((i) => this._formatItemValue(i)).filter(Boolean);
        const inputValue = this.multipleValue
            ? (formatted.length > 0 ? JSON.stringify(formatted) : '')
            : (formatted[0] || '');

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

        this.element.dispatchEvent(new CustomEvent('liveux-fm:dropzone-select', {
            bubbles: true,
            composed: true,
            detail: {
                value: inputValue,
                values: formatted,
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
        if (!this.hasSelectedListTarget) return;
        if (this._selectedItems.length === 0) {
            this.selectedListTarget.hidden = true;
            this.selectedListTarget.innerHTML = '';
            return;
        }

        const locked = this._isLocked();
        const removeLabel = escapeHtmlText(this.t('dropzone_widget.remove'));
        this.selectedListTarget.hidden = false;
        this.selectedListTarget.innerHTML = this._selectedItems.map((item, idx) => {
            const thumb = item.isImage && item.thumbUrl && isSafeUrl(item.thumbUrl)
                ? `<img src="${escapeHtmlText(item.thumbUrl)}" alt="${escapeHtmlText(item.name)}" class="liveux-fm-dz-sel-img">`
                : `<span class="liveux-fm-dz-sel-ext">${escapeHtmlText((item.extension || 'FILE').toUpperCase().slice(0, 5))}</span>`;

            const removeBtn = locked
                ? ''
                : `<button type="button" class="liveux-fm-dz-sel-remove" data-index="${idx}" data-action="click->liveux--file-manager-bundle--dropzone#removeSelected" aria-label="${removeLabel}" title="${removeLabel}">&times;</button>`;

            return `<div class="liveux-fm-dz-sel-item">
                <span class="liveux-fm-dz-sel-thumb">${thumb}</span>
                <span class="liveux-fm-dz-sel-meta">
                    <span class="liveux-fm-dz-sel-name" title="${escapeHtmlText(item.path)}">${escapeHtmlText(item.name)}</span>
                    ${item.sizeFormatted ? `<span class="liveux-fm-dz-sel-size">${escapeHtmlText(item.sizeFormatted)}</span>` : ''}
                </span>
                ${removeBtn}
            </div>`;
        }).join('');
    }

    _setProgressVisible(visible) {
        if (this.hasProgressBoxTarget) {
            this.progressBoxTarget.hidden = !visible;
        }
    }

    _updateProgress(filename, pct) {
        const clamped = Math.max(0, Math.min(100, Number(pct) || 0));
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
