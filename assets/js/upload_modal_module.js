/**
 * Lazy-loaded Upload Modal, Upload Queue UI, Cancel Confirmation, and Client Image Constraint Checks
 * for LiveUX FileManagerBundle. Loaded on demand via dynamic `import('../js/upload_modal_module.js')`.
 */

function formatImageConstraintsHint(ctrl) {
    const c = ctrl.getImageConstraints?.() ?? ctrl.imageConstraintsValue ?? {};
    const parts = [];
    if (c.minWidth || c.minHeight) {
        parts.push(`${ctrl.t('ui.min_label')} ${c.minWidth || 0}×${c.minHeight || 0}px`);
    }
    if (c.maxWidth || c.maxHeight) {
        parts.push(`${ctrl.t('ui.max_label')} ${c.maxWidth || '∞'}×${c.maxHeight || '∞'}px`);
    }
    if (c.aspectRatio) {
        parts.push(String(c.aspectRatio));
    }
    if (parts.length === 0) {
        return '';
    }
    return ctrl.t('modals.upload_image_constraints', { rules: parts.join(', ') });
}

function parseAspectRatioValue(raw) {
    const m = String(raw || '').trim().match(/^(\d+(?:\.\d+)?)\s*[:/]\s*(\d+(?:\.\d+)?)$/);
    if (!m) {
        return null;
    }
    const w = parseFloat(m[1]);
    const h = parseFloat(m[2]);
    return w > 0 && h > 0 ? (w / h) : null;
}

/**
 * Fast 64 KB binary header parser for PNG, GIF, WebP (VP8/VP8L/VP8X), and JPEG SOF segments.
 * Avoids full 24MP pixel buffer decoding (~96 MB RAM per concurrent file) during upload pre-flight.
 */
async function readImageDimensionsFromHeader(file) {
    if (!file || typeof file.slice !== 'function') {
        return null;
    }
    try {
        const buf = await file.slice(0, 65536).arrayBuffer();
        const bytes = new Uint8Array(buf);
        const len = bytes.length;
        if (len < 16) {
            return null;
        }
        const view = new DataView(buf);
        // PNG: 89 50 4E 47 0D 0A 1A 0A + IHDR at offset 12..24
        if (len >= 24 && bytes[0] === 0x89 && bytes[1] === 0x50 && bytes[2] === 0x4E && bytes[3] === 0x47) {
            return { width: view.getUint32(16, false), height: view.getUint32(20, false) };
        }
        // GIF87a / GIF89a
        if (bytes[0] === 0x47 && bytes[1] === 0x49 && bytes[2] === 0x46 && bytes[3] === 0x38) {
            return { width: view.getUint16(6, true), height: view.getUint16(8, true) };
        }
        // WebP: RIFF....WEBP
        if (
            len >= 30
            && bytes[0] === 0x52 && bytes[1] === 0x49 && bytes[2] === 0x46 && bytes[3] === 0x46
            && bytes[8] === 0x57 && bytes[9] === 0x45 && bytes[10] === 0x42 && bytes[11] === 0x50
        ) {
            const c0 = bytes[12];
            const c1 = bytes[13];
            const c2 = bytes[14];
            const c3 = bytes[15];
            // VP8X (extended)
            if (c0 === 0x56 && c1 === 0x50 && c2 === 0x38 && c3 === 0x58) {
                // Bit 3 (0x08) flags an EXIF chunk; fall back to Image() so browser applies EXIF orientation.
                if ((bytes[20] & 0x08) !== 0) {
                    return null;
                }
                const w = 1 + (bytes[24] | (bytes[25] << 8) | (bytes[26] << 16));
                const h = 1 + (bytes[27] | (bytes[28] << 8) | (bytes[29] << 16));
                return { width: w, height: h };
            }
            // VP8L (lossless)
            if (c0 === 0x56 && c1 === 0x50 && c2 === 0x38 && c3 === 0x4C && bytes[20] === 0x2F) {
                const bits = view.getUint32(21, true);
                return { width: (bits & 0x3FFF) + 1, height: ((bits >> 14) & 0x3FFF) + 1 };
            }
            // VP8 (lossy)
            if (c0 === 0x56 && c1 === 0x50 && c2 === 0x38 && c3 === 0x20 && bytes[23] === 0x9D && bytes[24] === 0x01 && bytes[25] === 0x2A) {
                return { width: view.getUint16(26, true) & 0x3FFF, height: view.getUint16(28, true) & 0x3FFF };
            }
        }
        // JPEG: FF D8 (respects EXIF APP1 Orientation tags 5..8 that swap displayed width/height)
        if (bytes[0] === 0xFF && bytes[1] === 0xD8) {
            let offset = 2;
            let exifSwapsAxes = false;
            let exifParsed = false;
            while (offset + 4 < len) {
                if (bytes[offset] !== 0xFF) {
                    offset += 1;
                    continue;
                }
                while (offset < len && bytes[offset] === 0xFF) {
                    offset += 1;
                }
                if (offset >= len) {
                    break;
                }
                const marker = bytes[offset];
                offset += 1;
                if (marker === 0xD9 || marker === 0xDA) {
                    break;
                }
                if (marker === 0x01 || (marker >= 0xD0 && marker <= 0xD7)) {
                    continue;
                }
                if (offset + 2 > len) {
                    break;
                }
                const segLen = view.getUint16(offset, false);
                if (segLen < 2) {
                    break;
                }
                const segEnd = Math.min(len, offset + segLen);
                if (marker === 0xE1 && !exifParsed && segLen >= 16 && offset + 16 <= segEnd) {
                    // Check "Exif\0\0" header inside APP1 segment and read IFD0 tag 0x0112 (Orientation).
                    if (
                        bytes[offset + 2] === 0x45 && bytes[offset + 3] === 0x78
                        && bytes[offset + 4] === 0x69 && bytes[offset + 5] === 0x66
                        && bytes[offset + 6] === 0x00 && bytes[offset + 7] === 0x00
                    ) {
                        exifParsed = true;
                        const tiffStart = offset + 8;
                        const little = bytes[tiffStart] === 0x49 && bytes[tiffStart + 1] === 0x49;
                        const big = bytes[tiffStart] === 0x4D && bytes[tiffStart + 1] === 0x4D;
                        if ((little || big) && view.getUint16(tiffStart + 2, little) === 0x002A) {
                            const ifdOffset = view.getUint32(tiffStart + 4, little);
                            const ifdPos = tiffStart + ifdOffset;
                            if (ifdPos >= tiffStart && ifdPos + 2 <= segEnd) {
                                const entryCount = view.getUint16(ifdPos, little);
                                for (let e = 0; e < entryCount && ifdPos + 2 + (e + 1) * 12 <= segEnd; e += 1) {
                                    const entryPos = ifdPos + 2 + e * 12;
                                    if (view.getUint16(entryPos, little) === 0x0112) {
                                        const fieldType = view.getUint16(entryPos + 2, little);
                                        const fieldCount = view.getUint32(entryPos + 4, little);
                                        if (fieldType === 3 && fieldCount === 1) {
                                            const orient = view.getUint16(entryPos + 8, little);
                                            if (orient >= 5 && orient <= 8) {
                                                exifSwapsAxes = true;
                                            }
                                        }
                                        break;
                                    }
                                }
                            }
                        }
                    }
                }
                const isSof = (marker >= 0xC0 && marker <= 0xC3)
                    || (marker >= 0xC5 && marker <= 0xC7)
                    || (marker >= 0xC9 && marker <= 0xCB)
                    || (marker >= 0xCD && marker <= 0xCF);
                if (isSof && segLen >= 7 && offset + 7 <= segEnd) {
                    const rawW = view.getUint16(offset + 5, false);
                    const rawH = view.getUint16(offset + 3, false);
                    return exifSwapsAxes ? { width: rawH, height: rawW } : { width: rawW, height: rawH };
                }
                offset += segLen;
            }
        }
    } catch (_) { }
    return null;
}

