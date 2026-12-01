/**
 * Lazy-loaded action RPC & full i18n catalog hydration helpers for BrowserController.
 * Never downloaded on initial read-only paint or when full i18n is already hydrated.
 */

export async function callActionJson(ctrl, action, extra = {}, options = {}) {
    const silent = Boolean(options.silent);
    const signal = options.signal;
    ctrl.lastActionError = null;
    if (!silent) {
        ctrl.setLoading(true, 'action');
    }
    try {
        const actionUrl = ctrl._getApiUrl?.('actionUrlValue') ?? ctrl.actionUrlValue;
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
        const data = await res.json().catch(() => ({}));
        if (ctrl.isDisconnected || signal?.aborted) {
            return null;
        }
        if (!res.ok || !data.ok) {
            ctrl.lastActionError = data.error || ctrl.t('errors.action_failed');
            if (!silent) {
                ctrl.showStatus(ctrl.lastActionError, 'danger');
            }
            return null;
        }
        if (!silent && data.message) {
            ctrl.showStatus(data.message, 'success');
        }
        return data;
    } catch (err) {
        if (ctrl.isDisconnected || err?.name === 'AbortError' || signal?.aborted) {
            return null;
        }
        ctrl.lastActionError = ctrl.t('errors.network');
        if (!silent) {
            ctrl.showStatus(ctrl.lastActionError, 'danger');
        }
        return null;
    } finally {
        if (!silent && !ctrl.isDisconnected) {
            ctrl.setLoading(false, 'action');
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
    const localeKey = (ctrl.localeValue || 'en').trim();
    const profileKey = (ctrl.profileValue || 'default').trim();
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
        if (!ctrl.isDisconnected && data && typeof data === 'object' && !Array.isArray(data)) {
            ctrl._fullI18nFailedAt = 0;
            applyCatalog(data);
        } else {
            ctrl._fullI18nFailedAt = Date.now();
        }
    } finally {
        if (inFlightMap && inFlightMap[url] === fetchPromise) {
            delete inFlightMap[url];
        }
    }
}
