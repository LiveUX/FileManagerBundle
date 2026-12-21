/**
 * Lazy-loaded Drag & Drop, Recursive Folder Drop, Sidebar Resize, and Marquee Selection for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/drag_drop_module.js')` (pre-warmed on dragstart / dragenter).
 */

function findVolumeLabel(ctrl, volumeName) {
    const target = String(volumeName || '');
    if (!target) {
        return '';
    }
    if (target === ctrl.volumeValue && ctrl.volumeLabelValue) {
        return ctrl.volumeLabelValue;
    }
    if (ctrl.hasTreeTarget && typeof ctrl.treeTarget.querySelectorAll === 'function') {
        for (const node of ctrl.treeTarget.querySelectorAll('[data-tree-node][data-volume]')) {
            if (node.dataset?.volume === target && (node.dataset?.path || '') === '') {
                const txt = (node.textContent || '').trim();
                if (txt) {
                    return txt;
                }
            }
        }
    }
    return target;
}

export function handleSidebarResize(ctrl, event) {
    if (!ctrl.hasSidebarTarget || (typeof event?.button === 'number' && event.button !== 0)) {
        return;
    }
    event.preventDefault();
    startSidebarResize(ctrl, {
        resizer: event.currentTarget,
        startX: event.clientX,
        startWidth: ctrl.sidebarTarget.getBoundingClientRect().width,
        dirFactor: ctrl.isRtl() ? -1 : 1,
    });
}

export function handleContentMouseDown(ctrl, event) {
    if (event.button !== 0 || ctrl.trashMode || ctrl.isSinglePickerMode() || !ctrl.hasContentAreaTarget) {
        return;
    }
    if (event.target.closest('[data-fm-file-card], [data-fm-folder-card], .liveux-fm-list-header, button, input, select, a, label')) {
        return;
    }
    const container = ctrl.contentAreaTarget;
    const rect = container.getBoundingClientRect();
    const startClientX = event.clientX;
    const startClientY = event.clientY;
    const left = rect.left + (container.clientLeft || 0);
    const top = rect.top + (container.clientTop || 0);
    const width = container.clientWidth ?? rect.width;
    const height = container.clientHeight ?? rect.height;
    if (startClientX < left || startClientX >= left + width || startClientY < top || startClientY >= top + height) {
        return;
    }
    startMarqueeSelection(ctrl, {
        startClientX,
        startClientY,
        startX: startClientX - left + (container.scrollLeft || 0),
        startY: startClientY - top + (container.scrollTop || 0),
        additive: Boolean(event.ctrlKey || event.metaKey),
    });
}

export function startSidebarResize(ctrl, { resizer, startX, startWidth, dirFactor, latestClientX = null }) {
    if (ctrl.isDisconnected || !ctrl.hasSidebarTarget) {
        return;
    }
    resizer?.classList?.add?.('is-dragging');
    if (document.body?.style) {
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
    }

    let resizeRaf = null;
    let pendingWidth = startWidth;
    const applyPending = (clientX) => {
        pendingWidth = Math.min(480, Math.max(175, Math.round(startWidth + (clientX - startX) * dirFactor)));
        if (typeof requestAnimationFrame !== 'function') {
            if (!ctrl.isDisconnected && ctrl.hasSidebarTarget) {
                ctrl.sidebarTarget.style.width = `${pendingWidth}px`;
            }
            return;
        }
        if (resizeRaf !== null) {
            return;
        }
        resizeRaf = requestAnimationFrame(() => {
            resizeRaf = null;
            if (!ctrl.isDisconnected && ctrl.hasSidebarTarget) {
                ctrl.sidebarTarget.style.width = `${pendingWidth}px`;
            }
        });
    };

    const onMove = (e) => applyPending(e.clientX);

    const cleanup = () => {
        if (resizeRaf !== null && typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(resizeRaf);
            resizeRaf = null;
        }
        resizer?.classList?.remove?.('is-dragging');
        if (document.body?.style) {
            document.body.style.cursor = '';
            document.body.style.userSelect = '';
        }
        document.removeEventListener('mousemove', onMove);
        document.removeEventListener('mouseup', onUp);
        window.removeEventListener('blur', onUp);
    };

    const onUp = () => {
        ctrl.activeDragCleanup = null;
        if (resizeRaf !== null && !ctrl.isDisconnected && ctrl.hasSidebarTarget) {
            ctrl.sidebarTarget.style.width = `${pendingWidth}px`;
        }
        cleanup();
        try {
            if (ctrl.hasSidebarTarget) {
                localStorage.setItem('liveux_fm_sidebar_width', String(Math.round(pendingWidth)));
            }
        } catch (_) { }
    };

    ctrl.registerDragCleanup(cleanup);
    document.addEventListener('mousemove', onMove);
    document.addEventListener('mouseup', onUp);
    window.addEventListener('blur', onUp);
    if (typeof latestClientX === 'number' && latestClientX !== startX) {
        applyPending(latestClientX);
    }
}