async function readClientImageDimensions(file) {
    const fastDims = await readImageDimensionsFromHeader(file);
    if (fastDims && fastDims.width > 0 && fastDims.height > 0) {
        return fastDims;
    }
    return new Promise((resolve) => {
        if (typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function' || typeof Image === 'undefined') {
            resolve(null);
            return;
        }
        const url = URL.createObjectURL(file);
        const img = new Image();
        let settled = false;
        let timerId = null;
        const done = (dims) => {
            if (settled) {
                return;
            }
            settled = true;
            if (timerId !== null) {
                clearTimeout(timerId);
                timerId = null;
            }
            img.onload = null;
            img.onerror = null;
            try { img.removeAttribute?.('src'); } catch (_) { }
            try { URL.revokeObjectURL(url); } catch (_) { }
            resolve(dims);
        };
        timerId = setTimeout(() => done(null), 5000);
        img.onload = () => done({ width: img.naturalWidth || 0, height: img.naturalHeight || 0 });
        img.onerror = () => done(null);
        img.src = url;
    });
}

export async function checkClientImageConstraints(ctrl, file) {
    const ic = ctrl.getImageConstraints?.() ?? ctrl.imageConstraintsValue ?? {};
    if (!(ic.minWidth || ic.minHeight || ic.maxWidth || ic.maxHeight || ic.aspectRatio)) {
        return null;
    }
    const rasterTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/bmp'];
    if (!file?.type || !rasterTypes.includes(file.type.toLowerCase())) {
        return null;
    }
    const dims = await readClientImageDimensions(file);
    if (!dims || dims.width <= 0 || dims.height <= 0) {
        return null;
    }
    const c = ic;
    if ((c.minWidth && dims.width < c.minWidth) || (c.minHeight && dims.height < c.minHeight)) {
        return ctrl.t('errors.image_too_small', {
            name: file.name,
            width: dims.width,
            height: dims.height,
            minWidth: c.minWidth || 0,
            minHeight: c.minHeight || 0,
        });
    }
    if (!c.imageOptEnabled && ((c.maxWidth && dims.width > c.maxWidth) || (c.maxHeight && dims.height > c.maxHeight))) {
        return ctrl.t('errors.image_too_large_dim', {
            name: file.name,
            width: dims.width,
            height: dims.height,
            maxWidth: c.maxWidth || '∞',
            maxHeight: c.maxHeight || '∞',
        });
    }
    if (c.aspectRatio) {
        const expected = parseAspectRatioValue(c.aspectRatio);
        const tol = typeof c.aspectRatioTolerance === 'number' ? c.aspectRatioTolerance : 0.05;
        if (expected && Math.abs((dims.width / dims.height) - expected) / expected > tol) {
            return ctrl.t('errors.image_aspect_ratio', {
                name: file.name,
                width: dims.width,
                height: dims.height,
                expected: c.aspectRatio,
            });
        }
    }
    return null;
}

