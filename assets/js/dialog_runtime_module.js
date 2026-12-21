/**
 * Lazy-loaded runtime for DialogController (<dialog> Top Layer host).
 * Downloads in parallel with the /dialog SSR HTTP fetch on first open (0ms added RTT)
 * so host pages that never open the File Manager modal ship ~30% less eager JS.
 */

import { ensureLazyThemeCss } from './url_guard_module.js';
import { hasUnsafeCssValue as checkUnsafeCssValue, CSS_WS_RE, SAFE_HASH_REF_RE } from './css_sanitizer_module.js';

const ALLOWED_MOBILE_MODES = new Set(['auto', 'fullscreen', 'sheet']);
const DANGEROUS_TAG_SET = new Set([
    'script', 'iframe', 'object', 'embed', 'base', 'meta', 'link', 'style', 'applet', 'frame', 'frameset',
    'foreignobject', 'animate', 'animatemotion', 'animatetransform', 'animatecolor', 'set', 'feimage', 'handler', 'listener',
    'noscript', 'noembed', 'noframes', 'xmp', 'plaintext', 'portal', 'fencedframe', 'param',
]);
const SVG_PRESENTATION_ATTRS = new Set([
    'style', 'filter', 'fill', 'stroke', 'clip-path', 'mask', 'cursor',
    'marker', 'marker-start', 'marker-mid', 'marker-end', 'background',
]);
const URL_LIKE_ATTRS = new Set([
    'data-action', 'formaction', 'action', 'href', 'src', 'xlink:href', 'poster', 'srcset', 'imagesrcset', 'cite', 'longdesc', 'manifest', 'usemap',
]);
const SCHEME_DENY_ATTRS = new Set([
    'href', 'src', 'xlink:href', 'formaction', 'action', 'poster', 'srcset', 'imagesrcset', 'cite', 'longdesc', 'manifest', 'usemap',
]);

export function hasUnsafeCssValue(rawCss) {
    return checkUnsafeCssValue(rawCss);
}

export function sanitizeHtmlFragment(html) {
    const doc = new DOMParser().parseFromString(String(html || ''), 'text/html');

    const scrubNodeTree = (root) => {
        const nodes = root.querySelectorAll('*');
        for (let idx = 0; idx < nodes.length; idx += 1) {
            const el = nodes[idx];
            const tagLower = String(el.localName || el.tagName || '').toLowerCase();
            if (DANGEROUS_TAG_SET.has(tagLower)) {
                el.remove();
                continue;
            }
            const attrs = el.attributes;
            if (attrs && attrs.length > 0) {
                for (let i = attrs.length - 1; i >= 0; i -= 1) {
                    const attr = attrs[i];
                    const name = attr.name.toLowerCase();
                    const localName = String(attr.localName || name.split(':').pop() || '').toLowerCase();
                    if (name.startsWith('on') || localName.startsWith('on') || name === 'srcdoc' || localName === 'srcdoc' || name === 'xml:base' || localName === 'base' || name === 'ping' || name === 'is') {
                        el.removeAttribute(attr.name);
                        continue;
                    }
                    if (
                        (SVG_PRESENTATION_ATTRS.has(name) || SVG_PRESENTATION_ATTRS.has(localName))
                        && checkUnsafeCssValue(attr.value)
                    ) {
                        el.removeAttribute(attr.name);
                        continue;
                    }
                    const isUrlLikeAttr = URL_LIKE_ATTRS.has(name) || localName === 'href' || localName === 'src';
                    if (!isUrlLikeAttr) {
                        continue;
                    }
                    const val = attr.value.trim();
                    const compactVal = (val.includes(':') || name === 'srcset' || name === 'imagesrcset')
                        ? val.replace(CSS_WS_RE, '')
                        : val;
                    if (compactVal.includes(':') && /javascript:|vbscript:|data:text\/html/i.test(compactVal) && (name === 'data-action' || name === 'formaction' || name === 'action' || name === 'href' || name === 'src' || name === 'xlink:href' || localName === 'href' || localName === 'src')) {
                        el.removeAttribute(attr.name);
                        continue;
                    }
                    if (
                        compactVal.includes(':')
                        && SCHEME_DENY_ATTRS.has(localName)
                        && /^(javascript|vbscript|data):/i.test(compactVal)
                    ) {
                        el.removeAttribute(attr.name);
                        continue;
                    }
                    if ((name === 'srcset' || name === 'imagesrcset') && /(?:^|,)(?:javascript|vbscript|data):/i.test(compactVal)) {
                        el.removeAttribute(attr.name);
                        continue;
                    }
                    if (
                        (tagLower === 'use' || tagLower === 'image')
                        && (name === 'href' || name === 'xlink:href' || localName === 'href')
                        && !SAFE_HASH_REF_RE.test(val)
                    ) {
                        el.removeAttribute(attr.name);
                    }
                }
            }
            if (tagLower === 'template' && el.content) {
                scrubNodeTree(el.content);
            }
        }
    };

    scrubNodeTree(doc.body);
    const frag = document.createDocumentFragment();
    while (doc.body.firstChild) {
        frag.appendChild(doc.body.firstChild);
    }
    return frag;
}

