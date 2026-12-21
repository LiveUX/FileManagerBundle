/**
 * Shared fail-closed URL & image-type security guards for LiveUX FileManagerBundle WYSIWYG adapters.
 */
import { openFileManager } from '../file_manager_api.js';
import { escapeHtml as escapeHtmlText, isSafeHttpOrPathUrl } from '../url_guard_module.js';

const IMAGE_EXT_REGEX = /\.(jpe?g|png|gif|webp|avif|svg|bmp|ico)$/i;

export function isSafeUrl(url) {
    return isSafeHttpOrPathUrl(url);
}

export function isImageUrl(url) {
    const s = String(url || '').split('#')[0];
    const pathOnly = s.split('?')[0];
    if (IMAGE_EXT_REGEX.test(pathOnly)) {
        return true;
    }
    const qIdx = s.indexOf('?');
    if (qIdx >= 0) {
        const pathMatches = [];
        for (const pair of s.slice(qIdx + 1).split('&')) {
            const eq = pair.indexOf('=');
            if (eq <= 0) {
                continue;
            }
            const k = pair.slice(0, eq);
            const v = pair.slice(eq + 1);
            let dk = k;
            let dv = v;
            try {
                dk = decodeURIComponent(k.replace(/\+/g, '%20'));
                dv = decodeURIComponent(v.replace(/\+/g, '%20'));
            } catch (_) {
                if (k.trimStart().toLowerCase() === 'path') {
                    return false;
                }
                continue;
            }
            if (k.trimStart().toLowerCase() === 'path' || dk.trimStart().toLowerCase() === 'path') {
                pathMatches.push(dv.split('?')[0].split('#')[0]);
            }
        }
        if (pathMatches.length === 1 && IMAGE_EXT_REGEX.test(pathMatches[0])) {
            return true;
        }
    }
    return false;
}

export function escapeHtml(str) {
    return escapeHtmlText(str);
}

export function openFromAdapter(options = {}) {
    const openFn = (typeof window !== 'undefined' && typeof window.LiveUXFileManager?.open === 'function')
        ? window.LiveUXFileManager.open
        : openFileManager;

    const payload = {
        profile: options.profile || 'default',
        locale: options.locale || '',
        volume: options.volume || null,
        path: options.path || '',
        iconSet: options.iconSet || '',
        theme: options.theme || '',
        type: options.type || '',
        mode: options.mode || 'modal',
        position: options.position || 'end',
        mobileMode: options.mobileMode || '',
        multiple: Boolean(options.multiple),
    };
    if (options.filetype) {
        payload.filetype = options.filetype;
    }
    return openFn(payload);
}
