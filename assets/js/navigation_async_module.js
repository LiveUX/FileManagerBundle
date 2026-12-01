/**
 * Lazy-loaded async navigation & dialog-reopen helpers for LiveUX FileManagerBundle.
 * Holds server-paginated page fetches (>500 items), recursive deep search,
 * hover prefetching, and subsequent dialog reopen state resets — zero cost on initial paint.
 */

async function fetchListJson(url, signal, headers = { 'X-Requested-With': 'XMLHttpRequest' }) {
    const res = await fetch(url, { signal, headers });
    if (res.status === 304) {
        return { res, data: null };
    }
    const data = await res.json().catch(() => ({}));
    return { res, data };
}

export async function fetchServerPage(ctrl, targetPage = 1, force = false, guard = null) {
    if (ctrl.isDisconnected || ctrl.trashMode || !ctrl.listUrlValue) {
        return null;
    }
    const preMintedToken = guard?.requestToken !== undefined ? guard.requestToken : null;
    if (guard && (
        (preMintedToken !== null && ctrl.dirRequestToken !== preMintedToken)
        || (preMintedToken === null && guard.dirRequestToken !== undefined && ctrl.dirRequestToken !== guard.dirRequestToken)
        || (guard.volume !== undefined && (ctrl.volumeValue || '') !== guard.volume)
        || (guard.path !== undefined && (ctrl.pathValue || '') !== guard.path)
    )) {
        return null;
    }
    const requestedVolume = ctrl.volumeValue || '';
    const requestedPath = ctrl.pathValue || '';
    const params = new URLSearchParams({
        profile: ctrl.profileValue,
        volume: requestedVolume,
        path: requestedPath,
        locale: ctrl.localeValue || '',
        page: String(Math.max(1, targetPage)),
        perPage: String(Math.max(1, ctrl.perPageValue || 24)),
        sortBy: ctrl.sortByValue || 'name',
        sortDir: ctrl.sortDirValue || 'asc',
        type: ctrl.typeFilterValue || 'all',
        search: ctrl.rawSearchQuery || ctrl.searchQuery || '',
        compact: '1',
    });

    const queryStr = params.toString();
    const pageCacheKey = queryStr;
    if (!force && ctrl._serverPageCache?.has(pageCacheKey)) {
        if (ctrl.abortController) {
            ctrl.abortController.abort();
            ctrl.abortController = null;
        }
        if (preMintedToken === null) {
            ctrl.dirRequestToken = (ctrl.dirRequestToken || 0) + 1;
        }
        ctrl.setLoading?.(false, 'dir');
        const cachedPage = ctrl._serverPageCache.get(pageCacheKey);
        ctrl.setDirCache(cachedPage.activeKey, cachedPage.items);
        ctrl.dirEtags?.delete?.(cachedPage.activeKey);
        ctrl.pageValue = cachedPage.meta.page;
        ctrl.dirMeta?.set(cachedPage.activeKey, cachedPage.meta);
        ctrl.updatePerfBadge(true, 0.1);
        ctrl.applyClientView();
        return true;
    }

    if (ctrl.abortController) {
        ctrl.abortController.abort();
    }
    const controller = new AbortController();
    ctrl.abortController = controller;
    const requestToken = preMintedToken !== null ? preMintedToken : ++ctrl.dirRequestToken;
    ctrl.setLoading(true, 'dir');
    try {
        const reqHeaders = { 'X-Requested-With': 'XMLHttpRequest' };
        const cachedPageEtag = ctrl._serverPageCache?.has(pageCacheKey)
            ? ctrl._serverPageEtags?.get(pageCacheKey)
            : null;
        if (cachedPageEtag) {
            reqHeaders['If-None-Match'] = cachedPageEtag;
        }
        const { res, data } = await fetchListJson(`${ctrl.listUrlValue}?${queryStr}`, controller.signal, reqHeaders);
        if (res.status === 304 && ctrl._serverPageCache?.has(pageCacheKey)) {
            if (ctrl.isDisconnected || ctrl.trashMode || requestToken !== ctrl.dirRequestToken) {
                return null;
            }
            const cachedPage = ctrl._serverPageCache.get(pageCacheKey);
            ctrl.setDirCache(cachedPage.activeKey, cachedPage.items);
            ctrl.dirEtags?.delete?.(cachedPage.activeKey);
            ctrl.pageValue = cachedPage.meta.page;
            ctrl.dirMeta?.set(cachedPage.activeKey, cachedPage.meta);
            ctrl.updatePerfBadge(true, 0.1);
            ctrl.applyClientView();
            return true;
        }
        if (ctrl.isDisconnected || ctrl.trashMode || requestToken !== ctrl.dirRequestToken) {
            return null;
        }
        if (!res.ok || !data?.ok) {
            ctrl.showStatus(data?.error || ctrl.t('errors.load_dir'), 'danger');
            return false;
        }
        const resolvedItems = ctrl.expandCompactItems(data.items || [], data.urlBases || null, data.volume || requestedVolume);
        const activeKey = ctrl.cacheKey(data.volume || requestedVolume, data.path ?? requestedPath);
        ctrl.setDirCache(activeKey, resolvedItems);
        ctrl.dirEtags?.delete?.(activeKey);
        ctrl.pageValue = Number(data.page || targetPage || 1);
        const pageMeta = {
            serverPaginated: true,
            total: Number(data.total ?? resolvedItems.length),
            page: ctrl.pageValue,
            perPage: Number(data.perPage || ctrl.perPageValue || 24),
            totalPages: Number(data.totalPages || 1),
            sortBy: ctrl.sortByValue || 'name',
            sortDir: ctrl.sortDirValue || 'asc',
            typeFilter: ctrl.typeFilterValue || 'all',
            search: ctrl.rawSearchQuery || ctrl.searchQuery || '',
        };
        if (ctrl.dirMeta) {
            ctrl.dirMeta.set(activeKey, pageMeta);
        }
        if (ctrl._serverPageCache) {
            if (ctrl._serverPageCache.size >= 20) {
                const oldest = ctrl._serverPageCache.keys().next().value;
                ctrl._serverPageCache.delete(oldest);
                ctrl._serverPageEtags?.delete(oldest);
            }
            ctrl._serverPageCache.set(pageCacheKey, { activeKey, items: resolvedItems, meta: pageMeta });
            const nextPageEtag = res.headers?.get?.('ETag');
            if (nextPageEtag && ctrl._serverPageEtags) {
                ctrl._serverPageEtags.set(pageCacheKey, nextPageEtag);
            }
        }
        ctrl.updatePerfBadge(data.fromCache, data.durationMs);
        ctrl.applyClientView();
        return true;
    } catch (err) {
        if (ctrl.isDisconnected || err.name === 'AbortError' || requestToken !== ctrl.dirRequestToken) {
            return null;
        }
        ctrl.showStatus(ctrl.t('errors.network'), 'danger');
        return false;
    } finally {
        if (ctrl.abortController === controller) {
            ctrl.abortController = null;
            if (!ctrl.isDisconnected) {
                ctrl.setLoading(false, 'dir');
            }
        }
    }
}