export function prewarmThemeCss(theme) {
    return ensureLazyThemeCss(theme);
}

export function syncDialogFromInnerBrowser(dialog, browserRoot, explicitMobileMode, locale) {
    if (!browserRoot) {
        return;
    }
    if (!explicitMobileMode) {
        const profileMobileMode = String(browserRoot.getAttribute?.('data-mobile-dialog-mode') || '').trim().toLowerCase();
        if (ALLOWED_MOBILE_MODES.has(profileMobileMode)) {
            dialog.setAttribute('data-mobile-mode', profileMobileMode);
        }
    }
    if (!locale) {
        const innerDir = browserRoot.getAttribute?.('dir') || browserRoot.dir || '';
        const innerLang = browserRoot.getAttribute?.('lang') || browserRoot.lang || '';
        if (innerDir === 'rtl' || innerDir === 'ltr') {
            dialog.dir = innerDir;
            dialog.setAttribute?.('dir', innerDir);
        }
        if (innerLang) {
            dialog.lang = innerLang;
            dialog.setAttribute?.('lang', innerLang);
        }
    }
    // Sync color scheme BEFORE mounting inner browser so dark host pages do not flash dark on light profiles.
    let resolvedScheme = (browserRoot.getAttribute?.('data-fm-color-scheme') || '').trim();
    try {
        const prof = (browserRoot.getAttribute?.('data-liveux--file-manager-bundle--browser-profile-value') || 'default').trim() || 'default';
        const saved = localStorage.getItem(`liveux_fm_color_scheme:${prof}`) || localStorage.getItem('liveux_fm_color_scheme') || '';
        if (saved === 'light' || saved === 'dark' || saved === 'auto') {
            resolvedScheme = saved;
        }
    } catch (_) {}
    if (resolvedScheme === 'light' || resolvedScheme === 'dark') {
        dialog.setAttribute?.('data-fm-color-scheme', resolvedScheme);
    } else {
        dialog.removeAttribute?.('data-fm-color-scheme');
    }
}

export function focusDialogInitial(ctrl) {
    const selector = 'button:not([disabled]):not([hidden]):not(.liveux-fm-hidden), input:not([disabled]):not([type="hidden"]):not([hidden]):not(.liveux-fm-hidden), select:not([disabled]):not([hidden]):not(.liveux-fm-hidden), textarea:not([disabled]):not([hidden]):not(.liveux-fm-hidden), a[href]:not([hidden]):not(.liveux-fm-hidden), [tabindex]:not([tabindex="-1"]):not([hidden]):not(.liveux-fm-hidden)';
    let focusable = null;
    const body = ctrl.hasBodyTarget !== false ? ctrl.bodyTarget : null;
    if (typeof body?.querySelectorAll === 'function') {
        const candidates = Array.from(body.querySelectorAll(selector));
        focusable = candidates.find((el) => !el.hidden && !el.closest?.('[hidden], .liveux-fm-hidden')) || null;
    } else if (typeof body?.querySelector === 'function') {
        focusable = body.querySelector(selector);
    }
    if (focusable && typeof focusable.focus === 'function') {
        try {
            focusable.focus({ preventScroll: true });
        } catch (_) {
            focusable.focus();
        }
        return;
    }
    if (ctrl.hasDialogTarget !== false && ctrl.dialogTarget && typeof ctrl.dialogTarget.focus === 'function') {
        if (!ctrl.dialogTarget.hasAttribute?.('tabindex')) {
            ctrl.dialogTarget.setAttribute?.('tabindex', '-1');
        }
        ctrl.dialogTarget.focus();
    }
}