function resolveVolumeDisplayLabel(ctrl, volumeName) {
    if (!volumeName || volumeName === ctrl.volumeValue) {
        return ctrl.volumeLabelValue || ctrl.volumeValue || volumeName || '';
    }
    if (ctrl.hasVolumeSelectTarget && ctrl.volumeSelectTarget?.options) {
        const match = Array.from(ctrl.volumeSelectTarget.options).find((opt) => (opt.value || '').trim() === volumeName);
        const label = match?.textContent?.trim();
        if (label) {
            return label;
        }
    }
    if (ctrl.hasTreeTarget && typeof ctrl.treeTarget?.querySelectorAll === 'function') {
        const roots = ctrl.treeTarget.querySelectorAll('[data-tree-node][data-path=""]');
        for (const row of Array.from(roots)) {
            if (row?.dataset?.volume === volumeName) {
                const label = row.textContent?.trim();
                if (label) {
                    return label;
                }
            }
        }
    }
    return volumeName;
}

export function openUploadModal(ctrl, targetOverride = null, targetVolume = null) {
    const targetDir = typeof targetOverride === 'string' ? targetOverride : ctrl.pathValue;
    const sourceVolume = typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const volLabel = resolveVolumeDisplayLabel(ctrl, sourceVolume);
    const isCrossVolume = Boolean(sourceVolume && ctrl.volumeValue && sourceVolume !== ctrl.volumeValue);
    const targetLabel = targetDir
        ? (isCrossVolume ? `${volLabel}: /${targetDir}` : `/${targetDir}`)
        : `/ (${volLabel})`;
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    const allowUrl = Boolean(caps.remoteImport);
    const effectiveChunkBytes = Math.max(262144, ctrl.chunkSizeValue || 2097152);
    const chunkHint = ctrl.chunkEnabledValue
        ? `${ctrl.t('modals.upload_chunk_hint')} (${ctrl.formatBytes(effectiveChunkBytes)})`
        : '';
    const imgConstraintHint = formatImageConstraintsHint(ctrl);
    const directCfg = ctrl.getDirectUpload?.() ?? ctrl.directUploadValue;
    const rawAllow = typeof ctrl._memoJsonValue === 'function'
        ? ctrl._memoJsonValue('uploadAllowValue', 'upload-allow', [])
        : ctrl.uploadAllowValue;
    const allowList = Array.isArray(rawAllow) ? rawAllow : [];
    const IMG_EXT_ALLOW = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'svg', 'tif', 'tiff']);
    const imageOnlyAllow = allowList.length > 0
        && allowList.every((p) => {
            const norm = String(p || '').trim().toLowerCase();
            return norm.startsWith('image/') || IMG_EXT_ALLOW.has(norm.startsWith('.') ? norm.slice(1) : norm);
        });
    const svgOnlyAllow = allowList.length > 0
        && allowList.every((p) => {
            const norm = String(p || '').trim().toLowerCase();
            return norm === 'image/svg+xml' || norm === 'svg' || norm === '.svg';
        });
    const serverSideImages = Boolean(directCfg?.serverSideImages || imgConstraintHint);
    const isDirectActive = Boolean(
        directCfg?.enabled
        && !svgOnlyAllow
        && !(imageOnlyAllow && serverSideImages)
        && (ctrl._getApiUrl?.('presignUrlValue') ?? ctrl.presignUrlValue)
        && (ctrl._getApiUrl?.('presignCompleteUrlValue') ?? ctrl.presignCompleteUrlValue)
        && Boolean(directCfg.volumeDrivers && Object.prototype.hasOwnProperty.call(directCfg.volumeDrivers, sourceVolume || '') && directCfg.volumeDrivers[sourceVolume || ''] === 'AwsS3'),
    );
    const modalMax = ctrl.getEffectiveMaxUploadForVolume(sourceVolume, isDirectActive);
    const maxHint = [
        modalMax.label ? ctrl.t('modals.upload_max_size', { size: modalMax.label }) : '',
        imgConstraintHint,
        chunkHint,
    ].filter(Boolean).join(' • ');

    const tabsHtml = allowUrl
        ? `<div class="liveux-fm-segmented" style="margin-bottom: 12px;" data-up-tabs>
                <button type="button" class="is-active" aria-pressed="true" data-up-tab="device">${ctrl.escapeHtml(ctrl.t('modals.tab_device'))}</button>
                <button type="button" aria-pressed="false" data-up-tab="url">${ctrl.escapeHtml(ctrl.t('modals.tab_url'))}</button>
               </div>`
        : '';

    const urlPaneHtml = allowUrl
        ? `<form class="liveux-fm-hidden" data-up-pane="url" data-url-import-form>
                <input type="url" dir="ltr" class="liveux-fm-input liveux-fm-mono" style="margin-bottom: 8px;" name="url" aria-label="${ctrl.escapeAttr(ctrl.t('modals.tab_url'))}" placeholder="${ctrl.escapeAttr(ctrl.t('modals.url_placeholder'))}" required>
                <div class="liveux-fm-muted" style="font-size: 0.7rem; margin-bottom: 12px;">${ctrl.escapeHtml(ctrl.t('modals.url_hint'))}</div>
                <button type="submit" class="liveux-fm-btn liveux-fm-btn-primary liveux-fm-w-full">${ctrl.escapeHtml(ctrl.t('actions.import_url'))}</button>
               </form>`
        : '';

    ctrl.openModal(ctrl.t('modals.upload_title'), `
            <div class="liveux-fm-modal-body">
                <div class="liveux-fm-path-bar">
                    ${ctrl.renderFolderSvg(15, ctrl.sanitizeHexColor((ctrl.getIconSet?.() ?? ctrl.iconSetValue)?.defaultFolderColor) || '#2563eb')}
                    <span>${ctrl.escapeHtml(ctrl.t('modals.location'))}:</span>
                    <code dir="ltr" title="${ctrl.escapeAttr(targetLabel)}">${ctrl.escapeHtml(targetLabel)}</code>
                </div>
                ${tabsHtml}

                <div data-up-pane="device">
                    <div class="liveux-fm-dropzone" data-upload-dropzone>
                        <svg width="32" height="32" style="color: var(--liveux-fm-accent); margin-bottom: 8px;" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 16.5V9.75m0 0 3 3m-3-3-3 3M6.75 19.5a4.5 4.5 0 0 1-1.41-8.775 5.25 5.25 0 0 1 10.233-2.33 3 3 0 0 1 3.758 3.848A3.752 3.752 0 0 1 18 19.5H6.75Z"/>
                        </svg>
                        <div class="liveux-fm-strong liveux-fm-text-sm" style="margin-bottom: 4px;">${ctrl.escapeHtml(ctrl.t('modals.upload_drop_title'))}</div>
                        <div class="liveux-fm-muted" style="font-size: 0.72rem; margin-bottom: 10px;">${ctrl.escapeHtml(ctrl.t('modals.upload_drop_hint'))}</div>
                        <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-upload-browse>${ctrl.escapeHtml(ctrl.t('actions.browse_files'))}</button>
                    </div>
                    <div style="margin-top: 8px;" data-upload-modal-queue></div>
                </div>
                ${urlPaneHtml}
            </div>
            <div class="liveux-fm-modal-footer is-between">
                <span class="liveux-fm-muted" style="font-size: 0.7rem;">${ctrl.escapeHtml(maxHint)}</span>
                <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.close'))}</button>
            </div>
        `);
    // Set AFTER openModal() because reopening from Cancel-Upload-Confirm runs _resetModalState() which clears uploadTargetDir / uploadTargetVolume.
    ctrl.uploadTargetDir = targetDir;
    ctrl.uploadTargetVolume = sourceVolume;
    if (ctrl.hasModalBodyTarget === false || !ctrl.modalBodyTarget) {
        return;
    }

    ctrl.modalBodyTarget.querySelectorAll('[data-up-tab]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const activeTab = btn.dataset.upTab;
            ctrl.modalBodyTarget.querySelectorAll('[data-up-tab]').forEach((b) => {
                const active = b.dataset.upTab === activeTab;
                b.classList.toggle('is-active', active);
                b.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            ctrl.modalBodyTarget.querySelectorAll('[data-up-pane]').forEach((p) => p.classList.toggle('liveux-fm-hidden', p.dataset.upPane !== activeTab));
        });
    });

    const urlForm = ctrl.modalBodyTarget.querySelector('[data-url-import-form]');
    let urlImportBusy = false;
    urlForm?.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (urlImportBusy) {
            return;
        }
        const fd = new FormData(urlForm);
        const url = String(fd.get('url') || '').trim();
        if (!url) {
            return;
        }
        urlImportBusy = true;
        const submitBtn = urlForm.querySelector('button[type="submit"]');
        const urlInput = urlForm.querySelector('input[name="url"]');
        if (submitBtn) {
            submitBtn.disabled = true;
        }
        if (urlInput) {
            urlInput.readOnly = true;
        }
        const signal = ctrl.createModalActionSignal?.();
        try {
            const ok = await ctrl.callAction('importUrl', { profile: sourceProfile, locale: sourceLocale, url, targetDir, volume: sourceVolume }, signal ? { signal } : {});
            if (!ok || ctrl.isDisconnected || signal?.aborted) {
                return;
            }
            if (ctrl.hasModalBodyTarget && ctrl.modalBodyTarget?.contains?.(urlForm)) {
                ctrl.closeModal();
            }
            if ((ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            const curCaps = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
            const needsTree = curCaps.showFolderItemCount === true;
            const quotaActive = curCaps.showQuota !== false
                && Boolean((ctrl._lastQuota ?? ctrl.initialQuotaValue)?.enabled);
            if (typeof ctrl.invalidateScope === 'function') {
                ctrl.invalidateScope(sourceVolume, [targetDir || ''], { tree: needsTree });
            } else {
                ctrl.invalidateClientCaches();
            }
            if (!ctrl.isDisconnected && ctrl.volumeValue === sourceVolume) {
                if (ctrl.trashMode) {
                    const trashTasks = [];
                    if (needsTree) {
                        trashTasks.push(ctrl.refreshFullTree(true));
                    }
                    if (quotaActive && typeof ctrl.fetchTrash === 'function') {
                        trashTasks.push(ctrl.fetchTrash());
                    }
                    if (trashTasks.length > 0) {
                        await Promise.all(trashTasks);
                    }
                } else {
                    if (quotaActive && (targetDir || '') !== (ctrl.pathValue || '')) {
                        ctrl.dirEtags?.delete?.(ctrl.cacheKey?.(sourceVolume, ctrl.pathValue || ''));
                    }
                    await ctrl.refreshDirectoryAndTree({ includeTree: needsTree });
                }
            }
        } finally {
            urlImportBusy = false;
            if (submitBtn && submitBtn.isConnected !== false) {
                submitBtn.disabled = false;
            }
            if (urlInput && urlInput.isConnected !== false) {
                urlInput.readOnly = false;
            }
        }
    });

    const dz = ctrl.modalBodyTarget.querySelector('[data-upload-dropzone]');
    const browseBtn = ctrl.modalBodyTarget.querySelector('[data-upload-browse]');
    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());

    const pickFiles = (e) => {
        e.stopPropagation();
        ctrl.uploadTargetDir = targetDir;
        ctrl.uploadTargetVolume = sourceVolume;
        if (ctrl.hasFileInputTarget) {
            ctrl.fileInputTarget.click();
        }
    };
    dz?.addEventListener('click', pickFiles);
    browseBtn?.addEventListener('click', pickFiles);

    dz?.addEventListener('dragover', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dz.classList.add('is-dragover');
    });
    dz?.addEventListener('dragleave', (e) => {
        e.preventDefault();
        if (!dz.contains(e.relatedTarget)) {
            dz.classList.remove('is-dragover');
        }
    });
    dz?.addEventListener('drop', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dz.classList.remove('is-dragover');
        ctrl.handleDataTransferDrop(e.dataTransfer, targetDir, sourceVolume);
    });

    renderUploadQueue(ctrl);
}

