/**
 * Lazy-loaded sidebar tree refresh, expand/collapse & sessionStorage SWR helpers for BrowserController.
 * Loaded on demand when refreshing the full folder tree, persisting multi-volume SWR trees,
 * or clicking Expand All / Collapse All.
 */

export async function refreshFullTree(ctrl, force = false, serverRefresh = false, allowHidden = false, expectedVol = null, loadToken = null, allowOtherVolume = false, isBgToken = false) {
    const requestedVol = expectedVol ?? ctrl.volumeValue;
    const tokenMatches = loadToken === null || (
        isBgToken
            ? ctrl._bgTreeLoadTokens?.get?.(requestedVol) === loadToken
            : ctrl._treeLoadToken === loadToken
    );
    if (
        ctrl.isDisconnected
        || !tokenMatches
        || (!allowOtherVolume && ctrl.volumeValue !== requestedVol)
    ) {
        return;
    }
    if (!allowHidden && (ctrl.showTreeValue === false || ctrl.hasSidebarTarget === false)) {
        if (force || serverRefresh) {
            ctrl.treeCache.delete(requestedVol);
        }
        return;
    }
    if (!force && !serverRefresh && ctrl.treeCache.has(requestedVol)) {
        if (ctrl.volumeValue === requestedVol) {
            ctrl.renderSidebarTree();
        }
        return;
    }
    const treeUrl = ctrl._getApiUrl?.('treeUrlValue') ?? ctrl.treeUrlValue;
    if (!treeUrl) {
        return;
    }
    const isBackgroundOtherVolume = isBgToken || (allowOtherVolume && requestedVol !== ctrl.volumeValue);
    const controller = new AbortController();
    let bgCleanupKey = null;
    if (isBackgroundOtherVolume) {
        const bgControllers = ctrl._bgTreeAbortControllers instanceof Map
            ? ctrl._bgTreeAbortControllers
            : (ctrl._bgTreeAbortControllers = new Map());
        const prevBg = bgControllers.get(requestedVol);
        if (prevBg) {
            try { prevBg.abort(); } catch (_) { }
        }
        bgControllers.set(requestedVol, controller);
        const seq = (ctrl._bgTreeSeq = (ctrl._bgTreeSeq || 0) + 1);
        bgCleanupKey = `bgTree:${requestedVol}:${seq}`;
        ctrl._registerDisconnectCleanup?.(bgCleanupKey, () => {
            try { controller.abort(); } catch (_) { }
        });
    } else {
        if (ctrl.treeAbortController) {
            ctrl.treeAbortController.abort();
        }
        ctrl.treeAbortController = controller;
        ctrl._activeTreeVol = requestedVol;
    }
    const requestedProfile = ctrl.profileValue || '';
    try {
        const params = new URLSearchParams({
            profile: requestedProfile,
            volume: requestedVol,
            locale: ctrl.localeValue || '',
            full: '1',
        });
        if (serverRefresh) {
            params.set('refresh', '1');
        }
        const treeHeaders = { 'X-Requested-With': 'XMLHttpRequest' };
        const cachedTreeEtag = !serverRefresh && ctrl.treeCache.has(requestedVol) ? ctrl.treeEtags?.get(requestedVol) : null;
        if (cachedTreeEtag) {
            treeHeaders['If-None-Match'] = cachedTreeEtag;
        }
        const treeSep = treeUrl.includes('?') ? '&' : '?';
        const res = await fetch(`${treeUrl}${treeSep}${params.toString()}`, {
            signal: controller.signal,
            headers: treeHeaders,
        });
        const isCurrentTreeCtrl = isBackgroundOtherVolume
            ? ctrl._bgTreeAbortControllers?.get?.(requestedVol) === controller
            : ctrl.treeAbortController === controller;
        if (res.status === 304) {
            if (ctrl.isDisconnected || controller.signal.aborted || !isCurrentTreeCtrl || (ctrl.profileValue || '') !== requestedProfile || (!allowOtherVolume && ctrl.volumeValue !== requestedVol)) {
                return;
            }
            if (ctrl.treeCache.has(requestedVol)) {
                if (ctrl.volumeValue === requestedVol) {
                    ctrl.renderSidebarTree();
                }
                return;
            }
            ctrl.treeEtags?.delete?.(requestedVol);
            if (isBackgroundOtherVolume) {
                if (ctrl._bgTreeAbortControllers?.get?.(requestedVol) === controller) {
                    ctrl._bgTreeAbortControllers.delete(requestedVol);
                }
            } else {
                ctrl.treeAbortController = null;
                ctrl._activeTreeVol = null;
            }
            if (!serverRefresh) {
                return refreshFullTree(ctrl, true, true, allowHidden, requestedVol, loadToken, allowOtherVolume, isBgToken);
            }
            return;
        }
        const rawData = await res.json().catch(() => ({}));
        const data = rawData && typeof rawData === 'object' && !Array.isArray(rawData) ? rawData : {};
        if (ctrl.isDisconnected || controller.signal.aborted || !isCurrentTreeCtrl || (ctrl.profileValue || '') !== requestedProfile || (!allowOtherVolume && ctrl.volumeValue !== requestedVol)) {
            return;
        }
        if (res.ok && data.ok) {
            const nextEtag = res.headers?.get?.('ETag');
            if (nextEtag && ctrl.treeEtags) {
                ctrl.treeEtags.set(requestedVol, nextEtag);
            } else {
                ctrl.treeEtags?.delete?.(requestedVol);
            }
            ctrl.treeCache.set(requestedVol, ctrl.normalizeTreeFolders(data.folders));
            ctrl._invalidateHydratedSnapshot?.(requestedVol, null, true);
            persistSessionTree(ctrl, requestedVol, data.folders, nextEtag || '');
            if (ctrl.volumeValue === requestedVol) {
                ctrl.renderSidebarTree();
            }
        }
    } catch (_) {
    } finally {
        if (bgCleanupKey) {
            ctrl._disconnectCleanups?.delete?.(bgCleanupKey);
            if (ctrl._bgTreeAbortControllers?.get?.(requestedVol) === controller) {
                ctrl._bgTreeAbortControllers.delete(requestedVol);
                if (loadToken !== null && ctrl._bgTreeLoadTokens?.get?.(requestedVol) === loadToken) {
                    ctrl._bgTreeLoadTokens.delete(requestedVol);
                }
            }
        } else if (ctrl.treeAbortController === controller) {
            ctrl.treeAbortController = null;
            ctrl._activeTreeVol = null;
        }
    }
}