export async function completeDialogResponse(ctrl, res, ctx) {
    const {
        dialog, controller, profile, volume, path, iconSet, locale, theme, type,
        explicitMobileMode, cacheKey, shellKey, usedRememberedLocation, effectiveVolume, buildDialogUrl,
    } = ctx;

    let themeCssPromise = ctx.themeCssPromise || ((theme && theme !== 'bootstrap5') ? prewarmThemeCss(theme) : null);

    if (ctrl.isDisconnected || controller.signal.aborted || ctrl.fetchController !== controller) {
        return;
    }
    if (usedRememberedLocation && !res.ok && (res.status === 400 || res.status === 403 || res.status === 404)) {
        try {
            window.localStorage?.removeItem(`liveux_fm_last_vol:${profile}`);
            window.localStorage?.removeItem(`liveux_fm_last_dir:${profile}:${effectiveVolume}`);
        } catch (_) {}
        res = await fetch(buildDialogUrl(volume, path), {
            signal: controller.signal,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
    }
    if (ctrl.isDisconnected || controller.signal.aborted || ctrl.fetchController !== controller) {
        return;
    }
    if (!res.ok) {
        const bodyText = (await res.text().catch(() => '')).trim();
        if (ctrl.isDisconnected || controller.signal.aborted || ctrl.fetchController !== controller) {
            return;
        }
        const safeServerMsg = bodyText && !bodyText.startsWith('<') && bodyText.length < 300
            ? bodyText
            : ctrl.errorMessageValue;
        throw new Error(safeServerMsg);
    }
    const contentType = String(res.headers.get('content-type') || '').toLowerCase();
    if (res.headers.get('x-liveux-fm-dialog') !== '1' || !contentType.includes('text/html')) {
        throw new Error(ctrl.errorMessageValue);
    }
    const rawHtml = await res.text();
    if (ctrl.isDisconnected || controller.signal.aborted || ctrl.fetchController !== controller || ctrl.hasBodyTarget === false || !ctrl.bodyTarget) {
        return;
    }
    const sanitizedFragment = typeof ctrl.sanitizeHtmlFragment === 'function'
        ? ctrl.sanitizeHtmlFragment(rawHtml)
        : sanitizeHtmlFragment(rawHtml);
    const browserRoot = sanitizedFragment.querySelector?.('[data-controller~="liveux--file-manager-bundle--browser"]');
    if (browserRoot && browserRoot.dataset) {
        browserRoot.dataset.explicitVolume = volume !== '' ? '1' : '0';
        browserRoot.dataset.explicitLocale = locale !== '' ? '1' : '0';
        browserRoot.dataset.explicitIconSet = iconSet !== '' ? '1' : '0';
        browserRoot.dataset.requestedVolume = volume;
        browserRoot.dataset.requestedPath = path;
        browserRoot.dataset.requestedType = type;
    }
    syncDialogFromInnerBrowser(dialog, browserRoot, explicitMobileMode, locale);
    const fragmentThemeEl = sanitizedFragment.querySelector?.('[data-liveux-theme]');
    const resolvedFragmentTheme = (fragmentThemeEl?.getAttribute?.('data-liveux-theme') || '').trim();
    if (resolvedFragmentTheme && resolvedFragmentTheme !== 'bootstrap5' && (!themeCssPromise || resolvedFragmentTheme !== theme)) {
        themeCssPromise = prewarmThemeCss(resolvedFragmentTheme);
    }
    if (ctrl._browserCssPromise || themeCssPromise) {
        await Promise.all([ctrl._browserCssPromise, themeCssPromise].filter(Boolean));
        if (ctrl.isDisconnected || controller.signal.aborted || ctrl.fetchController !== controller || ctrl.hasBodyTarget === false || !ctrl.bodyTarget) {
            return;
        }
    }
    ctrl.bodyTarget.replaceChildren(sanitizedFragment);
    ctrl.loadedKey = cacheKey;
    ctrl.loadedShellKey = shellKey;
    focusDialogInitial(ctrl);
}
