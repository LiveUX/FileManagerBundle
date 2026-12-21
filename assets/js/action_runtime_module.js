/**
 * Lazy-loaded action RPC & full i18n catalog hydration helpers for BrowserController.
 * Never downloaded on initial read-only paint or when full i18n is already hydrated.
 */

export async function callActionJson(ctrl, action, extra = {}, options = {}) {
    const silent = Boolean(options.silent);
    const signal = options.signal;
    ctrl.lastActionError = null;
    const loadingScope = silent ? null : `action:${(ctrl._actionLoadingSeq = (ctrl._actionLoadingSeq || 0) + 1)}`;
    if (loadingScope) {
        ctrl.setLoading(true, loadingScope);
    }
    try {
        const actionUrl = ctrl._getApiUrl?.('actionUrlValue') ?? ctrl.actionUrlValue;
        if (!actionUrl || (typeof ctrl.isSafeHttpOrPathUrl === 'function' && !ctrl.isSafeHttpOrPathUrl(actionUrl))) {
            const msg = ctrl.t?.('errors.action_failed') || 'Action failed.';
            ctrl.lastActionError = msg;
            if (!silent && !ctrl.isDisconnected) {
                ctrl.showStatus?.(msg, 'danger');
            }
            return options.returnError ? { ok: false, error: msg } : null;
        }
        const res = await fetch(actionUrl, {
            method: 'POST',
            headers: ctrl.csrfHeaders({ 'Content-Type': 'application/json' }),
            signal,
            body: JSON.stringify({
                action,
                profile: ctrl.profileValue,
                volume: ctrl.volumeValue,
                locale: ctrl.localeValue || '',
                ...extra,
            }),
        });
        if (ctrl.isDisconnected || signal?.aborted) {
            return null;
        }
        const rawData = await res.json().catch(() => ({}));
        const data = rawData && typeof rawData === 'object' && !Array.isArray(rawData) ? rawData : {};
        if (ctrl.isDisconnected || signal?.aborted) {
            return null;
        }
        if (!res.ok || !data.ok) {
            const errMsg = data.error || ctrl.t('errors.action_failed');
            ctrl.lastActionError = errMsg;
            if (!silent) {
                ctrl.showStatus(errMsg, 'danger');
            }
            return options.returnError ? { ok: false, error: errMsg } : null;
        }
        if (!silent && data.message) {
            ctrl.showStatus(data.message, 'success');
        }
        return data;
    } catch (err) {
        if (ctrl.isDisconnected || err?.name === 'AbortError' || signal?.aborted) {
            return null;
        }
        const errMsg = ctrl.t('errors.network');
        ctrl.lastActionError = errMsg;
        if (!silent) {
            ctrl.showStatus(errMsg, 'danger');
        }
        return options.returnError ? { ok: false, error: errMsg } : null;
    } finally {
        if (loadingScope && !ctrl.isDisconnected) {
            ctrl.setLoading(false, loadingScope);
        }
    }
}

export async function ensureFullI18nLoaded(ctrl, url) {
    if (!url || ctrl._fullI18nHydrated || !ctrl.isSafeHttpOrPathUrl(url)) {
        return;
    }
    if (ctrl._fullI18nFailedAt && (Date.now() - ctrl._fullI18nFailedAt) < 30000) {
        return;
    }
    const localeKey = String(ctrl.localeValue ?? '').trim() || 'en';
    const profileKey = String(ctrl.profileValue ?? '').trim() || 'default';
    const shared = typeof window !== 'undefined'
        ? (window.__liveuxFmSharedAssets || (window.__liveuxFmSharedAssets = { i18n: Object.create(null), iconSets: Object.create(null), profileDefaults: Object.create(null), fullI18n: Object.create(null) }))
        : null;
    if (shared && !shared.fullI18n) {
        shared.fullI18n = Object.create(null);
    }
    const applyCatalog = (catalog) => {
        if (!catalog || typeof catalog !== 'object') {
            return;
        }
        const merged = { ...catalog, ...(ctrl.getI18n() || {}) };
        if (!ctrl._jsonValueOverrides) {
            ctrl._jsonValueOverrides = Object.create(null);
        }
        ctrl._jsonValueOverrides.i18nValue = merged;
        if (ctrl._jsonValueCache) {
            delete ctrl._jsonValueCache.i18nValue;
        }
        ctrl._formatBytesCache?.clear?.();
        if (shared && localeKey) {
            shared.fullI18n[localeKey] = catalog;
            shared.i18n[`${profileKey}|${localeKey}`] = merged;
        }
        ctrl._fullI18nHydrated = true;
    };
    if (shared?.fullI18n?.[localeKey]) {
        applyCatalog(shared.fullI18n[localeKey]);
        return;
    }
    if (typeof fetch !== 'function') {
        return;
    }
    const inFlightMap = shared ? (shared._i18nPromises || (shared._i18nPromises = Object.create(null))) : null;
    const fetchPromise = (inFlightMap && inFlightMap[url]) || fetch(url, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    }).then((res) => (res.ok ? res.json().catch(() => null) : null)).catch(() => null);
    if (inFlightMap && !inFlightMap[url]) {
        inFlightMap[url] = fetchPromise;
    }
    try {
        const data = await fetchPromise;
        const stillSameScope = (String(ctrl.localeValue ?? '').trim() || 'en') === localeKey
            && (String(ctrl.profileValue ?? '').trim() || 'default') === profileKey;
        if (!ctrl.isDisconnected && stillSameScope && data && typeof data === 'object' && !Array.isArray(data)) {
            ctrl._fullI18nFailedAt = 0;
            applyCatalog(data);
        } else if (!ctrl.isDisconnected && stillSameScope) {
            ctrl._fullI18nFailedAt = Date.now();
        }
    } finally {
        if (inFlightMap && inFlightMap[url] === fetchPromise) {
            delete inFlightMap[url];
        }
    }
}
