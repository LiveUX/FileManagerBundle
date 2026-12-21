/**
 * Lazy-loaded Canvas Image Editor module (loaded on-demand via dynamic import() when user opens Edit Image).
 * Bound to the BrowserController instance via openImageEditorModalImpl.call(controller, ...).
 */
let cachedSupportsWebpExport = null;

function detectWebpExportSupport() {
    if (cachedSupportsWebpExport !== null) {
        return cachedSupportsWebpExport;
    }
    let supported = false;
    try {
        const probeCanvas = document.createElement('canvas');
        probeCanvas.width = 2;
        probeCanvas.height = 2;
        supported = typeof probeCanvas.toDataURL === 'function'
            && probeCanvas.toDataURL('image/webp').startsWith('data:image/webp');
        probeCanvas.width = 0;
        probeCanvas.height = 0;
    } catch (_) { }
    cachedSupportsWebpExport = supported;
    return supported;
}

export function openImageEditorModal(ctrl, path, name, url, downloadUrl = null, volume = null) {
    return openImageEditorModalImpl.call(ctrl, path, name, url, downloadUrl, volume);
}

function openImageEditorModalImpl(path, name, url, downloadUrl = null, volume = null) {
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
                        const sourceVolume = targetVol;
                        const sourceProfile = this.profileValue;
                        const sourceLocale = this.localeValue || '';
                        const origMime = (ext === 'jpg' || ext === 'jpeg')
                            ? 'image/jpeg'
                            : (ext === 'png' ? 'image/png' : (ext === 'webp' ? 'image/webp' : null));
                        const rawDl = downloadUrl || foundItem?.downloadUrl || '';
                        const editorVersion = Number(foundItem?.lastModified) > 0 ? foundItem.lastModified : Date.now();
                        let inlineDlUrl = '';
                        if (rawDl) {
                            const hashIdx = rawDl.indexOf('#');
                            const dlBase = hashIdx === -1 ? rawDl : rawDl.slice(0, hashIdx);
                            const dlHash = hashIdx === -1 ? '' : rawDl.slice(hashIdx);
                            inlineDlUrl = `${dlBase}${dlBase.includes('?') ? '&' : '?'}inline=1&proxy=1&v=${encodeURIComponent(String(editorVersion))}${dlHash}`;
                        }
                        const fallbackUrl = this.isSafeUrl(url)
                            ? (typeof this._appendVersionParam === 'function' ? this._appendVersionParam(url, editorVersion) : url)
                            : '';
                        const editorSrcUrl = (inlineDlUrl && this.isSafeUrl(inlineDlUrl))
                            ? inlineDlUrl
                            : fallbackUrl;

                        // Exact 2x2 screen-space orientation matrix [a, b, c, d] so rotate & flip compose accurately in any order
                        let orientation = [1, 0, 0, 1];
                        let cropRatio = 'free';
                        let cropRect = null; // Normalized { x, y, w, h } in [0..1] on rotated workCanvas
                        let maxW = 0;
                        let maxH = 0;
                        let quality = 90;

                        // Detect browser Canvas WebP export capability once per page session
                        const supportsWebpExport = detectWebpExportSupport();

                        let outputMime = origMime === 'image/webp' && !supportsWebpExport
                            ? 'image/png'
                            : (origMime || 'image/png');
                        const autoPlaceholder = this.escapeAttr(this.t('ui.auto_placeholder'));

                        const formatOptions = [
                            `<option value="image/jpeg" ${outputMime === 'image/jpeg' ? 'selected' : ''}>JPEG</option>`,
                            `<option value="image/png" ${outputMime === 'image/png' ? 'selected' : ''}>PNG</option>`,
                            supportsWebpExport ? `<option value="image/webp" ${outputMime === 'image/webp' ? 'selected' : ''}>WebP</option>` : '',
                        ].join('');

                        this.openModal(`${this.t('modals.edit_image_title')} — ${name}`, `
            <div class="liveux-fm-modal-body">
                <div class="liveux-fm-stage is-checker" style="aspect-ratio: 16 / 10; max-height: 290px; margin-bottom: 10px; user-select: none;">
                    <canvas data-editor-canvas class="liveux-fm-crop-canvas" style="max-width: 100%; max-height: 100%; display: block;"></canvas>
                </div>

                <div class="liveux-fm-row-between liveux-fm-row-wrap" style="margin-bottom: 8px; gap: 6px;">
                    <div class="liveux-fm-btn-group">
                        <button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-ed-op="rotL" title="${this.escapeAttr(this.t('modals.rotate_left'))}" aria-label="${this.escapeAttr(this.t('modals.rotate_left'))}">↺ 90°</button>
                        <button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-ed-op="rotR" title="${this.escapeAttr(this.t('modals.rotate_right'))}" aria-label="${this.escapeAttr(this.t('modals.rotate_right'))}">↻ 90°</button>
                        <button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-ed-op="flipH" title="${this.escapeAttr(this.t('modals.flip_h'))}" aria-label="${this.escapeAttr(this.t('modals.flip_h'))}">⇄</button>
                        <button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-ed-op="flipV" title="${this.escapeAttr(this.t('modals.flip_v'))}" aria-label="${this.escapeAttr(this.t('modals.flip_v'))}">⇅</button>
                    </div>
                    <div class="liveux-fm-row-sm liveux-fm-row-wrap">
                        <div class="liveux-fm-segmented" data-ed-ratios>
                            <button type="button" class="is-active" aria-pressed="true" data-ed-ratio="free">${this.escapeHtml(this.t('modals.crop_free'))}</button>
                            <button type="button" aria-pressed="false" data-ed-ratio="1:1">1:1</button>
                            <button type="button" aria-pressed="false" data-ed-ratio="4:3">4:3</button>
                            <button type="button" aria-pressed="false" data-ed-ratio="16:9">16:9</button>
                        </div>
                        <button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-ed-crop-reset title="${this.escapeAttr(this.t('modals.crop_reset'))}" aria-label="${this.escapeAttr(this.t('modals.crop_reset'))}">↺</button>
                    </div>
                </div>

                <div class="liveux-fm-row-between liveux-fm-row-wrap" style="gap: 8px; padding: 8px 0; border-top: 1px solid var(--liveux-fm-border); border-bottom: 1px solid var(--liveux-fm-border); margin-bottom: 6px;">
                    <div class="liveux-fm-row-sm liveux-fm-row-wrap">
                        <span class="liveux-fm-muted liveux-fm-text-xs">${this.escapeHtml(this.t('modals.resize_width'))}:</span>
                        <input type="number" min="16" max="8192" class="liveux-fm-input liveux-fm-mono" style="width: 68px; height: 24px; font-size: 0.72rem; padding: 0 6px;" placeholder="${autoPlaceholder}" aria-label="${this.escapeAttr(this.t('modals.resize_width'))}" data-ed-max-w>
                        <span class="liveux-fm-muted liveux-fm-text-xs">${this.escapeHtml(this.t('modals.resize_height'))}:</span>
                        <input type="number" min="16" max="8192" class="liveux-fm-input liveux-fm-mono" style="width: 68px; height: 24px; font-size: 0.72rem; padding: 0 6px;" placeholder="${autoPlaceholder}" aria-label="${this.escapeAttr(this.t('modals.resize_height'))}" data-ed-max-h>
                    </div>
                    <div class="liveux-fm-row-sm liveux-fm-row-wrap">
                        <span class="liveux-fm-muted liveux-fm-text-xs">${this.escapeHtml(this.t('modals.output_format'))}:</span>
                        <select class="liveux-fm-select liveux-fm-select-xs" aria-label="${this.escapeAttr(this.t('modals.output_format'))}" data-ed-format>${formatOptions}</select>
                        <span class="liveux-fm-muted liveux-fm-text-xs" data-ed-quality-wrap>${this.escapeHtml(this.t('modals.output_quality'))}:
                            <input type="range" class="liveux-fm-range" min="50" max="100" step="5" value="90" style="width: 64px; vertical-align: middle;" aria-label="${this.escapeAttr(this.t('modals.output_quality'))}" data-ed-quality>
                            <span class="liveux-fm-mono" data-ed-quality-val>90%</span>
                        </span>
                    </div>
                </div>

                <div class="liveux-fm-row-between" style="font-size: 0.7rem;">
                    <span class="liveux-fm-muted">${this.escapeHtml(this.t('modals.crop_hint'))}</span>
                    <span class="liveux-fm-muted liveux-fm-mono" dir="ltr" data-ed-dims>…</span>
                </div>
            </div>
            <div class="liveux-fm-modal-footer is-between">
                <button type="button" class="liveux-fm-btn" data-fm-cancel>${this.escapeHtml(this.t('actions.cancel'))}</button>
                <div class="liveux-fm-row">
                    <button type="button" class="liveux-fm-btn liveux-fm-btn-outline-primary" data-ed-save="overwrite" disabled>${this.escapeHtml(this.t('modals.save_overwrite'))}</button>
                    <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" data-ed-save="copy" disabled>${this.escapeHtml(this.t('modals.save_copy'))}</button>
                </div>
            </div>
        `);

                        if (this.hasModalBodyTarget === false || !this.modalBodyTarget) {
                            return;
                        }
                        const canvas = this.modalBodyTarget.querySelector('[data-editor-canvas]');
                        const editorModalHtmlSnapshot = canvas ? null : this.modalBodyTarget?.innerHTML;
                        const dimsEl = this.modalBodyTarget.querySelector('[data-ed-dims]');
                        const maxWInput = this.modalBodyTarget.querySelector('[data-ed-max-w]');
                        const maxHInput = this.modalBodyTarget.querySelector('[data-ed-max-h]');
                        const formatSelect = this.modalBodyTarget.querySelector('[data-ed-format]');
                        const qualityWrap = this.modalBodyTarget.querySelector('[data-ed-quality-wrap]');
                        const qualityInput = this.modalBodyTarget.querySelector('[data-ed-quality]');
                        const qualityVal = this.modalBodyTarget.querySelector('[data-ed-quality-val]');
                        const overwriteBtn = this.modalBodyTarget.querySelector('[data-ed-save="overwrite"]');
                        const saveCopyBtn = this.modalBodyTarget.querySelector('[data-ed-save="copy"]');
                        const saveButtons = Array.from(this.modalBodyTarget.querySelectorAll('[data-ed-save]'));

                        // Pre-scaled preview buffer ONLY during interactive editing (no 96 MB full-res workCanvas!).
                        // Full-resolution transform + crop + resize happens in one draw onto exportCanvas at save time.
                        const previewBaseCanvas = document.createElement('canvas');
                        previewBaseCanvas.width = 0;
                        previewBaseCanvas.height = 0;
                        let rotW = 0;
                        let rotH = 0;
                        let imageLoaded = false;
                        let isSaving = false;
                        let disposed = false;
                        let saveAbortController = null;
                        let activeCropCleanup = null;
                        const img = new Image();
                        img.crossOrigin = 'anonymous';
                        this._editorImage = img;

                        const releaseEditorResources = () => {
                            disposed = true;
                            if (activeCropCleanup) {
                                const fn = activeCropCleanup;
                                activeCropCleanup = null;
                                fn();
                                if (this.activeDragCleanup === fn) {
                                    this.activeDragCleanup = null;
                                }
                            }
                            if (saveAbortController) {
                                try { saveAbortController.abort(); } catch (_) { }
                                saveAbortController = null;
                            }
                            if (this._editorRenderRaf) {
                                cancelAnimationFrame(this._editorRenderRaf);
                                this._editorRenderRaf = null;
                            }
                            img.onload = null;
                            img.onerror = null;
                            try { img.removeAttribute?.('src'); } catch (_) { }
                            rotW = 0;
                            rotH = 0;
                            previewBaseCanvas.width = 0;
                            previewBaseCanvas.height = 0;
                            if (canvas) {
                                canvas.width = 0;
                                canvas.height = 0;
                            }
                            if (this._editorImage === img) {
                                this._editorImage = null;
                            }
                            if (this._editorCleanup === releaseEditorResources) {
                                this._editorCleanup = null;
                            }
                        };
                        this._editorCleanup = releaseEditorResources;

                        const computePreviewDims = (w, h) => {
                            const dpr = Math.min(2, Math.max(1, (typeof window !== 'undefined' && Number(window.devicePixelRatio)) || 1));
                            const maxSide = Math.round(640 * dpr);
                            const longest = Math.max(w, h);
                            if (longest <= maxSide) {
                                return { pvW: w, pvH: h };
                            }
                            const scale = maxSide / longest;
                            return {
                                pvW: Math.max(1, Math.round(w * scale)),
                                pvH: Math.max(1, Math.round(h * scale)),
                            };
                        };

                        const MAX_EXPORT_DIM = 8192;
                        const MAX_EXPORT_PIXELS = 40_000_000;
                        const computeOutputMetrics = () => {
                            if (!rotW || !rotH) {
                                return { sx: 0, sy: 0, sw: 0, sh: 0, outW: 0, outH: 0 };
                            }
                            const rect = cropRect || { x: 0, y: 0, w: 1, h: 1 };
                            const sx = Math.min(Math.max(0, rotW - 1), Math.max(0, Math.round(rect.x * rotW)));
                            const sy = Math.min(Math.max(0, rotH - 1), Math.max(0, Math.round(rect.y * rotH)));
                            const sw = Math.max(1, Math.min(rotW - sx, Math.round(rect.w * rotW)));
                            const sh = Math.max(1, Math.min(rotH - sy, Math.round(rect.h * rotH)));

                            const effMaxW = maxW > 0 ? Math.max(16, Math.min(MAX_EXPORT_DIM, maxW)) : MAX_EXPORT_DIM;
                            const effMaxH = maxH > 0 ? Math.max(16, Math.min(MAX_EXPORT_DIM, maxH)) : MAX_EXPORT_DIM;
                            let scale = 1;
                            if (sw > effMaxW) {
                                scale = Math.min(scale, effMaxW / sw);
                            }
                            if (sh > effMaxH) {
                                scale = Math.min(scale, effMaxH / sh);
                            }
                            if ((sw * scale) * (sh * scale) > MAX_EXPORT_PIXELS) {
                                scale = Math.min(scale, Math.sqrt(MAX_EXPORT_PIXELS / (sw * sh)));
                            }
                            const outW = Math.max(1, Math.round(sw * scale));
                            const outH = Math.max(1, Math.round(sh * scale));
                            return { sx, sy, sw, sh, outW, outH };
                        };

                        const updateOutputDimsLabel = () => {
                            if (!dimsEl || !imageLoaded || !rotW || !rotH) {
                                return;
                            }
                            const { outW, outH } = computeOutputMetrics();
                            dimsEl.textContent = `${this.formatNumber(outW)} × ${this.formatNumber(outH)} px`;
                        };

                        const syncFormatUi = () => {
                            const isLossless = outputMime === 'image/png';
                            if (qualityWrap) {
                                qualityWrap.style.opacity = isLossless ? '0.45' : '1';
                            }
                            if (qualityInput) {
                                qualityInput.disabled = isLossless || isSaving;
                            }
                            if (formatSelect) {
                                formatSelect.disabled = isSaving;
                            }
                            if (maxWInput) {
                                maxWInput.disabled = isSaving;
                            }
                            if (maxHInput) {
                                maxHInput.disabled = isSaving;
                            }
                            const canTransform = Boolean(imageLoaded && !isSaving);
                            this.modalBodyTarget.querySelectorAll('[data-ed-op], [data-ed-ratio], [data-ed-crop-reset]').forEach((actionBtn) => {
                                actionBtn.disabled = !canTransform;
                            });
                            if (saveCopyBtn) {
                                saveCopyBtn.disabled = !imageLoaded || isSaving;
                            }
                            if (overwriteBtn) {
                                const canDel = Boolean((this.getCapabilities?.() ?? this.capabilitiesValue)?.delete);
                                const canOverwriteNow = Boolean(imageLoaded && !isSaving && canDel && origMime && outputMime === origMime);
                                overwriteBtn.disabled = !canOverwriteNow;
                                overwriteBtn.title = !canOverwriteNow && !isSaving
                                    ? (!canDel
                                        ? this.t('errors.access_denied')
                                        : (imageLoaded && origMime && outputMime !== origMime ? this.t('errors.overwrite_format_mismatch') : ''))
                                    : '';
                            }
                        };
                        syncFormatUi();

                        const renderCropOverlay = () => {
                            if (!canvas || typeof canvas.getContext !== 'function' || !imageLoaded || !rotW || !rotH || canvas.isConnected === false) {
                                return;
                            }
                            const pvW = previewBaseCanvas.width || computePreviewDims(rotW, rotH).pvW;
                            const pvH = previewBaseCanvas.height || computePreviewDims(rotW, rotH).pvH;
                            if (canvas.width !== pvW || canvas.height !== pvH) {
                                canvas.width = pvW;
                                canvas.height = pvH;
                            }
                            const ctx = canvas.getContext('2d');
                            if (!ctx) {
                                return;
                            }
                            ctx.clearRect(0, 0, pvW, pvH);
                            if (previewBaseCanvas.width && previewBaseCanvas.height) {
                                ctx.drawImage(previewBaseCanvas, 0, 0, pvW, pvH);
                            }

                            if (cropRect && cropRect.w > 0.01 && cropRect.h > 0.01) {
                                const cx = cropRect.x * pvW;
                                const cy = cropRect.y * pvH;
                                const cw = cropRect.w * pvW;
                                const ch = cropRect.h * pvH;

                                ctx.save();
                                ctx.fillStyle = 'rgba(15, 23, 42, 0.55)';
                                ctx.beginPath();
                                ctx.rect(0, 0, pvW, pvH);
                                ctx.rect(cx, cy, cw, ch);
                                ctx.fill('evenodd');

                                const lineW = Math.max(2, Math.round(Math.max(pvW, pvH) / 260));
                                ctx.strokeStyle = '#ffffff';
                                ctx.lineWidth = lineW;
                                ctx.setLineDash([lineW * 4, lineW * 3]);
                                ctx.strokeRect(cx + lineW / 2, cy + lineW / 2, Math.max(1, cw - lineW), Math.max(1, ch - lineW));
                                ctx.restore();
                            }

                            updateOutputDimsLabel();
                        };

                        const scheduleOverlayRender = () => {
                            if (this._editorRenderRaf) {
                                return;
                            }
                            this._editorRenderRaf = requestAnimationFrame(() => {
                                this._editorRenderRaf = null;
                                renderCropOverlay();
                            });
                        };

                        const rebuildPreviewCanvas = () => {
                            if (disposed || this.isDisconnected || !img.naturalWidth || (canvas && canvas.isConnected === false)) {
                                return;
                            }
                            const swapped = Math.abs(orientation[1]) === 1;
                            rotW = swapped ? img.naturalHeight : img.naturalWidth;
                            rotH = swapped ? img.naturalWidth : img.naturalHeight;

                            if (!canvas) {
                                return;
                            }
                            const { pvW, pvH } = computePreviewDims(rotW, rotH);
                            previewBaseCanvas.width = pvW;
                            previewBaseCanvas.height = pvH;
                            const pctx = previewBaseCanvas.getContext('2d');
                            if (pctx) {
                                pctx.clearRect(0, 0, pvW, pvH);
                                pctx.save();
                                pctx.translate(pvW / 2, pvH / 2);
                                pctx.scale(pvW / rotW, pvH / rotH);
                                if (typeof pctx.transform === 'function') {
                                    pctx.transform(orientation[0], orientation[1], orientation[2], orientation[3], 0, 0);
                                }
                                pctx.drawImage(img, -img.naturalWidth / 2, -img.naturalHeight / 2);
                                pctx.restore();
                            }
                            canvas.width = pvW;
                            canvas.height = pvH;
                            renderCropOverlay();
                        };

                        const applyCenteredRatioCrop = (ratioStr) => {
                            if (ratioStr === 'free' || !rotW || !rotH) {
                                cropRect = null;
                                return;
                            }
                            const [rw, rh] = ratioStr.split(':').map(Number);
                            const targetRatio = rw / rh;
                            const curRatio = rotW / rotH;
                            if (curRatio > targetRatio) {
                                const wNorm = (rotH * targetRatio) / rotW;
                                cropRect = { x: (1 - wNorm) / 2, y: 0, w: wNorm, h: 1 };
                            } else {
                                const hNorm = (rotW / targetRatio) / rotH;
                                cropRect = { x: 0, y: (1 - hNorm) / 2, w: 1, h: hNorm };
                            }
                        };

                        let dragStart = null;
                        let activePointerId = null;
                        let cachedCanvasRect = null;
                        const pointToNorm = (e) => {
                            const rect = cachedCanvasRect || canvas.getBoundingClientRect();
                            const clientX = e.touches ? e.touches[0].clientX : e.clientX;
                            const clientY = e.touches ? e.touches[0].clientY : e.clientY;
                            return {
                                x: Math.min(1, Math.max(0, (clientX - rect.left) / Math.max(1, rect.width))),
                                y: Math.min(1, Math.max(0, (clientY - rect.top) / Math.max(1, rect.height))),
                            };
                        };

                        const onCropMove = (e) => {
                            if (disposed) {
                                cleanupCropDrag();
                                return;
                            }
                            if (!dragStart || !rotW || !rotH) {
                                return;
                            }
                            if (activePointerId !== null && typeof e?.pointerId === 'number' && e.pointerId !== activePointerId) {
                                return;
                            }
                            const cur = pointToNorm(e);
                            let dx = cur.x - dragStart.x;
                            let dy = cur.y - dragStart.y;

                            if (cropRatio !== 'free') {
                                const [rw, rh] = cropRatio.split(':').map(Number);
                                const targetRatio = rw / rh;
                                const signX = dx < 0 ? -1 : 1;
                                const signY = dy < 0 ? -1 : 1;
                                const maxPxW = (signX > 0 ? (1 - dragStart.x) : dragStart.x) * rotW;
                                const maxPxH = (signY > 0 ? (1 - dragStart.y) : dragStart.y) * rotH;
                                const desiredW = Math.max(Math.abs(dx) * rotW, Math.abs(dy) * rotH * targetRatio);
                                let pxW = Math.min(desiredW, maxPxW);
                                let pxH = pxW / targetRatio;
                                if (pxH > maxPxH) {
                                    pxH = maxPxH;
                                    pxW = pxH * targetRatio;
                                }
                                dx = signX * (pxW / rotW);
                                dy = signY * (pxH / rotH);
                            }

                            const x1 = Math.min(1, Math.max(0, Math.min(dragStart.x, dragStart.x + dx)));
                            const y1 = Math.min(1, Math.max(0, Math.min(dragStart.y, dragStart.y + dy)));
                            const x2 = Math.min(1, Math.max(0, Math.max(dragStart.x, dragStart.x + dx)));
                            const y2 = Math.min(1, Math.max(0, Math.max(dragStart.y, dragStart.y + dy)));
                            cropRect = { x: x1, y: y1, w: x2 - x1, h: y2 - y1 };
                            scheduleOverlayRender();
                        };

                        const cleanupCropDrag = () => {
                            dragStart = null;
                            activePointerId = null;
                            cachedCanvasRect = null;
                            if (this._editorRenderRaf) {
                                cancelAnimationFrame(this._editorRenderRaf);
                                this._editorRenderRaf = null;
                            }
                            document.removeEventListener('pointermove', onCropMove);
                            document.removeEventListener('pointerup', onCropEnd);
                            document.removeEventListener('pointercancel', onCropEnd);
                            window.removeEventListener('blur', onCropEnd);
                        };

                        const onCropEnd = (e) => {
                            if (disposed) {
                                cleanupCropDrag();
                                return;
                            }
                            if (!dragStart) {
                                return;
                            }
                            if (e && e.type !== 'blur' && activePointerId !== null && typeof e.pointerId === 'number' && e.pointerId !== activePointerId) {
                                return;
                            }
                            if (this.activeDragCleanup === cleanupCropDrag) {
                                this.activeDragCleanup = null;
                            }
                            cleanupCropDrag();
                            if (cropRect && (cropRect.w < 0.02 || cropRect.h < 0.02)) {
                                if (cropRatio && cropRatio !== 'free') {
                                    applyCenteredRatioCrop(cropRatio);
                                } else {
                                    cropRect = null;
                                }
                            }
                            renderCropOverlay();
                        };

                        activeCropCleanup = cleanupCropDrag;

                        canvas?.addEventListener('pointerdown', (e) => {
                            if (disposed || !imageLoaded || !img.naturalWidth || isSaving) {
                                return;
                            }
                            if (e.pointerType === 'mouse' && typeof e.button === 'number' && e.button !== 0) {
                                return;
                            }
                            if (activePointerId !== null) {
                                return;
                            }
                            e.preventDefault();
                            activePointerId = typeof e.pointerId === 'number' ? e.pointerId : null;
                            cachedCanvasRect = typeof canvas.getBoundingClientRect === 'function' ? canvas.getBoundingClientRect() : null;
                            dragStart = pointToNorm(e);
                            this.registerDragCleanup(cleanupCropDrag);
                            document.addEventListener('pointermove', onCropMove);
                            document.addEventListener('pointerup', onCropEnd);
                            document.addEventListener('pointercancel', onCropEnd);
                            window.addEventListener('blur', onCropEnd);
                        });

                        img.onload = () => {
                            if (disposed || this.isDisconnected || (canvas && canvas.isConnected === false)) {
                                return;
                            }
                            imageLoaded = img.naturalWidth > 0 && img.naturalHeight > 0;
                            rebuildPreviewCanvas();
                            syncFormatUi();
                        };
                        img.onerror = () => {
                            if (disposed || this.isDisconnected) {
                                return;
                            }
                            imageLoaded = false;
                            rotW = 0;
                            rotH = 0;
                            previewBaseCanvas.width = 0;
                            previewBaseCanvas.height = 0;
                            if (dimsEl) {
                                dimsEl.textContent = this.t('errors.preview_unsupported');
                            }
                            syncFormatUi();
                        };
                        if (editorSrcUrl) {
                            img.src = editorSrcUrl;
                        } else {
                            if (dimsEl) {
                                dimsEl.textContent = this.t('errors.preview_unsupported');
                            }
                            syncFormatUi();
                        }

                        this.modalBodyTarget.querySelectorAll('[data-ed-op]').forEach((btn) => {
                            btn.addEventListener('click', () => {
                                if (disposed || isSaving || !imageLoaded || !rotW || !rotH) {
                                    return;
                                }
                                const [a, b, c, d] = orientation;
                                const op = btn.dataset.edOp;
                                if (op === 'rotL') {
                                    orientation = [b, -a, d, -c];
                                } else if (op === 'rotR') {
                                    orientation = [-b, a, -d, c];
                                } else if (op === 'flipH') {
                                    orientation = [-a, b, -c, d];
                                } else if (op === 'flipV') {
                                    orientation = [a, -b, c, -d];
                                }
                                cropRatio = 'free';
                                cropRect = null;
                                this.modalBodyTarget.querySelectorAll('[data-ed-ratio]').forEach((rb) => {
                                    const active = rb.dataset.edRatio === 'free';
                                    rb.classList.toggle('is-active', active);
                                    rb.setAttribute('aria-pressed', active ? 'true' : 'false');
                                });
                                rebuildPreviewCanvas();
                            });
                        });

                        this.modalBodyTarget.querySelectorAll('[data-ed-ratio]').forEach((btn) => {
                            btn.addEventListener('click', () => {
                                if (disposed || isSaving || !imageLoaded || !rotW || !rotH) {
                                    return;
                                }
                                cropRatio = btn.dataset.edRatio || 'free';
                                this.modalBodyTarget.querySelectorAll('[data-ed-ratio]').forEach((b) => {
                                    const active = b.dataset.edRatio === cropRatio;
                                    b.classList.toggle('is-active', active);
                                    b.setAttribute('aria-pressed', active ? 'true' : 'false');
                                });
                                applyCenteredRatioCrop(cropRatio);
                                renderCropOverlay();
                            });
                        });

                        this.modalBodyTarget.querySelector('[data-ed-crop-reset]')?.addEventListener('click', () => {
                            if (disposed || isSaving || !imageLoaded || !rotW || !rotH) {
                                return;
                            }
                            cropRatio = 'free';
                            cropRect = null;
                            this.modalBodyTarget.querySelectorAll('[data-ed-ratio]').forEach((b) => {
                                const active = b.dataset.edRatio === 'free';
                                b.classList.toggle('is-active', active);
                                b.setAttribute('aria-pressed', active ? 'true' : 'false');
                            });
                            renderCropOverlay();
                        });

                        maxWInput?.addEventListener('input', (e) => {
                            maxW = Math.max(0, parseInt(e.target.value, 10) || 0);
                            updateOutputDimsLabel();
                        });
                        maxWInput?.addEventListener('change', (e) => {
                            if (maxW > 0) {
                                maxW = Math.max(16, Math.min(MAX_EXPORT_DIM, maxW));
                                e.target.value = String(maxW);
                            }
                            updateOutputDimsLabel();
                        });
                        maxHInput?.addEventListener('input', (e) => {
                            maxH = Math.max(0, parseInt(e.target.value, 10) || 0);
                            updateOutputDimsLabel();
                        });
                        maxHInput?.addEventListener('change', (e) => {
                            if (maxH > 0) {
                                maxH = Math.max(16, Math.min(MAX_EXPORT_DIM, maxH));
                                e.target.value = String(maxH);
                            }
                            updateOutputDimsLabel();
                        });
                        formatSelect?.addEventListener('change', (e) => {
                            outputMime = e.target.value || origMime || 'image/png';
                            syncFormatUi();
                        });
                        qualityInput?.addEventListener('input', (e) => {
                            quality = Math.min(100, Math.max(50, parseInt(e.target.value, 10) || 90));
                            if (qualityVal) {
                                qualityVal.textContent = `${quality}%`;
                            }
                        });

                        this.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => this.closeModal());
                        saveButtons.forEach((btn) => {
                            btn.addEventListener('click', () => {
                                if (disposed || isSaving || btn.disabled || !imageLoaded || !rotW || !rotH) {
                                    return;
                                }
                                isSaving = true;
                                syncFormatUi();
                                const saveMode = btn.dataset.edSave || 'copy';
                                const { sx, sy, sw, sh, outW, outH } = computeOutputMetrics();
                                const exportCanvas = document.createElement('canvas');
                                try {
                                    exportCanvas.width = outW;
                                    exportCanvas.height = outH;
                                    const ectx = exportCanvas.getContext('2d');
                                    if (!ectx) {
                                        throw new Error('Canvas 2D context unavailable');
                                    }
                                    if (outputMime === 'image/jpeg') {
                                        ectx.fillStyle = '#ffffff';
                                        ectx.fillRect(0, 0, outW, outH);
                                    }
                                    // Apply orientation + crop + downscale in a single pass directly from decoded img
                                    ectx.save();
                                    ectx.scale(outW / sw, outH / sh);
                                    ectx.translate((rotW / 2) - sx, (rotH / 2) - sy);
                                    if (typeof ectx.transform === 'function') {
                                        ectx.transform(orientation[0], orientation[1], orientation[2], orientation[3], 0, 0);
                                    }
                                    ectx.drawImage(img, -img.naturalWidth / 2, -img.naturalHeight / 2);
                                    ectx.restore();

                                    exportCanvas.toBlob(async (blob) => {
                                        exportCanvas.width = 0;
                                        exportCanvas.height = 0;
                                        if (disposed || this.isDisconnected) {
                                            isSaving = false;
                                            return;
                                        }
                                        if (!blob) {
                                            isSaving = false;
                                            this.showStatus(this.t('errors.action_failed'), 'danger');
                                            syncFormatUi();
                                            return;
                                        }
                                        const imageEditUrl = this._getApiUrl?.('imageEditUrlValue') ?? this.imageEditUrlValue;
                                        if (!imageEditUrl) {
                                            isSaving = false;
                                            this.showStatus(this.t('errors.action_failed'), 'danger');
                                            syncFormatUi();
                                            return;
                                        }
                                        const saveLoadingScope = `editor:${this._editorSaveSeq = (this._editorSaveSeq || 0) + 1}`;
                                        this.setLoading(true, saveLoadingScope);
                                        const fd = new FormData();
                                        fd.append('profile', sourceProfile);
                                        fd.append('volume', sourceVolume || '');
                                        fd.append('locale', sourceLocale);
                                        fd.append('path', path);
                                        fd.append('saveMode', saveMode);
                                        fd.append('file', blob, name);
                                        const abortCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
                                        saveAbortController = abortCtrl;
                                        try {
                                            const res = await fetch(imageEditUrl, {
                                                method: 'POST',
                                                headers: this.csrfHeaders(),
                                                body: fd,
                                                signal: abortCtrl ? abortCtrl.signal : undefined,
                                            });
                                            if (disposed || this.isDisconnected || abortCtrl?.signal?.aborted) {
                                                return;
                                            }
                                            const rawData = await res.json().catch(() => ({}));
                                            const data = rawData && typeof rawData === 'object' && !Array.isArray(rawData) ? rawData : {};
                                            if (disposed || this.isDisconnected || abortCtrl?.signal?.aborted) {
                                                return;
                                            }
                                            if (!res.ok || !data.ok) {
                                                isSaving = false;
                                                this.showStatus(data.error || this.t('errors.action_failed'), 'danger');
                                                syncFormatUi();
                                                return;
                                            }
                                            isSaving = false;
                                            if (
                                                this.isModalOpen()
                                                && this.hasModalBodyTarget !== false
                                                && this.modalBodyTarget
                                                && (canvas ? this.modalBodyTarget.contains(canvas) : this.modalBodyTarget.innerHTML === editorModalHtmlSnapshot)
                                            ) {
                                                this.closeModal();
                                            } else {
                                                releaseEditorResources();
                                            }
                                            this.showStatus(data.message || this.t('messages.saved'), 'success');
                                            if (this.imageDimsCache && typeof this.imageDimsCache.delete === 'function') {
                                                const cacheProfile = sourceProfile ?? this.profileValue ?? '';
                                                const cacheVol = sourceVolume ?? this.volumeValue ?? '';
                                                const prefixes = [`${cacheProfile}::${cacheVol}::${path}::`];
                                                if (typeof data.path === 'string' && data.path !== '' && data.path !== path) {
                                                    prefixes.push(`${cacheProfile}::${cacheVol}::${data.path}::`);
                                                }
                                                for (const cacheKey of Array.from(this.imageDimsCache.keys())) {
                                                    if (prefixes.some((p) => String(cacheKey).startsWith(p))) {
                                                        this.imageDimsCache.delete(cacheKey);
                                                    }
                                                }
                                                if (url) {
                                                    this.imageDimsCache.delete(url);
                                                }
                                                if (downloadUrl) {
                                                    this.imageDimsCache.delete(downloadUrl);
                                                }
                                                if (typeof data.url === 'string' && data.url !== '') {
                                                    this.imageDimsCache.delete(data.url);
                                                }
                                            }
                                            const editedDir = typeof data.path === 'string'
                                                ? (data.path.includes('/') ? data.path.slice(0, data.path.lastIndexOf('/')) : '')
                                                : (path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '');
                                            const caps = this.getCapabilities?.() || this.capabilitiesValue || {};
                                            const needsTree = caps.showFolderItemCount === true;
                                            if ((this.profileValue || '') === sourceProfile) {
                                                if (typeof this.invalidateScope === 'function') {
                                                    this.invalidateScope(sourceVolume, [editedDir], { tree: needsTree });
                                                } else {
                                                    this.invalidateClientCaches();
                                                }
                                                if (!this.isDisconnected && !this.trashMode && this.volumeValue === sourceVolume) {
                                                    await this.refreshDirectoryAndTree({ includeTree: needsTree });
                                                }
                                            }
                                        } catch (err) {
                                            isSaving = false;
                                            if (!this.isDisconnected && err?.name !== 'AbortError' && !abortCtrl?.signal?.aborted) {
                                                this.showStatus(this.t('errors.network'), 'danger');
                                                syncFormatUi();
                                            }
                                        } finally {
                                            if (saveAbortController === abortCtrl) {
                                                saveAbortController = null;
                                            }
                                            isSaving = false;
                                            if (!this.isDisconnected) {
                                                this.setLoading(false, saveLoadingScope);
                                            }
                                        }
                                    }, outputMime, quality / 100);
                                } catch (_) {
                                    exportCanvas.width = 0;
                                    exportCanvas.height = 0;
                                    isSaving = false;
                                    this.showStatus(this.t('errors.action_failed'), 'danger');
                                    syncFormatUi();
                                }
                            });
                        });
                    }