export async function fetchRecursiveSearch(ctrl, expectedToken = undefined, requireRecursive = false) {
    if (ctrl.isDisconnected || ctrl.trashMode || (requireRecursive && !ctrl.recursiveSearch)) {
        return;
    }
    if (expectedToken !== undefined && (ctrl.searchRequestToken || 0) !== expectedToken) {
        return;
    }
    const effectiveQuery = ctrl.rawSearchQuery || ctrl.searchQuery;
    if (!ctrl.listUrlValue || !ctrl.isRecursiveQueryReady(effectiveQuery)) {
        return;
    }
    ctrl.ensureOverlayCssLoaded?.();
    const requestedVolume = ctrl.volumeValue;
    const requestedPath = ctrl.pathValue;
    const typeFilter = ctrl.typeFilterValue || 'all';
    const locale = ctrl.localeValue || '';
    const recCacheKey = `${requestedVolume || ''}|${requestedPath || ''}|${typeFilter}|${locale}|${effectiveQuery}`;
    if (ctrl._recursiveSearchCache?.has(recCacheKey)) {
        if (ctrl.searchAbortController) {
            ctrl.searchAbortController.abort();
            ctrl.searchAbortController = null;
        }
        ctrl.searchRequestToken = (ctrl.searchRequestToken || 0) + 1;
        ctrl.setLoading?.(false, 'search');
        const cachedItems = ctrl._recursiveSearchCache.get(recCacheKey);
        ctrl._recursiveSearchCache.delete(recCacheKey);
        ctrl._recursiveSearchCache.set(recCacheKey, cachedItems);
        ctrl.recursiveItems = cachedItems;
        ctrl.updatePerfBadge(true, 0.1);
        ctrl.applyClientView();
        return;
    }
    if (ctrl.searchAbortController) {
        ctrl.searchAbortController.abort();
    }
    const controller = new AbortController();
    ctrl.searchAbortController = controller;
    ctrl.searchRequestToken = (ctrl.searchRequestToken || 0) + 1;
    const searchToken = ctrl.searchRequestToken;
    ctrl.setLoading(true, 'search');

    const params = new URLSearchParams({
        profile: ctrl.profileValue,
        volume: requestedVolume || '',
        path: requestedPath || '',
        locale,
        recursive: '1',
        compact: '1',
        search: effectiveQuery,
        type: typeFilter,
    });

    try {
        const { res, data } = await fetchListJson(`${ctrl.listUrlValue}?${params.toString()}`, controller.signal);
        if (
            ctrl.isDisconnected
            || controller.signal.aborted
            || searchToken !== ctrl.searchRequestToken
            || requestedVolume !== ctrl.volumeValue
            || requestedPath !== ctrl.pathValue
            || ctrl.trashMode
        ) {
            return;
        }
        if (!res.ok || !data?.ok) {
            ctrl.showStatus(data?.error || ctrl.t('errors.load_dir'), 'danger');
            return;
        }
        const resolved = ctrl.expandCompactItems(Array.isArray(data.items) ? data.items : [], data.urlBases || null, requestedVolume);
        if (!ctrl._recursiveSearchCache) {
            ctrl._recursiveSearchCache = new Map();
        }
        if (ctrl._recursiveSearchCache.size >= 16) {
            const oldestKey = ctrl._recursiveSearchCache.keys().next().value;
            if (oldestKey !== undefined) {
                ctrl._recursiveSearchCache.delete(oldestKey);
            }
        }
        ctrl._recursiveSearchCache.set(recCacheKey, resolved);
        ctrl.recursiveItems = resolved;
        ctrl.updatePerfBadge(data.fromCache, data.durationMs);
        ctrl.applyClientView();
    } catch (err) {
        if (!ctrl.isDisconnected && err.name !== 'AbortError' && searchToken === ctrl.searchRequestToken) {
            ctrl.showStatus(ctrl.t('errors.network'), 'danger');
        }
    } finally {
        if (ctrl.searchAbortController === controller) {
            ctrl.searchAbortController = null;
            if (!ctrl.isDisconnected) {
                ctrl.setLoading(false, 'search');
            }
        }
    }
}

function syncTypeFilterControl(ctrl, filter) {
    if (!ctrl.hasTypeFiltersTarget) {
        return;
    }
    if (ctrl.typeFiltersTarget.tagName === 'SELECT') {
        ctrl.typeFiltersTarget.value = filter;
    } else {
        ctrl.typeFiltersTarget.querySelectorAll('button').forEach((btn) => {
            btn.classList.toggle('is-active', btn.dataset.filter === filter);
        });
    }
}

function getSavedDirForVolume(ctrl, volume, savedGlobalVol = '') {
    if (!ctrl.profileValue) {
        return '';
    }
    try {
        const scoped = localStorage.getItem(`liveux_fm_last_dir:${ctrl.profileValue}:${volume || ''}`);
        if (scoped !== null) {
            const trimmedScoped = scoped.trim();
            return trimmedScoped.includes('..') ? '' : trimmedScoped;
        }
        const globalVol = savedGlobalVol || (localStorage.getItem(`liveux_fm_last_vol:${ctrl.profileValue}`) || '').trim();
        if (globalVol && globalVol === volume) {
            const legacy = (localStorage.getItem(`liveux_fm_last_dir:${ctrl.profileValue}`) || '').trim();
            return legacy.includes('..') ? '' : legacy;
        }
    } catch (_) { }
    return '';
}

