#!/usr/bin/env node
/**
 * Official production minifier for @liveux/file-manager-bundle.
 *
 * Minifies readable ES modules & core.css into assets/dist/ while preserving:
 *  - Clean ESM imports/exports (compatible with both Symfony AssetMapper & Webpack Encore)
 *  - Exact directory structure so relative imports & CSS url('../images/...') work zero-config
 *  - External @hotwired/stimulus import (never bundled)
 *
 * Usage:
 *   npm run build        -> rebuilds assets/dist/
 *   npm run build:check  -> exits non-zero if assets/dist/ is stale or out of sync (CI guard)
 */
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';
import esbuild from 'esbuild';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const DIST_DIR = path.join(__dirname, 'dist');
const CHECK_ONLY = process.argv.includes('--check');

const JS_FILES = [
    'controllers/browser_controller.js',
    'controllers/dialog_controller.js',
    'controllers/dropzone_controller.js',
    'controllers/picker_controller.js',
    'js/action_runtime_module.js',
    'js/builtin_icons_module.js',
    'js/clipboard_bulk_module.js',
    'js/context_menu_module.js',
    'js/crud_modals_module.js',
    'js/css_sanitizer_module.js',
    'js/dialog_runtime_module.js',
    'js/drag_drop_module.js',
    'js/file_manager_api.js',
    'js/folder_badges_module.js',
    'js/image_editor_module.js',
    'js/inspector_module.js',
    'js/keyboard_module.js',
    'js/move_modal_module.js',
    'js/navigation_async_module.js',
    'js/picker_gallery_module.js',
    'js/preview_lightbox_module.js',
    'js/secondary_modals_module.js',
    'js/sidebar_async_module.js',
    'js/theme_css_module.js',
    'js/trash_module.js',
    'js/ui_icons_module.js',
    'js/upload_engine_module.js',
    'js/upload_modal_module.js',
    'js/url_guard_module.js',
    'js/integrations/_url_guard.js',
    'js/integrations/ckeditor5_adapter.js',
    'js/integrations/editorjs_adapter.js',
    'js/integrations/grapesjs_adapter.js',
    'js/integrations/lexical_adapter.js',
    'js/integrations/quill_adapter.js',
    'js/integrations/summernote_adapter.js',
    'js/integrations/tinymce_adapter.js',
    'js/integrations/tiptap_adapter.js',
    'js/integrations/trix_adapter.js',
];

const CSS_FILES = [
    'styles/core.css',
    'styles/dropzone.css',
];

function extractCssSlice(css, name) {
    const startTag = `/* @liveux-slice:${name}-start */`;
    const endTag = `/* @liveux-slice:${name}-end */`;
    const startIdx = css.indexOf(startTag);
    const endIdx = css.indexOf(endTag);
    if (startIdx === -1 || endIdx === -1 || endIdx < startIdx) {
        throw new Error(`Missing or malformed CSS slice marker "${name}" in styles/core.css`);
    }
    return css.slice(startIdx + startTag.length, endIdx).trim();
}

function stripCssSlice(css, name) {
    const startTag = `/* @liveux-slice:${name}-start */`;
    const endTag = `/* @liveux-slice:${name}-end */`;
    const startIdx = css.indexOf(startTag);
    const endIdx = css.indexOf(endTag);
    if (startIdx === -1 || endIdx === -1 || endIdx < startIdx) {
        throw new Error(`Missing or malformed CSS slice marker "${name}" in styles/core.css`);
    }
    return `${css.slice(0, startIdx)}\n${css.slice(endIdx + endTag.length)}`;
}

function splitTopLevelSelectors(rawSelectors) {
    const out = [];
    let cur = '';
    let parenDepth = 0;
    let bracketDepth = 0;
    let quote = '';
    for (let i = 0; i < rawSelectors.length; i += 1) {
        const ch = rawSelectors[i];
        if (quote) {
            cur += ch;
            if (ch === '\\' && i + 1 < rawSelectors.length) {
                cur += rawSelectors[++i];
            } else if (ch === quote) {
                quote = '';
            }
            continue;
        }
        if (ch === '"' || ch === "'") {
            quote = ch;
            cur += ch;
            continue;
        }
        if (ch === '(') {
            parenDepth += 1;
            cur += ch;
            continue;
        }
        if (ch === ')') {
            parenDepth = Math.max(0, parenDepth - 1);
            cur += ch;
            continue;
        }
        if (ch === '[') {
            bracketDepth += 1;
            cur += ch;
            continue;
        }
        if (ch === ']') {
            bracketDepth = Math.max(0, bracketDepth - 1);
            cur += ch;
            continue;
        }
        if (ch === ',' && parenDepth === 0 && bracketDepth === 0) {
            const trimmed = cur.trim();
            if (trimmed) {
                out.push(trimmed);
            }
            cur = '';
            continue;
        }
        cur += ch;
    }
    const tail = cur.trim();
    if (tail) {
        out.push(tail);
    }
    return out;
}

const PICKER_DEAD_CLASS_TOKENS = [
    '.liveux-fm-select',
    '.liveux-fm-search-',
    '.liveux-fm-checkbox',
    '.liveux-fm-color-input',
    '.liveux-fm-label',
    '.liveux-fm-modal-',
    '.liveux-fm-ctx-',
    '.liveux-fm-popover',
    '.liveux-fm-bulkbar',
    '.liveux-fm-lightbox',
    '.liveux-fm-tree-',
    '.liveux-fm-hide-sm',
    '.liveux-fm-hide-md',
    '.liveux-fm-list-header',
    '.liveux-fm-drop-overlay',
    '.liveux-fm-btn-subtle',
    '.liveux-fm-btn-outline-primary',
    '.liveux-fm-btn-danger',
    '.liveux-fm-btn-outline-success',
    '.liveux-fm-btn-ghost',
    '.liveux-fm-btn-link',
    '.liveux-fm-btn-icon',
    '.liveux-fm-btn-group',
    '.liveux-fm-card-more',
    '.liveux-fm-textarea',
    '.liveux-fm-stage[data-fit=',
    '.liveux-fm-badge.is-success',
    '.liveux-fm-badge.is-pill',
    '.liveux-fm-badge.is-accent',
    '.liveux-fm-badge.is-primary',
    '.liveux-fm-row-between',
    '.liveux-fm-row-wrap',
    '.liveux-fm-w-full',
    '.liveux-fm-break',
    '.liveux-fm-empty',
    'a.liveux-fm-btn',
];
const PICKER_DEAD_EXACT_CLASS_RE = /\.liveux-fm-row(?![-a-z0-9_])/;

function stripCssCommentsSafe(css) {
    let out = '';
    const len = css.length;
    let i = 0;
    let quote = '';
    while (i < len) {
        const ch = css[i];
        if (quote) {
            out += ch;
            if (ch === '\\' && i + 1 < len) {
                out += css[i + 1];
                i += 2;
                continue;
            }
            if (ch === quote) {
                quote = '';
            }
            i += 1;
            continue;
        }
        if (ch === '"' || ch === "'") {
            quote = ch;
            out += ch;
            i += 1;
            continue;
        }
        if (ch === '/' && css[i + 1] === '*') {
            const end = css.indexOf('*/', i + 2);
            i = end === -1 ? len : end + 2;
            continue;
        }
        out += ch;
        i += 1;
    }
    return out;
}

