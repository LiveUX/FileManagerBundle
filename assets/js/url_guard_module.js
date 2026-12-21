/**
 * Shared fail-closed URL validation, HTML escaping, and BCP-47/RTL locale helpers
 * for LiveUX FileManagerBundle controllers and WYSIWYG adapters.
 */

const UNSAFE_URL_CONTROL_RE = /[\u0000-\u001F\u007F-\u009F\u200B\u200E\u200F\u2028-\u202E\u2060\u2066-\u2069\uFEFF\u061C]/;
export const SAFE_DATA_IMAGE_RE = /^data:image\/(png|jpeg|jpg|gif|webp);base64,[A-Za-z0-9+/=]+$/i;
const URL_FILLER_RE = /[\u00AD\u034F\u115F\u1160\u17B4\u17B5\u180B-\u180F\u200B-\u200F\u2060-\u2064\u2066-\u206F\u2800\u3164\uFE00-\uFE0F\uFEFF\uFFA0\uFFF9-\uFFFB]|[\u{E0000}-\u{E007F}\u{E0100}-\u{E01EF}]/gu;
const ENCODED_CONTROL_URL_RE = /(?:%0[0-9a-f]|%1[0-9a-f]|%7f|%25(?:0[0-9a-f]|1[0-9a-f]|7f))/i;
const SAFE_ROOT_URL_RE = /^\/(?![\/\\\s]|%2[fF]|%5[cC]|%25(?:2[fF]|5[cC]))/;
const PERCENT_TRIPLETS_RE = /(?:%[0-9a-fA-F]{2})+/g;

const RTL_SCRIPTS = new Set(['arab', 'hebr', 'thaa', 'syrc', 'nkoo', 'adlm', 'rohg', 'mand', 'mend', 'samr']);
const LTR_SCRIPTS = new Set([
    'latn', 'cyrl', 'deva', 'guru', 'hans', 'hant', 'grek', 'armn', 'geor',
    'ethi', 'thai', 'laoo', 'khmr', 'mymr', 'hang', 'jpan', 'kana', 'hira', 'kore',
    'taml', 'telu', 'knda', 'mlym', 'sinh', 'beng', 'gujr', 'orya', 'tibt',
]);
const RTL_LANGS = new Set(['ar', 'arc', 'ckb', 'dv', 'fa', 'he', 'iw', 'khw', 'ks', 'ps', 'sd', 'syr', 'ug', 'ur', 'yi']);