export async function onDialogOpened(ctrl, event, openToken = undefined) {
    if (ctrl.isDisconnected || (openToken !== undefined && ctrl._dialogOpenToken !== openToken)) {
        return;
    }

    ctrl.cancelSearchTimers?.();
    ctrl.cancelRecursiveSearch();
    ctrl.recursiveSearch = false;
    if (ctrl.hasRecursiveSearchBtnTarget) {
        ctrl.recursiveSearchBtnTarget.classList.remove('is-active');
        ctrl.recursiveSearchBtnTarget.setAttribute?.('aria-pressed', 'false');
    }
    const hadSearch = Boolean(ctrl.searchQuery || ctrl.rawSearchQuery);
    ctrl.searchQuery = '';
    ctrl.rawSearchQuery = '';
    if (ctrl.hasSearchInputTarget) {
        ctrl.searchInputTarget.value = '';
    }

    const wasTrash = Boolean(ctrl.trashMode);
    if (wasTrash) {
        ctrl.trashMode = false;
        ctrl._lastPagerSig = null;
        if (ctrl.trashAbortController) {
            ctrl.trashAbortController.abort();
            ctrl.trashAbortController = null;
            if (!ctrl.isDisconnected) {
                ctrl.setLoading?.(false, 'trash');
            }
        }
        ctrl.syncTrashUi();
    }

    const detail = event?.detail || {};
    if (typeof detail.multiple === 'boolean') {
        ctrl.multipleValue = detail.multiple;
    }
    if (typeof detail.mode === 'string' && detail.mode !== '') {
        ctrl.modeValue = detail.mode;
    }
    ctrl.syncSelectionUi(true, true);
    if (typeof detail.locale === 'string' && detail.locale.trim() !== '' && detail.locale !== ctrl.localeValue) {
        ctrl.localeValue = detail.locale;
        ctrl._collator = null;
        ctrl._collatorLocale = null;
        ctrl._intlCache?.clear?.();
        ctrl.imageDimsCache?.clear?.();
    }
    ctrl.syncLocaleAttributes();
    ctrl.syncSortDirButton();
    if (typeof detail.explicitVolume === 'boolean') {
        ctrl.explicitVolumeRequested = detail.explicitVolume;
    } else if (detail.volume) {
        ctrl.explicitVolumeRequested = true;
    }
    if (typeof detail.path === 'string') {
        ctrl.initialPath = detail.path;
    }

    const requestedType = detail.type || ctrl.initialTypeFilter || 'all';
    const hadTypeChange = Boolean(ctrl.typeFilterValue && ctrl.typeFilterValue !== requestedType);
    if (ctrl.typeFilterValue !== requestedType) {
        ctrl.typeFilterValue = requestedType;
        syncTypeFilterControl(ctrl, requestedType);
    }

    let expectedVolume = ctrl.volumeValue;
    if (detail.volume) {
        expectedVolume = detail.volume;
    } else if (ctrl.explicitVolumeRequested && ctrl.initialVolume) {
        expectedVolume = ctrl.initialVolume;
    } else if (ctrl.rememberLastDirValue && ctrl.profileValue) {
        try {
            const savedVol = (localStorage.getItem(`liveux_fm_last_vol:${ctrl.profileValue}`) || '').trim();
            if (savedVol && ctrl.getAvailableVolumeNames?.().has(savedVol)) {
                expectedVolume = savedVol;
            } else if (ctrl.defaultVolume) {
                expectedVolume = ctrl.defaultVolume;
            }
        } catch (_) {
            if (ctrl.defaultVolume) {
                expectedVolume = ctrl.defaultVolume;
            }
        }
    } else if (ctrl.defaultVolume || ctrl.initialVolume) {
        expectedVolume = ctrl.defaultVolume || ctrl.initialVolume;
    }

    let expectedPath = ctrl.pathValue;
    let hasExplicitDetailPath = false;
    if (typeof detail.path === 'string' && detail.path !== '') {
        expectedPath = detail.path;
        hasExplicitDetailPath = true;
    } else if (ctrl.initialPath) {
        expectedPath = ctrl.initialPath;
    } else if (expectedVolume !== ctrl.volumeValue) {
        expectedPath = ctrl.rememberLastDirValue ? getSavedDirForVolume(ctrl, expectedVolume) : '';
    } else if (!ctrl.rememberLastDirValue) {
        expectedPath = '';
    } else {
        expectedPath = getSavedDirForVolume(ctrl, expectedVolume);
    }

    if (expectedVolume !== ctrl.volumeValue || expectedPath !== ctrl.pathValue) {
        await ctrl.navigateTo(expectedPath, expectedVolume, false, { silent: true, allowFallback: true, persistLocation: !hasExplicitDetailPath });
        return;
    }

    if (hadSearch || hadTypeChange) {
        ctrl.pageValue = 1;
    }

    if (wasTrash) {
        const key = ctrl.cacheKey(ctrl.volumeValue, ctrl.pathValue);
        if (ctrl.dirCache && !ctrl.dirCache.has(key) && ctrl.listUrlValue) {
            await ctrl.fetchDirectory(ctrl.volumeValue, ctrl.pathValue, false, false, true);
            return;
        }
        if (!(hadSearch || hadTypeChange) || !ctrl.isServerPaginatedDirectory?.()) {
            ctrl.applyClientView();
            return;
        }
    }

    if (hadSearch || hadTypeChange) {
        if (ctrl.isServerPaginatedDirectory?.()) {
            await ctrl.fetchServerPage(1);
            return;
        }
        ctrl.applyClientView();
    }
}

export function setRestoringLocationBanner(ctrl, visible) {
    if (!ctrl.element || typeof document === 'undefined') {
        return;
    }
    const host = (ctrl.hasShellTarget && ctrl.shellTarget) ? ctrl.shellTarget : ctrl.element;
    const existing = host.querySelector?.('[data-fm-restore-banner]') || ctrl.element.querySelector?.('[data-fm-restore-banner]');
    if (!visible) {
        existing?.remove?.();
        return;
    }
    if (existing) {
        return;
    }
    const banner = document.createElement('div');
    banner.setAttribute('data-fm-restore-banner', '1');
    banner.setAttribute('role', 'status');
    banner.setAttribute('aria-live', 'polite');
    banner.className = 'liveux-fm-restore-banner';
    const spinner = document.createElement('span');
    spinner.className = 'liveux-fm-spinner';
    spinner.setAttribute('aria-hidden', 'true');
    const label = document.createElement('span');
    label.textContent = ctrl.t('messages.restoring_last_dir') || 'Restoring last visited folder...';
    banner.appendChild(spinner);
    banner.appendChild(label);
    host.appendChild(banner);
}

export async function restoreLastVisitedLocation(ctrl, deferredInitialRender = false) {
    const renderFallbackRoot = () => {
        if (!deferredInitialRender || ctrl.isDisconnected) {
            return;
        }
        if (!ctrl._sidebarTreeRendered) {
            ctrl.renderSidebarTree(false);
        }
        const rootKey = ctrl.cacheKey(ctrl.volumeValue, ctrl.pathValue);
        if (!ctrl.dirCache.has(rootKey) && ctrl.listUrlValue) {
            ctrl.refreshDirectoryAndTree({ allowFallback: true });
            return;
        }
        ctrl.applyClientView();
    };
    try {
        const probe = typeof ctrl.probeSavedLocation === 'function' ? ctrl.probeSavedLocation(true) : null;
        if (!probe || !probe.hasRestorable) {
            renderFallbackRoot();
            return;
        }
        const targetVol = probe.targetVol;
        const savedDir = probe.savedDir;

        const expectedProfile = ctrl.profileValue;
        if (targetVol !== ctrl.volumeValue) {
            const initialVol = ctrl.volumeValue;
            const initialLabel = ctrl.volumeLabelValue;
            const rollbackInitial = () => {
                ctrl.volumeValue = initialVol;
                ctrl.volumeLabelValue = initialLabel;
                ctrl.pathValue = '';
                if (ctrl.hasVolumeSelectTarget) {
                    ctrl.volumeSelectTarget.value = initialVol;
                }
                ctrl.renderSidebarTree();
                ctrl.renderBreadcrumbs([]);
                ctrl.clearLastLocation(targetVol);
                renderFallbackRoot();
            };
            const tokenBeforeRestore = ctrl.navToken;
            setRestoringLocationBanner(ctrl, true);
            try {
                const ok = await ctrl.navigateTo(savedDir, targetVol, false, { silent: true, allowFallback: true });
                if (ok === false && !ctrl.isDisconnected && ctrl.profileValue === expectedProfile && ctrl.navToken === tokenBeforeRestore + 1) {
                    rollbackInitial();
                }
            } finally {
                setRestoringLocationBanner(ctrl, false);
            }
            return;
        }

        if (savedDir) {
            const tokenBeforeRestore = ctrl.navToken;
            setRestoringLocationBanner(ctrl, true);
            try {
                const ok = await ctrl.navigateTo(savedDir, ctrl.volumeValue, false, { silent: true, allowFallback: true });
                if (ok === false && !ctrl.isDisconnected && ctrl.profileValue === expectedProfile && ctrl.navToken === tokenBeforeRestore + 1) {
                    ctrl.clearLastLocation(ctrl.volumeValue);
                    renderFallbackRoot();
                }
            } finally {
                setRestoringLocationBanner(ctrl, false);
            }
            return;
        }
        renderFallbackRoot();
    } catch (_) {
        setRestoringLocationBanner(ctrl, false);
        renderFallbackRoot();
    }
}