function findMatchingBraceEnd(css, openBraceIdx) {
    const len = css.length;
    let depth = 1;
    let i = openBraceIdx + 1;
    let quote = '';
    while (i < len && depth > 0) {
        const ch = css[i];
        if (quote) {
            if (ch === '\\') {
                i += 2;
                continue;
            }
            if (ch === quote) {
                quote = '';
            }
            i += 1;
            continue;
        }
        if (ch === '"' || ch === "'") {
            quote = ch;
        } else if (ch === '{') {
            depth += 1;
        } else if (ch === '}') {
            depth -= 1;
            if (depth === 0) {
                return i;
            }
        }
        i += 1;
    }
    return len - 1;
}

function walkCssTopLevelBlocks(cleanedCss, onStatement) {
    const len = cleanedCss.length;
    let i = 0;
    while (i < len) {
        while (i < len && /\s/.test(cleanedCss[i])) {
            i += 1;
        }
        if (i >= len) {
            break;
        }
        const start = i;
        let quote = '';
        let openBrace = -1;
        let semi = -1;
        while (i < len) {
            const ch = cleanedCss[i];
            if (quote) {
                if (ch === '\\') {
                    i += 2;
                    continue;
                }
                if (ch === quote) {
                    quote = '';
                }
                i += 1;
                continue;
            }
            if (ch === '"' || ch === "'") {
                quote = ch;
            } else if (ch === '{') {
                openBrace = i;
                break;
            } else if (ch === ';') {
                semi = i;
                break;
            }
            i += 1;
        }
        if (semi !== -1) {
            onStatement({ kind: 'semi', raw: cleanedCss.slice(start, semi + 1) });
            i = semi + 1;
            continue;
        }
        if (openBrace === -1) {
            break;
        }
        const closeBrace = findMatchingBraceEnd(cleanedCss, openBrace);
        const header = cleanedCss.slice(start, openBrace).trim();
        const body = cleanedCss.slice(openBrace + 1, closeBrace);
        onStatement({ kind: 'block', header, body });
        i = closeBrace + 1;
    }
}

function filterCssRulesByPredicate(css, transformSelector, { preserveAtRules = true, alreadyStripped = false } = {}) {
    const cleaned = alreadyStripped ? css : stripCssCommentsSafe(css);
    const out = [];
    walkCssTopLevelBlocks(cleaned, (stmt) => {
        if (stmt.kind === 'semi') {
            if (preserveAtRules) {
                out.push(stmt.raw);
            }
            return;
        }
        if (stmt.header.startsWith('@')) {
            if (/^@(?:(?:-webkit-)?keyframes|font-face|property)\b/i.test(stmt.header)) {
                if (preserveAtRules) {
                    out.push(`${stmt.header} {${stmt.body}}`);
                }
                return;
            }
            const filteredInner = filterCssRulesByPredicate(stmt.body, transformSelector, { preserveAtRules, alreadyStripped: true }).trim();
            if (filteredInner) {
                out.push(`${stmt.header} {\n${filteredInner}\n}`);
            }
            return;
        }
        const parts = splitTopLevelSelectors(stmt.header);
        const kept = [];
        for (const rawSel of parts) {
            const next = transformSelector(rawSel);
            if (next) {
                kept.push(next);
            }
        }
        if (kept.length > 0) {
            out.push(`${kept.join(', ')} {${stmt.body}}`);
        }
    });
    return out.join('\n');
}

function splitCssDeclarations(body) {
    const decls = [];
    const len = body.length;
    let start = 0;
    let quote = '';
    let paren = 0;
    for (let i = 0; i < len; i += 1) {
        const ch = body[i];
        if (quote) {
            if (ch === '\\') {
                i += 1;
                continue;
            }
            if (ch === quote) {
                quote = '';
            }
            continue;
        }
        if (ch === '"' || ch === "'") {
            quote = ch;
        } else if (ch === '(') {
            paren += 1;
        } else if (ch === ')') {
            paren = Math.max(0, paren - 1);
        } else if (ch === ';' && paren === 0) {
            const chunk = body.slice(start, i).trim();
            if (chunk) {
                decls.push(chunk);
            }
            start = i + 1;
        }
    }
    const tail = body.slice(start).trim();
    if (tail) {
        decls.push(tail);
    }
    return decls;
}