function openCancelUploadConfirmModal(ctrl, message, onConfirm) {
    if (!ctrl.hasModalBackdropTarget || !ctrl.hasModalBodyTarget) {
        onConfirm();
        return;
    }

    const wasInUploadModal = Boolean(ctrl.modalBodyTarget.querySelector('[data-upload-modal-queue]'));
    const prevTargetDir = typeof ctrl.uploadTargetDir === 'string' ? ctrl.uploadTargetDir : ctrl.pathValue;
    const prevTargetVol = typeof ctrl.uploadTargetVolume === 'string'
        ? ctrl.uploadTargetVolume
        : ctrl.volumeValue;
    const finishModal = () => {
        if (wasInUploadModal && ctrl.uploadJobs.length > 0) {
            openUploadModal(ctrl, prevTargetDir, prevTargetVol);
        } else {
            ctrl.closeModal();
        }
    };

    ctrl.openModal(ctrl.t('modals.cancel_upload_title'), `
            <div class="liveux-fm-modal-body">
                <p class="liveux-fm-text-sm" style="margin: 0;">${ctrl.escapeHtml(message)}</p>
            </div>
            <div class="liveux-fm-modal-footer">
                <button type="button" class="liveux-fm-btn" style="padding: 5px 14px;" data-fm-keep-upload>${ctrl.escapeHtml(ctrl.t('actions.keep_uploading'))}</button>
                <button type="button" class="liveux-fm-btn liveux-fm-btn-danger" style="padding: 5px 14px;" data-fm-confirm-cancel-upload>${ctrl.escapeHtml(ctrl.t('actions.confirm_cancel_upload'))}</button>
            </div>
        `);

    ctrl.modalBodyTarget.querySelector('[data-fm-keep-upload]')?.addEventListener('click', () => {
        if (wasInUploadModal) {
            openUploadModal(ctrl, prevTargetDir, prevTargetVol);
        } else {
            ctrl.closeModal();
        }
    });
    ctrl.modalBodyTarget.querySelector('[data-fm-confirm-cancel-upload]')?.addEventListener('click', () => {
        onConfirm();
        finishModal();
    });
}

