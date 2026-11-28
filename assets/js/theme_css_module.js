/**
 * Lazy built-in theme stylesheet loader (shared by Browser, Dialog & Picker controllers).
 * Loaded on demand only when a non-default theme is active and `core.css` is not already present.
 */

import { isCoreCssLoaded, waitForStylesheetLink } from './url_guard_module.js';

export { waitForStylesheetLink };

export const LAZY_BUILTIN_THEMES = new Set([
    'tailwind',
    'shadcn',
    'flowbite',
    'daisyui',
    'tabler',
    'preline',
    'material',
    'unstyled',
]);

export function isCoreCssPresent() {
    return isCoreCssLoaded();
}

export function loadBuiltinThemeCss(theme, timeoutOrOpts = 180) {
    const timeoutMs = typeof timeoutOrOpts === 'number' ? timeoutOrOpts : (timeoutOrOpts?.timeoutMs ?? 180);
    const skipCoreCheck = typeof timeoutOrOpts === 'object' && Boolean(timeoutOrOpts?.skipCoreCheck);
    const clean = String(theme || '').trim();
    if (!clean || clean === 'bootstrap5' || !LAZY_BUILTIN_THEMES.has(clean)) {
        return Promise.resolve();
    }
    if (typeof document === 'undefined') {
        return Promise.resolve();
    }
    const loaded = typeof window !== 'undefined'
        ? (window.__liveuxFmLoadedThemes || (window.__liveuxFmLoadedThemes = new Set()))
        : null;
    const inflight = typeof window !== 'undefined'
        ? (window.__liveuxFmThemeCssPromises || (window.__liveuxFmThemeCssPromises = Object.create(null)))
        : null;
    if (loaded?.has(clean)) {
        return inflight?.[clean] || Promise.resolve();
    }
    if (!skipCoreCheck && isCoreCssPresent()) {
        loaded?.add(clean);
        return Promise.resolve();
    }
    let importer = null;
    switch (clean) {
        case 'tailwind': importer = () => import('../styles/themes/tailwind.css'); break;
        case 'shadcn': importer = () => import('../styles/themes/shadcn.css'); break;
        case 'flowbite': importer = () => import('../styles/themes/flowbite.css'); break;
        case 'daisyui': importer = () => import('../styles/themes/daisyui.css'); break;
        case 'tabler': importer = () => import('../styles/themes/tabler.css'); break;
        case 'preline': importer = () => import('../styles/themes/preline.css'); break;
        case 'material': importer = () => import('../styles/themes/material.css'); break;
        case 'unstyled': importer = () => import('../styles/themes/unstyled.css'); break;
        default: return Promise.resolve();
    }
    loaded?.add(clean);
    const needle = `file-manager-bundle/styles/themes/${clean}`;
    const p = importer()
        .then(() => waitForStylesheetLink((href) => href.includes(needle), timeoutMs))
        .catch(() => {
            loaded?.delete(clean);
        })
        .finally(() => {
            if (inflight && inflight[clean] === p) {
                delete inflight[clean];
            }
        });
    if (inflight && !inflight[clean]) {
        inflight[clean] = p;
    }
    return p;
}