function pruneUnusedCssCustomProperties(css, preserveNames = []) {
    const cleaned = stripCssCommentsSafe(css);
    const varDefs = new Map();
    const directRefs = new Set(preserveNames);
    const extractVarRefs = (text) => {
        const refs = [];
        const re = /var\(\s*(--liveux-fm-[a-z0-9-]+)/gi;
        let m;
        while ((m = re.exec(text)) !== null) {
            refs.push(m[1]);
        }
        return refs;
    };
    const collectFromBlocks = (src) => {
        walkCssTopLevelBlocks(src, (stmt) => {
            if (stmt.kind !== 'block') {
                return;
            }
            if (stmt.header.startsWith('@')) {
                if (!/^@(?:(?:-webkit-)?keyframes|font-face|property)\b/i.test(stmt.header)) {
                    collectFromBlocks(stmt.body);
                } else {
                    for (const r of extractVarRefs(stmt.body)) {
                        directRefs.add(r);
                    }
                }
                return;
            }
            for (const decl of splitCssDeclarations(stmt.body)) {
                const colonIdx = decl.indexOf(':');
                if (colonIdx === -1) {
                    continue;
                }
                const prop = decl.slice(0, colonIdx).trim();
                const val = decl.slice(colonIdx + 1);
                if (prop.startsWith('--liveux-fm-')) {
                    if (!varDefs.has(prop)) {
                        varDefs.set(prop, new Set());
                    }
                    const depSet = varDefs.get(prop);
                    for (const r of extractVarRefs(val)) {
                        depSet.add(r);
                    }
                } else {
                    for (const r of extractVarRefs(val)) {
                        directRefs.add(r);
                    }
                }
            }
        });
    };
    collectFromBlocks(cleaned);

    // Fixed-point closure over transitive custom property references (e.g. --a: var(--b))
    const needed = new Set(directRefs);
    let changed = true;
    while (changed) {
        changed = false;
        for (const name of Array.from(needed)) {
            const deps = varDefs.get(name);
            if (!deps) {
                continue;
            }
            for (const dep of deps) {
                if (!needed.has(dep)) {
                    needed.add(dep);
                    changed = true;
                }
            }
        }
    }

    const rebuild = (src) => {
        const out = [];
        walkCssTopLevelBlocks(src, (stmt) => {
            if (stmt.kind === 'semi') {
                out.push(stmt.raw);
                return;
            }
            if (stmt.header.startsWith('@')) {
                if (/^@(?:(?:-webkit-)?keyframes|font-face|property)\b/i.test(stmt.header)) {
                    out.push(`${stmt.header} {${stmt.body}}`);
                    return;
                }
                const inner = rebuild(stmt.body).trim();
                if (inner) {
                    out.push(`${stmt.header} {\n${inner}\n}`);
                }
                return;
            }
            const keptDecls = [];
            for (const decl of splitCssDeclarations(stmt.body)) {
                const colonIdx = decl.indexOf(':');
                if (colonIdx === -1) {
                    keptDecls.push(decl);
                    continue;
                }
                const prop = decl.slice(0, colonIdx).trim();
                if (prop.startsWith('--liveux-fm-') && !needed.has(prop)) {
                    continue;
                }
                keptDecls.push(decl);
            }
            if (keptDecls.length > 0) {
                out.push(`${stmt.header} { ${keptDecls.join('; ')}; }`);
            }
        });
        return out.join('\n');
    };

    return rebuild(cleaned);
}

function stripBrowserOnlySelectorsForPicker(css) {
    const withoutDialogArmor = css.includes('/* @liveux-slice:dialog-armor-start */')
        ? stripCssSlice(css, 'dialog-armor')
        : css;

    return filterCssRulesByPredicate(withoutDialogArmor, (rawSel) => {
        let sel = rawSel;
        if (sel.includes('.liveux-fm-picker')) {
            // Preserve zero-specificity `:where(...)` while collapsing `:is(...)` to `.liveux-fm-picker`.
            sel = sel
                .replace(/:where\(\s*\.liveux-fm-root\s*,\s*\.liveux-fm-picker(?:\s*,\s*dialog\.liveux-fm-dialog)?\s*\)/g, ':where(.liveux-fm-picker)')
                .replace(/:where\(\s*\.liveux-fm-picker\s*,\s*\.liveux-fm-root(?:\s*,\s*dialog\.liveux-fm-dialog)?\s*\)/g, ':where(.liveux-fm-picker)')
                .replace(/:is\(\s*\.liveux-fm-root\s*,\s*\.liveux-fm-picker(?:\s*,\s*dialog\.liveux-fm-dialog)?\s*\)/g, '.liveux-fm-picker')
                .replace(/:is\(\s*\.liveux-fm-picker\s*,\s*\.liveux-fm-root(?:\s*,\s*dialog\.liveux-fm-dialog)?\s*\)/g, '.liveux-fm-picker');
        } else if (sel.includes('.liveux-fm-root') || sel.includes('dialog.liveux-fm-dialog')) {
            return null;
        }
        // Drop browser-only descendant dark-theme selectors (`[data-fm-color-scheme="..."] [data-liveux-theme="..."]`);
        // pickers place both attributes on the same root element.
        if (/^\[data-fm-color-scheme="(?:dark|light)"\]\s+\[data-liveux-theme=/.test(sel.trim())) {
            return null;
        }
        if (PICKER_DEAD_EXACT_CLASS_RE.test(sel)) {
            return null;
        }
        for (const deadToken of PICKER_DEAD_CLASS_TOKENS) {
            if (sel.includes(deadToken)) {
                return null;
            }
        }
        return sel;
    });
}

function stripPickerSelectorsForBrowser(css) {
    return filterCssRulesByPredicate(css, (rawSel) => {
        const trimmed = rawSel.trim();
        if (
            trimmed === 'dialog.liveux-fm-dialog'
            || trimmed === 'dialog.liveux-fm-dialog *'
            || trimmed.startsWith('dialog.liveux-fm-dialog *:')
        ) {
            return null;
        }
        if (!rawSel.includes('.liveux-fm-picker') && !rawSel.includes('dialog.liveux-fm-dialog')) {
            return rawSel;
        }
        if (rawSel.includes('.liveux-fm-root')) {
            return rawSel
                .replace(/:where\(\s*\.liveux-fm-root\s*,\s*\.liveux-fm-picker\s*,\s*dialog\.liveux-fm-dialog\s*\)/g, ':where(.liveux-fm-root)')
                .replace(/:is\(\s*\.liveux-fm-root\s*,\s*\.liveux-fm-picker\s*,\s*dialog\.liveux-fm-dialog\s*\)/g, '.liveux-fm-root')
                .replace(/:where\(\s*\.liveux-fm-root\s*,\s*\.liveux-fm-picker\s*\)/g, ':where(.liveux-fm-root)')
                .replace(/:where\(\s*\.liveux-fm-picker\s*,\s*\.liveux-fm-root\s*\)/g, ':where(.liveux-fm-root)')
                .replace(/:is\(\s*\.liveux-fm-root\s*,\s*\.liveux-fm-picker\s*\)/g, '.liveux-fm-root')
                .replace(/:is\(\s*\.liveux-fm-picker\s*,\s*\.liveux-fm-root\s*\)/g, '.liveux-fm-root');
        }
        if (rawSel.includes('.liveux-fm-picker')) {
            return null;
        }
        return rawSel;
    });
}

function stripNonDialogSelectorsForDialog(css) {
    return filterCssRulesByPredicate(css, (rawSel) => {
        if (rawSel.includes('dialog.liveux-fm-dialog')) {
            return rawSel
                .replace(/:where\(\s*\.liveux-fm-root\s*,\s*\.liveux-fm-picker\s*,\s*dialog\.liveux-fm-dialog\s*\)/g, ':where(dialog.liveux-fm-dialog)')
                .replace(/:is\(\s*\.liveux-fm-root\s*,\s*\.liveux-fm-picker\s*,\s*dialog\.liveux-fm-dialog\s*\)/g, 'dialog.liveux-fm-dialog');
        }
        if (rawSel.includes('.liveux-fm-root') || rawSel.includes('.liveux-fm-picker')) {
            return null;
        }
        return rawSel;
    });
}

const LAZY_THEMES = ['tailwind', 'shadcn', 'flowbite', 'daisyui', 'tabler', 'preline', 'material', 'unstyled'];
const LAZY_THEME_RE = new RegExp(`\\[data-liveux-theme="(?:${LAZY_THEMES.join('|')})"\\]`);
const OVERLAY_SLICES = [
    'overlay-fullscreen',
    'overlay-bulkbar',
    'overlay-banner',
    'overlay-upload-queue',
    'overlay-drop',
    'overlay-btn-variants',
    'overlay-picker-outline-danger',
    'overlay-badge-variants',
    'overlay-form-extras',
    'overlay-progress-alert',
    'overlay-inspector-media',
    'overlay-inspector-content',
    'overlay-ctx-popover',
    'overlay-modal-lightbox',
    'overlay-progress-states',
    'overlay-lightbox-media',
    'overlay-focal',
    'overlay-move-scrollbar',
    'overlay-usage-guard',
    'overlay-badge-quota',
    'overlay-armor-range',
    'overlay-marquee',
    'overlay-bidi',
    'overlay-rtl-extras',
];
const PICKER_GALLERY_SLICES = [
    'picker-gallery-a',
    'picker-gallery-b',
    'picker-gallery-c',
    'picker-gallery-d',
    'picker-reorder',
];

function rgbaToHex8(match, rStr, gStr, bStr, aStr) {
    const r = Number(rStr);
    const g = Number(gStr);
    const b = Number(bStr);
    const a = Number(aStr);
    if (
        !Number.isInteger(r) || !Number.isInteger(g) || !Number.isInteger(b)
        || r < 0 || r > 255 || g < 0 || g > 255 || b < 0 || b > 255
        || !Number.isFinite(a) || a < 0 || a > 1
    ) {
        return match;
    }
    const hex2 = (n) => Math.max(0, Math.min(255, n)).toString(16).padStart(2, '0');
    const alphaByte = Math.round(a * 255);
    if (alphaByte === 255) {
        return `#${hex2(r)}${hex2(g)}${hex2(b)}`.replace(/^#([0-9a-f])\1([0-9a-f])\2([0-9a-f])\3$/i, '#$1$2$3');
    }
    const hex8 = `#${hex2(r)}${hex2(g)}${hex2(b)}${hex2(alphaByte)}`;
    return hex8.replace(/^#([0-9a-f])\1([0-9a-f])\2([0-9a-f])\3([0-9a-f])\4$/i, '#$1$2$3$4');
}

function compactCssValueOutsideQuotes(rawVal) {
    let out = '';
    let buf = '';
    let quote = '';
    const flush = () => {
        if (!buf) {
            return;
        }
        out += buf
            .replace(/\s+/g, ' ')
            .replace(/\s*,\s*/g, ',')
            .replace(/\(\s+/g, '(')
            .replace(/\s+\)/g, ')')
            .replace(/rgba\((\d{1,3}),(\d{1,3}),(\d{1,3}),(0?\.\d+|1(?:\.0+)?|0)\)/gi, rgbaToHex8)
            .replace(/#([0-9a-f])\1([0-9a-f])\2([0-9a-f])\3\b/gi, '#$1$2$3');
        buf = '';
    };
    const trimmed = rawVal.trim();
    for (let i = 0; i < trimmed.length; i += 1) {
        const ch = trimmed[i];
        if (quote) {
            out += ch;
            if (ch === '\\' && i + 1 < trimmed.length) {
                i += 1;
                out += trimmed[i];
            } else if (ch === quote) {
                quote = '';
            }
            continue;
        }
        if (ch === '"' || ch === "'") {
            flush();
            quote = ch;
            out += ch;
            continue;
        }
        buf += ch;
    }
    flush();
    return out.trim();
}

function minifyCssCustomProperties(css) {
    return css.replace(/(--liveux-fm-[a-z0-9-]+)\s*:\s*([^;{}]+)/gi, (_full, prop, rawVal) => {
        if (rawVal.includes('url(')) {
            return `${prop}:${rawVal.trim()}`;
        }
        return `${prop}:${compactCssValueOutsideQuotes(rawVal)}`;
    });
}

function stripLazyThemesFromCss(css) {
    return filterCssRulesByPredicate(css, (rawSel) => (LAZY_THEME_RE.test(rawSel) ? null : rawSel));
}

function extractSingleThemeCss(fullCss, themeName) {
    const token = `[data-liveux-theme="${themeName}"]`;
    const matchTheme = (rawSel) => (rawSel.includes(token) ? rawSel : null);
    return filterCssRulesByPredicate(fullCss, matchTheme, { preserveAtRules: false }).trim();
}

function scopeUnscopedCssSelectors(css, scopeSelector) {
    const lowSpecScope = `:where(${scopeSelector})`;
    return filterCssRulesByPredicate(css, (rawSel) => {
        const sel = rawSel.trim();
        if (!sel) {
            return null;
        }
        if (
            sel.startsWith(scopeSelector)
            || sel.startsWith(`:where(${scopeSelector}`)
            || sel.startsWith(`:is(${scopeSelector}`)
            || sel.startsWith(':root')
            || sel.startsWith('[data-fm-color-scheme')
            || sel.startsWith('[data-liveux-theme')
        ) {
            return sel;
        }
        if (sel.startsWith('[dir="rtl"] ') || sel.startsWith('[dir="ltr"] ')) {
            const dirAttr = sel.slice(0, 11);
            const rest = sel.slice(12).trim();
            return `${dirAttr}${lowSpecScope} ${rest}, ${dirAttr} ${lowSpecScope} ${rest}`;
        }
        return `${lowSpecScope} ${sel}`;
    });
}

function buildDerivedCssBundles(coreCss) {
    const dialogCssRaw = [
        extractCssSlice(coreCss, 'root-tokens'),
        stripNonDialogSelectorsForDialog(extractCssSlice(coreCss, 'dark-root-tokens')),
        'dialog.liveux-fm-dialog, dialog.liveux-fm-dialog * { box-sizing: border-box; }',
        scopeUnscopedCssSelectors(extractCssSlice(coreCss, 'spinner'), 'dialog.liveux-fm-dialog'),
        stripNonDialogSelectorsForDialog(extractCssSlice(coreCss, 'dialog-host')),
        stripNonDialogSelectorsForDialog(extractCssSlice(coreCss, 'dialog-armor')),
        stripNonDialogSelectorsForDialog(extractCssSlice(coreCss, 'reduced-motion')),
        `@media (max-width: 767.98px) {\n${extractCssSlice(coreCss, 'mobile-dialog-inner')}\n}`,
    ].join('\n\n');
    const dialogCss = minifyCssCustomProperties(pruneUnusedCssCustomProperties(dialogCssRaw, ['--liveux-fm-z-base']));

    let pickerWidgetCore = extractCssSlice(coreCss, 'picker-widget');
    for (const pgSlice of ['picker-gallery-a', 'picker-gallery-b', 'picker-gallery-c', 'picker-gallery-d']) {
        pickerWidgetCore = stripCssSlice(pickerWidgetCore, pgSlice);
    }
    const pickerGalleryCssRaw = [
        ':root { --liveux-fm-picker-gallery-css: 1; }',
        ...PICKER_GALLERY_SLICES.map((name) => extractCssSlice(coreCss, name)),
    ].join('\n\n');
    const pickerGalleryCss = minifyCssCustomProperties(pickerGalleryCssRaw);
    const pickerGalleryVarRefs = new Set(['--liveux-fm-accent']);
    for (const m of pickerGalleryCss.matchAll(/var\(\s*(--liveux-fm-[a-z0-9-]+)\b/gi)) {
        pickerGalleryVarRefs.add(m[1]);
    }

    const pickerCssRaw = [
        extractCssSlice(coreCss, 'root-tokens'),
        stripBrowserOnlySelectorsForPicker(extractCssSlice(coreCss, 'dark-root-tokens')),
        stripBrowserOnlySelectorsForPicker(extractCssSlice(coreCss, 'box-sizing')),
        scopeUnscopedCssSelectors(stripBrowserOnlySelectorsForPicker(extractCssSlice(coreCss, 'utilities')), '.liveux-fm-picker'),
        scopeUnscopedCssSelectors(stripBrowserOnlySelectorsForPicker(extractCssSlice(coreCss, 'controls-basic')), '.liveux-fm-picker'),
        scopeUnscopedCssSelectors(stripBrowserOnlySelectorsForPicker(extractCssSlice(coreCss, 'stage-base')), '.liveux-fm-picker'),
        scopeUnscopedCssSelectors(stripBrowserOnlySelectorsForPicker(extractCssSlice(coreCss, 'stage-checker')), '.liveux-fm-picker'),
        pickerWidgetCore,
        stripBrowserOnlySelectorsForPicker(extractCssSlice(coreCss, 'framework-armor')),
        '.liveux-fm-picker [dir="ltr"].liveux-fm-mono { direction: ltr; unicode-bidi: isolate; }',
        stripBrowserOnlySelectorsForPicker(extractCssSlice(coreCss, 'reduced-motion')),
        `@media (max-width: 575.98px) {\n${extractCssSlice(coreCss, 'picker-mobile-inner')}\n}`,
    ].join('\n\n');
    const pickerCss = minifyCssCustomProperties(pruneUnusedCssCustomProperties(pickerCssRaw, Array.from(pickerGalleryVarRefs)));

    const overlayParts = OVERLAY_SLICES.map((name) => extractCssSlice(coreCss, name));
    overlayParts.push(`@media (max-width: 639.98px) {\n${extractCssSlice(coreCss, 'overlay-mobile-popover-inner')}\n}`);
    overlayParts.push(`@media (max-width: 575.98px) {\n${extractCssSlice(coreCss, 'overlay-mobile-modal-inner')}\n${extractCssSlice(coreCss, 'overlay-mobile-upload-inner')}\n}`);
    const browserOverlaysCss = minifyCssCustomProperties(overlayParts.join('\n\n'));

    const lazyThemeOutputs = [];
    const lazyThemeVarRefs = new Set();
    for (const themeName of LAZY_THEMES) {
        const themeCss = minifyCssCustomProperties(extractSingleThemeCss(coreCss, themeName));
        if (themeCss) {
            lazyThemeOutputs.push({ rel: `styles/themes/${themeName}.css`, source: themeCss });
            for (const m of themeCss.matchAll(/var\(\s*(--liveux-fm-[a-z0-9-]+)\b/gi)) {
                lazyThemeVarRefs.add(m[1]);
            }
        }
    }
    const overlayVarRefs = new Set(['--liveux-fm-browser-css', ...lazyThemeVarRefs]);
    for (const m of browserOverlaysCss.matchAll(/var\(\s*(--liveux-fm-[a-z0-9-]+)\b/gi)) {
        overlayVarRefs.add(m[1]);
    }

    let browserCss = coreCss.replace(/\s*--liveux-fm-core-css\s*:\s*1\s*;/g, '');
    for (const slice of [
        'dialog-host', 'dialog-armor', 'mobile-dialog-inner',
        'picker-widget', 'picker-reorder', 'picker-mobile-inner',
        ...OVERLAY_SLICES, 'overlay-mobile-popover-inner', 'overlay-mobile-modal-inner', 'overlay-mobile-upload-inner',
    ]) {
        browserCss = stripCssSlice(browserCss, slice);
    }
    browserCss = stripLazyThemesFromCss(stripPickerSelectorsForBrowser(browserCss));
    browserCss = minifyCssCustomProperties(pruneUnusedCssCustomProperties(browserCss, Array.from(overlayVarRefs)));

    const derived = [
        { rel: 'styles/browser.css', source: browserCss },
        { rel: 'styles/browser-overlays.css', source: browserOverlaysCss },
        { rel: 'styles/dialog.css', source: dialogCss },
        { rel: 'styles/picker.css', source: pickerCss },
        { rel: 'styles/picker-gallery.css', source: pickerGalleryCss },
        ...lazyThemeOutputs,
    ];
    return derived;
}

const BLOCK_TAG_RE = /^<\/?(?:div|ul|ol|li|form|p|h[1-6]|header|footer|section|nav|aside|main|table|thead|tbody|tr|td|th|hr|br|svg|path|g|rect|circle|line|polyline|polygon|template|optgroup|option)\b/i;
const END_BLOCK_TAG_RE = /<\/?(?:div|ul|ol|li|form|p|h[1-6]|header|footer|section|nav|aside|main|table|thead|tbody|tr|td|th|hr|br|svg|path|g|rect|circle|line|polyline|polygon|template|optgroup|option)(?:\s[^>]*)?>$/i;

function compactHtmlTemplateQuasi(raw, isFirst, isLast, inPreBlock) {
    if (inPreBlock || (!raw.includes('\n') && !raw.includes('\r'))) {
        return raw;
    }
    // Whitespace-only indentation segment between `${expr}\n    ${expr}` (outside <pre>/<textarea>)
    if (/^[ \t]*(?:\r?\n[ \t]*)+$/.test(raw)) {
        return isLast ? '' : ' ';
    }
    // Split around inline <pre>/<textarea> spans so one <textarea> never disables compaction for the rest of the template.
    if (/<(?:pre|textarea)\b/i.test(raw) || /<\/(?:pre|textarea)\s*>/i.test(raw)) {
        const pairedRe = /(<(?:pre|textarea)\b[\s\S]*?<\/(?:pre|textarea)\s*>)/gi;
        if (!pairedRe.test(raw)) {
            return raw;
        }
        pairedRe.lastIndex = 0;
        const segments = raw.split(pairedRe);
        if (segments.some((seg, idx) => idx % 2 === 0 && (/<(?:pre|textarea)\b/i.test(seg) || /<\/(?:pre|textarea)\s*>/i.test(seg)))) {
            return raw;
        }
        return segments
            .map((seg, idx) => (idx % 2 === 1
                ? seg
                : compactHtmlTemplateQuasi(seg, isFirst && idx === 0, isLast && idx === segments.length - 1, false)))
            .join('');
    }
    let out = raw;
    // Collapse multi-line attribute lists inside HTML opening tags (`<div class="a"\n   data-x="1">`)
    out = out.replace(/([a-zA-Z0-9_"'\}\/])\r?\n[ \t]+(?=[a-zA-Z0-9_:@-]+(?:=|\s|>)|>)/g, '$1 ');
    // Collapse leading multi-line attribute indentation immediately after `${expr}` inside an opening tag
    out = out.replace(/^[ \t]*(?:\r?\n[ \t]*)+(?=[a-zA-Z0-9_:@-]+=|>)/, ' ');
    // Collapse newline + indentation between tags without overlapping matches (handles consecutive & blank lines).
    // Zero space around block/SVG tags, single space between adjacent inline tags.
    out = out.replace(/>[ \t]*(?:\r?\n[ \t]*)+(?=<)/g, (match, offset, str) => {
        const beforeStart = Math.max(0, str.lastIndexOf('<', offset));
        const beforeTag = str.slice(beforeStart, offset + 1);
        const afterTag = str.slice(offset + match.length, offset + match.length + 24);
        if (END_BLOCK_TAG_RE.test(beforeTag) || BLOCK_TAG_RE.test(afterTag)) {
            return '>';
        }
        return '> ';
    });
    // Collapse newline + indentation right after a tag before `${expr}` or right after `${expr}` before a tag,
    // preserving a single space around inline tags while stripping indentation around block/SVG tags.
    out = out.replace(/(<[^<\r\n]*>)[ \t]*(?:\r?\n[ \t]*)+$/g, (_m, tag) => (END_BLOCK_TAG_RE.test(tag) ? tag : `${tag} `));
    out = out.replace(/(>)[ \t]*(?:\r?\n[ \t]*)+$/g, '$1');
    out = out.replace(/^[ \t]*(?:\r?\n[ \t]*)+(<[^<\r\n]*>)/g, (_m, tag) => (BLOCK_TAG_RE.test(tag) ? tag : ` ${tag}`));
    // Also strip leading newline+indentation before partial opening block tags containing `${...}`
    out = out.replace(/^[ \t]*(?:\r?\n[ \t]*)+(<\/?(?:div|ul|ol|li|form|p|h[1-6]|header|footer|section|nav|aside|main|table|thead|tbody|tr|td|th|hr|br|svg|path|g|rect|circle|line|polyline|polygon|template|optgroup|option)\b)/gi, '$1');
    // Compact whitespace inside static inline style="..." attributes in HTML template quasis
    out = out.replace(/\bstyle="([^"]+)"/g, (_m, cssText) => {
        const compact = cssText.trim().replace(/\s*:\s*/g, ':').replace(/\s*;\s*/g, ';').replace(/;$/, '');
        return `style="${compact}"`;
    });
    if (isFirst) {
        out = out.replace(/^[ \t]*(?:\r?\n[ \t]*)+(?=<)/, '');
    }
    if (isLast) {
        out = out.replace(/(>)[ \t]*(?:\r?\n[ \t]*)+$/, '$1');
        out = out.replace(/[ \t]*(?:\r?\n[ \t]*)+$/, '');
    }
    return out;
}

/**
 * Compacts inter-tag indentation whitespace inside HTML JS template literals without
 * altering strings, comments, regexes, `${...}` expressions, or `<pre>`/`<textarea>` templates.
 */
function compactHtmlTemplatesInJs(source) {
    const len = source.length;
    let i = 0;

    const scanCode = (stopAtBraceClose) => {
        let buf = '';
        let braceDepth = stopAtBraceClose ? 1 : 0;
        let prevNonWs = '';
        while (i < len) {
            const ch = source[i];
            if (ch === "'" || ch === '"') {
                const start = i;
                i += 1;
                while (i < len) {
                    if (source[i] === '\\') { i += 2; continue; }
                    if (source[i] === ch) { i += 1; break; }
                    i += 1;
                }
                buf += source.slice(start, i);
                prevNonWs = ch;
                continue;
            }
            if (ch === '/' && source[i + 1] === '/') {
                const start = i;
                while (i < len && source[i] !== '\n') { i += 1; }
                buf += source.slice(start, i);
                continue;
            }
            if (ch === '/' && source[i + 1] === '*') {
                const start = i;
                const end = source.indexOf('*/', i + 2);
                i = end === -1 ? len : end + 2;
                buf += source.slice(start, i);
                continue;
            }
            // Regex literal heuristic: `/` after operator/punctuation/keyword starts a regex literal
            // (exclude postfix `++` / `--` where `/` is division).
            const trimmedBuf = (ch === '/' && source[i + 1] !== '/' && source[i + 1] !== '*') ? buf.trimEnd() : '';
            const afterIncDec = (prevNonWs === '+' && trimmedBuf.endsWith('++')) || (prevNonWs === '-' && trimmedBuf.endsWith('--'));
            if (ch === '/' && source[i + 1] !== '/' && source[i + 1] !== '*' && !afterIncDec && (prevNonWs === '' || '([{:;,=!?&|+-*%^~<>'.includes(prevNonWs) || /\b(?:return|case|throw|in|of|typeof|void|delete|new|else|do)$/.test(trimmedBuf))) {
                const start = i;
                i += 1;
                let inClass = false;
                while (i < len) {
                    const rc = source[i];
                    if (rc === '\\') { i += 2; continue; }
                    if (rc === '[') { inClass = true; i += 1; continue; }
                    if (rc === ']') { inClass = false; i += 1; continue; }
                    if (rc === '/' && !inClass) { i += 1; break; }
                    if (rc === '\n') { break; }
                    i += 1;
                }
                buf += source.slice(start, i);
                prevNonWs = '/';
                continue;
            }
            if (ch === '`') {
                i += 1;
                const segs = [];
                let q = '';
                while (i < len) {
                    const tc = source[i];
                    if (tc === '\\' && i + 1 < len) {
                        q += tc + source[i + 1];
                        i += 2;
                        continue;
                    }
                    if (tc === '`') {
                        segs.push({ kind: 'q', val: q });
                        i += 1;
                        break;
                    }
                    if (tc === '$' && source[i + 1] === '{') {
                        segs.push({ kind: 'q', val: q });
                        q = '';
                        i += 2;
                        const innerExpr = scanCode(true);
                        segs.push({ kind: 'e', val: innerExpr });
                        continue;
                    }
                    q += tc;
                    i += 1;
                }
                const joinedQuasis = segs.filter((s) => s.kind === 'q').map((s) => s.val).join('');
                const looksLikeHtml = /<[a-z!/]/i.test(joinedQuasis) && joinedQuasis.includes('>');
                let preDepth = 0;
                let tpl = '`';
                const lastIdx = segs.length - 1;
                for (let idx = 0; idx < segs.length; idx += 1) {
                    const s = segs[idx];
                    if (s.kind === 'q') {
                        const opens = (s.val.match(/<(?:pre|textarea)\b[^>]*>/gi) || []).length;
                        const closes = (s.val.match(/<\/(?:pre|textarea)\s*>/gi) || []).length;
                        const skipThisQuasi = preDepth > 0 || opens !== closes;
                        tpl += looksLikeHtml
                            ? compactHtmlTemplateQuasi(s.val, idx === 0, idx === lastIdx, skipThisQuasi)
                            : s.val;
                        preDepth = Math.max(0, preDepth + opens - closes);
                    } else {
                        tpl += `\${${s.val}}`;
                    }
                }
                tpl += '`';
                buf += tpl;
                prevNonWs = '`';
                continue;
            }
            if (stopAtBraceClose) {
                if (ch === '{') {
                    braceDepth += 1;
                } else if (ch === '}') {
                    braceDepth -= 1;
                    if (braceDepth === 0) {
                        i += 1;
                        return buf;
                    }
                }
            }
            buf += ch;
            if (!/\s/.test(ch)) {
                prevNonWs = ch;
            }
            i += 1;
        }
        return buf;
    };

    return scanCode(false);
}

/**
 * Symfony 6.4 AssetMapper's JavaScriptImportPathCompiler regex requires a space
 * after `import` before `{` (`import {...}`) and before quotes (`import "../..."`, `from "../..."`).
 * Token-aware scanner: ONLY rewrites top-level ESM import/export statement syntax outside strings,
 * template literals, comments, and regex literals — never mutating string contents or corrupting `* as`.
 */
function ensureAssetMapperImportSpacing(code) {
    const len = code.length;
    let i = 0;

    const skipString = (quote) => {
        const start = i;
        i += 1;
        while (i < len) {
            if (code[i] === '\\') { i += 2; continue; }
            if (code[i] === quote) { i += 1; break; }
            i += 1;
        }
        return code.slice(start, i);
    };

    const skipRegex = () => {
        const start = i;
        i += 1;
        let inClass = false;
        while (i < len) {
            const rc = code[i];
            if (rc === '\\') { i += 2; continue; }
            if (rc === '[') { inClass = true; i += 1; continue; }
            if (rc === ']') { inClass = false; i += 1; continue; }
            if (rc === '/' && !inClass) {
                i += 1;
                while (i < len && /[a-z]/i.test(code[i])) { i += 1; }
                break;
            }
            if (rc === '\n') { break; }
            i += 1;
        }
        return code.slice(start, i);
    };

    const scan = (stopAtCloseBrace) => {
        let out = '';
        let braceDepth = stopAtCloseBrace ? 1 : 0;
        let atStatementStart = !stopAtCloseBrace;
        let prevNonWs = '';

        while (i < len) {
            const ch = code[i];
            if (ch === "'" || ch === '"') {
                out += skipString(ch);
                atStatementStart = false;
                prevNonWs = ch;
                continue;
            }
            if (ch === '`') {
                const tStart = i;
                i += 1;
                let tOut = '`';
                while (i < len) {
                    const tc = code[i];
                    if (tc === '\\' && i + 1 < len) {
                        tOut += tc + code[i + 1];
                        i += 2;
                        continue;
                    }
                    if (tc === '`') {
                        tOut += '`';
                        i += 1;
                        break;
                    }
                    if (tc === '$' && code[i + 1] === '{') {
                        i += 2;
                        tOut += `\${${scan(true)}}`;
                        continue;
                    }
                    tOut += tc;
                    i += 1;
                }
                void tStart;
                out += tOut;
                atStatementStart = false;
                prevNonWs = '`';
                continue;
            }
            if (ch === '/' && code[i + 1] === '/') {
                const start = i;
                while (i < len && code[i] !== '\n') { i += 1; }
                out += code.slice(start, i);
                continue;
            }
            if (ch === '/' && code[i + 1] === '*') {
                const start = i;
                const end = code.indexOf('*/', i + 2);
                i = end === -1 ? len : end + 2;
                out += code.slice(start, i);
                continue;
            }
            const trimmedOut = (ch === '/' && code[i + 1] !== '/' && code[i + 1] !== '*') ? out.trimEnd() : '';
            const afterIncDec = (prevNonWs === '+' && trimmedOut.endsWith('++')) || (prevNonWs === '-' && trimmedOut.endsWith('--'));
            if (
                ch === '/'
                && code[i + 1] !== '/'
                && code[i + 1] !== '*'
                && !afterIncDec
                && (prevNonWs === '' || '([{:;,=!?&|+-*%^~<>'.includes(prevNonWs) || /\b(?:return|case|throw|in|of|typeof|void|delete|new|else|do)$/.test(trimmedOut))
            ) {
                out += skipRegex();
                atStatementStart = false;
                prevNonWs = '/';
                continue;
            }

            if (!stopAtCloseBrace && braceDepth === 0 && atStatementStart && (code.startsWith('import', i) || code.startsWith('export', i))) {
                const kw = code.startsWith('import', i) ? 'import' : 'export';
                const afterKw = code[i + kw.length] || '';
                const isImportOrReExport = kw === 'import'
                    ? (afterKw !== '(' && afterKw !== '.' && !/[a-zA-Z0-9_$]/.test(afterKw))
                    : (/^\s*[{*]/.test(code.slice(i + kw.length, i + kw.length + 16)));
                if (isImportOrReExport) {
                    const stmtStart = i;
                    let j = i + kw.length;
                    let stmtBrace = 0;
                    while (j < len) {
                        const sc = code[j];
                        if (sc === "'" || sc === '"') {
                            j += 1;
                            while (j < len) {
                                if (code[j] === '\\') { j += 2; continue; }
                                if (code[j] === sc) { j += 1; break; }
                                j += 1;
                            }
                            continue;
                        }
                        if (sc === '{') { stmtBrace += 1; j += 1; continue; }
                        if (sc === '}') { stmtBrace = Math.max(0, stmtBrace - 1); j += 1; continue; }
                        if (stmtBrace === 0 && (sc === ';' || sc === '\n')) {
                            break;
                        }
                        j += 1;
                    }
                    const rawStmt = code.slice(stmtStart, j);
                    if (/^(?:import(?:\s*[{*]|["']|\s+[a-zA-Z_$])|export\s*[{*])/.test(rawStmt)) {
                        const fixed = rawStmt
                            .replace(/^(import|export)(\{|[*])/g, '$1 $2')
                            .replace(/^(import|export)\s*\*\s*as\b/g, '$1 * as')
                            .replace(/^import(["'])/g, 'import $1')
                            .replace(/([}*]|[\w$])\s*from\s*(["'])/g, '$1 from $2');
                        out += fixed;
                        i = j;
                        atStatementStart = false;
                        prevNonWs = fixed.trimEnd().slice(-1) || '';
                        continue;
                    }
                }
            }

            if (ch === '{') {
                braceDepth += 1;
                atStatementStart = false;
            } else if (ch === '}') {
                braceDepth = Math.max(0, braceDepth - 1);
                if (stopAtCloseBrace && braceDepth === 0) {
                    i += 1;
                    return out;
                }
                atStatementStart = !stopAtCloseBrace && braceDepth === 0;
            } else if (ch === ';' || ch === '\n') {
                if (!stopAtCloseBrace && braceDepth === 0) {
                    atStatementStart = true;
                }
            } else if (!/\s/.test(ch)) {
                atStatementStart = false;
            }

            out += ch;
            if (!/\s/.test(ch)) {
                prevNonWs = ch;
            }
            i += 1;
        }

        return out;
    };

    return scan(false);
}

const STATIC_FILES = [
    'images/liveux-logo.webp',
];

function formatKb(bytes) {
    return `${(bytes / 1024).toFixed(1).padStart(6)} KB`;
}

function collectFilesRecursive(dir, baseDir = dir) {
    if (!fs.existsSync(dir)) {
        return [];
    }
    const found = [];
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const fullPath = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            found.push(...collectFilesRecursive(fullPath, baseDir));
        } else if (entry.isFile()) {
            found.push(path.relative(baseDir, fullPath).split(path.sep).join('/'));
        }
    }
    return found.sort();
}

function pruneEmptyDirs(dir, rootDir) {
    if (!fs.existsSync(dir) || dir === rootDir) {
        return;
    }
    if (fs.readdirSync(dir).length === 0) {
        fs.rmdirSync(dir);
        pruneEmptyDirs(path.dirname(dir), rootDir);
    }
}

async function buildOrCheck() {
    const diffs = [];
    const expectedDistPaths = new Set();
    let totalRaw = 0;
    let totalMin = 0;
    let totalGzip = 0;
    let totalBrotli = 0;

    // 0. Ensure every source .js module under controllers/ and js/ is explicitly listed in JS_FILES
    const listedJs = new Set(JS_FILES);
    for (const srcRoot of ['controllers', 'js']) {
        for (const rel of collectFilesRecursive(path.join(__dirname, srcRoot), __dirname)) {
            if (rel.endsWith('.js') && !listedJs.has(rel)) {
                diffs.push(`UNLISTED: ${rel} (register in JS_FILES in assets/build.mjs)`);
            }
        }
    }
    if (!CHECK_ONLY && diffs.length > 0) {
        console.error('Unlisted JS source files found! Register them in assets/build.mjs:');
        for (const d of diffs) {
            console.error(`  - ${d}`);
        }
        process.exit(1);
    }

    if (!CHECK_ONLY) {
        fs.mkdirSync(DIST_DIR, { recursive: true });
    }

    const writeOrVerify = (relPath, expectedBuf) => {
        const normalizedRel = relPath.split(path.sep).join('/');
        expectedDistPaths.add(normalizedRel);
        const dest = path.join(DIST_DIR, relPath);
        if (CHECK_ONLY) {
            if (!fs.existsSync(dest)) {
                diffs.push(`MISSING: dist/${normalizedRel}`);
                return;
            }
            const currentBuf = fs.readFileSync(dest);
            if (!currentBuf.equals(expectedBuf)) {
                diffs.push(`STALE:   dist/${normalizedRel}`);
            }
            return;
        }
        fs.mkdirSync(path.dirname(dest), { recursive: true });
        fs.writeFileSync(dest, expectedBuf);
    };

    const measureCompressed = (minBuf) => {
        if (CHECK_ONLY) {
            return { gz: 0, br: 0 };
        }
        const gzBuf = zlib.gzipSync(minBuf, { level: 9 });
        const brBuf = zlib.brotliCompressSync(minBuf, {
            params: { [zlib.constants.BROTLI_PARAM_QUALITY]: 11 },
        });
        return { gz: gzBuf.length, br: brBuf.length };
    };

    const rows = [];

    // 1. Minify JS ESM modules individually in parallel (bundle: false keeps ESM imports & Stimulus external)
    const jsResults = await Promise.all(JS_FILES.map(async (rel) => {
        const srcPath = path.join(__dirname, rel);
        const rawBuf = fs.readFileSync(srcPath);
        const compactedJs = compactHtmlTemplatesInJs(rawBuf.toString('utf8'));
        const result = await esbuild.transform(compactedJs, {
            loader: 'js',
            format: 'esm',
            target: ['es2022'],
            minify: true,
            legalComments: 'none',
            charset: 'utf8',
        });
        const sf64SafeCode = ensureAssetMapperImportSpacing(result.code);
        const minBuf = Buffer.from(sf64SafeCode, 'utf8');
        const { gz, br } = measureCompressed(minBuf);
        return { rel, raw: rawBuf.length, minBuf, gz, br };
    }));
    for (const item of jsResults) {
        writeOrVerify(item.rel, item.minBuf);
        totalRaw += item.raw;
        totalMin += item.minBuf.length;
        totalGzip += item.gz;
        totalBrotli += item.br;
        rows.push({ file: item.rel, raw: item.raw, min: item.minBuf.length, gz: item.gz, br: item.br });
    }

    // 2. Minify CSS while preserving relative url('../images/...') + emit lightweight dialog.css & picker.css subsets
    let coreCssRaw = '';
    const cssResults = await Promise.all(CSS_FILES.map(async (rel) => {
        const srcPath = path.join(__dirname, rel);
        const rawBuf = fs.readFileSync(srcPath);
        const cssStr = rawBuf.toString('utf8');
        if (rel === 'styles/core.css') {
            coreCssRaw = cssStr;
        }
        const result = await esbuild.transform(minifyCssCustomProperties(stripCssCommentsSafe(cssStr)), {
            loader: 'css',
            target: ['chrome105', 'firefox105', 'safari15.4'],
            minify: true,
            legalComments: 'none',
            charset: 'utf8',
        });
        const minBuf = Buffer.from(result.code, 'utf8');
        const { gz, br } = measureCompressed(minBuf);
        return { rel, raw: rawBuf.length, minBuf, gz, br };
    }));
    for (const item of cssResults) {
        writeOrVerify(item.rel, item.minBuf);
        totalRaw += item.raw;
        totalMin += item.minBuf.length;
        totalGzip += item.gz;
        totalBrotli += item.br;
        rows.push({ file: item.rel, raw: item.raw, min: item.minBuf.length, gz: item.gz, br: item.br });
    }

    const derivedCssResults = await Promise.all(buildDerivedCssBundles(coreCssRaw).map(async (derived) => {
        const rawBuf = Buffer.from(derived.source, 'utf8');
        const result = await esbuild.transform(derived.source, {
            loader: 'css',
            target: ['chrome105', 'firefox105', 'safari15.4'],
            minify: true,
            legalComments: 'none',
            charset: 'utf8',
        });
        const minBuf = Buffer.from(result.code, 'utf8');
        const { gz, br } = measureCompressed(minBuf);
        return { rel: derived.rel, raw: rawBuf.length, minBuf, gz, br };
    }));
    for (const item of derivedCssResults) {
        writeOrVerify(item.rel, item.minBuf);
        rows.push({ file: item.rel, raw: item.raw, min: item.minBuf.length, gz: item.gz, br: item.br });
    }

    // 3. Copy static binary assets (logo WebP)
    for (const rel of STATIC_FILES) {
        const srcPath = path.join(__dirname, rel);
        const rawBuf = fs.readFileSync(srcPath);
        writeOrVerify(rel, rawBuf);
    }

    // 4. Detect (in --check) or remove (in build) stale orphan files inside assets/dist/
    for (const distRel of collectFilesRecursive(DIST_DIR, DIST_DIR)) {
        if (!expectedDistPaths.has(distRel)) {
            if (CHECK_ONLY) {
                diffs.push(`ORPHAN:  dist/${distRel}`);
            } else {
                const orphanPath = path.join(DIST_DIR, distRel);
                fs.unlinkSync(orphanPath);
                pruneEmptyDirs(path.dirname(orphanPath), DIST_DIR);
            }
        }
    }

    if (CHECK_ONLY) {
        if (diffs.length > 0) {
            console.error('assets/dist/ is out of sync with source assets! Run "npm --prefix assets run build":');
            for (const d of diffs) {
                console.error(`  - ${d}`);
            }
            process.exit(1);
        }
        console.log('OK: assets/dist/ is 100% in sync with source assets.');
        return;
    }

    console.log('\nLiveUX FileManagerBundle — Asset Minification Report (assets/dist/):');
    console.log('─'.repeat(84));
    console.log(`${'File'.padEnd(42)} ${'Raw'.padStart(9)} ${'Minified'.padStart(10)} ${'Gzip'.padStart(9)} ${'Brotli'.padStart(9)}`);
    console.log('─'.repeat(84));
    for (const r of rows) {
        console.log(`${r.file.padEnd(42)} ${formatKb(r.raw)} ${formatKb(r.min)} ${formatKb(r.gz)} ${formatKb(r.br)}`);
    }
    console.log('─'.repeat(84));
    const savedPct = ((1 - totalMin / totalRaw) * 100).toFixed(1);
    console.log(`${`TOTAL (-${savedPct}% minified)`.padEnd(42)} ${formatKb(totalRaw)} ${formatKb(totalMin)} ${formatKb(totalGzip)} ${formatKb(totalBrotli)}`);
    console.log('─'.repeat(84) + '\n');
}

buildOrCheck().catch((err) => {
    console.error(err);
    process.exit(1);
});