function formatUploadJobProgress(ctrl, job) {
    const rawPct = typeof job.directProgress === 'number'
        ? job.directProgress
        : Math.round((job.chunkIndex / Math.max(1, job.totalChunks)) * 100);
    const pct = Number.isFinite(rawPct) ? Math.max(0, Math.min(100, rawPct)) : 0;
    if (job.paused) {
        return { pct, text: `${ctrl.t('messages.upload_paused')} • ${pct}%` };
    }
    if (job.retrying) {
        return { pct, text: `↻ ${job.retryCount}` };
    }
    if (job.directUpload) {
        const partLabel = job.directMultipart && job.totalChunks > 1
            ? `${Math.min(job.chunkIndex + 1, job.totalChunks)}/${job.totalChunks} • `
            : '';
        return { pct, text: `S3 • ${partLabel}${pct}%` };
    }
    const chunkLabel = job.totalChunks > 1 ? `${Math.min(job.chunkIndex + 1, job.totalChunks)}/${job.totalChunks} • ` : '';
    return { pct, text: `${chunkLabel}${pct}%` };
}

const uploadQueueDelegatedState = new WeakMap();
const MAX_VISIBLE_QUEUE_ROWS = 24;

function detachUploadQueueDelegation(container) {
    if (!container) {
        return;
    }
    const state = uploadQueueDelegatedState.get(container);
    if (!state) {
        return;
    }
    if (typeof container.removeEventListener === 'function') {
        container.removeEventListener('click', state.handler);
    }
    state.ctrl = null;
    state.rowCache?.clear?.();
    uploadQueueDelegatedState.delete(container);
    if (container.dataset) {
        delete container.dataset.fmQueueBound;
    }
}