export function clearFilters(ctrl) {
    ctrl.cancelSearchTimers?.();
    ctrl.cancelRecursiveSearch();
    ctrl.searchQuery = '';
    ctrl.rawSearchQuery = '';
    ctrl.typeFilterValue = 'all';
    ctrl.recursiveSearch = false;
    ctrl.pageValue = 1;
    if (ctrl.hasSearchInputTarget) {
        ctrl.searchInputTarget.value = '';
    }
    if (ctrl.hasRecursiveSearchBtnTarget) {
        ctrl.recursiveSearchBtnTarget.classList.remove('is-active');
        ctrl.recursiveSearchBtnTarget.setAttribute?.('aria-pressed', 'false');
    }
    if (ctrl.hasTypeFiltersTarget) {
        if (ctrl.typeFiltersTarget.tagName === 'SELECT') {
            ctrl.typeFiltersTarget.value = 'all';
        } else {
            ctrl.typeFiltersTarget.querySelectorAll('button').forEach((btn) => {
                btn.classList.toggle('is-active', btn.dataset.filter === 'all');
            });
        }
    }
    if (ctrl.isServerPaginatedDirectory()) {
        ctrl.fetchServerPage(1);
        return;
    }
    ctrl.applyClientView();
}

export function cancelTrashState(ctrl) {
    ctrl._pendingTrashEnter = false;
    ctrl._trashToggleToken = (ctrl._trashToggleToken || 0) + 1;
    if (ctrl.trashAbortController) {
        try {
            ctrl.trashAbortController.abort();
        } catch (_) { }
        ctrl.trashAbortController = null;
        if (!ctrl.isDisconnected) {
            ctrl.setLoading?.(false, 'trash');
        }
    }
    ctrl.trashMode = false;
    ctrl.syncTrashUi();
}

export async function setTypeFilter(ctrl, filter) {
    ctrl.cancelSearchTimers?.();
    const wasTrash = ctrl.trashMode;
    ctrl.typeFilterValue = filter;
    ctrl.pageValue = 1;

    if (ctrl.hasTypeFiltersTarget) {
        if (ctrl.typeFiltersTarget.tagName === 'SELECT') {
            ctrl.typeFiltersTarget.value = filter;
        } else {
            ctrl.typeFiltersTarget.querySelectorAll('button').forEach((btn) => {
                btn.classList.toggle('is-active', btn.dataset.filter === filter);
            });
        }
    }
    if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady()) {
        if (wasTrash) {
            cancelTrashState(ctrl);
        }
        await ctrl.fetchRecursiveSearch();
        return;
    }
    if (wasTrash) {
        await ctrl.exitTrashAndRestoreView();
        return;
    }
    if (ctrl.isServerPaginatedDirectory()) {
        await ctrl.fetchServerPage(1);
        return;
    }
    ctrl.applyClientView();
}

export async function toggleRecursiveSearch(ctrl) {
    ctrl.cancelSearchTimers?.();
    ctrl.recursiveSearch = !ctrl.recursiveSearch;
    if (ctrl.hasRecursiveSearchBtnTarget) {
        ctrl.recursiveSearchBtnTarget.classList.toggle('is-active', ctrl.recursiveSearch);
        ctrl.recursiveSearchBtnTarget.setAttribute?.('aria-pressed', ctrl.recursiveSearch ? 'true' : 'false');
    }
    ctrl.pageValue = 1;
    if (!ctrl.recursiveSearch) {
        ctrl.cancelSearchTimers?.();
        ctrl.cancelRecursiveSearch();
        if (!ctrl.trashMode) {
            if (ctrl.isServerPaginatedDirectory?.()) {
                ctrl.fetchServerPage(1);
            } else {
                ctrl.applyClientView();
            }
        }
        return;
    }
    const queryReady = ctrl.isRecursiveQueryReady();
    if (ctrl.trashMode) {
        if (!queryReady) {
            await ctrl.exitTrashAndRestoreView();
            return;
        }
        cancelTrashState(ctrl);
    }
    if (queryReady) {
        ctrl.ensureOverlayCssLoaded?.();
        ctrl.fetchRecursiveSearch();
    }
}

export async function onSearchInput(ctrl, rawValue) {
    const wasTrash = ctrl.trashMode;
    ctrl.rawSearchQuery = rawValue.trim().normalize('NFC').replace(/^＃/, '#');
    ctrl.searchQuery = ctrl.foldSearch(rawValue.trim());
    ctrl.pageValue = 1;

    if (ctrl._clientSearchTimer) {
        clearTimeout(ctrl._clientSearchTimer);
        ctrl._clientSearchTimer = null;
    }
    if (ctrl.recursiveTimer) {
        clearTimeout(ctrl.recursiveTimer);
        ctrl.recursiveTimer = null;
    }
    if (ctrl.recursiveSearch) {
        if (wasTrash) {
            cancelTrashState(ctrl);
        }
        if (ctrl.isRecursiveQueryReady()) {
            ctrl.recursiveTimer = setTimeout(() => {
                ctrl.recursiveTimer = null;
                if (!ctrl.isDisconnected) {
                    ctrl.fetchRecursiveSearch();
                }
            }, 280);
        } else {
            ctrl.cancelSearchTimers?.();
    ctrl.cancelRecursiveSearch();
            if (wasTrash) {
                await ctrl.exitTrashAndRestoreView();
            } else {
                ctrl.scheduleCoalescedRender('_searchRenderRaf', () => ctrl.applyClientView());
            }
        }
        return;
    }
    if (wasTrash) {
        await ctrl.exitTrashAndRestoreView();
        return;
    }
    if (ctrl.isServerPaginatedDirectory()) {
        if (ctrl.serverSearchTimer) {
            clearTimeout(ctrl.serverSearchTimer);
            ctrl.serverSearchTimer = null;
        }
        ctrl.serverSearchTimer = setTimeout(() => {
            ctrl.serverSearchTimer = null;
            if (!ctrl.isDisconnected && !ctrl.trashMode && ctrl.isServerPaginatedDirectory?.()) {
                ctrl.fetchServerPage(1);
            }
        }, 220);
        return;
    }
    if (ctrl.searchQuery !== '' && ctrl.getActiveItemList().length >= 48) {
        ctrl._clientSearchTimer = setTimeout(() => {
            ctrl._clientSearchTimer = null;
            if (!ctrl.isDisconnected) {
                ctrl.scheduleCoalescedRender('_searchRenderRaf', () => ctrl.applyClientView());
            }
        }, 90);
        return;
    }
    ctrl.scheduleCoalescedRender('_searchRenderRaf', () => ctrl.applyClientView());
}

