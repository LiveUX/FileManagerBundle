/**
 * Lazy-loaded Clipboard Paste, ZIP Download/Extract, Pin & Cache Clear actions
 * for LiveUX FileManagerBundle. Loaded on demand via dynamic `import('../js/clipboard_bulk_module.js')`.
 */

export async function pasteClipboard(ctrl, overrideTargetDir = null, overrideTargetVolume = null) {
    if (ctrl.isPasting || !ctrl.clipboard || ctrl.clipboard.paths.length === 0 || ctrl.trashMode) {
        return;
    }
    const isCopy = ctrl.clipboard.mode === 'copy';
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    if ((isCopy && !caps.copy) || (!isCopy && !caps.move)) {
        return;
    }
    const targetDir = typeof overrideTargetDir === 'string' ? overrideTargetDir : ctrl.pathValue;
    const targetVolume = typeof overrideTargetVolume === 'string' ? overrideTargetVolume : ctrl.volumeValue;
    const sourceVolume = ctrl.clipboard.volume;
    const clipProfile = typeof ctrl.clipboard.profile === 'string' ? ctrl.clipboard.profile : (ctrl.profileValue || '');
    const viewProfile = ctrl.profileValue || '';
    if (clipProfile !== viewProfile) {
        return;
    }
    const validPaths = ctrl.clipboard.paths.filter((p) => {
        if (!p) {
            return false;
        }
        if (sourceVolume !== targetVolume) {
            return true;
        }
        if (!isCopy) {
            const parent = p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
            if (parent === (targetDir || '')) {
                return false;
            }
        }
        return p !== targetDir && !targetDir.startsWith(`${p}/`);
    });
    if (validPaths.length === 0) {
        return;
    }

    const viewVolume = ctrl.volumeValue;
    const pastedClipboard = ctrl.clipboard;
    ctrl.isPasting = true;
    if (ctrl.hasClipboardPasteBtnTarget) {
        ctrl.clipboardPasteBtnTarget.disabled = true;
    }
    try {
        const clipKinds = ctrl.clipboard.kinds || null;
        const activeMap = ctrl.getActiveItemsByPathMap?.();
        const involvesFolder = validPaths.some((p) => {
            if (clipKinds && Object.prototype.hasOwnProperty.call(clipKinds, p)) {
                return clipKinds[p] !== 'file';
            }
            const item = sourceVolume === ctrl.volumeValue ? activeMap?.get?.(p) : null;
            return !item || item.kind !== 'file';
        });
        const ok = await ctrl.callAction('bulkMove', {
            profile: viewProfile,
            volume: sourceVolume,
            paths: validPaths,
            targetDir,
            targetVolume,
            isCopy,
        });
        if (ok) {
            const sameViewProfile = (ctrl.profileValue || '') === viewProfile;
            if (!isCopy) {
                if (ctrl.clipboard === pastedClipboard) {
                    ctrl.clipboard = null;
                } else {
                    pruneClipboardPaths(ctrl, validPaths, sourceVolume, viewProfile);
                }
            }
            if (!ctrl.isDisconnected && !ctrl.trashMode && sameViewProfile && ctrl.volumeValue === viewVolume) {
                ctrl.clearSelection();
            }
            const needsTree = involvesFolder || caps.showFolderItemCount === true;
            if (sameViewProfile) {
                if (!involvesFolder && typeof ctrl.invalidateScope === 'function') {
                    const srcDirs = isCopy
                        ? []
                        : Array.from(new Set(validPaths.map((p) => (p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : ''))));
                    if (sourceVolume === targetVolume) {
                        ctrl.invalidateScope(targetVolume, Array.from(new Set([...srcDirs, targetDir || ''])), { tree: needsTree });
                    } else {
                        if (srcDirs.length > 0) {
                            ctrl.invalidateScope(sourceVolume, srcDirs, { tree: needsTree });
                        }
                        ctrl.invalidateScope(targetVolume, [targetDir || ''], { tree: needsTree });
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
        }
    } finally {
        ctrl.isPasting = false;
        if (!ctrl.isDisconnected) {
            ctrl.syncClipboardUi();
        }
    }
}

export async function downloadZip(ctrl) {
    const paths = Array.from(ctrl.selectedMap.keys());
    const zipUrl = ctrl._getApiUrl?.('zipUrlValue') ?? ctrl.zipUrlValue;
    if (ctrl.zipDownloading || paths.length === 0 || !zipUrl || (typeof ctrl.isSafeHttpOrPathUrl === 'function' && !ctrl.isSafeHttpOrPathUrl(zipUrl))) {
        return;
    }
    ctrl.zipDownloading = true;
    ctrl.setLoading(true, 'zip');
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    ctrl.zipAbortController = controller;
    try {
        const res = await fetch(zipUrl, {
            method: 'POST',
            headers: ctrl.csrfHeaders({ 'Content-Type': 'application/json' }),
            signal: controller ? controller.signal : undefined,
            body: JSON.stringify({
                profile: ctrl.profileValue,
                volume: ctrl.volumeValue,
                locale: ctrl.localeValue || '',
                paths,
            }),
        });
        if (ctrl.isDisconnected || controller?.signal?.aborted) {
            return;
        }
        if (!res.ok) {
            const rawErrData = await res.json().catch(() => ({}));
            const errData = rawErrData && typeof rawErrData === 'object' && !Array.isArray(rawErrData) ? rawErrData : {};
            if (!ctrl.isDisconnected) {
                ctrl.showStatus(errData.error || ctrl.t('errors.zip_failed'), 'danger');
            }
            return;
        }
        const contentType = String(res.headers?.get?.('Content-Type') || '').toLowerCase();
        if (contentType && (contentType.includes('text/html') || contentType.includes('application/json') || contentType.includes('text/plain'))) {
            if (!ctrl.isDisconnected) {
                ctrl.showStatus(ctrl.t('errors.zip_failed'), 'danger');
            }
            return;
        }
        const blob = await res.blob();
        if (ctrl.isDisconnected || controller?.signal?.aborted) {
            return;
        }
        const blobUrl = URL.createObjectURL(blob);
        try {
            const a = document.createElement('a');
            a.href = blobUrl;
            a.download = `files-${Date.now()}.zip`;
            a.click();
        } finally {
            const revokeTimer = setTimeout(() => {
                try { URL.revokeObjectURL(blobUrl); } catch (_) {}
            }, 30000);
            if (typeof revokeTimer?.unref === 'function') {
                revokeTimer.unref();
            }
        }
    } catch (err) {
        if (err?.name !== 'AbortError' && !ctrl.isDisconnected) {
            ctrl.showStatus(ctrl.t('errors.network'), 'danger');
        }
    } finally {
        if (ctrl.zipAbortController === controller) {
            ctrl.zipAbortController = null;
        }
        ctrl.zipDownloading = false;
        if (!ctrl.isDisconnected) {
            ctrl.setLoading(false, 'zip');
        }
    }
}

export async function extractZipArchive(ctrl, path, eventOrScope = null) {
    if (!path || ctrl.isExtractingZip) {
        return;
    }
    ctrl.isExtractingZip = true;
    const extractBtn = ctrl.hasInspectorTarget ? ctrl.inspectorTarget.querySelector?.('[data-insp-extract-zip]') : null;
    if (extractBtn) {
        extractBtn.disabled = true;
    }
    const sourceVolume = typeof eventOrScope?.sourceVolume === 'string' ? eventOrScope.sourceVolume : ctrl.volumeValue;
    const sourceProfile = typeof eventOrScope?.sourceProfile === 'string' ? eventOrScope.sourceProfile : ctrl.profileValue;
    try {
        if (await ctrl.callAction('extractZip', { path, profile: sourceProfile, volume: sourceVolume })) {
            if (!ctrl.isDisconnected && (ctrl.profileValue || '') === sourceProfile) {
                ctrl.invalidateClientCaches();
                if (!ctrl.trashMode && ctrl.volumeValue === sourceVolume) {
                    await ctrl.refreshDirectoryAndTree();
                }
            }
        }
    } finally {
        ctrl.isExtractingZip = false;
        if (extractBtn && extractBtn.isConnected !== false) {
            extractBtn.disabled = false;
        }
    }
}

export async function copyTextToClipboard(ctrl, text) {
    const val = String(text ?? '');
    if (!val) {
        return false;
    }
    if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        try {
            await navigator.clipboard.writeText(val);
            return true;
        } catch (_) { }
    }
    const dialogEl = typeof ctrl.element?.closest === 'function' ? ctrl.element.closest('dialog') : null;
    const mountParent = (dialogEl && typeof dialogEl.appendChild === 'function' ? dialogEl : null)
        || (ctrl.element && typeof ctrl.element.appendChild === 'function' ? ctrl.element : null)
        || (typeof document !== 'undefined' ? document.body : null);
    if (typeof document !== 'undefined' && typeof document.createElement === 'function' && mountParent && typeof document.execCommand === 'function') {
        const ta = document.createElement('textarea');
        ta.value = val;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        mountParent.appendChild(ta);
        try {
            ta.select();
            return Boolean(document.execCommand('copy'));
        } catch (_) {
            return false;
        } finally {
            ta.remove?.();
        }
    }
    return false;
}

export async function toggleFolderPin(ctrl, path, targetVolume = null) {
    const key = String(path ?? '');
    const sourceVolume = typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const pinKey = `${sourceProfile}::${sourceVolume || ''}::${key}`;
    if (!key || (ctrl.togglingPinPaths && ctrl.togglingPinPaths.has(pinKey))) {
        return;
    }
    if (!ctrl.togglingPinPaths) {
        ctrl.togglingPinPaths = new Set();
    }
    ctrl.togglingPinPaths.add(pinKey);
    ctrl.isTogglingPin = ctrl.togglingPinPaths.size > 0;
    const pinBtn = ctrl.hasInspectorTarget ? ctrl.inspectorTarget.querySelector?.('[data-insp-pin]') : null;
    if (pinBtn) {
        pinBtn.disabled = true;
    }
    try {
        const pinResult = await ctrl.callActionJson('togglePin', { path: key, profile: sourceProfile, volume: sourceVolume });
        if (pinResult && (ctrl.profileValue || '') === sourceProfile) {
            const serverPinned = typeof pinResult.pinned === 'boolean' ? pinResult.pinned : null;
            const parentDir = key.includes('/') ? key.slice(0, key.lastIndexOf('/')) : '';
            const vol = sourceVolume;
            let nextPinned = serverPinned;
            const treeList = ctrl.treeCache?.get?.(vol);
            if (Array.isArray(treeList)) {
                const node = treeList.find((f) => f?.path === key);
                if (node) {
                    nextPinned = nextPinned !== null ? nextPinned : !Boolean(node.pinned);
                    node.pinned = nextPinned;
                }
            }
            const parentItems = ctrl.dirCache?.get?.(ctrl.cacheKey(vol, parentDir));
            if (Array.isArray(parentItems)) {
                const item = parentItems.find((i) => i?.kind === 'folder' && i?.path === key);
                if (item) {
                    nextPinned = nextPinned !== null ? nextPinned : !Boolean(item.pinned);
                    item.pinned = nextPinned;
                }
            }
            if (Array.isArray(ctrl.recursiveItems) && vol === ctrl.volumeValue) {
                const recItem = ctrl.recursiveItems.find((i) => i?.kind === 'folder' && i?.path === key);
                if (recItem) {
                    nextPinned = nextPinned !== null ? nextPinned : !Boolean(recItem.pinned);
                    recItem.pinned = nextPinned;
                }
            }
            if (nextPinned !== null && typeof ctrl.invalidateScope === 'function') {
                ctrl.invalidateScope(vol, [parentDir], { tree: true, keepDirCache: true, keepTreeCache: true });
                ctrl._viewFilterCache = null;
                if (Array.isArray(treeList)) {
                    ctrl.persistSessionTree?.(vol, treeList, '');
                }
                if (!ctrl.isDisconnected && vol === ctrl.volumeValue) {
                    if (ctrl.hasTreeTarget && typeof ctrl.findTreeNodeRow === 'function') {
                        const treeRow = ctrl.findTreeNodeRow(ctrl.treeTarget, vol, key);
                        if (treeRow?.dataset) {
                            treeRow.dataset.pinned = nextPinned ? '1' : '0';
                        }
                    }
                    if (typeof ctrl.renderPinnedFolders === 'function' && Array.isArray(treeList)) {
                        ctrl.renderPinnedFolders(treeList);
                    } else {
                        ctrl.renderSidebarTree(false);
                    }
                    if (!ctrl.trashMode && !ctrl.navRollbackBase) {
                        const isVisibleInCurrentView = Boolean(
                            ctrl.recursiveItems
                            || parentDir === (ctrl.pathValue || '')
                            || ctrl._cardDomByPath?.has?.(key),
                        );
                        if (isVisibleInCurrentView) {
                            ctrl.applyClientView();
                        } else {
                            ctrl.renderInspector?.();
                        }
                    }
                }
            } else {
                ctrl.invalidateClientCaches();
                if (!ctrl.isDisconnected && ctrl.volumeValue === sourceVolume) {
                    if (ctrl.trashMode) {
                        await ctrl.refreshFullTree?.(true);
                    } else {
                        await ctrl.refreshDirectoryAndTree();
                    }
                }
            }
        }
    } finally {
        ctrl.togglingPinPaths.delete(pinKey);
        ctrl.isTogglingPin = ctrl.togglingPinPaths.size > 0;
        const activeBtn = ctrl.hasInspectorTarget ? ctrl.inspectorTarget.querySelector?.('[data-insp-pin]') : null;
        if (pinBtn && pinBtn.isConnected !== false && pinBtn === activeBtn && (ctrl.profileValue || '') === sourceProfile && ctrl.volumeValue === sourceVolume) {
            pinBtn.disabled = false;
        }
    }
}

export async function clearCache(ctrl, eventOrScope) {
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    if (caps.clearCache === false) {
        return;
    }
    const scope = typeof eventOrScope === 'string'
        ? (eventOrScope || 'dir')
        : (eventOrScope?.scope || eventOrScope?.currentTarget?.dataset?.scope || 'dir');
    const sourceVolume = typeof eventOrScope?.sourceVolume === 'string' ? eventOrScope.sourceVolume : (ctrl.volumeValue || '');
    const sourceProfile = typeof eventOrScope?.sourceProfile === 'string' ? eventOrScope.sourceProfile : (ctrl.profileValue || '');
    const sourcePath = typeof eventOrScope?.sourcePath === 'string' ? eventOrScope.sourcePath : (ctrl.pathValue || '');
    ctrl.closeSettingsPopover();
    if (await ctrl.callAction('clearCache', { scope, path: sourcePath, profile: sourceProfile, volume: sourceVolume })) {
        if (!ctrl.isDisconnected && (ctrl.profileValue || '') === sourceProfile) {
            ctrl.invalidateClientCaches();
            if (ctrl.volumeValue === sourceVolume) {
                if (ctrl.trashMode) {
                    await ctrl.refreshFullTree(true);
                } else {
                    await ctrl.refreshDirectoryAndTree();
                }
            }
        }
    }
}

export function copyToClipboard(ctrl, mode, explicitPaths = null, snapshot = null, targetVolume = null) {
    if (ctrl.trashMode) {
        return;
    }
    const caps = ctrl.getCapabilities();
    if (mode === 'copy' && !caps.copy) {
        return;
    }
    if (mode === 'move' && !caps.move) {
        return;
    }
    const paths = Array.isArray(snapshot?.paths)
        ? snapshot.paths.filter(Boolean)
        : (Array.isArray(explicitPaths) ? explicitPaths.filter(Boolean) : Array.from(ctrl.selectedMap.keys()));
    if (paths.length === 0) {
        return;
    }
    const sourceVolume = snapshot?.volume !== undefined
        ? snapshot.volume
        : (typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue);
    const sourceProfile = typeof snapshot?.profile === 'string' ? snapshot.profile : (ctrl.profileValue || '');
    let kinds;
    if (snapshot?.kinds && typeof snapshot.kinds === 'object') {
        kinds = snapshot.kinds;
    } else {
        const activeMap = sourceVolume === ctrl.volumeValue ? ctrl.getActiveItemsByPathMap() : null;
        kinds = Object.create(null);
        for (const p of paths) {
            const item = sourceVolume === ctrl.volumeValue ? (activeMap?.get?.(p) || ctrl.selectedMap?.get?.(p)) : null;
            if (item?.kind) {
                kinds[p] = item.kind;
            } else if (sourceVolume !== ctrl.volumeValue) {
                kinds[p] = 'folder';
            }
        }
    }
    ctrl.clipboard = { mode, profile: sourceProfile, volume: sourceVolume, paths, kinds };
    ctrl.showStatus(ctrl.t(mode === 'copy' ? 'messages.clipboard_copied' : 'messages.clipboard_cut', { count: paths.length }), 'info');
    ctrl.syncSelectionUi();
}

export function pruneClipboardPaths(ctrl, affectedPaths, volume = ctrl.volumeValue, profile = ctrl.profileValue) {
    if (!ctrl.clipboard || !Array.isArray(ctrl.clipboard.paths) || ctrl.clipboard.paths.length === 0) {
        return;
    }
    const targetVol = typeof volume === 'string' ? volume : ctrl.volumeValue;
    const targetProfile = typeof profile === 'string' ? profile : (ctrl.profileValue || '');
    const clipProfile = typeof ctrl.clipboard.profile === 'string' ? ctrl.clipboard.profile : (ctrl.profileValue || '');
    if (clipProfile !== targetProfile || ctrl.clipboard.volume !== targetVol) {
        return;
    }
    const affectedSet = new Set();
    for (const p of (Array.isArray(affectedPaths) ? affectedPaths : [affectedPaths])) {
        const clean = String(p ?? '').replace(/^\/+|\/+$/g, '');
        if (clean) {
            affectedSet.add(clean);
        }
    }
    if (affectedSet.size === 0) {
        return;
    }
    const isAffected = (clipPath) => {
        let cur = String(clipPath ?? '').replace(/^\/+|\/+$/g, '');
        while (cur) {
            if (affectedSet.has(cur)) {
                return true;
            }
            const slash = cur.lastIndexOf('/');
            cur = slash >= 0 ? cur.slice(0, slash) : '';
        }
        return false;
    };
    const remaining = ctrl.clipboard.paths.filter((clipPath) => !isAffected(clipPath));
    ctrl.clipboard = remaining.length > 0 ? { ...ctrl.clipboard, paths: remaining } : null;
    ctrl.syncSelectionUi(true);
}

export function renderClipboardBar(ctrl) {
    const count = ctrl.clipboard.paths.length;
    const isCut = ctrl.clipboard.mode === 'move';
    if (ctrl.hasClipboardCountTarget) {
        ctrl.clipboardCountTarget.textContent = typeof ctrl.formatNumber === 'function' ? ctrl.formatNumber(count) : String(count);
    }
    if (ctrl.hasClipboardLabelTarget) {
        const firstName = ctrl.clipboard.paths[0].split('/').pop() || ctrl.clipboard.paths[0];
        const actionText = ctrl.t(isCut ? 'messages.clipboard_cut' : 'messages.clipboard_copied', { count });
        ctrl.clipboardLabelTarget.textContent = count === 1 ? `${actionText} (${firstName})` : actionText;
        ctrl.clipboardLabelTarget.title = ctrl.clipboard.paths.join(', ');
    }
    if (ctrl.hasClipboardPasteBtnTarget) {
        const curDir = ctrl.pathValue || '';
        const clipProfile = typeof ctrl.clipboard.profile === 'string' ? ctrl.clipboard.profile : (ctrl.profileValue || '');
        const sameProfile = clipProfile === (ctrl.profileValue || '');
        const sameVol = ctrl.clipboard.volume === ctrl.volumeValue;
        const hasValidTarget = sameProfile && ctrl.clipboard.paths.some((p) => {
            if (!sameVol) {
                return true;
            }
            if (p === curDir || curDir.startsWith(`${p}/`)) {
                return false;
            }
            if (isCut) {
                const parent = p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
                if (parent === curDir) {
                    return false;
                }
            }
            return true;
        });
        ctrl.clipboardPasteBtnTarget.disabled = Boolean(ctrl.isPasting) || !hasValidTarget;
    }
}
