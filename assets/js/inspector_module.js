/**
 * Lazy-loaded Inspector Panel & Debounced Image Dimension Probe for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/inspector_module.js')`.
 */
import { UI_ICON_FALLBACK_PATHS } from './ui_icons_module.js';

const IMAGE_PROBE_DEBOUNCE_MS = 180;
const MAX_IMAGE_PROBE_BYTES = 2 * 1024 * 1024; // 2 MiB: avoid downloading multi-MB 4K/RAW originals solely for a dimension badge
const inspectorDelegatedState = new WeakMap();
const INSPECTOR_ACTION_SELECTOR = [
    '[data-insp-close]',
    '[data-insp-open-folder]',
    '[data-inspector-preview]',
    '[data-insp-edit-image]',
    '[data-insp-edit-meta]',
    '[data-insp-extract-zip]',
    '[data-insp-filter-tag]',
    '[data-insp-copy-url]',
    '[data-insp-share-link]',
    '[data-insp-rename]',
    '[data-insp-move]',
    '[data-insp-pin]',
    '[data-insp-color]',
    '[data-insp-delete]',
].join(', ');

function detachInspectorDelegation(container) {
    if (!container) {
        return;
    }
    const existing = inspectorDelegatedState.get(container);
    if (!existing) {
        return;
    }
    if (existing.handler && typeof container.removeEventListener === 'function') {
        container.removeEventListener('click', existing.handler);
    }
    existing.ctrl = null;
    existing.activeItem = null;
    inspectorDelegatedState.delete(container);
}

function ensureInspectorDelegation(container, ctrl, activeItem) {
    if (!container) {
        return;
    }
    const existing = inspectorDelegatedState.get(container);
    if (existing) {
        existing.ctrl = ctrl;
        existing.activeItem = activeItem;
        ctrl._registerDisconnectCleanup?.('inspector', () => detachInspectorDelegation(container));
        return;
    }
    const state = { ctrl, activeItem, handler: null };
    inspectorDelegatedState.set(container, state);
    ctrl._registerDisconnectCleanup?.('inspector', () => detachInspectorDelegation(container));
    if (typeof container.addEventListener !== 'function') {
        return;
    }
    const handler = async (event) => {
        const trigger = event.target?.closest?.(INSPECTOR_ACTION_SELECTOR);
        if (!trigger || !container.contains(trigger)) {
            return;
        }
        const curCtrl = state.ctrl;
        const item = state.activeItem;
        if (!curCtrl || curCtrl.isDisconnected) {
            return;
        }
        if (trigger.hasAttribute('data-insp-close')) {
            curCtrl.clearSelection();
            return;
        }
        if (!item) {
            return;
        }
        const itemVol = typeof item.volume === 'string' ? item.volume : curCtrl.volumeValue;
        if (trigger.hasAttribute('data-insp-open-folder')) {
            curCtrl.navigateTo(item.path, itemVol);
        } else if (trigger.hasAttribute('data-inspector-preview')) {
            curCtrl.openPreview(item);
        } else if (trigger.hasAttribute('data-insp-edit-image')) {
            curCtrl.openImageEditorModal(item.path, item.name, item.url, item.downloadUrl, itemVol);
        } else if (trigger.hasAttribute('data-insp-edit-meta')) {
            curCtrl.openFileMetadataModal(item);
        } else if (trigger.hasAttribute('data-insp-extract-zip')) {
            curCtrl.extractZipArchive(item.path, { sourceVolume: itemVol, sourceProfile: curCtrl.profileValue || '' });
        } else if (trigger.hasAttribute('data-insp-filter-tag')) {
            if ((curCtrl.getCapabilities?.() ?? curCtrl.capabilitiesValue ?? {}).showSearch === false) {
                return;
            }
            curCtrl.cancelSearchTimers?.();
            curCtrl.cancelRecursiveSearch?.();
            curCtrl._cancelPendingTrashEnter?.();
            curCtrl._filterActionToken = (curCtrl._filterActionToken || 0) + 1;
            const tagQ = `#${trigger.dataset.inspFilterTag || ''}`;
            curCtrl.rawSearchQuery = tagQ.trim().normalize('NFC').replace(/^＃/, '#');
            curCtrl.searchQuery = curCtrl.foldSearch(tagQ.trim());
            if (curCtrl.hasSearchInputTarget) {
                curCtrl.searchInputTarget.value = tagQ;
            }
            curCtrl.pageValue = 1;
            if (curCtrl.trashMode) {
                await curCtrl.exitTrashAndRestoreView();
                return;
            }
            if (curCtrl.navRollbackBase) {
                return;
            }
            if (curCtrl.recursiveSearch && curCtrl.isRecursiveQueryReady()) {
                if (curCtrl.abortController) {
                    try {
                        curCtrl.abortController.abort();
                    } catch (_) { }
                    curCtrl.abortController = null;
                    curCtrl._activeDirFetchKey = null;
                    curCtrl.dirRequestToken = (curCtrl.dirRequestToken || 0) + 1;
                    if (!curCtrl.isDisconnected) {
                        curCtrl.setLoading?.(false, 'dir');
                    }
                }
                curCtrl.fetchRecursiveSearch();
            } else if (curCtrl.isServerPaginatedDirectory?.()) {
                curCtrl.fetchServerPage(1);
            } else {
                curCtrl.applyClientView();
            }
        } else if (trigger.hasAttribute('data-insp-copy-url')) {
            if (!curCtrl.isSafeUrl(item.url)) {
                return;
            }
            try {
                if (await curCtrl.copyTextToClipboard(item.url) && !curCtrl.isDisconnected) {
                    curCtrl.showStatus(curCtrl.t('actions.copied'), 'success');
                }
            } catch (_) { }
        } else if (trigger.hasAttribute('data-insp-share-link')) {
            curCtrl.openShareLinkModal(item);
        } else if (trigger.hasAttribute('data-insp-rename')) {
            curCtrl.openRenameModal(item.path, item.name, itemVol);
        } else if (trigger.hasAttribute('data-insp-move')) {
            curCtrl.openMoveModal(item.path, item.name, item.kind === 'folder', itemVol);
        } else if (trigger.hasAttribute('data-insp-pin')) {
            curCtrl.toggleFolderPin(item.path, itemVol);
        } else if (trigger.hasAttribute('data-insp-color')) {
            curCtrl.openFolderColorModal(item.path, item.name, item.color || '', item.icon || '', itemVol);
        } else if (trigger.hasAttribute('data-insp-delete')) {
            curCtrl.openDeleteModal([item.path], item.name, itemVol);
        }
    };
    state.handler = handler;
    container.addEventListener('click', handler);
}