export function reconcileFallbackNavigationState(ctrl, volume, deadPath, fallbackPath) {
    const deadPrefix = deadPath ? `${volume}::${deadPath}` : '';
    if (deadPrefix && ctrl.expandedFolders instanceof Set) {
        for (const key of Array.from(ctrl.expandedFolders)) {
            if (key === deadPrefix || key.startsWith(`${deadPrefix}/`)) {
                ctrl.expandedFolders.delete(key);
            }
        }
    }
    if (Array.isArray(ctrl.history) && ctrl.history.length > 0) {
        const nextHistory = [];
        let nextIndex = ctrl.historyIndex;
        for (let i = 0; i < ctrl.history.length; i += 1) {
            let entry = ctrl.history[i];
            if (i === ctrl.historyIndex) {
                entry = { volume, path: fallbackPath };
            } else if (
                deadPath
                && entry.volume === volume
                && (entry.path === deadPath || entry.path.startsWith(`${deadPath}/`))
            ) {
                if (i < ctrl.historyIndex) {
                    nextIndex -= 1;
                }
                continue;
            }
            const prev = nextHistory[nextHistory.length - 1];
            if (prev && prev.volume === entry.volume && prev.path === entry.path) {
                if (i <= ctrl.historyIndex) {
                    nextIndex -= 1;
                }
                continue;
            }
            nextHistory.push(entry);
        }
        ctrl.history = nextHistory.length > 0 ? nextHistory : [{ volume, path: fallbackPath }];
        ctrl.historyIndex = Math.min(Math.max(0, nextIndex), ctrl.history.length - 1);
    }
    ctrl.syncNavButtons();
}

export function hasFixedContainingBlockAncestor(el) {
    if (typeof window === 'undefined' || typeof window.getComputedStyle !== 'function') {
        return false;
    }
    let parent = el ? el.parentElement : null;
    while (parent && parent !== document.body && parent !== document.documentElement) {
        const cs = window.getComputedStyle(parent);
        if (
            (cs.transform && cs.transform !== 'none')
            || (cs.perspective && cs.perspective !== 'none')
            || (cs.filter && cs.filter !== 'none')
            || (cs.backdropFilter && cs.backdropFilter !== 'none')
            || (cs.contain && /(paint|layout|strict|content)/.test(cs.contain))
        ) {
            return true;
        }
        parent = parent.parentElement;
    }
    return false;
}

export function onNativeFullscreenChange(ctrl) {
    if (!ctrl.element || ctrl.element.closest?.('dialog')) {
        return;
    }
    const nativeActive = Boolean(
        document.fullscreenElement
        && (document.fullscreenElement === ctrl.element || ctrl.element.contains?.(document.fullscreenElement)),
    );
    if (!nativeActive && ctrl.usingNativeFullscreen) {
        ctrl._pendingFullscreen = false;
        ctrl._fsToken = (ctrl._fsToken || 0) + 1;
        ctrl.usingNativeFullscreen = false;
        ctrl._detachFullscreenListener();
        ctrl.isFullscreen = false;
        ctrl.element.classList.remove('is-fullscreen');
        if (ctrl.prevBodyOverflow !== null && document.body) {
            document.body.style.overflow = ctrl.prevBodyOverflow;
            ctrl.prevBodyOverflow = null;
        }
        ctrl.syncFullscreenButton();
    }
}

export function toggleFullscreen(ctrl) {
    const dialog = ctrl.element?.closest?.('dialog') || null;
    const currentlyFullscreen = dialog
        ? dialog.hasAttribute('data-fullscreen')
        : Boolean(ctrl._pendingFullscreen || ctrl.element?.classList.contains('is-fullscreen'));
    const nextFullscreen = !currentlyFullscreen;
    const fsToken = (ctrl._fsToken = (ctrl._fsToken || 0) + 1);
    if (dialog) {
        ctrl._pendingFullscreen = false;
        ctrl.isFullscreen = nextFullscreen;
        if (ctrl.isFullscreen) {
            dialog.setAttribute('data-fullscreen', 'true');
        } else {
            dialog.removeAttribute('data-fullscreen');
        }
        ctrl.syncFullscreenButton();
        return;
    }
    if (!ctrl.element) {
        ctrl._pendingFullscreen = false;
        ctrl.isFullscreen = nextFullscreen;
        ctrl.syncFullscreenButton();
        return;
    }
    if (nextFullscreen && !ctrl.usingNativeFullscreen && hasFixedContainingBlockAncestor(ctrl.element) && typeof ctrl.element.requestFullscreen === 'function') {
        // Trigger requestFullscreen synchronously inside the user gesture before awaiting async overlay CSS.
        ctrl.usingNativeFullscreen = true;
        if (!ctrl._fullscreenListenerAttached && typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
            if (!ctrl.boundFullscreenChange) {
                ctrl.boundFullscreenChange = ctrl.onNativeFullscreenChange.bind(ctrl);
            }
            document.addEventListener('fullscreenchange', ctrl.boundFullscreenChange);
            ctrl._fullscreenListenerAttached = true;
        }
        Promise.resolve(ctrl.element.requestFullscreen()).then(() => {
            if (ctrl.isDisconnected || (!ctrl.isFullscreen && !ctrl._pendingFullscreen) || fsToken !== ctrl._fsToken) {
                ctrl.usingNativeFullscreen = false;
                ctrl._detachFullscreenListener();
                if (typeof document !== 'undefined' && document.fullscreenElement === ctrl.element && typeof document.exitFullscreen === 'function') {
                    Promise.resolve(document.exitFullscreen()).catch(() => { });
                }
            }
        }).catch(() => {
            if (fsToken === ctrl._fsToken) {
                ctrl.usingNativeFullscreen = false;
                ctrl._detachFullscreenListener();
            }
        });
    }
    const applyInlineFullscreen = () => {
        ctrl._pendingFullscreen = false;
        ctrl.isFullscreen = nextFullscreen;
        ctrl.element.classList.toggle('is-fullscreen', ctrl.isFullscreen);
        if (typeof document !== 'undefined' && document.body) {
            if (ctrl.isFullscreen) {
                if (ctrl.prevBodyOverflow === null) {
                    ctrl.prevBodyOverflow = document.body.style.overflow || '';
                }
                document.body.style.overflow = 'hidden';
            } else if (ctrl.prevBodyOverflow !== null) {
                document.body.style.overflow = ctrl.prevBodyOverflow;
                ctrl.prevBodyOverflow = null;
            }
        }

        if (!ctrl.isFullscreen) {
            ctrl.usingNativeFullscreen = false;
            ctrl._detachFullscreenListener();
            if (typeof document !== 'undefined' && document.fullscreenElement === ctrl.element && typeof document.exitFullscreen === 'function') {
                Promise.resolve(document.exitFullscreen()).catch(() => { });
            }
        }
        ctrl.syncFullscreenButton();
    };
    if (nextFullscreen) {
        const cssAlreadyReady = typeof document === 'undefined'
            || (typeof window !== 'undefined' && Boolean(window.__liveuxFmOverlayCssLoaded) && !window.__liveuxFmOverlayCssPromise);
        const cssPromise = ctrl.ensureOverlayCssLoaded?.();
        const needsAwait = !cssAlreadyReady
            && cssPromise
            && typeof cssPromise.then === 'function'
            && (typeof window === 'undefined' || !window.__liveuxFmOverlayCssLoaded || Boolean(window.__liveuxFmOverlayCssPromise));
        if (needsAwait) {
            ctrl._pendingFullscreen = true;
            return cssPromise.then(() => {
                if (ctrl.isDisconnected || ctrl._fsToken !== fsToken) {
                    ctrl._pendingFullscreen = false;
                    return;
                }
                applyInlineFullscreen();
            }).catch(() => {
                if (ctrl.isDisconnected || ctrl._fsToken !== fsToken) {
                    ctrl._pendingFullscreen = false;
                    return;
                }
                applyInlineFullscreen();
            });
        }
    }
    applyInlineFullscreen();
}