export function persistSessionTree(ctrl, volume, folders, etag = '') {
    if (!ctrl.profileValue || !volume || !Array.isArray(folders)) {
        return;
    }
    try {
        if (typeof sessionStorage === 'undefined') {
            return;
        }
    } catch (_) {
        return;
    }
    if (typeof ctrl.getAvailableVolumeNames === 'function' && ctrl.getAvailableVolumeNames().size <= 1) {
        return;
    }
    const profileKey = ctrl.profileValue;
    const writeNow = () => {
        if (ctrl.isDisconnected) {
            return;
        }
        try {
            const compactFolders = folders.map((f) => {
                const path = typeof f === 'string' ? f : String(f?.path ?? '');
                if (typeof f === 'string' || (!f?.color && !f?.icon && !f?.pinned && typeof f?.itemCount !== 'number')) {
                    return path;
                }
                const row = { path };
                if (f.color) { row.color = f.color; }
                if (f.icon) { row.icon = f.icon; }
                if (f.pinned) { row.pinned = true; }
                if (typeof f.itemCount === 'number') { row.itemCount = f.itemCount; }
                return row;
            });
            const payload = JSON.stringify({ ts: Date.now(), etag: etag || '', folders: compactFolders });
            if (payload.length <= 150000) {
                sessionStorage.setItem(`liveux_fm_swr_tree:${profileKey}:${volume}`, payload);
            }
        } catch (_) {}
    };
    if (!ctrl._sessionTreePersistTimers) {
        ctrl._sessionTreePersistTimers = new Map();
    }
    const prev = ctrl._sessionTreePersistTimers.get(volume);
    if (prev) {
        if (prev.type === 'idle' && typeof cancelIdleCallback === 'function') {
            cancelIdleCallback(prev.id);
        } else {
            clearTimeout(prev.id);
        }
        ctrl._sessionTreePersistTimers.delete(volume);
    }
    if (typeof requestIdleCallback === 'function') {
        const id = requestIdleCallback(() => {
            ctrl._sessionTreePersistTimers?.delete(volume);
            writeNow();
        }, { timeout: 1000 });
        ctrl._sessionTreePersistTimers.set(volume, { type: 'idle', id });
    } else if (typeof setTimeout === 'function') {
        const id = setTimeout(() => {
            ctrl._sessionTreePersistTimers?.delete(volume);
            writeNow();
        }, 0);
        id?.unref?.();
        ctrl._sessionTreePersistTimers.set(volume, { type: 'timeout', id });
    } else {
        writeNow();
    }
}