function ensureUploadQueueDelegation(ctrl, container) {
    if (!container) {
        return null;
    }
    const existing = uploadQueueDelegatedState.get(container);
    const scope = (ctrl.hasUploadQueueTarget && container === ctrl.uploadQueueTarget) ? 'main' : 'modal';
    if (existing) {
        existing.ctrl = ctrl;
        ctrl._registerDisconnectCleanup?.(`uploadQueue:${scope}`, () => detachUploadQueueDelegation(container));
        return existing;
    }
    const state = { ctrl, handler: null, rowCache: new Map() };
    const handler = (event) => {
        const curCtrl = state.ctrl;
        if (!curCtrl || curCtrl.isDisconnected) {
            return;
        }
        const btn = event.target?.closest?.('button');
        if (!btn || !container.contains(btn)) {
            return;
        }
        if (btn.hasAttribute('data-jobs-pause-all')) {
            curCtrl.pauseAllUploads();
        } else if (btn.hasAttribute('data-jobs-cancel-all')) {
            curCtrl.confirmCancelAllUploads();
        } else if (btn.dataset.jobPause) {
            curCtrl.pauseUploadJob(btn.dataset.jobPause);
        } else if (btn.dataset.jobResume) {
            curCtrl.resumeUploadJob(btn.dataset.jobResume);
        } else if (btn.dataset.jobRetry) {
            curCtrl.resumeUploadJob(btn.dataset.jobRetry);
        } else if (btn.dataset.jobCancel) {
            curCtrl.confirmCancelUploadJob(btn.dataset.jobCancel);
        }
    };
    state.handler = handler;
    uploadQueueDelegatedState.set(container, state);
    if (container.dataset) {
        container.dataset.fmQueueBound = '1';
    }
    if (typeof container.addEventListener === 'function') {
        container.addEventListener('click', handler);
    }
    ctrl._registerDisconnectCleanup?.(`uploadQueue:${scope}`, () => detachUploadQueueDelegation(container));
    return state;
}

function selectVisibleUploadJobs(allJobs) {
    if (allJobs.length <= MAX_VISIBLE_QUEUE_ROWS) {
        return { visibleJobs: allJobs, hiddenCount: 0 };
    }
    const active = [];
    const errored = [];
    const queued = [];
    for (const j of allJobs) {
        if (j.error) {
            errored.push(j);
        } else if (j.status === 'uploading' || j.paused || j.retrying) {
            active.push(j);
        } else {
            queued.push(j);
        }
    }
    const priority = active.concat(errored, queued);
    const visibleJobs = priority.slice(0, MAX_VISIBLE_QUEUE_ROWS);
    return {
        visibleJobs,
        hiddenCount: Math.max(0, allJobs.length - visibleJobs.length),
    };
}