export function sortByColumn(ctrl, col) {
    if (ctrl.getCapabilities().showSort === false) {
        return;
    }
    if (!col || !['name', 'type', 'size', 'date'].includes(col)) {
        return;
    }
    if (ctrl.sortByValue === col) {
        ctrl.sortDirValue = ctrl.sortDirValue === 'asc' ? 'desc' : 'asc';
    } else {
        ctrl.sortByValue = col;
        ctrl.sortDirValue = 'asc';
    }
    if (ctrl.hasSortBySelectTarget) {
        ctrl.sortBySelectTarget.value = ctrl.sortByValue;
    }
    ctrl.syncSortDirButton();
    ctrl.pageValue = 1;
    if (ctrl.isServerPaginatedDirectory()) {
        ctrl.fetchServerPage(1);
        return;
    }
    ctrl.applyClientView();
}

function ensurePagerListeners(ctrl) {
    if (!ctrl.hasPagerGroupTarget) {
        return;
    }
    const el = ctrl.pagerGroupTarget;
    if (ctrl._boundPagerGroupEl === el) {
        return;
    }
    ctrl.detachPagerListeners();
    if (typeof el.addEventListener !== 'function') {
        return;
    }
    const handlers = {
        click: (e) => {
            const btn = e.target?.closest?.('[data-go-page]');
            if (!btn || !el.contains(btn) || btn.disabled) {
                return;
            }
            const maxPages = Math.max(1, ctrl.totalPages || 1);
            const targetPage = parseInt(btn.dataset.goPage, 10);
            if (!Number.isNaN(targetPage) && targetPage >= 1 && targetPage <= maxPages && targetPage !== ctrl.pageValue) {
                ctrl.pageValue = targetPage;
                if (ctrl.isServerPaginatedDirectory()) {
                    ctrl.fetchServerPage(targetPage);
                } else {
                    ctrl.applyClientView();
                }
            }
        },
        keydown: (e) => {
            if (e.isComposing || e.keyCode === 229 || e.key !== 'Enter') {
                return;
            }
            const jumpInput = e.target?.closest?.('[data-page-jump-input]');
            if (!jumpInput || !el.contains(jumpInput)) {
                return;
            }
            e.preventDefault();
            const maxPages = Math.max(1, ctrl.totalPages || 1);
            const targetPage = ctrl.parseLocalizedInt(jumpInput.value);
            if (!Number.isNaN(targetPage)) {
                const clamped = Math.min(Math.max(1, targetPage), maxPages);
                if (clamped === ctrl.pageValue) {
                    jumpInput.value = ctrl.formatNumber(clamped, false);
                    return;
                }
                ctrl.pageValue = clamped;
                if (ctrl.isServerPaginatedDirectory()) {
                    ctrl.fetchServerPage(clamped);
                } else {
                    ctrl.applyClientView();
                }
            }
        },
    };
    el.addEventListener('click', handlers.click);
    el.addEventListener('keydown', handlers.keydown);
    ctrl._boundPagerGroupEl = el;
    ctrl._pagerHandlers = handlers;
}

export function renderMultiPagePager(ctrl, page, totalPages) {
    if (!ctrl.hasPagerGroupTarget) {
        return;
    }
    ensurePagerListeners(ctrl);
    if (totalPages <= 1) {
        ctrl.pagerGroupTarget.innerHTML = '';
        return;
    }
    ctrl.ensureOverlayCssLoaded?.();
    const pages = [];
    const startPage = Math.max(1, page - 1);
    const endPage = Math.min(totalPages, startPage + 2);
    for (let p = startPage; p <= endPage; p += 1) {
        pages.push(p);
    }
    const pageButtons = pages.map((p) => (
        `<button type="button" class="liveux-fm-page-btn ${p === page ? 'is-active' : ''}"${p === page ? ' aria-current="page"' : ''} data-go-page="${p}">${ctrl.escapeHtml(ctrl.formatNumber(p))}</button>`
    )).join('');
    const firstLabel = ctrl.escapeAttr(ctrl.t('pagination.first'));
    const lastLabel = ctrl.escapeAttr(ctrl.t('pagination.last'));
    const prevLabel = ctrl.escapeAttr(ctrl.t('pagination.prev'));
    const nextLabel = ctrl.escapeAttr(ctrl.t('pagination.next'));
    const firstBtn = totalPages > 3
        ? `<button type="button" class="liveux-fm-page-btn" data-pager-arrow data-go-page="1" ${page <= 1 ? 'disabled' : ''} title="${firstLabel}" aria-label="${firstLabel}">«</button>`
        : '';
    const lastBtn = totalPages > 3
        ? `<button type="button" class="liveux-fm-page-btn" data-pager-arrow data-go-page="${totalPages}" ${page >= totalPages ? 'disabled' : ''} title="${lastLabel}" aria-label="${lastLabel}">»</button>`
        : '';
    const jumpHtml = totalPages > 4
        ? `<div class="liveux-fm-row-sm liveux-fm-hide-md liveux-fm-muted" dir="ltr" style="margin-inline-start: 4px; font-size: 0.7rem;">
                <input type="text" class="liveux-fm-page-jump" value="${ctrl.escapeAttr(ctrl.formatNumber(page, false))}" data-page-jump-input title="${ctrl.escapeAttr(ctrl.t('ui.key_enter'))}" aria-label="${ctrl.escapeAttr(ctrl.t('ui.page_label'))}">
                <span class="liveux-fm-mono">/ ${ctrl.escapeHtml(ctrl.formatNumber(totalPages))}</span>
               </div>`
        : '';

    ctrl.pagerGroupTarget.innerHTML = `
            <div class="liveux-fm-pager">
                ${firstBtn}
                <button type="button" class="liveux-fm-page-btn" data-pager-arrow data-go-page="${page - 1}" ${page <= 1 ? 'disabled' : ''} title="${prevLabel}" aria-label="${prevLabel}">‹</button>
                ${pageButtons}
                <button type="button" class="liveux-fm-page-btn" data-pager-arrow data-go-page="${page + 1}" ${page >= totalPages ? 'disabled' : ''} title="${nextLabel}" aria-label="${nextLabel}">›</button>
                ${lastBtn}
            </div>
            ${jumpHtml}
        `;
}