const REL_FORBIDDEN_CHARS_RE = /[\uFF0F\u2215\u2044\uFF3C?#]/;
const REL_ENCODED_DANGER_RE = /(?:%0[0-9a-f]|%1[0-9a-f]|%7f|%2f|%5c|%2e|%25(?:0[0-9a-f]|1[0-9a-f]|7f|2f|5c|2e))/i;
const REL_TRAILING_VS_RE = /[\uFE00-\uFE0F\u{E0100}-\u{E01EF}]+$/u;
const REL_EDGE_ZW_RE = /^[\u200C\u200D]|[\u200C\u200D]$/;
const REL_LEADING_VS_RE = /^[\uFE00-\uFE0F\u{E0100}-\u{E01EF}]/u;
const REL_INVISIBLE_RE = /[\u00AD\u034F\u115F\u1160\u17B4\u17B5\u180B-\u180F\u2061-\u2064\u206A-\u206F\u2800\u3164\uFFA0\uFFF9-\uFFFB]|[\u{E0000}-\u{E007F}]/u;
const REL_TRAILING_ZW_VS_RE = /[\u200C\u200D\uFE00-\uFE0F\u{E0100}-\u{E01EF}]$/u;
const REL_FULLWIDTH_DOT_RE = /[\uFF0E\u3002\uFF61\uFE52\u2024]/g;
const REL_ANY_ZW_VS_RE = /[\u200C\u200D\uFE00-\uFE0F\u{E0100}-\u{E01EF}]/gu;
const REL_WINDOWS_RESERVED_RE = /^(?:con|prn|aux|nul|com[1-9]|lpt[1-9]|conin\$|conout\$)(?:\.|$)/i;
const REL_ASCII_FAST_SEG_RE = /^[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?$/;

const rtlLocaleCache = new Map();
const bcp47LocaleCache = new Map();

function decodeValidTriplets(str) {
    return str.replace(PERCENT_TRIPLETS_RE, (seq) => {
        try {
            return decodeURIComponent(seq);
        } catch (_) {
            return seq;
        }
    });
}

function arePathSegmentsDangerous(inputPath) {
    const passes = [inputPath];
    if (inputPath.includes('%')) {
        let cur = inputPath;
        for (let pass = 0; pass < 5 && cur.includes('%'); pass += 1) {
            let next;
            if (pass === 0) {
                try {
                    next = decodeURIComponent(cur);
                } catch (_) {
                    return true;
                }
            } else {
                next = decodeValidTriplets(cur);
            }
            if (next === cur) {
                break;
            }
            passes.push(next);
            cur = next;
        }
        if (cur.includes('%') && decodeValidTriplets(cur) !== cur) {
            return true;
        }
    }
    for (const cand of passes) {
        if (UNSAFE_URL_CONTROL_RE.test(cand) || /[\uFF0F\u2215\u2044\uFF3C]/.test(cand)) {
            return true;
        }
        const normalizedCand = cand.includes('\\') ? cand.replace(/\\/g, '/') : cand;
        for (const seg of normalizedCand.split('/')) {
            if (!seg) {
                continue;
            }
            // Fast-path for standard non-dot-leading printable ASCII segments (skips NFKC & regex replacement)
            if (seg.charCodeAt(0) !== 46 && /^[\x21-\x7E]+$/.test(seg)) {
                continue;
            }
            const norm = seg
                .replace(URL_FILLER_RE, '')
                .trim()
                .normalize('NFKC')
                .replace(/[\uFF0E\u3002\uFF61\uFE52\u2024]/g, '.')
                .toLowerCase();
            if (norm === '' || norm === '.' || norm === '..' || norm === '.trash' || norm.startsWith('.')) {
                return true;
            }
        }
    }
    return false;
}

export function hasDangerousUrlSegments(rawUrl) {
    const noHash = rawUrl.split('#')[0];
    const qIdx = noHash.indexOf('?');
    let rawPathPart = qIdx >= 0 ? noHash.slice(0, qIdx) : noHash;
    const rawQuery = qIdx >= 0 ? noHash.slice(qIdx + 1) : '';

    if (rawPathPart.includes('\\')) {
        return true;
    }
    const protoMatch = /^https?:\/\//i.exec(rawPathPart);
    if (protoMatch) {
        const slashIdx = rawPathPart.indexOf('/', protoMatch[0].length);
        rawPathPart = slashIdx >= 0 ? rawPathPart.slice(slashIdx) : '';
    }
    if (rawPathPart && arePathSegmentsDangerous(rawPathPart)) {
        return true;
    }
    if (rawQuery) {
        let pathCount = 0;
        for (const pair of rawQuery.split('&')) {
            if (!pair) {
                continue;
            }
            const eq = pair.indexOf('=');
            const rawKey = eq >= 0 ? pair.slice(0, eq) : pair;
            const rawVal = eq >= 0 ? pair.slice(eq + 1) : '';
            let decodedKey = rawKey;
            try {
                decodedKey = decodeURIComponent(rawKey.replace(/\+/g, '%20'));
            } catch (_) {
                return true;
            }
            const normRawKey = rawKey.trimStart().toLowerCase();
            const normDecodedKey = decodedKey.trimStart().toLowerCase();
            if (normRawKey.startsWith('path[') || normDecodedKey.startsWith('path[')) {
                return true;
            }
            if (normRawKey === 'path' || normDecodedKey === 'path') {
                pathCount += 1;
                if (pathCount > 1) {
                    return true;
                }
                const normVal = rawVal.replace(/\+/g, '%20');
                if (normVal && arePathSegmentsDangerous(normVal)) {
                    return true;
                }
            }
        }
    }
    return false;
}

function _isSafeHttpOrPathTrimmed(s) {
    if (!s || ENCODED_CONTROL_URL_RE.test(s) || hasDangerousUrlSegments(s)) {
        return false;
    }
    if (SAFE_ROOT_URL_RE.test(s)) {
        return true;
    }
    if (/^https?:\/\//i.test(s)) {
        try {
            const parsed = new URL(s);
            return (parsed.protocol === 'http:' || parsed.protocol === 'https:')
                && !parsed.username
                && !parsed.password;
        } catch (_) {
            return false;
        }
    }
    return false;
}

export function isSafeHttpOrPathUrl(url) {
    const raw = String(url ?? '');
    if (UNSAFE_URL_CONTROL_RE.test(raw)) {
        return false;
    }
    return _isSafeHttpOrPathTrimmed(raw.trim());
}

export function isSafeUrl(url, cacheMap = null, maxCacheEntries = 2048) {
    const raw = String(url ?? '');
    if (!raw) {
        return false;
    }
    if (cacheMap && cacheMap.has(raw)) {
        return cacheMap.get(raw);
    }
    let safe = false;
    if (!UNSAFE_URL_CONTROL_RE.test(raw)) {
        const s = raw.trim();
        if (s) {
            safe = SAFE_DATA_IMAGE_RE.test(s) || _isSafeHttpOrPathTrimmed(s);
        }
    }
    if (cacheMap) {
        if (cacheMap.size >= maxCacheEntries) {
            const pruneTarget = Math.max(1, Math.floor(maxCacheEntries / 4));
            let removed = 0;
            for (const oldestKey of cacheMap.keys()) {
                cacheMap.delete(oldestKey);
                removed += 1;
                if (removed >= pruneTarget) {
                    break;
                }
            }
        }
        cacheMap.set(raw, safe);
    }
    return safe;
}

export function isSafeSameOriginPath(url) {
    const raw = String(url ?? '');
    if (UNSAFE_URL_CONTROL_RE.test(raw)) {
        return false;
    }
    const s = raw.trim();
    if (!s || ENCODED_CONTROL_URL_RE.test(s)) {
        return false;
    }
    if (!SAFE_ROOT_URL_RE.test(s) || hasDangerousUrlSegments(s)) {
        return false;
    }
    if (!s.includes('%')) {
        return true;
    }
    const once = decodeValidTriplets(s);
    const twice = decodeValidTriplets(once);
    return !UNSAFE_URL_CONTROL_RE.test(once) && !UNSAFE_URL_CONTROL_RE.test(twice);
}

export function isSafeRelativePath(val) {
    if (typeof val !== 'string' || UNSAFE_URL_CONTROL_RE.test(val)) {
        return false;
    }
    const s = val.trim();
    if (
        !s
        || s.startsWith('/')
        || s.startsWith('\\')
        || s.includes(':')
        || REL_FORBIDDEN_CHARS_RE.test(s)
        || REL_ENCODED_DANGER_RE.test(s)
    ) {
        return false;
    }
    const segments = (s.includes('\\') ? s.replace(/\\/g, '/') : s).split('/');
    if (segments.length === 0 || segments.some((seg) => seg === '')) {
        return false;
    }
    for (const seg of segments) {
        if (seg !== seg.trim()) {
            return false;
        }
        // Fast-path for standard non-dot-leading printable ASCII segments (skips NFKC & 8 Unicode regexes)
        if (
            seg.charCodeAt(0) !== 46
            && seg.charCodeAt(seg.length - 1) !== 46
            && REL_ASCII_FAST_SEG_RE.test(seg)
        ) {
            if (REL_WINDOWS_RESERVED_RE.test(seg)) {
                return false;
            }
            continue;
        }
        const baseTail = seg.replace(REL_TRAILING_VS_RE, '');
        if (
            !baseTail
            || baseTail !== baseTail.trim()
            || REL_EDGE_ZW_RE.test(seg)
            || REL_LEADING_VS_RE.test(seg)
            || REL_INVISIBLE_RE.test(seg)
            || REL_TRAILING_ZW_VS_RE.test(baseTail)
        ) {
            return false;
        }
        const folded = seg.normalize('NFKC').replace(REL_FULLWIDTH_DOT_RE, '.');
        const skeleton = folded.replace(REL_ANY_ZW_VS_RE, '');
        const lastDot = folded.lastIndexOf('.');
        if (lastDot >= 0 && REL_ANY_ZW_VS_RE.test(folded.slice(lastDot + 1))) {
            REL_ANY_ZW_VS_RE.lastIndex = 0;
            return false;
        }
        REL_ANY_ZW_VS_RE.lastIndex = 0;
        if (
            !skeleton
            || skeleton === '.'
            || skeleton === '..'
            || skeleton.endsWith('.')
            || skeleton.toLowerCase() === '.trash'
            || skeleton.startsWith('.')
            || REL_WINDOWS_RESERVED_RE.test(skeleton)
        ) {
            return false;
        }
    }
    return true;
}

const ESCAPE_HTML_TEST_RE = /[&<>"']/;
const ESCAPE_HTML_REPLACE_RE = /[&<>"']/g;
const ESCAPE_HTML_MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

export function escapeHtml(str) {
    const s = String(str ?? '');
    return ESCAPE_HTML_TEST_RE.test(s)
        ? s.replace(ESCAPE_HTML_REPLACE_RE, (ch) => ESCAPE_HTML_MAP[ch])
        : s;
}

export function resolveBcp47Locale(rawLocale) {
    const key = String(rawLocale ?? '');
    if (bcp47LocaleCache.has(key)) {
        return bcp47LocaleCache.get(key);
    }
    const cleaned = key
        .trim()
        .split(/[.#@]/)[0]
        .replace(/_/g, '-')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '');
    let resolved = '';
    if (cleaned && typeof Intl !== 'undefined' && typeof Intl.getCanonicalLocales === 'function') {
        try {
            const canonical = Intl.getCanonicalLocales(cleaned);
            resolved = Array.isArray(canonical) && canonical.length > 0 ? canonical[0] : '';
        } catch (_) {
            resolved = '';
        }
    }
    if (bcp47LocaleCache.size >= 32) {
        bcp47LocaleCache.clear();
    }
    bcp47LocaleCache.set(key, resolved);
    return resolved;
}

export function isRtlLocale(rawLocale) {
    const key = String(rawLocale || '');
    if (rtlLocaleCache.has(key)) {
        return rtlLocaleCache.get(key);
    }
    const cleaned = key
        .trim()
        .split(/[.#@]/)[0]
        .replace(/_/g, '-');
    let result = false;
    if (cleaned) {
        const parts = cleaned.split('-').filter(Boolean);
        if (parts.length > 0) {
            const lang = parts[0].toLowerCase();
            let scriptDecided = false;
            for (let i = 1; i < parts.length; i += 1) {
                const sub = parts[i].toLowerCase();
                if (sub.length === 4) {
                    if (RTL_SCRIPTS.has(sub)) {
                        result = true;
                        scriptDecided = true;
                        break;
                    }
                    if (LTR_SCRIPTS.has(sub)) {
                        result = false;
                        scriptDecided = true;
                        break;
                    }
                }
            }
            if (!scriptDecided) {
                result = RTL_LANGS.has(lang);
            }
        }
    }
    if (rtlLocaleCache.size >= 64) {
        rtlLocaleCache.clear();
    }
    rtlLocaleCache.set(key, result);
    return result;
}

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

export function waitForStylesheetLink(matchHref, timeoutMs = 180) {
    if (typeof document === 'undefined' || typeof document.querySelectorAll !== 'function') {
        return Promise.resolve();
    }
    const links = Array.from(document.querySelectorAll('link[rel="stylesheet"]'))
        .filter((el) => matchHref(String(el.getAttribute?.('href') || el.href || '')));
    const link = links.length > 0 ? links[links.length - 1] : null;
    if (!link || link.sheet) {
        return Promise.resolve();
    }
    return new Promise((resolve) => {
        const done = () => {
            clearTimeout(timer);
            link.removeEventListener?.('load', done);
            link.removeEventListener?.('error', done);
            resolve();
        };
        const timer = setTimeout(done, timeoutMs);
        link.addEventListener?.('load', done, { once: true });
        link.addEventListener?.('error', done, { once: true });
    });
}

export function isCoreCssLoaded() {
    if (typeof document === 'undefined') {
        return true;
    }
    if (typeof document.querySelector === 'function') {
        const coreLink = document.querySelector('link[rel="stylesheet"][href*="file-manager-bundle/styles/core"]');
        if (coreLink?.sheet) {
            return true;
        }
        // Check CSS sentinel before assuming split CSS means core.css is absent (supports inlined core.css builds).
        const hasSplitLink = Boolean(document.querySelector('link[rel="stylesheet"][href*="file-manager-bundle/styles/browser"]:not([href*="browser-overlays"]), link[rel="stylesheet"][href*="file-manager-bundle/styles/picker"], link[rel="stylesheet"][href*="file-manager-bundle/styles/dialog"]'));
        if (hasSplitLink) {
            try {
                if (typeof window !== 'undefined' && typeof window.getComputedStyle === 'function' && document.documentElement) {
                    return window.getComputedStyle(document.documentElement).getPropertyValue('--liveux-fm-core-css').trim() === '1';
                }
            } catch (_) {}
            return false;
        }
    }
    try {
        if (typeof window !== 'undefined' && typeof window.getComputedStyle === 'function' && document.documentElement) {
            return window.getComputedStyle(document.documentElement).getPropertyValue('--liveux-fm-core-css').trim() === '1';
        }
    } catch (_) {}
    return false;
}

export function ensureLazyThemeCss(theme) {
    const clean = String(theme || '').trim();
    if (typeof document === 'undefined' || !LAZY_BUILTIN_THEMES.has(clean)) {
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
    if (inflight?.[clean]) {
        return inflight[clean];
    }
    if (isCoreCssLoaded()) {
        loaded?.add(clean);
        return Promise.resolve();
    }
    const p = import('./theme_css_module.js')
        .then((m) => m.loadBuiltinThemeCss(clean, { skipCoreCheck: true }))
        .catch(() => {})
        .finally(() => {
            if (inflight && inflight[clean] === p) {
                delete inflight[clean];
            }
        });
    if (inflight) {
        inflight[clean] = p;
    }
    return p;
}
