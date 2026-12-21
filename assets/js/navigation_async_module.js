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
    const rawData = await res.json().catch(() => ({}));
    const data = rawData && typeof rawData === 'object' && !Array.isArray(rawData) ? rawData : {};
    return { res, data };
}

function abortInFlightDirRequest(ctrl) {
    if (!ctrl.abortController) {
        return;
    }
    try {
        ctrl.abortController.abort();
    } catch (_) { }
    ctrl.abortController = null;
    ctrl.dirRequestToken = (ctrl.dirRequestToken || 0) + 1;
    if (!ctrl.isDisconnected) {
        ctrl.setLoading?.(false, 'dir');
    }
}

export async function fetchServerPage(ctrl, targetPage = 1, force = false, guard = null, skipEtag = false) {
    if (ctrl.isDisconnected || ctrl.trashMode || !ctrl.listUrlValue) {
        return null;
    }
    if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.()) {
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
    ctrl.cancelSearchTimers?.();
    const requestedVolume = ctrl.volumeValue || '';
    const requestedPath = ctrl.pathValue || '';
    const requestedProfile = ctrl.profileValue || '';
    const requestedLocale = ctrl.localeValue || '';
    const requestedPerPage = Math.max(1, ctrl.perPageValue || 24);
    const requestedSortBy = ctrl.sortByValue || 'name';
    const requestedSortDir = ctrl.sortDirValue || 'asc';
    const requestedType = ctrl.typeFilterValue || 'all';
    const requestedSearch = ctrl.rawSearchQuery || ctrl.searchQuery || '';
    const params = new URLSearchParams({
        profile: requestedProfile,
        volume: requestedVolume,
        path: requestedPath,
        locale: requestedLocale,
        page: String(Math.max(1, targetPage)),
        perPage: String(requestedPerPage),
        sortBy: requestedSortBy,
        sortDir: requestedSortDir,
        type: requestedType,
        search: requestedSearch,
        compact: '1',
    });

    const hasServerPageDrift = () => (
        (ctrl.profileValue || '') !== requestedProfile
        || (ctrl.localeValue || '') !== requestedLocale
        || (ctrl.volumeValue || '') !== requestedVolume
        || (ctrl.pathValue || '') !== requestedPath
        || Math.max(1, ctrl.perPageValue || 24) !== requestedPerPage
        || (ctrl.sortByValue || 'name') !== requestedSortBy
        || (ctrl.sortDirValue || 'asc') !== requestedSortDir
        || (ctrl.typeFilterValue || 'all') !== requestedType
        || (ctrl.rawSearchQuery || ctrl.searchQuery || '') !== requestedSearch
    );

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
        ctrl.navRollbackBase = null;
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
    const requestToken = preMintedToken !== null ? preMintedToken : (ctrl.dirRequestToken = (ctrl.dirRequestToken || 0) + 1);
    ctrl.setLoading(true, 'dir');
    try {
        const reqHeaders = { 'X-Requested-With': 'XMLHttpRequest' };
        const cachedPageEtag = !skipEtag && ctrl._serverPageCache?.has(pageCacheKey)
            ? ctrl._serverPageEtags?.get(pageCacheKey)
            : null;
        if (cachedPageEtag) {
            reqHeaders['If-None-Match'] = cachedPageEtag;
        }
        const listSep = ctrl.listUrlValue.includes('?') ? '&' : '?';
        const { res, data } = await fetchListJson(`${ctrl.listUrlValue}${listSep}${queryStr}`, controller.signal, reqHeaders);
        if (res.status === 304) {
            if (ctrl.isDisconnected || ctrl.trashMode || requestToken !== ctrl.dirRequestToken || (ctrl.profileValue || '') !== requestedProfile || (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.())) {
                return null;
            }
            if (ctrl._serverPageCache?.has(pageCacheKey)) {
                if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.()) {
                    return null;
                }
                if (hasServerPageDrift()) {
                    if (ctrl.serverSearchTimer || ctrl.recursiveTimer) {
                        return null;
                    }
                    if ((ctrl.profileValue || '') === requestedProfile && (ctrl.volumeValue || '') === requestedVolume && (ctrl.pathValue || '') === requestedPath) {
                        return fetchServerPage(ctrl, 1, false, { ...guard, requestToken: undefined, dirRequestToken: undefined, volume: requestedVolume, path: requestedPath });
                    }
                    return null;
                }
                const cachedPage = ctrl._serverPageCache.get(pageCacheKey);
                ctrl.navRollbackBase = null;
                ctrl.setDirCache(cachedPage.activeKey, cachedPage.items);
                ctrl.dirEtags?.delete?.(cachedPage.activeKey);
                ctrl.pageValue = cachedPage.meta.page;
                ctrl.dirMeta?.set(cachedPage.activeKey, cachedPage.meta);
                ctrl.updatePerfBadge(true, 0.1);
                ctrl.applyClientView();
                return true;
            }
            ctrl._serverPageEtags?.delete?.(pageCacheKey);
            if (!skipEtag) {
                return fetchServerPage(ctrl, targetPage, force, { ...guard, requestToken, volume: requestedVolume, path: requestedPath }, true);
            }
            ctrl.showStatus(ctrl.t('errors.load_dir'), 'danger');
            return false;
        }
        if (ctrl.isDisconnected || ctrl.trashMode || requestToken !== ctrl.dirRequestToken || (ctrl.profileValue || '') !== requestedProfile) {
            return null;
        }
        if (!res.ok || !data?.ok) {
            if ((ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.()) || hasServerPageDrift()) {
                return null;
            }
            ctrl.showStatus(data?.error || ctrl.t('errors.load_dir'), 'danger');
            return false;
        }
        const resolvedVol = typeof data.volume === 'string' ? data.volume : requestedVolume;
        const resolvedPath = data.path ?? requestedPath;
        const resolvedItems = ctrl.expandCompactItems(data.items || [], data.urlBases || null, resolvedVol);
        const activeKey = ctrl.cacheKey(resolvedVol, resolvedPath);
        const resolvedPage = Number(data.page || targetPage || 1);
        const pageMeta = {
            serverPaginated: true,
            total: Number(data.total ?? resolvedItems.length),
            page: resolvedPage,
            perPage: Number(data.perPage || requestedPerPage),
            totalPages: Number(data.totalPages || 1),
            sortBy: requestedSortBy,
            sortDir: requestedSortDir,
            typeFilter: requestedType,
            search: requestedSearch,
        };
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
            } else {
                ctrl._serverPageEtags?.delete?.(pageCacheKey);
            }
        }
        ctrl._invalidateHydratedSnapshot?.(resolvedVol, [resolvedPath], false);
        if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.()) {
            return null;
        }
        if (hasServerPageDrift()) {
            if (ctrl.serverSearchTimer || ctrl.recursiveTimer) {
                return null;
            }
            if ((ctrl.profileValue || '') === requestedProfile && (ctrl.volumeValue || '') === requestedVolume && (ctrl.pathValue || '') === requestedPath) {
                return fetchServerPage(ctrl, 1, false, { ...guard, requestToken: undefined, dirRequestToken: undefined, volume: requestedVolume, path: requestedPath });
            }
            return null;
        }
        ctrl.navRollbackBase = null;
        ctrl.setDirCache(activeKey, resolvedItems);
        ctrl.dirEtags?.delete?.(activeKey);
        ctrl.pageValue = resolvedPage;
        if (ctrl.dirMeta) {
            ctrl.dirMeta.set(activeKey, pageMeta);
        }
        ctrl.updatePerfBadge(data.fromCache, data.durationMs);
        ctrl.applyClientView();
        return true;
    } catch (err) {
        if (ctrl.isDisconnected || err.name === 'AbortError' || requestToken !== ctrl.dirRequestToken || (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.()) || hasServerPageDrift()) {
            return null;
        }
        ctrl.showStatus(ctrl.t('errors.network'), 'danger');
        return false;
    } finally {
        if (ctrl.abortController === controller) {
            ctrl.abortController = null;
            ctrl._activeDirFetchKey = null;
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
    const startedRecursive = Boolean(ctrl.recursiveSearch || requireRecursive);
    ctrl.ensureOverlayCssLoaded?.();
    const requestedProfile = ctrl.profileValue || '';
    const requestedVolume = ctrl.volumeValue;
    const requestedPath = ctrl.pathValue;
    const typeFilter = ctrl.typeFilterValue || 'all';
    const locale = ctrl.localeValue || '';
    const recCacheKey = `${requestedProfile}|${requestedVolume || ''}|${requestedPath || ''}|${typeFilter}|${locale}|${effectiveQuery}`;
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
        profile: requestedProfile,
        volume: requestedVolume || '',
        path: requestedPath || '',
        locale,
        recursive: '1',
        compact: '1',
        search: effectiveQuery,
        type: typeFilter,
    });

    try {
        const recSep = ctrl.listUrlValue.includes('?') ? '&' : '?';
        const { res, data } = await fetchListJson(`${ctrl.listUrlValue}${recSep}${params.toString()}`, controller.signal);
        if (
            ctrl.isDisconnected
            || controller.signal.aborted
            || searchToken !== ctrl.searchRequestToken
            || requestedProfile !== (ctrl.profileValue || '')
            || locale !== (ctrl.localeValue || '')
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
        const resolvedVol = typeof data.volume === 'string' ? data.volume : requestedVolume;
        const resolved = ctrl.expandCompactItems(Array.isArray(data.items) ? data.items : [], data.urlBases || null, resolvedVol);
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
        if (
            (startedRecursive && !ctrl.recursiveSearch)
            || effectiveQuery !== (ctrl.rawSearchQuery || ctrl.searchQuery)
            || typeFilter !== (ctrl.typeFilterValue || 'all')
        ) {
            return;
        }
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
            const active = btn.dataset.filter === filter;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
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
    const hadTreeSearch = Boolean(ctrl.treeSearchQuery || (ctrl.hasTreeSearchWrapTarget && ctrl.treeSearchWrapTarget.value));
    ctrl.treeSearchQuery = '';
    if (ctrl.hasTreeSearchWrapTarget) {
        ctrl.treeSearchWrapTarget.value = '';
    }
    if (hadTreeSearch) {
        ctrl._sidebarTreeRendered = false;
    }

    const wasTrash = Boolean(ctrl.trashMode);
    if (wasTrash) {
        ctrl._pendingTrashEnter = false;
        ctrl._trashToggleToken = (ctrl._trashToggleToken || 0) + 1;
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
    } else if (ctrl._pendingTrashEnter) {
        ctrl._pendingTrashEnter = false;
        ctrl._trashToggleToken = (ctrl._trashToggleToken || 0) + 1;
    }

    const detail = event?.detail || {};
    if (typeof detail.multiple === 'boolean') {
        ctrl.multipleValue = detail.multiple;
    }
    if (typeof detail.mode === 'string' && detail.mode !== '') {
        ctrl.modeValue = detail.mode;
    }
    ctrl.syncSelectionUi(true, true);
    const trimmedDetailLocale = typeof detail.locale === 'string' ? detail.locale.trim() : '';
    if (trimmedDetailLocale !== '' && trimmedDetailLocale !== ctrl.localeValue) {
        ctrl.localeValue = trimmedDetailLocale;
        ctrl._fullI18nHydrated = false;
        ctrl._fullI18nFailedAt = 0;
        if (ctrl._jsonValueOverrides && typeof ctrl._jsonValueOverrides === 'object') {
            delete ctrl._jsonValueOverrides.i18nValue;
        }
        if (ctrl._jsonValueCache && typeof ctrl._jsonValueCache === 'object') {
            delete ctrl._jsonValueCache.i18nValue;
        }
        if (typeof ctrl.i18nUrlValue === 'string' && ctrl.i18nUrlValue !== '') {
            try {
                const origin = (typeof window !== 'undefined' && window.location?.origin && window.location.origin !== 'null')
                    ? window.location.origin
                    : 'https://local.invalid';
                const base = (!ctrl.i18nUrlValue.startsWith('/') && origin !== 'https://local.invalid' && window.location?.href)
                    ? window.location.href
                    : origin;
                const parsed = new URL(ctrl.i18nUrlValue, base);
                parsed.searchParams.set('locale', detail.locale.trim());
                ctrl.i18nUrlValue = /^[a-z][a-z0-9+.-]*:/i.test(ctrl.i18nUrlValue)
                    ? parsed.toString()
                    : `${parsed.pathname}${parsed.search}${parsed.hash}`;
            } catch (_) { }
        }
        ctrl._collator = null;
        ctrl._collatorLocale = null;
        ctrl._intlCache?.clear?.();
        ctrl.imageDimsCache?.clear?.();
    }
    ctrl.syncLocaleAttributes();
    ctrl.syncSortDirButton();
    const ds = ctrl.element?.dataset;
    if (typeof detail.explicitVolume === 'boolean') {
        ctrl.explicitVolumeRequested = detail.explicitVolume;
    } else if (detail.volume) {
        ctrl.explicitVolumeRequested = true;
    }
    if (typeof detail.volume === 'string') {
        ctrl.initialVolume = detail.volume || ctrl.defaultVolume || ctrl.volumeValue || '';
        if (ds) {
            ds.explicitVolume = detail.volume !== '' ? '1' : '0';
            ds.requestedVolume = detail.volume;
        }
    } else if (ds && typeof detail.explicitVolume === 'boolean') {
        ds.explicitVolume = detail.explicitVolume ? '1' : '0';
    }
    const explicitDetailPath = detail.explicitPath === true || (detail.explicitPath === undefined && typeof detail.path === 'string');
    if (explicitDetailPath && typeof detail.path === 'string') {
        ctrl.initialPath = detail.path;
        if (ds) {
            ds.requestedPath = detail.path;
        }
    }
    if (typeof detail.type === 'string' && detail.type !== '') {
        ctrl.initialTypeFilter = detail.type;
        if (ds) {
            ds.requestedType = detail.type;
        }
    }

    const requestedType = detail.type || ctrl.initialTypeFilter || 'all';
    const hadTypeChange = Boolean(ctrl.typeFilterValue && ctrl.typeFilterValue !== requestedType);
    if (ctrl.typeFilterValue !== requestedType) {
        ctrl.typeFilterValue = requestedType;
        syncTypeFilterControl(ctrl, requestedType);
    }
    if (requestedType !== 'all' && typeof ctrl.ensureFullI18nLoaded === 'function') {
        const curI18n = ctrl.getI18n?.() || {};
        if (!curI18n['empty.filtered'] || !curI18n['actions.clear_filters']) {
            const i18nOpenToken = openToken;
            ctrl.ensureFullI18nLoaded().then(() => {
                if (
                    !ctrl.isDisconnected
                    && !ctrl.trashMode
                    && !ctrl._pendingTrashEnter
                    && !ctrl.navRollbackBase
                    && (i18nOpenToken === undefined || ctrl._dialogOpenToken === i18nOpenToken)
                ) {
                    ctrl.applyClientView?.();
                }
            }).catch(() => {});
        }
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
    if (explicitDetailPath && typeof detail.path === 'string') {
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

    if (hadTreeSearch && expectedVolume === ctrl.volumeValue) {
        ctrl.renderSidebarTree?.(false);
    }

    if (expectedVolume !== ctrl.volumeValue || expectedPath !== ctrl.pathValue) {
        const navPromise = ctrl.navigateTo(expectedPath, expectedVolume, false, { silent: true, allowFallback: true, persistLocation: !hasExplicitDetailPath });
        const expectedNavToken = ctrl.navToken;
        const expectedTrashToken = ctrl._trashToggleToken || 0;
        const expectedFilterToken = ctrl._filterActionToken || 0;
        const navOk = await navPromise;
        if (
            (!wasTrash && !hadSearch && !hadTypeChange)
            || navOk !== false
            || ctrl.isDisconnected
            || ctrl.trashMode
            || ctrl._pendingTrashEnter
            || (openToken !== undefined && ctrl._dialogOpenToken !== openToken)
            || ctrl.navToken !== expectedNavToken
            || (ctrl._trashToggleToken || 0) !== expectedTrashToken
            || (ctrl._filterActionToken || 0) !== expectedFilterToken
        ) {
            return;
        }
    }

    if (hadSearch || hadTypeChange) {
        ctrl.pageValue = 1;
    }

    const startNavToken = ctrl.navToken;
    const startTrashToken = ctrl._trashToggleToken || 0;
    const startFilterToken = ctrl._filterActionToken || 0;
    const isStale = () => (
        ctrl.isDisconnected
        || ctrl.trashMode
        || ctrl._pendingTrashEnter
        || (openToken !== undefined && ctrl._dialogOpenToken !== openToken)
        || ctrl.navToken !== startNavToken
        || (ctrl._trashToggleToken || 0) !== startTrashToken
        || (ctrl._filterActionToken || 0) !== startFilterToken
    );

    const activeKey = typeof ctrl.cacheKey === 'function' ? ctrl.cacheKey(ctrl.volumeValue, ctrl.pathValue) : null;
    const dirMissed = Boolean(activeKey !== null && ctrl.dirCache && !ctrl.dirCache.has(activeKey) && ctrl.listUrlValue);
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

    if (wasTrash) {
        const meta = activeKey !== null ? ctrl.dirMeta?.get(activeKey) : null;
        const driftTargetPage = getServerPageMetaDriftTarget(ctrl, activeKey);
        const targetPage = driftTargetPage ?? (meta?.serverPaginated && (hadSearch || hadTypeChange) ? 1 : null);
        if (targetPage !== null && typeof ctrl.fetchServerPage === 'function') {
            ctrl.pageValue = targetPage;
            const pageOk = await ctrl.fetchServerPage(targetPage);
            if (isStale() || pageOk !== false) {
                return;
            }
        }
        ctrl.applyClientView();
        return;
    }

    const driftTargetPage = getServerPageMetaDriftTarget(ctrl, activeKey);
    if (driftTargetPage !== null && typeof ctrl.fetchServerPage === 'function') {
        ctrl.pageValue = driftTargetPage;
        const pageOk = await ctrl.fetchServerPage(driftTargetPage);
        if (isStale() || pageOk !== false) {
            return;
        }
        ctrl.applyClientView();
        return;
    }

    if (hadSearch || hadTypeChange) {
        if (ctrl.isServerPaginatedDirectory?.()) {
            const pageOk = await ctrl.fetchServerPage(1);
            if (isStale() || pageOk !== false) {
                return;
            }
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
        if (!deferredInitialRender || ctrl.isDisconnected || ctrl.trashMode || ctrl._pendingTrashEnter) {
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
                if (ok === false && !ctrl.isDisconnected && !ctrl.trashMode && !ctrl._pendingTrashEnter && ctrl.profileValue === expectedProfile && ctrl.navToken === tokenBeforeRestore + 1) {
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
                if (ok === false && !ctrl.isDisconnected && !ctrl.trashMode && !ctrl._pendingTrashEnter && ctrl.profileValue === expectedProfile && ctrl.navToken === tokenBeforeRestore + 1) {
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
                const active = btn.dataset.filter === 'all';
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        }
    }
    if (ctrl.navRollbackBase) {
        return;
    }
    if (ctrl.isServerPaginatedDirectory()) {
        ctrl.fetchServerPage(1);
        return;
    }
    ctrl.applyClientView();
}

export async function setTypeFilter(ctrl, filter) {
    ctrl.cancelSearchTimers?.();
    if (ctrl.recursiveTimer) {
        clearTimeout(ctrl.recursiveTimer);
        ctrl.recursiveTimer = null;
    }
    const wasTrash = ctrl.trashMode;
    ctrl.typeFilterValue = filter;
    ctrl.pageValue = 1;

    if (ctrl.hasTypeFiltersTarget) {
        if (ctrl.typeFiltersTarget.tagName === 'SELECT') {
            ctrl.typeFiltersTarget.value = filter;
        } else {
            ctrl.typeFiltersTarget.querySelectorAll('button').forEach((btn) => {
                const active = btn.dataset.filter === filter;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        }
    }
    if (wasTrash) {
        ctrl.cancelRecursiveSearch?.();
        await ctrl.exitTrashAndRestoreView();
        return;
    }
    if (ctrl.navRollbackBase) {
        if (ctrl.recursiveSearch) {
            ctrl.recursiveItems = null;
        }
        return;
    }
    if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady()) {
        abortInFlightDirRequest(ctrl);
        await ctrl.fetchRecursiveSearch();
        return;
    }
    if (ctrl.isServerPaginatedDirectory()) {
        await ctrl.fetchServerPage(1);
        return;
    }
    ctrl.applyClientView();
}

export async function toggleRecursiveSearch(ctrl, nextState = null) {
    ctrl.cancelSearchTimers?.();
    ctrl.recursiveSearch = typeof nextState === 'boolean' ? nextState : !ctrl.recursiveSearch;
    if (ctrl.hasRecursiveSearchBtnTarget) {
        ctrl.recursiveSearchBtnTarget.classList.toggle('is-active', ctrl.recursiveSearch);
        ctrl.recursiveSearchBtnTarget.setAttribute?.('aria-pressed', ctrl.recursiveSearch ? 'true' : 'false');
    }
    ctrl.pageValue = 1;
    if (!ctrl.recursiveSearch) {
        ctrl.cancelSearchTimers?.();
        ctrl.cancelRecursiveSearch();
        if (!ctrl.trashMode && !ctrl.navRollbackBase) {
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
        ctrl.cancelRecursiveSearch?.();
        if (queryReady) {
            ctrl.ensureOverlayCssLoaded?.();
        }
        await ctrl.exitTrashAndRestoreView();
        return;
    }
    if (ctrl.navRollbackBase) {
        if (queryReady) {
            ctrl.ensureOverlayCssLoaded?.();
        }
        return;
    }
    if (queryReady) {
        abortInFlightDirRequest(ctrl);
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
        if (ctrl.isRecursiveQueryReady()) {
            if (ctrl.navRollbackBase) {
                ctrl.recursiveItems = null;
                return;
            }
            if (!ctrl.trashMode) {
                abortInFlightDirRequest(ctrl);
            }
            ctrl.recursiveTimer = setTimeout(() => {
                ctrl.recursiveTimer = null;
                if (!ctrl.isDisconnected && !ctrl.navRollbackBase) {
                    if (ctrl.trashMode) {
                        ctrl.cancelRecursiveSearch?.();
                        ctrl.exitTrashAndRestoreView();
                        return;
                    }
                    abortInFlightDirRequest(ctrl);
                    ctrl.fetchRecursiveSearch();
                }
            }, 280);
        } else {
            ctrl.cancelSearchTimers?.();
            ctrl.cancelRecursiveSearch();
            if (wasTrash) {
                await ctrl.exitTrashAndRestoreView();
            } else if (ctrl.navRollbackBase) {
                return;
            } else if (ctrl.isServerPaginatedDirectory?.()) {
                ctrl.fetchServerPage(1);
            } else {
                ctrl.scheduleCoalescedRender('_searchRenderRaf', () => {
                    if (!ctrl.navRollbackBase && !ctrl.trashMode) {
                        ctrl.applyClientView();
                    }
                });
            }
        }
        return;
    }
    if (wasTrash) {
        await ctrl.exitTrashAndRestoreView();
        return;
    }
    if (ctrl.navRollbackBase) {
        return;
    }
    if (ctrl.isServerPaginatedDirectory()) {
        if (ctrl.serverSearchTimer) {
            clearTimeout(ctrl.serverSearchTimer);
            ctrl.serverSearchTimer = null;
        }
        ctrl.serverSearchTimer = setTimeout(() => {
            ctrl.serverSearchTimer = null;
            if (!ctrl.isDisconnected && !ctrl.trashMode && !ctrl.navRollbackBase && ctrl.isServerPaginatedDirectory?.()) {
                ctrl.fetchServerPage(1);
            }
        }, 220);
        return;
    }
    if (ctrl.searchQuery !== '' && ctrl.getActiveItemList().length >= 48) {
        ctrl._clientSearchTimer = setTimeout(() => {
            ctrl._clientSearchTimer = null;
            if (!ctrl.isDisconnected && !ctrl.trashMode && !ctrl.navRollbackBase) {
                ctrl.scheduleCoalescedRender('_searchRenderRaf', () => {
                    if (!ctrl.navRollbackBase && !ctrl.trashMode) {
                        ctrl.applyClientView();
                    }
                });
            }
        }, 90);
        return;
    }
    ctrl.scheduleCoalescedRender('_searchRenderRaf', () => {
        if (!ctrl.navRollbackBase && !ctrl.trashMode) {
            ctrl.applyClientView();
        }
    });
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
        ctrl._nativeFsToken = (ctrl._nativeFsToken || 0) + 1;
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
        const nativeFsToken = (ctrl._nativeFsToken = (ctrl._nativeFsToken || 0) + 1);
        Promise.resolve(ctrl.element.requestFullscreen()).then(() => {
            if (nativeFsToken !== ctrl._nativeFsToken) {
                if ((ctrl.isDisconnected || (!ctrl.isFullscreen && !ctrl._pendingFullscreen))
                    && typeof document !== 'undefined'
                    && document.fullscreenElement === ctrl.element
                    && typeof document.exitFullscreen === 'function') {
                    Promise.resolve(document.exitFullscreen()).catch(() => { });
                }
                return;
            }
            if (ctrl.isDisconnected || (!ctrl.isFullscreen && !ctrl._pendingFullscreen) || fsToken !== ctrl._fsToken) {
                ctrl.usingNativeFullscreen = false;
                ctrl._detachFullscreenListener();
                if (typeof document !== 'undefined' && document.fullscreenElement === ctrl.element && typeof document.exitFullscreen === 'function') {
                    Promise.resolve(document.exitFullscreen()).catch(() => { });
                }
            }
        }).catch(() => {
            if (nativeFsToken !== ctrl._nativeFsToken) {
                return;
            }
            if (typeof document === 'undefined' || document.fullscreenElement !== ctrl.element) {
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
            ctrl._nativeFsToken = (ctrl._nativeFsToken || 0) + 1;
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
                if (ctrl._fsToken !== fsToken) {
                    return;
                }
                if (ctrl.isDisconnected) {
                    ctrl._pendingFullscreen = false;
                    return;
                }
                applyInlineFullscreen();
            }).catch(() => {
                if (ctrl._fsToken !== fsToken) {
                    return;
                }
                if (ctrl.isDisconnected) {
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
    if (ctrl.trashMode) {
        return;
    }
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
    if (typeof ctrl._applySortOrPerPageView === 'function') {
        ctrl._applySortOrPerPageView();
        return;
    }
    if (ctrl.navRollbackBase) {
        return;
    }
    if (
        ctrl.recursiveSearch
        && ctrl.isRecursiveQueryReady?.()
        && ctrl.recursiveItems === null
        && !ctrl.searchAbortController
        && !ctrl.recursiveTimer
        && ctrl.listUrlValue
    ) {
        abortInFlightDirRequest(ctrl);
        ctrl.ensureOverlayCssLoaded?.();
        ctrl.fetchRecursiveSearch?.();
        return;
    }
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
                if (ctrl.trashMode || ctrl.navRollbackBase) {
                    return;
                }
                ctrl._cancelPendingTrashEnter?.();
                const prevPage = ctrl.pageValue;
                const startNav = ctrl.navToken;
                const prevFilterToken = ctrl._filterActionToken || 0;
                const prevBase = ctrl._serverPageRollbackBase;
                const rollbackPage = (
                    prevBase
                    && prevBase.navToken === startNav
                    && prevBase.filterToken === prevFilterToken
                ) ? prevBase.page : prevPage;
                const reqToken = (ctrl._filterActionToken = prevFilterToken + 1);
                ctrl.pageValue = targetPage;
                if (ctrl.isServerPaginatedDirectory()) {
                    ctrl._serverPageRollbackBase = { page: rollbackPage, navToken: startNav, filterToken: reqToken };
                    Promise.resolve(ctrl.fetchServerPage(targetPage)).then((ok) => {
                        if (ctrl._serverPageRollbackBase?.filterToken === reqToken && ok !== null) {
                            ctrl._serverPageRollbackBase = null;
                        }
                        if (
                            ok === false
                            && !ctrl.isDisconnected
                            && !ctrl.trashMode
                            && !ctrl.navRollbackBase
                            && ctrl.navToken === startNav
                            && ctrl._filterActionToken === reqToken
                            && ctrl.pageValue === targetPage
                        ) {
                            ctrl.pageValue = rollbackPage;
                        }
                    }).catch(() => { });
                } else {
                    ctrl._serverPageRollbackBase = null;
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
                if (ctrl.trashMode || ctrl.navRollbackBase) {
                    return;
                }
                ctrl._cancelPendingTrashEnter?.();
                const prevPage = ctrl.pageValue;
                const startNav = ctrl.navToken;
                const prevFilterToken = ctrl._filterActionToken || 0;
                const prevBase = ctrl._serverPageRollbackBase;
                const rollbackPage = (
                    prevBase
                    && prevBase.navToken === startNav
                    && prevBase.filterToken === prevFilterToken
                ) ? prevBase.page : prevPage;
                const reqToken = (ctrl._filterActionToken = prevFilterToken + 1);
                ctrl.pageValue = clamped;
                if (ctrl.isServerPaginatedDirectory()) {
                    ctrl._serverPageRollbackBase = { page: rollbackPage, navToken: startNav, filterToken: reqToken };
                    Promise.resolve(ctrl.fetchServerPage(clamped)).then((ok) => {
                        if (ctrl._serverPageRollbackBase?.filterToken === reqToken && ok !== null) {
                            ctrl._serverPageRollbackBase = null;
                        }
                        if (
                            ok === false
                            && !ctrl.isDisconnected
                            && !ctrl.trashMode
                            && !ctrl.navRollbackBase
                            && ctrl.navToken === startNav
                            && ctrl._filterActionToken === reqToken
                            && ctrl.pageValue === clamped
                        ) {
                            ctrl.pageValue = rollbackPage;
                            if (jumpInput.isConnected !== false) {
                                jumpInput.value = ctrl.formatNumber(rollbackPage, false);
                            }
                        }
                    }).catch(() => { });
                } else {
                    ctrl._serverPageRollbackBase = null;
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

function getServerPageMetaDriftTarget(ctrl, cacheKey) {
    const meta = cacheKey ? ctrl.dirMeta?.get?.(cacheKey) : null;
    if (!meta?.serverPaginated || (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.())) {
        return null;
    }
    const currentType = ctrl.typeFilterValue || 'all';
    const currentSearch = ctrl.rawSearchQuery || ctrl.searchQuery || '';
    const filterOrSortDrift = (meta.typeFilter || 'all') !== currentType
        || (meta.search || '') !== currentSearch
        || (meta.sortBy || 'name') !== (ctrl.sortByValue || 'name')
        || (meta.sortDir || 'asc') !== (ctrl.sortDirValue || 'asc')
        || Number(meta.perPage || 24) !== Number(ctrl.perPageValue || 24);
    if (filterOrSortDrift) {
        return 1;
    }
    const targetPage = Number(ctrl.pageValue || 1);
    if (Number(meta.page || 1) !== targetPage) {
        return targetPage;
    }
    return null;
}

export async function navigateTo(ctrl, targetPath, targetVolume, forceReload, options, navToken, hadRecursiveState) {
    if (!ctrl.navRollbackBase) {
        ctrl.navRollbackBase = {
            volume: ctrl.volumeValue,
            volumeLabel: ctrl.volumeLabelValue,
            path: ctrl.pathValue,
            page: ctrl.pageValue,
            trashMode: ctrl.trashMode,
            clearedSearch: Boolean(hadRecursiveState),
            searchQuery: ctrl.searchQuery || '',
            rawSearchQuery: ctrl.rawSearchQuery || '',
            history: ctrl.history.slice(),
            historyIndex: ctrl.historyIndex,
        };
    }
    const base = ctrl.navRollbackBase;
    const prevVolume = base.volume;
    const prevVolumeLabel = base.volumeLabel;
    const prevPath = base.path;
    const prevPage = base.page ?? 1;
    const prevTrashMode = base.trashMode;
    const prevClearedSearch = Boolean(base.clearedSearch);
    const prevSearchQuery = base.searchQuery || '';
    const prevRawSearchQuery = base.rawSearchQuery || '';
    const prevHistory = base.history.slice();
    const prevHistoryIndex = base.historyIndex;

    const volumeChanged = targetVolume !== ctrl.volumeValue || targetVolume !== prevVolume;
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
        const waitRequestToken = (ctrl.dirRequestToken = (ctrl.dirRequestToken || 0) + 1);
        if (ctrl.abortController) {
            ctrl.abortController.abort();
            ctrl.abortController = null;
        }
        ctrl.setLoading(true, 'dir');
        try {
            await ctrl._prefetchInFlight.get(key);
        } catch (_) {
        } finally {
            if (!ctrl.isDisconnected && ctrl.dirRequestToken === waitRequestToken) {
                ctrl.setLoading(false, 'dir');
            }
        }
        if (ctrl.isDisconnected || ctrl.navToken !== navToken || ctrl.dirRequestToken !== waitRequestToken) {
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
        effectiveVol = typeof prefMeta.volume === 'string' ? prefMeta.volume : targetVolume;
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
        }
        if (!ctrl.isDisconnected) {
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
        if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.() && ctrl.recursiveItems === null && !ctrl.searchAbortController && !ctrl.recursiveTimer) {
            ctrl.fetchRecursiveSearch?.();
        }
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
        ctrl.pageValue = prevPage;
        ctrl.trashMode = prevTrashMode;
        if (prevClearedSearch) {
            ctrl.searchQuery = prevSearchQuery;
            ctrl.rawSearchQuery = prevRawSearchQuery;
            if (ctrl.hasSearchInputTarget) {
                ctrl.searchInputTarget.value = ctrl.rawSearchQuery;
            }
        }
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
        if (!prevTrashMode) {
            const prevKey = typeof ctrl.cacheKey === 'function' ? ctrl.cacheKey(prevVolume, prevPath) : null;
            const driftTargetPage = getServerPageMetaDriftTarget(ctrl, prevKey);
            if (driftTargetPage !== null && typeof ctrl.fetchServerPage === 'function') {
                ctrl.pageValue = driftTargetPage;
                ctrl.fetchServerPage(driftTargetPage);
            } else if (prevKey && ctrl.dirCache?.has?.(prevKey)) {
                ctrl.applyClientView?.();
            }
            if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady?.() && ctrl.recursiveItems === null && !ctrl.searchAbortController && !ctrl.recursiveTimer) {
                ctrl.fetchRecursiveSearch?.();
            }
        }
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
    if (!ok && ctrl.navRollbackBase) {
        ctrl._restoreNavRollbackBase?.(true, true);
        return false;
    }
    if (showTree) {
        if (ctrl.lastFetchIncludedTree) {
            ctrl.renderSidebarTree(false);
        } else if (ok) {
            await ctrl.refreshFullTree(true, serverRefresh);
        }
    } else if (wantsTree && ok) {
        ctrl.treeCache.delete(ctrl.volumeValue);
    }
    if (syncActive && ok && !ctrl.lastFetchIncludedTree) {
        ctrl.syncActiveTreeNode(false);
    }
    return ok;
}

export async function completeFetchDirectory(ctrl, fetchPromise, controller, ctx) {
    const { volume, path, silent, expectedCacheKey, activeType, activeSearch, sortBy, sortDir, perPage, requestToken, persistLocation = true, serverRefresh = false, allowFallback = false, includeTree = false } = ctx;
    const startNavToken = ctrl.navToken;
    try {
        const res = await fetchPromise;
        if (res.status === 304) {
            if (ctrl.isDisconnected || ctrl.trashMode || requestToken !== ctrl.dirRequestToken) {
                return null;
            }
            if (ctrl.dirCache.has(expectedCacheKey)) {
                ctrl.navRollbackBase = null;
                ctrl.volumeValue = typeof volume === 'string' ? volume : ctrl.volumeValue;
                ctrl.pathValue = path || '';
                ctrl.renderBreadcrumbs(ctrl.buildBreadcrumbs(ctrl.pathValue));
                ctrl.updatePerfBadge(true, 0.1);
                const driftTargetPage = getServerPageMetaDriftTarget(ctrl, expectedCacheKey);
                if (driftTargetPage !== null && typeof ctrl.fetchServerPage === 'function' && !ctrl.serverSearchTimer && !ctrl.recursiveTimer) {
                    ctrl.pageValue = driftTargetPage;
                    const pageOk = await ctrl.fetchServerPage(driftTargetPage);
                    if (ctrl.isDisconnected || ctrl.trashMode || ctrl.navToken !== startNavToken) {
                        return null;
                    }
                    if (pageOk === false) {
                        return false;
                    }
                    if (persistLocation !== false) {
                        ctrl.persistLastLocation(ctrl.volumeValue, ctrl.pathValue);
                    }
                    return true;
                }
                if (persistLocation !== false) {
                    ctrl.persistLastLocation(ctrl.volumeValue, ctrl.pathValue);
                }
                if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady() && ctrl.recursiveItems === null) {
                    if (!ctrl.searchAbortController && !ctrl.recursiveTimer) {
                        await ctrl.fetchRecursiveSearch();
                        if (
                            !ctrl.isDisconnected
                            && !ctrl.trashMode
                            && ctrl.navToken === startNavToken
                            && ctrl.recursiveItems === null
                            && !ctrl.searchAbortController
                        ) {
                            ctrl.applyClientView();
                        }
                    }
                } else {
                    ctrl.applyClientView();
                }
                return true;
            }
            ctrl.dirEtags?.delete?.(expectedCacheKey);
            if (!serverRefresh) {
                return ctrl.fetchDirectory(volume, path, silent, true, allowFallback, includeTree, persistLocation);
            }
            if (!silent) {
                ctrl.showStatus(ctrl.t('errors.load_dir'), 'danger');
            }
            return false;
        }
        const rawData = await res.json().catch(() => ({}));
        const data = rawData && typeof rawData === 'object' && !Array.isArray(rawData) ? rawData : {};
        if (ctrl.isDisconnected || ctrl.trashMode || requestToken !== ctrl.dirRequestToken) {
            return null;
        }
        if (!res.ok || !data.ok) {
            if (!silent) {
                ctrl.showStatus(data.error || ctrl.t('errors.load_dir'), 'danger');
            }
            return false;
        }

        ctrl.navRollbackBase = null;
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
            if (ctrl.hasVolumeSelectTarget && ctrl.volumeSelectTarget.value !== ctrl.volumeValue) {
                ctrl.volumeSelectTarget.value = ctrl.volumeValue;
            }
        }

        if (data.quota) {
            ctrl.renderQuota(data.quota);
        }
        ctrl.renderBreadcrumbs(data.breadcrumbs || ctrl.buildBreadcrumbs(ctrl.pathValue));
        ctrl.updatePerfBadge(data.fromCache, data.durationMs);
        const currentType = ctrl.typeFilterValue || 'all';
        const currentSearch = ctrl.rawSearchQuery || ctrl.searchQuery || '';
        const fetchedType = data.filterApplied ? (activeType || 'all') : 'all';
        const fetchedSearch = data.filterApplied ? (activeSearch || '') : '';
        const hasActiveFilter = currentType !== 'all' || Boolean(currentSearch);
        const sortOrPageDrift = Boolean(data.serverPaginated)
            && ((ctrl.sortByValue || 'name') !== (sortBy || 'name')
                || (ctrl.sortDirValue || 'asc') !== (sortDir || 'asc')
                || Number(ctrl.perPageValue || 24) !== Number(perPage || 24)
                || currentType !== fetchedType
                || currentSearch !== fetchedSearch);
        if (data.serverPaginated && (sortOrPageDrift || (!data.filterApplied && hasActiveFilter)) && !(ctrl.recursiveSearch && ctrl.isRecursiveQueryReady()) && !ctrl.serverSearchTimer && !ctrl.recursiveTimer) {
            const pageOk = await ctrl.fetchServerPage(1);
            if (ctrl.isDisconnected || ctrl.trashMode || ctrl.navToken !== startNavToken) {
                return null;
            }
            if (pageOk === false) {
                return false;
            }
            if (persistLocation !== false) {
                ctrl.persistLastLocation(ctrl.volumeValue, ctrl.pathValue);
            }
            if (ctrl.lastFetchFallbackApplied) {
                ctrl.syncActiveTreeNode?.(false);
            }
            return true;
        }
        if (persistLocation !== false) {
            ctrl.persistLastLocation(ctrl.volumeValue, ctrl.pathValue);
        }
        if (ctrl.recursiveSearch && ctrl.isRecursiveQueryReady() && ctrl.recursiveItems === null) {
            if (ctrl.lastFetchFallbackApplied) {
                ctrl.syncActiveTreeNode(false);
            }
            if (!ctrl.searchAbortController && !ctrl.recursiveTimer) {
                await ctrl.fetchRecursiveSearch();
                if (
                    !ctrl.isDisconnected
                    && !ctrl.trashMode
                    && ctrl.navToken === startNavToken
                    && ctrl.recursiveItems === null
                    && !ctrl.searchAbortController
                ) {
                    ctrl.applyClientView();
                }
            }
        } else {
            ctrl.applyClientView();
            if (ctrl.lastFetchFallbackApplied) {
                ctrl.syncActiveTreeNode(false);
            }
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
            ctrl._activeDirFetchKey = null;
            if (!ctrl.isDisconnected) {
                ctrl.setLoading(false, 'dir');
            }
        }
    }
}