export function startMarqueeSelection(ctrl, startMeta) {
    if (ctrl.isDisconnected || !ctrl.hasContentAreaTarget) {
        return;
    }

    const container = ctrl.contentAreaTarget;
    const {
        startClientX,
        startClientY,
        startX,
        startY,
        additive,
    } = startMeta;
    const baseSelection = additive ? new Map(ctrl.selectedMap) : new Map();

    let cachedCards = null;
    let cardByPath = null;
    let marqueeEl = null;
    let active = false;
    let metrics = null;
    let metricsDirty = true;
    let rafId = null;
    let pendingClientX = startClientX;
    let pendingClientY = startClientY;
    const isRtlVal = ctrl.isRtl();
    let prevSelectedPaths = new Set(ctrl.selectedMap.keys());
    const bulkBar = (ctrl.hasBulkBarTarget && ctrl.hasBulkCountTarget) ? ctrl.bulkBarTarget : null;
    const bulkCount = bulkBar ? ctrl.bulkCountTarget : null;
    const confirmBtn = (ctrl.modeValue !== 'inline' && ctrl.hasConfirmSelectionBtnTarget) ? ctrl.confirmSelectionBtnTarget : null;

    const readContainerMetrics = () => {
        const curRect = container.getBoundingClientRect();
        const curClientWidth = container.clientWidth ?? curRect.width;
        const curClientHeight = container.clientHeight ?? curRect.height;
        metrics = {
            rect: curRect,
            scrollLeft: container.scrollLeft || 0,
            scrollTop: container.scrollTop || 0,
            clientLeft: container.clientLeft || 0,
            clientTop: container.clientTop || 0,
            clientWidth: curClientWidth,
            clientHeight: curClientHeight,
            scrollW: container.scrollWidth ?? curClientWidth,
            scrollH: container.scrollHeight ?? curClientHeight,
        };
        metricsDirty = false;
        return metrics;
    };

    const onContainerScroll = () => {
        metricsDirty = true;
    };

    const applyMarqueeFrame = (clientX, clientY) => {
        const m = (!metrics || metricsDirty) ? readContainerMetrics() : metrics;
        const {
            rect: curRect,
            scrollLeft: curScrollLeft,
            scrollTop: curScrollTop,
            clientLeft: curClientLeft,
            clientTop: curClientTop,
            clientWidth: curClientWidth,
            scrollW,
            scrollH,
        } = m;

        if (!active) {
            active = true;
            // Batch ALL layout reads before any DOM mutation to avoid forced synchronous reflows
            // across 60fps pointermove frames (max rendered page is bounded by hybridLimit).
            const originX = curRect.left + curClientLeft;
            const originY = curRect.top + curClientTop;
            const cardEntries = ctrl._cardDomByPath && ctrl._cardDomByPath.size > 0
                ? Array.from(ctrl._cardDomByPath.values())
                : Array.from(container.querySelectorAll('[data-fm-file-card], [data-fm-folder-card]')).map((card) => ({
                    card,
                    cb: typeof card.querySelector === 'function' ? card.querySelector('input[type="checkbox"]') : null,
                }));
            cardByPath = new Map();
            cachedCards = cardEntries.map(({ card, cb }) => {
                const cr = card.getBoundingClientRect();
                const entry = {
                    el: card,
                    cb,
                    path: card.dataset.path,
                    name: card.dataset.name || card.dataset.path || '',
                    url: card.dataset.url || '',
                    volume: typeof card.dataset.volume === 'string' ? card.dataset.volume : ctrl.volumeValue,
                    isFolder: card.hasAttribute('data-fm-folder-card'),
                    left: cr.left - originX + curScrollLeft,
                    right: cr.right - originX + curScrollLeft,
                    top: cr.top - originY + curScrollTop,
                    bottom: cr.bottom - originY + curScrollTop,
                };
                if (entry.path) {
                    cardByPath.set(entry.path, entry);
                }
                return entry;
            });
            marqueeEl = document.createElement('div');
            marqueeEl.className = 'liveux-fm-marquee';
            container.classList?.add('is-marquee-active');
            container.appendChild(marqueeEl);
            if (document.body?.style) {
                document.body.style.userSelect = 'none';
            }
        }

        const isNegativeScrollRtl = curScrollLeft < 0 || (isRtlVal && curScrollLeft <= 0);
        const minX = isNegativeScrollRtl ? Math.min(0, curClientWidth - scrollW, curScrollLeft) : 0;
        const maxX = isNegativeScrollRtl ? Math.max(curClientWidth, curScrollLeft + curClientWidth) : scrollW;
        const rawX = clientX - (curRect.left + curClientLeft) + curScrollLeft;
        const rawY = clientY - (curRect.top + curClientTop) + curScrollTop;
        const curX = Math.max(minX, Math.min(maxX, rawX));
        const curY = Math.max(0, Math.min(scrollH, rawY));

        const left = Math.min(startX, curX);
        const top = Math.min(startY, curY);
        const width = Math.abs(curX - startX);
        const height = Math.abs(curY - startY);
        const right = left + width;
        const bottom = top + height;

        // Pure in-memory hit test before DOM writes (zero layout reads after style mutation)
        const nextMap = new Map(baseSelection);
        let lastHitPath = null;
        for (const item of cachedCards) {
            const intersects = !(item.right < left || item.left > right || item.bottom < top || item.top > bottom);
            const path = item.path;
            if (!intersects || !path) {
                continue;
            }
            lastHitPath = path;
            if (item.isFolder) {
                nextMap.set(path, { kind: 'folder', path, name: item.name, url: '', volume: item.volume });
            } else {
                nextMap.set(path, { kind: 'file', path, name: item.name, url: item.url, volume: item.volume });
            }
        }

        marqueeEl.style.transform = `translate3d(${left}px, ${top}px, 0)`;
        marqueeEl.style.width = `${width}px`;
        marqueeEl.style.height = `${height}px`;

        let changed = nextMap.size !== prevSelectedPaths.size;
        if (!changed) {
            for (const p of nextMap.keys()) {
                if (!prevSelectedPaths.has(p)) {
                    changed = true;
                    break;
                }
            }
        }
        if (changed) {
            ctrl.selectedMap = nextMap;
            if (lastHitPath) {
                ctrl.lastSelectedPath = lastHitPath;
            } else if (nextMap.size === 0) {
                ctrl.lastSelectedPath = null;
            }
            // O(changed) diff directly against nextMap without string join or duplicate Set allocation
            for (const p of prevSelectedPaths) {
                if (!nextMap.has(p)) {
                    const item = cardByPath.get(p);
                    if (item) {
                        item.el.classList.remove('is-selected');
                        if (item.cb) {
                            item.cb.checked = false;
                        }
                    }
                }
            }
            const nextPaths = new Set();
            for (const p of nextMap.keys()) {
                nextPaths.add(p);
                if (!prevSelectedPaths.has(p)) {
                    const item = cardByPath.get(p);
                    if (item) {
                        item.el.classList.add('is-selected');
                        if (item.cb) {
                            item.cb.checked = true;
                        }
                    }
                }
            }
            prevSelectedPaths = nextPaths;
            ctrl._prevSelectedPaths = nextPaths;
            if (bulkBar && bulkCount) {
                bulkCount.textContent = typeof ctrl.formatNumber === 'function' ? ctrl.formatNumber(nextMap.size) : String(nextMap.size);
                const hideBulk = nextMap.size < 2;
                bulkBar.hidden = hideBulk;
                bulkBar.classList.toggle('liveux-fm-hidden', hideBulk);
            }
            if (confirmBtn) {
                let selectedFileCount = 0;
                for (const v of nextMap.values()) {
                    if (v.kind !== 'folder') {
                        selectedFileCount += 1;
                    }
                }
                confirmBtn.disabled = selectedFileCount === 0;
            }
            ctrl.syncClipboardUi?.();
        }
    };

    const onMouseMove = (moveEvt) => {
        const dx = Math.abs(moveEvt.clientX - startClientX);
        const dy = Math.abs(moveEvt.clientY - startClientY);
        if (!active && dx < 6 && dy < 6) {
            return;
        }
        pendingClientX = moveEvt.clientX;
        pendingClientY = moveEvt.clientY;
        if (typeof requestAnimationFrame !== 'function') {
            applyMarqueeFrame(pendingClientX, pendingClientY);
            return;
        }
        if (rafId !== null) {
            return;
        }
        rafId = requestAnimationFrame(() => {
            rafId = null;
            if (!ctrl.isDisconnected) {
                applyMarqueeFrame(pendingClientX, pendingClientY);
            }
        });
    };

    const cleanup = () => {
        if (rafId !== null && typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        container.removeEventListener?.('scroll', onContainerScroll);
        container.classList?.remove('is-marquee-active');
        document.removeEventListener('mousemove', onMouseMove);
        document.removeEventListener('mouseup', onMouseUp);
        window.removeEventListener('blur', onMouseUp);
        if (document.body?.style) {
            document.body.style.userSelect = '';
        }
        if (marqueeEl && marqueeEl.parentNode) {
            marqueeEl.parentNode.removeChild(marqueeEl);
        }
    };

    const onMouseUp = () => {
        if (rafId !== null && typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(rafId);
            rafId = null;
            if (!ctrl.isDisconnected) {
                applyMarqueeFrame(pendingClientX, pendingClientY);
            }
        }
        ctrl.activeDragCleanup = null;
        cleanup();
        if (active) {
            if (ctrl.selectedMap.size === 0) {
                ctrl.lastSelectedPath = null;
            }
            ctrl.renderInspector();
            ctrl.justMarqueeSelected = true;
            if (ctrl._marqueeResetTimer) {
                clearTimeout(ctrl._marqueeResetTimer);
            }
            const marqueeTimer = setTimeout(() => {
                ctrl._marqueeResetTimer = null;
                if (!ctrl.isDisconnected) {
                    ctrl.justMarqueeSelected = false;
                }
            }, 60);
            ctrl._marqueeResetTimer = marqueeTimer;
            if (typeof marqueeTimer?.unref === 'function') {
                marqueeTimer.unref();
            }
        }
    };

    ctrl.registerDragCleanup(cleanup);
    container.addEventListener?.('scroll', onContainerScroll, { passive: true });
    document.addEventListener('mousemove', onMouseMove);
    document.addEventListener('mouseup', onMouseUp);
    window.addEventListener('blur', onMouseUp);

    // If the drag already crossed the 6px threshold while drag_drop_module.js was lazy-loading,
    // immediately paint the marquee frame at the latest captured pointer coordinates.
    if (typeof startMeta.latestClientX === 'number' && typeof startMeta.latestClientY === 'number') {
        const initDx = Math.abs(startMeta.latestClientX - startClientX);
        const initDy = Math.abs(startMeta.latestClientY - startClientY);
        if (initDx >= 6 || initDy >= 6) {
            pendingClientX = startMeta.latestClientX;
            pendingClientY = startMeta.latestClientY;
            applyMarqueeFrame(pendingClientX, pendingClientY);
        }
    }
}

export async function handleDataTransferSnapshot(ctrl, snapshot, baseTargetDir, targetVolume = ctrl.volumeValue) {
    if (!snapshot) {
        return;
    }
    const resolvedVol = typeof targetVolume === 'string' ? targetVolume : (ctrl.volumeValue || '');
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const entries = Array.isArray(snapshot.entries) ? snapshot.entries : [];
    const files = Array.isArray(snapshot.files) ? snapshot.files : [];

    // Graceful fallback when FileSystemEntry API is unavailable (older browsers)
    if (entries.length === 0) {
        if (files.length > 0) {
            ctrl.enqueueFiles(files, baseTargetDir, resolvedVol);
        }
        return;
    }

    const hasDirectory = entries.some((entry) => entry.isDirectory);
    if (!hasDirectory) {
        if (files.length > 0) {
            ctrl.enqueueFiles(files, baseTargetDir, resolvedVol);
        }
        return;
    }

    const MAX_SCAN_FILES = 500;
    const MAX_SCAN_DIRS = 250;
    const MAX_SCAN_DEPTH = 10;
    const dirsToCreate = new Set();
    const collectedFiles = [];
    let scanTruncReason = null;

    const readDirBatch = (reader) => new Promise((resolve) => {
        reader.readEntries((batch) => resolve(batch || []), () => resolve([]));
    });

    const readFileEntry = (fileEntry) => new Promise((resolve) => {
        fileEntry.file((file) => resolve(file), () => resolve(null));
    });

    const joinRel = (a, b) => [a, b].filter(Boolean).join('/');
    const cleanBaseDir = String(baseTargetDir || '').replace(/^\/+|\/+$/g, '');

    const walk = async (entry, relParent, depth) => {
        if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
            return;
        }
        if (depth > MAX_SCAN_DEPTH) {
            scanTruncReason = scanTruncReason || 'depth';
            return;
        }
        const cleanName = String(entry.name || '').trim();
        if (!cleanName || cleanName.startsWith('.') || cleanName.includes('/') || cleanName.includes('\\')) {
            return;
        }
        if (entry.isFile) {
            if (collectedFiles.length >= MAX_SCAN_FILES) {
                scanTruncReason = scanTruncReason || 'files';
                return;
            }
            const file = await readFileEntry(entry);
            if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            if (file) {
                if (collectedFiles.length >= MAX_SCAN_FILES) {
                    scanTruncReason = scanTruncReason || 'files';
                    return;
                }
                collectedFiles.push({ file, relDir: relParent });
            }
            return;
        }
        if (entry.isDirectory) {
            if (dirsToCreate.size >= MAX_SCAN_DIRS) {
                scanTruncReason = scanTruncReason || 'dirs';
                return;
            }
            const nextRel = joinRel(relParent, cleanName);
            dirsToCreate.add(nextRel);
            const dropCaps = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
            if (!dropCaps.createFolder) {
                return;
            }
            const reader = entry.createReader();
            while (!ctrl.isDisconnected && (ctrl.profileValue || '') === sourceProfile) {
                const batch = await readDirBatch(reader);
                if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile || batch.length === 0) {
                    break;
                }
                for (const child of batch) {
                    await walk(child, nextRel, depth + 1);
                    if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile || scanTruncReason === 'files' || scanTruncReason === 'dirs') {
                        break;
                    }
                }
                if (scanTruncReason === 'files' || scanTruncReason === 'dirs') {
                    break;
                }
            }
        }
    };

    for (const entry of entries) {
        await walk(entry, '', 0);
        if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile || scanTruncReason === 'files' || scanTruncReason === 'dirs') {
            break;
        }
    }
    if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
        return;
    }

    const capsAfterWalk = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
    if (dirsToCreate.size > 0 && !capsAfterWalk.createFolder) {
        const i18n = ctrl.getI18n?.() || ctrl.i18nValue || {};
        const errKey = Object.prototype.hasOwnProperty.call(i18n, 'errors.access_denied')
            ? 'errors.access_denied'
            : (Object.prototype.hasOwnProperty.call(i18n, 'errors.action_failed')
                ? 'errors.action_failed'
                : 'errors.access_denied');
        ctrl.showStatus(ctrl.t(errKey), 'danger');
        return;
    }

    const resolvedDirs = new Map([['', cleanBaseDir]]);
    const failedDirs = new Set();
    let firstFolderError = '';
    const isFailedRelDir = (dir) => {
        if (!dir || failedDirs.size === 0) {
            return false;
        }
        let cur = dir;
        while (cur) {
            if (failedDirs.has(cur)) {
                return true;
            }
            const slash = cur.lastIndexOf('/');
            cur = slash >= 0 ? cur.slice(0, slash) : '';
        }
        return false;
    };

    if (dirsToCreate.size > 0) {
        const byDepth = new Map();
        for (const relDir of dirsToCreate) {
            const depth = relDir.split('/').length;
            let level = byDepth.get(depth);
            if (!level) {
                level = [];
                byDepth.set(depth, level);
            }
            level.push(relDir);
        }
        const sortedDepths = Array.from(byDepth.keys()).sort((a, b) => a - b);
        const DIR_CONCURRENCY = 4;

        for (const depth of sortedDepths) {
            if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            const levelDirs = byDepth.get(depth) || [];
            let cursor = 0;
            const runDirWorker = async () => {
                while (cursor < levelDirs.length) {
                    if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
                        return;
                    }
                    const relDir = levelDirs[cursor];
                    cursor += 1;
                    const slashIdx = relDir.lastIndexOf('/');
                    const rawParentRel = slashIdx >= 0 ? relDir.slice(0, slashIdx) : '';
                    const leafSegment = slashIdx >= 0 ? relDir.slice(slashIdx + 1) : relDir;
                    if (!leafSegment || isFailedRelDir(rawParentRel) || !resolvedDirs.has(rawParentRel)) {
                        failedDirs.add(relDir);
                        continue;
                    }
                    const resolvedParent = resolvedDirs.get(rawParentRel);
                    const res = await ctrl.callActionJson(
                        'createFolder',
                        { profile: sourceProfile, locale: sourceLocale, volume: resolvedVol, parentPath: resolvedParent, name: leafSegment, ifNotExists: true },
                        { silent: true, returnError: true },
                    );
                    if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
                        return;
                    }
                    if (!res || res.ok === false || typeof res.path !== 'string' || res.path.trim() === '') {
                        if (!firstFolderError) {
                            firstFolderError = (res && typeof res.error === 'string' && res.error)
                                || ctrl.lastActionError
                                || ctrl.t('errors.action_failed');
                        }
                        failedDirs.add(relDir);
                        continue;
                    }
                    const createdPath = res.path.trim().replace(/^\/+|\/+$/g, '');
                    resolvedDirs.set(relDir, createdPath);
                }
            };

            const workerCount = Math.min(DIR_CONCURRENCY, levelDirs.length);
            if (workerCount <= 1) {
                await runDirWorker();
            } else {
                const workers = [];
                for (let w = 0; w < workerCount; w += 1) {
                    workers.push(runDirWorker());
                }
                await Promise.all(workers);
            }
        }
    }

    if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
        return;
    }
    const uploadableFiles = collectedFiles.filter(({ relDir }) => !isFailedRelDir(relDir) && resolvedDirs.has(relDir));
    if (dirsToCreate.size > failedDirs.size) {
        ctrl._postUploadCreatedDirs = true;
    }
    if (uploadableFiles.length > 0) {
        const grouped = new Map();
        uploadableFiles.forEach(({ file, relDir }) => {
            const targetDir = resolvedDirs.get(relDir);
            if (!grouped.has(targetDir)) {
                grouped.set(targetDir, []);
            }
            grouped.get(targetDir).push(file);
        });
        const groupEntries = Array.from(grouped.entries());
        const lastGroupIdx = groupEntries.length - 1;
        for (let i = 0; i < groupEntries.length; i += 1) {
            if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            const [dir, groupFiles] = groupEntries[i];
            await ctrl.enqueueFiles(groupFiles, dir, resolvedVol, { deferRender: i < lastGroupIdx });
        }
        // If subfolders were created but every dropped file failed pre-flight validation,
        // no upload job will complete to trigger maybeFlushPostUploadRefresh() — refresh now.
        const hasPendingUploads = Array.isArray(ctrl.uploadJobs)
            && ctrl.uploadJobs.some((j) => j.status === 'queued' || j.status === 'uploading');
        if (dirsToCreate.size > failedDirs.size && !hasPendingUploads && !ctrl.isDisconnected) {
            if ((ctrl.profileValue || '') === sourceProfile) {
                ctrl._postUploadCreatedDirs = false;
                ctrl.invalidateClientCaches();
                if (ctrl.volumeValue === resolvedVol) {
                    if (ctrl.trashMode) {
                        await ctrl.refreshFullTree(true);
                    } else {
                        await ctrl.refreshDirectoryAndTree();
                    }
                }
            }
            if (ctrl.isDisconnected) {
                return;
            }
        }
    } else if (dirsToCreate.size > failedDirs.size) {
        if ((ctrl.profileValue || '') === sourceProfile) {
            ctrl._postUploadCreatedDirs = false;
            ctrl.invalidateClientCaches();
            if (!ctrl.isDisconnected && ctrl.volumeValue === resolvedVol) {
                if (ctrl.trashMode) {
                    await ctrl.refreshFullTree(true);
                } else {
                    await ctrl.refreshDirectoryAndTree();
                }
            }
        }
        if (ctrl.isDisconnected) {
            return;
        }
    }

    const i18nDone = ctrl.getI18n?.() || ctrl.i18nValue || {};
    const hasTruncKey = Object.prototype.hasOwnProperty.call(i18nDone, 'errors.folder_drop_truncated');
    let truncMsg = '';
    if (scanTruncReason === 'depth') {
        truncMsg = `Folder drop truncated at max depth ${MAX_SCAN_DEPTH}.`;
    } else if (scanTruncReason === 'dirs') {
        truncMsg = `Folder drop truncated at ${MAX_SCAN_DIRS} folders.`;
    } else if (scanTruncReason === 'files') {
        truncMsg = hasTruncKey
            ? ctrl.t('errors.folder_drop_truncated', { '%max%': MAX_SCAN_FILES })
            : `Folder drop truncated at ${MAX_SCAN_FILES} files.`;
    }
    if (failedDirs.size > 0) {
        const baseErr = firstFolderError || ctrl.t('errors.action_failed');
        const errSummary = failedDirs.size > 1 ? `${baseErr} (${failedDirs.size})` : baseErr;
        ctrl.showStatus(truncMsg ? `${errSummary} • ${truncMsg}` : errSummary, 'danger');
    } else if (truncMsg) {
        ctrl.showStatus(truncMsg, 'warning');
    }
}