export function renderInspectorPanel(ctrl, selectedPaths, activeItem) {
    if (!ctrl.hasInspectorTarget || ctrl.inspectorModeValue === 'hidden') {
        return;
    }
    ctrl.registerUiIconFallbacks?.(UI_ICON_FALLBACK_PATHS);

    const closeBtn = ctrl.inspectorModeValue === 'on_select'
        ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-ghost" title="${ctrl.escapeAttr(ctrl.t('actions.close'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.close'))}" data-insp-close style="line-height:1;">✕</button>`
        : '';

    if (selectedPaths.length > 1) {
        ensureInspectorDelegation(ctrl.inspectorTarget, ctrl, null);
        ctrl.inspectorTarget.innerHTML = `
                <div class="liveux-fm-row-between">
                    <span class="liveux-fm-section-label">${ctrl.escapeHtml(ctrl.t('inspector.title'))}</span>
                    ${closeBtn}
                </div>
                <div class="liveux-fm-inspector-box">
                    <div style="font-size: 1.5rem; font-weight: 700; color: var(--liveux-fm-accent);">${ctrl.escapeHtml(ctrl.formatNumber(selectedPaths.length))}</div>
                    <div class="liveux-fm-muted liveux-fm-text-sm">${ctrl.escapeHtml(ctrl.t('inspector.selected_count'))}</div>
                </div>`;
        return;
    }

    if (!activeItem) {
        ensureInspectorDelegation(ctrl.inspectorTarget, ctrl, null);
        ctrl.inspectorTarget.innerHTML = `
                <span class="liveux-fm-section-label">${ctrl.escapeHtml(ctrl.t('inspector.title'))}</span>
                <div class="liveux-fm-empty" style="padding: 24px 8px;">${ctrl.escapeHtml(ctrl.t('inspector.empty'))}</div>`;
        return;
    }

    ensureInspectorDelegation(ctrl.inspectorTarget, ctrl, activeItem);

    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    const fmtDateTime = (ts) => ctrl.formatDateTime(ts, 'short', 'short');
    const dirPath = activeItem.path.includes('/') ? `/${activeItem.path.slice(0, activeItem.path.lastIndexOf('/'))}` : '/';

    if (activeItem.kind === 'folder') {
        renderFolderInspector(ctrl, activeItem, caps, closeBtn, fmtDateTime, dirPath);
        return;
    }

    renderFileInspector(ctrl, activeItem, caps, closeBtn, fmtDateTime, dirPath);
}

function renderFolderInspector(ctrl, activeItem, caps, closeBtn, fmtDateTime, dirPath) {
    const modifiedStr = fmtDateTime(activeItem.lastModified);
    const folderActions = [];
    if (caps.rename) {
        folderActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-insp-rename title="${ctrl.escapeAttr(ctrl.t('actions.rename'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.rename'))}">${ctrl.ctxIcon('rename', 15)}</button>`);
    }
    if (caps.move || caps.copy) {
        folderActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-insp-move title="${ctrl.escapeAttr(ctrl.t('actions.move'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.move'))}">${ctrl.ctxIcon('move', 15)}</button>`);
    }
    if (caps.editMetadata) {
        const pinLabel = ctrl.t(activeItem.pinned ? 'actions.unpin' : 'actions.pin');
        folderActions.push(`<button type="button" class="liveux-fm-ctx-action-btn ${activeItem.pinned ? 'is-active' : ''}" aria-pressed="${activeItem.pinned ? 'true' : 'false'}" data-insp-pin title="${ctrl.escapeAttr(pinLabel)}" aria-label="${ctrl.escapeAttr(pinLabel)}"><svg width="15" height="15" fill="${activeItem.pinned ? 'currentColor' : 'none'}" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z"/></svg></button>`);
        folderActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-insp-color title="${ctrl.escapeAttr(ctrl.t('actions.customize'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.customize'))}">${ctrl.ctxIcon('color', 15)}</button>`);
    }
    if (caps.delete) {
        folderActions.push(`<button type="button" class="liveux-fm-ctx-action-btn is-danger" data-insp-delete title="${ctrl.escapeAttr(ctrl.t('actions.delete'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.delete'))}">${ctrl.ctxIcon('delete', 15)}</button>`);
    }

    ctrl.inspectorTarget.innerHTML = `
                <div class="liveux-fm-row-between">
                    <span class="liveux-fm-section-label">${ctrl.escapeHtml(ctrl.t('inspector.title'))}</span>
                    ${closeBtn}
                </div>
                <div class="liveux-fm-stage">${ctrl.renderFolderSvg(52, activeItem.color, false, activeItem.icon || null)}</div>
                <div class="liveux-fm-strong liveux-fm-break" style="font-size: 0.8rem;">${ctrl.escapeHtml(activeItem.name)}</div>
                ${folderActions.length > 0 ? `<div class="liveux-fm-inspector-actions">${folderActions.join('')}</div>` : ''}
                <div class="liveux-fm-inspector-meta">
                    <div class="liveux-fm-row-between"><span class="liveux-fm-muted">${ctrl.escapeHtml(ctrl.t('inspector.type'))}:</span><span>${ctrl.escapeHtml(ctrl.t('empty.subfolder_label'))}</span></div>
                    ${(caps.showFolderItemCount && typeof activeItem.itemCount === 'number') ? `<div class="liveux-fm-row-between"><span class="liveux-fm-muted">${ctrl.escapeHtml(ctrl.t('inspector.item_count'))}:</span><span class="liveux-fm-mono">${ctrl.escapeHtml(ctrl.formatNumber(Math.floor(activeItem.itemCount)))}</span></div>` : ''}
                    ${activeItem.lastModified ? `<div class="liveux-fm-row-between"><span class="liveux-fm-muted">${ctrl.escapeHtml(ctrl.t('inspector.modified'))}:</span><span class="liveux-fm-mono">${ctrl.escapeHtml(modifiedStr)}</span></div>` : ''}
                    <div class="liveux-fm-row-between"><span class="liveux-fm-muted liveux-fm-shrink-0">${ctrl.escapeHtml(ctrl.t('inspector.path'))}:</span><span class="liveux-fm-mono liveux-fm-truncate" dir="ltr" title="${ctrl.escapeAttr(dirPath)}">${ctrl.escapeHtml(dirPath)}</span></div>
                </div>
                <button type="button" class="liveux-fm-btn liveux-fm-btn-primary liveux-fm-btn-xs liveux-fm-w-full" data-insp-open-folder>${ctrl.escapeHtml(ctrl.t('actions.open'))}</button>
            `;
}

function renderFileInspector(ctrl, activeItem, caps, closeBtn, fmtDateTime, dirPath) {
    const previewKind = ctrl.getPreviewKind(activeItem);
    const fileMeta = activeItem.meta || null;
    const rawFocal = fileMeta?.focalPoint || null;
    const isFocalCoord = (v) => (typeof v === 'number' || (typeof v === 'string' && /^[+-]?(?:\d+\.?\d*|\.\d+)$/.test(v.trim()))) && Number.isFinite(Number(v));
    const focal = (rawFocal && isFocalCoord(rawFocal.x) && isFocalCoord(rawFocal.y))
        ? { x: ctrl.clampUnit(rawFocal.x), y: ctrl.clampUnit(rawFocal.y) }
        : null;
    const focalPctX = focal ? ctrl.formatNumber(Math.round(focal.x * 100)) : '';
    const focalPctY = focal ? ctrl.formatNumber(Math.round(focal.y * 100)) : '';
    const focalDotHtml = (activeItem.isImage && focal)
        ? `<span class="liveux-fm-focal-dot" style="width:12px;height:12px;left:${(focal.x * 100).toFixed(2)}%;top:${(focal.y * 100).toFixed(2)}%;" title="${ctrl.escapeAttr(`${focalPctX}% × ${focalPctY}%`)}"></span>`
        : '';
    const thumbsEnabled = ctrl.thumbnailsEnabledValue !== false;
    let stage = `<div class="liveux-fm-stage" ${previewKind ? 'style="cursor:pointer;" data-inspector-preview' : ''}>${ctrl.renderFileTypeSvg(activeItem.extension)}</div>`;
    if (activeItem.isImage && thumbsEnabled && ctrl.isSafeUrl(activeItem.thumbUrl)) {
        stage = `<div class="liveux-fm-stage ${ctrl.supportsAlpha(activeItem.extension) ? 'is-checker' : ''}" data-fit="contain" style="cursor:zoom-in;position:relative;" data-inspector-preview><span class="liveux-fm-stage-img-wrap"><img src="${ctrl.escapeAttr(activeItem.thumbUrl)}" alt="${ctrl.escapeAttr(fileMeta?.alt || activeItem.name)}" decoding="async">${focalDotHtml}</span></div>`;
    } else if (previewKind === 'video' && ctrl.isSafeHttpOrPathUrl(activeItem.url)) {
        const safeVideoUrl = ctrl.escapeAttr(activeItem.url);
        const videoPreviewSrc = activeItem.url.includes('#') ? safeVideoUrl : `${safeVideoUrl}#t=0.5`;
        stage = `<div class="liveux-fm-stage is-media">
                <video src="${videoPreviewSrc}" class="liveux-fm-inspector-video" preload="metadata" controls playsinline></video>
                <button type="button" class="liveux-fm-stage-expand" data-inspector-preview title="${ctrl.escapeAttr(ctrl.t('actions.preview'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.preview'))}">${ctrl.ctxIcon('fullscreen', 13)}</button>
            </div>`;
    }

    const createdStr = fmtDateTime(activeItem.createdAt);
    const modifiedStr = fmtDateTime(activeItem.lastModified);
    const modifiedTooltip = activeItem.createdAt ? `${ctrl.t('inspector.created')}: ${createdStr}` : '';
    const exactBytes = typeof activeItem.size === 'number' ? `${ctrl.formatNumber(activeItem.size)} ${ctrl.unitLabel('units.b', 'B')}` : '';
    const inspectorSizeLabel = typeof activeItem.size === 'number'
        ? ctrl.formatBytes(activeItem.size)
        : (activeItem.sizeFormatted || '—');
    const allowTagFilter = caps.showSearch !== false;
    const tagsHtml = (fileMeta && Array.isArray(fileMeta.tags) && fileMeta.tags.length > 0)
        ? `<div class="liveux-fm-tags">${fileMeta.tags.map((tg) => (allowTagFilter
            ? `<button type="button" class="liveux-fm-tag-chip" data-insp-filter-tag="${ctrl.escapeAttr(tg)}">#${ctrl.escapeHtml(tg)}</button>`
            : `<span class="liveux-fm-tag">#${ctrl.escapeHtml(tg)}</span>`)).join('')}</div>`
        : '';
    const isZipFile = String(activeItem.extension || '').toLowerCase() === 'zip';
    const metaBtnLabel = ctrl.t(activeItem.isImage ? 'actions.edit_image_metadata' : 'actions.edit_metadata');
    const imageEditUrl = ctrl._getApiUrl?.('imageEditUrlValue') ?? ctrl.imageEditUrlValue;

    const quickActions = [];
    if (previewKind) {
        quickActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-inspector-preview title="${ctrl.escapeAttr(ctrl.t('actions.preview'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.preview'))}">${ctrl.ctxIcon('preview', 15)}</button>`);
    }
    if (activeItem.isImage && ctrl.isEditableRasterExtension(activeItem.extension) && caps.editImage && imageEditUrl) {
        quickActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-insp-edit-image title="${ctrl.escapeAttr(ctrl.t('actions.edit_image'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.edit_image'))}">${ctrl.ctxIcon('editImage', 15)}</button>`);
    }
    if (caps.editMetadata) {
        quickActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-insp-edit-meta title="${ctrl.escapeAttr(metaBtnLabel)}" aria-label="${ctrl.escapeAttr(metaBtnLabel)}">${ctrl.ctxIcon('tag', 15)}</button>`);
    }
    if (caps.download !== false && activeItem.url && ctrl.isSafeUrl(activeItem.url)) {
        quickActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-insp-copy-url title="${ctrl.escapeAttr(ctrl.t('actions.copy_url'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.copy_url'))}">${ctrl.ctxIcon('link', 15)}</button>`);
    }
    if (caps.share) {
        quickActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-insp-share-link title="${ctrl.escapeAttr(ctrl.t('actions.share_link'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.share_link'))}">${ctrl.ctxIcon('share', 15)}</button>`);
    }
    if (caps.rename) {
        quickActions.push(`<button type="button" class="liveux-fm-ctx-action-btn" data-insp-rename title="${ctrl.escapeAttr(ctrl.t('actions.rename'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.rename'))}">${ctrl.ctxIcon('rename', 15)}</button>`);
    }
    if (caps.delete) {
        quickActions.push(`<button type="button" class="liveux-fm-ctx-action-btn is-danger" data-insp-delete title="${ctrl.escapeAttr(ctrl.t('actions.delete'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.delete'))}">${ctrl.ctxIcon('delete', 15)}</button>`);
    }

    const dimKey = activeItem.isImage
        ? `${ctrl.profileValue || ''}::${typeof activeItem.volume === 'string' ? activeItem.volume : (ctrl.volumeValue || '')}::${activeItem.path}::${activeItem.lastModified || 0}::${activeItem.size ?? ''}`
        : '';
    const cachedDimText = (dimKey && ctrl.imageDimsCache?.has(dimKey)) ? ctrl.imageDimsCache.get(dimKey) : null;
    const isTooLargeToProbe = typeof activeItem.size === 'number' && activeItem.size > MAX_IMAGE_PROBE_BYTES;
    const isConstrainedNetwork = Boolean(ctrl.isConstrainedNetwork?.());
    const probeSrc = activeItem.isImage ? (ctrl.resolveInlineImageUrl?.(activeItem) || '') : '';
    const showDimsRow = Boolean(activeItem.isImage && (cachedDimText !== null || (thumbsEnabled && probeSrc && !isTooLargeToProbe && !isConstrainedNetwork)));

    ctrl.inspectorTarget.innerHTML = `
            <div class="liveux-fm-row-between">
                <span class="liveux-fm-section-label">${ctrl.escapeHtml(ctrl.t('inspector.title'))}</span>
                ${closeBtn}
            </div>
            ${stage}
            <div class="liveux-fm-strong liveux-fm-break" style="font-size: 0.8rem;">${ctrl.escapeHtml(activeItem.name)}</div>
            ${quickActions.length > 0 ? `<div class="liveux-fm-inspector-actions">${quickActions.join('')}</div>` : ''}
            <div class="liveux-fm-inspector-meta">
                <div class="liveux-fm-row-between"><span class="liveux-fm-muted">${ctrl.escapeHtml(ctrl.t('inspector.size'))}:</span><span class="liveux-fm-mono" title="${ctrl.escapeAttr(exactBytes)}">${ctrl.escapeHtml(inspectorSizeLabel)}</span></div>
                <div class="liveux-fm-row-between"><span class="liveux-fm-muted">${ctrl.escapeHtml(ctrl.t('inspector.type'))}:</span><span class="liveux-fm-mono" style="text-transform:uppercase;">${ctrl.escapeHtml(activeItem.extension || '—')}</span></div>
                ${showDimsRow ? `<div class="liveux-fm-row-between"><span class="liveux-fm-muted">${ctrl.escapeHtml(ctrl.t('inspector.dimensions'))}:</span><span class="liveux-fm-mono" dir="ltr" data-insp-dims>${cachedDimText ? ctrl.escapeHtml(cachedDimText) : '…'}</span></div>` : ''}
                ${focal ? `<div class="liveux-fm-row-between"><span class="liveux-fm-muted">${ctrl.escapeHtml(ctrl.t('inspector.focal_point'))}:</span><span class="liveux-fm-mono" dir="ltr">${ctrl.escapeHtml(`${focalPctX}% × ${focalPctY}%`)}</span></div>` : ''}
                ${fileMeta?.alt ? `<div class="liveux-fm-row-between"><span class="liveux-fm-muted liveux-fm-shrink-0">${ctrl.escapeHtml(ctrl.t('inspector.alt'))}:</span><span class="liveux-fm-truncate" title="${ctrl.escapeAttr(fileMeta.alt)}">${ctrl.escapeHtml(fileMeta.alt)}</span></div>` : ''}
                <div class="liveux-fm-row-between"><span class="liveux-fm-muted">${ctrl.escapeHtml(ctrl.t('inspector.modified'))}:</span><span class="liveux-fm-mono" title="${ctrl.escapeAttr(modifiedTooltip)}">${ctrl.escapeHtml(modifiedStr)}</span></div>
                <div class="liveux-fm-row-between"><span class="liveux-fm-muted liveux-fm-shrink-0">${ctrl.escapeHtml(ctrl.t('inspector.path'))}:</span><span class="liveux-fm-mono liveux-fm-truncate" dir="ltr" title="${ctrl.escapeAttr(dirPath)}">${ctrl.escapeHtml(dirPath)}</span></div>
            </div>
            ${tagsHtml}
            ${(isZipFile && caps.extractZip) ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-xs liveux-fm-w-full" data-insp-extract-zip>${ctrl.escapeHtml(ctrl.t('actions.extract_zip'))}</button>` : ''}
            ${caps.download && ctrl.isSafeHttpOrPathUrl(activeItem.downloadUrl) ? `<a href="${ctrl.escapeAttr(activeItem.downloadUrl)}" data-turbo="false" download class="liveux-fm-btn liveux-fm-btn-primary liveux-fm-btn-xs liveux-fm-w-full">${ctrl.escapeHtml(ctrl.t('actions.download'))}</a>` : ''}
        `;

    if (showDimsRow && thumbsEnabled) {
        scheduleImageDimensionProbe(ctrl, activeItem, dimKey, probeSrc, cachedDimText !== null);
    }
}

function scheduleImageDimensionProbe(ctrl, activeItem, dimKey, resolvedProbeSrc = null, hasCachedOverride = null) {
    if (ctrl.thumbnailsEnabledValue === false) {
        return;
    }
    const hasCachedDim = hasCachedOverride !== null ? hasCachedOverride : Boolean(ctrl.imageDimsCache?.has(dimKey));
    if (
        !activeItem.isImage
        || (typeof activeItem.size === 'number' && activeItem.size > MAX_IMAGE_PROBE_BYTES && !hasCachedDim)
    ) {
        return;
    }
    if (Boolean(ctrl.isConstrainedNetwork?.()) && !hasCachedDim) {
        return;
    }
    const probeSrc = resolvedProbeSrc !== null ? resolvedProbeSrc : ctrl.resolveInlineImageUrl(activeItem);
    if (!probeSrc) {
        return;
    }

    const dimsEl = ctrl.inspectorTarget.querySelector('[data-insp-dims]');
    if (hasCachedDim) {
        if (dimsEl) {
            dimsEl.textContent = ctrl.imageDimsCache.get(dimKey);
        }
        return;
    }
    const expectedPath = activeItem.path;
    const expectedProfile = ctrl.profileValue || '';
    const expectedVolume = typeof activeItem.volume === 'string' ? activeItem.volume : (ctrl.volumeValue || '');
    const isStillShowing = () => !ctrl.isInspectorHidden()
        && expectedProfile === (ctrl.profileValue || '')
        && expectedVolume === (ctrl.volumeValue || '')
        && (!ctrl.selectedMap || (ctrl.selectedMap.size === 1 && ctrl.selectedMap.has(expectedPath)));

    const applyMeasuredDims = (w, h) => {
        if (ctrl.isDisconnected) {
            return;
        }
        if (w > 0 && h > 0) {
            const dimText = `${ctrl.formatNumber(w)} × ${ctrl.formatNumber(h)} px`;
            if (!ctrl.imageDimsCache) {
                ctrl.imageDimsCache = new Map();
            }
            if (ctrl.imageDimsCache.size >= 500) {
                const oldestKey = ctrl.imageDimsCache.keys().next().value;
                if (oldestKey !== undefined) {
                    ctrl.imageDimsCache.delete(oldestKey);
                }
            }
            ctrl.imageDimsCache.set(dimKey, dimText);
            if (dimsEl && dimsEl.isConnected !== false && isStillShowing()) {
                dimsEl.textContent = dimText;
            }
        } else if (dimsEl && dimsEl.isConnected !== false && isStillShowing()) {
            dimsEl.textContent = '—';
        }
    };

    // When the stage <img> already loads the exact same URL as probeSrc (e.g. SVG or direct image
    // when thumbnails are disabled), reuse its decoded dimensions instead of issuing a second fetch.
    if (probeSrc === activeItem.thumbUrl) {
        const stageImg = ctrl.inspectorTarget.querySelector?.('.liveux-fm-stage img');
        if (stageImg) {
            if (stageImg.complete) {
                applyMeasuredDims(stageImg.naturalWidth, stageImg.naturalHeight);
                return;
            }
            if (typeof stageImg.addEventListener === 'function') {
                const onLoad = () => applyMeasuredDims(stageImg.naturalWidth, stageImg.naturalHeight);
                const onErr = () => applyMeasuredDims(0, 0);
                stageImg.addEventListener('load', onLoad, { once: true });
                stageImg.addEventListener('error', onErr, { once: true });
                return;
            }
        }
    }

    if (typeof Image === 'undefined') {
        return;
    }

    // Debounce 180ms + low fetchPriority so rapid arrow-key navigation through a cloud gallery
    // does not fire unnecessary full-resolution original downloads for skipped images.
    const timer = setTimeout(() => {
        if (ctrl._inspectorProbeTimer === timer) {
            ctrl._inspectorProbeTimer = null;
        }
        if (!isStillShowing()) {
            return;
        }
        const probe = new Image();
        probe.decoding = 'async';
        try {
            probe.fetchPriority = 'low';
        } catch (_) { }
        ctrl._inspectorImageProbe = probe;
        probe.onload = () => {
            if (ctrl._inspectorImageProbe === probe) {
                ctrl._inspectorImageProbe = null;
            }
            applyMeasuredDims(probe.naturalWidth, probe.naturalHeight);
        };
        probe.onerror = () => {
            if (ctrl._inspectorImageProbe === probe) {
                ctrl._inspectorImageProbe = null;
            }
            applyMeasuredDims(0, 0);
        };
        probe.src = probeSrc;
    }, IMAGE_PROBE_DEBOUNCE_MS);
    ctrl._inspectorProbeTimer = timer;
    timer?.unref?.();
}
