/**
 * Shared CSS value & SVG presentation attribute security validator
 * used by DialogController (HTML fragment sanitizer) and BrowserController (SVG icon sanitizer).
 */

export const CSS_WS_RE = /[\u0000-\u0020]+/g;
export const SAFE_HASH_REF_RE = /^#[a-zA-Z0-9_.:-]+$/;

const CSS_CONTROL_RE = /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/;
const TRIVIAL_SAFE_CSS_RE = /^(?:none|currentcolor|transparent|inherit|initial|unset|auto|#[0-9a-f]{3,8}|[a-z-]+)$/i;
const CSS_DANGEROUS_TOKENS_RE = /@import|javascript:|vbscript:|expression\(|-moz-binding|behavior:|(?:-webkit-)?image-set\(|(?:-webkit-)?cross-fade\(|(?:-moz-)?element\(|data:/i;

function hasCommentInsideUrl(raw) {
    const lower = raw.toLowerCase();
    let idx = lower.indexOf('url');
    while (idx !== -1) {
        let pos = idx + 3;
        while (pos < lower.length && lower.charCodeAt(pos) <= 32) {
            pos += 1;
        }
        if (lower.charCodeAt(pos) === 40) {
            const close = lower.indexOf(')', pos + 1);
            if (close === -1) {
                return false;
            }
            const inner = lower.slice(pos + 1, close);
            if (inner.includes('/*') || inner.includes('*/')) {
                return true;
            }
            idx = lower.indexOf('url', close + 1);
            continue;
        }
        idx = lower.indexOf('url', idx + 3);
    }
    return false;
}
const CSS_UNSAFE_FUNC_RE = /(?:url|src|image)\((?!(["']?)#[a-z0-9_.:-]+\1\))/i;
const CSS_ESCAPE_LINE_RE = /\\(?:\r\n|[\r\n\f])/g;
const CSS_ESCAPE_CHAR_RE = /\\([0-9a-fA-F]{1,6})\s?|\\([^\r\n\f0-9a-fA-F])/g;
const CSS_COMMENT_OR_STRING_RE = /"[^"\\\r\n\f]*(?:\\.[^"\\\r\n\f]*)*"|'[^'\\\r\n\f]*(?:\\.[^'\\\r\n\f]*)*'|\\.|\/\*[\s\S]*?\*\//g;
const CSS_STRING_RE = /"[^"\\\r\n\f]*(?:\\.[^"\\\r\n\f]*)*"|'[^'\\\r\n\f]*(?:\\.[^'\\\r\n\f]*)*'/g;
const CSS_COMPLEX_SYNTAX_RE = /[\\("'/@*]/;

function decodeCssEscapes(s) {
    return String(s || '')
        .replace(CSS_ESCAPE_LINE_RE, '')
        .replace(CSS_ESCAPE_CHAR_RE, (_, hex, ch) => {
            if (hex) {
                const cp = parseInt(hex, 16);
                return cp > 0 && cp <= 0x10FFFF ? String.fromCodePoint(cp) : '\uFFFD';
            }
            return ch || '';
        });
}

function stripCssCommentsPreservingStrings(s) {
    return String(s || '').replace(CSS_COMMENT_OR_STRING_RE, (m) => (m.startsWith('/*') ? ' ' : m));
}

function hasDangerousCssTokens(css) {
    const compact = String(css || '').replace(CSS_WS_RE, '');
    if (CSS_DANGEROUS_TOKENS_RE.test(compact)) {
        return true;
    }
    return CSS_UNSAFE_FUNC_RE.test(compact);
}

export function hasUnsafeCssValue(rawCss) {
    const raw = String(rawCss ?? '');
    if (raw === '') {
        return false;
    }
    if (CSS_CONTROL_RE.test(raw)) {
        return true;
    }
    const trimmed = raw.trim();
    if (trimmed === '' || TRIVIAL_SAFE_CSS_RE.test(trimmed)) {
        return false;
    }
    if (!CSS_COMPLEX_SYNTAX_RE.test(raw)) {
        return hasDangerousCssTokens(raw);
    }
    if (hasCommentInsideUrl(raw)) {
        return true;
    }

    const rawDecoded = raw.includes('\\') ? decodeCssEscapes(raw) : raw;
    const withoutComments = raw.includes('/*') || raw.includes('*/')
        ? stripCssCommentsPreservingStrings(raw)
        : raw;
    const withoutStrings = withoutComments.replace(CSS_STRING_RE, '');
    if (
        withoutStrings.includes('/*')
        || withoutStrings.includes('*/')
        || withoutStrings.includes('"')
        || withoutStrings.includes("'")
    ) {
        return true;
    }
    const rawDecodedWithoutComments = rawDecoded === raw
        ? withoutComments
        : stripCssCommentsPreservingStrings(rawDecoded);
    const rawDecodedWithoutStrings = rawDecodedWithoutComments.replace(CSS_STRING_RE, '');
    if (rawDecodedWithoutStrings.includes('/*') || rawDecodedWithoutStrings.includes('*/')) {
        return true;
    }
    const decoded = withoutComments.includes('\\') ? decodeCssEscapes(withoutComments) : withoutComments;
    const decodedAgain = decoded.includes('\\') ? decodeCssEscapes(decoded) : decoded;
    const decodedNoStr = decoded.replace(CSS_STRING_RE, '');
    if (decodedNoStr.includes('/*') || decodedNoStr.includes('*/')) {
        return true;
    }
    if (hasDangerousCssTokens(raw)) {
        return true;
    }
    if (rawDecoded !== raw && hasDangerousCssTokens(rawDecoded)) {
        return true;
    }
    if (withoutComments !== raw && hasDangerousCssTokens(withoutComments)) {
        return true;
    }
    if (decoded !== withoutComments && decoded !== raw && hasDangerousCssTokens(decoded)) {
        return true;
    }
    if (decodedAgain !== decoded && hasDangerousCssTokens(decodedAgain)) {
        return true;
    }
    if (rawDecodedWithoutComments !== withoutComments && rawDecodedWithoutComments !== rawDecoded && hasDangerousCssTokens(rawDecodedWithoutComments)) {
        return true;
    }
    return false;
}