export async function handleFolderDropSnapshot(ctrl, dropCtx) {
    if (ctrl.isDisconnected || ctrl.trashMode) {
        return;
    }

    const {
        targetDir,
        targetVolume,
        ctrlKey,
        altKey,
        snapshot,
    } = dropCtx;
    let dragItem = dropCtx.dragItem;

    if (!dragItem && snapshot?.rawDragPayload) {
        try {
            const parsed = JSON.parse(snapshot.rawDragPayload);
            if (
                parsed
                && typeof parsed === 'object'
                && parsed.token === ctrl.dragInstanceToken
                && typeof parsed.path === 'string'
            ) {
                const parsedPaths = Array.isArray(parsed.paths)
                    ? parsed.paths.filter((p) => typeof p === 'string' && p !== '')
                    : (parsed.path ? [parsed.path] : []);
                dragItem = {
                    path: parsed.path,
                    name: typeof parsed.name === 'string' ? parsed.name : '',
                    paths: parsedPaths,
                };
            }
        } catch (_) { }
    }

    const folderDropCaps = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
    const hasExternalFiles = (snapshot?.files?.length || 0) > 0 || (snapshot?.types || []).includes('Files');
    if (hasExternalFiles && !dragItem) {
        if (folderDropCaps.upload && folderDropCaps.allowDropzoneUpload !== false) {
            await handleDataTransferSnapshot(ctrl, snapshot, targetDir, typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue);
        }
        return;
    }

    if (folderDropCaps.allowDragMove === false) {
        return;
    }

    if (!dragItem || (!dragItem.path && (!Array.isArray(dragItem.paths) || dragItem.paths.length === 0))) {
        return;
    }

    const isCopy = Boolean((ctrlKey || altKey) && folderDropCaps.copy !== false);
    if (!isCopy && folderDropCaps.move === false) {
        ctrl.dragging = null;
        ctrl.runActiveDragCleanup?.();
        return;
    }
    const sourceVolume = typeof dropCtx.sourceVolume === 'string' ? dropCtx.sourceVolume : ctrl.volumeValue;
    const sameVolume = typeof targetVolume !== 'string' || targetVolume === sourceVolume;
    const rawPaths = Array.isArray(dragItem.paths) && dragItem.paths.length > 0
        ? dragItem.paths
        : [dragItem.path];
    const validPaths = rawPaths.filter((p) => {
        if (!p) {
            return false;
        }
        if (sameVolume && (p === targetDir || targetDir.startsWith(`${p}/`))) {
            return false;
        }
        if (!isCopy && sameVolume) {
            const currentParent = p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
            if (currentParent === targetDir) {
                return false;
            }
        }
        return true;
    });

    ctrl.dragging = null;
    ctrl.runActiveDragCleanup?.();
    if (validPaths.length === 0) {
        return;
    }

    const viewVolume = ctrl.volumeValue;
    const sameViewVol = sourceVolume === viewVolume;
    const activeMap = sameViewVol ? ctrl.getActiveItemsByPathMap?.() : null;
    const involvesFolder = typeof dragItem.hasFolder === 'boolean'
        ? dragItem.hasFolder
        : validPaths.some((p) => {
            const item = sameViewVol ? (activeMap?.get?.(p) || ctrl.selectedMap?.get?.(p)) : null;
            return !item || item.kind !== 'file';
        });
    const isBulk = validPaths.length > 1 || rawPaths.length > 1;
    const viewProfile = ctrl.profileValue || '';
    const viewLocale = ctrl.localeValue || '';
    const resolvedDestVolume = typeof targetVolume === 'string' ? targetVolume : sourceVolume;
    const executeMove = async () => {
        const ok = isBulk
            ? await ctrl.callAction('bulkMove', {
                profile: viewProfile,
                locale: viewLocale,
                paths: validPaths,
                targetDir,
                isCopy,
                targetVolume: resolvedDestVolume,
                volume: sourceVolume,
            })
            : await ctrl.callAction('move', {
                profile: viewProfile,
                locale: viewLocale,
                sourcePath: validPaths[0],
                targetDir,
                isCopy,
                targetVolume: resolvedDestVolume,
                volume: sourceVolume,
            });
        if (ok) {
            if (!isCopy) {
                ctrl.pruneClipboardPaths(validPaths, sourceVolume, viewProfile);
            }
            const sameViewProfile = (ctrl.profileValue || '') === viewProfile;
            if (!ctrl.isDisconnected && !ctrl.trashMode && sameViewProfile && ctrl.volumeValue === viewVolume) {
                ctrl.clearSelection();
            }
            if (!sameViewProfile) {
                return;
            }
            const needsTree = involvesFolder || folderDropCaps.showFolderItemCount === true;
            const resolvedVol = resolvedDestVolume;
            if (!involvesFolder && typeof ctrl.invalidateScope === 'function') {
                const srcDirs = isCopy
                    ? []
                    : Array.from(new Set(validPaths.map((p) => (p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : ''))));
                if (resolvedVol === sourceVolume) {
                    ctrl.invalidateScope(sourceVolume, Array.from(new Set([...srcDirs, targetDir || ''])), { tree: needsTree });
                } else {
                    if (srcDirs.length > 0) {
                        ctrl.invalidateScope(sourceVolume, srcDirs, { tree: needsTree });
                    }
                    ctrl.invalidateScope(resolvedVol, [targetDir || ''], { tree: needsTree });
                }
            } else {
                ctrl.invalidateClientCaches();
            }
            if (!ctrl.isDisconnected && !ctrl.trashMode && ctrl.volumeValue === viewVolume) {
                await ctrl.refreshDirectoryAndTree({ includeTree: needsTree, allowFallback: true, syncActive: true });
            } else if (!ctrl.isDisconnected && ctrl.trashMode && ctrl.volumeValue === viewVolume && needsTree) {
                await ctrl.refreshFullTree(true);
            }
        }
    };

    if (!ctrl.confirmMoveValue) {
        await executeMove();
        return;
    }

    const resolvedTargetVol = resolvedDestVolume;
    const targetVolLabel = (resolvedTargetVol && resolvedTargetVol !== ctrl.volumeValue)
        ? (findVolumeLabel(ctrl, resolvedTargetVol) || resolvedTargetVol)
        : (ctrl.volumeLabelValue || resolvedTargetVol);
    const targetLabel = targetDir ? `/${targetDir}` : `/ (${targetVolLabel})`;
    const singleLabel = (validPaths[0] === dragItem.path && dragItem.name)
        ? dragItem.name
        : (validPaths[0].split('/').pop() || validPaths[0]);
    const itemLabel = validPaths.length > 1
        ? `${validPaths.length} ${ctrl.t('inspector.selected_count')}`
        : singleLabel;
    const msg = ctrl.t(isCopy ? 'modals.copy_confirm_message' : 'modals.move_confirm_message', {
        name: itemLabel,
        target: targetLabel,
    });
    const actionLabel = ctrl.t(isCopy ? 'actions.copy_verb' : 'actions.move_verb');

    ctrl.openModal(ctrl.t('modals.move_confirm_title'), `
            <div class="liveux-fm-modal-body">
                <div class="liveux-fm-path-bar">
                    ${ctrl.renderFolderSvg(15, ctrl.sanitizeHexColor((ctrl.getIconSet?.() || ctrl.iconSetValue)?.defaultFolderColor) || '#2563eb')}
                    <span>${ctrl.escapeHtml(ctrl.t('modals.target'))}:</span>
                    <code dir="ltr" title="${ctrl.escapeAttr(targetLabel)}">${ctrl.escapeHtml(targetLabel)}</code>
                </div>
                <p class="liveux-fm-text-sm" style="margin: 0;">${ctrl.escapeHtml(msg)}</p>
            </div>
            <div class="liveux-fm-modal-footer">
                <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
                <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-fm-confirm-move>${ctrl.escapeHtml(actionLabel)}</button>
            </div>
        `);

    if (!ctrl.hasModalBodyTarget) {
        return;
    }
    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
    ctrl.modalBodyTarget.querySelector('[data-fm-confirm-move]')?.addEventListener('click', async () => {
        ctrl.closeModal();
        await executeMove();
    });
}