export async function navigateTo(ctrl, targetPath, targetVolume, forceReload, options, navToken, hadRecursiveState) {
    if (!ctrl.navRollbackBase) {
        ctrl.navRollbackBase = {
            volume: ctrl.volumeValue,
            volumeLabel: ctrl.volumeLabelValue,
            path: ctrl.pathValue,
            trashMode: ctrl.trashMode,
            history: ctrl.history.slice(),
            historyIndex: ctrl.historyIndex,
        };
    }
    const base = ctrl.navRollbackBase;
    const prevVolume = base.volume;
    const prevVolumeLabel = base.volumeLabel;
    const prevPath = base.path;
    const prevTrashMode = base.trashMode;
    const prevHistory = base.history.slice();
    const prevHistoryIndex = base.historyIndex;

    const volumeChanged = targetVolume !== ctrl.volumeValue;
    ctrl.trashMode = false;
    ctrl.volumeValue = targetVolume;
    ctrl.pathValue = targetPath;
    ctrl.pageValue = 1;
    ctrl.lastSelectedPath = null;
    if (hadRecursiveState) {
        ctrl.searchQuery = '';
        ctrl.rawSearchQuery = '';
        if (ctrl.hasSearchInputTarget) {
            ctrl.searchInputTarget.value = '';
        }
    }

    if (options.fromHistory && Number.isInteger(options.targetHistoryIndex)) {
        ctrl.historyIndex = options.targetHistoryIndex;
    }
    const currentEntry = ctrl.history[ctrl.historyIndex];
    if (!options.fromHistory && (!currentEntry || currentEntry.volume !== targetVolume || currentEntry.path !== targetPath)) {
        ctrl.history = ctrl.history.slice(0, ctrl.historyIndex + 1);
        ctrl.history.push({ volume: targetVolume, path: targetPath });
        if (ctrl.history.length > 50) {
            ctrl.history.shift();
        }
        ctrl.historyIndex = ctrl.history.length - 1;
    }

    if ((ctrl.selectedMap && ctrl.selectedMap.size > 0) || (ctrl._prevSelectedPaths && ctrl._prevSelectedPaths.size > 0)) {
        ctrl.clearSelection();
    }
    ctrl.syncTrashButton();
    ctrl.syncTrashToolbarState();
    ctrl.syncNavButtons();

    let expandedChanged = false;
    if (targetPath && ctrl.getCapabilities().showFolderTree !== false) {
        const cachedTree = ctrl.treeCache?.get?.(targetVolume);
        const byParent = Array.isArray(cachedTree) ? ctrl.getCachedTreeByParent(targetVolume, cachedTree) : null;
        const segs = targetPath.split('/').filter(Boolean);
        let acc = '';
        segs.forEach((seg, idx) => {
            acc = acc ? `${acc}/${seg}` : seg;
            const isLeafTarget = idx === segs.length - 1;
            if (isLeafTarget && byParent && (byParent.get(acc)?.length || 0) === 0) {
                return;
            }
            const expKey = `${targetVolume}::${acc}`;
            if (!ctrl.expandedFolders.has(expKey)) {
                ctrl.expandedFolders.add(expKey);
                expandedChanged = true;
            }
        });
    }

    if (ctrl.hasVolumeSelectTarget && (volumeChanged || ctrl.volumeSelectTarget.value !== targetVolume)) {
        ctrl.volumeSelectTarget.value = targetVolume;
        ctrl.volumeLabelValue = ctrl.volumeSelectTarget.options[ctrl.volumeSelectTarget.selectedIndex]?.text || targetVolume;
    }

    const key = ctrl.cacheKey(targetVolume, targetPath);
    if (!forceReload && !ctrl.dirCache.has(key) && ctrl._prefetchInFlight?.has?.(key)) {
        ctrl.dirRequestToken = (ctrl.dirRequestToken || 0) + 1;
        if (ctrl.abortController) {
            ctrl.abortController.abort();
            ctrl.abortController = null;
        }
        ctrl.setLoading(true, 'dir');
        try {
            await ctrl._prefetchInFlight.get(key);
        } catch (_) {
        } finally {
            if (!ctrl.isDisconnected && ctrl.navToken === navToken) {
                ctrl.setLoading(false, 'dir');
            }
        }
        if (ctrl.isDisconnected || ctrl.navToken !== navToken) {
            return null;
        }
    }
    const canFastSyncTree = !volumeChanged
        && !expandedChanged
        && Boolean(ctrl._sidebarTreeRendered)
        && ctrl.hasSidebarTarget
        && Boolean(ctrl.sidebarTarget.querySelector?.('[data-tree-node]'));

    const prefMeta = !forceReload ? ctrl._prefetchMeta?.get?.(key) : null;
    if (prefMeta) {
        ctrl._prefetchMeta.delete(key);
    }
    let resolvedKey = key;
    let effectiveVol = targetVolume;
    let effectivePath = targetPath;
    if (prefMeta && prefMeta.fallbackApplied && options.allowFallback) {
        effectiveVol = prefMeta.volume || targetVolume;
        effectivePath = prefMeta.resolvedPath || '';
        resolvedKey = ctrl.cacheKey(effectiveVol, effectivePath);
    }

    const cachedMeta = ctrl.dirMeta?.get?.(resolvedKey);
    const currentSearch = ctrl.rawSearchQuery || ctrl.searchQuery || '';
    const cachedPageValid = !cachedMeta?.serverPaginated || (
        cachedMeta.page === ctrl.pageValue
        && cachedMeta.perPage === Math.max(1, ctrl.perPageValue || 24)
        && cachedMeta.sortBy === (ctrl.sortByValue || 'name')
        && cachedMeta.sortDir === (ctrl.sortDirValue || 'asc')
        && cachedMeta.typeFilter === (ctrl.typeFilterValue || 'all')
        && cachedMeta.search === currentSearch
    );
    if (!forceReload && ctrl.dirCache.has(resolvedKey) && cachedPageValid) {
        ctrl.dirRequestToken = (ctrl.dirRequestToken || 0) + 1;
        if (ctrl.abortController) {
            ctrl.abortController.abort();
            ctrl.abortController = null;
            ctrl.setLoading(false, 'dir');
        }
        ctrl.navRollbackBase = null;
        const appliedPrefetchFallback = Boolean(prefMeta?.fallbackApplied && options.allowFallback);
        ctrl.lastFetchFallbackApplied = appliedPrefetchFallback;
        ctrl.lastFetchIncludedTree = Boolean(prefMeta?.includedTree);
        if (appliedPrefetchFallback) {
            ctrl.volumeValue = effectiveVol;
            ctrl.pathValue = effectivePath;
            if (ctrl.hasVolumeSelectTarget) {
                ctrl.volumeSelectTarget.value = effectiveVol;
            }
            reconcileFallbackNavigationState(ctrl, effectiveVol, prefMeta.requestedPath, effectivePath);
        }
        if (prefMeta?.volumeLabel) {
            ctrl.volumeLabelValue = prefMeta.volumeLabel;
        }
        if (prefMeta?.quota) {
            ctrl.renderQuota(prefMeta.quota);
        }
        if (options.persistLocation !== false) {
            ctrl.persistLastLocation(effectiveVol, effectivePath);
        }
        ctrl.renderBreadcrumbs(prefMeta?.breadcrumbs || ctrl.buildBreadcrumbs(effectivePath));
        ctrl.updatePerfBadge(prefMeta ? prefMeta.fromCache : true, prefMeta ? prefMeta.durationMs : 0.1);
        ctrl.applyClientView();
        if ((volumeChanged || appliedPrefetchFallback) && !ctrl.lastFetchIncludedTree && (!ctrl.treeCache?.has?.(effectiveVol) || appliedPrefetchFallback)) {
            await ctrl.refreshFullTree(appliedPrefetchFallback, appliedPrefetchFallback);
        } else if (volumeChanged || appliedPrefetchFallback || !canFastSyncTree) {
            ctrl.renderSidebarTree();
        } else {
            ctrl.syncActiveTreeNode(false);
        }
        return true;
    }

    const hadMemoryTree = Boolean(ctrl.treeCache?.has?.(targetVolume));
    if (volumeChanged && !hadMemoryTree && ctrl.showTreeValue && ctrl.treeCache) {
        const swrTree = ctrl.readSessionTree(targetVolume);
        if (swrTree) {
            ctrl.treeCache.set(targetVolume, ctrl.normalizeTreeFolders(swrTree.folders));
            if (swrTree.etag && ctrl.treeEtags) {
                ctrl.treeEtags.set(targetVolume, swrTree.etag);
            }
            ctrl.renderSidebarTree(false);
        }
    }

    const requestTreeInline = ctrl.showTreeValue && (volumeChanged || !hadMemoryTree);
    const loaded = await ctrl.fetchDirectory(
        targetVolume,
        targetPath,
        Boolean(options.silent),
        Boolean(options.serverRefresh),
        Boolean(options.allowFallback),
        requestTreeInline,
        options.persistLocation !== false,
    );
    if (!loaded) {
        if (loaded === null || ctrl.navToken !== navToken) {
            return null;
        }
        ctrl.navRollbackBase = null;
        ctrl.volumeValue = prevVolume;
        ctrl.volumeLabelValue = prevVolumeLabel;
        ctrl.pathValue = prevPath;
        ctrl.trashMode = prevTrashMode;
        ctrl.history = prevHistory;
        ctrl.historyIndex = prevHistoryIndex;
        if (ctrl.hasVolumeSelectTarget) {
            ctrl.volumeSelectTarget.value = prevVolume;
        }
        if (prevTrashMode && typeof ctrl.syncTrashUi === 'function') {
            ctrl.syncTrashUi();
        } else {
            ctrl.syncTrashButton();
            ctrl.syncTrashToolbarState();
            ctrl.renderBreadcrumbs(ctrl.buildBreadcrumbs(prevPath));
        }
        ctrl.syncNavButtons();
        ctrl.renderSidebarTree();
        return false;
    }
    if (ctrl.navToken === navToken) {
        ctrl.navRollbackBase = null;
    }
    if ((volumeChanged || ctrl.lastFetchFallbackApplied) && !ctrl.lastFetchIncludedTree) {
        await ctrl.refreshFullTree(Boolean(ctrl.lastFetchFallbackApplied), Boolean(ctrl.lastFetchFallbackApplied));
    } else if (canFastSyncTree && !ctrl.lastFetchFallbackApplied && !ctrl.lastFetchIncludedTree) {
        ctrl.syncActiveTreeNode(false);
    } else {
        ctrl.renderSidebarTree();
    }
    return true;
}