export function renderPinnedFolders(ctrl, allFolders) {
    if (!ctrl.hasPinnedFoldersTarget) {
        return;
    }
    const pinned = Array.isArray(allFolders) ? allFolders.filter((f) => Boolean(f.pinned)) : [];
    if (pinned.length === 0) {
        ctrl.pinnedFoldersTarget.classList.add('liveux-fm-hidden');
        ctrl.pinnedFoldersTarget.innerHTML = '';
        ctrl._activePinnedRow = null;
        return;
    }

    const safeVol = ctrl.escapeAttr(ctrl.volumeValue);
    const rows = pinned.map((f) => {
        const safePath = ctrl.escapeAttr(f.path);
        const safeName = ctrl.escapeHtml(f.name);
        const safeNameAttr = ctrl.escapeAttr(f.name);
        const activeClass = !ctrl.trashMode && ctrl.pathValue === f.path ? 'is-active' : '';
        const folderSvg = ctrl.renderFolderSvg(14, f.color, false, f.icon || null);
        return `<div class="liveux-fm-tree-row ${activeClass}"
                     role="treeitem"
                     aria-selected="${activeClass !== '' ? 'true' : 'false'}"
                     tabindex="0"
                     title="/${safePath}"
                     data-tree-node="1"
                     data-ctx-kind="folder"
                     data-folder-path="${safePath}"
                     data-path="${safePath}"
                     data-name="${safeNameAttr}"
                     data-color="${ctrl.escapeAttr(f.color || '')}"
                     data-icon="${ctrl.escapeAttr(f.icon || '')}"
                     data-pinned="1"
                     data-volume="${safeVol}">
            ${folderSvg}
            <span class="liveux-fm-truncate liveux-fm-grow">${safeName}</span>
            ${ctrl.renderFolderCountHtml(f.itemCount, 'tree')}
        </div>`;
    }).join('');

    ctrl._activePinnedRow = null;
    ctrl.ensureOverlayCssLoaded?.();
    ctrl.pinnedFoldersTarget.classList.remove('liveux-fm-hidden');
    ctrl.pinnedFoldersTarget.innerHTML = `
        <div class="liveux-fm-section-label liveux-fm-pinned-label" role="presentation">⭐ ${ctrl.escapeHtml(ctrl.t('sidebar.pinned'))}</div>
        ${rows}
    `;
    if (!ctrl.trashMode) {
        ctrl._activePinnedRow = ctrl.findTreeNodeRow(ctrl.pinnedFoldersTarget, ctrl.volumeValue || '', ctrl.pathValue || '');
    }
}

export function expandAllTree(ctrl) {
    const folders = ctrl.treeCache.get(ctrl.volumeValue) || [];
    // Cap synchronous DOM expansion on massive trees (>400 folders) to first 2 levels + 400 nodes to prevent main-thread freeze.
    const cap = folders.length > 400 ? 400 : folders.length;
    let added = 0;
    for (let i = 0; i < folders.length && added < cap; i += 1) {
        const f = folders[i];
        if (folders.length > 400 && (f.path.split('/').length > 2)) {
            continue;
        }
        ctrl.expandedFolders.add(`${ctrl.volumeValue}::${f.path}`);
        added += 1;
    }
    ctrl.renderSidebarTree(false);
}

export function collapseAllTree(ctrl) {
    const prefix = `${ctrl.volumeValue}::`;
    for (const key of ctrl.expandedFolders) {
        if (key.startsWith(prefix)) {
            ctrl.expandedFolders.delete(key);
        }
    }
    ctrl.renderSidebarTree(false);
}
