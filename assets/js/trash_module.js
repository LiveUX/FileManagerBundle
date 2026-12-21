/**
 * Lazy-loaded Trash UI & Actions module for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/trash_module.js')`.
 */

const CTRL = 'liveux--file-manager-bundle--browser';

export async function fetchTrash(ctrl, prefetched = null) {
    const usePrefetched = Boolean(
        prefetched
        && prefetched.promise
        && (!prefetched.controller || (ctrl.trashAbortController === prefetched.controller && !prefetched.controller.signal?.aborted)),
    );
    let controller;
    if (usePrefetched) {
        controller = prefetched.controller || new AbortController();
        ctrl.trashAbortController = controller;
    } else {
        if (ctrl.trashAbortController) {
            ctrl.trashAbortController.abort();
        }
        controller = new AbortController();
        ctrl.trashAbortController = controller;
    }
    ctrl.setLoading(true, 'trash');
    try {
        let res;
        if (usePrefetched) {
            res = await prefetched.promise;
        } else {
            const params = new URLSearchParams({
                profile: ctrl.profileValue,
                volume: ctrl.volumeValue,
                locale: ctrl.localeValue || '',
            });
            const trashUrl = ctrl._getApiUrl?.('trashUrlValue') ?? ctrl.trashUrlValue;
            if (!trashUrl || (typeof ctrl.isSafeHttpOrPathUrl === 'function' && !ctrl.isSafeHttpOrPathUrl(trashUrl))) {
                const msg = ctrl.t('errors.load_trash');
                renderTrashError(ctrl, msg);
                ctrl.showStatus(msg, 'danger');
                return;
            }
            const trashSep = trashUrl.includes('?') ? '&' : '?';
            res = await fetch(`${trashUrl}${trashSep}${params.toString()}`, {
                signal: controller.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
        }
        const rawData = await res.json().catch(() => ({}));
        const data = rawData && typeof rawData === 'object' && !Array.isArray(rawData) ? rawData : {};
        if (ctrl.isDisconnected || !ctrl.trashMode || controller.signal.aborted || ctrl.trashAbortController !== controller) {
            return;
        }
        if (!res.ok || !data.ok) {
            const msg = data.error || ctrl.t('errors.load_trash');
            renderTrashError(ctrl, msg);
            ctrl.showStatus(msg, 'danger');
            return;
        }
        renderTrash(ctrl, Array.isArray(data.entries) ? data.entries : []);
        if (data.quota) {
            ctrl.renderQuota(data.quota);
        }
    } catch (err) {
        if (err?.name !== 'AbortError' && !ctrl.isDisconnected && ctrl.trashMode && ctrl.trashAbortController === controller) {
            const msg = ctrl.t('errors.network');
            renderTrashError(ctrl, msg);
            ctrl.showStatus(msg, 'danger');
        }
    } finally {
        if (ctrl.trashAbortController === controller) {
            ctrl.trashAbortController = null;
            if (!ctrl.isDisconnected) {
                ctrl.setLoading(false, 'trash');
            }
        }
    }
}

const TRASH_PAGE_CHUNK = 100;

function renderTrashRowHtml(ctrl, e, canRestore, canPurge, restoreArrow, restoreLabel, purgeLabel) {
    const deletedDateLabel = typeof e.deletedAtTs === 'number' && e.deletedAtTs > 0
        ? ctrl.formatDate(e.deletedAtTs)
        : (typeof e.deletedAt === 'number' ? ctrl.formatDate(e.deletedAt) : (e.deletedAt || ''));
    const safeId = ctrl.escapeAttr(e.id);
    return `
        <div class="liveux-fm-list-row liveux-fm-row-between liveux-fm-row-wrap">
            <div class="liveux-fm-minw-0">
                <div class="liveux-fm-strong">${e.isFolder ? '📁' : '📄'} ${ctrl.escapeHtml(e.name)}</div>
                <div class="liveux-fm-muted liveux-fm-mono" style="font-size: 0.72rem;"><span dir="ltr">/${ctrl.escapeHtml(e.originalPath)}</span> • ${ctrl.escapeHtml(deletedDateLabel)}</div>
            </div>
            <div class="liveux-fm-row-sm">
                ${canRestore ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-outline-success liveux-fm-btn-xs" data-trash-id="${safeId}" data-fm-trash-action="restore">${restoreArrow} ${restoreLabel}</button>` : ''}
                ${canPurge ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-outline-danger liveux-fm-btn-xs" data-trash-id="${safeId}" data-fm-trash-action="purge">${purgeLabel}</button>` : ''}
            </div>
        </div>`;
}

function renderTrashError(ctrl, message) {
    if (!ctrl.hasContentAreaTarget) {
        return;
    }
    ctrl.ensureDelegatedSurfaceListeners?.();
    ctrl.cancelPendingImages?.(ctrl.contentAreaTarget);
    ctrl._cardDomByPath?.clear?.();
    ctrl._lastTrashEntries = [];
    ctrl._trashVisibleLimit = 0;
    ctrl._lastPagerSig = null;
    if (ctrl.hasTotalCountTarget) {
        ctrl.totalCountTarget.textContent = ctrl.formatNumber(0);
    }
    const hadFocusInside = typeof document !== 'undefined'
        && Boolean(document.activeElement && ctrl.contentAreaTarget.contains?.(document.activeElement));
    const backArrow = ctrl.isRtl() ? '→' : '←';
    ctrl.contentAreaTarget.innerHTML = `
        <div class="liveux-fm-stack">
            <div class="liveux-fm-row-between liveux-fm-row-wrap" style="padding: 8px 12px; background: var(--liveux-fm-surface-muted); border-radius: var(--liveux-fm-radius-md); border: 1px solid var(--liveux-fm-border);">
                <div class="liveux-fm-row-sm"><button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-action="${CTRL}#toggleTrash">${backArrow} ${ctrl.escapeHtml(ctrl.t('trash.back'))}</button></div>
            </div>
            <div class="liveux-fm-empty" role="alert">${ctrl.escapeHtml(message)}</div>
        </div>
    `;
    if (hadFocusInside) {
        const backBtn = ctrl.contentAreaTarget.querySelector?.('[data-action*="#toggleTrash"]');
        if (backBtn) {
            backBtn.focus?.({ preventScroll: true });
        } else {
            ctrl.restoreRootFocus?.();
        }
    }
}

export function renderTrash(ctrl, entries, visibleLimit = TRASH_PAGE_CHUNK) {
    if (!ctrl.hasContentAreaTarget) {
        return;
    }
    ctrl.ensureDelegatedSurfaceListeners?.();
    const prevEntries = ctrl._lastTrashEntries;
    const prevLimit = Number(ctrl._trashVisibleLimit || 0);
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    const canRestore = caps.trashRestore !== false;
    const canPurge = caps.trashPurge !== false;
    const restoreArrow = ctrl.isRtl() ? '↪' : '↩';
    const restoreLabel = ctrl.escapeHtml(ctrl.t('actions.restore'));
    const purgeLabel = ctrl.escapeHtml(ctrl.t('actions.delete_permanent'));

    // Incremental chunk append when clicking "+N" on an already-rendered trash list
    const existingList = (prevEntries === entries && prevLimit > 0 && visibleLimit > prevLimit && typeof document !== 'undefined')
        ? ctrl.contentAreaTarget.querySelector?.('[data-fm-trash-list]')
        : null;
    if (existingList && typeof document.createElement === 'function') {
        const nextSlice = entries.slice(prevLimit, visibleLimit);
        ctrl._trashVisibleLimit = Math.min(entries.length, visibleLimit);
        let firstNewRow = null;
        if (nextSlice.length > 0) {
            const tpl = document.createElement('template');
            tpl.innerHTML = nextSlice.map((e) => renderTrashRowHtml(ctrl, e, canRestore, canPurge, restoreArrow, restoreLabel, purgeLabel)).join('');
            firstNewRow = tpl.content.firstElementChild || null;
            existingList.appendChild(tpl.content);
        }
        const remaining = entries.length - ctrl._trashVisibleLimit;
        const moreWrap = ctrl.contentAreaTarget.querySelector?.('[data-fm-trash-more-wrap]');
        if (moreWrap) {
            if (remaining > 0) {
                const moreBtn = moreWrap.querySelector?.('[data-fm-trash-action="more"]');
                if (moreBtn) {
                    const fmtRem = ctrl.formatNumber(remaining);
                    moreBtn.textContent = `+${fmtRem}`;
                    moreBtn.setAttribute?.('aria-label', `${ctrl.t('actions.more')} (+${fmtRem})`);
                }
            } else {
                const hadFocusInMore = typeof document !== 'undefined'
                    && Boolean(document.activeElement && moreWrap.contains?.(document.activeElement));
                moreWrap.remove();
                if (hadFocusInMore) {
                    const fallbackTarget = firstNewRow?.querySelector?.('button:not([disabled])')
                        || ctrl.contentAreaTarget.querySelector?.('[data-action*="#toggleTrash"]');
                    if (fallbackTarget) {
                        fallbackTarget.focus?.({ preventScroll: true });
                    } else {
                        ctrl.restoreRootFocus?.();
                    }
                }
            }
        }
        return;
    }

    ctrl.cancelPendingImages?.(ctrl.contentAreaTarget);
    ctrl._cardDomByPath?.clear?.();
    ctrl._lastTrashEntries = entries;
    ctrl._trashVisibleLimit = Math.min(entries.length, visibleLimit);
    ctrl._lastPagerSig = null;
    if (ctrl.hasTotalCountTarget) {
        ctrl.totalCountTarget.textContent = ctrl.formatNumber(entries.length);
    }
    const formattedTotal = ctrl.escapeHtml(ctrl.formatNumber(entries.length));

    const hadFocusInside = typeof document !== 'undefined'
        && Boolean(document.activeElement && ctrl.contentAreaTarget.contains?.(document.activeElement));

    const header = `<div class="liveux-fm-row-between liveux-fm-row-wrap" style="margin-bottom: 12px;">
        <h2 style="margin: 0; font-size: 0.9rem; font-weight: 600; color: var(--liveux-fm-danger);">${ctrl.escapeHtml(ctrl.t('trash.title'))} (<span dir="ltr">${formattedTotal}</span>)</h2>
        <div class="liveux-fm-row liveux-fm-row-wrap">
            <button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-action="${CTRL}#toggleTrash">${ctrl.isRtl() ? '→' : '←'} ${ctrl.escapeHtml(ctrl.t('trash.back'))}</button>
            ${entries.length > 0 && canPurge ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-danger liveux-fm-btn-xs" data-action="${CTRL}#emptyTrash">${ctrl.escapeHtml(ctrl.t('actions.empty_trash'))}</button>` : ''}
        </div>
    </div>`;

    if (entries.length === 0) {
        ctrl.contentAreaTarget.innerHTML = `${header}<div class="liveux-fm-empty">${ctrl.escapeHtml(ctrl.t('trash.empty'))}</div>`;
    } else {
        const slice = entries.length > visibleLimit ? entries.slice(0, visibleLimit) : entries;
        const rows = slice.map((e) => renderTrashRowHtml(ctrl, e, canRestore, canPurge, restoreArrow, restoreLabel, purgeLabel)).join('');

        const remaining = entries.length - slice.length;
        const moreBtn = remaining > 0
            ? `<div data-fm-trash-more-wrap style="text-align:center;margin-top:12px;"><button type="button" class="liveux-fm-btn liveux-fm-btn-xs" aria-label="${ctrl.escapeAttr(`${ctrl.t('actions.more')} (+${ctrl.formatNumber(remaining)})`)}" data-fm-trash-action="more">+${ctrl.escapeHtml(ctrl.formatNumber(remaining))}</button></div>`
            : '';

        ctrl.contentAreaTarget.innerHTML = `${header}<div class="liveux-fm-list" data-fm-trash-list>${rows}</div>${moreBtn}`;
    }

    if (hadFocusInside) {
        const backBtn = ctrl.contentAreaTarget.querySelector?.('[data-action*="#toggleTrash"]');
        if (backBtn) {
            backBtn.focus?.({ preventScroll: true });
        } else {
            ctrl.restoreRootFocus?.();
        }
    }
}

export async function restoreTrash(ctrl, eventOrPayload) {
    const btn = eventOrPayload?.currentTarget || null;
    if (btn?.disabled) {
        return;
    }
    const trashId = eventOrPayload?.trashId || btn?.dataset?.trashId || '';
    if (!trashId) {
        return;
    }
    const sourceVolume = typeof eventOrPayload?.sourceVolume === 'string' ? eventOrPayload.sourceVolume : (ctrl.volumeValue || '');
    const sourceProfile = typeof eventOrPayload?.sourceProfile === 'string' ? eventOrPayload.sourceProfile : (ctrl.profileValue || '');
    if (btn) {
        btn.disabled = true;
    }
    try {
        if (await ctrl.callAction('restoreTrash', { trashId, profile: sourceProfile, volume: sourceVolume })) {
            if (ctrl.isDisconnected || (ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            ctrl.invalidateClientCaches();
            if (ctrl.volumeValue === sourceVolume) {
                if (ctrl.trashMode) {
                    await Promise.all([fetchTrash(ctrl), ctrl.refreshFullTree(true)]);
                } else {
                    await ctrl.refreshDirectoryAndTree({ allowFallback: true });
                }
            }
        }
    } finally {
        if (btn && btn.isConnected) {
            btn.disabled = false;
        }
    }
}

export async function purgeTrash(ctrl, eventOrPayload) {
    const trashId = eventOrPayload?.trashId || eventOrPayload?.currentTarget?.dataset?.trashId || '';
    if (!trashId) {
        return;
    }
    const sourceVolume = typeof eventOrPayload?.sourceVolume === 'string' ? eventOrPayload.sourceVolume : (ctrl.volumeValue || '');
    const sourceProfile = typeof eventOrPayload?.sourceProfile === 'string' ? eventOrPayload.sourceProfile : (ctrl.profileValue || '');
    const token = (ctrl._modalOpenToken = (ctrl._modalOpenToken || 0) + 1);
    const startNav = ctrl.navToken || 0;
    await ctrl.ensureOverlayCssLoaded?.();
    if (ctrl.isDisconnected || !ctrl.trashMode || token !== ctrl._modalOpenToken || (ctrl.navToken || 0) !== startNav || ctrl.volumeValue !== sourceVolume || ctrl.profileValue !== sourceProfile) {
        return;
    }
    ctrl.openModal(ctrl.t('trash.confirm_purge_title'), `
        <div class="liveux-fm-modal-body">
            <p class="liveux-fm-text-sm" style="margin: 0;">${ctrl.escapeHtml(ctrl.t('trash.confirm_purge_message'))}</p>
        </div>
        <div class="liveux-fm-modal-footer">
            <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
            <button type="button" class="liveux-fm-btn liveux-fm-btn-danger" style="padding: 5px 14px;" data-fm-confirm-purge>${ctrl.escapeHtml(ctrl.t('actions.delete_permanent'))}</button>
        </div>
    `);
    if (!ctrl.hasModalBodyTarget) {
        return;
    }
    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
    ctrl.modalBodyTarget.querySelector('[data-fm-confirm-purge]')?.addEventListener('click', async () => {
        ctrl.closeModal();
        if (await ctrl.callAction('purgeTrash', { trashId, profile: sourceProfile, volume: sourceVolume })) {
            // Purging from Trash does not modify live directories or sidebar folder trees.
            if (!ctrl.isDisconnected && ctrl.trashMode && ctrl.volumeValue === sourceVolume && ctrl.profileValue === sourceProfile) {
                await fetchTrash(ctrl);
            }
        }
    });
}

export async function emptyTrash(ctrl, eventOrPayload = null) {
    const sourceVolume = typeof eventOrPayload?.sourceVolume === 'string' ? eventOrPayload.sourceVolume : (ctrl.volumeValue || '');
    const sourceProfile = typeof eventOrPayload?.sourceProfile === 'string' ? eventOrPayload.sourceProfile : (ctrl.profileValue || '');
    const token = (ctrl._modalOpenToken = (ctrl._modalOpenToken || 0) + 1);
    const startNav = ctrl.navToken || 0;
    await ctrl.ensureOverlayCssLoaded?.();
    if (ctrl.isDisconnected || !ctrl.trashMode || token !== ctrl._modalOpenToken || (ctrl.navToken || 0) !== startNav || ctrl.volumeValue !== sourceVolume || ctrl.profileValue !== sourceProfile) {
        return;
    }
    ctrl.openModal(ctrl.t('trash.confirm_empty_title'), `
        <div class="liveux-fm-modal-body">
            <p class="liveux-fm-text-sm" style="margin: 0;">${ctrl.escapeHtml(ctrl.t('trash.confirm_empty_message'))}</p>
        </div>
        <div class="liveux-fm-modal-footer">
            <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
            <button type="button" class="liveux-fm-btn liveux-fm-btn-danger" style="padding: 5px 14px;" data-fm-confirm-empty>${ctrl.escapeHtml(ctrl.t('actions.empty_trash'))}</button>
        </div>
    `);
    if (!ctrl.hasModalBodyTarget) {
        return;
    }
    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
    ctrl.modalBodyTarget.querySelector('[data-fm-confirm-empty]')?.addEventListener('click', async () => {
        ctrl.closeModal();
        if (await ctrl.callAction('emptyTrash', { profile: sourceProfile, volume: sourceVolume })) {
            // Emptying Trash does not modify live directories or sidebar folder trees.
            if (!ctrl.isDisconnected && ctrl.trashMode && ctrl.volumeValue === sourceVolume && ctrl.profileValue === sourceProfile) {
                await fetchTrash(ctrl);
            }
        }
    });
}

export async function enterTrashMode(ctrl, prefetched = null) {
    ctrl.cancelSearchTimers?.();
    ctrl.cancelRecursiveSearch?.();
    if (ctrl.abortController) {
        ctrl.abortController.abort();
        ctrl.abortController = null;
        ctrl._activeDirFetchKey = null;
    }
    ctrl._treeLoadToken = (ctrl._treeLoadToken || 0) + 1;
    ctrl._activeTreeVol = null;
    if (ctrl.treeAbortController) {
        ctrl.treeAbortController.abort();
        ctrl.treeAbortController = null;
    }
    if (!ctrl.isDisconnected) {
        ctrl.setLoading?.(false, 'dir');
    }
    ctrl.navToken = (ctrl.navToken || 0) + 1;
    ctrl.dirRequestToken = (ctrl.dirRequestToken || 0) + 1;
    let rolledBackNav = false;
    if (ctrl.navRollbackBase) {
        rolledBackNav = true;
        const rb = ctrl.navRollbackBase;
        ctrl.navRollbackBase = null;
        ctrl.volumeValue = rb.volume;
        ctrl.volumeLabelValue = rb.volumeLabel;
        ctrl.pathValue = rb.path;
        if (rb.page !== undefined) {
            ctrl.pageValue = rb.page;
        }
        if (rb.clearedSearch) {
            ctrl.searchQuery = rb.searchQuery || '';
            ctrl.rawSearchQuery = rb.rawSearchQuery || '';
            if (ctrl.hasSearchInputTarget && ctrl.searchInputTarget) {
                ctrl.searchInputTarget.value = ctrl.rawSearchQuery;
            }
        }
        if (Array.isArray(rb.history)) {
            ctrl.history = rb.history.slice();
            ctrl.historyIndex = rb.historyIndex;
        }
        if (ctrl.hasVolumeSelectTarget && ctrl.volumeSelectTarget) {
            ctrl.volumeSelectTarget.value = rb.volume;
        }
    }
    if (prefetched && typeof prefetched.volume === 'string' && prefetched.volume !== ctrl.volumeValue) {
        if (prefetched.controller && ctrl.trashAbortController === prefetched.controller) {
            ctrl.trashAbortController = null;
        }
        try {
            prefetched.controller?.abort?.();
        } catch (_) { }
        prefetched = null;
    }
    ctrl.trashMode = true;
    ctrl._lastPagerSig = null;
    ctrl.syncTrashUi();
    if (rolledBackNav) {
        ctrl.renderSidebarTree?.(false);
    }
    if ((ctrl.selectedMap && ctrl.selectedMap.size > 0) || (ctrl._prevSelectedPaths && ctrl._prevSelectedPaths.size > 0)) {
        ctrl.clearSelection();
    }
    ctrl.syncNavButtons();
    if (ctrl.hasPaginationBarTarget) {
        ctrl.paginationBarTarget.classList.add('liveux-fm-hidden');
    }
    await fetchTrash(ctrl, prefetched);
}

export async function exitTrashAndRestoreView(ctrl) {
    ctrl._pendingTrashEnter = false;
    const startTrashToken = (ctrl._trashToggleToken = (ctrl._trashToggleToken || 0) + 1);
    const startFilterToken = ctrl._filterActionToken || 0;
    const startNavToken = ctrl.navToken;
    const isStale = () => (
        ctrl.isDisconnected
        || ctrl.trashMode
        || ctrl._pendingTrashEnter
        || ctrl.navToken !== startNavToken
        || ctrl._trashToggleToken !== startTrashToken
        || (ctrl._filterActionToken || 0) !== startFilterToken
    );
    ctrl.trashMode = false;
    ctrl._lastPagerSig = null;
    ctrl.syncTrashUi();
    if (ctrl.trashAbortController) {
        ctrl.trashAbortController.abort();
        ctrl.trashAbortController = null;
        if (!ctrl.isDisconnected) {
            ctrl.setLoading?.(false, 'trash');
        }
    }
    const key = ctrl.cacheKey(ctrl.volumeValue, ctrl.pathValue);
    const dirMissed = Boolean(ctrl.dirCache && !ctrl.dirCache.has(key) && ctrl.listUrlValue);
    const treeMissed = Boolean(ctrl.treeCache && !ctrl.treeCache.has(ctrl.volumeValue));
    if (dirMissed) {
        const ok = typeof ctrl.refreshDirectoryAndTree === 'function'
            ? await ctrl.refreshDirectoryAndTree({ allowFallback: true, includeTree: treeMissed })
            : await ctrl.fetchDirectory(ctrl.volumeValue, ctrl.pathValue, false, false, true);
        if (isStale() || ok === true || ok === null) {
            return;
        }
    } else if (treeMissed && (ctrl._getApiUrl?.('treeUrlValue') ?? ctrl.treeUrlValue)) {
        await ctrl.refreshFullTree(true);
        if (isStale()) {
            return;
        }
    }
    const driftTargetPage = typeof ctrl._getServerPageMetaDriftTarget === 'function'
        ? ctrl._getServerPageMetaDriftTarget(key)
        : (() => {
            const meta = ctrl.dirMeta?.get(key);
            if (!meta?.serverPaginated || (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.())) {
                return null;
            }
            const filterOrSortDrift = (meta.typeFilter || 'all') !== (ctrl.typeFilterValue || 'all')
                || (meta.search || '') !== (ctrl.rawSearchQuery || ctrl.searchQuery || '')
                || (meta.sortBy || 'name') !== (ctrl.sortByValue || 'name')
                || (meta.sortDir || 'asc') !== (ctrl.sortDirValue || 'asc')
                || Number(meta.perPage || 24) !== Number(ctrl.perPageValue || 24);
            if (filterOrSortDrift) {
                return 1;
            }

            return Number(meta.page || 1) !== Number(ctrl.pageValue || 1) ? Number(ctrl.pageValue || 1) : null;
        })();
    if (driftTargetPage !== null && typeof ctrl.fetchServerPage === 'function') {
        ctrl.pageValue = driftTargetPage;
        const pageOk = await ctrl.fetchServerPage(driftTargetPage);
        if (isStale() || pageOk !== false) {
            return;
        }
    }
    ctrl.applyClientView();
    if (
        ctrl.recursiveSearch
        && ctrl.isRecursiveQueryReady?.()
        && ctrl.recursiveItems === null
        && !ctrl.searchAbortController
        && typeof ctrl.fetchRecursiveSearch === 'function'
    ) {
        await ctrl.fetchRecursiveSearch();
    }
}