export async function refreshCurrent(ctrl) {
    if (ctrl.trashMode) {
        await ctrl.fetchTrash();
        return;
    }
    const tasks = [
        ctrl.refreshDirectoryAndTree({ serverRefresh: true }),
    ];
    if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady()) {
        ctrl.recursiveItems = null;
        ctrl._recursiveSearchCache?.clear?.();
        tasks.push(ctrl.fetchRecursiveSearch());
    }
    await Promise.all(tasks);
}

export async function refreshDirectoryAndTree(ctrl, { serverRefresh = false, allowFallback = false, syncActive = false, includeTree = null } = {}) {
    const wantsTree = includeTree !== false;
    const treeVisible = ctrl.showTreeValue !== false && ctrl.hasSidebarTarget !== false;
    const showTree = wantsTree && treeVisible;
    const ok = await ctrl.fetchDirectory(
        ctrl.volumeValue,
        ctrl.pathValue,
        false,
        serverRefresh,
        allowFallback,
        showTree,
    );
    if (ctrl.isDisconnected || ok === null) {
        return ok;
    }
    if (showTree) {
        if (ctrl.lastFetchIncludedTree) {
            ctrl.renderSidebarTree(false);
        } else if (ok) {
            await ctrl.refreshFullTree(true, serverRefresh);
        }
    } else if (wantsTree) {
        ctrl.treeCache.delete(ctrl.volumeValue);
    }
    if (syncActive && ok && !ctrl.lastFetchIncludedTree) {
        ctrl.syncActiveTreeNode(false);
    }
    return ok;
}

export async function completeFetchDirectory(ctrl, fetchPromise, controller, ctx) {
    const { volume, path, silent, expectedCacheKey, activeType, activeSearch, sortBy, sortDir, perPage, requestToken, persistLocation = true } = ctx;
    try {
        const res = await fetchPromise;
        if (res.status === 304 && ctrl.dirCache.has(expectedCacheKey)) {
            if (ctrl.isDisconnected || ctrl.trashMode || requestToken !== ctrl.dirRequestToken) {
                return null;
            }
            ctrl.volumeValue = volume || ctrl.volumeValue;
            ctrl.pathValue = path || '';
            if (persistLocation !== false) {
                ctrl.persistLastLocation(ctrl.volumeValue, ctrl.pathValue);
            }
            ctrl.renderBreadcrumbs(ctrl.buildBreadcrumbs(ctrl.pathValue));
            ctrl.updatePerfBadge(true, 0.1);
            ctrl.applyClientView();
            return true;
        }
        const data = await res.json().catch(() => ({}));
        if (ctrl.isDisconnected || ctrl.trashMode || requestToken !== ctrl.dirRequestToken) {
            return null;
        }
        if (!res.ok || !data.ok) {
            if (!silent) {
                ctrl.showStatus(data.error || ctrl.t('errors.load_dir'), 'danger');
            }
            return false;
        }

        const requestedPathBeforeFallback = path || '';
        ctrl.lastFetchFallbackApplied = Boolean(data.fallbackApplied);
        const committed = ctrl._commitDirectoryData(data, res, {
            fallbackVol: volume, activeType, activeSearch, sortBy, sortDir, perPage,
        });
        ctrl.volumeValue = committed.resolvedVol;
        ctrl.volumeLabelValue = data.volumeLabel || committed.resolvedVol;
        ctrl.pathValue = committed.resolvedPath;
        ctrl.pageValue = committed.pageNum;
        ctrl.lastFetchIncludedTree = committed.includedTree;

        if (ctrl.lastFetchFallbackApplied) {
            reconcileFallbackNavigationState(ctrl, ctrl.volumeValue, requestedPathBeforeFallback, ctrl.pathValue);
        }

        if (persistLocation !== false) {
            ctrl.persistLastLocation(ctrl.volumeValue, ctrl.pathValue);
        }

        if (data.quota) {
            ctrl.renderQuota(data.quota);
        }
        ctrl.renderBreadcrumbs(data.breadcrumbs || ctrl.buildBreadcrumbs(ctrl.pathValue));
        ctrl.updatePerfBadge(data.fromCache, data.durationMs);
        const hasActiveFilter = (ctrl.typeFilterValue && ctrl.typeFilterValue !== 'all')
            || Boolean(ctrl.rawSearchQuery || ctrl.searchQuery);
        if (data.serverPaginated && !data.filterApplied && hasActiveFilter && !(ctrl.recursiveSearch && ctrl.isRecursiveQueryReady())) {
            return ctrl.fetchServerPage(1);
        }
        ctrl.applyClientView();
        if (ctrl.lastFetchFallbackApplied) {
            ctrl.syncActiveTreeNode(false);
        }
        if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady() && ctrl.recursiveItems === null && !ctrl.searchAbortController) {
            ctrl.fetchRecursiveSearch();
        }
        return true;
    } catch (err) {
        if (ctrl.isDisconnected || err.name === 'AbortError' || requestToken !== ctrl.dirRequestToken) {
            return null;
        }
        if (!silent) {
            ctrl.showStatus(ctrl.t('errors.network'), 'danger');
        }
        return false;
    } finally {
        if (ctrl.abortController === controller) {
            ctrl.abortController = null;
            if (!ctrl.isDisconnected) {
                ctrl.setLoading(false, 'dir');
            }
        }
    }
}
