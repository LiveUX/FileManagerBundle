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
            res = await fetch(`${trashUrl}?${params.toString()}`, {
                signal: controller.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
        }
        const data = await res.json().catch(() => ({}));
        if (ctrl.isDisconnected || !ctrl.trashMode || controller.signal.aborted || ctrl.trashAbortController !== controller) {
            return;
        }
        if (!res.ok || !data.ok) {
            ctrl.showStatus(data.error || ctrl.t('errors.load_trash'), 'danger');
            return;
        }
        renderTrash(ctrl, data.entries || []);
        if (data.quota) {
            ctrl.renderQuota(data.quota);
        }
    } catch (err) {
        if (err?.name !== 'AbortError' && !ctrl.isDisconnected && ctrl.trashMode && ctrl.trashAbortController === controller) {
            ctrl.showStatus(ctrl.t('errors.network'), 'danger');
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
        if (nextSlice.length > 0) {
            const tpl = document.createElement('template');
            tpl.innerHTML = nextSlice.map((e) => renderTrashRowHtml(ctrl, e, canRestore, canPurge, restoreArrow, restoreLabel, purgeLabel)).join('');
            existingList.appendChild(tpl.content);
        }
        const remaining = entries.length - ctrl._trashVisibleLimit;
        const moreWrap = ctrl.contentAreaTarget.querySelector?.('[data-fm-trash-more-wrap]');
        if (moreWrap) {
            if (remaining > 0) {
                const moreBtn = moreWrap.querySelector?.('[data-fm-trash-action="more"]');
                if (moreBtn) {
                    moreBtn.textContent = `+${ctrl.formatNumber(remaining)}`;
                }
            } else {
                moreWrap.remove();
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

    const header = `<div class="liveux-fm-row-between liveux-fm-row-wrap" style="margin-bottom: 12px;">
        <h2 style="margin: 0; font-size: 0.9rem; font-weight: 600; color: var(--liveux-fm-danger);">${ctrl.escapeHtml(ctrl.t('trash.title'))} (<span dir="ltr">${formattedTotal}</span>)</h2>
        <div class="liveux-fm-row liveux-fm-row-wrap">
            <button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-action="${CTRL}#toggleTrash">${ctrl.isRtl() ? '→' : '←'} ${ctrl.escapeHtml(ctrl.t('trash.back'))}</button>
            ${entries.length > 0 && canPurge ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-danger liveux-fm-btn-xs" data-action="${CTRL}#emptyTrash">${ctrl.escapeHtml(ctrl.t('actions.empty_trash'))}</button>` : ''}
        </div>
    </div>`;

    if (entries.length === 0) {
        ctrl.contentAreaTarget.innerHTML = `${header}<div class="liveux-fm-empty">${ctrl.escapeHtml(ctrl.t('trash.empty'))}</div>`;
        return;
    }

    const slice = entries.length > visibleLimit ? entries.slice(0, visibleLimit) : entries;
    const rows = slice.map((e) => renderTrashRowHtml(ctrl, e, canRestore, canPurge, restoreArrow, restoreLabel, purgeLabel)).join('');

    const remaining = entries.length - slice.length;
    const moreBtn = remaining > 0
        ? `<div data-fm-trash-more-wrap style="text-align:center;margin-top:12px;"><button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-fm-trash-action="more">+${ctrl.escapeHtml(ctrl.formatNumber(remaining))}</button></div>`
        : '';

    ctrl.contentAreaTarget.innerHTML = `${header}<div class="liveux-fm-list" data-fm-trash-list>${rows}</div>${moreBtn}`;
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
    if (btn) {
        btn.disabled = true;
    }
    try {
        if (await ctrl.callAction('restoreTrash', { trashId })) {
            ctrl.invalidateClientCaches();
            if (!ctrl.isDisconnected && ctrl.trashMode) {
                await Promise.all([fetchTrash(ctrl), ctrl.refreshFullTree(true)]);
            } else if (!ctrl.isDisconnected) {
                await ctrl.refreshDirectoryAndTree({ allowFallback: true });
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
    const token = (ctrl._modalOpenToken = (ctrl._modalOpenToken || 0) + 1);
    const startNav = ctrl.navToken || 0;
    await ctrl.ensureOverlayCssLoaded?.();
    if (ctrl.isDisconnected || !ctrl.trashMode || token !== ctrl._modalOpenToken || (ctrl.navToken || 0) !== startNav) {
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
        if (await ctrl.callAction('purgeTrash', { trashId })) {
            // Purging from Trash does not modify live directories or sidebar folder trees.
            if (!ctrl.isDisconnected && ctrl.trashMode) {
                await fetchTrash(ctrl);
            }
        }
    });
}

export async function emptyTrash(ctrl) {
    const token = (ctrl._modalOpenToken = (ctrl._modalOpenToken || 0) + 1);
    const startNav = ctrl.navToken || 0;
    await ctrl.ensureOverlayCssLoaded?.();
    if (ctrl.isDisconnected || !ctrl.trashMode || token !== ctrl._modalOpenToken || (ctrl.navToken || 0) !== startNav) {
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
        if (await ctrl.callAction('emptyTrash')) {
            // Emptying Trash does not modify live directories or sidebar folder trees.
            if (!ctrl.isDisconnected && ctrl.trashMode) {
                await fetchTrash(ctrl);
            }
        }
    });
}

export async function enterTrashMode(ctrl, prefetched = null) {
    if (ctrl.abortController) {
        ctrl.abortController.abort();
        ctrl.abortController = null;
        if (!ctrl.isDisconnected) {
            ctrl.setLoading?.(false, 'dir');
        }
    }
    ctrl.navToken = (ctrl.navToken || 0) + 1;
    ctrl.dirRequestToken = (ctrl.dirRequestToken || 0) + 1;
    ctrl.navRollbackBase = null;
    ctrl.trashMode = true;
    ctrl._lastPagerSig = null;
    ctrl.syncTrashUi();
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
    ctrl._trashToggleToken = (ctrl._trashToggleToken || 0) + 1;
    const startNavToken = ctrl.navToken;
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
        if (ctrl.isDisconnected || ctrl.trashMode || ctrl.navToken !== startNavToken || ok === true) {
            return;
        }
    } else if (treeMissed && (ctrl._getApiUrl?.('treeUrlValue') ?? ctrl.treeUrlValue)) {
        await ctrl.refreshFullTree(true);
        if (ctrl.isDisconnected || ctrl.trashMode || ctrl.navToken !== startNavToken) {
            return;
        }
    }
    ctrl.applyClientView();
}