function populateQueueRowCache(container, state) {
    if (!state) {
        return;
    }
    state.rowCache.clear();
    if (typeof container.querySelectorAll !== 'function') {
        return;
    }
    container.querySelectorAll('[data-job-row]').forEach((row) => {
        const id = row.dataset?.jobRow;
        if (id) {
            state.rowCache.set(id, {
                row,
                bar: typeof row.querySelector === 'function' ? row.querySelector('[data-job-bar]') : null,
                statusEl: typeof row.querySelector === 'function' ? row.querySelector('[data-job-status]') : null,
            });
        }
    });
}

function syncUploadQueueContainer(ctrl, container, visibleJobs, getHtml, structKey) {
    const state = ensureUploadQueueDelegation(ctrl, container);

    if (ctrl.uploadJobs.length === 0) {
        container.dataset.fmQueueSig = '';
        state?.rowCache?.clear?.();
        container.innerHTML = '';
        return;
    }

    // Patch progress bar (GPU scaleX) & status text in-place via O(1) rowCache without querySelectorAll
    // so Pause/Cancel buttons are never detached between mousedown and mouseup.
    if (container.dataset.fmQueueSig === structKey && state) {
        if (state.rowCache.size === 0) {
            populateQueueRowCache(container, state);
        }
        if (state.rowCache.size > 0 || (visibleJobs.length > 0 && visibleJobs.every((j) => Boolean(j.error)))) {
            let allMatched = true;
            for (const job of visibleJobs) {
                if (job.error) {
                    continue;
                }
                const entry = state.rowCache.get(job.id);
                if (!entry || entry.row.isConnected === false) {
                    allMatched = false;
                    break;
                }
                const { pct, text } = formatUploadJobProgress(ctrl, job);
                const pctStr = `${pct}%`;
                if (entry.row.dataset.fmLastPct !== pctStr) {
                    if (entry.bar) {
                        entry.bar.style.transform = `scaleX(${pct / 100})`;
                        entry.bar.setAttribute?.('aria-valuenow', String(pct));
                    }
                    entry.row.dataset.fmLastPct = pctStr;
                }
                if (entry.row.dataset.fmLastText !== text) {
                    if (entry.statusEl) {
                        entry.statusEl.textContent = text;
                    }
                    entry.row.dataset.fmLastText = text;
                }
            }
            if (allMatched) {
                return;
            }
        }
    }

    container.innerHTML = getHtml();
    container.dataset.fmQueueSig = structKey;
    populateQueueRowCache(container, state);
}

export function renderUploadQueue(ctrl) {
    const { visibleJobs, hiddenCount } = selectVisibleUploadJobs(ctrl.uploadJobs);
    let canPauseAny = false;
    for (const j of ctrl.uploadJobs) {
        if (!j.error && !j.cancelled && !j.paused && !j.completing && (j.totalChunks > 1 || j.status === 'queued')) {
            canPauseAny = true;
            break;
        }
    }
    const structKey = `${ctrl.uploadJobs.length}:${hiddenCount}:${canPauseAny ? 'p' : 'n'}::` + visibleJobs.map((j) => {
        if (j.error) {
            return `${j.id}:${j.preFlightError ? 'preerr' : 'err'}:${j.error}`;
        }
        if (j.paused) {
            return `${j.id}:paused`;
        }
        return `${j.id}:${(!j.completing && (j.totalChunks > 1 || j.status === 'queued')) ? 'pausable' : 'single'}`;
    }).join('|');

    let cachedHtml = null;
    const getHtml = () => {
        if (cachedHtml !== null) {
            return cachedHtml;
        }
        const queueHeaderHtml = ctrl.uploadJobs.length > 1
            ? `<div class="liveux-fm-upload-queue-head">
                    <span class="liveux-fm-muted liveux-fm-text-xs">${ctrl.escapeHtml(ctrl.formatNumber(ctrl.uploadJobs.length))}</span>
                    <div class="liveux-fm-row-sm">
                        ${canPauseAny ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-jobs-pause-all>${ctrl.escapeHtml(ctrl.t('actions.pause_all'))}</button>` : ''}
                        <button type="button" class="liveux-fm-btn liveux-fm-btn-outline-danger liveux-fm-btn-xs" data-jobs-cancel-all>${ctrl.escapeHtml(ctrl.t('actions.cancel_all'))}</button>
                    </div>
                   </div>`
            : '';

        const rowsHtml = visibleJobs.map((job) => {
            const safeJobId = ctrl.escapeAttr(job.id);
            if (job.error) {
                const retryBtn = !job.preFlightError
                    ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-outline-danger liveux-fm-btn-xs liveux-fm-shrink-0" data-job-retry="${safeJobId}">${ctrl.escapeHtml(ctrl.t('actions.retry'))}</button>`
                    : '';
                const cancelBtn = `<button type="button" class="liveux-fm-btn liveux-fm-btn-ghost liveux-fm-btn-xs liveux-fm-shrink-0" data-job-cancel="${safeJobId}" title="${ctrl.escapeAttr(ctrl.t('actions.cancel'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.cancel'))}">✕</button>`;
                const fullErrText = `${job.file.name} — ${job.error}`;
                return `<div class="liveux-fm-inline-alert is-danger">
                        <span class="liveux-fm-break liveux-fm-minw-0" title="${ctrl.escapeAttr(fullErrText)}"><strong>${ctrl.escapeHtml(job.file.name)}</strong> — ${ctrl.escapeHtml(job.error)}</span>
                        <span class="liveux-fm-row-sm liveux-fm-shrink-0">${retryBtn}${cancelBtn}</span>
                    </div>`;
            }

            const { pct, text } = formatUploadJobProgress(ctrl, job);
            const canPause = !job.completing && (job.totalChunks > 1 || job.status === 'queued');
            let pauseResumeBtn = '';
            if (job.paused) {
                pauseResumeBtn = `<button type="button" class="liveux-fm-btn liveux-fm-btn-xs liveux-fm-upload-ctrl-btn" data-job-resume="${safeJobId}" title="${ctrl.escapeAttr(ctrl.t('actions.resume'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.resume'))}">▶</button>`;
            } else if (canPause) {
                pauseResumeBtn = `<button type="button" class="liveux-fm-btn liveux-fm-btn-xs liveux-fm-upload-ctrl-btn" data-job-pause="${safeJobId}" title="${ctrl.escapeAttr(ctrl.t('actions.pause'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.pause'))}">⏸</button>`;
            }
            const cancelBtn = `<button type="button" class="liveux-fm-btn liveux-fm-btn-outline-danger liveux-fm-btn-xs liveux-fm-upload-ctrl-btn" data-job-cancel="${safeJobId}" title="${ctrl.escapeAttr(ctrl.t('actions.cancel'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.cancel'))}">✕</button>`;

            return `<div class="liveux-fm-row liveux-fm-text-sm liveux-fm-upload-row ${job.paused ? 'is-paused' : ''}" data-job-row="${safeJobId}" data-fm-last-pct="${pct}%" data-fm-last-text="${ctrl.escapeAttr(text)}">
                    <span class="liveux-fm-truncate" style="max-width:170px;" title="${ctrl.escapeAttr(job.file.name)}">${ctrl.escapeHtml(job.file.name)}</span>
                    <div class="liveux-fm-progress"><div class="liveux-fm-progress-bar ${job.paused ? 'is-warning' : ''}" data-job-bar role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}" aria-label="${ctrl.escapeAttr(job.file.name)}" style="transform:scaleX(${pct / 100})"></div></div>
                    <span class="liveux-fm-mono liveux-fm-text-xs liveux-fm-shrink-0" data-job-status>${ctrl.escapeHtml(text)}</span>
                    <span class="liveux-fm-row-sm liveux-fm-shrink-0">${pauseResumeBtn}${cancelBtn}</span>
                </div>`;
        }).join('');

        const moreHtml = hiddenCount > 0
            ? `<div class="liveux-fm-muted liveux-fm-text-xs" role="note" aria-label="${ctrl.escapeAttr(`+${ctrl.formatNumber(hiddenCount)}`)}" style="text-align:center;padding:3px 0;">+${ctrl.escapeHtml(ctrl.formatNumber(hiddenCount))}</div>`
            : '';

        cachedHtml = queueHeaderHtml + rowsHtml + moreHtml;
        return cachedHtml;
    };

    // Sync inside open Upload Modal if visible
    const modalQueue = ctrl.hasModalBodyTarget ? ctrl.modalBodyTarget.querySelector('[data-upload-modal-queue]') : null;
    if (modalQueue) {
        syncUploadQueueContainer(ctrl, modalQueue, visibleJobs, getHtml, structKey);
    }

    if (!ctrl.hasUploadQueueTarget) {
        return;
    }
    if (ctrl.uploadJobs.length === 0) {
        ctrl.uploadQueueTarget.classList.add('liveux-fm-hidden');
        syncUploadQueueContainer(ctrl, ctrl.uploadQueueTarget, [], () => '', '');
        return;
    }
    ctrl.uploadQueueTarget.classList.remove('liveux-fm-hidden');
    syncUploadQueueContainer(ctrl, ctrl.uploadQueueTarget, visibleJobs, getHtml, structKey);
}

export function confirmCancelUploadJob(ctrl, jobId) {
    const job = ctrl.uploadJobs.find((j) => j.id === jobId);
    if (!job) {
        return;
    }
    if (job.error) {
        ctrl.cancelUploadJob(jobId);
        return;
    }
    const message = ctrl.t('modals.cancel_upload_single', { name: job.file.name });
    openCancelUploadConfirmModal(ctrl, message, () => ctrl.cancelUploadJob(jobId));
}

export function confirmCancelAllUploads(ctrl) {
    const activeCount = ctrl.uploadJobs.filter((j) => !j.error && !j.cancelled).length;
    if (activeCount === 0) {
        ctrl.cancelAllUploads();
        return;
    }
    const message = ctrl.t('modals.cancel_upload_all', { count: activeCount });
    openCancelUploadConfirmModal(ctrl, message, () => ctrl.cancelAllUploads());
}
