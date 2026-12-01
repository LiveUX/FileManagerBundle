import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const assetsDir = path.resolve(__dirname, '../../assets');

/**
 * Loads a real Stimulus controller ESM file from assets/ in Node without requiring npm packages,
 * replacing only the `@hotwired/stimulus` base class import with a lightweight stub.
 */
async function loadStimulusController(relPath) {
    const absPath = path.join(assetsDir, relPath);
    const source = fs.readFileSync(absPath, 'utf8')
        .replace(
            /import\s*\{\s*Controller\s*\}\s*from\s*['"]@hotwired\/stimulus['"]\s*;/,
            'class Controller { constructor() { this.element = null; } }',
        )
        .replace(
            /(from\s+|import\(\s*)(['"])\.\.\/js\/([^'"]+)\2/g,
            (_m, prefix, _q, subPath) => `${prefix}${JSON.stringify(pathToFileURL(path.join(assetsDir, 'js', subPath)).href)}`,
        );
    const dataUrl = `data:text/javascript;base64,${Buffer.from(source, 'utf8').toString('base64')}`;
    const mod = await import(dataUrl);
    return mod.default;
}

function createFakeElement(tag = 'div') {
    const attrs = new Map();
    const classes = new Set();
    const el = {
        tagName: tag.toUpperCase(),
        innerHTML: '',
        textContent: '',
        value: '',
        title: '',
        disabled: false,
        dataset: {},
        style: {},
        attributes: attrs,
        classList: {
            add: (...c) => c.forEach((x) => classes.add(x)),
            remove: (...c) => c.forEach((x) => classes.delete(x)),
            toggle: (c, force) => (force === undefined ? (classes.has(c) ? classes.delete(c) : classes.add(c)) : (force ? classes.add(c) : classes.delete(c))),
            contains: (c) => classes.has(c),
        },
        setAttribute: (k, v) => attrs.set(k, String(v)),
        getAttribute: (k) => attrs.get(k) ?? null,
        removeAttribute: (k) => attrs.delete(k),
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener: () => { },
        removeEventListener: () => { },
        replaceChildren: (...nodes) => {
            el._children = nodes;
        },
        appendChild: (node) => {
            el._children = el._children || [];
            el._children.push(node);
        },
        scrollIntoView: () => { },
        contains: () => false,
        closest: () => null,
        dispatchEvent: () => true,
        open: false,
        showModal() { this.open = true; },
        close() { this.open = false; },
    };
    return el;
}

const MALICIOUS_URLS = [
    'javascript:alert(1)',
    'JaVaScRiPt:alert(1)',
    '  javascript:alert(1)  ',
    '\x01javascript:alert(1)',
    'java\nscript:alert(1)',
    'vbscript:msgbox(1)',
    'data:text/html,<script>alert(1)</script>',
    'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
    'data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+PC9zdmc+',
    'data:image/png;base64,AAA" onerror="alert(1)',
    '//evil.example/xss.png',
    '/\\evil.example/xss.png',
    '\\/evil.example/xss.png',
    'https://evil.example/a\r\nSet-Cookie:a=b',
    'https://evil.example/a\x00.png',
    'blob:https://example.com/uuid-123',
    'file:///etc/passwd',
    'ftp://evil.example/a.png',
    '',
    '   ',
];

const SAFE_HTTP_OR_PATH_URLS = [
    '/uploads/photo.jpg',
    '/_liveux-file-manager/download?profile=default&path=a.pdf',
    'https://cdn.example.com/media/banner.webp?v=123',
    'http://localhost:8000/uploads/file%20name.png',
];

const XSS_PAYLOAD = '"><img src=x onerror=alert(1)><script>alert(2)</script>\'';

/**
 * Parses actual HTML tags and their attribute names/values (outside quoted strings)
 * to assert zero real <script>, zero real on*= event handlers, and zero unsafe src/href values.
 */
function assertSafeRenderedHtml(html, contextLabel) {
    const tagRegex = /<([a-zA-Z][a-zA-Z0-9:-]*)(\s[^>]*)?>/g;
    let match;
    while ((match = tagRegex.exec(html)) !== null) {
        const tagName = match[1].toLowerCase();
        const attrChunk = match[2] || '';
        assert.notEqual(tagName, 'script', `[${contextLabel}] Must not emit <script> tag`);
        assert.notEqual(tagName, 'object', `[${contextLabel}] Must not emit <object> tag`);
        assert.notEqual(tagName, 'embed', `[${contextLabel}] Must not emit <embed> tag`);

        const attrRegex = /([a-zA-Z_:][a-zA-Z0-9_.:-]*)\s*(?:=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g;
        let attrMatch;
        while ((attrMatch = attrRegex.exec(attrChunk)) !== null) {
            const attrName = attrMatch[1].toLowerCase();
            const attrVal = attrMatch[2] ?? attrMatch[3] ?? attrMatch[4] ?? '';
            assert.equal(
                attrName.startsWith('on'),
                false,
                `[${contextLabel}] Must not emit inline event handler "${attrName}" on <${tagName}>`,
            );
            if (['src', 'href', 'xlink:href', 'action', 'formaction'].includes(attrName)) {
                assert.doesNotMatch(
                    attrVal.trim(),
                    /^(javascript|vbscript|data:text\/html|data:image\/svg|\/\/|\/\\)/i,
                    `[${contextLabel}] Unsafe ${attrName}="${attrVal}" on <${tagName}>`,
                );
                assert.doesNotMatch(attrVal, /evil\.com/i, `[${contextLabel}] External evil.com in ${attrName}`);
            }
            if (attrName === 'style') {
                assert.doesNotMatch(attrVal, /(javascript:|expression\s*\(|url\s*\()/i, `[${contextLabel}] Unsafe CSS style="${attrVal}"`);
            }
        }
    }
}

test('BrowserController: isSafeUrl & isSafeHttpOrPathUrl block all bypass vectors', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();

    for (const bad of MALICIOUS_URLS) {
        assert.equal(ctrl.isSafeUrl(bad), false, `isSafeUrl MUST reject: ${JSON.stringify(bad)}`);
        assert.equal(ctrl.isSafeHttpOrPathUrl(bad), false, `isSafeHttpOrPathUrl MUST reject: ${JSON.stringify(bad)}`);
    }

    for (const good of SAFE_HTTP_OR_PATH_URLS) {
        assert.equal(ctrl.isSafeUrl(good), true, `isSafeUrl should allow: ${good}`);
        assert.equal(ctrl.isSafeHttpOrPathUrl(good), true, `isSafeHttpOrPathUrl should allow: ${good}`);
    }

    // Valid raster base64 data URI allowed for isSafeUrl (<img>) ONLY, NOT for isSafeHttpOrPathUrl (<iframe>/<video>)
    const validPngData = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    assert.equal(ctrl.isSafeUrl(validPngData), true);
    assert.equal(ctrl.isSafeHttpOrPathUrl(validPngData), false);
});

test('BrowserController: escapes hostile filenames, paths, metadata, colors, focalPoint, and perPageOptions', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.volumeValue = 'local" onclick="alert(1)';
    ctrl.volumeLabelValue = 'Uploads<script>alert(1)</script>';
    ctrl.pathValue = '';
    ctrl.thumbFitValue = 'contain';
    ctrl.thumbnailsEnabledValue = true;
    ctrl.capabilitiesValue = { allowDragMove: true, allowContextMenu: true, editMetadata: true, download: true, share: true };
    ctrl.i18nValue = { 'empty.subfolder_label': 'Folder', 'sidebar.pinned': 'Pinned', 'actions.preview': 'Preview' };
    ctrl.iconSetValue = { defaultFolderColor: 'red;background:url(javascript:alert(1))', icons: {} };
    ctrl.perPageOptionsValue = ['<img src=x onerror=alert(1)>', '99999', 24, 48];
    ctrl.perPageValue = 24;
    ctrl.sortByValue = 'name';
    ctrl.sortDirValue = 'asc';
    ctrl.renderedPaths = [];
    ctrl.dirCache = new Map();
    ctrl.treeCache = new Map();
    ctrl.expandedFolders = new Set();
    ctrl.selectedMap = new Map();
    ctrl.history = [{ volume: 'local', path: '' }];
    ctrl.historyIndex = 0;

    // 1. Grid & List item rendering with hostile file and folder objects
    const hostileFile = {
        kind: 'file',
        name: XSS_PAYLOAD,
        path: `dir/${XSS_PAYLOAD}`,
        size: 123,
        sizeFormatted: '123 B<script>',
        extension: 'png" onmouseover="alert(1)',
        isImage: true,
        url: 'javascript:alert(1)',
        downloadUrl: '/\\evil.com/steal.png',
        thumbUrl: 'data:image/svg+xml;base64,PHN2Zz4=',
        meta: {
            alt: `</textarea><script>alert(1)</script>`,
            title: XSS_PAYLOAD,
            caption: `</textarea><img src=x onerror=alert(1)>`,
            tags: [XSS_PAYLOAD],
            focalPoint: { x: '50%;background:red', y: NaN },
        },
    };

    const gridHtml = ctrl.renderGridItem(hostileFile, true);
    const listHtml = ctrl.renderListItem(hostileFile, true);
    for (const html of [gridHtml, listHtml]) {
        assertSafeRenderedHtml(html, 'grid/list hostile file');
        assert.doesNotMatch(html, /<img\b/i, 'Hostile thumbUrl must not emit <img>');
        assert.match(html, /data-url=""/, 'Hostile url must be cleared to empty');
        assert.match(html, /data-download-url=""/, 'Hostile downloadUrl must be cleared to empty');
    }

    // 2. Hostile folder color CSS injection blocked
    const hostileFolder = {
        kind: 'folder',
        name: XSS_PAYLOAD,
        path: `folder/${XSS_PAYLOAD}`,
        color: '#2563eb; background: url(javascript:alert(1))',
        pinned: true,
    };
    const folderHtml = ctrl.renderGridItem(hostileFolder, true);
    assertSafeRenderedHtml(folderHtml, 'hostile folder');
    assert.doesNotMatch(folderHtml, /background:/i);

    // 3. Prototype property lookup resistance (t() and renderFileTypeSvg())
    assert.equal(ctrl.t('toString'), 'toString');
    assert.equal(ctrl.t('constructor'), 'constructor');
    assert.equal(ctrl.t('__proto__'), '__proto__');
    for (const protoExt of ['constructor', 'toString', '__proto__', 'valueOf', 'hasOwnProperty']) {
        const badge = ctrl.renderFileTypeSvg(protoExt);
        assert.equal(typeof badge, 'string');
        assert.doesNotMatch(badge, /function\s+/i);
    }

    // 4. Empty area context menu strips non-numeric perPageOptionsValue
    const menuEl = createFakeElement('div');
    ctrl.hasContextMenuTarget = true;
    ctrl.contextMenuTarget = menuEl;
    ctrl.hasSettingsPopoverTarget = false;
    globalThis.window = { innerWidth: 1280, innerHeight: 800 };
    await ctrl.showEmptyAreaContextMenu(10, 10);
    assert.doesNotMatch(menuEl.innerHTML, /<img/i);
    assert.doesNotMatch(menuEl.innerHTML, /onerror/i);
    assert.match(menuEl.innerHTML, /data-ctx-limit="24"/);
    assert.doesNotMatch(menuEl.innerHTML, /99999/);

    // 5. Lightbox PDF routing & unsafe URL rejection
    const stageEl = createFakeElement('div');
    ctrl.hasLightboxStageTarget = true;
    ctrl.lightboxStageTarget = stageEl;
    ctrl.hasLightboxCaptionTarget = false;
    ctrl.hasLightboxCounterTarget = false;
    ctrl.hasLightboxControlsTarget = false;
    ctrl.lightboxIndex = 0;

    // 5a. Safe PDF routes via hardened downloadUrl + inline=1 + referrerpolicy="no-referrer"
    ctrl.lightboxItems = [{
        kind: 'file',
        name: 'report.pdf',
        extension: 'pdf',
        url: '/uploads/report.pdf',
        downloadUrl: '/_liveux-file-manager/download?profile=default&path=report.pdf',
    }];
    await ctrl.renderLightboxCurrent();
    assert.match(stageEl.innerHTML, /<iframe\s+src="\/_liveux-file-manager\/download\?profile=default&amp;path=report\.pdf&amp;inline=1"/);
    assert.match(stageEl.innerHTML, /referrerpolicy="no-referrer"/);

    // 5b. Unsafe PDF URL renders ZERO <iframe> (prevents empty src="" self-framing or javascript: execution)
    ctrl.lightboxItems = [{
        kind: 'file',
        name: 'bad.pdf',
        extension: 'pdf',
        url: 'javascript:alert(1)',
        downloadUrl: '/\\evil.com/bad.pdf',
    }];
    await ctrl.renderLightboxCurrent();
    assert.doesNotMatch(stageEl.innerHTML, /<iframe/i);

    // 5c. Unsafe Image/Video/Audio renders ZERO media tags
    for (const [ext, isImg] of [['jpg', true], ['mp4', false], ['mp3', false]]) {
        ctrl.lightboxItems = [{ kind: 'file', name: `x.${ext}`, extension: ext, isImage: isImg, url: '/\\evil.com/x' }];
        await ctrl.renderLightboxCurrent();
        assert.doesNotMatch(stageEl.innerHTML, /<(img|video|audio|iframe)\b/i);
    }

    // 6. Inspector focalPoint clamping with hostile values
    globalThis.Image = class FakeImage { set src(v) { this._src = v; } };
    const inspEl = createFakeElement('aside');
    ctrl.hasInspectorTarget = true;
    ctrl.inspectorTarget = inspEl;
    ctrl.inspectorModeValue = 'always';
    ctrl.hasFooterStatusTarget = false;
    ctrl.localeValue = 'en';
    ctrl.dirCache.set(ctrl.cacheKey(ctrl.volumeValue, ctrl.pathValue), [
        { ...hostileFile, url: '/uploads/safe.png', thumbUrl: '/uploads/thumb.webp', downloadUrl: '/_liveux-file-manager/download?path=a.png' },
    ]);
    ctrl.selectedMap.set(hostileFile.path, { kind: 'file', path: hostileFile.path, name: hostileFile.name });
    await ctrl.renderInspector();
    ctrl.cancelInspectorImageProbe();
    assertSafeRenderedHtml(inspEl.innerHTML, 'inspector hostile file');
    assert.doesNotMatch(inspEl.innerHTML, /background:red/i);
    assert.doesNotMatch(inspEl.innerHTML, /NaN%/);

    // 7. Trash rendering escapes all fields
    const contentEl = createFakeElement('div');
    ctrl.hasContentAreaTarget = true;
    ctrl.contentAreaTarget = contentEl;
    await ctrl.renderTrash([{ id: XSS_PAYLOAD, name: XSS_PAYLOAD, originalPath: XSS_PAYLOAD, isFolder: false, deletedAt: XSS_PAYLOAD }]);
    assertSafeRenderedHtml(contentEl.innerHTML, 'trash hostile entry');

    // 8. Inline modals (Rename, Clone, Folder Color, File Metadata, Share Link) escape all fields
    const modalBackdrop = createFakeElement('div');
    const modalTitle = createFakeElement('h6');
    const modalBody = createFakeElement('div');
    ctrl.hasModalBackdropTarget = true;
    ctrl.modalBackdropTarget = modalBackdrop;
    ctrl.modalTitleTarget = modalTitle;
    ctrl.modalBodyTarget = modalBody;

    ctrl.openRenameModal(hostileFile.path, hostileFile.name);
    assertSafeRenderedHtml(modalBody.innerHTML, 'rename modal');

    ctrl.openCloneModal(hostileFile.path, hostileFile.name);
    assertSafeRenderedHtml(modalBody.innerHTML, 'clone modal');

    await ctrl.openFolderColorModal(hostileFolder.path, hostileFolder.name, hostileFolder.color);
    assertSafeRenderedHtml(modalBody.innerHTML, 'folder color modal');

    await ctrl.openFileMetadataModal(hostileFile);
    assertSafeRenderedHtml(modalBody.innerHTML, 'file metadata modal');
    assert.doesNotMatch(modalBody.innerHTML, /data-ai-suggest/, 'AI button hidden when aiEnrich=false');

    ctrl.capabilitiesValue.aiEnrich = true;
    await ctrl.openFileMetadataModal(hostileFile);
    assertSafeRenderedHtml(modalBody.innerHTML, 'file metadata modal with AI');
    assert.match(modalBody.innerHTML, /data-ai-suggest/, 'AI button visible when aiEnrich=true');

    await ctrl.openShareLinkModal(hostileFile);
    assertSafeRenderedHtml(modalBody.innerHTML, 'share link modal');

    // 8b. Compact Flat Context Menu (Quick Action Bar + Unified SVG 1-Click Rows) escapes hostile data
    ctrl.imageEditUrlValue = '/_liveux-file-manager/api/image-edit';
    ctrl.capabilitiesValue = {
        ...ctrl.capabilitiesValue,
        move: true, copy: true, rename: true, download: true, delete: true,
        editImage: true, editMetadata: true, share: true, clone: true, createFolder: true, upload: true,
    };
    const fakeFileCard = createFakeElement('div');
    fakeFileCard.dataset = {
        ctxKind: 'file', path: hostileFile.path, name: hostileFile.name,
        url: '/uploads/safe.jpg', downloadUrl: '/_liveux-file-manager/download?path=safe.jpg',
        isImage: '1', extension: 'jpg',
    };
    await ctrl.showContextMenuForElement(fakeFileCard, 20, 20);
    assertSafeRenderedHtml(menuEl.innerHTML, 'file context menu');
    assert.match(menuEl.innerHTML, /liveux-fm-ctx-actions/, 'Must render Quick Action Bar');
    assert.doesNotMatch(menuEl.innerHTML, /liveux-fm-ctx-nav/, 'Item context menu must NOT render navigation strip');
    assert.doesNotMatch(menuEl.innerHTML, /liveux-fm-ctx-submenu/, 'File context menu must be direct 1-click without nested hover submenus');
    assert.match(menuEl.innerHTML, /data-ctx="copyUrl"/);
    assert.match(menuEl.innerHTML, /data-ctx="shareLink"/);

    const fakeFolderCard = createFakeElement('div');
    fakeFolderCard.dataset = {
        ctxKind: 'folder', path: hostileFolder.path, name: hostileFolder.name,
        color: hostileFolder.color, pinned: '1',
    };
    await ctrl.showContextMenuForElement(fakeFolderCard, 20, 20);
    assertSafeRenderedHtml(menuEl.innerHTML, 'folder context menu');
    assert.match(menuEl.innerHTML, /liveux-fm-ctx-actions/);
    assert.match(menuEl.innerHTML, /data-ctx="togglePin"/);
    assert.doesNotMatch(menuEl.innerHTML, /liveux-fm-ctx-submenu/, 'Folder context menu must be direct 1-click');

    // 8c. Actionable empty state & breadcrumb drop attributes escape hostile data
    ctrl.searchQuery = '';
    ctrl.typeFilterValue = 'all';
    assertSafeRenderedHtml(ctrl.renderEmptyState(), 'empty folder state');
    ctrl.searchQuery = XSS_PAYLOAD;
    assertSafeRenderedHtml(ctrl.renderEmptyState(), 'filtered empty state');
    ctrl.searchQuery = '';

    const crumbsEl = createFakeElement('nav');
    ctrl.hasBreadcrumbsTarget = true;
    ctrl.breadcrumbsTarget = crumbsEl;
    ctrl.renderBreadcrumbs([{ label: XSS_PAYLOAD, path: `a/${XSS_PAYLOAD}` }, { label: 'Leaf', path: 'a/b' }]);
    assertSafeRenderedHtml(crumbsEl.innerHTML, 'breadcrumbs with drop handlers');
    assert.match(crumbsEl.innerHTML, /data-folder-path=/);

    // 8d. Fullscreen toggle works in both <dialog> (data-fullscreen="true") and inline (.is-fullscreen) modes
    const fakeDialog = createFakeElement('dialog');
    fakeDialog.hasAttribute = (k) => fakeDialog.attributes.has(k);
    const fakeRoot = createFakeElement('div');
    fakeRoot.closest = (sel) => (sel === 'dialog' ? fakeDialog : null);
    ctrl.element = fakeRoot;
    ctrl.hasFullscreenBtnTarget = false;
    await ctrl.loadNavigationAsyncModule();
    await ctrl.loadClipboardBulkModule();
    ctrl.toggleFullscreen();
    assert.equal(fakeDialog.getAttribute('data-fullscreen'), 'true', 'Dialog fullscreen must set explicit data-fullscreen="true"');
    ctrl.toggleFullscreen();
    assert.equal(fakeDialog.getAttribute('data-fullscreen'), null, 'Second toggle must exit dialog fullscreen');

    fakeRoot.closest = () => null;
    ctrl.toggleFullscreen();
    assert.equal(fakeRoot.classList.contains('is-fullscreen'), true, 'Inline fullscreen must add .is-fullscreen');
    ctrl.toggleFullscreen();
    assert.equal(fakeRoot.classList.contains('is-fullscreen'), false, 'Second toggle must remove .is-fullscreen');

    // 8e. Cut / Clipboard state shows floating clipboard bar & pasteIntoFolder in folder context menu
    const clipBar = createFakeElement('div');
    const clipCount = createFakeElement('span');
    const clipLabel = createFakeElement('span');
    const clipPasteBtn = createFakeElement('button');
    ctrl.hasClipboardBarTarget = true;
    ctrl.clipboardBarTarget = clipBar;
    ctrl.hasClipboardCountTarget = true;
    ctrl.clipboardCountTarget = clipCount;
    ctrl.hasClipboardLabelTarget = true;
    ctrl.clipboardLabelTarget = clipLabel;
    ctrl.hasClipboardPasteBtnTarget = true;
    ctrl.clipboardPasteBtnTarget = clipPasteBtn;
    ctrl.volumeValue = 'local';
    ctrl.pathValue = '';
    ctrl.trashMode = false;
    ctrl.selectedMap.clear();
    ctrl.copyToClipboard('move', ['photo.jpg']);
    assert.equal(clipBar.classList.contains('liveux-fm-hidden'), false, 'Clipboard bar must appear after Cut');
    assert.equal(clipCount.textContent, '1');
    assert.equal(clipPasteBtn.disabled, true, 'Paste Here disabled in exact same source dir for Cut');
    ctrl.pathValue = 'resimler';
    ctrl.syncClipboardUi();
    assert.equal(clipPasteBtn.disabled, false, 'Paste Here enabled once navigated into another folder');

    const targetFolderCard = createFakeElement('div');
    targetFolderCard.dataset = { ctxKind: 'folder', path: 'resimler', name: 'resimler', volume: 'local' };
    await ctrl.showContextMenuForElement(targetFolderCard, 20, 20);
    assert.match(menuEl.innerHTML, /data-ctx="pasteIntoFolder"/, 'Folder context menu must expose Paste Into Folder when clipboard has items');
    ctrl.clearClipboard();
    assert.equal(clipBar.classList.contains('liveux-fm-hidden'), true, 'Clipboard bar hides after clearClipboard');

    // 8f. Keyboard shortcuts (N, U, V, B, I/ı, S, D, M, /, Arrow nav, modal guard, layered Escape)
    const actionsTriggered = [];
    ctrl.keyboardShortcutsValue = true;
    ctrl.element = fakeRoot;
    fakeRoot.contains = () => true;
    globalThis.document = { activeElement: fakeRoot, body: createFakeElement('body') };
    modalBackdrop.classList.remove('is-open');
    menuEl.classList.remove('is-open');
    ctrl.hasLightboxTarget = false;
    ctrl.hasSettingsPopoverTarget = false;
    ctrl.openNewFolderModal = () => actionsTriggered.push('newFolder');
    ctrl.openUploadModal = () => actionsTriggered.push('upload');
    ctrl.toggleSidebar = () => actionsTriggered.push('sidebar');
    ctrl.openFileMetadataModal = () => actionsTriggered.push('meta');
    ctrl.openShareLinkModal = () => actionsTriggered.push('share');
    ctrl.openCloneModal = () => actionsTriggered.push('clone');
    ctrl.openMoveModal = () => actionsTriggered.push('move');
    ctrl.applyClientView = () => { };
    ctrl.viewModeValue = 'grid';
    ctrl.hasViewButtonsTarget = false;
    ctrl.renderedPaths = ['photo.jpg', 'resimler'];
    ctrl.dirCache.set(ctrl.cacheKey('local', 'resimler'), [
        { kind: 'file', path: 'photo.jpg', name: 'photo.jpg', isImage: true, url: '/uploads/photo.jpg' },
        { kind: 'folder', path: 'resimler', name: 'resimler' },
    ]);
    await ctrl.loadKeyboardModule();
    const fireKey = (key, extra = {}) => {
        let prevented = false;
        ctrl.onKeydown({ key, ctrlKey: false, metaKey: false, altKey: false, preventDefault: () => { prevented = true; }, ...extra });
        return prevented;
    };
    assert.equal(fireKey('n'), true);
    assert.equal(fireKey('u'), true);
    assert.equal(fireKey('b'), true);
    assert.equal(fireKey('v'), true);
    assert.equal(ctrl.viewModeValue, 'list', 'V toggles Grid/List view');
    assert.equal(fireKey('ArrowRight'), true);
    assert.equal(ctrl.selectedMap.has('photo.jpg'), true, 'ArrowRight selects first item');
    assert.equal(fireKey('ı'), true, 'Turkish dotless ı triggers I metadata shortcut');
    assert.equal(fireKey('s'), true);
    assert.equal(fireKey('d'), true);
    assert.equal(fireKey('m'), true);
    assert.deepEqual(actionsTriggered, ['newFolder', 'upload', 'sidebar', 'meta', 'share', 'clone', 'move']);

    // Modal open guard blocks single-key shortcuts behind an open modal
    modalBackdrop.classList.add('is-open');
    actionsTriggered.length = 0;
    fireKey('n');
    fireKey('u');
    assert.deepEqual(actionsTriggered, [], 'Must NOT fire background shortcuts when a modal is open');

    // Layered Escape closes inner modal first without clearing selection
    assert.equal(fireKey('Escape'), true);
    assert.equal(modalBackdrop.classList.contains('is-open'), false);
    assert.equal(ctrl.selectedMap.size, 1, 'First Escape closes modal only, preserving selection');
    assert.equal(fireKey('Escape'), true);
    assert.equal(ctrl.selectedMap.size, 0, 'Second Escape clears selection');

    // 8g. Per-profile folder item count badge renders only when showFolderItemCount=true
    ctrl.capabilitiesValue.showFolderItemCount = true;
    const countedFolderHtml = ctrl.renderGridItem({ kind: 'folder', path: 'katalog', name: 'katalog', itemCount: 42 }, false);
    assertSafeRenderedHtml(countedFolderHtml, 'counted folder tile');
    assert.match(countedFolderHtml, /liveux-fm-folder-count"[^>]*>42</, 'Shows numeric count when showFolderItemCount=true');

    ctrl.capabilitiesValue.showFolderItemCount = false;
    const hiddenCountHtml = ctrl.renderGridItem({ kind: 'folder', path: 'katalog', name: 'katalog', itemCount: 42 }, false);
    assert.doesNotMatch(hiddenCountHtml, /liveux-fm-folder-count/, 'Hides numeric count when showFolderItemCount=false');

    // 9. Upload queue escapes malicious filenames & error messages
    const queueEl = createFakeElement('div');
    ctrl.hasUploadQueueTarget = true;
    ctrl.uploadQueueTarget = queueEl;
    ctrl.hasModalBodyTarget = false;
    ctrl.uploadJobs = [{
        id: XSS_PAYLOAD,
        file: { name: XSS_PAYLOAD },
        chunkIndex: 0,
        totalChunks: 1,
        error: XSS_PAYLOAD,
        preFlightError: true,
    }];
    await ctrl.renderUploadQueue();
    assertSafeRenderedHtml(queueEl.innerHTML, 'upload queue');
});

test('PickerController: blocks malicious URLs and escapes filenames in all variants', async () => {
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const ctrl = new PickerController();

    for (const bad of MALICIOUS_URLS) {
        assert.equal(ctrl.isSafeUrl(bad), false, `Picker isSafeUrl MUST reject: ${JSON.stringify(bad)}`);
    }

    ctrl.inputTarget = createFakeElement('input');
    ctrl.inputTarget.value = 'javascript:alert(1).png';
    ctrl.hasClearBtnTarget = false;
    ctrl.hasFileLabelTarget = false;
    ctrl.hasSinglePreviewTarget = true;
    ctrl.singlePreviewTarget = createFakeElement('div');
    ctrl.variantValue = 'compact';
    ctrl.renderSinglePreview();
    assert.doesNotMatch(ctrl.singlePreviewTarget.innerHTML, /<img/i);

    // Gallery mode with hostile JSON items
    ctrl.hasGalleryGridTarget = true;
    ctrl.galleryGridTarget = createFakeElement('div');
    ctrl.hasCountLabelTarget = false;
    ctrl.maxFilesValue = 0;
    ctrl.buttonLabelValue = 'Select';
    ctrl.removeLabelValue = 'Remove';
    ctrl.inputTarget.value = JSON.stringify([
        'javascript:alert(1).jpg',
        '/\\evil.com/a.png',
        `/uploads/${XSS_PAYLOAD}.png`,
    ]);

    await ctrl.loadGalleryModule();
    for (const variant of ['compact', 'input', 'avatar']) {
        ctrl.variantValue = variant;
        ctrl.renderGallery();
        assertSafeRenderedHtml(ctrl.galleryGridTarget.innerHTML, `picker gallery ${variant}`);
        assert.doesNotMatch(ctrl.galleryGridTarget.innerHTML, /<img[^>]+(javascript:|evil\.com)/i);
    }
});

test('DialogController: enforces same-origin frameUrl, mode/position allowlists, and X-LiveUX-FM-Dialog header', async () => {
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const ctrl = new DialogController();

    // Same-origin frameUrl validation
    for (const badFrame of ['https://evil.com/dialog', '//evil.com/dialog', '/\\evil.com/dialog', 'javascript:alert(1)', '/ok\r\n']) {
        assert.equal(ctrl.isSafeSameOriginPath(badFrame), false, `frameUrl MUST reject: ${badFrame}`);
    }
    assert.equal(ctrl.isSafeSameOriginPath('/_liveux-file-manager/dialog'), true);

    // Hostile mode/position clamped + missing X-LiveUX-FM-Dialog header rejected!
    ctrl.dialogTarget = createFakeElement('dialog');
    ctrl.bodyTarget = createFakeElement('div');
    ctrl.frameUrlValue = '/_liveux-file-manager/dialog';
    ctrl.profileValue = 'default';
    ctrl.errorMessageValue = 'Blocked safely.';
    ctrl.loadedKey = null;

    globalThis.document = {
        createElement: (tag) => createFakeElement(tag),
    };
    globalThis.fetch = async () => ({
        ok: true,
        headers: new Map([['content-type', 'text/html']]),
        text: async () => '<html><body><h1>Login Page</h1><script>alert(1)</script></body></html>',
    });

    await ctrl.handleGlobalOpen({
        detail: {
            mode: '"><script>alert(1)</script>',
            position: 'evil',
            profile: 'default',
        },
    });

    assert.equal(ctrl.dialogTarget.getAttribute('data-mode'), 'modal');
    assert.equal(ctrl.dialogTarget.getAttribute('data-position'), 'end');
    assert.equal(ctrl.loadedKey, null, 'Must NOT cache or mount response lacking X-LiveUX-FM-Dialog: 1');
    assert.equal(ctrl.bodyTarget._children[0].textContent, 'Blocked safely.');
});

test('WYSIWYG Adapters (CKEditor 5, TinyMCE, Tiptap) reject all malicious URL schemes', async () => {
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const tinyMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tinymce_adapter.js')).href);
    const tipMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);

    const maliciousFiles = [
        { url: 'javascript:alert(1)', name: 'xss.jpg', isImage: true },
        { url: 'data:text/html,<script>alert(1)</script>', name: 'doc.html', isImage: false },
        { url: '//evil.com/a.jpg', name: 'proto.jpg', isImage: true },
        { url: '/\\evil.com/b.jpg', name: 'slash.jpg', isImage: true },
    ];

    globalThis.window = {
        LiveUXFileManager: {
            open: async () => maliciousFiles,
        },
    };

    // 1. CKEditor 5
    let ckExecuted = 0;
    const fakeCk = {
        model: { change: () => { ckExecuted += 1; }, insertContent: () => { ckExecuted += 1; } },
        commands: { get: () => true },
        execute: () => { ckExecuted += 1; },
    };
    const ckRes = await ckMod.openFileManagerForCKEditor5(fakeCk);
    assert.equal(ckRes.length, 0);
    assert.equal(ckExecuted, 0);

    // 2. TinyMCE
    let tinyCalled = 0;
    const tinyPicker = tinyMod.createTinyMceFilePicker();
    await tinyPicker(() => { tinyCalled += 1; }, '', { filetype: 'image' });
    assert.equal(tinyCalled, 0);

    // 3. Tiptap
    let tipInserted = 0;
    const fakeTiptap = {
        chain: () => ({
            focus() { return this; },
            setImage() { tipInserted += 1; return this; },
            insertContent() { tipInserted += 1; return this; },
            run() { },
        }),
    };
    await tipMod.insertFromFileManager(fakeTiptap);
    assert.equal(tipInserted, 0);

    // Now verify valid URLs pass cleanly across all 3 adapters!
    globalThis.window.LiveUXFileManager.open = async () => [
        { url: '/uploads/valid-photo.jpg', name: 'valid-photo.jpg', isImage: true, meta: { alt: 'Safe Alt', title: 'Safe Title' } },
    ];

    let ckValidSrc = null;
    await ckMod.openFileManagerForCKEditor5({
        model: { change: () => { } },
        commands: { get: () => true },
        execute: (_cmd, args) => { ckValidSrc = args.source; },
    });
    assert.deepEqual(ckValidSrc, ['/uploads/valid-photo.jpg']);

    let tinyValid = null;
    await tinyPicker((u, m) => { tinyValid = { u, m }; }, '', { filetype: 'image' });
    assert.equal(tinyValid.u, '/uploads/valid-photo.jpg');
    assert.equal(tinyValid.m.alt, 'Safe Alt');

    let tipValid = null;
    await tipMod.insertFromFileManager({
        chain: () => ({
            focus() { return this; },
            setImage(args) { tipValid = args; return this; },
            insertContent() { return this; },
            run() { },
        }),
    });
    assert.equal(tipValid.src, '/uploads/valid-photo.jpg');
    assert.equal(tipValid.alt, 'Safe Alt');
});

test('file_manager_api.js freezes window.LiveUXFileManager against tampering', async () => {
    globalThis.window = {};
    const mod = await import(pathToFileURL(path.join(assetsDir, 'js/file_manager_api.js')).href);
    if (typeof mod.ensureFileManagerGlobal === 'function') {
        mod.ensureFileManagerGlobal();
    }
    assert.equal(Object.isFrozen(globalThis.window.LiveUXFileManager), true);
    assert.equal(typeof globalThis.window.LiveUXFileManager.open, 'function');
});

test('browser_controller.js pre-delete Usage Guard escapes hostile references and enforces block policy', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.i18nValue = {
        'modals.usage_warn_title': 'Warning: %count%',
        'modals.usage_block_title': 'Blocked: %count%',
        'modals.usage_block_hint': 'Unlink first',
        'modals.usage_truncated': 'More items…',
        'modals.usage_open_record': 'Open',
        'modals.usage_none': 'Safe to delete',
        'modals.delete_anyway': 'Delete Anyway',
    };

    const hostileReport = {
        enabled: true,
        policy: 'warn',
        blocked: false,
        totalUsages: 2,
        truncated: true,
        items: [
            {
                path: `katalog/${XSS_PAYLOAD}`,
                isFolder: false,
                references: [
                    { label: XSS_PAYLOAD, type: XSS_PAYLOAD, editUrl: 'javascript:alert(1)' },
                    { label: 'Safe Product #42', type: 'Product', editUrl: '/panel/product/42/edit' },
                ],
            },
        ],
    };

    const crudMod = await import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href);
    const warnHtml = crudMod.renderUsageGuardHtml(ctrl, hostileReport, true, false);
    assertSafeRenderedHtml(warnHtml, 'usage guard warn report');
    assert.doesNotMatch(warnHtml, /javascript:/i, 'Unsafe editUrl must never render as link');
    assert.match(warnHtml, /href="\/panel\/product\/42\/edit"/, 'Safe relative editUrl must render as link');
    assert.match(warnHtml, /rel="noopener noreferrer"/, 'External/new-tab links must include noopener noreferrer');

    const usageSlot = createFakeElement('div');
    const confirmBtn = createFakeElement('button');
    confirmBtn.disabled = true;
    confirmBtn.hidden = false;

    // Warn policy unlocks button and updates label to "Delete Anyway"
    crudMod.applyUsageGuardReport(ctrl, usageSlot, confirmBtn, hostileReport, false);
    assert.equal(confirmBtn.disabled, false);
    assert.equal(confirmBtn.hidden, false);
    assert.equal(confirmBtn.textContent, 'Delete Anyway');

    // Block policy keeps confirm button disabled & hidden
    crudMod.applyUsageGuardReport(ctrl, usageSlot, confirmBtn, { ...hostileReport, policy: 'block', blocked: true }, false);
    assert.equal(confirmBtn.disabled, true);
    assert.equal(confirmBtn.hidden, true);
    assert.match(usageSlot.innerHTML, /is-block/);
});

test('browser_controller.js quota breakdown modal, folder badges, and custom UI icons escape hostile payloads', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.svgSanitizeCache = new Map();
    ctrl.i18nValue = {
        'quota.used': 'Used',
        'quota.remaining': 'Remaining',
        'quota.unlimited': 'Unlimited',
        'quota.files_folders': 'Files/Folders',
        'quota.by_type': 'By type',
        'quota.top_folders': 'Top Folders',
        'quota.largest_files': 'Largest Files',
        'quota.root_folder': '/ (Root)',
        'quota.trash_usage': 'Trash',
        'quota.cat_image': 'Images',
        'quota.cat_video': 'Video',
        'quota.cat_doc': 'Docs',
        'quota.cat_archive': 'Archives',
        'quota.cat_other': 'Other',
        'quota.empty_storage': 'Empty',
        'quota.capped_notice': 'Capped',
        'actions.close': 'Close',
    };
    ctrl.iconSetValue = {
        defaultFolderColor: '#2563eb',
        icons: { folder: '<svg viewBox="0 0 24 24"><path d="M2 6h20v12H2z"/></svg>' },
        ui: {
            upload: '<svg viewBox="0 0 24 24" onload="alert(1)"><script>alert(1)</script><path d="M12 3v12"/></svg>',
        },
        badges: {
            bag: '<svg viewBox="0 0 24 24"><path d="M6 7h12v12H6z"/></svg>',
        },
    };

    // 1. Quota Details HTML escapes hostile folder & file names
    const secondaryMod = await ctrl.loadSecondaryModals();
    const quotaHtml = secondaryMod.renderQuotaDetailsHtml(ctrl, {
        summary: { enabled: true, usedFormatted: '10 MB', maxFormatted: '100M', remainingFormatted: '90 MB', percent: 10 },
        counts: { files: 2, folders: 1, trashFiles: 1, trashBytes: 100, trashFormatted: '100 B', trashPercent: 1 },
        categories: [{ key: 'image', formatted: '10 MB', count: 2, percent: 10 }],
        topFolders: [{ path: `folder/${XSS_PAYLOAD}`, formatted: '10 MB', fileCount: 2 }],
        largestFiles: [{ name: XSS_PAYLOAD, path: `folder/${XSS_PAYLOAD}`, folder: `folder/${XSS_PAYLOAD}`, formatted: '8 MB' }],
        capped: true,
    });
    assertSafeRenderedHtml(quotaHtml, 'quota details modal');

    // 2. Folder SVG fail-closes without DOMParser AND renders sanitized badge overlay when available, ignoring prototype keys
    const bagSvg = ctrl.iconSetValue.badges.bag;
    ctrl.svgSanitizeCache.set(`11::${bagSvg}`, '<svg width="11" height="11" viewBox="0 0 24 24"><path d="M6 7h12v12H6z"/></svg>');
    const badgedFolder = ctrl.renderFolderSvg(24, '#0d9488', false, 'bag');
    assert.match(badgedFolder, /liveux-fm-folder-badge/);
    const protoFolder = ctrl.renderFolderSvg(24, '#0d9488', false, 'constructor');
    assert.doesNotMatch(protoFolder, /liveux-fm-folder-badge/);

    // 3. Hostile custom UI icon fails closed without DOMParser (falls back cleanly to safe built-in SVG with zero script/onload)
    const customUploadSvg = ctrl.uiIcon('upload', 15);
    assert.match(customUploadSvg, /<svg\b/);
    assert.doesNotMatch(customUploadSvg, /<script/i);
    assert.doesNotMatch(customUploadSvg, /onload/i);

    // 4. showQuota=false hides quota box & pill even when server quota payload is enabled
    const quotaBox = createFakeElement('button');
    const quotaPill = createFakeElement('button');
    ctrl.hasQuotaBoxTarget = true;
    ctrl.quotaBoxTarget = quotaBox;
    ctrl.hasQuotaPillTarget = true;
    ctrl.quotaPillTarget = quotaPill;
    ctrl.hasSettingsQuotaBadgeTarget = false;
    ctrl.capabilitiesValue = { showQuota: false, showQuotaDetails: false, download: false };
    ctrl.renderQuota({ enabled: true, percent: 50, usedFormatted: '50 MB', maxFormatted: '100M' });
    assert.equal(quotaBox.classList.contains('liveux-fm-hidden'), true, 'Quota box must stay hidden when showQuota=false');
    assert.equal(quotaPill.classList.contains('liveux-fm-hidden'), true, 'Quota pill must stay hidden when showQuota=false');

    // 5. openQuotaDetailsModal is a strict no-op when showQuotaDetails=false
    let modalOpened = false;
    ctrl.openModal = () => { modalOpened = true; };
    await ctrl.openQuotaDetailsModal();
    assert.equal(modalOpened, false, 'openQuotaDetailsModal must not open modal when showQuotaDetails=false');

    // 6. copyUrl is omitted from context menu when capabilities.download=false
    const menuEl = createFakeElement('div');
    ctrl.hasContextMenuTarget = true;
    ctrl.contextMenuTarget = menuEl;
    ctrl.hasSettingsPopoverTarget = false;
    ctrl.volumeValue = 'local';
    ctrl.pathValue = '';
    ctrl.selectedMap = new Map();
    ctrl.dirCache = new Map();
    globalThis.window = { innerWidth: 1280, innerHeight: 800 };
    const noDlCard = createFakeElement('div');
    noDlCard.dataset = { ctxKind: 'file', path: 'doc.pdf', name: 'doc.pdf', url: '/uploads/doc.pdf', extension: 'pdf' };
    await ctrl.showContextMenuForElement(noDlCard, 10, 10);
    assert.doesNotMatch(menuEl.innerHTML, /data-ctx="copyUrl"/, 'copyUrl must be hidden when download=false');

    // 7. sanitizeInlineSvg uses a namespace-checked ALLOWLIST (denylists miss XHTML 'breakout' tags / CDATA mXSS).
    const browserSource = fs.readFileSync(path.join(assetsDir, 'controllers/browser_controller.js'), 'utf8');
    const allowMatch = browserSource.match(/const allowedTags = new Set\(\[([^\]]*)\]\)/);
    assert.ok(allowMatch, 'sanitizeInlineSvg must define an allowedTags allowlist');
    for (const tag of ['script', 'foreignobject', 'feimage', 'handler', 'listener', 'animatecolor', 'form', 'input', 'applet', 'style', 'use', 'set', 'animate', 'p', 'img', 'div', 'iframe']) {
        assert.doesNotMatch(allowMatch[1], new RegExp(`'${tag}'`, 'i'), `<${tag}> must NOT be allowlisted`);
    }
    assert.match(browserSource, /el\.namespaceURI !== SVG_NS/, 'non-SVG-namespace elements must be removed');
    assert.match(browserSource, /node\.nodeType !== 1 && node\.nodeType !== 3/, 'CDATA / comments / PIs must be stripped');

    // 8. Inspector renders safe inline <video>, keeps PDF clean (no narrow sidebar iframe), and honors allowPdfPreview/allowVideoPreview
    const inspEl = createFakeElement('aside');
    ctrl.hasInspectorTarget = true;
    ctrl.inspectorTarget = inspEl;
    ctrl.inspectorModeValue = 'always';
    ctrl.hasFooterStatusTarget = false;
    ctrl.localeValue = 'en';
    ctrl.capabilitiesValue = { download: true, share: true, allowPdfPreview: true, allowVideoPreview: true };
    const safeVideo = { kind: 'file', name: 'promo.mp4', path: 'promo.mp4', extension: 'mp4', isImage: false, url: '/uploads/promo.mp4', downloadUrl: '/_liveux-file-manager/download?path=promo.mp4' };
    const safePdf = { kind: 'file', name: 'catalog.pdf', path: 'catalog.pdf', extension: 'pdf', isImage: false, url: '/uploads/catalog.pdf', downloadUrl: '/_liveux-file-manager/download?path=catalog.pdf' };
    const badVideo = { kind: 'file', name: 'evil.mp4', path: 'evil.mp4', extension: 'mp4', isImage: false, url: 'javascript:alert(1)', downloadUrl: '' };
    ctrl.dirCache.set(ctrl.cacheKey(ctrl.volumeValue, ctrl.pathValue), [safeVideo, safePdf, badVideo]);

    ctrl.selectedMap = new Map([['promo.mp4', safeVideo]]);
    await ctrl.renderInspector();
    assertSafeRenderedHtml(inspEl.innerHTML, 'inspector video preview');
    assert.match(inspEl.innerHTML, /<video\s+src="\/uploads\/promo\.mp4#t=0\.5"/);

    ctrl.selectedMap = new Map([['catalog.pdf', safePdf]]);
    await ctrl.renderInspector();
    assertSafeRenderedHtml(inspEl.innerHTML, 'inspector pdf icon stage');
    assert.doesNotMatch(inspEl.innerHTML, /<iframe\b/i, 'Right inspector must NOT embed a cramped mini PDF iframe');
    assert.match(inspEl.innerHTML, /data-inspector-preview/, 'PDF inspector stage remains clickable to open Lightbox when allowPdfPreview=true');

    ctrl.selectedMap = new Map([['evil.mp4', badVideo]]);
    await ctrl.renderInspector();
    assertSafeRenderedHtml(inspEl.innerHTML, 'inspector unsafe video');
    assert.doesNotMatch(inspEl.innerHTML, /<video\b/i);

    // 8b. Config toggles allowPdfPreview=false and allowVideoPreview=false disable preview kinds & inline video player
    ctrl.capabilitiesValue = { download: true, share: true, allowPdfPreview: false, allowVideoPreview: false };
    assert.equal(ctrl.getPreviewKind(safePdf), null, 'PDF preview disabled when allowPdfPreview=false');
    assert.equal(ctrl.getPreviewKind(safeVideo), null, 'Video preview disabled when allowVideoPreview=false');
    ctrl.selectedMap = new Map([['promo.mp4', safeVideo]]);
    await ctrl.renderInspector();
    assert.doesNotMatch(inspEl.innerHTML, /<video\b/i, 'Inspector must not render <video> when allowVideoPreview=false');
    assert.doesNotMatch(inspEl.innerHTML, /data-inspector-preview/, 'Inspector must not render preview trigger when allowVideoPreview=false');

    // 9. Inline double-click opens Lightbox preview for previewable Video/PDF files
    ctrl.capabilitiesValue = { download: true, share: true, allowPdfPreview: true, allowVideoPreview: true };
    let previewedItem = null;
    ctrl.element = createFakeElement('div');
    ctrl.selectFile = () => { };
    ctrl.openPreview = (item) => { previewedItem = item; };
    ctrl.doubleClickFile({ currentTarget: { dataset: { path: 'promo.mp4' } } });
    assert.equal(previewedItem?.path, 'promo.mp4', 'Inline double-click on video must open Lightbox preview');

    // 10. Upload Queue renders Pause / Resume / Cancel controls and aborts in-flight fetch cleanly
    const queueEl = createFakeElement('div');
    ctrl.hasUploadQueueTarget = true;
    ctrl.uploadQueueTarget = queueEl;
    ctrl.hasModalBodyTarget = false;
    ctrl.i18nValue = {
        ...ctrl.i18nValue,
        'actions.pause': 'Pause',
        'actions.resume': 'Resume',
        'actions.cancel': 'Cancel',
        'actions.retry': 'Retry',
        'actions.pause_all': 'Pause All',
        'actions.cancel_all': 'Cancel All',
        'messages.upload_paused': 'Paused',
    };
    ctrl.actionUrlValue = '/_liveux-file-manager/api/action';
    const abortCalls = [];
    ctrl.callAction = async (action, extra) => {
        abortCalls.push({ action, ...extra });
        return true;
    };
    let abortedSignalCount = 0;
    const fakeAbortCtrl = { abort: () => { abortedSignalCount += 1; } };
    ctrl.uploadJobs = [
        {
            id: 'up_chunk_123456',
            file: { name: 'big-video.mp4' },
            targetDir: '',
            chunkIndex: 1,
            totalChunks: 4,
            status: 'uploading',
            retryCount: 0,
            retrying: false,
            paused: false,
            cancelled: false,
            abortController: fakeAbortCtrl,
            error: null,
            preFlightError: false,
        },
        {
            id: 'up_single_123456',
            file: { name: 'photo.jpg' },
            targetDir: '',
            chunkIndex: 0,
            totalChunks: 1,
            status: 'uploading',
            retryCount: 0,
            retrying: false,
            paused: false,
            cancelled: false,
            abortController: null,
            error: null,
            preFlightError: false,
        },
    ];
    await ctrl.renderUploadQueue();
    assertSafeRenderedHtml(queueEl.innerHTML, 'upload queue with pause/cancel controls');
    assert.match(queueEl.innerHTML, /data-jobs-pause-all/, 'Multi-file queue shows Pause All');
    assert.match(queueEl.innerHTML, /data-jobs-cancel-all/, 'Multi-file queue shows Cancel All');
    assert.match(queueEl.innerHTML, /data-job-pause="up_chunk_123456"/, 'Chunked upload shows Pause button');
    assert.match(queueEl.innerHTML, /data-job-cancel="up_chunk_123456"/, 'Chunked upload shows Cancel button');
    assert.match(queueEl.innerHTML, /data-job-cancel="up_single_123456"/, 'Normal single upload shows Cancel button');

    await ctrl.loadUploadEngine();
    ctrl.pauseUploadJob('up_chunk_123456');
    assert.equal(abortedSignalCount, 1, 'Pause aborts in-flight chunk fetch');
    assert.equal(ctrl.uploadJobs[0].paused, true);
    assert.equal(ctrl.uploadJobs[0].chunkIndex, 1, 'Pause preserves exact chunkIndex');
    assert.match(queueEl.innerHTML, /data-job-resume="up_chunk_123456"/, 'Paused job switches to Resume button');

    ctrl.cancelUploadJob('up_chunk_123456');
    assert.equal(ctrl.uploadJobs.length, 1, 'Cancelled job removed from queue');
    assert.deepEqual(abortCalls, [{ action: 'abortUpload', uploadId: 'up_chunk_123456' }], 'Cancelling partial chunked upload notifies server abortUpload');

    // 10b. Chunk progress tick patches bar & status in-place without rebuilding innerHTML (prevents dropped clicks!)
    const barEl = createFakeElement('div');
    const statusEl = createFakeElement('span');
    const rowEl = createFakeElement('div');
    rowEl.dataset = { jobRow: 'up_patch_123456' };
    rowEl.querySelector = (sel) => (sel === '[data-job-bar]' ? barEl : (sel === '[data-job-status]' ? statusEl : null));
    let innerHtmlWrites = 0;
    const patchQueue = createFakeElement('div');
    let rawHtml = '';
    Object.defineProperty(patchQueue, 'innerHTML', {
        get: () => rawHtml,
        set: (v) => { innerHtmlWrites += 1; rawHtml = v; },
    });
    patchQueue.querySelectorAll = (sel) => (sel === '[data-job-row]' && rawHtml ? [rowEl] : []);
    ctrl.uploadQueueTarget = patchQueue;
    ctrl.uploadJobs = [{
        id: 'up_patch_123456',
        file: { name: 'stream.mp4' },
        targetDir: '',
        chunkIndex: 0,
        totalChunks: 4,
        status: 'uploading',
        retryCount: 0,
        retrying: false,
        paused: false,
        cancelled: false,
        abortController: null,
        error: null,
        preFlightError: false,
    }];
    ctrl.renderUploadQueue();
    assert.equal(innerHtmlWrites, 1, 'First render populates innerHTML once');
    ctrl.uploadJobs[0].chunkIndex = 2;
    ctrl.renderUploadQueue();
    assert.equal(innerHtmlWrites, 1, 'Chunk progress tick must NOT overwrite innerHTML');
    assert.equal(barEl.style.transform, 'scaleX(0.5)', 'Progress bar scaleX patched in-place');
    assert.equal(statusEl.textContent, '3/4 • 50%', 'Status text patched in-place');

    // 10c. Cancelling an active upload opens confirmation modal with escaped filename; error rows dismiss immediately
    delete ctrl.openModal;
    const confirmBackdrop = createFakeElement('div');
    const confirmTitle = createFakeElement('h6');
    const confirmBody = createFakeElement('div');
    ctrl.hasModalBackdropTarget = true;
    ctrl.modalBackdropTarget = confirmBackdrop;
    ctrl.modalTitleTarget = confirmTitle;
    ctrl.hasModalBodyTarget = true;
    ctrl.modalBodyTarget = confirmBody;
    ctrl.i18nValue = {
        ...ctrl.i18nValue,
        'modals.cancel_upload_title': 'Cancel Upload',
        'modals.cancel_upload_single': 'Cancel "%name%"?',
        'modals.cancel_upload_all': 'Cancel %count% uploads?',
        'actions.confirm_cancel_upload': 'Yes, Cancel',
        'actions.keep_uploading': 'Continue Uploading',
    };
    ctrl.uploadJobs = [
        {
            id: 'up_xss_confirm',
            file: { name: XSS_PAYLOAD },
            targetDir: '',
            chunkIndex: 1,
            totalChunks: 4,
            status: 'uploading',
            retryCount: 0,
            retrying: false,
            paused: false,
            cancelled: false,
            abortController: null,
            error: null,
            preFlightError: false,
        },
        {
            id: 'up_err_dismiss',
            file: { name: 'failed.bin' },
            targetDir: '',
            chunkIndex: 0,
            totalChunks: 1,
            status: 'error',
            retryCount: 0,
            retrying: false,
            paused: false,
            cancelled: false,
            abortController: null,
            error: 'Too large',
            preFlightError: true,
        },
    ];
    ctrl.confirmCancelUploadJob('up_xss_confirm');
    assert.equal(ctrl.uploadJobs.length, 2, 'Active job must NOT be cancelled before user confirms modal');
    assertSafeRenderedHtml(confirmBody.innerHTML, 'cancel upload confirmation modal');
    assert.match(confirmBody.innerHTML, /data-fm-confirm-cancel-upload/);
    assert.match(confirmBody.innerHTML, /data-fm-keep-upload/);

    ctrl.confirmCancelUploadJob('up_err_dismiss');
    assert.equal(ctrl.uploadJobs.length, 1, 'Error row dismisses immediately without confirmation modal');
});

test('browser_controller.js right-click context menu on multi-selection (folder + files) deletes and moves ALL selected items', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.svgSanitizeCache = new Map();
    ctrl.capabilitiesValue = {
        move: true,
        copy: true,
        delete: true,
        rename: true,
        download: true,
        downloadZip: true,
        editMetadata: true,
        createFolder: true,
        upload: true,
    };
    ctrl.zipUrlValue = '/_liveux-file-manager/zip';
    ctrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    ctrl.i18nValue = {
        'inspector.selected_count': 'items selected',
        'actions.cut': 'Cut',
        'actions.copy_verb': 'Copy',
        'actions.delete': 'Delete',
        'actions.move': 'Move to Folder',
        'actions.download_zip': 'Download ZIP',
        'actions.open': 'Open',
        'actions.rename': 'Rename',
    };

    const contentArea = createFakeElement('div');
    const folderEl = createFakeElement('div');
    folderEl.dataset = { ctxKind: 'folder', path: 'klasor-a', name: 'klasor-a' };
    const unselectedFileEl = createFakeElement('div');
    unselectedFileEl.dataset = { ctxKind: 'file', path: 'other.txt', name: 'other.txt', url: '/uploads/other.txt', downloadUrl: '/dl/other.txt', extension: 'txt', isImage: '0' };
    contentArea.contains = (node) => node === folderEl || node === unselectedFileEl;

    let delegatedMenuClick = null;
    const menuEl = createFakeElement('div');
    menuEl.addEventListener = (ev, fn) => {
        if (ev === 'click') {
            delegatedMenuClick = fn;
        }
    };
    menuEl.removeEventListener = () => { };
    menuEl.contains = () => true;
    const clickMenuAction = async (action) => {
        assert.ok(menuEl.innerHTML.includes(`data-ctx="${action}"`), `Context menu must render data-ctx="${action}"`);
        assert.equal(typeof delegatedMenuClick, 'function', 'Context menu must attach delegated click handler');
        const btn = { dataset: { ctx: action }, closest: (sel) => (sel === '[data-ctx]' ? btn : null) };
        await delegatedMenuClick({ target: btn, stopPropagation() { } });
    };

    ctrl.hasContentAreaTarget = true;
    ctrl.contentAreaTarget = contentArea;
    ctrl.hasContextMenuTarget = true;
    ctrl.contextMenuTarget = menuEl;
    ctrl.hasSettingsPopoverTarget = false;
    ctrl.positionAndOpenContextMenu = () => { };
    ctrl.hideContextMenu = () => { };

    let deletedArgs = null;
    ctrl.openDeleteModal = (paths, label) => {
        deletedArgs = { paths, label };
    };
    let bulkMoveCalled = false;
    ctrl.bulkMove = () => {
        bulkMoveCalled = true;
    };

    // Select 1 folder + 2 files together
    ctrl.selectedMap = new Map([
        ['klasor-a', { kind: 'folder', path: 'klasor-a', name: 'klasor-a' }],
        ['fatura.pdf', { kind: 'file', path: 'fatura.pdf', name: 'fatura.pdf' }],
        ['logo.png', { kind: 'file', path: 'logo.png', name: 'logo.png' }],
    ]);

    // 1. Right-click on a selected folder shows multi-select menu and deletes ALL 3 items
    await ctrl.showContextMenuForElement(folderEl, 100, 100);
    assert.match(menuEl.innerHTML, /3 items selected/);
    assert.doesNotMatch(menuEl.innerHTML, /data-ctx="rename"/, 'Single-item rename must be hidden in multi-select menu');
    assert.match(menuEl.innerHTML, /data-ctx="downloadZip"/);

    await clickMenuAction('delete');
    assert.deepEqual(deletedArgs.paths, ['klasor-a', 'fatura.pdf', 'logo.png']);

    await clickMenuAction('move');
    assert.equal(bulkMoveCalled, true, 'Multi-select move must invoke bulkMove()');

    // 2. Right-click on an UNSELECTED file only deletes that single file
    deletedArgs = null;
    await ctrl.showContextMenuForElement(unselectedFileEl, 120, 120);
    assert.match(menuEl.innerHTML, /other\.txt/);
    await clickMenuAction('delete');
    assert.deepEqual(deletedArgs.paths, ['other.txt']);
});

test('picker_controller.js stays synced across Symfony UX LiveComponent / LiveCollectionType re-renders and dispatches input+change', async () => {
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const ctrl = new PickerController();

    const emittedEvents = [];
    const inputEl = createFakeElement('input');
    inputEl.value = '["/uploads/first.jpg"]';
    inputEl.dispatchEvent = (ev) => {
        emittedEvents.push(ev.type);
        return true;
    };
    const gridEl = createFakeElement('div');
    const countEl = createFakeElement('span');

    let renderFinishedCb = null;
    const fakeLiveRoot = createFakeElement('div');
    fakeLiveRoot.__component = {
        on(hook, cb) {
            if (hook === 'render:finished') {
                renderFinishedCb = cb;
            }
        },
        off() { },
    };

    const rootEl = createFakeElement('div');
    rootEl.closest = (selector) => (selector === '[data-controller~="live"]' ? fakeLiveRoot : null);

    ctrl.element = rootEl;
    ctrl.multipleValue = true;
    ctrl.variantValue = 'compact';
    ctrl.maxFilesValue = 5;
    ctrl.buttonLabelValue = 'Add';
    ctrl.removeLabelValue = 'Remove';
    ctrl.hasInputTarget = true;
    ctrl.inputTarget = inputEl;
    ctrl.hasGalleryGridTarget = true;
    ctrl.galleryGridTarget = gridEl;
    ctrl.hasCountLabelTarget = true;
    ctrl.countLabelTarget = countEl;

    await ctrl.loadGalleryModule();
    ctrl.connect();
    assert.match(gridEl.innerHTML, /first\.jpg/);
    assert.equal(countEl.textContent, '1');
    assert.equal(typeof renderFinishedCb, 'function', 'Must subscribe to LiveComponent render:finished hook');

    // Updating gallery values dispatches BOTH input and change for LiveComponent & CollectionType compatibility
    ctrl.writeGalleryValues(['/uploads/first.jpg', '/uploads/second.webp']);
    assert.deepEqual(emittedEvents, ['input', 'change']);

    // Simulate Idiomorph wiping galleryGrid and morphing input value after deleting row 0 in LiveCollectionType
    gridEl.innerHTML = '';
    inputEl.value = '["/uploads/second.webp"]';
    renderFinishedCb();
    await new Promise((resolve) => queueMicrotask(resolve));

    assert.match(gridEl.innerHTML, /second\.webp/, 'Picker must automatically re-render gallery after LiveComponent morph');
    assert.equal(countEl.textContent, '1');

    ctrl.disconnect();
});

test('picker_controller.js MutationObserver drains own records and NEVER enters an infinite re-render loop (Firefox freeze guard)', async () => {
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const prevObserver = globalThis.MutationObserver;

    let observedCallbacks = [];
    let pendingRecords = [];
    globalThis.MutationObserver = class FakeMutationObserver {
        constructor(cb) {
            this.cb = cb;
            observedCallbacks.push(this);
        }
        observe() { }
        disconnect() {
            pendingRecords = [];
        }
        takeRecords() {
            const drained = pendingRecords;
            pendingRecords = [];
            return drained;
        }
    };

    try {
        const ctrl = new PickerController();
        const inputEl = createFakeElement('input');
        inputEl.value = '/uploads/banner.webp';
        const previewEl = createFakeElement('div');
        let innerHtmlWrites = 0;
        let _html = '';
        Object.defineProperty(previewEl, 'innerHTML', {
            get: () => _html,
            set: (val) => {
                innerHtmlWrites += 1;
                _html = val;
                // Simulate browser queuing a MutationRecord on innerHTML write
                pendingRecords.push({ type: 'childList', target: previewEl });
                queueMicrotask(() => {
                    if (pendingRecords.length > 0) {
                        const batch = pendingRecords;
                        pendingRecords = [];
                        observedCallbacks.forEach((o) => o.cb(batch, o));
                    }
                });
            },
        });

        ctrl.element = createFakeElement('div');
        ctrl.multipleValue = false;
        ctrl.variantValue = 'compact';
        ctrl.placeholderValue = 'None';
        ctrl.hasInputTarget = true;
        ctrl.inputTarget = inputEl;
        ctrl.hasSinglePreviewTarget = true;
        ctrl.singlePreviewTarget = previewEl;
        ctrl.hasClearBtnTarget = false;
        ctrl.hasFileLabelTarget = false;

        ctrl.connect();
        // Flush several microtask turns to confirm zero infinite loop
        for (let i = 0; i < 6; i += 1) {
            await new Promise((r) => queueMicrotask(r));
        }
        assert.equal(innerHtmlWrites, 1, 'Self innerHTML mutation must NOT re-trigger MutationObserver loop');

        // Simulate Idiomorph resetting previewEl (removing dataset.fmSynced and replacing HTML)
        delete previewEl.dataset.fmSynced;
        _html = '<span>placeholder</span>';
        pendingRecords.push({ type: 'childList', target: previewEl });
        observedCallbacks.forEach((o) => o.cb(pendingRecords, o));
        pendingRecords = [];
        for (let i = 0; i < 4; i += 1) {
            await new Promise((r) => queueMicrotask(r));
        }
        assert.equal(innerHtmlWrites, 2, 'External morph wiping preview triggers exactly ONE re-render');
        assert.match(previewEl.innerHTML, /banner\.webp/);

        ctrl.disconnect();
    } finally {
        globalThis.MutationObserver = prevObserver;
    }
});

test('Audit regressions: formatDate in List View, confirmSelection metadata, Dialog close resolve & cacheKey, Picker private download URLs', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');

    // 1. BrowserController.renderListItem() with lastModified must NOT throw TypeError
    const b = new BrowserController();
    b.localeValue = 'en';
    b.volumeValue = 'local';
    b.pathValue = '';
    b.thumbFitValue = 'contain';
    b.thumbnailsEnabledValue = true;
    b.capabilitiesValue = { allowDragMove: true, allowContextMenu: true, showFolderItemCount: true };
    b.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    b.i18nValue = {};
    b.activeFolderStyle = 'card';
    b.dirCache = new Map();
    b.selectedMap = new Map();

    const listRow = b.renderListItem({
        kind: 'file',
        name: 'catalog.pdf',
        path: 'catalog.pdf',
        size: 2048,
        sizeFormatted: '2.0 KB',
        extension: 'pdf',
        isImage: false,
        lastModified: 1732000000,
        url: '/uploads/catalog.pdf',
        downloadUrl: '/_liveux-file-manager/download?path=catalog.pdf',
    });
    assert.match(listRow, /catalog\.pdf/);
    assert.doesNotMatch(listRow, />—<\/span>\s*<span class="liveux-fm-list-col-act">/, 'Valid lastModified must format as date, not em-dash');

    // 2. folder_style=card uses inline count markup (not absolute tile badge)
    const cardFolder = b.renderGridItem({ kind: 'folder', name: 'Assets', path: 'Assets', itemCount: 7 });
    assert.doesNotMatch(cardFolder, /liveux-fm-folder-count/, 'Card folder must render inline count instead of absolute tile badge');

    // 3. confirmSelection() includes isImage and extension from full item cache
    let selectedPayload = null;
    b.element = createFakeElement('div');
    b.element.dispatchEvent = (ev) => { selectedPayload = ev.detail; return true; };
    b.dirCache.set(b.cacheKey('local', ''), [
        { kind: 'file', path: 'hero.webp', name: 'hero.webp', isImage: true, extension: 'webp', url: '/uploads/hero.webp', meta: { alt: 'Hero' } },
    ]);
    b.selectedMap.set('hero.webp', { kind: 'file', path: 'hero.webp', name: 'hero.webp', url: '/uploads/hero.webp' });
    b.confirmSelection();
    assert.equal(selectedPayload.files[0].isImage, true);
    assert.equal(selectedPayload.files[0].extension, 'webp');
    assert.equal(selectedPayload.files[0].meta.alt, 'Hero');

    // 4. DialogController resolves Promise on native close event & caches by volume+path
    const d = new DialogController();
    d.dialogTarget = createFakeElement('dialog');
    d.bodyTarget = createFakeElement('div');
    d.hasDialogTarget = true;
    d.hasBodyTarget = true;
    d.frameUrlValue = '/_liveux-file-manager/dialog';
    d.profileValue = 'default';
    d.loadedKey = null;
    d.isDisconnected = false;

    const fetchedUrls = [];
    globalThis.DOMParser = class FakeDomParser {
        parseFromString() {
            return { body: { querySelectorAll: () => [], firstChild: null } };
        }
    };
    globalThis.document = {
        createElement: (tag) => createFakeElement(tag),
        createDocumentFragment: () => ({ appendChild() { } }),
    };
    globalThis.fetch = async (url) => {
        fetchedUrls.push(String(url));
        return {
            ok: true,
            headers: new Map([['content-type', 'text/html'], ['x-liveux-fm-dialog', '1']]),
            text: async () => '<div>ok</div>',
        };
    };

    let resolved1 = null;
    await d.handleGlobalOpen({ detail: { profile: 'default', volume: 'volA', path: 'dir1', resolve: (v) => { resolved1 = v; } } });
    d.onDialogClose();
    assert.deepEqual(resolved1, [], 'Native Escape/close must resolve pending Promise with []');

    await d.handleGlobalOpen({ detail: { profile: 'default', volume: 'volB', path: 'dir2', resolve: () => { } } });
    assert.equal(fetchedUrls.length, 2, 'Different volume/path MUST NOT reuse stale cached dialog frame');

    // 5. PickerController resolves filename, extension & image preview for private download URLs
    const p = new PickerController();
    const privateUrl = '/_liveux-file-manager/download?profile=default&volume=priv&path=products%2Fbanner.webp&inline=1';
    assert.equal(p.extractFilename(privateUrl), 'banner.webp');
    assert.equal(p.extractExtension(privateUrl), 'WEBP');
    assert.equal(p.isImageValue(privateUrl), true);

    p.inputTarget = createFakeElement('input');
    p.inputTarget.value = privateUrl;
    p.hasSinglePreviewTarget = true;
    p.singlePreviewTarget = createFakeElement('div');
    p.hasClearBtnTarget = true;
    p.clearBtnTarget = createFakeElement('button');
    p.hasFileLabelTarget = true;
    p.fileLabelTarget = createFakeElement('div');
    p.variantValue = 'compact';
    p.previewValue = true;
    p.renderSinglePreview();
    assert.match(p.singlePreviewTarget.innerHTML, /<img\s+src="/, 'Private download URL pointing to .webp must render <img> preview');
    assert.equal(p.fileLabelTarget.textContent, 'banner.webp');

    p.previewValue = false;
    p.renderSinglePreview();
    assert.doesNotMatch(p.singlePreviewTarget.innerHTML, /<img\b/, 'previewValue=false must suppress <img> rendering');
});

test('Second-pass audit regressions: single-select picker cap, trash exit refetch, GIF overwrite disable, volume snapshot, Escape & disabled picker', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');

    // 1. BrowserController single-select modal picker enforces max 1 selection and disables confirmSelectionBtn when empty
    const b = new BrowserController();
    b.modeValue = 'modal';
    b.multipleValue = false;
    b.volumeValue = 'local';
    b.pathValue = '';
    b.dirCache = new Map();
    b.selectedMap = new Map();
    b.element = createFakeElement('div');
    const confirmBtn = createFakeElement('button');
    confirmBtn.disabled = true;
    b.hasConfirmSelectionBtnTarget = true;
    b.confirmSelectionBtnTarget = confirmBtn;
    b.hasBulkBarTarget = false;
    b.hasClipboardBarTarget = false;
    b.hasInspectorTarget = false;
    b.hasFooterStatusTarget = false;

    const cardA = createFakeElement('div');
    cardA.dataset = { path: 'a.jpg', name: 'a.jpg', url: '/uploads/a.jpg' };
    const cardB = createFakeElement('div');
    cardB.dataset = { path: 'b.jpg', name: 'b.jpg', url: '/uploads/b.jpg' };

    b.selectFile({ target: cardA, currentTarget: cardA, ctrlKey: false, metaKey: false, shiftKey: false });
    assert.equal(b.selectedMap.size, 1);
    assert.equal(confirmBtn.disabled, false, 'Confirm button enables once 1 file is selected');

    // Ctrl+Click in single-select modal replaces instead of adding a second file
    b.selectFile({ target: cardB, currentTarget: cardB, ctrlKey: true, metaKey: false, shiftKey: false });
    assert.equal(b.selectedMap.size, 1, 'Single-select modal must keep exactly 1 selected file even with Ctrl+Click');
    assert.equal(b.selectedMap.has('b.jpg'), true);

    // Even if selectedMap somehow holds 2 files, confirmSelection caps to 1 in single-select modal
    b.selectedMap.set('a.jpg', { kind: 'file', path: 'a.jpg', name: 'a.jpg', url: '/uploads/a.jpg' });
    let emittedFiles = null;
    b.element.dispatchEvent = (ev) => { emittedFiles = ev.detail.files; return true; };
    b.confirmSelection();
    assert.equal(emittedFiles.length, 1, 'confirmSelection must emit at most 1 file when multiple=false');

    // 2. doubleClickFile ignores clicks originating on a card button or checkbox input
    let dblSelected = false;
    b.selectFile = () => { dblSelected = true; };
    const innerBtn = createFakeElement('button');
    innerBtn.closest = (sel) => (sel.includes('button') ? innerBtn : null);
    b.doubleClickFile({ target: innerBtn, currentTarget: cardA });
    assert.equal(dblSelected, false, 'doubleClickFile must ignore button/input targets');

    // 3. Exiting Trash refetches directory when dirCache was invalidated (e.g., after restoreTrash)
    let fetchedOnTrashExit = null;
    b.trashMode = true;
    b.listUrlValue = '/_liveux-file-manager/api/list';
    b.dirCache.clear();
    b.fetchDirectory = async (vol, p) => { fetchedOnTrashExit = { vol, p }; return true; };
    b.hasTrashBtnTarget = false;
    b.hasSidebarTrashBtnTarget = false;
    b.hasTreeTarget = false;
    b.hasPinnedFoldersTarget = false;
    b.hasNewFolderBtnTarget = false;
    b.hasUploadBtnTarget = false;
    b.hasSortBySelectTarget = false;
    b.hasSortDirBtnTarget = false;
    await b.toggleTrash();
    assert.deepEqual(fetchedOnTrashExit, { vol: 'local', p: '' }, 'Exiting Trash after cache clear must refetch directory');

    // 4. applyClientView prunes selectedMap against filtered items and calls syncSelectionUi on empty result
    const b2 = new BrowserController();
    b2.volumeValue = 'local';
    b2.pathValue = '';
    b2.trashMode = false;
    b2.searchQuery = 'nonexistent';
    b2.typeFilterValue = 'all';
    b2.sortByValue = 'name';
    b2.sortDirValue = 'asc';
    b2.perPageValue = 24;
    b2.pageValue = 1;
    b2.capabilitiesValue = {};
    b2.i18nValue = { 'empty.filtered': 'None', 'actions.clear_filters': 'Clear' };
    b2.hasContentAreaTarget = true;
    b2.contentAreaTarget = createFakeElement('div');
    b2.element = createFakeElement('div');
    b2.dirCache = new Map([['local::', [{ kind: 'file', path: 'a.jpg', name: 'a.jpg', category: 'image' }]]]);
    b2.selectedMap = new Map([['a.jpg', { kind: 'file', path: 'a.jpg', name: 'a.jpg' }]]);
    b2.hasBackBtnTarget = false;
    b2.hasForwardBtnTarget = false;
    b2.hasUpBtnTarget = false;
    b2.hasTotalCountTarget = false;
    b2.hasPerPageSelectTarget = false;
    b2.hasPaginationBarTarget = false;
    b2.hasPagerGroupTarget = false;
    b2.hasBulkBarTarget = false;
    b2.hasClipboardBarTarget = false;
    b2.hasInspectorTarget = false;
    b2.hasFooterStatusTarget = false;
    let syncCalled = false;
    const origSync = b2.syncSelectionUi.bind(b2);
    b2.syncSelectionUi = (...args) => { syncCalled = true; return origSync(...args); };
    b2.applyClientView();
    assert.equal(b2.selectedMap.size, 0, 'Hidden filtered-out items must be pruned from selectedMap');
    assert.equal(syncCalled, true, 'syncSelectionUi must run even when pageItems is empty');

    // 5. Escape closes inner modal even when keyboardShortcutsValue === false
    b2.keyboardShortcutsValue = false;
    b2.isFileManagerActive = () => true;
    b2.hasModalBackdropTarget = true;
    b2.modalBackdropTarget = createFakeElement('div');
    b2.modalBackdropTarget.classList.add('is-open');
    b2.hasContextMenuTarget = false;
    b2.hasLightboxTarget = false;
    b2.hasSettingsPopoverTarget = false;
    let escPrevented = false;
    await b2.onKeydown({ key: 'Escape', preventDefault: () => { escPrevented = true; } });
    assert.equal(escPrevented, true);
    assert.equal(b2.modalBackdropTarget.classList.contains('is-open'), false, 'Escape must close inner modals regardless of keyboardShortcutsValue');

    // 6. Upload job snapshots target volume at enqueue time
    b2.uploadJobs = [];
    b2.uploadMaxSizeValue = 0;
    b2.uploadAllowValue = [];
    b2.uploadDenyValue = [];
    b2.imageConstraintsValue = {};
    b2.chunkEnabledValue = false;
    b2.hasUploadQueueTarget = false;
    b2.hasModalBodyTarget = false;
    b2.pumpUploadQueue = () => { };
    b2.volumeValue = 's3_bucket';
    await b2.enqueueFiles([{ name: 'doc.pdf', size: 100, type: 'application/pdf' }], 'invoices', 's3_bucket');
    b2.volumeValue = 'local';
    assert.equal(b2.uploadJobs[0].volume, 's3_bucket', 'Upload job must preserve snapshotted volume even after user switches volumes');

    // 7. Image editor disables Overwrite for .gif images
    const bImg = new BrowserController();
    bImg.hasModalBackdropTarget = true;
    bImg.modalBackdropTarget = createFakeElement('div');
    bImg.modalTitleTarget = createFakeElement('h6');
    bImg.modalBodyTarget = createFakeElement('div');
    bImg.i18nValue = { 'modals.edit_image_title': 'Edit', 'errors.overwrite_format_mismatch': 'Mismatch', 'ui.auto_placeholder': 'auto' };
    globalThis.document = {
        createElement: (tag) => ({
            ...createFakeElement(tag),
            toDataURL: () => 'data:image/png;base64,',
        }),
    };
    globalThis.Image = class FakeImg { set src(v) { this._src = v; } };
    bImg.openImageEditorModal('anim.gif', 'anim.gif', '/uploads/anim.gif');
    assert.equal(bImg.modalBodyTarget.innerHTML, '', 'Unsupported non-editable formats (.gif/.svg/.ico) must be blocked by openImageEditorModal guard');

    // 8. DialogController applies zIndexValue via CSS custom property, resolves filetype, and honors cancelable dialog-cancel
    const d = new DialogController();
    const cssProps = new Map();
    d.element = createFakeElement('div');
    d.element.style = { setProperty: (k, v) => cssProps.set(k, v) };
    d.zIndexValue = 2048;
    globalThis.window = { addEventListener: () => { }, removeEventListener: () => { } };
    d.connect();
    assert.equal(cssProps.get('--liveux-fm-z-base'), '2048', 'DialogController must apply zIndexValue to CSS var without inline style');
    assert.equal(d.resolveTypeFilter('', 'image'), 'image');
    assert.equal(d.resolveTypeFilter('', 'media'), 'video');
    assert.equal(d.resolveTypeFilter('doc', 'image'), 'doc');

    d.bodyTarget = createFakeElement('div');
    d.bodyTarget.querySelector = () => ({ dispatchEvent: () => false });
    let dialogCancelPrevented = false;
    d.onDialogCancel({ preventDefault: () => { dialogCancelPrevented = true; } });
    assert.equal(dialogCancelPrevented, true, 'Inner overlay cancelling dialog-cancel must prevent native <dialog> close');

    // 9. PickerController ignores mutations when input is disabled
    const p = new PickerController();
    p.hasInputTarget = true;
    p.inputTarget = createFakeElement('input');
    p.inputTarget.disabled = true;
    p.inputTarget.value = '/uploads/locked.jpg';
    let openCalled = false;
    globalThis.window.LiveUXFileManager = { open: async () => { openCalled = true; return []; } };
    await p.open();
    p.clearSingle();
    assert.equal(openCalled, false, 'Disabled picker must not open FileManager dialog');
    assert.equal(p.inputTarget.value, '/uploads/locked.jpg', 'Disabled picker must not clear value');
});


test('Third-pass frontend audit: stale directory responses, search controller isolation, Enter/Space guards, picker path previews, prototype-safe lookups', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const savedFetch = globalThis.fetch;

    const makeBrowser = () => {
        const b = new BrowserController();
        b.listUrlValue = '/api/list';
        b.profileValue = 'default';
        b.localeValue = 'en';
        b.volumeValue = 'local';
        b.volumeLabelValue = 'local';
        b.pathValue = '';
        b.pageValue = 1;
        b.dirCache = new Map();
        b.abortController = null;
        b.searchAbortController = null;
        b.navToken = 0;
        b.dirRequestToken = 0;
        b.history = [];
        b.historyIndex = -1;
        b.expandedFolders = new Set();
        b.selectedMap = new Map();
        b.recursiveItems = null;
        b.hasVolumeSelectTarget = false;
        for (const fn of ['setLoading', 'renderQuota', 'renderBreadcrumbs', 'updatePerfBadge', 'applyClientView', 'persistLastLocation', 'showStatus', 'clearSelection', 'syncTrashButton', 'syncTrashToolbarState', 'syncNavButtons', 'renderSidebarTree']) {
            b[fn] = () => { };
        }
        b.buildBreadcrumbs = () => [];
        b.t = (k) => k;
        return b;
    };
    const deferred = () => {
        let resolve;
        const promise = new Promise((r) => { resolve = r; });
        return { promise, resolve };
    };
    const jsonRes = (data) => ({ ok: true, json: async () => data });

    // 1. A late response of an earlier folder must not overwrite state after a cache-hit navigation.
    const b = makeBrowser();
    const slow = deferred();
    globalThis.fetch = () => slow.promise;
    const pending = b.fetchDirectory('local', 'slow', true);
    b.dirCache.set(b.cacheKey('local', 'cached'), [{ kind: 'file', path: 'cached/x.png', name: 'x.png' }]);
    const navOk = await b.navigateTo('cached');
    assert.equal(navOk, true);
    assert.equal(b.pathValue, 'cached');
    slow.resolve(jsonRes({ ok: true, volume: 'local', path: 'slow', items: [{ path: 'slow/a' }] }));
    assert.equal(await pending, null, 'stale fetch result must be discarded (null = superseded)');
    assert.equal(b.pathValue, 'cached', 'stale response must not overwrite newer path');
    assert.equal(b.dirCache.has(b.cacheKey('local', 'slow')), false, 'stale response must not populate cache');

    // 2a. Older fetch superseded by a newer fetch is dropped; newer one wins.
    const b2 = makeBrowser();
    const d1 = deferred();
    const d2 = deferred();
    const queue = [d1, d2];
    globalThis.fetch = () => queue.shift().promise;
    const f1 = b2.fetchDirectory('local', 'one', true);
    const f2 = b2.fetchDirectory('local', 'two', true);
    d2.resolve(jsonRes({ ok: true, volume: 'local', path: 'two', items: [] }));
    assert.equal(await f2, true);
    d1.resolve(jsonRes({ ok: true, volume: 'local', path: 'one', items: [] }));
    assert.equal(await f1, null);
    assert.equal(b2.pathValue, 'two');

    // 2b. Rollback is skipped when the failure is an abort / a newer navigation started.
    const b3 = makeBrowser();
    b3.fetchDirectory = async () => null;
    b3.pathValue = 'prev';
    const rolled = await b3.navigateTo('target');
    assert.equal(rolled, null);
    assert.equal(b3.pathValue, 'target', 'AbortError must not roll back to the previous folder');

    // 2b'. A GENUINE failure of the latest navigation must still roll back, even when an earlier
    //      request was aborted concurrently (regression: a shared "lastFetchAborted" flag leaked across requests).
    const b3b = makeBrowser();
    const first = deferred();
    globalThis.fetch = (url, opts) => new Promise((resolve, reject) => {
        if (String(url).includes('path=a')) {
            opts.signal.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' })));
            first.promise.then(resolve);
            return;
        }
        resolve({ ok: false, json: async () => ({ ok: false, error: 'boom' }) });
    });
    b3b.pathValue = 'start';
    const navA = b3b.navigateTo('a');
    const navB = b3b.navigateTo('b');
    assert.equal(await navA, null);
    assert.equal(await navB, false);
    assert.equal(b3b.pathValue, 'start', 'genuine failure of the newest navigation must roll back');
    globalThis.fetch = savedFetch;

    // 2c. Recursive search uses its own AbortController and must not abort directory loads.
    const b4 = makeBrowser();
    let dirAborted = false;
    b4.abortController = { abort: () => { dirAborted = true; } };
    b4.searchQuery = 'abc';
    b4.typeFilterValue = 'all';
    globalThis.fetch = async () => jsonRes({ ok: true, items: [] });
    await b4.fetchRecursiveSearch();
    assert.equal(dirAborted, false, 'search must not abort the directory-load controller');
    assert.deepEqual(b4.recursiveItems, []);
    globalThis.fetch = savedFetch;

    // 3. Modal backdrop requires mousedown AND click on the backdrop itself.
    const b5 = makeBrowser();
    b5.hasModalBackdropTarget = true;
    b5.modalBackdropTarget = createFakeElement('div');
    b5.modalBackdropTarget.classList.add('is-open');
    b5.modalBodyTarget = createFakeElement('div');
    b5.hasModalBodyTarget = true;
    const backdrop = {};
    const inner = {};
    b5.onModalBackdropMouseDown({ target: inner, currentTarget: backdrop });
    b5.closeModalFromBackdrop({ target: backdrop, currentTarget: backdrop });
    assert.equal(b5.modalBackdropTarget.classList.contains('is-open'), true, 'drag from inside card must not close');
    b5.onModalBackdropMouseDown({ target: backdrop, currentTarget: backdrop });
    b5.closeModalFromBackdrop({ target: backdrop, currentTarget: backdrop });
    assert.equal(b5.modalBackdropTarget.classList.contains('is-open'), false, 'mousedown+click on backdrop closes');

    // 8. Enter/Space on inner buttons/links must not trigger file-manager shortcuts.
    const b6 = makeBrowser();
    b6.isFileManagerActive = () => true;
    b6.keyboardShortcutsValue = true;
    b6.hasLightboxTarget = false;
    b6.hasModalBackdropTarget = false;
    b6.hasContextMenuTarget = false;
    b6.hasSettingsPopoverTarget = false;
    b6.capabilitiesValue = {};
    b6.trashMode = false;
    b6.selectedMap.set('a.png', { kind: 'file', path: 'a.png', name: 'a.png' });
    globalThis.document = { activeElement: null };
    const btn = createFakeElement('button');
    btn.closest = (sel) => (sel.includes('button') ? btn : null);
    for (const key of ['Enter', ' ']) {
        let prevented = false;
        await b6.onKeydown({ key, target: btn, preventDefault: () => { prevented = true; } });
        assert.equal(prevented, false, `${JSON.stringify(key)} on a button must not be hijacked`);
    }

    // 9. Ctrl+double-click keeps the item selected.
    const b7 = makeBrowser();
    b7.element = createFakeElement('div');
    b7.syncSelectionUi = () => { };
    b7.doubleClickToSelectValue = false;
    const card = createFakeElement('div');
    card.dataset = { path: 'a.png', name: 'a.png', url: '/u/a.png' };
    b7.doubleClickFile({ target: card, currentTarget: card, ctrlKey: true });
    assert.equal(b7.selectedMap.has('a.png'), true);

    // 12. Prototype keys must not leak Object.prototype members into the quota breakdown.
    const bq = makeBrowser();
    bq.i18nValue = {};
    bq.escapeHtml = (s) => String(s);
    bq.escapeAttr = (s) => String(s);
    bq.iconSetValue = { icons: {}, ui: {}, badges: {} };
    let html = '';
    try {
        const secondaryMod = await bq.loadSecondaryModals();
        html = secondaryMod.renderQuotaDetailsHtml(bq, { summary: { enabled: true, percent: 10 }, counts: {}, categories: [{ key: 'constructor', percent: 40, formatted: '1 B', count: 1 }, { key: '__proto__', percent: 10, formatted: '1 B', count: 1 }, { key: 'toString', percent: 5, formatted: '1 B', count: 1 }] });
    } catch (e) {
        assert.fail(`renderQuotaDetailsHtml threw: ${e.message}`);
    }
    assert.doesNotMatch(html, /function|\[object|native code/);
    assert.match(html, /background:#64748b/);

    // 11. SVG sanitizer matches blocked tags case-insensitively (XML selectors are case-sensitive).
    const browserSrc = fs.readFileSync(path.join(assetsDir, 'controllers/browser_controller.js'), 'utf8');
    assert.match(browserSrc, /allowedTags\.has\(String\(el\.localName \|\| ''\)\.toLowerCase\(\)\)/);
    const dialogSrc = fs.readFileSync(path.join(assetsDir, 'js/dialog_runtime_module.js'), 'utf8');
    assert.match(dialogSrc, /DANGEROUS_TAG_SET = new Set\(\[[\s\S]*?'style'/);
    assert.match(dialogSrc, /srcdoc/);

    // 6. Picker dropzone keydown ignores events bubbling from inner buttons.
    const p = new PickerController();
    let opened = 0;
    p.open = () => { opened++; };
    const zone = {};
    let prevented = false;
    p.onDropzoneKeydown({ key: 'Enter', target: {}, currentTarget: zone, preventDefault: () => { prevented = true; } });
    assert.equal(opened, 0);
    assert.equal(prevented, false);
    p.onDropzoneKeydown({ key: ' ', target: zone, currentTarget: zone, preventDefault: () => { prevented = true; } });
    assert.equal(opened, 1);
    assert.equal(prevented, true);

    // 7. return_type=path previews and '..' filtering by path segment.
    const pp = new PickerController();
    assert.equal(pp.previewSrc('uploads/a.png'), '/uploads/a.png');
    assert.equal(pp.previewSrc('/uploads/a.png'), '/uploads/a.png');
    assert.equal(pp.previewSrc('a..b.png'), '/a..b.png');
    pp.previewUrlPrefixValue = '/uploads';
    assert.equal(pp.previewSrc('products/hero.jpg'), '/uploads/products/hero.jpg');
    assert.equal(pp.previewSrc('uploads/products/hero.jpg'), '/uploads/products/hero.jpg');
    pp.previewUrlPrefixValue = 'https://cdn.example.com/media';
    assert.equal(pp.previewSrc('products/hero.jpg'), 'https://cdn.example.com/media/products/hero.jpg');
    pp.previewUrlPrefixValue = '';
    assert.equal(pp.previewSrc('../a.png'), '');
    assert.equal(pp.previewSrc('x/../a.png'), '');
    assert.equal(pp.previewSrc('javascript:alert(1)'), '');
    assert.equal(pp.previewSrc('//evil.example/a.png'), '');
    assert.equal(pp.previewSrc('\\\\evil\\a.png'), '');
    pp.returnTypeValue = 'path';
    pp.hasInputTarget = true;
    pp.inputTarget = createFakeElement('input');
    pp.syncView = () => { };
    pp.dispatchChanged = () => { };
    globalThis.window = { LiveUXFileManager: { open: async () => [{ path: '../evil.png' }, { path: 'a/../b.png' }, { path: 'a..b.png' }] } };
    await pp.open();
    assert.equal(pp.inputTarget.value, 'a..b.png', "names like 'a..b.png' pass while '..' segments are rejected");

    // 5. Dialog resets loadedKey when its in-flight fetch is aborted by close.
    const d = new DialogController();
    d.loadedKey = 'k';
    d.fetchController = { abort: () => { } };
    d.pendingResolve = null;
    d.onDialogClose();
    assert.equal(d.loadedKey, null);
});

test('WYSIWYG Adapters (Quill, Trix, Summernote, Editor.js) block malicious URLs and insert safe media', async () => {
    const { openFileManagerForQuill } = await import('../../assets/js/integrations/quill_adapter.js');
    const { openFileManagerForTrix } = await import('../../assets/js/integrations/trix_adapter.js');
    const { openFileManagerForSummernote } = await import('../../assets/js/integrations/summernote_adapter.js');
    const { openFileManagerForEditorJs } = await import('../../assets/js/integrations/editorjs_adapter.js');

    const malicious = [
        { url: 'javascript:alert(1)', name: 'xss.png', isImage: true },
        { url: '//evil.example/a.png', name: 'proto.png', isImage: true },
        { url: '/uploads/../.env', name: 'env', isImage: false },
        { url: 'data:text/html,<script>alert(1)</script>', name: 'data.html', isImage: false },
    ];
    const valid = [
        { url: '/uploads/photo.webp', name: 'photo.webp', isImage: true, meta: { alt: 'Hero <script>' } },
        { url: '/uploads/spec.pdf', name: 'spec <1>.pdf', isImage: false },
    ];

    globalThis.window = {
        LiveUXFileManager: { open: async () => [...malicious, ...valid] },
    };
    globalThis.document = undefined;

    // 1. Quill
    const quillEmbeds = [];
    const quillTexts = [];
    const fakeQuill = {
        getSelection: () => ({ index: 0 }),
        getLength: () => 1,
        insertEmbed: (idx, type, val) => quillEmbeds.push({ idx, type, val }),
        insertText: (idx, text, fmt, val) => quillTexts.push({ idx, text, fmt, val }),
        setSelection: () => { },
    };
    const qRes = await openFileManagerForQuill(fakeQuill, { multiple: true });
    assert.equal(qRes.length, 2);
    assert.deepEqual(quillEmbeds, [{ idx: 0, type: 'image', val: '/uploads/photo.webp' }]);
    assert.ok(quillTexts.some((t) => t.fmt === 'link' && t.val === '/uploads/spec.pdf'));

    // 2. Trix
    const trixHtml = [];
    const fakeTrix = {
        editor: { insertHTML: (h) => trixHtml.push(h) },
        focus: () => { },
    };
    const tRes = await openFileManagerForTrix(fakeTrix, { multiple: true });
    assert.equal(tRes.length, 2);
    assert.ok(trixHtml[0].includes('src="/uploads/photo.webp"'));
    assert.ok(!trixHtml[0].includes('<script>'));
    assert.ok(trixHtml[1].includes('href="/uploads/spec.pdf"'));
    assert.ok(trixHtml[1].includes('&lt;1&gt;'));

    // 3. Summernote
    const snCalls = [];
    const fakeSn = { summernote: (cmd, ...args) => snCalls.push({ cmd, args }) };
    const sRes = await openFileManagerForSummernote(fakeSn, { multiple: true });
    assert.equal(sRes.length, 2);
    assert.equal(snCalls[0].cmd, 'saveRange');
    assert.equal(snCalls[1].cmd, 'restoreRange');
    assert.equal(snCalls[2].cmd, 'focus');
    assert.equal(snCalls[3].cmd, 'insertImage');
    assert.equal(snCalls[3].args[0], '/uploads/photo.webp');
    assert.equal(snCalls[4].cmd, 'createLink');
    assert.equal(snCalls[4].args[0].url, '/uploads/spec.pdf');

    // 4. Editor.js
    const ejsBlocks = [];
    const fakeEjs = { blocks: { insert: (type, data) => ejsBlocks.push({ type, data }) } };
    const eRes = await openFileManagerForEditorJs(fakeEjs, { multiple: true });
    assert.equal(eRes.length, 2);
    assert.equal(ejsBlocks[0].type, 'image');
    assert.equal(ejsBlocks[0].data.file.url, '/uploads/photo.webp');
    assert.equal(ejsBlocks[1].type, 'paragraph');
    assert.ok(ejsBlocks[1].data.text.includes('href="/uploads/spec.pdf"'));
    assert.ok(!ejsBlocks[1].data.text.includes('<1>'));
});

test('WYSIWYG & Page Builder Adapters (GrapesJS, Lexical) block malicious URLs and insert safe media', async () => {
    const {
        createGrapesJsAssetManagerConfig,
        openFileManagerForGrapesJs,
    } = await import('../../assets/js/integrations/grapesjs_adapter.js');
    const { openFileManagerForLexical } = await import('../../assets/js/integrations/lexical_adapter.js');

    const malicious = [
        { url: 'javascript:alert(1)', name: 'xss.png', isImage: true },
        { url: '//evil.example/a.png', name: 'proto.png', isImage: true },
        { url: '/uploads/../.env', name: 'env', isImage: false },
        { url: 'data:text/html,<script>alert(1)</script>', name: 'data.html', isImage: false },
    ];
    const valid = [
        { url: '/uploads/hero.webp', name: 'hero.webp', isImage: true, meta: { alt: 'Hero Banner' } },
        { url: '/uploads/brochure.pdf', name: 'brochure.pdf', isImage: false },
    ];

    globalThis.window = {
        LiveUXFileManager: { open: async () => [...malicious, ...valid] },
    };
    globalThis.document = undefined;

    // 1. GrapesJS programmatic insertion
    const gjsAssets = [];
    const gjsComponents = [];
    const fakeGjs = {
        AssetManager: { add: (asset) => gjsAssets.push(asset) },
        getSelected: () => null,
        addComponents: (cmp) => gjsComponents.push(cmp),
    };
    const gRes = await openFileManagerForGrapesJs(fakeGjs, { multiple: true });
    assert.equal(gRes.length, 2);
    assert.equal(gjsAssets.length, 1);
    assert.equal(gjsAssets[0].src, '/uploads/hero.webp');
    assert.equal(gjsComponents[0].type, 'image');
    assert.equal(gjsComponents[0].attributes.src, '/uploads/hero.webp');
    assert.equal(gjsComponents[1].type, 'link');
    assert.equal(gjsComponents[1].attributes.href, '/uploads/brochure.pdf');

    // 2. GrapesJS custom AssetManager config blocks malicious first item
    let selectedAsset = null;
    let closed = false;
    const amConfig = createGrapesJsAssetManagerConfig({ profile: 'default' });
    await amConfig.custom.open({
        types: ['image'],
        select: (asset) => { selectedAsset = asset; },
        close: () => { closed = true; },
    });
    assert.equal(selectedAsset, null);
    assert.equal(closed, true);

    // 3. Lexical command dispatch
    const lexicalDispatched = [];
    const INSERT_IMAGE = { type: 'INSERT_IMAGE_COMMAND' };
    const INSERT_LINK = { type: 'TOGGLE_LINK_COMMAND' };
    const fakeLexical = {
        dispatchCommand: (cmd, payload) => {
            lexicalDispatched.push({ cmd, payload });
            return true;
        },
    };
    const lRes = await openFileManagerForLexical(fakeLexical, {
        multiple: true,
        insertImageCommand: INSERT_IMAGE,
        insertLinkCommand: INSERT_LINK,
    });
    assert.equal(lRes.length, 2);
    assert.equal(lexicalDispatched[0].cmd, INSERT_IMAGE);
    assert.equal(lexicalDispatched[0].payload.src, '/uploads/hero.webp');
    assert.equal(lexicalDispatched[0].payload.altText, 'Hero Banner');
    assert.equal(lexicalDispatched[1].cmd, INSERT_LINK);
    assert.equal(lexicalDispatched[1].payload.url, '/uploads/brochure.pdf');
});

test('BrowserController: expandCompactItems reconstructs compact JSON wire payloads accurately', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.profileValue = 'default';
    ctrl.volumeValue = 'media';
    ctrl.localeValue = 'en';

    const expanded = ctrl.expandCompactItems(
        [
            { kind: 'folder', name: 'Products', path: 'Products', lastModified: 1700000000, itemCount: 5 },
            { kind: 'file', name: 'mug.webp', path: 'Products/mug.webp', size: 2048, extension: 'webp', category: 'image', lastModified: 1700000010, isImage: true, url: '/uploads/media/Products/mug.webp' },
            { kind: 'file', name: 'secret.pdf', path: 'secret.pdf', size: 1024, extension: 'pdf', category: 'doc', lastModified: 1700000020 },
        ],
        { download: '/fm/download', thumb: '/fm/thumb' },
        'media',
    );

    assert.equal(expanded[0].pinned, false);
    assert.equal(expanded[0].color, null);
    assert.equal(expanded[0].itemCount, 5);
    assert.equal(expanded[1].url, '/uploads/media/Products/mug.webp');
    assert.ok(expanded[1].downloadUrl.startsWith('/fm/download?'));
    assert.ok(expanded[1].thumbUrl.startsWith('/fm/thumb?'));
    assert.equal(expanded[1].isImage, true);
    assert.ok(expanded[1].sizeFormatted.includes('2'));
    assert.ok(expanded[2].url.includes('inline=1'));
    assert.equal(expanded[2].thumbUrl, null);
    assert.equal(expanded[2].isImage, false);
});

test('BrowserController: Presigned Direct-to-S3 gating, URL scheme guard & PUT progress flow', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.profileValue = 'default';
    ctrl.volumeValue = 'r2';
    ctrl.presignUrlValue = '/_liveux-file-manager/upload/presign';
    ctrl.presignCompleteUrlValue = '/_liveux-file-manager/upload/presign/complete';
    ctrl.directUploadValue = {
        enabled: true,
        minSize: 5 * 1024 * 1024,
        maxSize: 5368709120,
        fallbackToServer: true,
        volumeDrivers: { r2: 'AwsS3', local: 'LocalFileSystem' },
    };

    // 1. Gating: >= 5MB on AwsS3 -> true; < 5MB -> false; LocalFileSystem -> false; SVG -> false
    await ctrl.loadUploadEngine();
    assert.equal(ctrl.shouldUseDirectUpload({ name: 'course.mp4', size: 10 * 1024 * 1024, type: 'video/mp4' }, 'r2'), true);
    assert.equal(ctrl.shouldUseDirectUpload({ name: 'small.jpg', size: 1024 * 1024, type: 'image/jpeg' }, 'r2'), false);
    assert.equal(ctrl.shouldUseDirectUpload({ name: 'course.mp4', size: 10 * 1024 * 1024, type: 'video/mp4' }, 'local'), false);
    assert.equal(ctrl.shouldUseDirectUpload({ name: 'logo.svg', size: 10 * 1024 * 1024, type: 'image/svg+xml' }, 'r2'), false);

    // 2. Presigned URL scheme & userinfo guard
    assert.equal(ctrl.isSafePresignedUploadUrl('https://bucket.r2.cloudflarestorage.com/video.mp4?X-Amz-Signature=abc'), true);
    assert.equal(ctrl.isSafePresignedUploadUrl('http://127.0.0.1:9000/bucket/video.mp4?X-Amz-Signature=abc'), true);
    assert.equal(ctrl.isSafePresignedUploadUrl('javascript:alert(1)'), false);
    assert.equal(ctrl.isSafePresignedUploadUrl('data:text/html,<script>alert(1)</script>'), false);
    assert.equal(ctrl.isSafePresignedUploadUrl('https://user:pass@evil.example/file.mp4'), false);
});

test('BrowserController: Inspector debounces low-priority image probes & drag-drop snapshots DataTransfer synchronously', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.volumeValue = 'local';
    ctrl.pathValue = '';
    ctrl.localeValue = 'en';
    ctrl.inspectorModeValue = 'always';
    ctrl.capabilitiesValue = { download: true, upload: true, allowDropzoneUpload: true, allowDragMove: true };
    ctrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    ctrl.i18nValue = { 'inspector.title': 'Details', 'inspector.dimensions': 'Dimensions', 'inspector.size': 'Size', 'inspector.type': 'Type', 'inspector.modified': 'Modified', 'inspector.path': 'Path' };
    ctrl.svgSanitizeCache = new Map();
    ctrl.dirCache = new Map();
    ctrl.selectedMap = new Map();
    ctrl.hasFooterStatusTarget = false;
    ctrl.hasInspectorTarget = true;
    ctrl.inspectorTarget = createFakeElement('aside');

    const probed = [];
    globalThis.Image = class TrackingImage {
        constructor() {
            this.decoding = '';
            this.fetchPriority = '';
        }
        set src(v) {
            this._src = v;
            if (v) {
                probed.push({ src: v, decoding: this.decoding, fetchPriority: this.fetchPriority });
            }
        }
    };

    const img1 = { kind: 'file', name: 'a.jpg', path: 'a.jpg', extension: 'jpg', isImage: true, url: '/uploads/a.jpg', thumbUrl: '/thumb/a.jpg', downloadUrl: '/dl/a.jpg', size: 1000, lastModified: 1 };
    const img2 = { kind: 'file', name: 'b.jpg', path: 'b.jpg', extension: 'jpg', isImage: true, url: '/uploads/b.jpg', thumbUrl: '/thumb/b.jpg', downloadUrl: '/dl/b.jpg', size: 2000, lastModified: 2 };
    ctrl.dirCache.set(ctrl.cacheKey('local', ''), [img1, img2]);

    // Rapid selection switch from img1 -> img2 must cancel img1's pending probe before it fires
    ctrl.selectedMap = new Map([['a.jpg', img1]]);
    await ctrl.renderInspector();
    assert.equal(probed.length, 0, 'Image probe must be debounced, not fired synchronously');

    ctrl.selectedMap = new Map([['b.jpg', img2]]);
    await ctrl.renderInspector();
    assert.equal(probed.length, 0, 'Second render still debounced before 180ms');

    await new Promise((r) => setTimeout(r, 220));
    assert.equal(probed.length, 1, 'Only final selected image fires dimension probe');
    assert.equal(probed[0].src, '/uploads/b.jpg?v=2');
    assert.equal(probed[0].decoding, 'async');
    assert.equal(probed[0].fetchPriority, 'low');

    // Synchronous DataTransfer snapshotting survives browser clearing DataTransfer after drop tick
    const enqueued = [];
    ctrl.enqueueFiles = (files, dir, vol) => enqueued.push({ files, dir, vol });
    const volatileDt = {
        files: [{ name: 'dropped.png', size: 128 }],
        items: [],
        types: ['Files'],
        getData: () => '',
    };
    const dropPromise = ctrl.handleDataTransferDrop(volatileDt, 'inbox', 'local');
    volatileDt.files = []; // Simulate browser wiping DataTransfer immediately after synchronous drop handler
    await dropPromise;
    assert.equal(enqueued.length, 1);
    assert.equal(enqueued[0].files[0].name, 'dropped.png');
    assert.equal(enqueued[0].dir, 'inbox');
});

test('BrowserController: Post-mutation refreshDirectoryAndTree uses single includeTree=1 request with zero redundant /api/tree calls', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.volumeValue = 's3';
    ctrl.pathValue = 'docs';
    ctrl.showTreeValue = true;
    ctrl.hasSidebarTarget = true;
    ctrl.treeCache = new Map([['s3', []]]);

    const fetchCalls = [];
    let treeFallbackCalls = 0;
    let sidebarRenderCalls = 0;
    ctrl.fetchDirectory = async (vol, dir, silent, serverRefresh, allowFallback, includeTree) => {
        fetchCalls.push({ vol, dir, silent, serverRefresh, allowFallback, includeTree });
        ctrl.lastFetchIncludedTree = Boolean(includeTree);
        return true;
    };
    ctrl.refreshFullTree = async () => { treeFallbackCalls += 1; };
    ctrl.renderSidebarTree = () => { sidebarRenderCalls += 1; };
    ctrl.syncActiveTreeNode = () => { };

    // 1. Sidebar visible: sends ONE fetchDirectory(..., includeTree=true) and renders tree with 0 refreshFullTree calls.
    await ctrl.refreshDirectoryAndTree({ allowFallback: true, syncActive: true });
    assert.equal(fetchCalls.length, 1);
    assert.deepEqual(fetchCalls[0], {
        vol: 's3',
        dir: 'docs',
        silent: false,
        serverRefresh: false,
        allowFallback: true,
        includeTree: true,
    });
    assert.equal(treeFallbackCalls, 0, 'Must NOT fire a second /api/tree request when includeTree returned inline tree');
    assert.equal(sidebarRenderCalls, 1, 'Must render sidebar tree from inline data.tree');

    // 2. Fallback when server omitted inline tree (e.g. 304 or legacy endpoint): falls back to refreshFullTree.
    ctrl.fetchDirectory = async () => {
        ctrl.lastFetchIncludedTree = false;
        return true;
    };
    await ctrl.refreshDirectoryAndTree({ serverRefresh: true });
    assert.equal(treeFallbackCalls, 1, 'Falls back to refreshFullTree when inline tree was omitted');

    // 3. Sidebar hidden: skips includeTree and evicts stale treeCache cleanly.
    ctrl.showTreeValue = false;
    let hiddenIncludeTree = null;
    ctrl.fetchDirectory = async (_v, _d, _s, _sr, _af, inc) => {
        hiddenIncludeTree = inc;
        ctrl.lastFetchIncludedTree = false;
        return true;
    };
    await ctrl.refreshDirectoryAndTree();
    assert.equal(hiddenIncludeTree, false, 'Must omit includeTree when sidebar tree is disabled');
    assert.equal(ctrl.treeCache.has('s3'), false, 'Must evict stale treeCache entry when sidebar tree is hidden');
});

test('BrowserController (Paket B): Inspector skips >2MB dimension probe, bulk upload controls render once, and prefetch deduplicates & aborts', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctrl = new BrowserController();
    ctrl.volumeValue = 'local';
    ctrl.pathValue = '';
    ctrl.profileValue = 'default';
    ctrl.localeValue = 'en';
    ctrl.inspectorModeValue = 'always';
    ctrl.capabilitiesValue = { download: true };
    ctrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    ctrl.i18nValue = { 'inspector.title': 'Details', 'inspector.dimensions': 'Dimensions', 'inspector.size': 'Size', 'inspector.type': 'Type', 'inspector.modified': 'Modified', 'inspector.path': 'Path' };
    ctrl.svgSanitizeCache = new Map();
    ctrl.dirCache = new Map();
    ctrl.dirMeta = new Map();
    ctrl.dirEtags = new Map();
    ctrl.treeCache = new Map([['local', []]]);
    ctrl.expandedFolders = new Set();
    ctrl.selectedMap = new Map();
    ctrl.history = [{ volume: 'local', path: '' }];
    ctrl.historyIndex = 0;
    ctrl.hasFooterStatusTarget = false;
    ctrl.hasInspectorTarget = true;
    ctrl.inspectorTarget = createFakeElement('aside');

    // 1. Inspector skips dimension probe on >2 MiB image (prevents 5-50MB RAW/4K original downloads)
    const probed = [];
    globalThis.Image = class LargeGuardImage {
        set src(v) {
            if (v) {
                probed.push(v);
            }
        }
    };
    const hugeImg = { kind: 'file', name: 'raw-4k.jpg', path: 'raw-4k.jpg', extension: 'jpg', isImage: true, url: '/uploads/raw-4k.jpg', thumbUrl: '/thumb/raw-4k.jpg', downloadUrl: '/dl/raw-4k.jpg', size: 8 * 1024 * 1024, lastModified: 1 };
    ctrl.dirCache.set(ctrl.cacheKey('local', ''), [hugeImg]);
    ctrl.selectedMap = new Map([['raw-4k.jpg', hugeImg]]);
    await ctrl.renderInspector();
    await new Promise((r) => setTimeout(r, 220));
    assert.equal(probed.length, 0, 'Inspector must skip full-original dimension probe for images > 2 MiB');
    assert.doesNotMatch(ctrl.inspectorTarget.innerHTML, /data-insp-dims/, 'Oversized image omits pending dimensions row');

    // 2. pauseAllUploads and cancelAllUploads execute O(1) renderUploadQueue calls across N jobs
    let queueRenders = 0;
    ctrl.renderUploadQueue = () => { queueRenders += 1; };
    ctrl.actionUrlValue = '';
    ctrl.uploadJobs = Array.from({ length: 5 }, (_, i) => ({
        id: `job_${i}`,
        file: { name: `f${i}.bin` },
        chunkIndex: 0,
        totalChunks: 4,
        status: 'queued',
        paused: false,
        cancelled: false,
        error: null,
        preFlightError: false,
    }));
    await ctrl.loadUploadEngine();
    ctrl.pauseAllUploads();
    assert.equal(queueRenders, 1, 'pauseAllUploads must render upload queue exactly once for 5 jobs');
    assert.equal(ctrl.uploadJobs.every((j) => j.paused), true);

    ctrl.cancelAllUploads();
    assert.equal(queueRenders, 2, 'cancelAllUploads must render upload queue exactly once for 5 jobs');
    assert.equal(ctrl.uploadJobs.length, 0);

    // 3. Hover prefetch deduplicates in-flight request with navigateTo(), saves ETag, and aborts on invalidateClientCaches()
    const origFetch = globalThis.fetch;
    let fetchCount = 0;
    let resolveFetch;
    const abortedSignals = [];
    globalThis.fetch = (_url, opts) => {
        fetchCount += 1;
        opts?.signal?.addEventListener?.('abort', () => abortedSignals.push(true));
        return new Promise((resolve) => {
            resolveFetch = () => resolve({
                ok: true,
                status: 200,
                headers: { get: (h) => (h.toLowerCase() === 'etag' ? 'W/"abc123"' : null) },
                json: async () => ({ ok: true, volume: 'local', path: 'docs', items: [], total: 0 }),
            });
        });
    };
    try {
        ctrl.listUrlValue = '/_liveux-file-manager/api/list';
        ctrl.renderBreadcrumbs = () => { };
        ctrl.updatePerfBadge = () => { };
        ctrl.applyClientView = () => { };
        ctrl.renderSidebarTree = () => { };
        ctrl.syncNavButtons = () => { };
        ctrl.syncTrashButton = () => { };
        ctrl.syncTrashToolbarState = () => { };
        ctrl.hideDropOverlay = () => { };
        ctrl.clearSelection = () => { };

        await ctrl.loadNavigationAsyncModule();
        const pPrefetch = ctrl.prefetchDirectory('local', 'docs');
        const pNav = ctrl.navigateTo('docs', 'local');
        resolveFetch();
        await Promise.all([pPrefetch, pNav]);
        assert.equal(fetchCount, 1, 'navigateTo must await in-flight hover prefetch instead of firing a duplicate fetch');
        assert.equal(ctrl.dirEtags.get(ctrl.cacheKey('local', 'docs')), 'W/"abc123"', 'Prefetch stores response ETag');

        // Start a second prefetch and invalidate client caches -> controller must be aborted cleanly
        ctrl.prefetchDirectory('local', 'other');
        ctrl.invalidateClientCaches();
        assert.equal(abortedSignals.length, 1, 'invalidateClientCaches must abort active hover prefetch controllers');
        assert.equal(ctrl._prefetchInFlight.size, 0);
    } finally {
        globalThis.fetch = origFetch;
    }
});

test('Paket 3 frontend runtime optimizations: diffed selection, view cache, modal fragment opener, delegated inspector & depth-parallel folder drop', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');

    // 1. BrowserController: filter/sort memoization + _cardDomByPath diffed syncSelectionUi + openModalFromFragment
    const ctrl = new BrowserController();
    ctrl.profileValue = 'default';
    ctrl.volumeValue = 'local';
    ctrl.volumeLabelValue = 'Local';
    ctrl.pathValue = '';
    ctrl.localeValue = 'en';
    ctrl.viewModeValue = 'grid';
    ctrl.activeFolderStyle = 'tile';
    ctrl.typeFilterValue = 'all';
    ctrl.sortByValue = 'name';
    ctrl.sortDirValue = 'asc';
    ctrl.pageValue = 1;
    ctrl.perPageValue = 2;
    ctrl.perPageOptionsValue = [2, 24];
    ctrl.thumbnailsEnabledValue = false;
    ctrl.lazyLoadValue = true;
    ctrl.thumbFitValue = 'contain';
    ctrl.capabilitiesValue = { foldersFirst: true, showFooter: true };
    ctrl.i18nValue = { 'ui.file_label': 'FILE', 'actions.more': 'More' };
    ctrl.iconSetValue = {};
    ctrl.dirCache = new Map();
    ctrl.dirMeta = new Map();
    ctrl.dirEtags = new Map();
    ctrl.selectedMap = new Map();
    ctrl.history = [{ volume: 'local', path: '' }];
    ctrl.historyIndex = 0;
    ctrl.hasContentAreaTarget = true;
    ctrl.contentAreaTarget = createFakeElement('div');
    ctrl.hasFooterStatusTarget = false;
    ctrl.hasInspectorTarget = false;
    ctrl.hasPagerGroupTarget = false;
    ctrl.hasPaginationBarTarget = false;
    ctrl.hasTotalCountTarget = false;
    ctrl.hasPerPageSelectTarget = false;
    ctrl.hasBulkBarTarget = false;
    ctrl.hasConfirmSelectionBtnTarget = false;
    ctrl.hasClipboardBarTarget = false;
    ctrl.hasBackBtnTarget = false;
    ctrl.hasForwardBtnTarget = false;
    ctrl.hasUpBtnTarget = false;
    ctrl._safeUrlCache = new Map();
    ctrl._formatBytesCache = new Map();

    const items = [
        { kind: 'file', name: 'b.txt', path: 'b.txt', size: 100, extension: 'txt', category: 'doc', lastModified: 1, isImage: false, url: '/b.txt', downloadUrl: '/dl/b.txt' },
        { kind: 'file', name: 'a.txt', path: 'a.txt', size: 200, extension: 'txt', category: 'doc', lastModified: 2, isImage: false, url: '/a.txt', downloadUrl: '/dl/a.txt' },
        { kind: 'file', name: 'c.txt', path: 'c.txt', size: 300, extension: 'txt', category: 'doc', lastModified: 3, isImage: false, url: '/c.txt', downloadUrl: '/dl/c.txt' },
    ];
    ctrl.dirCache.set(ctrl.cacheKey('local', ''), items);
    ctrl.applyClientView();
    const firstFilteredRef = ctrl._viewFilterCache?.filtered;
    assert.ok(Array.isArray(firstFilteredRef) && firstFilteredRef.length === 3);
    assert.deepEqual(ctrl.renderedPaths, ['a.txt', 'b.txt']);

    // Paginating reuses memoized filtered+sorted array without re-filtering/re-sorting
    ctrl.pageValue = 2;
    ctrl.applyClientView();
    assert.equal(ctrl._viewFilterCache?.filtered, firstFilteredRef, 'Pagination must reuse memoized filtered/sorted array');
    assert.deepEqual(ctrl.renderedPaths, ['c.txt']);

    // Diffed syncSelectionUi updates only changed card entries in _cardDomByPath
    const cardA = createFakeElement('div');
    cardA.dataset = { path: 'a.txt' };
    const cardB = createFakeElement('div');
    cardB.dataset = { path: 'b.txt' };
    ctrl._cardDomByPath = new Map([
        ['a.txt', { card: cardA, cb: { checked: false } }],
        ['b.txt', { card: cardB, cb: { checked: false } }],
    ]);
    ctrl._prevSelectedPaths = new Set();
    ctrl._prevCutPaths = new Set();
    ctrl.selectedMap.set('a.txt', { kind: 'file', path: 'a.txt', name: 'a.txt', url: '/a.txt' });
    ctrl.syncSelectionUi(true);
    assert.equal(cardA.classList.contains('is-selected'), true);
    assert.equal(cardB.classList.contains('is-selected'), false);
    ctrl.selectedMap.delete('a.txt');
    ctrl.selectedMap.set('b.txt', { kind: 'file', path: 'b.txt', name: 'b.txt', url: '/b.txt' });
    ctrl.syncSelectionUi(true);
    assert.equal(cardA.classList.contains('is-selected'), false);
    assert.equal(cardB.classList.contains('is-selected'), true);

    // openModalFromFragment works without throwing missing captureModalOpener()
    ctrl.hasModalBackdropTarget = true;
    ctrl.modalBackdropTarget = createFakeElement('div');
    ctrl.modalTitleTarget = createFakeElement('h3');
    ctrl.modalBodyTarget = createFakeElement('div');
    ctrl.modalBodyTarget.replaceChildren = () => { };
    const fakeFrag = { cloneNode: () => ({}) };
    ctrl.openModalFromFragment('Shortcuts', fakeFrag);
    assert.equal(ctrl.modalBackdropTarget.classList.contains('is-open'), true);

    // 2. DialogRuntime: hasUnsafeCssValue fast-path still blocks every obfuscated CSS attack while fast-passing safe tokens
    const dlgRuntimeMod = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
    assert.equal(dlgRuntimeMod.hasUnsafeCssValue(''), false);
    assert.equal(dlgRuntimeMod.hasUnsafeCssValue('none'), false);
    assert.equal(dlgRuntimeMod.hasUnsafeCssValue('currentColor'), false);
    assert.equal(dlgRuntimeMod.hasUnsafeCssValue('#2563eb'), false);
    assert.equal(dlgRuntimeMod.hasUnsafeCssValue('width: 100%; height: 24px; color: #0f172a;'), false);
    assert.equal(dlgRuntimeMod.hasUnsafeCssValue('background: url(https://evil.example/x.png)'), true);
    assert.equal(dlgRuntimeMod.hasUnsafeCssValue('background: j a v a s c r i p t : alert(1)'), true);
    assert.equal(dlgRuntimeMod.hasUnsafeCssValue('background: \\75 rl(https://evil.example/x)'), true);

    // 3. PickerController: delegated gallery reorder binds once per galleryGridTarget (not N*6 per render)
    const picker = new PickerController();
    picker.multipleValue = true;
    picker.variantValue = 'card';
    picker.previewValue = true;
    picker.returnTypeValue = 'url';
    picker.maxFilesValue = 0;
    picker.localeValue = 'en';
    picker.fileLabelValue = 'FILE';
    picker.buttonLabelValue = 'Add';
    picker.removeLabelValue = 'Remove';
    picker.movePrevLabelValue = 'Prev';
    picker.moveNextLabelValue = 'Next';
    picker.hasInputTarget = true;
    picker.inputTarget = { value: JSON.stringify(['/uploads/a.png', '/uploads/b.png']), disabled: false };
    picker.hasGalleryGridTarget = true;
    let gridListenerAdds = 0;
    const fakeGrid = createFakeElement('div');
    fakeGrid.addEventListener = () => { gridListenerAdds += 1; };
    fakeGrid.removeEventListener = () => { };
    picker.galleryGridTarget = fakeGrid;
    picker.hasCountLabelTarget = false;
    picker.hasDropzoneTarget = false;
    await picker.loadGalleryModule();
    picker.renderGallery();
    picker.renderGallery();
    picker.renderGallery();
    assert.equal(gridListenerAdds, 7, 'Delegated gallery reorder & click listeners must be attached once across repeated renders');

    // 4. Drag & Drop module: depth-level parallel folder creation creates parents before children
    const dragMod = await import(pathToFileURL(path.join(assetsDir, 'js/drag_drop_module.js')).href);
    const createdOrder = [];
    const ddCtrl = {
        isDisconnected: false,
        volumeValue: 'local',
        capabilitiesValue: { createFolder: true },
        i18nValue: {},
        t: (k) => k,
        showStatus: () => { },
        invalidateClientCaches: () => { },
        refreshDirectoryAndTree: async () => { },
        enqueueFiles: async () => { },
        callActionJson: async (_action, payload) => {
            createdOrder.push(`${payload.parentPath ? `${payload.parentPath}/` : ''}${payload.name}`);
            return { ok: true, path: payload.parentPath ? `${payload.parentPath}/${payload.name}` : payload.name };
        },
    };
    const mkDir = (name, children) => ({
        name,
        isFile: false,
        isDirectory: true,
        createReader: () => {
            let read = false;
            return {
                readEntries: (cb) => {
                    if (read) { cb([]); return; }
                    read = true;
                    cb(children);
                },
            };
        },
    });
    const rootTree = mkDir('root', [
        mkDir('subA', [mkDir('leaf1', [])]),
        mkDir('subB', [mkDir('leaf2', [])]),
    ]);
    await dragMod.handleDataTransferSnapshot(ddCtrl, { entries: [rootTree], files: [] }, '', 'local');
    assert.equal(createdOrder[0], 'root');
    assert.deepEqual(createdOrder.slice(1, 3).sort(), ['root/subA', 'root/subB']);
    assert.deepEqual(createdOrder.slice(3).sort(), ['root/subA/leaf1', 'root/subB/leaf2']);
});

test('Paket 4 optimizations: lazy ui_icons_module registration & deduplicated editor adapters', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const uiIconsMod = await import(pathToFileURL(path.join(assetsDir, 'js/ui_icons_module.js')).href);
    const ctrl = new BrowserController();
    ctrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };

    // Core inline fallback works synchronously before ui_icons_module is registered
    const fsSvg = ctrl.uiIcon('fullscreen', 16);
    assert.match(fsSvg, /<svg\b[^>]*width="16"[^>]*height="16"/);

    // Registering lazy ui_icons_module populates non-critical fallback icons cleanly
    ctrl.registerUiIconFallbacks(uiIconsMod.UI_ICON_FALLBACK_PATHS);
    for (const iconKey of ['preview', 'edit_image', 'share', 'move', 'trash', 'copy', 'cut', 'rename']) {
        const svg = ctrl.uiIcon(iconKey, 15);
        assert.match(svg, /<svg\b[^>]*width="15"[^>]*height="15"/, `Expected fallback SVG for ${iconKey}`);
        assert.match(svg, /<(path|rect|circle|line|polygon|polyline)\b/, `Expected vector primitive for ${iconKey}`);
        assert.doesNotMatch(svg, /<script|onload/i);
    }

    // Deduplicated adapters import shared _url_guard.js instead of duplicating guard implementations
    for (const adapterFile of ['ckeditor5_adapter.js', 'tinymce_adapter.js', 'tiptap_adapter.js']) {
        const src = fs.readFileSync(path.join(assetsDir, 'js/integrations', adapterFile), 'utf8');
        assert.match(src, /from\s+['"]\.\/_url_guard\.js['"]/, `${adapterFile} must import shared _url_guard.js`);
        assert.ok(src.length < 4000, `${adapterFile} should remain lean after deduplication`);
    }
});

test('Paket C optimizations: event delegation, incremental tree toggle, 0ms dialog shell reuse, in-place gallery reorder, compact recursive search & cleanup', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');

    // 1. Delegated card/list/tree HTML omits repeated Stimulus data-action strings
    const ctrl = new BrowserController();
    ctrl.volumeValue = 'local';
    ctrl.pathValue = '';
    ctrl.activeFolderStyle = 'tile';
    ctrl.capabilitiesValue = { allowDragMove: true, allowContextMenu: true, showSort: true };
    ctrl.i18nValue = { 'actions.more': 'More', 'ui.file_label': 'FILE', 'empty.folder_label': 'Folder' };
    ctrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    ctrl.expandedFolders = new Set();
    ctrl.selectedMap = new Map();
    const cardHtml = ctrl.renderGridItem({ kind: 'file', name: 'a.jpg', path: 'a.jpg', extension: 'jpg', isImage: true, url: '/uploads/a.jpg', thumbUrl: '/thumb/a.jpg', size: 1234 }, false, 0);
    const listHtml = ctrl.renderListItem({ kind: 'folder', name: 'docs', path: 'docs' }, false, 0);
    const treeHtml = ctrl.buildTreeUl('', new Map([['', [{ name: 'docs', path: 'docs', parent: '' }]], ['docs', [{ name: 'sub', path: 'docs/sub', parent: 'docs' }]]]), true);
    assert.doesNotMatch(cardHtml, /data-action="/, 'Grid cards must rely on delegated contentArea listeners instead of per-card data-action');
    assert.doesNotMatch(listHtml, /data-action="/, 'List rows must rely on delegated contentArea listeners instead of per-row data-action');
    assert.doesNotMatch(treeHtml, /data-action="/, 'Tree nodes & chevrons must rely on delegated tree listeners instead of per-row data-action');

    // 2. Incremental toggleTreeBranch patches only the clicked <li> without full sidebar rebuild
    ctrl.treeCache = new Map([['local', [
        { name: 'docs', path: 'docs', parent: '' },
        { name: 'sub', path: 'docs/sub', parent: 'docs' },
    ]]]);
    let fullRenderCalls = 0;
    ctrl.renderSidebarTree = () => { fullRenderCalls += 1; };
    const insertedHtml = [];
    const fakeLi = {
        children: [],
        insertAdjacentHTML: (_pos, html) => { insertedHtml.push(html); },
    };
    const fakeChevron = {
        dataset: { folderPath: 'docs' },
        attrs: {},
        textContent: '▸',
        setAttribute(k, v) { this.attrs[k] = v; },
        closest(sel) { return sel === 'li' ? fakeLi : null; },
    };
    ctrl.toggleTreeBranch({ currentTarget: fakeChevron, stopPropagation() { } });
    assert.equal(fullRenderCalls, 0, 'Incremental toggleTreeBranch must not rebuild full sidebar tree');
    assert.equal(fakeChevron.attrs['aria-expanded'], 'true');
    assert.equal(fakeChevron.textContent, '▾');
    assert.equal(insertedHtml.length, 1);
    assert.match(insertedHtml[0], /docs\/sub/);

    // 3. DialogController reuses mounted innerBrowser shell in 0ms across different volume/path
    const d = new DialogController();
    d.hasDialogTarget = true;
    d.hasBodyTarget = true;
    d.dialogTarget = {
        open: false,
        showModal() { this.open = true; },
        close() { this.open = false; },
        setAttribute() { },
        removeAttribute() { },
        getAttribute() { return ''; },
        focus() { },
    };
    const dispatched = [];
    const mountedInner = {
        dataset: { fmHydrated: '1' },
        getAttribute() { return ''; },
        dispatchEvent(evt) { dispatched.push(evt.detail); return true; },
    };
    d.bodyTarget = {
        querySelector(sel) {
            return sel.includes('liveux--file-manager-bundle--browser') ? mountedInner : null;
        },
        replaceChildren() { },
    };
    d.frameUrlValue = '/_liveux-file-manager/dialog';
    d.profileValue = 'default';
    d.loadedKey = 'default|volA|dir1|modal|0||||all';
    d.loadedShellKey = 'default|||';
    d.isDisconnected = false;
    let dialogFetches = 0;
    globalThis.fetch = async () => { dialogFetches += 1; throw new Error('Should not fetch when shell matches'); };
    await d.handleGlobalOpen({ detail: { profile: 'default', volume: 'volB', path: 'dir2', multiple: true, mode: 'offcanvas', resolve: () => { } } });
    assert.equal(dialogFetches, 0, 'Mounted shell with matching profile/iconSet/locale/theme must reuse in 0ms without HTTP fetch');
    assert.equal(dispatched.length, 1);
    assert.equal(dispatched[0].volume, 'volB');
    assert.equal(dispatched[0].path, 'dir2');
    assert.equal(dispatched[0].multiple, true);
    assert.equal(dispatched[0].mode, 'offcanvas');

    // 4. PickerController prefers /thumb WebP when thumbUrlValue is configured & reorders in-place
    const p = new PickerController();
    p.profileValue = 'default';
    p.volumeValue = 'public';
    p.previewUrlPrefixValue = '/uploads';
    p.thumbUrlValue = '/_liveux-file-manager/thumb';
    assert.match(p.previewSrc('/uploads/products/hero.jpg'), /^\/_liveux-file-manager\/thumb\?.*path=products%2Fhero\.jpg/);
    assert.match(p.previewSrc('products/hero.jpg'), /^\/_liveux-file-manager\/thumb\?.*path=products%2Fhero\.jpg/);

    p.multipleValue = true;
    p.hasInputTarget = true;
    p.inputTarget = createFakeElement('input');
    p.inputTarget.value = JSON.stringify(['/uploads/a.jpg', '/uploads/b.jpg']);
    p.hasGalleryGridTarget = true;
    let insertBeforeCalls = 0;
    let innerHtmlSyncCalls = 0;
    const node0 = { dataset: { reorderIndex: '0' }, nextSibling: null, querySelectorAll: () => [] };
    const node1 = { dataset: { reorderIndex: '1' }, nextSibling: null, querySelectorAll: () => [] };
    node0.nextSibling = node1;
    let orderedNodes = [node0, node1];
    p.galleryGridTarget = {
        dataset: {},
        querySelectorAll: () => orderedNodes,
        insertBefore(moved, ref) {
            insertBeforeCalls += 1;
            orderedNodes = ref === null ? [node1, node0] : [moved, ...orderedNodes.filter((n) => n !== moved)];
        },
        querySelector: () => orderedNodes[1],
    };
    p.syncView = () => { innerHtmlSyncCalls += 1; };
    p.dispatchChanged = () => { };
    await p.loadGalleryModule();
    p.reorderGalleryItem(0, 1, false);
    assert.equal(insertBeforeCalls, 1, 'In-place reorder must move existing DOM nodes via insertBefore');
    assert.equal(innerHtmlSyncCalls, 0, 'In-place reorder must skip full innerHTML gallery rebuild');
    assert.deepEqual(JSON.parse(p.inputTarget.value), ['/uploads/b.jpg', '/uploads/a.jpg']);

    // 5. fetchRecursiveSearch uses compact=1 and caches repeat queries
    const sc = new BrowserController();
    sc.listUrlValue = '/api/list';
    sc.profileValue = 'default';
    sc.volumeValue = 'local';
    sc.pathValue = '';
    sc.typeFilterValue = 'all';
    sc.localeValue = 'en';
    sc.rawSearchQuery = 'hero';
    sc.searchQuery = 'hero';
    sc.recursiveSearch = true;
    sc._recursiveSearchCache = new Map();
    sc.setLoading = () => { };
    sc.updatePerfBadge = () => { };
    sc.applyClientView = () => { };
    const searchUrls = [];
    globalThis.fetch = async (url) => {
        searchUrls.push(String(url));
        return {
            ok: true,
            json: async () => ({
                ok: true,
                fromCache: false,
                durationMs: 4,
                urlBases: { download: '/fm/download', thumb: '/fm/thumb' },
                items: [{ kind: 'file', name: 'hero.jpg', path: 'hero.jpg', size: 512, isImage: true, lastModified: 10 }],
            }),
        };
    };
    await sc.fetchRecursiveSearch();
    await sc.fetchRecursiveSearch();
    assert.equal(searchUrls.length, 1, 'Repeat recursive search query must be served from client LRU cache');
    assert.match(searchUrls[0], /[?&]compact=1\b/, 'Recursive search must request compact=1 wire format');
    assert.ok(sc.recursiveItems[0].thumbUrl.startsWith('/fm/thumb?'));

    // 6. disconnect() executes registered cleanup callbacks (upload queue & inspector delegation)
    let cleanedUp = 0;
    ctrl._registerDisconnectCleanup('test-mod', () => { cleanedUp += 1; });
    ctrl.element = createFakeElement('div');
    ctrl.disconnect();
    assert.equal(cleanedUp, 1, 'disconnect() must run all registered module cleanup hooks');
});

test('Paket D optimizations: shared security modules, lazy CRUD/About/Shortcuts/badges modules, and non-overlapping browser.css', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const urlGuardMod = await import(pathToFileURL(path.join(assetsDir, 'js/url_guard_module.js')).href);
    const cssSanMod = await import(pathToFileURL(path.join(assetsDir, 'js/css_sanitizer_module.js')).href);
    const badgesMod = await import(pathToFileURL(path.join(assetsDir, 'js/folder_badges_module.js')).href);

    // 1. Shared URL & CSS sanitizer modules preserve fail-closed guarantees
    assert.equal(urlGuardMod.isSafeHttpOrPathUrl('/uploads/photo.webp'), true);
    assert.equal(urlGuardMod.isSafeHttpOrPathUrl('/uploads/../.env'), false);
    assert.equal(urlGuardMod.isSafeHttpOrPathUrl('javascript:alert(1)'), false);
    assert.equal(cssSanMod.hasUnsafeCssValue('#2563eb'), false);
    assert.equal(cssSanMod.hasUnsafeCssValue('url(https://evil.example/a.png)'), true);

    // 2. Lazy CRUD/About/Shortcuts module renders About (with GitHub link) & Shortcuts without eager SSR <template>
    const ctrl = new BrowserController();
    ctrl.profileValue = 'default';
    ctrl.localeValue = 'en';
    ctrl.bundleVersionValue = '0.2.0';
    ctrl.capabilitiesValue = { createFolder: true, upload: true, showSettingsButton: true, trashEnabled: true };
    ctrl.i18nValue = {
        'settings.about': 'About',
        'shortcuts.title': 'Keyboard Shortcuts',
        'shortcuts.group_files': 'Files',
        'shortcuts.group_navigation': 'Navigation',
        'shortcuts.group_selection': 'Selection',
        'shortcuts.group_view': 'View',
        'shortcuts.new_folder': 'New Folder',
        'modals.about_tagline': 'Modern Symfony File Manager',
        'modals.about_developer': 'Developer',
        'modals.about_role': 'Creator',
        'modals.about_license': 'MIT License',
        'actions.ok': 'OK',
    };
    ctrl.hasShortcutsTemplateTarget = false;
    ctrl.hasAboutTemplateTarget = false;
    ctrl.hasModalBackdropTarget = true;
    ctrl.modalBackdropTarget = createFakeElement('div');
    ctrl.modalTitleTarget = createFakeElement('h6');
    ctrl.modalBodyTarget = createFakeElement('div');
    ctrl.closeSettingsPopover = () => { };
    await ctrl.openAbout();
    assert.match(ctrl.modalBodyTarget.innerHTML, /https:\/\/github\.com\/LiveUX\/file-manager-bundle/, 'Lazy About modal must preserve GitHub repository link');
    assert.match(ctrl.modalBodyTarget.innerHTML, /v0\.2\.0/);
    await ctrl.openShortcutsModal();
    assert.match(ctrl.modalBodyTarget.innerHTML, /liveux-fm-shortcuts-grid/);

    // 3. Lazy folder badges module renders all 14 built-in badges
    assert.equal(Object.keys(badgesMod.BUILTIN_FOLDER_BADGE_PATHS).length, 14);
    ctrl.registerFolderBadgeFallbacks(badgesMod.BUILTIN_FOLDER_BADGE_PATHS);
    ctrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    const badgedFolderHtml = ctrl.renderFolderSvg(24, '#2563eb', false, 'star');
    assert.match(badgedFolderHtml, /liveux-fm-folder-badge/, 'Lazy-registered built-in folder badge must render even when SSR badges map is empty');

    // 4. Shared assets i18n cache isolates capability-filtered profiles
    globalThis.window = {};
    ctrl.profileValue = 'readonly';
    ctrl.localeValue = 'tr';
    ctrl.iconSetNameValue = 'classic';
    ctrl.i18nValue = { 'actions.open': 'Aç' };
    ctrl.syncSharedAssetCache();
    assert.ok(globalThis.window.__liveuxFmSharedAssets.i18n['readonly|tr'], 'Shared i18n cache must be scoped by profile|locale');

    // 5. Non-overlapping dist/styles/browser.css excludes dialog-only and picker-only rules
    const browserCssDist = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    assert.ok(browserCssDist.length > 10000, 'dist/styles/browser.css must be built');
    assert.doesNotMatch(browserCssDist, /\.liveux-fm-picker-reorder-bar\b/, 'browser.css must exclude picker-only reorder styles');
    assert.doesNotMatch(browserCssDist, /dialog\.liveux-fm-dialog::backdrop/, 'browser.css must exclude dialog-host styles');
});

test('Performance Round 2 (Paket 1-4): memoized JSON getters, compact dir/publicPrefix expansion, lazy dialog & shell containment', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const ctrl = new BrowserController();

    // 1. Memoized JSON value getter parses raw DOM attribute only once until attribute changes
    let rawCaps = JSON.stringify({ upload: true, showFolderItemCount: true });
    ctrl.element = {
        getAttribute: (name) => (name === 'data-liveux--file-manager-bundle--browser-capabilities-value' ? rawCaps : null),
    };
    const c1 = ctrl.getCapabilities();
    const c2 = ctrl.getCapabilities();
    assert.strictEqual(c1, c2, 'getCapabilities() must return memoized reference while raw attribute is unchanged');
    assert.equal(c1.upload, true);
    rawCaps = JSON.stringify({ upload: false, showFolderItemCount: false });
    const c3 = ctrl.getCapabilities();
    assert.notStrictEqual(c3, c1, 'getCapabilities() must invalidate automatically when DOM attribute changes');
    assert.equal(c3.upload, false);

    // 2. expandCompactItems reconstructs omitted path from urlBases.dir and public URL from urlBases.publicPrefix
    ctrl.profileValue = 'default';
    ctrl.volumeValue = 'public';
    const expanded = ctrl.expandCompactItems(
        [
            { kind: 'folder', name: 'sub', lastModified: 10 },
            { kind: 'file', name: 'hero photo.jpg', size: 1024, extension: 'jpg', category: 'image', lastModified: 42, isImage: true },
        ],
        { download: '/fm/download', thumb: '/fm/thumb', dir: '2026/summer', publicPrefix: '/uploads' },
        'public',
    );
    assert.equal(expanded[0].path, '2026/summer/sub');
    assert.equal(expanded[1].path, '2026/summer/hero photo.jpg');
    assert.equal(expanded[1].url, '/uploads/2026/summer/hero%20photo.jpg');
    assert.match(expanded[1].thumbUrl, /\/fm\/thumb\?.*hero%20photo\.jpg/);

    // 3. dialog controller closes open <dialog> before clearing scroll-lock on disconnect()
    const dlg = new DialogController();
    let closedCalled = false;
    dlg.hasDialogTarget = true;
    dlg.dialogTarget = { open: true, close: () => { closedCalled = true; dlg.dialogTarget.open = false; } };
    dlg.element = { removeEventListener: () => { } };
    dlg.syncScrollLock = () => {
        assert.equal(closedCalled, true, 'dialogTarget.close() must run before syncScrollLock(false)');
    };
    globalThis.window = { removeEventListener: () => { } };
    dlg.disconnect();
    assert.equal(closedCalled, true);

    // 4. package.json sets dialog fetch=lazy and core.css omits contain: layout style on .liveux-fm-shell
    const pkgJson = JSON.parse(fs.readFileSync(path.join(assetsDir, 'package.json'), 'utf8'));
    assert.equal(pkgJson.symfony.controllers.dialog.fetch, 'lazy', 'dialog controller must be lazy to avoid site-wide render-blocking CSS');
    const coreCss = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    const shellBlock = coreCss.match(/\.liveux-fm-shell\s*\{[^}]*\}/)?.[0] || '';
    assert.doesNotMatch(shellBlock, /contain\s*:/, '.liveux-fm-shell must not apply contain: layout style (traps position: fixed overlays)');
    const treeRowBlock = coreCss.match(/\.liveux-fm-tree-row\s*\{[^}]*\}/)?.[0] || '';
    assert.match(treeRowBlock, /contain:\s*layout style;/, '.liveux-fm-tree-row must use contain: layout style (not content-visibility: auto which clips horizontal scroll)');
    assert.match(coreCss, /:where\(\.liveux-fm-root,\s*\.liveux-fm-picker,\s*dialog\.liveux-fm-dialog\)\s*\[hidden\]\s*\{[^}]*display:\s*none\s*!important/, 'core.css must enforce display:none !important on [hidden]');
});

test('Performance Round 3 (Paket 1-4): caps.trashEnabled, picker.css pruning, dialog-ready wait & saveFileMetadata item.meta patch', async () => {
    const browserTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/components/Browser.html.twig'), 'utf8');
    assert.match(browserTwig, /caps\.trashEnabled/, 'Browser.html.twig must gate trash-url-value on caps.trashEnabled');
    assert.doesNotMatch(browserTwig, /caps\.trash\|/, 'Browser.html.twig must never reference typo caps.trash');

    const unstyledCssDist = fs.readFileSync(path.join(assetsDir, 'dist/styles/themes/unstyled.css'), 'utf8');
    assert.match(unstyledCssDist, /\[data-liveux-theme=unstyled\]\s*\.liveux-fm-sidebar/, 'themes/unstyled.css must retain mobile unstyled sidebar background');

    const pickerCssDist = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');
    assert.doesNotMatch(pickerCssDist, /\.liveux-fm-root\b/, 'dist/styles/picker.css must strip browser-only .liveux-fm-root rules');

    // file_manager_api.js waits for lazy liveux:file-manager:dialog-ready when DialogHost element exists
    const apiMod = await import(pathToFileURL(path.join(assetsDir, 'js/file_manager_api.js')).href);
    const prevWin = globalThis.window;
    const prevDoc = globalThis.document;
    try {
        const winListeners = new Map();
        globalThis.document = {
            querySelector: (sel) => (sel.includes('liveux--file-manager-bundle--dialog') ? {} : null),
        };
        globalThis.window = {
            addEventListener: (type, fn) => {
                if (!winListeners.has(type)) { winListeners.set(type, []); }
                winListeners.get(type).push(fn);
            },
            removeEventListener: (type, fn) => {
                const list = winListeners.get(type);
                if (list) { winListeners.set(type, list.filter((f) => f !== fn)); }
            },
            dispatchEvent: (ev) => {
                const list = winListeners.get(ev.type) || [];
                list.slice().forEach((fn) => fn(ev));
                return !ev.defaultPrevented;
            },
        };
        const pendingOpen = apiMod.openFileManager({ profile: 'default' });
        let receivedOpen = false;
        globalThis.window.addEventListener('liveux:file-manager:open', (ev) => {
            ev.preventDefault();
            receivedOpen = true;
            ev.detail.resolve([{ path: 'lazy.jpg' }]);
        });
        globalThis.window.dispatchEvent(new CustomEvent('liveux:file-manager:dialog-ready'));
        const picked = await pendingOpen;
        assert.equal(receivedOpen, true, 'openFileManager must retry dispatch once lazy DialogController fires dialog-ready');
        assert.equal(picked[0]?.path, 'lazy.jpg');
    } finally {
        globalThis.window = prevWin;
        globalThis.document = prevDoc;
    }

    // saveFileMetadata patches item.meta (not top-level item.alt) and clears _itemSearchCache
    const secMod = await import(pathToFileURL(path.join(assetsDir, 'js/secondary_modals_module.js')).href);
    const fakeItem = { path: 'photos/hero.jpg', name: 'hero.jpg', meta: { alt: 'Old Alt' } };
    let submitCb = null;
    const modalBody = {
        querySelector: (sel) => {
            if (sel === '[data-fm-file-meta-form]') {
                return { addEventListener: (ev, fn) => { if (ev === 'submit') { submitCb = fn; } } };
            }
            return null;
        },
        querySelectorAll: () => [],
    };
    const searchCache = new WeakMap();
    searchCache.set(fakeItem, 'old alt');
    let savedActionPayload = null;
    const fakeCtrl = {
        volumeValue: 'local',
        modalBodyTarget: modalBody,
        _itemSearchCache: searchCache,
        t: (k) => k,
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        getCapabilities: () => ({ aiEnrich: false }),
        resolveInlineImageUrl: () => '',
        openModal: () => { },
        closeModal: () => { },
        callAction: async (_a, payload) => { savedActionPayload = payload; return true; },
        invalidateScope: () => { },
        applyClientView: () => { },
    };
    const prevFormData = globalThis.FormData;
    try {
        globalThis.FormData = class {
            get(k) {
                return { alt: 'New Alt', title: 'New Title', caption: '', tags: 'tag1, tag2' }[k] ?? '';
            }
        };
        secMod.openFileMetadataModal(fakeCtrl, fakeItem);
        assert.equal(typeof submitCb, 'function');
        await submitCb({ preventDefault() { } });
        assert.equal(savedActionPayload?.alt, 'New Alt');
        assert.equal(fakeItem.meta?.alt, 'New Alt', 'saveFileMetadata must patch item.meta.alt');
        assert.deepEqual(fakeItem.meta?.tags, ['tag1', 'tag2'], 'saveFileMetadata must patch item.meta.tags');
        assert.equal(fakeItem.alt, undefined, 'saveFileMetadata must not write stale top-level item.alt');
        assert.equal(searchCache.has(fakeItem), false, 'saveFileMetadata must invalidate _itemSearchCache entry');
    } finally {
        globalThis.FormData = prevFormData;
    }
});

test('Performance Round 4 (Paket 1-4): CSS comment-safe pruning, CSS sentinel skip, passive DialogHost promotion, LCP thumb count & compact hydration', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');

    // 1. Built dist CSS splits preserve picker framework-armor/BiDi/reduced-motion/SVG & prune cross-entry dead rules
    const coreCssDist = fs.readFileSync(path.join(assetsDir, 'dist/styles/core.css'), 'utf8');
    const browserCssDist = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const dialogCssDist = fs.readFileSync(path.join(assetsDir, 'dist/styles/dialog.css'), 'utf8');
    const pickerCssDist = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');

    assert.match(coreCssDist, /--liveux-fm-browser-css:\s*1/, 'core.css must declare --liveux-fm-browser-css sentinel');
    assert.match(browserCssDist, /--liveux-fm-browser-css:\s*1/, 'browser.css must declare --liveux-fm-browser-css sentinel');
    assert.doesNotMatch(dialogCssDist, /--liveux-fm-browser-css/, 'dialog.css must not declare browser CSS sentinel');
    assert.doesNotMatch(pickerCssDist, /--liveux-fm-browser-css/, 'picker.css must not declare browser CSS sentinel');

    assert.match(pickerCssDist, /input\.liveux-fm-input/, 'picker.css must retain Tailwind/Bootstrap framework-armor input rules');
    assert.match(pickerCssDist, /\.liveux-fm-picker\s+svg/, 'picker.css must retain .liveux-fm-picker svg sizing');
    assert.match(pickerCssDist, /unicode-bidi:\s*isolate/, 'picker.css must retain BiDi isolate rule');
    assert.match(pickerCssDist, /prefers-reduced-motion/, 'picker.css must retain prefers-reduced-motion rule');
    assert.match(pickerCssDist, /:where\(\.liveux-fm-picker\)/, 'picker.css must retain zero-specificity :where(.liveux-fm-picker)');
    assert.match(pickerCssDist, /\.liveux-fm-badge/, 'picker.css must retain .liveux-fm-badge used by picker_controller.js');
    assert.doesNotMatch(pickerCssDist, /\.liveux-fm-modal-backdrop/, 'picker.css must omit browser-only modal rules');
    assert.doesNotMatch(browserCssDist, /\.liveux-fm-picker-/, 'browser.css must omit picker-only rules');
    assert.doesNotMatch(dialogCssDist, /\.liveux-fm-sidebar\b/, 'dialog.css must omit browser-only sidebar/chrome rules');

    // 2. DialogController detects --liveux-fm-browser-css sentinel and skips redundant browser.css prewarm
    const dlg = new DialogController();
    const prevWin = globalThis.window;
    const prevDoc = globalThis.document;
    try {
        globalThis.document = {
            documentElement: {},
            querySelector: () => null,
            querySelectorAll: () => [],
        };
        globalThis.window = {
            getComputedStyle: () => ({
                getPropertyValue: (prop) => (prop === '--liveux-fm-browser-css' ? '1' : ''),
            }),
        };
        assert.equal(dlg.isBrowserCssLoaded(), true, 'DialogController must detect --liveux-fm-browser-css sentinel');
    } finally {
        globalThis.window = prevWin;
        globalThis.document = prevDoc;
    }

    // 3. file_manager_api.js promotes passive [data-liveux-fm-dialog-host] on openFileManager() & supersedes prior waiter
    const apiMod = await import(pathToFileURL(path.join(assetsDir, 'js/file_manager_api.js')).href);
    try {
        const winListeners = new Map();
        const passiveHost = {
            attrs: { 'data-liveux-fm-dialog-host': '1' },
            getAttribute(k) { return this.attrs[k] ?? null; },
            setAttribute(k, v) { this.attrs[k] = String(v); },
        };
        globalThis.document = {
            querySelector: (sel) => {
                if (sel.includes('data-liveux-fm-dialog-host')) {
                    return passiveHost;
                }
                if (sel.includes('liveux--file-manager-bundle--dialog')) {
                    return passiveHost.attrs['data-controller']?.includes('liveux--file-manager-bundle--dialog') ? passiveHost : null;
                }
                return null;
            },
        };
        globalThis.window = {
            addEventListener: (type, fn) => {
                if (!winListeners.has(type)) { winListeners.set(type, []); }
                winListeners.get(type).push(fn);
            },
            removeEventListener: (type, fn) => {
                const list = winListeners.get(type);
                if (list) { winListeners.set(type, list.filter((f) => f !== fn)); }
            },
            dispatchEvent: (ev) => {
                const list = winListeners.get(ev.type) || [];
                list.slice().forEach((fn) => fn(ev));
                return !ev.defaultPrevented;
            },
        };

        const p1 = apiMod.openFileManager({ profile: 'default' });
        assert.match(passiveHost.attrs['data-controller'] || '', /liveux--file-manager-bundle--dialog/, 'Passive DialogHost must be promoted on first open');
        const p2 = apiMod.openFileManager({ profile: 'default' });
        const r1 = await p1;
        assert.deepEqual(r1, [], 'Superseded concurrent openFileManager waiter must resolve empty selection');

        globalThis.window.addEventListener('liveux:file-manager:open', (ev) => {
            ev.preventDefault();
            ev.detail.resolve([{ path: 'promoted.png' }]);
        });
        globalThis.window.dispatchEvent(new CustomEvent('liveux:file-manager:dialog-ready'));
        const r2 = await p2;
        assert.equal(r2?.[0]?.path, 'promoted.png');
    } finally {
        globalThis.window = prevWin;
        globalThis.document = prevDoc;
    }

    // 4. Compact item hydration derives omitted extension/isImage + prototype sizeFormatted updates on locale change + tree reconstructs omitted name/parent
    const ctrl = new BrowserController();
    ctrl.localeValue = 'en';
    ctrl.i18nValue = { 'units.kb': 'KB' };
    const expanded = ctrl.expandCompactItems(
        [{ kind: 'file', name: 'banner.webp', size: 2048, category: 'image', lastModified: 100 }],
        { download: '/dl', thumb: '/th', dir: 'hero', publicPrefix: '/uploads' },
        'public',
    );
    assert.equal(expanded[0].extension, 'webp', 'expandCompactItems must derive omitted extension from name');
    assert.equal(expanded[0].isImage, true, 'expandCompactItems must derive omitted isImage from category');
    const enSize = expanded[0].sizeFormatted;
    assert.match(enSize, /KB/);
    ctrl.localeValue = 'tr';
    ctrl.i18nValue = { 'units.kb': 'KB' };
    ctrl._formatBytesCache = new Map();
    const trSize = expanded[0].sizeFormatted;
    assert.match(trSize, /KB/);

    const normTree = ctrl.normalizeTreeFolders([{ path: 'docs/2026/invoices', color: '#2563eb' }]);
    assert.equal(normTree[0].name, 'invoices', 'normalizeTreeFolders must derive omitted name from path');
    assert.equal(normTree[0].parent, 'docs/2026', 'normalizeTreeFolders must derive omitted parent from path');

    // 5. LCP thumbnail priority counts actual <img> elements (not preceding folders)
    ctrl.thumbnailsEnabledValue = true;
    ctrl.lazyLoadValue = true;
    ctrl.thumbFitValue = 'cover';
    ctrl.volumeValue = 'public';
    ctrl.capabilitiesValue = {};
    ctrl.selectedMap = new Map();
    ctrl._renderCtx = {
        allowDrag: false,
        allowCtx: false,
        moreBtn: '',
        moreRowBtn: '',
        safeVol: 'public',
        folderLabelHtml: 'Folder',
        fileFallbackLabel: 'FILE',
        safeThumbFit: 'cover',
        thumbRenderCount: 0,
    };
    const imgHtml = ctrl.renderGridItem(
        { kind: 'file', path: 'p1.jpg', name: 'p1.jpg', extension: 'jpg', isImage: true, thumbUrl: '/th?p=p1.jpg', url: '/u/p1.jpg', size: 100 },
        false,
        15,
    );
    assert.match(imgHtml, /loading="eager"\s+fetchpriority="high"/, 'First rendered <img> thumbnail must stay eager/high even when preceded by >= 8 folders');
    assert.equal(ctrl._renderCtx.thumbRenderCount, 1);

    // 6. onKeydown does not preventDefault Escape when no inner overlay/selection is active (native <dialog> cancel preserved)
    ctrl.keyboardShortcutsValue = true;
    ctrl.isFileManagerActive = () => true;
    ctrl.hasContextMenuTarget = false;
    ctrl.hasLightboxTarget = false;
    ctrl.hasModalBackdropTarget = false;
    ctrl.hasSettingsPopoverTarget = false;
    ctrl.hasSidebarTarget = false;
    ctrl.selectedMap = new Map();
    let escDefaultPrevented = false;
    ctrl.loadKeyboardModule = async () => { throw new Error('Should not load keyboard_module for passive Escape'); };
    await ctrl.onKeydown({ key: 'Escape', preventDefault: () => { escDefaultPrevented = true; } });
    assert.equal(escDefaultPrevented, false, 'Escape with no inner overlay/selection must bubble to native <dialog>');
});

test('Performance Round 5 (Paket 1-4): context menu icons, includeTree cache preservation, sorted lazy tree toggle, Trash pager reset, RFC 3986 compact URLs, URL guard ASCII fast-path & clean CSS slices', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const ctxMod = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);
    const urlGuardMod = await import(pathToFileURL(path.join(assetsDir, 'js/url_guard_module.js')).href);

    // 1. First file right-click via showContextMenuForElement registers fallback icons (no blank <svg></svg>)
    const ctrl = new BrowserController();
    ctrl.profileValue = 'default';
    ctrl.volumeValue = 'public';
    ctrl.pathValue = '';
    ctrl.localeValue = 'en';
    ctrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    ctrl.capabilitiesValue = {
        allowContextMenu: true,
        rename: true,
        move: true,
        copy: true,
        delete: true,
        download: true,
    };
    ctrl.i18nValue = {
        'actions.preview': 'Preview',
        'actions.download': 'Download',
        'actions.rename': 'Rename',
        'actions.move': 'Move',
        'actions.copy': 'Copy',
        'actions.cut': 'Cut',
        'actions.delete': 'Delete',
        'actions.back': 'Back',
        'actions.forward': 'Forward',
        'actions.up': 'Up',
        'actions.refresh': 'Refresh',
    };
    const fileItem = { kind: 'file', name: 'hero.png', path: 'hero.png', extension: 'png', isImage: true, url: '/uploads/hero.png', downloadUrl: '/dl/hero.png', size: 123 };
    ctrl.dirCache = new Map([[ctrl.cacheKey('public', ''), [fileItem]]]);
    ctrl.selectedMap = new Map();
    ctrl.hasContextMenuTarget = true;
    ctrl.contextMenuTarget = createFakeElement('div');
    ctrl.contextMenuTarget.getBoundingClientRect = () => ({ width: 200, height: 220 });
    ctrl.contextMenuTarget.focus = () => { };
    ctrl.history = [{ volume: 'public', path: '' }];
    ctrl.historyIndex = 0;
    const prevWin = globalThis.window;
    globalThis.window = { innerWidth: 1280, innerHeight: 800 };
    try {
        ctxMod.showContextMenuForElement(ctrl, { dataset: { path: 'hero.png', kind: 'file' } }, 100, 100);
        const menuHtml = ctrl.contextMenuTarget.innerHTML;
        assert.match(menuHtml, /<svg\b[^>]*><(?:path|rect|circle|line|polygon|polyline)\b/, 'First file right-click must render non-empty fallback SVG paths');
        assert.doesNotMatch(menuHtml, /<svg\b[^>]*><\/svg>/, 'Context menu must never emit blank empty <svg></svg>');
    } finally {
        globalThis.window = prevWin;
    }

    // 2. refreshDirectoryAndTree({ includeTree: false }) preserves existing treeCache entry
    ctrl.treeCache = new Map([['public', [{ name: 'docs', path: 'docs', parent: '' }]]]);
    ctrl.fetchDirectory = async () => true;
    ctrl.refreshFullTree = async () => { };
    await ctrl.refreshDirectoryAndTree({ includeTree: false });
    assert.equal(ctrl.treeCache.has('public'), true, 'refreshDirectoryAndTree({ includeTree: false }) must preserve treeCache');

    // 3. toggleTreeBranch sorts lazily expanded children naturally (item2 before item10)
    ctrl.expandedFolders = new Set();
    ctrl.treeCache = new Map([['public', [
        { name: 'docs', path: 'docs', parent: '' },
        { name: 'item10', path: 'docs/item10', parent: 'docs' },
        { name: 'item2', path: 'docs/item2', parent: 'docs' },
    ]]]);
    ctrl.treeByParentCache = new Map();
    const lazyBranches = [];
    const fakeLi = { children: [], insertAdjacentHTML: (_pos, html) => { lazyBranches.push(html); } };
    const fakeBtn = {
        dataset: { folderPath: 'docs' },
        attrs: {},
        textContent: '▸',
        setAttribute(k, v) { this.attrs[k] = v; },
        closest(sel) { return sel === 'li' ? fakeLi : null; },
    };
    ctrl.toggleTreeBranch({ currentTarget: fakeBtn, stopPropagation() { } });
    assert.equal(lazyBranches.length, 1);
    assert.ok(lazyBranches[0].indexOf('docs/item2') < lazyBranches[0].indexOf('docs/item10'), 'Lazily expanded branch must sort item2 before item10');

    // 4. Exiting Trash clears _lastPagerSig so paginationBarTarget visibility is restored
    // (Round 14: exitTrashAndRestoreView lives in trash_module.js, which is always loaded while trashMode is on)
    await ctrl.loadTrashModule();
    ctrl.trashMode = true;
    ctrl._lastPagerSig = '1|1|1|24|en|0';
    ctrl.hasPaginationBarTarget = true;
    ctrl.paginationBarTarget = createFakeElement('div');
    ctrl.paginationBarTarget.classList.add('liveux-fm-hidden');
    ctrl.hasTotalCountTarget = true;
    ctrl.totalCountTarget = createFakeElement('span');
    ctrl.hasPagerGroupTarget = false;
    ctrl.hasPerPageSelectTarget = false;
    ctrl.syncTrashUi = () => { };
    ctrl.applyClientView = () => {
        ctrl.updatePagination(1, 1, 1);
    };
    ctrl.exitTrashAndRestoreView();
    assert.equal(ctrl.trashMode, false);
    assert.equal(ctrl.paginationBarTarget.classList.contains('liveux-fm-hidden'), false, 'Exiting Trash must clear _lastPagerSig and unhide paginationBarTarget');

    // 5. Dynamic explicitLocale / explicitIconSet override does NOT pollute shared profileDefaults
    const dynCtrl = new BrowserController();
    dynCtrl.profileValue = 'r5_iso_prof';
    dynCtrl.localeValue = 'de';
    dynCtrl.iconSetNameValue = 'lucide';
    dynCtrl.i18nValue = { 'actions.ok': 'OK-DE' };
    dynCtrl.iconSetValue = { defaultFolderColor: '#123456', icons: {}, ui: {}, badges: {} };
    dynCtrl.element = { dataset: { explicitLocale: '1', explicitIconSet: '1' } };
    dynCtrl.syncSharedAssetCache();
    const defaultCtrl = new BrowserController();
    defaultCtrl.profileValue = 'r5_iso_prof';
    defaultCtrl.localeValue = 'en';
    defaultCtrl.iconSetNameValue = 'classic';
    defaultCtrl.i18nValue = {};
    defaultCtrl.iconSetValue = {};
    defaultCtrl.element = { dataset: {} };
    defaultCtrl.syncSharedAssetCache();
    assert.notEqual(defaultCtrl.i18nValue?.['actions.ok'], 'OK-DE', 'Explicit dynamic locale override must not leak into shared profileDefaults');

    // 6. expandCompactItems RFC 3986 encodes ! ' ( ) * matching PHP rawurlencode()
    const specialExpanded = ctrl.expandCompactItems(
        [{ kind: 'file', name: "a!b'c(d)e*f.png", size: 64, category: 'image', lastModified: 10 }],
        { download: '/dl', thumb: '/th', dir: '', publicPrefix: '/uploads' },
        'public',
    );
    assert.equal(specialExpanded[0].url, '/uploads/a%21b%27c%28d%29e%2Af.png');
    assert.match(specialExpanded[0].thumbUrl, /path=a%21b%27c%28d%29e%2Af\.png/);

    // 7. url_guard_module ASCII fast-path still blocks traversal, dotfiles, percent-encoded dots & fullwidth dots
    assert.equal(urlGuardMod.isSafeHttpOrPathUrl('/uploads/2026/hero-image_01.webp'), true);
    assert.equal(urlGuardMod.isSafeHttpOrPathUrl('/uploads/../secret.txt'), false);
    assert.equal(urlGuardMod.isSafeHttpOrPathUrl('/uploads/.trash/a.png'), false);
    assert.equal(urlGuardMod.isSafeHttpOrPathUrl('/uploads/%2e%2e/secret.txt'), false);
    assert.equal(urlGuardMod.isSafeHttpOrPathUrl('/uploads/\uFF0E\uFF0E/secret.txt'), false);

    // 8. Built CSS bundles have zero cross-component leaks and prune unused CSS custom properties
    const distBrowserCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const distDialogCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/dialog.css'), 'utf8');
    const distPickerCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');
    assert.doesNotMatch(distBrowserCss, /\.liveux-fm-picker\b/, 'dist/styles/browser.css must not leak .liveux-fm-picker selectors');
    assert.doesNotMatch(distDialogCss, /\.liveux-fm-(?:root|picker)\b/, 'dist/styles/dialog.css must not leak .liveux-fm-root or .liveux-fm-picker selectors');
    assert.doesNotMatch(distDialogCss, /--liveux-fm-chevron-svg/, 'dist/styles/dialog.css must prune unused custom properties');
    assert.doesNotMatch(distPickerCss, /\.liveux-fm-(?:card-more|textarea)\b/, 'dist/styles/picker.css must not leak browser-only card-more or textarea selectors');
    assert.doesNotMatch(distPickerCss, /--liveux-fm-chevron-svg/, 'dist/styles/picker.css must prune unused custom properties');
    assert.match(distBrowserCss, /@media\s*\(prefers-reduced-motion:\s*reduce\)/, 'CSS scanner must preserve @media blocks after dropped selectors');
    assert.match(distPickerCss, /\.liveux-fm-picker-dropzone-preview:has\(img\)/, 'Dropzone preview min-height must only apply when :has(img)');
});

test('Performance Round 6 (Paket 1-4): scoped CSS, built-in SVG synthesis, lazy settings, Trash/Page2/Tab/Space/dialog/cache fixes', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const navAsyncMod = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const crudMod = await import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href);

    // 1. Scoped CSS isolation & specificity in built dist CSS bundles
    const distBrowserCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const distDialogCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/dialog.css'), 'utf8');
    const distPickerCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');
    assert.doesNotMatch(distPickerCss, /(?:^|[},])\.liveux-fm-btn\s*\{/, 'dist/styles/picker.css must scope .liveux-fm-btn under .liveux-fm-picker');
    assert.doesNotMatch(distPickerCss, /(?:^|[},])\.liveux-fm-stage\s*\{/, 'dist/styles/picker.css must scope .liveux-fm-stage under .liveux-fm-picker');
    assert.match(distPickerCss, /\.liveux-fm-stage\.liveux-fm-picker-thumb/, 'Picker thumb must raise specificity above scoped .liveux-fm-picker .liveux-fm-stage');
    assert.match(distPickerCss, /--liveux-fm-accent:/, 'dist/styles/picker.css must preserve --liveux-fm-accent for inline dropzone SVG');
    assert.doesNotMatch(distPickerCss, /\.liveux-fm-stage\[data-fit=/, 'dist/styles/picker.css must exclude browser-only data-fit rules');
    assert.doesNotMatch(distPickerCss, /\.liveux-fm-badge\.is-success/, 'dist/styles/picker.css must exclude browser-only .is-success badge');
    assert.match(distDialogCss, /:where\(dialog\.liveux-fm-dialog\)\s+\.liveux-fm-spinner/, 'dist/styles/dialog.css must scope .liveux-fm-spinner under :where(dialog.liveux-fm-dialog)');
    assert.doesNotMatch(distBrowserCss, /dialog\.liveux-fm-dialog\s*\*/, 'dist/styles/browser.css must exclude dialog.liveux-fm-dialog * box-sizing');

    // 2. Built-in SVG synthesis renders exact icons without DOMParser; fallback uses fill="currentColor"
    const ctrl = new BrowserController();
    ctrl.iconSetNameValue = 'windows11';
    ctrl.iconSetValue = { name: 'windows11', builtin: 'windows11', defaultFolderColor: '#eab308', icons: {}, ui: {}, badges: {} };
    const winFolder = ctrl.renderFolderSvg(24, null, false, null);
    assert.match(winFolder, /viewBox="0 0 48 48"/, 'Built-in windows11 folder must synthesize directly in JS');
    assert.match(winFolder, /color:#eab308/, 'Folder wrapper must apply defaultFolderColor');
    const winPdf = ctrl.renderFileTypeSvg('pdf', 46);
    assert.match(winPdf, />PDF<\/text>/, 'Built-in windows11 pdf file icon must synthesize directly in JS');
    assert.match(winPdf, /#dc2626/, 'Built-in pdf file icon must use red badge fill');
    ctrl.iconSetNameValue = 'custom_empty';
    ctrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    assert.match(ctrl.renderFolderSvg(20, '#123456', false, null), /fill="currentColor"/, 'Fallback folder SVG must use fill="currentColor"');

    // 3. exitTrashAndRestoreView() with dirCache hit + treeCache miss still calls applyClientView()
    ctrl.trashMode = true;
    ctrl.volumeValue = 'local';
    ctrl.pathValue = 'docs';
    ctrl.dirCache = new Map([['local::docs', [{ kind: 'file', name: 'a.txt', path: 'docs/a.txt' }]]]);
    ctrl.treeCache = new Map();
    ctrl.treeUrlValue = '/fm/tree';
    ctrl.listUrlValue = '/fm/list';
    ctrl.syncTrashUi = () => { };
    let treeRefreshed = 0;
    let viewApplied = 0;
    ctrl.refreshFullTree = async () => { treeRefreshed += 1; };
    ctrl.applyClientView = () => { viewApplied += 1; };
    await ctrl.exitTrashAndRestoreView();
    assert.equal(treeRefreshed, 1);
    assert.equal(viewApplied, 1, 'exitTrashAndRestoreView must call applyClientView() when only treeCache missed');

    // 4. onKeydown: Space on interactive button is never prevented; Root Backspace is not prevented; first Tab traps focus in open modal
    const kbCtrl = new BrowserController();
    kbCtrl.isFileManagerActive = () => true;
    kbCtrl.keyboardShortcutsValue = true;
    kbCtrl.trashMode = false;
    kbCtrl.pathValue = '';
    kbCtrl.capabilitiesValue = { showSearch: true };
    kbCtrl.selectedMap = new Map([['a.png', { kind: 'file', path: 'a.png', name: 'a.png' }]]);
    kbCtrl.hasModalBackdropTarget = false;
    kbCtrl.hasLightboxTarget = false;
    kbCtrl.hasContextMenuTarget = false;
    kbCtrl.hasSettingsPopoverTarget = false;
    kbCtrl.loadKeyboardModule = () => Promise.resolve({ handleKeydown: () => { } });
    const prevDoc = globalThis.document;
    try {
        const fakeBtn = createFakeElement('button');
        fakeBtn.closest = (sel) => (sel.includes('button') ? fakeBtn : null);
        globalThis.document = { activeElement: fakeBtn };
        let spacePrevented = false;
        kbCtrl.onKeydown({ key: ' ', target: fakeBtn, preventDefault: () => { spacePrevented = true; } });
        assert.equal(spacePrevented, false, 'Space on interactive button must not call preventDefault');

        globalThis.document = { activeElement: createFakeElement('div') };
        let bsPrevented = false;
        kbCtrl.onKeydown({ key: 'Backspace', target: createFakeElement('div'), preventDefault: () => { bsPrevented = true; } });
        assert.equal(bsPrevented, false, 'Backspace at root (!canGoUp) must not call preventDefault');

        // First Tab inside open modal wraps focus synchronously before keyboard_module loads
        const firstFocus = createFakeElement('button');
        const lastFocus = createFakeElement('button');
        let firstFocused = false;
        firstFocus.focus = () => { firstFocused = true; };
        const modalCard = createFakeElement('div');
        modalCard.querySelectorAll = () => [firstFocus, lastFocus];
        modalCard.contains = (el) => el === firstFocus || el === lastFocus;
        const backdrop = createFakeElement('div');
        backdrop.classList.add('is-open');
        backdrop.querySelector = () => modalCard;
        kbCtrl.hasModalBackdropTarget = true;
        kbCtrl.modalBackdropTarget = backdrop;
        globalThis.document = { activeElement: lastFocus };
        let tabPrevented = false;
        kbCtrl.onKeydown({ key: 'Tab', shiftKey: false, target: lastFocus, preventDefault: () => { tabPrevented = true; } });
        assert.equal(tabPrevented, true, 'First Tab at last modal focusable must preventDefault synchronously');
        assert.equal(firstFocused, true, 'First Tab at last modal focusable must wrap focus to first focusable');
    } finally {
        globalThis.document = prevDoc;
    }

    // 5. fetchServerPage clears dirEtags so navigating back to Page 1 never gets a poisoned 304
    const spCtrl = new BrowserController();
    spCtrl.volumeValue = 'local';
    spCtrl.pathValue = 'big';
    spCtrl.profileValue = 'default';
    spCtrl.listUrlValue = '/fm/list';
    spCtrl.perPageValue = 24;
    spCtrl.dirCache = new Map();
    spCtrl.dirMeta = new Map();
    spCtrl.dirEtags = new Map([['local::big', 'W/"page1-etag"']]);
    spCtrl._serverPageCache = new Map([[
        'profile=default&volume=local&path=big&locale=&page=2&perPage=24&sortBy=name&sortDir=asc&type=all&search=&compact=1',
        { activeKey: 'local::big', items: [{ kind: 'file', name: 'p2.txt', path: 'big/p2.txt' }], meta: { serverPaginated: true, page: 2, perPage: 24, total: 600, totalPages: 25 } },
    ]]);
    spCtrl.updatePerfBadge = () => { };
    spCtrl.applyClientView = () => { };
    await navAsyncMod.fetchServerPage(spCtrl, 2, false, null);
    assert.equal(spCtrl.dirEtags.has('local::big'), false, 'fetchServerPage must clear dirEtags on activeKey to prevent 304 Page-2 poisoning');

    // 6. PickerController: clears SSR dropzone minHeight & defers drag listeners for 1-item galleries
    const picker = new PickerController();
    picker.multipleValue = false;
    picker.variantValue = 'dropzone';
    picker.previewValue = true;
    picker.returnTypeValue = 'url';
    picker.placeholderValue = 'None';
    picker.fileLabelValue = 'FILE';
    picker.hasInputTarget = true;
    picker.inputTarget = { value: '', disabled: false, type: 'hidden' };
    picker.hasSinglePreviewTarget = true;
    picker.singlePreviewTarget = createFakeElement('div');
    picker.singlePreviewTarget.style.minHeight = '132px';
    picker.hasClearBtnTarget = false;
    picker.hasFileLabelTarget = false;
    picker.hasDropzoneTarget = false;
    picker.renderSinglePreview();
    assert.equal(picker.singlePreviewTarget.style.minHeight, '', 'renderSinglePreview must clear inline SSR dropzone minHeight');

    assert.equal(picker.isSafeRelativePath('photos/hero_01.webp'), true);
    assert.equal(picker.isSafeRelativePath('photos/con.png'), false);
    assert.equal(picker.isSafeRelativePath('photos/trailing.'), false);
    assert.equal(picker.isSafeRelativePath('photos/.hidden'), false);

    const galPicker = new PickerController();
    galPicker.multipleValue = true;
    galPicker.variantValue = 'card';
    galPicker.previewValue = false;
    galPicker.maxFilesValue = 0;
    galPicker.localeValue = 'en';
    galPicker.fileLabelValue = 'FILE';
    galPicker.buttonLabelValue = 'Add';
    galPicker.removeLabelValue = 'Remove';
    galPicker.movePrevLabelValue = 'Prev';
    galPicker.moveNextLabelValue = 'Next';
    galPicker.hasInputTarget = true;
    galPicker.inputTarget = { value: JSON.stringify(['/uploads/only-one.png']), disabled: false };
    galPicker.hasGalleryGridTarget = true;
    let oneItemAdds = 0;
    const galGrid = createFakeElement('div');
    galGrid.addEventListener = () => { oneItemAdds += 1; };
    galGrid.removeEventListener = () => { };
    galPicker.galleryGridTarget = galGrid;
    galPicker.hasCountLabelTarget = false;
    galPicker.hasDropzoneTarget = false;
    await galPicker.loadGalleryModule();
    galPicker.renderGallery();
    assert.equal(oneItemAdds, 2, '1-item gallery must only attach click + keydown (skip 5 drag listeners)');
    galPicker.inputTarget.value = JSON.stringify(['/uploads/a.png', '/uploads/b.png']);
    galPicker.renderGallery();
    assert.equal(oneItemAdds, 7, 'Adding a 2nd item must upgrade the existing grid with the 5 drag listeners');

    // 7. Lazy Settings Popover populates on demand via crud_modals_module.populateSettingsPopover()
    const settingsTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_settings_popover.html.twig'), 'utf8');
    assert.ok(settingsTwig.length < 700, '_settings_popover.html.twig must be a lean lazy shell (< 700 bytes)');
    const setCtrl = new BrowserController();
    setCtrl.hasSettingsPopoverTarget = true;
    setCtrl.settingsPopoverTarget = createFakeElement('div');
    setCtrl.settingsPopoverTarget.dataset = { initialPerf: 'Hit • 1ms', thumbFormat: 'WebP' };
    setCtrl.capabilitiesValue = { showSizeSlider: true, showFolderTree: true, showQuotaDetails: true, clearCache: true, cacheEnabled: true };
    setCtrl.i18nValue = { 'settings.color_scheme': 'Color', 'settings.github': 'GitHub', 'settings.about': 'About' };
    setCtrl.iconSetValue = { icons: {}, ui: {}, badges: {} };
    crudMod.populateSettingsPopover(setCtrl);
    assert.match(setCtrl.settingsPopoverTarget.innerHTML, /setColorScheme/);
    assert.match(setCtrl.settingsPopoverTarget.innerHTML, /openAbout/);
    assert.equal(setCtrl.settingsPopoverTarget.dataset.fmSettingsBuilt, '1');

    // 8. DialogController blocks wrong-volume shell reuse when explicitVolume=1 and reopened with volume=''
    const dlgSrc = fs.readFileSync(path.join(assetsDir, 'controllers/dialog_controller.js'), 'utf8');
    assert.match(dlgSrc, /explicitVolumeMismatch\s*=\s*volume === '' && innerBrowser\?\.dataset\?\.explicitVolume === '1'/);
    assert.match(dlgSrc, /docLangMatches/);
    const imgEdSrc = fs.readFileSync(path.join(assetsDir, 'js/image_editor_module.js'), 'utf8');
    assert.match(imgEdSrc, /prefixes\.some\(\(p\)\s*=>\s*String\(cacheKey\)\.startsWith\(p\)\)/, 'image_editor_module must evict imageDimsCache by volume::path:: prefix');
    const moveModSrc = fs.readFileSync(path.join(assetsDir, 'js/move_modal_module.js'), 'utf8');
    assert.match(moveModSrc, /activeRowEl\s*=\s*null/, 'move_modal_module must clear activeRowEl when collapsing active branch');
});

test('Performance Round 7: UI icon parity, serverPaginated filter fetch, dialog-closed media cleanup, EXIF orientation, picker drag downgrade, build.mjs & CSS containment', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const uiIconsMod = await import(pathToFileURL(path.join(assetsDir, 'js/ui_icons_module.js')).href);
    const uploadModalMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_modal_module.js')).href);
    const kbMod = await import(pathToFileURL(path.join(assetsDir, 'js/keyboard_module.js')).href);

    // 1. Every uiIcon() / ctxIcon() string key used across JS modules resolves in INLINE or UI_ICON_FALLBACK_PATHS
    const iconCtrl = new BrowserController();
    iconCtrl.iconSetValue = { icons: {}, ui: {}, badges: {} };
    iconCtrl.registerUiIconFallbacks(uiIconsMod.UI_ICON_FALLBACK_PATHS);
    for (const k of ['sun', 'moon', 'quota', 'grid', 'trash', 'fullscreen', 'exit_fullscreen', 'open', 'newFolder', 'delete', 'limit', 'editImage', 'selectAll']) {
        const rendered = iconCtrl.uiIcon(k, 14);
        assert.match(rendered, /<(?:path|rect|circle|line|polyline|polygon)\b/, `uiIcon('${k}') must render non-empty SVG geometry`);
    }
    const jsDirs = [path.join(assetsDir, 'controllers'), path.join(assetsDir, 'js')];
    for (const dir of jsDirs) {
        for (const entry of fs.readdirSync(dir)) {
            if (!entry.endsWith('.js')) {
                continue;
            }
            const src = fs.readFileSync(path.join(dir, entry), 'utf8');
            const matches = src.matchAll(/\b(?:uiIcon|ctxIcon)\(\s*'([a-zA-Z0-9_]+)'/g);
            for (const m of matches) {
                const key = m[1];
                const rendered = iconCtrl.uiIcon(key, 14);
                assert.match(rendered, /<(?:path|rect|circle|line|polyline|polygon)\b/, `${entry}: uiIcon/ctxIcon('${key}') must resolve to non-empty SVG`);
            }
        }
    }

    // 2. BrowserController: formatDate bounded cache + dialog-closed media/overlay cleanup + onTreeRowKeydown stopPropagation
    const ctrl = new BrowserController();
    ctrl.profileValue = 'r7_prof';
    ctrl.volumeValue = 'local';
    ctrl.pathValue = '';
    ctrl.localeValue = 'en';
    ctrl._formatDateCache = new Map();
    const d1 = ctrl.formatDate(1735689600);
    const d2 = ctrl.formatDate(1735689600);
    assert.equal(d1, d2);
    assert.ok(ctrl._formatDateCache.size === 1, 'formatDate must cache formatted timestamps');

    let mediaPaused = 0;
    let lightboxClosed = 0;
    let settingsClosed = 0;
    let ctxClosed = 0;
    ctrl.element = {
        querySelectorAll: (sel) => (sel === 'video, audio' ? [{ pause: () => { mediaPaused += 1; }, removeAttribute: () => { }, load: () => { } }] : []),
    };
    ctrl.closeLightbox = () => { lightboxClosed += 1; };
    ctrl.closeSettingsPopover = () => { settingsClosed += 1; };
    ctrl.hideContextMenu = () => { ctxClosed += 1; };
    ctrl.onDialogClosed();
    assert.equal(mediaPaused, 1, 'onDialogClosed must pause and release media elements');
    assert.equal(lightboxClosed, 1);
    assert.equal(settingsClosed, 1);
    assert.equal(ctxClosed, 1);

    let stopped = 0;
    let navigated = 0;
    ctrl.navigate = () => { navigated += 1; };
    ctrl.onTreeRowKeydown({
        key: 'Enter',
        isComposing: false,
        keyCode: 13,
        currentTarget: { dataset: { path: 'docs', volume: 'local' } },
        preventDefault: () => { },
        stopPropagation: () => { stopped += 1; },
    });
    assert.equal(stopped, 1, 'onTreeRowKeydown must call stopPropagation()');
    assert.equal(navigated, 1);

    // 3. fetchDirectory delegates to fetchServerPage(1) when response is serverPaginated and a filter is active
    const origFetch = globalThis.fetch;
    let serverPageCalls = 0;
    try {
        const fc = new BrowserController();
        fc.profileValue = 'r7_pag';
        fc.volumeValue = 'local';
        fc.pathValue = 'big';
        fc.localeValue = 'en';
        fc.typeFilterValue = 'image';
        fc.searchQuery = '';
        fc.rawSearchQuery = '';
        fc.sortByValue = 'name';
        fc.sortDirValue = 'asc';
        fc.perPageValue = 24;
        fc.listUrlValue = '/api/list';
        fc.dirCache = new Map();
        fc.dirMeta = new Map();
        fc.dirEtags = new Map();
        fc.treeCache = new Map();
        fc.dirRequestToken = 0;
        fc.persistLastLocation = () => { };
        fc.renderBreadcrumbs = () => { };
        fc.updatePerfBadge = () => { };
        fc.setLoading = () => { };
        fc.applyClientView = () => { throw new Error('applyClientView must not run before fetchServerPage on filtered serverPaginated folder'); };
        fc.fetchServerPage = async (page) => { serverPageCalls += page; return true; };
        globalThis.fetch = async () => ({
            ok: true,
            status: 200,
            headers: { get: () => null },
            json: async () => ({ ok: true, volume: 'local', path: 'big', items: [], serverPaginated: true, total: 900, page: 1, perPage: 24, totalPages: 38 }),
        });
        await fc.fetchDirectory('local', 'big', true, false, false);
        assert.equal(serverPageCalls, 1, 'fetchDirectory must delegate to fetchServerPage(1) when serverPaginated + active filter');
    } finally {
        globalThis.fetch = origFetch;
    }

    // 4. PickerController: drop resets card opacity & downgrades drag listeners when reduced to 1 item
    const galPicker = new PickerController();
    galPicker.multipleValue = true;
    galPicker.variantValue = 'card';
    galPicker.previewValue = false;
    galPicker.maxFilesValue = 0;
    galPicker.localeValue = 'tr_TR';
    galPicker.fileLabelValue = 'FILE';
    galPicker.buttonLabelValue = 'Add';
    galPicker.removeLabelValue = 'Remove';
    galPicker.movePrevLabelValue = 'Prev';
    galPicker.moveNextLabelValue = 'Next';
    galPicker.hasInputTarget = true;
    galPicker.inputTarget = { value: JSON.stringify(['/uploads/a.png', '/uploads/b.png']), disabled: false };
    galPicker.hasGalleryGridTarget = true;
    let dragRemoves = 0;
    const galGrid = createFakeElement('div');
    galGrid.addEventListener = () => { };
    galGrid.removeEventListener = (type) => { if (type.startsWith('drag') || type === 'drop') { dragRemoves += 1; } };
    galPicker.galleryGridTarget = galGrid;
    galPicker.hasCountLabelTarget = false;
    galPicker.hasDropzoneTarget = false;
    await galPicker.loadGalleryModule();
    galPicker.renderGallery();
    assert.equal(galPicker._reorderDragBound, true);
    galPicker.inputTarget.value = JSON.stringify(['/uploads/a.png']);
    galPicker.renderGallery();
    assert.equal(galPicker._reorderDragBound, false, 'Downgrading to 1 item must unbind drag listeners');
    assert.equal(dragRemoves, 5, 'All 5 drag listeners must be removed when gallery drops to 1 item');

    const movedNode = createFakeElement('div');
    movedNode.dataset = { reorderIndex: '0' };
    movedNode.style = { opacity: '0.45' };
    const secondNode = createFakeElement('div');
    secondNode.dataset = { reorderIndex: '1' };
    secondNode.style = { opacity: '' };
    const swapGrid = createFakeElement('div');
    const orderedNodes = [movedNode, secondNode];
    swapGrid.querySelectorAll = () => orderedNodes;
    swapGrid.insertBefore = (el) => { orderedNodes.reverse(); return el; };
    galPicker.galleryGridTarget = swapGrid;
    assert.equal(galPicker.tryMoveGalleryDomInPlace(0, 1, 2), true);
    assert.equal(movedNode.style.opacity, '', 'tryMoveGalleryDomInPlace must reset dragged node opacity');

    // 5. Keyboard module: honors event.defaultPrevented & blocks shortcuts while settings popover is open
    let kbPrevented = false;
    let kbNavigated = false;
    const kbCtrl = new BrowserController();
    kbCtrl.keyboardShortcutsValue = true;
    kbCtrl.isFileManagerActive = () => true;
    kbCtrl.isModalOpen = () => false;
    kbCtrl.isLightboxOpen = () => false;
    kbCtrl.isContextMenuOpen = () => false;
    kbCtrl.isSettingsPopoverOpen = () => true;
    kbCtrl.isMobileSidebarOpen = () => false;
    kbCtrl.navigateSelectionByArrow = () => { kbNavigated = true; };
    kbMod.handleKeydown(kbCtrl, { key: 'ArrowRight', defaultPrevented: false, preventDefault: () => { kbPrevented = true; } });
    assert.equal(kbNavigated, false, 'Arrow navigation must be blocked while settings popover is open');
    assert.equal(kbPrevented, false);

    // 6. JPEG EXIF Orientation 6 (90° CW) swaps raw SOF width/height in checkClientImageConstraints
    const makeExifJpeg = (w, h, orientation) => {
        // SOI + APP1 (Exif\0\0 + MM 002A + IFD0 with 1 entry tag 0x0112 SHORT=3 count=1 val=orientation) + SOF0 (h, w) + EOI
        const app1Payload = [
            0x45, 0x78, 0x69, 0x66, 0x00, 0x00, // Exif\0\0
            0x4D, 0x4D, 0x00, 0x2A, 0x00, 0x00, 0x00, 0x08, // Big-endian TIFF header, IFD0 at 8
            0x00, 0x01, // 1 entry
            0x01, 0x12, 0x00, 0x03, 0x00, 0x00, 0x00, 0x01, (orientation >> 8) & 0xFF, orientation & 0xFF, 0x00, 0x00,
            0x00, 0x00, 0x00, 0x00, // next IFD = 0
        ];
        const app1Len = app1Payload.length + 2;
        const sof0 = [0xFF, 0xC0, 0x00, 0x0B, 0x08, (h >> 8) & 0xFF, h & 0xFF, (w >> 8) & 0xFF, w & 0xFF, 0x01, 0x01, 0x11, 0x00];
        const bytes = new Uint8Array([0xFF, 0xD8, 0xFF, 0xE1, (app1Len >> 8) & 0xFF, app1Len & 0xFF, ...app1Payload, ...sof0, 0xFF, 0xD9]);
        return {
            name: 'portrait.jpg',
            type: 'image/jpeg',
            size: bytes.length,
            slice: (start, end) => ({ arrayBuffer: async () => bytes.slice(start, end).buffer }),
        };
    };
    const exifCtrl = new BrowserController();
    exifCtrl.imageConstraintsValue = { minWidth: 600, minHeight: 900 };
    exifCtrl.i18nValue = { 'errors.image_too_small': 'too_small:%width%x%height%' };
    // Raw SOF is 1000x800, Orientation 6 swaps it to 800x1000 -> passes minWidth=600, minHeight=900!
    const okRes = await uploadModalMod.checkClientImageConstraints(exifCtrl, makeExifJpeg(1000, 800, 6));
    assert.equal(okRes, null, 'JPEG with EXIF Orientation 6 must swap dimensions (1000x800 -> 800x1000)');
    // Without rotation (Orientation 1), 1000x800 fails minHeight=900
    const failRes = await uploadModalMod.checkClientImageConstraints(exifCtrl, makeExifJpeg(1000, 800, 1));
    assert.match(String(failRes || ''), /too_small:1000x800/);

    // 7. Static checks on build.mjs, DialogController, core.css & Twig templates
    const buildSrc = fs.readFileSync(path.join(assetsDir, 'build.mjs'), 'utf8');
    assert.match(buildSrc, /function ensureAssetMapperImportSpacing\(/);
    assert.match(buildSrc, /overlayVarRefs\s*=\s*new Set\(\['--liveux-fm-browser-css'/);
    assert.match(buildSrc, /pruneUnusedCssCustomProperties\(browserCss,\s*Array\.from\(overlayVarRefs\)\)/);
    const coreCss = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    assert.match(coreCss, /\.liveux-fm-root:not\(\[data-fm-hydrated="1"\]\)\s*\.liveux-fm-sidebar/);
    assert.doesNotMatch(coreCss, /\.liveux-fm-shell\s*\{[^}]*\bcontain\s*:/, '.liveux-fm-shell must NOT use CSS contain (would trap position:fixed overlays)');
    assert.match(coreCss, /\.liveux-fm-modal-card\s*\{[^}]*contain:\s*layout style;/);
    assert.match(coreCss, /\.liveux-fm-lightbox\s*\{[^}]*contain:\s*layout style paint;/);
    assert.match(coreCss, /\.liveux-fm-picker-avatar\s*>\s*span\s*\{\s*font-size:\s*1\.5rem;\s*\}/);
    const dlgSrc = fs.readFileSync(path.join(assetsDir, 'controllers/dialog_controller.js'), 'utf8');
    assert.match(dlgSrc, /liveux:file-manager:dialog-closed/);
    assert.match(dlgSrc, /rememberLastDir !== false/);
    const sidebarTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_sidebar.html.twig'), 'utf8');
    assert.doesNotMatch(sidebarTwig, /data-tree-node="1"[^>]*data-action=/, 'Volume root tree rows must rely on delegated bindTreeSurfaceListeners()');
    const topbarTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_topbar.html.twig'), 'utf8');
    assert.match(topbarTwig, /this\.breadcrumbs/, 'Topbar must render SSR breadcrumbs for nested initial paths');
    const browserTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/components/Browser.html.twig'), 'utf8');
    assert.match(browserTwig, /resolvedZ != 1050/);
    assert.match(browserTwig, /if this\.shouldEmitIconSetJson %\} data-liveux--file-manager-bundle--browser-icon-set-value/);
});

test('Performance Round 8: cold first-keypress shortcut, lazy event.currentTarget extraction, AssetMapper spacing, tile renderedPaths, srcset, EXIF/VP8X, sparse caps & CSS/a11y parity', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const uploadModalMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_modal_module.js')).href);

    // 1. P0-1: Cold first keypress (where handleKeydown calls preventDefault() before lazy-loading keyboard_module) still executes!
    const kbCtrl = new BrowserController();
    kbCtrl.keyboardShortcutsValue = true;
    kbCtrl.trashMode = false;
    kbCtrl.capabilitiesValue = { rename: true, copy: true, move: true };
    kbCtrl.selectedMap = new Map([['a.txt', { kind: 'file', path: 'a.txt', name: 'a.txt' }]]);
    kbCtrl.getSingleSelectedItem = () => ({ kind: 'file', path: 'a.txt', name: 'a.txt' });
    kbCtrl.isFileManagerActive = () => true;
    kbCtrl.isModalOpen = () => false;
    kbCtrl.isLightboxOpen = () => false;
    kbCtrl.isContextMenuOpen = () => false;
    kbCtrl.isSettingsPopoverOpen = () => false;
    kbCtrl.isMobileSidebarOpen = () => false;
    let renamedPath = null;
    kbCtrl.openRenameModal = (p) => { renamedPath = p; };
    const prevDoc = globalThis.document;
    globalThis.document = { activeElement: { tagName: 'DIV', isContentEditable: false }, body: { tagName: 'BODY' } };
    try {
        const firstKeyEvt = {
            key: 'F2',
            code: 'F2',
            ctrlKey: false,
            metaKey: false,
            altKey: false,
            shiftKey: false,
            isComposing: false,
            defaultPrevented: false,
            preventDefault() { this.defaultPrevented = true; },
        };
        await kbCtrl.onKeydown(firstKeyEvt);
        assert.equal(firstKeyEvt.defaultPrevented, true, 'First shortcut keypress must synchronously preventDefault()');
        assert.equal(renamedPath, 'a.txt', 'First shortcut keypress must NOT be swallowed after async keyboard_module load');
    } finally {
        globalThis.document = prevDoc;
    }

    // 2. P0-2: clearCache extracts dataset.scope synchronously before event.currentTarget resets to null
    const cacheCtrl = new BrowserController();
    cacheCtrl.capabilitiesValue = { clearCache: true };
    cacheCtrl.pathValue = 'docs';
    cacheCtrl.trashMode = false;
    cacheCtrl.closeSettingsPopover = () => { };
    let clearScopeSent = null;
    cacheCtrl.callAction = async (act, payload) => { if (act === 'clearCache') { clearScopeSent = payload.scope; } return false; };
    const transientEvt = { currentTarget: { dataset: { scope: 'profile' } } };
    const clearPromise = cacheCtrl.clearCache(transientEvt);
    transientEvt.currentTarget = null; // Simulate browser clearing event.currentTarget after synchronous dispatch
    await clearPromise;
    assert.equal(clearScopeSent, 'profile', 'clearCache must capture scope synchronously before awaiting lazy module');

    // 3. P0-4: Tile-mode renderedPaths matches visual DOM order (folders then files) even when foldersFirst === false
    const tileCtrl = new BrowserController();
    tileCtrl.volumeValue = 'local';
    tileCtrl.pathValue = '';
    tileCtrl.localeValue = 'en';
    tileCtrl.viewModeValue = 'grid';
    tileCtrl.activeFolderStyle = 'tile';
    tileCtrl.typeFilterValue = 'all';
    tileCtrl.sortByValue = 'name';
    tileCtrl.sortDirValue = 'asc';
    tileCtrl.pageValue = 1;
    tileCtrl.perPageValue = 24;
    tileCtrl.capabilitiesValue = { foldersFirst: false, allowContextMenu: false, allowDragMove: false };
    tileCtrl.i18nValue = { 'empty.folder_label': 'Folder', 'ui.file_label': 'FILE' };
    tileCtrl.iconSetValue = { builtin: 'classic', defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    tileCtrl.dirCache = new Map([[tileCtrl.cacheKey('local', ''), [
        { kind: 'file', name: 'a.txt', path: 'a.txt', extension: 'txt', size: 10, lastModified: 1, isImage: false },
        { kind: 'folder', name: 'b_dir', path: 'b_dir', lastModified: 1 },
        { kind: 'file', name: 'c.txt', path: 'c.txt', extension: 'txt', size: 10, lastModified: 1, isImage: false },
    ]]]);
    tileCtrl.selectedMap = new Map();
    tileCtrl.hasContentAreaTarget = true;
    tileCtrl.contentAreaTarget = createFakeElement('div');
    tileCtrl.updatePagination = () => { };
    tileCtrl.syncSelectionUi = () => { };
    tileCtrl.ensureDelegatedSurfaceListeners = () => { };
    tileCtrl.cancelPendingImages = () => { };
    tileCtrl.applyClientView();
    assert.deepEqual(tileCtrl.renderedPaths, ['b_dir', 'a.txt', 'c.txt'], 'Tile mode renderedPaths must match visual folder-strip + file-grid DOM order');

    // 4. P0-5 + Paket 3: fetchDirectory skips 2nd fetch when server returns filterApplied: true & syncs pageValue
    const origFetch = globalThis.fetch;
    let fetchUrls = [];
    let extraServerPageCalls = 0;
    try {
        const fc = new BrowserController();
        fc.profileValue = 'r8_pag';
        fc.volumeValue = 'local';
        fc.pathValue = 'big';
        fc.localeValue = 'en';
        fc.typeFilterValue = 'image';
        fc.searchQuery = 'hero';
        fc.rawSearchQuery = 'hero';
        fc.sortByValue = 'name';
        fc.sortDirValue = 'asc';
        fc.perPageValue = 24;
        fc.pageValue = 4;
        fc.listUrlValue = '/api/list';
        fc.dirCache = new Map();
        fc.dirMeta = new Map();
        fc.dirEtags = new Map();
        fc.treeCache = new Map();
        fc.dirRequestToken = 0;
        fc.persistLastLocation = () => { };
        fc.renderBreadcrumbs = () => { };
        fc.updatePerfBadge = () => { };
        fc.setLoading = () => { };
        fc.applyClientView = () => { };
        fc.fetchServerPage = async () => { extraServerPageCalls += 1; return true; };
        globalThis.fetch = async (url) => {
            fetchUrls.push(String(url));
            return {
                ok: true,
                status: 200,
                headers: { get: () => null },
                json: async () => ({ ok: true, volume: 'local', path: 'big', items: [], serverPaginated: true, filterApplied: true, total: 12, page: 1, perPage: 24, totalPages: 1 }),
            };
        };
        await fc.fetchDirectory('local', 'big', true, false, false);
        assert.equal(extraServerPageCalls, 0, 'fetchDirectory must NOT fire a 2nd fetchServerPage when server returned filterApplied: true');
        assert.equal(fc.pageValue, 1, 'fetchDirectory must sync pageValue from server response');
        assert.match(fetchUrls[0], /type=image/);
        assert.match(fetchUrls[0], /search=hero/);
    } finally {
        globalThis.fetch = origFetch;
    }

    // 5. P0-6: Every minified JS file in assets/dist/ complies with Symfony 6.4 AssetMapper import/export spacing
    const distJsDirs = [
        path.join(assetsDir, 'dist/controllers'),
        path.join(assetsDir, 'dist/js'),
        path.join(assetsDir, 'dist/js/integrations'),
    ];
    for (const dir of distJsDirs) {
        for (const f of fs.readdirSync(dir)) {
            if (!f.endsWith('.js')) {
                continue;
            }
            const code = fs.readFileSync(path.join(dir, f), 'utf8');
            assert.doesNotMatch(code, /\}from["']|\}from\s+["']|(?:^|[;}\n])(?:import|export)\{|(?:^|[;}\n])(?:import|export)\*/, `dist/${path.basename(dir)}/${f} must have AssetMapper-compatible import/export spacing`);
        }
    }

    // 6. P0-7: DialogController srcset allows safe "javascript" filename, strips 2nd-candidate data:, and fires dialog-closed once
    const dlg = new DialogController();
    const prevDOMParser = globalThis.DOMParser;
    const prevDocument2 = globalThis.document;
    try {
        const mkAttrEl = (attrsObj) => {
            const map = new Map(Object.entries(attrsObj));
            return {
                localName: 'img',
                tagName: 'IMG',
                get attributes() {
                    return Array.from(map.entries()).map(([name, value]) => ({ name, localName: name, value }));
                },
                removeAttribute(k) { map.delete(k); },
                getAttribute(k) { return map.get(k) ?? null; },
                remove() { },
            };
        };
        const safeImg = mkAttrEl({ srcset: '/uploads/javascript-book.png 1x, /uploads/javascript-book@2x.png 2x' });
        const evilImg = mkAttrEl({ srcset: '/uploads/ok.png 1x, data:image/svg+xml,<svg> 2x' });
        globalThis.DOMParser = class {
            parseFromString() {
                return {
                    body: {
                        querySelectorAll: () => [safeImg, evilImg],
                        firstChild: null,
                    },
                };
            }
        };
        globalThis.document = { createDocumentFragment: () => ({ appendChild() { } }) };
        const dlgRuntimeMod8 = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
        dlgRuntimeMod8.sanitizeHtmlFragment('');
        assert.ok(safeImg.getAttribute('srcset'), 'Safe filename containing "javascript" in srcset must NOT be stripped');
        assert.equal(evilImg.getAttribute('srcset'), null, 'Second srcset candidate with data: scheme MUST be stripped');

        // Duplicate dialog-closed guard
        let closedEvents = 0;
        const innerEl = { dataset: { fmHydrated: '1' }, dispatchEvent: () => { closedEvents += 1; } };
        dlg.hasBodyTarget = true;
        dlg.bodyTarget = { querySelector: () => innerEl };
        dlg.hasDialogTarget = true;
        dlg.dialogTarget = { open: true, close() { this.open = false; } };
        dlg._closeHandled = false;
        dlg.syncScrollLock = () => { };
        dlg.close();
        dlg.onDialogClose({ type: 'close' });
        assert.equal(closedEvents, 1, 'close() followed by native async close event must dispatch dialog-closed exactly once');
    } finally {
        globalThis.DOMParser = prevDOMParser;
        globalThis.document = prevDocument2;
    }

    // 7. P0-8: WebP VP8X with EXIF flag (0x08) returns null from header fast-path (defers to Image())
    const vp8xExifBytes = new Uint8Array(30);
    vp8xExifBytes.set([0x52, 0x49, 0x46, 0x46], 0); // RIFF
    vp8xExifBytes.set([0x57, 0x45, 0x42, 0x50], 8); // WEBP
    vp8xExifBytes.set([0x56, 0x50, 0x38, 0x58], 12); // VP8X
    vp8xExifBytes[20] = 0x08; // EXIF chunk bit set
    vp8xExifBytes[24] = 99; // 100px width
    vp8xExifBytes[27] = 199; // 200px height
    const vp8xFile = {
        name: 'rotated.webp',
        type: 'image/webp',
        size: vp8xExifBytes.length,
        slice: (s, e) => ({ arrayBuffer: async () => vp8xExifBytes.slice(s, e).buffer }),
    };
    const prevImg = globalThis.Image;
    globalThis.Image = undefined;
    try {
        const vp8xCtrl = new BrowserController();
        vp8xCtrl.imageConstraintsValue = { minWidth: 500 };
        // Without Image() fallback, returning null from header parser skips false rejection
        const res = await uploadModalMod.checkClientImageConstraints(vp8xCtrl, vp8xFile);
        assert.equal(res, null, 'WebP VP8X with EXIF bit 0x08 must defer to browser Image() instead of reading unrotated VP8X dimensions');
    } finally {
        globalThis.Image = prevImg;
    }

    // 8. P0-9, P0-10, Paket 3 & 4: Self-closing <svg/>, minute-bucket formatDate, ASCII foldSearch, sparse caps & breadcrumb a11y
    const utilCtrl = new BrowserController();
    utilCtrl.localeValue = 'en';
    utilCtrl._formatDateCache = new Map();
    assert.equal(utilCtrl.foldSearch('Hello-World_123.PDF'), 'hello-world_123.pdf');
    assert.equal(utilCtrl.foldSearch('İSTANBUL ı ß ς'), 'istanbul i ss σ');
    const tA = utilCtrl.formatDate(1735689605);
    const tB = utilCtrl.formatDate(1735689645);
    assert.equal(tA, tB);
    assert.equal(utilCtrl._formatDateCache.size, 1, 'formatDate must bucket timestamps by minute to maximize cache hit ratio');

    // Sparse capabilities merge
    const sparseCtrl = new BrowserController();
    sparseCtrl.element = { dataset: { fmCapsSparse: '1' } };
    sparseCtrl.capabilitiesValue = { upload: false, share: true };
    const mergedCaps = sparseCtrl.getCapabilities();
    assert.equal(mergedCaps.upload, false);
    assert.equal(mergedCaps.share, true);
    assert.equal(mergedCaps.download, true, 'Sparse capabilities must inherit default true flags');
    assert.equal(mergedCaps.aiEnrich, false, 'Sparse capabilities must inherit default false flags');

    // Breadcrumb a11y
    const crumbEl = createFakeElement('nav');
    utilCtrl.hasBreadcrumbsTarget = true;
    utilCtrl.breadcrumbsTarget = crumbEl;
    utilCtrl.volumeValue = 'local';
    utilCtrl.volumeLabelValue = 'Local';
    utilCtrl.pathValue = 'a/b/c';
    utilCtrl.renderBreadcrumbs([{ label: 'a', path: 'a' }, { label: 'b', path: 'a/b' }, { label: 'c', path: 'a/b/c' }]);
    assert.match(crumbEl.innerHTML, /aria-hidden="true">›<\/span>/);
    assert.match(crumbEl.innerHTML, /aria-current="location"/);
    assert.match(crumbEl.innerHTML, /aria-label="a \/ b \/ c"/);
    assert.equal(crumbEl.dataset.fmSsrPath, 'a/b/c');

    // 9. P0-11 & Gallery split: picker_controller preserves ?v= on /thumb rewrite, rejects %2f, and lazy-splits gallery module
    const pCtrl = new PickerController();
    pCtrl.profileValue = 'default';
    pCtrl.volumeValue = 'local';
    pCtrl.returnTypeValue = 'url';
    pCtrl.previewUrlPrefixValue = '/uploads';
    pCtrl.thumbUrlValue = '/_liveux-file-manager/thumb';
    assert.equal(
        pCtrl.previewSrc('/uploads/hero.jpg?v=999'),
        '/_liveux-file-manager/thumb?profile=default&volume=local&path=hero.jpg&v=999',
        'previewSrc must preserve ?v= cache-buster when rewriting public URL to /thumb',
    );
    assert.equal(
        pCtrl.previewSrc('/uploads/..%2fsecret.jpg'),
        '',
        'previewSrc must reject traversal URLs with percent-encoded slashes',
    );
    assert.equal(
        pCtrl.previewSrc('/uploads/a%2fb.jpg'),
        '/uploads/a%2fb.jpg',
        'previewSrc must NOT decode percent-encoded slashes into /thumb path segments',
    );
    assert.ok(fs.existsSync(path.join(assetsDir, 'dist/js/picker_gallery_module.js')), 'picker_gallery_module.js must be built in assets/dist/js/');
    assert.ok(fs.statSync(path.join(assetsDir, 'dist/controllers/picker_controller.js')).size < 22000, 'Single-picker bundle must stay under 22 KB minified after gallery split');

    // 10. CSS dark-mode token parity & contain-intrinsic-block-size
    const coreCssR8 = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    assert.match(coreCssR8, /contain-intrinsic-block-size:\s*auto 40px;/);
    assert.match(coreCssR8, /contain-intrinsic-block-size:\s*auto 38px;/);
    assert.match(coreCssR8, /\.liveux-fm-tree-row:focus-visible\s*\{\s*position:\s*relative;\s*z-index:\s*1;\s*\}/);
    assert.match(coreCssR8, /\[data-liveux-theme="material"\][\s\S]{0,600}--liveux-fm-accent-border:/);
    assert.match(coreCssR8, /\[data-liveux-theme="daisyui"\][\s\S]{0,900}color-mix\(in srgb, var\(--color-primary/);
});

test('Performance Round 9: race guards, cross-volume clipboard, modal cleanup, token-aware build, lazy lightbox/i18n/CSS slicing', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const urlGuardMod = await import(pathToFileURL(path.join(assetsDir, 'js/url_guard_module.js')).href);
    const uploadModalMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_modal_module.js')).href);
    const lightboxMod = await import(pathToFileURL(path.join(assetsDir, 'js/preview_lightbox_module.js')).href);
    const moveModalMod = await import(pathToFileURL(path.join(assetsDir, 'js/move_modal_module.js')).href);
    const { openFileManagerForQuill } = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/quill_adapter.js')).href);
    const { createGrapesJsAssetManagerConfig } = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/grapesjs_adapter.js')).href);

    // 1. P0: fetchServerPage pre-mints dirRequestToken before lazy import so rapid clicks supersede stale requests
    const ctrl = new BrowserController();
    ctrl.isDisconnected = false;
    ctrl.trashMode = false;
    ctrl.listUrlValue = '/_liveux-file-manager/api/list';
    ctrl.volumeValue = 'local';
    ctrl.pathValue = '';
    ctrl.dirRequestToken = 0;
    let releaseImport;
    ctrl.loadNavigationAsyncModule = () => new Promise((resolve) => {
        releaseImport = () => resolve({
            fetchServerPage: async () => { throw new Error('Stale fetchServerPage must not execute after token advance'); },
        });
    });
    const stalePagePromise = ctrl.fetchServerPage(2);
    assert.equal(ctrl.dirRequestToken, 1, 'fetchServerPage must pre-mint dirRequestToken synchronously');
    ctrl.dirRequestToken = 2; // simulate newer navigation before module resolves
    releaseImport();
    assert.equal(await stalePagePromise, null);

    // 2. P0: toggleTrash double-click cancels pending trash enter; copyToClipboard snapshots volume+kinds
    const trashCtrl = new BrowserController();
    trashCtrl.isDisconnected = false;
    trashCtrl.trashMode = false;
    trashCtrl.navToken = 1;
    let enteredTrash = 0;
    let releaseTrashMod;
    trashCtrl.loadTrashModule = () => new Promise((resolve) => {
        releaseTrashMod = () => resolve({ enterTrashMode: async () => { enteredTrash += 1; } });
    });
    const pEnter = trashCtrl.toggleTrash();
    assert.equal(trashCtrl._pendingTrashEnter, true);
    await trashCtrl.toggleTrash(); // second click cancels pending enter
    assert.equal(trashCtrl._pendingTrashEnter, false);
    releaseTrashMod();
    await pEnter;
    assert.equal(enteredTrash, 0, 'Double-clicking trash during lazy load must cancel pending enterTrashMode');

    // 3. P0: upload_modal_module handles missing uploadQueueTarget gracefully
    const noQueueCtrl = new BrowserController();
    noQueueCtrl.hasUploadQueueTarget = false;
    noQueueCtrl.hasModalBodyTarget = false;
    noQueueCtrl.uploadJobs = [];
    assert.doesNotThrow(() => uploadModalMod.renderUploadQueue(noQueueCtrl));

    // 4. P0: DialogController resolves pendingResolve([]) when dialogTarget is missing, and handles empty <html lang> omitShared=1
    const missingDlg = new DialogController();
    missingDlg.hasDialogTarget = false;
    missingDlg.dialogTarget = null;
    let resolvedMissing = null;
    await missingDlg.handleGlobalOpen({
        detail: {
            profile: 'default',
            resolve: (v) => { resolvedMissing = v; },
        },
    });
    assert.deepEqual(resolvedMissing, [], 'handleGlobalOpen must resolve [] when dialogTarget is absent');

    // 5. P0: PickerController computeViewSignature tracks multiple/variant/preview/maxFiles & url_guard_module exports isSafeRelativePath
    assert.equal(urlGuardMod.isSafeRelativePath('docs/report.pdf'), true);
    assert.equal(urlGuardMod.isSafeRelativePath('../etc/passwd'), false);
    const pSig = new PickerController();
    pSig.hasInputTarget = true;
    pSig.inputTarget = { value: '/uploads/a.jpg', disabled: false };
    pSig.multipleValue = false;
    pSig.variantValue = 'compact';
    pSig.previewValue = true;
    pSig.maxFilesValue = 0;
    const sigA = pSig.computeViewSignature();
    pSig.variantValue = 'card';
    assert.notEqual(pSig.computeViewSignature(), sigA, 'computeViewSignature must detect variant changes');
    pSig.previewValue = false;
    assert.notEqual(pSig.computeViewSignature(), sigA, 'computeViewSignature must detect preview toggle changes');

    // 6. P0: move_modal_module registers timer cleanup on _registerModalCloseCleanup
    const mvCtrl = new BrowserController();
    mvCtrl.isDisconnected = false;
    mvCtrl.volumeValue = 'local';
    mvCtrl.pathValue = '';
    mvCtrl.profileValue = 'default';
    mvCtrl.treeCache = new Map([['local', [{ path: 'sub', name: 'sub', parent: '' }]]]);
    mvCtrl.dirCache = new Map();
    mvCtrl.capabilitiesValue = { move: true, copy: true };
    mvCtrl.i18nValue = { 'actions.move': 'Move', 'actions.cancel': 'Cancel', 'actions.move_verb': 'Move', 'actions.copy_verb': 'Copy', 'modals.location': 'Location', 'modals.target': 'Target' };
    mvCtrl.hasModalBackdropTarget = true;
    mvCtrl.hasModalTitleTarget = true;
    mvCtrl.hasModalBodyTarget = true;
    mvCtrl.modalBackdropTarget = createFakeElement('div');
    mvCtrl.modalTitleTarget = createFakeElement('h6');
    const moveTreeEl = createFakeElement('div');
    const moveBodyEl = createFakeElement('div');
    moveBodyEl.querySelector = (sel) => (sel === '[data-move-tree-box]' ? moveTreeEl : null);
    mvCtrl.modalBodyTarget = moveBodyEl;
    mvCtrl._modalCloseCleanups = new Map();
    moveModalMod.openMoveModal(mvCtrl, ['a.txt'], 'a.txt', false);
    assert.equal(mvCtrl._modalCloseCleanups.has('moveModal:timers'), true, 'openMoveModal must register timer cleanup');
    mvCtrl.closeModal();
    assert.equal(mvCtrl._modalCloseCleanups.size, 0, 'closeModal must invoke and clear modal close cleanups');

    // 7. P0: Quill adapter restores saved selection & strips link format on trailing space; GrapesJS forces multiple=false
    const qOps = [];
    const fakeQuill = {
        root: { isConnected: true },
        getSelection: () => ({ index: 7, length: 0 }),
        getLength: () => 20,
        insertEmbed: (idx, type, val) => qOps.push(['embed', idx, type, val]),
        insertText: (idx, text, fmt, val) => qOps.push(['text', idx, text, fmt, val]),
        setSelection: (idx) => qOps.push(['sel', idx]),
    };
    const prevFm = globalThis.window?.LiveUXFileManager;
    globalThis.window = {
        ...(globalThis.window || {}),
        LiveUXFileManager: { open: async () => [{ url: '/uploads/doc.pdf', name: 'doc.pdf', isImage: false }] },
    };
    try {
        await openFileManagerForQuill(fakeQuill, { multiple: true });
        assert.deepEqual(qOps[0], ['text', 7, 'doc.pdf', 'link', '/uploads/doc.pdf']);
        assert.deepEqual(qOps[1], ['text', 14, ' ', { link: false }, 'user'], 'Quill trailing space must reset link format');
    } finally {
        if (prevFm !== undefined) {
            globalThis.window.LiveUXFileManager = prevFm;
        }
    }
    const grapesCfg = createGrapesJsAssetManagerConfig({ multiple: true });
    let grapesOpenOpts = null;
    const prevFm2 = globalThis.window?.LiveUXFileManager;
    globalThis.window = {
        ...(globalThis.window || {}),
        LiveUXFileManager: {
            open: async (opts) => {
                grapesOpenOpts = opts;
                return [];
            },
        },
    };
    try {
        await grapesCfg.custom.open({});
        assert.equal(grapesOpenOpts?.multiple, false, 'GrapesJS custom asset manager must enforce multiple=false');
    } finally {
        if (prevFm2 !== undefined) {
            globalThis.window.LiveUXFileManager = prevFm2;
        }
    }

    // 8. Paket 3: expandCompactItems derives omitted kind=file and category; prefetchDirectory works without navigation_async_module
    const expCtrl = new BrowserController();
    expCtrl.profileValue = 'default';
    expCtrl.volumeValue = 'local';
    const expanded = expCtrl.expandCompactItems([
        { name: 'hero.webp', size: 100, lastModified: 10 },
        { name: 'clip.mp4', size: 200, lastModified: 20 },
        { name: 'spec.pdf', size: 300, lastModified: 30 },
        { kind: 'folder', name: 'sub', lastModified: 40 },
    ], { download: '/_liveux-file-manager/download', thumb: '/_liveux-file-manager/thumb' }, 'local');
    assert.equal(expanded[0].kind, 'file');
    assert.equal(expanded[0].category, 'image');
    assert.equal(expanded[0].isImage, true);
    assert.equal(expanded[1].category, 'video');
    assert.equal(expanded[2].category, 'doc');
    assert.equal(expanded[3].kind, 'folder');

    const prefCtrl = new BrowserController();
    prefCtrl.isDisconnected = false;
    prefCtrl.trashMode = false;
    prefCtrl.listUrlValue = '/_liveux-file-manager/api/list';
    prefCtrl.profileValue = 'default';
    prefCtrl.volumeValue = 'local';
    prefCtrl.dirCache = new Map();
    prefCtrl.dirMeta = new Map();
    prefCtrl.dirEtags = new Map();
    prefCtrl.loadNavigationAsyncModule = () => { throw new Error('Hover prefetch must NOT import navigation_async_module.js'); };
    const prevFetch = globalThis.fetch;
    globalThis.fetch = async () => ({
        ok: true,
        headers: { get: () => '"etag-pref"' },
        json: async () => ({ ok: true, volume: 'local', path: 'docs', items: [{ name: 'a.pdf', size: 10, lastModified: 1 }], urlBases: { download: '/d', thumb: '/t' } }),
    });
    try {
        await prefCtrl.prefetchDirectory('local', 'docs');
        assert.equal(prefCtrl.dirCache.has('local::docs'), true);
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 9. Paket 4: Lazy lightbox chrome hydration + CSS theme/overlay slicing + picker.html.twig zero static inline style=
    const lbCtrl = new BrowserController();
    lbCtrl.hasLightboxTarget = true;
    lbCtrl.lightboxTarget = createFakeElement('div');
    lbCtrl.hasLightboxStageTarget = false;
    lbCtrl.i18nValue = { 'actions.preview': 'Preview', 'preview.prev': 'Prev', 'preview.next': 'Next', 'preview.zoom_out': '-', 'preview.zoom_reset': '100%', 'preview.zoom_in': '+', 'actions.close': 'Close' };
    lbCtrl.currentDisplayedItems = [{ kind: 'file', name: 'a.png', path: 'a.png', extension: 'png', isImage: true, url: '/uploads/a.png' }];
    lightboxMod.openPreview(lbCtrl, 'a.png');
    assert.match(lbCtrl.lightboxTarget.innerHTML, /data-lb-nav="prev"/, 'preview_lightbox_module must hydrate lightbox chrome lazily');
    assert.match(lbCtrl.lightboxTarget.innerHTML, /data-lb-zoom="in"/);

    assert.ok(fs.existsSync(path.join(assetsDir, 'dist/styles/browser-overlays.css')), 'dist/styles/browser-overlays.css must be built');
    for (const theme of ['tailwind', 'shadcn', 'flowbite', 'daisyui', 'tabler', 'preline', 'material']) {
        assert.ok(fs.existsSync(path.join(assetsDir, `dist/styles/themes/${theme}.css`)), `dist/styles/themes/${theme}.css must be built`);
    }
    const browserCssR9 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const overlaysCssR9 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser-overlays.css'), 'utf8');
    const pickerCssR9 = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');
    assert.ok(browserCssR9.length < 60000, `dist/styles/browser.css should be <60 KB minified (got ${browserCssR9.length} B)`);
    assert.ok(pickerCssR9.length < 17000, `dist/styles/picker.css should be <17 KB minified (got ${pickerCssR9.length} B)`);
    assert.doesNotMatch(browserCssR9, /\.liveux-fm-modal-backdrop\b/, 'browser.css must offload modal rules to browser-overlays.css');
    assert.match(overlaysCssR9, /\.liveux-fm-modal-backdrop\b/, 'browser-overlays.css must contain modal backdrop rules');
    assert.doesNotMatch(browserCssR9, /\[data-liveux-theme=tailwind\]/, 'browser.css must offload branded themes to styles/themes/*.css');
    assert.doesNotMatch(pickerCssR9, /\[data-liveux-theme=tailwind\]/, 'picker.css must offload branded themes to styles/themes/*.css');
    assert.match(pickerCssR9, /:where\(\.liveux-fm-picker\)\s+\.liveux-fm-btn\b/, 'picker.css must lower scoped selector specificity with :where(.liveux-fm-picker)');
    const coreCssR9 = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    assert.match(coreCssR9, /--liveux-fm-card-aspect-factor/, 'core.css must scale contain-intrinsic-block-size by --liveux-fm-card-aspect-factor');
    const pickerTwigR9 = fs.readFileSync(path.resolve(assetsDir, '../templates/form/picker.html.twig'), 'utf8');
    assert.doesNotMatch(pickerTwigR9, /\bstyle="/, 'picker.html.twig must contain zero static inline style attributes for strict CSP');
});

test('Performance Round 10: upload_deny:[], lazy theme_css/dialog_runtime/sidebar_async splits, parallel remember_last_dir, native progress quota, breadcrumb delegation & CSS/SSR cuts', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const uploadEngineMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);
    const themeCssMod = await import(pathToFileURL(path.join(assetsDir, 'js/theme_css_module.js')).href);

    // 1. Paket 1 P0: explicit upload_deny: [] overrides default deny list when hasUploadDenyValue === true
    const makeDenyCtrl = (hasVal) => {
        const c = new BrowserController();
        c.isDisconnected = false;
        c.volumeValue = 'local';
        c.hasUploadDenyValue = hasVal;
        c.uploadDenyValue = [];
        c.uploadAllowValue = [];
        c.uploadMaxSizeValue = 0;
        c.uploadJobs = [];
        c.i18nValue = { 'errors.file_type_denied': 'Denied: %name%' };
        c.shouldUseDirectUpload = () => false;
        c.getEffectiveMaxUploadForVolume = () => ({ bytes: 0, label: '' });
        c.checkClientImageConstraints = async () => null;
        c.renderUploadQueue = () => {};
        c.pumpUploadQueue = () => {};
        c.showStatus = () => {};
        return c;
    };
    const explicitEmptyDeny = makeDenyCtrl(true);
    await uploadEngineMod.enqueueFiles(explicitEmptyDeny, [{ name: 'script.js', size: 12, type: 'application/javascript' }], '');
    assert.equal(explicitEmptyDeny.uploadJobs[0]?.status, 'queued', 'Explicit upload_deny:[] must not fall back to DEFAULT_UPLOAD_DENY');
    const omittedDeny = makeDenyCtrl(false);
    await uploadEngineMod.enqueueFiles(omittedDeny, [{ name: 'evil.php', size: 12, type: 'application/x-php' }], '');
    assert.equal(omittedDeny.uploadJobs[0]?.status, 'error', 'Omitted upload_deny must still enforce DEFAULT_UPLOAD_DENY');

    // 2. Paket 1 P0: shared theme_css_module recognizes all 8 lazy built-in themes including unstyled
    assert.equal(themeCssMod.LAZY_BUILTIN_THEMES.has('unstyled'), true);
    assert.equal(themeCssMod.LAZY_BUILTIN_THEMES.has('tailwind'), true);
    assert.equal(themeCssMod.LAZY_BUILTIN_THEMES.has('bootstrap5'), false);
    assert.equal(themeCssMod.LAZY_BUILTIN_THEMES.has('kurumsal'), false);

    // 3. Paket 1 P0: native <progress> quota bar support in renderQuota() + zero inline style= in _sidebar.html.twig
    const qCtrl = new BrowserController();
    const progEl = createFakeElement('progress');
    progEl.tagName = 'PROGRESS';
    progEl.max = 100;
    progEl.value = 0;
    qCtrl.hasQuotaBoxTarget = true;
    qCtrl.quotaBoxTarget = createFakeElement('button');
    qCtrl.hasQuotaBarTarget = true;
    qCtrl.quotaBarTarget = progEl;
    qCtrl.hasQuotaTextTarget = true;
    qCtrl.quotaTextTarget = createFakeElement('span');
    qCtrl.hasQuotaPercentTarget = true;
    qCtrl.quotaPercentTarget = createFakeElement('span');
    qCtrl.renderQuota({ enabled: true, percent: 82.4, usedFormatted: '82 MB', maxFormatted: '100 MB' });
    assert.equal(progEl.value, 82.4);
    assert.equal(progEl.classList.contains('is-warning'), true);
    const sidebarTwigR10 = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_sidebar.html.twig'), 'utf8');
    assert.match(sidebarTwigR10, /<progress\b[^>]*liveux-fm-quota-meter/, '_sidebar.html.twig must render native <progress> quota meter');
    assert.doesNotMatch(sidebarTwigR10, /\bstyle="/, '_sidebar.html.twig must contain zero inline style attributes');

    // 4. Paket 3: DialogController split (<15 KB min, 0ms fetch overlap) + PickerController _lastDisabled caching & theme_css_module
    const distDialogJs = fs.readFileSync(path.join(assetsDir, 'dist/controllers/dialog_controller.js'), 'utf8');
    assert.ok(distDialogJs.length < 15000, `dist/controllers/dialog_controller.js should be <15 KB min after runtime split (got ${distDialogJs.length} B)`);
    assert.ok(fs.existsSync(path.join(assetsDir, 'dist/js/dialog_runtime_module.js')), 'dist/js/dialog_runtime_module.js must be built');
    assert.ok(fs.existsSync(path.join(assetsDir, 'dist/js/sidebar_async_module.js')), 'dist/js/sidebar_async_module.js must be built');
    assert.ok(fs.existsSync(path.join(assetsDir, 'dist/js/theme_css_module.js')), 'dist/js/theme_css_module.js must be built');

    const pCtrlR10 = new PickerController();
    let qsaCalls = 0;
    pCtrlR10.element = { querySelectorAll: () => { qsaCalls += 1; return []; } };
    pCtrlR10.hasInputTarget = true;
    pCtrlR10.inputTarget = { value: '/uploads/a.jpg', disabled: false, type: 'hidden', setAttribute() {}, removeAttribute() {} };
    pCtrlR10.hasClearBtnTarget = false;
    pCtrlR10.hasDropzoneTarget = false;
    pCtrlR10.hasFileLabelTarget = false;
    pCtrlR10.hasSinglePreviewTarget = false;
    pCtrlR10.renderSinglePreview();
    pCtrlR10.renderSinglePreview();
    assert.equal(qsaCalls, 1, 'renderSinglePreview must cache _lastDisabled and avoid repeated querySelectorAll');

    // 5. Paket 3 & 4: Breadcrumb delegation (zero per-crumb data-action in renderBreadcrumbs & _topbar.html.twig)
    const crumbCtrl = new BrowserController();
    const crumbNav = createFakeElement('nav');
    crumbCtrl.hasBreadcrumbsTarget = true;
    crumbCtrl.breadcrumbsTarget = crumbNav;
    crumbCtrl.volumeValue = 'local';
    crumbCtrl.volumeLabelValue = 'Local';
    crumbCtrl.pathValue = 'a/b/c';
    crumbCtrl.renderBreadcrumbs([{ label: 'a', path: 'a' }, { label: 'b', path: 'a/b' }, { label: 'c', path: 'a/b/c' }]);
    assert.doesNotMatch(crumbNav.innerHTML, /\bdata-action=/, 'renderBreadcrumbs must rely on delegated breadcrumb listeners');
    const topbarTwigR10 = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_topbar.html.twig'), 'utf8');
    assert.doesNotMatch(topbarTwigR10, /crumbDropActions/, '_topbar.html.twig must rely on delegated breadcrumb listeners');

    // 6. Paket 4: CSS extra slicing (unstyled.css, upload queue, inspector content, rgba->hex8) & SSR elisions
    assert.ok(fs.existsSync(path.join(assetsDir, 'dist/styles/themes/unstyled.css')), 'dist/styles/themes/unstyled.css must be built');
    const browserCssR10 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const overlaysCssR10 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser-overlays.css'), 'utf8');
    const pickerCssR10 = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');
    assert.doesNotMatch(browserCssR10, /\[data-liveux-theme=unstyled\]/, 'browser.css must offload unstyled theme to styles/themes/unstyled.css');
    assert.doesNotMatch(pickerCssR10, /\[data-liveux-theme=unstyled\]/, 'picker.css must offload unstyled theme to styles/themes/unstyled.css');
    assert.doesNotMatch(browserCssR10, /\.liveux-fm-upload-queue-head\b/, 'browser.css must offload upload queue styles to browser-overlays.css');
    assert.match(overlaysCssR10, /\.liveux-fm-upload-queue-head\b/, 'browser-overlays.css must contain upload queue styles');
    assert.match(overlaysCssR10, /--liveux-fm-overlays-css:\s*1/, 'browser-overlays.css must expose --liveux-fm-overlays-css sentinel');
    assert.doesNotMatch(browserCssR10, /--liveux-fm-core-css/, 'browser.css must strip --liveux-fm-core-css sentinel');
    const dialogHostTwigR10 = fs.readFileSync(path.resolve(assetsDir, '../templates/components/DialogHost.html.twig'), 'utf8');
    assert.match(dialogHostTwigR10, /safeZIndex != 1050/, 'DialogHost.html.twig must elide default z-index-value=1050');
    const browserTwigR10 = fs.readFileSync(path.resolve(assetsDir, '../templates/components/Browser.html.twig'), 'utf8');
    assert.match(browserTwigR10, /if this\.profile != 'default'/, 'Browser.html.twig must elide default profile-value');
    assert.match(browserTwigR10, /this\.shouldEmitInitialUrlBases/, 'Browser.html.twig must guard initial-url-bases-value');
});

test('Performance Round 11: CSS slicing, single-pass escapeHtml, lazy _loadLazy flags, pagination split & SSR trims', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const urlGuard = await import(pathToFileURL(path.join(assetsDir, 'js/url_guard_module.js')).href);

    // 1. url_guard_module single-pass escapeHtml & _isSafeHttpOrPathTrimmed behavior
    assert.equal(urlGuard.escapeHtml('plain-file_01.jpg'), 'plain-file_01.jpg');
    assert.equal(urlGuard.escapeHtml(`<a href="x" title='y'>&</a>`), '&lt;a href=&quot;x&quot; title=&#39;y&#39;&gt;&amp;&lt;/a&gt;');
    assert.equal(urlGuard.isSafeUrl('/uploads/photo.jpg'), true);
    assert.equal(urlGuard.isSafeUrl('javascript:alert(1)'), false);
    assert.equal(urlGuard.isSafeUrl('/uploads/%20.env'), false);

    // 2. Paket 1 CSS P0: native <progress> uses --liveux-fm-quota-fill & separate vendor pseudo-elements; lazy themes have zero @keyframes
    const browserCssR11 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const overlaysCssR11 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser-overlays.css'), 'utf8');
    const dialogCssR11 = fs.readFileSync(path.join(assetsDir, 'dist/styles/dialog.css'), 'utf8');
    const tailwindCssR11 = fs.readFileSync(path.join(assetsDir, 'dist/styles/themes/tailwind.css'), 'utf8');
    const unstyledCssR11 = fs.readFileSync(path.join(assetsDir, 'dist/styles/themes/unstyled.css'), 'utf8');
    assert.match(browserCssR11, /--liveux-fm-quota-fill/, 'browser.css must use --liveux-fm-quota-fill for cross-browser <progress> fill');
    assert.match(browserCssR11, /::-webkit-progress-value/, 'browser.css must style ::-webkit-progress-value separately');
    assert.match(browserCssR11, /::-moz-progress-bar/, 'browser.css must style ::-moz-progress-bar separately');
    assert.doesNotMatch(tailwindCssR11, /@keyframes/, 'lazy theme CSS must strip unused @keyframes');
    assert.match(unstyledCssR11, /liveux-fm-restore-banner/, 'unstyled.css must include restore-banner styling');
    assert.match(browserCssR11, /\.liveux-fm-restore-banner\b/, 'browser.css must retain restore-banner to avoid startup FOUC and eager overlay CSS download');
    assert.doesNotMatch(browserCssR11, /\.liveux-fm-marquee\b/, 'browser.css must offload marquee styles to browser-overlays.css');
    assert.doesNotMatch(browserCssR11, /\.liveux-fm-tags\b/, 'browser.css must offload tags styles to browser-overlays.css');
    assert.doesNotMatch(overlaysCssR11, /\.liveux-fm-restore-banner\b/, 'browser-overlays.css must NOT contain restore-banner (owned by browser.css)');
    assert.match(overlaysCssR11, /\.liveux-fm-marquee\b/, 'browser-overlays.css must contain marquee styles');
    assert.match(browserCssR11, /dialog\.liveux-fm-dialog\[data-mode=offcanvas\] \.liveux-fm-shell/, 'browser.css must own inner-browser dialog offcanvas shell rule');

    // 3. Paket 3: _loadLazy skips overlayCss & i18n for navigation_async_module and keyboard_module; t() fast-path & renderFolderSvg cache
    const bCtrl = new BrowserController();
    let overlayLoads = 0;
    let i18nLoads = 0;
    bCtrl.ensureOverlayCssLoaded = () => { overlayLoads += 1; return Promise.resolve(); };
    bCtrl.ensureFullI18nLoaded = () => { i18nLoads += 1; return Promise.resolve(); };
    bCtrl.i18nUrlValue = '/_liveux-file-manager/api/i18n?locale=en';
    await bCtrl.loadKeyboardModule();
    await bCtrl.loadNavigationAsyncModule();
    assert.equal(overlayLoads, 0, 'keyboard and navigation_async modules must NOT trigger overlay CSS load');
    assert.equal(i18nLoads, 0, 'keyboard and navigation_async modules must NOT trigger full i18n fetch');

    bCtrl.i18nValue = { 'ui.cache_hit': 'Cached', 'footer.selected_multi': '%count% items' };
    assert.equal(bCtrl.t('ui.cache_hit'), 'Cached');
    assert.equal(bCtrl.t('footer.selected_multi', { count: 4 }), '4 items');

    bCtrl.iconSetValue = { builtin: 'classic', defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    bCtrl.iconSetNameValue = 'classic';
    const svg1 = bCtrl.renderFolderSvg(22, '#2563eb', false, null);
    const svg2 = bCtrl.renderFolderSvg(22, '#2563eb', false, null);
    assert.equal(svg1, svg2);
    assert.ok(bCtrl._folderSvgCache && bCtrl._folderSvgCache.size === 1, 'renderFolderSvg must memoize rendered wrapper HTML');

    // Multi-page pager renders cleanly via navigation_async_module
    const pagerGroup = createFakeElement('div');
    bCtrl.hasPagerGroupTarget = true;
    bCtrl.pagerGroupTarget = pagerGroup;
    bCtrl.perPageValue = 24;
    bCtrl.localeValue = 'en';
    bCtrl.updatePagination(50, 1, 3);
    assert.match(pagerGroup.innerHTML, /data-go-page="2"/, 'Multi-page pagination must render page controls via navigation_async_module');
    bCtrl.updatePagination(5, 1, 1);
    assert.equal(pagerGroup.innerHTML, '', 'Single-page pagination fast-path must clear pagerGroup synchronously');

    // 4. Paket 3: PickerController single-pass isDisabled per syncView
    const pCtrl = new PickerController();
    let disabledChecks = 0;
    pCtrl.isDisabled = () => { disabledChecks += 1; return false; };
    pCtrl.hasInputTarget = true;
    pCtrl.inputTarget = { value: '/uploads/pic.png', disabled: false, type: 'hidden', setAttribute() {}, removeAttribute() {} };
    pCtrl.hasClearBtnTarget = false;
    pCtrl.hasDropzoneTarget = false;
    pCtrl.hasFileLabelTarget = false;
    pCtrl.hasSinglePreviewTarget = false;
    pCtrl.multipleValue = false;
    pCtrl.variantValue = 'compact';
    pCtrl.previewValue = true;
    pCtrl.maxFilesValue = 0;
    pCtrl.syncView(true);
    assert.equal(disabledChecks, 1, 'PickerController.syncView must compute isDisabled() at most once per sync');

    // 5. Paket 4: SSR template trims (no dead utilities, no data-folder-style, elided default attributes)
    const layoutTwigR11 = fs.readFileSync(path.resolve(assetsDir, '../templates/base/layout.html.twig'), 'utf8');
    const footerTwigR11 = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_footer.html.twig'), 'utf8');
    const pickerTwigR11 = fs.readFileSync(path.resolve(assetsDir, '../templates/form/picker.html.twig'), 'utf8');
    assert.doesNotMatch(layoutTwigR11, /data-folder-style=/, 'layout.html.twig must omit unused data-folder-style attribute');
    assert.doesNotMatch(footerTwigR11, /liveux-fm-d-flex/, '_footer.html.twig must inline flex styles in .liveux-fm-footer-pager');
    assert.match(pickerTwigR11, /color_scheme\|default\('auto'\) != 'auto'/, 'picker.html.twig must elide default data-fm-color-scheme="auto"');
});

test('Performance Round 12: P0 CSS/FOUC/sidebar/dialog fixes, builtin_icons & dialog_runtime splits, CSP & a11y', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const navAsync = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const dialogRuntime = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
    const builtinIcons = await import(pathToFileURL(path.join(assetsDir, 'js/builtin_icons_module.js')).href);

    // 1. Dist artifacts: builtin_icons_module built, dialog_controller drops eager css_sanitizer import, CSS overlay-rtl-extras moved
    assert.ok(fs.existsSync(path.join(assetsDir, 'dist/js/builtin_icons_module.js')), 'dist/js/builtin_icons_module.js must be built');
    assert.ok(builtinIcons.EXTRA_BUILTIN_FOLDER_BODIES.windows11 && typeof builtinIcons.synthesizeExtraBuiltinFileBody === 'function');
    const distDialogCtrl = fs.readFileSync(path.join(assetsDir, 'dist/controllers/dialog_controller.js'), 'utf8');
    assert.doesNotMatch(distDialogCtrl, /css_sanitizer_module\.js/, 'dialog_controller.js must not eagerly import css_sanitizer_module.js');
    assert.equal(typeof dialogRuntime.sanitizeHtmlFragment, 'function');
    assert.equal(typeof dialogRuntime.hasUnsafeCssValue, 'function');

    const browserCssR12 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const overlaysCssR12 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser-overlays.css'), 'utf8');
    const pickerCssR12 = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');
    assert.match(browserCssR12, /\.liveux-fm-restore-banner\b/, 'browser.css must include .liveux-fm-restore-banner');
    assert.doesNotMatch(browserCssR12, /\.liveux-fm-ctx-item:focus-visible/, 'browser.css must offload overlay focus-visible rules to browser-overlays.css');
    assert.match(overlaysCssR12, /\.liveux-fm-ctx-item:focus-visible/, 'browser-overlays.css must contain overlay focus-visible rules');
    assert.match(overlaysCssR12, /\[data-lb-nav\]/, 'browser-overlays.css must contain RTL lightbox nav overrides');
    assert.match(pickerCssR12, /\.liveux-fm-picker-preview-img\b/, 'picker.css must include CSP-safe preview image class');

    // 2. BrowserController P0 fixes: onDialogCancel desktop sidebar preservation, normalizeTreeFolders string compaction, disconnected showStatus, _fileTypeSvgCache
    const bCtrl = new BrowserController();
    let mobileCloseCalls = 0;
    bCtrl.isMobileSidebarOpen = () => false;
    bCtrl.closeMobileSidebar = () => { mobileCloseCalls += 1; };
    bCtrl.isLightboxOpen = () => false;
    bCtrl.isModalOpen = () => false;
    bCtrl.hasContextMenuTarget = false;
    bCtrl.hasSettingsPopoverTarget = false;
    const cancelEv = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    bCtrl.onDialogCancel(cancelEv);
    assert.equal(mobileCloseCalls, 0, 'onDialogCancel must NOT close desktop sidebar when mobile drawer is closed');
    assert.equal(cancelEv.defaultPrevented, false);

    const expandedTree = bCtrl.normalizeTreeFolders(['docs/2026', { path: 'docs/pinned', pinned: true }]);
    assert.equal(expandedTree.length, 2);
    assert.equal(expandedTree[0].path, 'docs/2026');
    assert.equal(expandedTree[0].name, '2026');
    assert.equal(expandedTree[0].parent, 'docs');
    assert.equal(expandedTree[0].pinned, false);
    assert.equal(expandedTree[1].path, 'docs/pinned');
    assert.equal(expandedTree[1].pinned, true);

    const statusEl = createFakeElement('div');
    bCtrl.hasStatusMsgTarget = true;
    bCtrl.statusMsgTarget = statusEl;
    bCtrl.isDisconnected = true;
    bCtrl.showStatus('Should not write');
    assert.equal(statusEl.textContent, '', 'showStatus must no-op after controller disconnect');

    bCtrl.iconSetValue = { builtin: 'classic', defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    bCtrl.iconSetNameValue = 'classic';
    const fileSvg1 = bCtrl.renderFileTypeSvg({ name: 'report.pdf', extension: 'pdf', category: 'pdf' }, 24);
    const fileSvg2 = bCtrl.renderFileTypeSvg({ name: 'other.pdf', extension: 'pdf', category: 'pdf' }, 24);
    assert.equal(fileSvg1, fileSvg2);
    assert.ok(bCtrl._fileTypeSvgCache && bCtrl._fileTypeSvgCache.size === 1, 'renderFileTypeSvg must memoize by icon/extension/size');

    // 3. navigation_async_module setRestoringLocationBanner must NOT trigger overlay CSS load
    let restoreOverlayLoads = 0;
    const fakeShell = createFakeElement('div');
    fakeShell.querySelector = () => null;
    const restoreCtrl = {
        shellTarget: fakeShell,
        element: fakeShell,
        ensureOverlayCssLoaded: () => { restoreOverlayLoads += 1; return Promise.resolve(); },
        t: () => 'Restoring...',
    };
    const origDoc = globalThis.document;
    globalThis.document = {
        createElement: (tag) => createFakeElement(tag),
    };
    try {
        navAsync.setRestoringLocationBanner(restoreCtrl, true);
    } finally {
        globalThis.document = origDoc;
    }
    assert.equal(restoreOverlayLoads, 0, 'setRestoringLocationBanner must NOT load browser-overlays.css');

    // 4. PickerController strict CSP (no inline style= in renderSinglePreview)
    const pCtrl = new PickerController();
    pCtrl.multipleValue = false;
    pCtrl.variantValue = 'dropzone';
    pCtrl.previewValue = true;
    pCtrl.thumbUrlValue = '/_liveux-file-manager/thumb?profile=default&volume=local';
    pCtrl.previewUrlPrefixValue = '/uploads';
    pCtrl.hasInputTarget = true;
    pCtrl.inputTarget = { value: '/uploads/hero.jpg', disabled: false, type: 'hidden' };
    const singleTarget = createFakeElement('div');
    pCtrl.hasSinglePreviewTarget = true;
    pCtrl.singlePreviewTarget = singleTarget;
    pCtrl.renderSinglePreview(false);
    assert.doesNotMatch(singleTarget.innerHTML, /\sstyle=/i, 'PickerController.renderSinglePreview must not emit inline style attributes');
    assert.match(singleTarget.innerHTML, /liveux-fm-picker-preview-img/, 'PickerController.renderSinglePreview must style image via CSS classes');

    // 5. Templates a11y landmarks & aria-pressed attributes
    const sidebarTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_sidebar.html.twig'), 'utf8');
    const inspectorTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_inspector.html.twig'), 'utf8');
    const topbarTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_topbar.html.twig'), 'utf8');
    const dialogHostTwig = fs.readFileSync(path.resolve(assetsDir, '../templates/components/DialogHost.html.twig'), 'utf8');
    assert.match(sidebarTwig, /<aside[^>]*aria-label=/, '_sidebar.html.twig <aside> must expose aria-label');
    assert.match(sidebarTwig, /role="tree"[^>]*aria-label=/, '_sidebar.html.twig tree container must expose aria-label');
    assert.match(inspectorTwig, /<aside[^>]*aria-label=/, '_inspector.html.twig <aside> must expose aria-label');
    assert.match(topbarTwig, /aria-pressed="false"[^>]*target="recursiveSearchBtn"/, '_topbar.html.twig recursiveSearchBtn must expose aria-pressed');
    assert.match(dialogHostTwig, /<dialog[^>]*aria-label=/, 'DialogHost.html.twig <dialog> must expose aria-label');
});

test('Performance Round 13: single-overlay Escape, defaultVolume, i18n backoff, strict CSP/a11y, crud_modals split, zero-reflow dialog CSS, trash prefetch & CSS/SSR cuts', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const urlGuardMod = await import(pathToFileURL(path.join(assetsDir, 'js/url_guard_module.js')).href);
    const dialogRuntime = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
    const trashMod = await import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href);
    const clipMod = await import(pathToFileURL(path.join(assetsDir, 'js/clipboard_bulk_module.js')).href);

    // 1. Paket 1B: onDialogCancel closes strictly ONE innermost overlay per Escape
    const escCtrl = new BrowserController();
    let ctxClosed = 0;
    let settingsClosed = 0;
    let modalClosed = 0;
    escCtrl.isContextMenuOpen = () => ctxClosed === 0;
    escCtrl.isSettingsPopoverOpen = () => settingsClosed === 0;
    escCtrl.isModalOpen = () => modalClosed === 0;
    escCtrl.isLightboxOpen = () => false;
    escCtrl.isMobileSidebarOpen = () => false;
    escCtrl.hideContextMenu = () => { ctxClosed += 1; };
    escCtrl.closeSettingsPopover = () => { settingsClosed += 1; };
    escCtrl.closeModal = () => { modalClosed += 1; };
    const ev1 = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    escCtrl.onDialogCancel(ev1);
    assert.equal(ev1.defaultPrevented, true);
    assert.deepEqual([ctxClosed, settingsClosed, modalClosed], [1, 0, 0], 'First Escape must close only context menu');
    escCtrl.onDialogCancel(ev1);
    assert.deepEqual([ctxClosed, settingsClosed, modalClosed], [1, 1, 0], 'Second Escape must close only settings popover');
    escCtrl.onDialogCancel(ev1);
    assert.deepEqual([ctxClosed, settingsClosed, modalClosed], [1, 1, 1], 'Third Escape must close only modal');

    // 2. Paket 1B: getAvailableVolumeNames prefers DOM volume order over current volumeValue
    const volCtrl = new BrowserController();
    volCtrl.volumeValue = 's3';
    volCtrl.hasVolumeSelectTarget = true;
    volCtrl.volumeSelectTarget = { options: [{ value: 'local' }, { value: 's3' }] };
    volCtrl.hasTreeTarget = false;
    assert.equal(volCtrl.getAvailableVolumeNames().values().next().value, 'local', 'First profile volume must come from DOM volumeSelect before volumeValue');

    // 3. Paket 1B: ensureFullI18nLoaded enforces 30s retry backoff after failure
    const i18nCtrl = new BrowserController();
    i18nCtrl.i18nUrlValue = '/_liveux-file-manager/api/i18n?locale=en';
    i18nCtrl.localeValue = 'r13_fail_loc';
    i18nCtrl.profileValue = 'r13_fail_prof';
    i18nCtrl.isDisconnected = false;
    let i18nFetches = 0;
    const origFetchR13 = globalThis.fetch;
    globalThis.fetch = async () => {
        i18nFetches += 1;
        return { ok: false, status: 500, json: async () => null };
    };
    try {
        await i18nCtrl.ensureFullI18nLoaded();
        await i18nCtrl.ensureFullI18nLoaded();
        assert.equal(i18nFetches, 1, 'Failed /api/i18n must back off for 30s instead of hammering on every click');
    } finally {
        globalThis.fetch = origFetchR13;
    }

    // 4. Paket 1B: syncDialogFromInnerBrowser syncs data-fm-color-scheme before mount
    const fakeDlg = createFakeElement('dialog');
    const fakeRoot = createFakeElement('div');
    fakeRoot.setAttribute('data-fm-color-scheme', 'light');
    fakeRoot.setAttribute('data-liveux--file-manager-bundle--browser-profile-value', 'r13_scheme_prof');
    dialogRuntime.syncDialogFromInnerBrowser(fakeDlg, fakeRoot, '', '');
    assert.equal(fakeDlg.getAttribute('data-fm-color-scheme'), 'light', 'syncDialogFromInnerBrowser must copy profile color scheme onto <dialog>');

    // 5. Paket 1B: Strict CSP & a11y checks across templates & JS modules
    const browserTwigR13 = fs.readFileSync(path.resolve(assetsDir, '../templates/components/Browser.html.twig'), 'utf8');
    const layoutTwigR13 = fs.readFileSync(path.resolve(assetsDir, '../templates/base/layout.html.twig'), 'utf8');
    const pickerTwigR13 = fs.readFileSync(path.resolve(assetsDir, '../templates/form/picker.html.twig'), 'utf8');
    const pickerGallerySrc = fs.readFileSync(path.join(assetsDir, 'js/picker_gallery_module.js'), 'utf8');
    const ctxModSrc = fs.readFileSync(path.join(assetsDir, 'js/context_menu_module.js'), 'utf8');
    assert.doesNotMatch(browserTwigR13, /\bstyle="/, 'Browser.html.twig must contain zero inline style attributes');
    assert.doesNotMatch(layoutTwigR13, /\bstyle="/, 'layout.html.twig must contain zero inline style attributes');
    assert.doesNotMatch(pickerGallerySrc, /\bstyle="/, 'picker_gallery_module.js must contain zero inline style attributes');
    assert.match(pickerTwigR13, /reservedHiddenAttrs/, 'picker.html.twig must guard reserved hidden input attributes');
    assert.match(pickerTwigR13, /reservedTextAttrs/, 'picker.html.twig must guard reserved text input attributes');
    assert.match(ctxModSrc, /role="menuitem"/, 'context_menu_module.js must emit role="menuitem"');
    assert.match(ctxModSrc, /role="separator"/, 'context_menu_module.js must emit role="separator"');
    assert.match(ctxModSrc, /aria-haspopup="menu"/, 'context_menu_module.js must expose aria-haspopup="menu" on submenu triggers');

    // 6. Paket 3: shared waitForStylesheetLink, crud_modals_module drops ui_icons_module, zero-reflow DialogController.isBrowserCssLoaded
    assert.equal(typeof urlGuardMod.waitForStylesheetLink, 'function');
    const distCrudMod = fs.readFileSync(path.join(assetsDir, 'dist/js/crud_modals_module.js'), 'utf8');
    assert.doesNotMatch(distCrudMod, /ui_icons_module\.js/, 'crud_modals_module.js must NOT import the 6.8 KB ui_icons_module.js');

    const dlgCssCtrl = new DialogController();
    const prevDocR13 = globalThis.document;
    const prevWinR13 = globalThis.window;
    let computedStyleCalls = 0;
    globalThis.document = {
        documentElement: {},
        querySelectorAll: () => [{ getAttribute: () => '/assets/liveux/file-manager-bundle/styles/dialog-abc.css' }],
    };
    globalThis.window = {
        getComputedStyle: () => {
            computedStyleCalls += 1;
            return { getPropertyValue: () => '' };
        },
    };
    try {
        assert.equal(dlgCssCtrl.isBrowserCssLoaded(), false);
        assert.equal(computedStyleCalls, 0, 'isBrowserCssLoaded must skip getComputedStyle() when split dialog.css <link> is present');
    } finally {
        globalThis.document = prevDocR13;
        globalThis.window = prevWinR13;
    }

    // 7. Paket 3: trash_module consumes prefetched response without duplicate fetch; O(depth) pruneClipboardPaths
    const tCtrl = new BrowserController();
    tCtrl.isDisconnected = false;
    tCtrl.trashUrlValue = '/_liveux-file-manager/api/trash';
    tCtrl.profileValue = 'default';
    tCtrl.volumeValue = 'local';
    tCtrl.selectedMap = new Map();
    tCtrl.hasContentAreaTarget = true;
    tCtrl.contentAreaTarget = createFakeElement('div');
    tCtrl.syncTrashUi = () => {};
    tCtrl.syncNavButtons = () => {};
    tCtrl.setLoading = () => {};
    tCtrl.renderQuota = () => {};
    tCtrl.i18nValue = { 'trash.title': 'Trash', 'trash.empty': 'Empty', 'trash.back': 'Back' };
    const preAc = new AbortController();
    tCtrl.trashAbortController = preAc;
    let extraTrashFetches = 0;
    globalThis.fetch = async () => { extraTrashFetches += 1; return { ok: true, json: async () => ({ ok: true, entries: [] }) }; };
    try {
        await trashMod.enterTrashMode(tCtrl, {
            controller: preAc,
            promise: Promise.resolve({ ok: true, json: async () => ({ ok: true, entries: [] }) }),
        });
        assert.equal(extraTrashFetches, 0, 'enterTrashMode must consume prefetched /api/trash response without firing a 2nd fetch');
    } finally {
        globalThis.fetch = origFetchR13;
    }

    const clipCtrl = {
        volumeValue: 'local',
        clipboard: { mode: 'move', volume: 'local', paths: ['a/b/c.txt', 'a/b/d.txt', 'x/y.txt'] },
        syncSelectionUi() {},
    };
    clipMod.pruneClipboardPaths(clipCtrl, ['a/b'], 'local');
    assert.deepEqual(clipCtrl.clipboard.paths, ['x/y.txt'], 'pruneClipboardPaths must remove descendant paths via O(depth) lookup');

    // 8. Paket 3 & 4: extractZip default=false, renderFileTypeSvg keys by builtinName, and CSS slicing budgets
    const capCtrl = new BrowserController();
    capCtrl.element = { dataset: { fmCapsSparse: '1' } };
    capCtrl.capabilitiesValue = {};
    assert.equal(capCtrl.getCapabilities().extractZip, false, 'DEFAULT_CAPABILITIES.extractZip must default to false matching PHP');

    capCtrl.iconSetValue = {};
    capCtrl.iconSetNameValue = 'classic';
    const ftClassic = capCtrl.renderFileTypeSvg('pdf', 24);
    capCtrl.iconSetNameValue = 'windows11';
    const ftWin = capCtrl.renderFileTypeSvg('pdf', 24);
    assert.notEqual(ftClassic, ftWin, 'renderFileTypeSvg cache key must include builtinName');
    assert.ok(
        capCtrl._fileTypeSvgCache.has('classic|24|pdf|pdf') && capCtrl._fileTypeSvgCache.has('windows11|24|pdf|pdf'),
        '_fileTypeSvgCache must store distinct keys per builtinName',
    );

    const distDialogCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/dialog.css'), 'utf8');
    const distBrowserCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const distOverlaysCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser-overlays.css'), 'utf8');
    const distPickerCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');
    assert.ok(distDialogCss.length < 7500, `dist/styles/dialog.css must stay under 7.5 KB min (got ${distDialogCss.length} B)`);
    assert.ok(distBrowserCss.length < 43500, `dist/styles/browser.css must stay under 43.5 KB min (got ${distBrowserCss.length} B)`);
    assert.doesNotMatch(distDialogCss, /\.liveux-fm-header/, 'dialog.css must offload inner-browser .liveux-fm-header rules to browser.css');
    assert.doesNotMatch(distBrowserCss, /\.liveux-fm-bulkbar\b/, 'browser.css must offload .liveux-fm-bulkbar to browser-overlays.css');
    assert.doesNotMatch(distBrowserCss, /\.liveux-fm-drop-overlay\b/, 'browser.css must offload .liveux-fm-drop-overlay to browser-overlays.css');
    assert.doesNotMatch(distBrowserCss, /\.liveux-fm-btn-danger\b/, 'browser.css must offload .liveux-fm-btn-danger to browser-overlays.css');
    assert.doesNotMatch(distBrowserCss, /\.liveux-fm-restore-spinner\b/, 'browser.css must remove duplicate .liveux-fm-restore-spinner');
    assert.match(distOverlaysCss, /\.liveux-fm-bulkbar\b/, 'browser-overlays.css must own .liveux-fm-bulkbar');
    assert.match(distOverlaysCss, /\.liveux-fm-drop-overlay\b/, 'browser-overlays.css must own .liveux-fm-drop-overlay');
    assert.match(distOverlaysCss, /\.liveux-fm-btn-danger\b/, 'browser-overlays.css must own .liveux-fm-btn-danger');
    assert.match(distPickerCss, /\.liveux-fm-btn-outline-danger\b/, 'picker.css must retain .liveux-fm-btn-outline-danger');
});

test('Performance Round 14: upload runToken guard, visible modal focus, sidebar aria-expanded, keyboard/trash guards, picker memo & in-place remove, hoisted RFC-3986 & modal labels', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const uploadMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);
    const kbMod = await import(pathToFileURL(path.join(assetsDir, 'js/keyboard_module.js')).href);
    const galleryMod = await import(pathToFileURL(path.join(assetsDir, 'js/picker_gallery_module.js')).href);
    const crudMod = await import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href);
    const secMod = await import(pathToFileURL(path.join(assetsDir, 'js/secondary_modals_module.js')).href);
    const clipMod = await import(pathToFileURL(path.join(assetsDir, 'js/clipboard_bulk_module.js')).href);

    // 1. Upload runToken stale chunk guard ignores late chunk completion after pause/resume
    let resolveFirstFetch;
    const origFetchR14 = globalThis.fetch;
    const origFormDataR14 = globalThis.FormData;
    let uploadFetchCalls = 0;
    globalThis.FormData = class { append() {} };
    globalThis.fetch = () => {
        uploadFetchCalls += 1;
        return new Promise((resolve) => { resolveFirstFetch = resolve; });
    };
    try {
        const upCtrl = new BrowserController();
        upCtrl.isDisconnected = false;
        upCtrl.uploadUrlValue = '/_liveux-file-manager/api/upload';
        upCtrl.profileValue = 'default';
        upCtrl.volumeValue = 'local';
        upCtrl.localeValue = 'en';
        upCtrl.chunkSizeValue = 4;
        upCtrl.maxRetriesValue = 0;
        upCtrl.csrfHeaders = () => ({});
        upCtrl.shouldUseDirectUpload = () => false;
        upCtrl.renderUploadQueue = () => {};
        upCtrl.maybeFlushPostUploadRefresh = async () => {};
        upCtrl.showStatus = () => {};
        upCtrl.t = (k) => k;
        const job = {
            id: 'up-r14-1',
            file: { name: 'big.bin', size: 8, slice: () => new Uint8Array(4) },
            targetDir: '',
            volume: 'local',
            chunkIndex: 0,
            totalChunks: 2,
            chunkSize: 4,
            status: 'uploading',
            paused: false,
            cancelled: false,
            retryCount: 0,
        };
        upCtrl.uploadJobs = [job];
        const runPromise = uploadMod.processUploadJob(upCtrl, job);
        assert.equal(uploadFetchCalls, 1);
        const firstToken = job.runToken;
        // Simulate pause + resume bumping runToken while first chunk fetch is still in flight
        job.runToken = firstToken + 1;
        resolveFirstFetch({ ok: true, status: 200, json: async () => ({ ok: true, completed: false }) });
        await runPromise;
        assert.equal(job.chunkIndex, 0, 'Stale upload worker with superseded runToken must NOT advance chunkIndex');
        assert.equal(uploadFetchCalls, 1, 'Stale upload worker must exit without starting next chunk');
    } finally {
        globalThis.fetch = origFetchR14;
        globalThis.FormData = origFormDataR14;
    }

    // 2. _showModal() skips hidden .liveux-fm-hidden text input (e.g. share link result box)
    const modalCtrl = new BrowserController();
    modalCtrl.ensureOverlayCssLoaded = () => {};
    modalCtrl.captureModalOpener = () => {};
    modalCtrl.isModalOpen = () => false;
    modalCtrl.hasModalBackdropTarget = true;
    modalCtrl.hasModalTitleTarget = true;
    modalCtrl.hasModalBodyTarget = true;
    modalCtrl.modalBackdropTarget = createFakeElement('div');
    modalCtrl.modalTitleTarget = createFakeElement('h2');
    const focusedEls = [];
    const hiddenTextInput = createFakeElement('input');
    hiddenTextInput.closest = (sel) => (sel.includes('.liveux-fm-hidden') ? createFakeElement('div') : null);
    hiddenTextInput.focus = () => focusedEls.push('hidden-input');
    const visibleSelect = createFakeElement('select');
    visibleSelect.closest = () => null;
    visibleSelect.focus = () => focusedEls.push('visible-select');
    const modalBodyEl = createFakeElement('div');
    modalBodyEl.querySelectorAll = (sel) => (sel.startsWith('input[type="text"]') ? [hiddenTextInput] : [hiddenTextInput, visibleSelect]);
    modalCtrl.modalBodyTarget = modalBodyEl;
    modalCtrl._showModal('Share Link', '<div></div>', false);
    assert.deepEqual(focusedEls, ['visible-select'], '_showModal must skip text inputs inside .liveux-fm-hidden and focus first visible control');

    // 3. Sidebar aria-expanded sync on toggleSidebar / closeMobileSidebar
    const sbCtrl = new BrowserController();
    const sbEl = createFakeElement('aside');
    const sbShell = createFakeElement('div');
    const toggleBtn = createFakeElement('button');
    sbCtrl.hasSidebarTarget = true;
    sbCtrl.sidebarTarget = sbEl;
    sbCtrl.hasShellTarget = true;
    sbCtrl.shellTarget = sbShell;
    sbCtrl.showTreeValue = true;
    sbCtrl.treeCache = new Map([['local', []]]);
    sbCtrl.volumeValue = 'local';
    sbCtrl.renderSidebarTree = () => {};
    sbCtrl.element = { querySelectorAll: (sel) => (sel.includes('#toggleSidebar') ? [toggleBtn] : []) };
    sbCtrl.toggleSidebar();
    assert.equal(toggleBtn.getAttribute('aria-expanded'), 'false', 'toggleSidebar hiding sidebar must set aria-expanded="false"');
    sbCtrl.toggleSidebar();
    assert.equal(toggleBtn.getAttribute('aria-expanded'), 'true', 'toggleSidebar showing sidebar must set aria-expanded="true"');
    sbCtrl.closeMobileSidebar();
    assert.equal(toggleBtn.getAttribute('aria-expanded'), 'false', 'closeMobileSidebar must set aria-expanded="false"');

    // 4. keyboard_module.js `v` shortcut delegates to setViewMode & skips grid arrows inside [role="tree"]
    const kbCtrl = new BrowserController();
    kbCtrl.keyboardShortcutsValue = true;
    kbCtrl.viewModeValue = 'grid';
    kbCtrl.trashMode = false;
    kbCtrl.selectedMap = new Map();
    kbCtrl.renderedPaths = ['a.jpg', 'b.jpg'];
    kbCtrl.isModalOpen = () => false;
    kbCtrl.isLightboxOpen = () => false;
    kbCtrl.isContextMenuOpen = () => false;
    kbCtrl.isSettingsPopoverOpen = () => false;
    kbCtrl.isMobileSidebarOpen = () => false;
    kbCtrl.getCapabilities = () => ({ showViewToggle: true });
    let viewSetTo = null;
    kbCtrl.setViewMode = (ev) => { viewSetTo = ev?.currentTarget?.dataset?.view; };
    const origDocR14 = globalThis.document;
    globalThis.document = { activeElement: null };
    try {
        let vPrevented = false;
        kbMod.handleKeydown(kbCtrl, {
            key: 'v',
            code: 'KeyV',
            ctrlKey: false,
            metaKey: false,
            altKey: false,
            shiftKey: false,
            defaultPrevented: false,
            target: { closest: () => null },
            preventDefault: () => { vPrevented = true; },
        });
        assert.equal(vPrevented, true);
        assert.equal(viewSetTo, 'list', 'v shortcut must delegate to setViewMode("list")');

        let arrowPrevented = false;
        let syncCalledFromTree = 0;
        kbCtrl.syncSelectionUi = () => { syncCalledFromTree += 1; };
        kbMod.handleKeydown(kbCtrl, {
            key: 'ArrowDown',
            code: 'ArrowDown',
            ctrlKey: false,
            metaKey: false,
            altKey: false,
            shiftKey: false,
            defaultPrevented: false,
            target: { closest: (sel) => (sel === '[role="tree"]' ? {} : null) },
            preventDefault: () => { arrowPrevented = true; },
        });
        assert.equal(arrowPrevented, false, 'ArrowDown inside [role="tree"] must not be intercepted for grid navigation');
        assert.equal(syncCalledFromTree, 0, 'ArrowDown inside [role="tree"] must not mutate grid selection');
    } finally {
        globalThis.document = origDocR14;
    }

    // 5. Post-mutation refresh guard skips refreshDirectoryAndTree when trashMode === true
    let trashRefreshCalls = 0;
    const renameCtrl = {
        volumeValue: 'local',
        trashMode: true,
        isDisconnected: false,
        modalBodyTarget: {
            querySelector: (sel) => (sel === '[data-fm-modal-form]' ? { addEventListener: (_e, fn) => { renameSubmit = fn; } } : null),
        },
        t: (k) => k,
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        getActiveItemsByPathMap: () => new Map([['a.jpg', { kind: 'file', path: 'a.jpg' }]]),
        getCapabilities: () => ({ showFolderItemCount: false }),
        openModal: () => {},
        closeModal: () => {},
        callAction: async () => true,
        pruneClipboardPaths: () => {},
        invalidateScope: () => {},
        refreshDirectoryAndTree: async () => { trashRefreshCalls += 1; },
    };
    let renameSubmit = null;
    const prevFormDataR14b = globalThis.FormData;
    globalThis.FormData = class { get() { return 'b.jpg'; } };
    try {
        crudMod.openRenameModal(renameCtrl, 'a.jpg', 'a.jpg');
        await renameSubmit({ preventDefault() {} });
        assert.equal(trashRefreshCalls, 0, 'Rename post-mutation refresh must skip refreshDirectoryAndTree when trashMode === true');
    } finally {
        globalThis.FormData = prevFormDataR14b;
    }

    const pasteCtrl = {
        volumeValue: 'local',
        pathValue: '',
        trashMode: false,
        isDisconnected: false,
        isPasting: false,
        clipboard: { mode: 'copy', volume: 'local', paths: ['docs/a.pdf'], kinds: { 'docs/a.pdf': 'file' } },
        getCapabilities: () => ({ copy: true, move: true, showFolderItemCount: false }),
        getActiveItemsByPathMap: () => new Map(),
        callAction: async () => { pasteCtrl.trashMode = true; return true; },
        clearSelection: () => {},
        invalidateScope: () => {},
        syncClipboardUi: () => {},
        refreshDirectoryAndTree: async () => { trashRefreshCalls += 1; },
    };
    await clipMod.pasteClipboard(pasteCtrl);
    assert.equal(trashRefreshCalls, 0, 'pasteClipboard post-mutation refresh must skip refreshDirectoryAndTree when trashMode flipped true');

    // 6. PickerController readGalleryValues() memoization & removeGalleryDomInPlace
    const pCtrl = new PickerController();
    pCtrl.hasInputTarget = true;
    pCtrl.inputTarget = { value: JSON.stringify(['/a.jpg', '/b.jpg', '/c.jpg']), disabled: false, dispatchEvent() {} };
    pCtrl.multipleValue = true;
    pCtrl.variantValue = 'card';
    pCtrl.previewValue = true;
    pCtrl.maxFilesValue = 0;
    const origJsonParse = JSON.parse;
    let parseCount = 0;
    JSON.parse = (...args) => { parseCount += 1; return origJsonParse(...args); };
    try {
        const g1 = pCtrl.readGalleryValues();
        g1.push('/mutated.jpg');
        const g2 = pCtrl.readGalleryValues();
        assert.equal(parseCount, 1, 'readGalleryValues must memoize parsed array while input value is unchanged');
        assert.deepEqual(g2, ['/a.jpg', '/b.jpg', '/c.jpg'], 'readGalleryValues must return a defensive copy');
        pCtrl.writeGalleryValues(['/a.jpg', '/c.jpg']);
        const g3 = pCtrl.readGalleryValues();
        assert.equal(parseCount, 1, 'writeGalleryValues must update memoized cache without triggering JSON.parse');
        assert.deepEqual(g3, ['/a.jpg', '/c.jpg']);
    } finally {
        JSON.parse = origJsonParse;
    }

    const makeCardNode = (idx) => {
        const prevBtn = { dataset: { index: String(idx), delta: '-1' }, disabled: idx <= 0 };
        const nextBtn = { dataset: { index: String(idx), delta: '1' }, disabled: idx >= 2 };
        const remBtn = { dataset: { index: String(idx) } };
        const reorderBar = { removed: false, remove() { this.removed = true; } };
        const node = {
            dataset: { reorderIndex: String(idx) },
            attrs: new Map([['draggable', 'true']]),
            setAttribute(k, v) { this.attrs.set(k, v); },
            removed: false,
            remove() { this.removed = true; },
            querySelector: (sel) => (sel === '.liveux-fm-picker-reorder-bar' ? reorderBar : null),
            querySelectorAll: (sel) => (sel === '[data-index]' ? [prevBtn, nextBtn, remBtn] : []),
            _prevBtn: prevBtn,
            _nextBtn: nextBtn,
            _remBtn: remBtn,
            _reorderBar: reorderBar,
        };
        return node;
    };
    const cards = [makeCardNode(0), makeCardNode(1), makeCardNode(2)];
    const fakeGrid = {
        dataset: {},
        querySelectorAll: (sel) => (sel === '[data-reorder-index]' ? cards.filter((c) => !c.removed) : []),
    };
    const fakeCount = { textContent: '' };
    pCtrl.hasGalleryGridTarget = true;
    pCtrl.galleryGridTarget = fakeGrid;
    pCtrl.hasCountLabelTarget = true;
    pCtrl.countLabelTarget = fakeCount;
    pCtrl.hasDropzoneTarget = false;
    pCtrl._galleryModule = galleryMod;
    pCtrl.inputTarget.value = JSON.stringify(['/a.jpg', '/b.jpg', '/c.jpg']);
    let fullSyncCalls = 0;
    pCtrl.syncView = () => { fullSyncCalls += 1; };
    pCtrl.removeGalleryItem({ currentTarget: { dataset: { index: '1' } } });
    assert.equal(fullSyncCalls, 0, 'removeGalleryItem must patch DOM in-place without full syncView rebuild');
    assert.equal(cards[1].removed, true, 'Removed gallery card must be detached from DOM');
    assert.equal(cards[2].dataset.reorderIndex, '1', 'Remaining gallery card index must shift down');
    assert.equal(cards[2]._remBtn.dataset.index, '1', 'Remaining remove button data-index must shift down');
    assert.equal(cards[2]._nextBtn.disabled, true, 'Last remaining card next button must be disabled');
    assert.equal(fakeCount.textContent, '2', 'Count label must update in-place');

    // 7. expandCompactItems hoisted baseDir RFC-3986 encoding parity
    const expCtrl = new BrowserController();
    expCtrl.profileValue = 'default';
    expCtrl.volumeValue = 'local';
    const expandedR14 = expCtrl.expandCompactItems(
        [
            { name: "pic !(1)*'a.jpg", size: 123, lastModified: 1700000000 },
            { name: 'explicit.jpg', path: '/leading/sub/my (file)!.jpg', size: 50, lastModified: 1700000001 },
        ],
        {
            dir: '2026/summer (trips)!',
            publicPrefix: '/uploads',
            download: '/dl',
            thumb: '/th',
        },
        'local',
    );
    assert.equal(
        expandedR14[0].url,
        '/uploads/2026/summer%20%28trips%29%21/pic%20%21%281%29%2A%27a.jpg',
        'Hoisted baseDir public URL must match RFC-3986 segment encoding byte-for-byte',
    );
    assert.equal(
        expandedR14[0].downloadUrl,
        '/dl?profile=default&volume=local&path=2026%2Fsummer%20%28trips%29%21%2Fpic%20%21%281%29%2A%27a.jpg',
        'Hoisted baseDir downloadUrl must match RFC-3986 path encoding byte-for-byte',
    );
    assert.equal(
        expandedR14[1].url,
        '/uploads/leading/sub/my%20%28file%29%21.jpg',
        'Explicit item.path with leading slash must still normalize and encode identically',
    );

    // 8. Modal for/id label associations + saveFileMetadata in-place renderInspector without applyClientView
    const capturedModals = [];
    const labelCtrl = {
        volumeValue: 'local',
        volumeLabelValue: 'Local',
        pathValue: '',
        modalBodyTarget: createFakeElement('div'),
        t: (k) => k,
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        sanitizeHexColor: (c) => c || '',
        sanitizeInlineSvg: (s) => s,
        renderFolderSvg: () => '<svg></svg>',
        resolveInlineImageUrl: () => '',
        getCapabilities: () => ({ aiEnrich: false }),
        getIconSet: () => ({ defaultFolderColor: '#2563eb', badges: {} }),
        openModal: (_title, html) => { capturedModals.push(html); },
        closeModal: () => {},
    };
    crudMod.openNewFolderModal(labelCtrl);
    crudMod.openRenameModal(labelCtrl, 'a.jpg', 'a.jpg');
    crudMod.openCloneModal(labelCtrl, 'a.jpg', 'a.jpg');
    secMod.openFileMetadataModal(labelCtrl, { path: 'a.jpg', name: 'a.jpg', meta: {} });
    await secMod.openFolderColorModal(labelCtrl, 'docs', 'docs', '#2563eb', '');
    secMod.openShareLinkModal(labelCtrl, { path: 'a.jpg', name: 'a.jpg' });

    assert.match(capturedModals[0], /for="liveux-fm-new-folder-name"[\s\S]*id="liveux-fm-new-folder-name"/);
    assert.match(capturedModals[1], /for="liveux-fm-rename-input"[\s\S]*id="liveux-fm-rename-input"/);
    assert.match(capturedModals[2], /for="liveux-fm-clone-input"[\s\S]*id="liveux-fm-clone-input"/);
    assert.match(capturedModals[3], /for="liveux-fm-meta-alt"[\s\S]*id="liveux-fm-meta-alt"/);
    assert.match(capturedModals[3], /for="liveux-fm-meta-title"[\s\S]*id="liveux-fm-meta-title"/);
    assert.match(capturedModals[3], /for="liveux-fm-meta-caption"[\s\S]*id="liveux-fm-meta-caption"/);
    assert.match(capturedModals[3], /for="liveux-fm-meta-tags"[\s\S]*id="liveux-fm-meta-tags"/);
    assert.match(capturedModals[4], /<label[^>]*for="liveux-fm-folder-color-hex"[\s\S]*id="liveux-fm-folder-color-hex"/);
    assert.match(capturedModals[5], /for="liveux-fm-share-ttl"[\s\S]*id="liveux-fm-share-ttl"/);

    // saveFileMetadata skips full applyClientView when searchQuery is empty and calls renderInspector in-place
    let metaApplyCalls = 0;
    let metaInspectorCalls = 0;
    let metaSubmit = null;
    const metaCtrl = {
        volumeValue: 'local',
        searchQuery: '',
        modalBodyTarget: {
            querySelector: (sel) => (sel === '[data-fm-file-meta-form]' ? { addEventListener: (_e, fn) => { metaSubmit = fn; } } : null),
            querySelectorAll: () => [],
        },
        t: (k) => k,
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        getCapabilities: () => ({ aiEnrich: false }),
        resolveInlineImageUrl: () => '',
        openModal: () => {},
        closeModal: () => {},
        callAction: async () => true,
        invalidateScope: () => {},
        applyClientView: () => { metaApplyCalls += 1; },
        renderInspector: () => { metaInspectorCalls += 1; },
    };
    const prevFormDataR14c = globalThis.FormData;
    globalThis.FormData = class { get(k) { return k === 'alt' ? 'Hero' : ''; } };
    try {
        secMod.openFileMetadataModal(metaCtrl, { path: 'a.jpg', name: 'a.jpg', meta: {} });
        await metaSubmit({ preventDefault() {} });
        assert.equal(metaApplyCalls, 0, 'saveFileMetadata must skip full applyClientView when searchQuery is empty');
        assert.equal(metaInspectorCalls, 1, 'saveFileMetadata must refresh inspector in-place');
    } finally {
        globalThis.FormData = prevFormDataR14c;
    }

    // 9. Cached _isExternalFileDragActive skips isExternalFileDrag on subsequent dragover ticks
    const dragCtrl = new BrowserController();
    dragCtrl.trashMode = false;
    dragCtrl.dragging = null;
    dragCtrl.externalDragDepth = 0;
    dragCtrl.pathValue = '';
    dragCtrl.showDropOverlay = () => {};
    dragCtrl.loadDragDropModule = () => Promise.resolve();
    let extDragChecks = 0;
    dragCtrl.isExternalFileDrag = () => { extDragChecks += 1; return true; };
    const fakeDragEv = { preventDefault() {}, dataTransfer: { types: ['Files'], dropEffect: '' } };
    dragCtrl.onDropZoneDragEnter(fakeDragEv);
    dragCtrl.onDropZoneDragOver(fakeDragEv);
    dragCtrl.onDropZoneDragOver(fakeDragEv);
    assert.equal(extDragChecks, 1, 'onDropZoneDragOver must reuse cached _isExternalFileDragActive without re-checking types');
    dragCtrl.hideDropOverlay();
    assert.equal(dragCtrl._isExternalFileDragActive, false, 'hideDropOverlay must clear _isExternalFileDragActive');
});

test('Performance Round 15: P0 race/SWR/a11y/FOUC fixes, single-RTT trash exit, derived API URLs, and hot-DOM optimizations', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const navAsyncMod = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const trashMod = await import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href);
    const moveModalMod = await import(pathToFileURL(path.join(assetsDir, 'js/move_modal_module.js')).href);
    const pickerGalleryMod = await import(pathToFileURL(path.join(assetsDir, 'js/picker_gallery_module.js')).href);

    // 1. _pendingSessionTrees invalidation + cold readSessionTree (without sidebar_async_module loaded)
    const swrStore = new Map();
    const prevSessionStorage = globalThis.sessionStorage;
    globalThis.sessionStorage = {
        get length() { return swrStore.size; },
        getItem: (k) => (swrStore.has(k) ? swrStore.get(k) : null),
        setItem: (k, v) => { swrStore.set(k, String(v)); },
        removeItem: (k) => { swrStore.delete(k); },
        key: (i) => Array.from(swrStore.keys())[i] ?? null,
    };
    try {
        const swrCtrl = new BrowserController();
        swrCtrl.profileValue = 'r15_prof';
        swrCtrl.volumeValue = 'volA';
        swrCtrl.getAvailableVolumeNames = () => new Set(['volA', 'volB']);
        swrCtrl.persistSessionTree('volA', [{ path: 'docs', name: 'docs' }], 'etag-1');
        assert.equal(swrCtrl._pendingSessionTrees.has('volA'), true);
        const fromPending = swrCtrl.readSessionTree('volA');
        assert.equal(fromPending?.folders?.length, 1, 'Cold readSessionTree must read from _pendingSessionTrees');
        swrCtrl.invalidateScope('volA', [], { tree: true });
        assert.equal(swrCtrl._pendingSessionTrees.has('volA'), false, 'invalidateScope(tree:true) must delete targetVol from _pendingSessionTrees');
        swrStore.set('liveux_fm_swr_tree:r15_prof:volB', JSON.stringify({ folders: [{ path: 'img', name: 'img' }], etag: 'e2', ts: Date.now() }));
        assert.equal(swrCtrl.readSessionTree('volB')?.folders?.[0]?.path, 'img', 'Cold readSessionTree must read fresh sessionStorage entry without sidebar_async_module');
        swrStore.set('liveux_fm_swr_tree:r15_prof:volOld', JSON.stringify({ folders: [{ path: 'old' }], etag: '', ts: Date.now() - 120000 }));
        assert.equal(swrCtrl.readSessionTree('volOld'), null, 'Cold readSessionTree must expire entries older than 60s');
        swrCtrl.persistSessionTree('volB', [{ path: 'img' }], '');
        swrCtrl.clearSessionTrees();
        assert.equal(swrCtrl._pendingSessionTrees.size, 0, 'clearSessionTrees must clear _pendingSessionTrees');
    } finally {
        globalThis.sessionStorage = prevSessionStorage;
    }

    // 2. toggleRecursiveSearch Trash recovery & trashAbortController abort
    let exitedTrash = 0;
    let fetchedRec = 0;
    let trashAborted = 0;
    const recCtrl = {
        trashMode: true,
        recursiveSearch: false,
        pageValue: 1,
        hasRecursiveSearchBtnTarget: false,
        trashAbortController: { abort: () => { trashAborted += 1; } },
        cancelSearchTimers: () => {},
        cancelRecursiveSearch: () => {},
        isRecursiveQueryReady: () => false,
        syncTrashUi: () => {},
        exitTrashAndRestoreView: async () => { exitedTrash += 1; recCtrl.trashMode = false; },
        fetchRecursiveSearch: () => { fetchedRec += 1; },
    };
    await navAsyncMod.toggleRecursiveSearch(recCtrl);
    assert.equal(exitedTrash, 1, 'toggleRecursiveSearch from Trash with empty query must call exitTrashAndRestoreView()');
    assert.equal(fetchedRec, 0);
    recCtrl.trashMode = true;
    recCtrl.recursiveSearch = false;
    recCtrl.isRecursiveQueryReady = () => true;
    recCtrl.trashAbortController = { abort: () => { trashAborted += 1; } };
    await navAsyncMod.toggleRecursiveSearch(recCtrl);
    assert.equal(trashAborted, 1, 'toggleRecursiveSearch with ready query must abort in-flight trashAbortController');
    assert.equal(fetchedRec, 1);

    // 3. openPreview / openLightbox stale token cancellation
    const lbCtrl = new BrowserController();
    lbCtrl.isDisconnected = false;
    lbCtrl.navToken = 1;
    lbCtrl.trashMode = false;
    let previewExecuted = 0;
    let resolveLbMod;
    lbCtrl.loadPreviewLightbox = () => new Promise((resolve) => {
        resolveLbMod = () => resolve({
            openPreview: () => { previewExecuted += 1; },
            openLightbox: () => { previewExecuted += 1; },
        });
    });
    const pOpen = lbCtrl.openPreview('a.png');
    lbCtrl.closeLightbox();
    resolveLbMod();
    await pOpen;
    assert.equal(previewExecuted, 0, 'closeLightbox() during lazy load must cancel stale openPreview()');

    let resolveLbMod2;
    lbCtrl.loadPreviewLightbox = () => new Promise((resolve) => {
        resolveLbMod2 = () => resolve({ openLightbox: () => { previewExecuted += 1; } });
    });
    const pLb = lbCtrl.openLightbox('/uploads/a.png', 'a.png');
    lbCtrl.trashMode = true;
    resolveLbMod2();
    await pLb;
    assert.equal(previewExecuted, 0, 'Entering trashMode during lazy load must cancel stale openLightbox()');

    // 4. onKeydown disabled-shortcuts skip & overlay state replay guard
    const kbCtrl = new BrowserController();
    kbCtrl.isFileManagerActive = () => true;
    kbCtrl.keyboardShortcutsValue = false;
    kbCtrl.hasModalBackdropTarget = false;
    kbCtrl.hasLightboxTarget = false;
    kbCtrl.hasContextMenuTarget = false;
    kbCtrl.hasSettingsPopoverTarget = false;
    kbCtrl.isMobileSidebarOpen = () => false;
    kbCtrl.capabilitiesValue = { showSearch: true };
    let kbLoadCalls = 0;
    kbCtrl.loadKeyboardModule = async () => { kbLoadCalls += 1; return { handleKeydown: () => {} }; };
    kbCtrl.onKeydown({ key: 'a', code: 'KeyA', ctrlKey: true, preventDefault() {} });
    assert.equal(kbLoadCalls, 0, 'onKeydown must skip loadKeyboardModule() when keyboardShortcuts=false and context menu is closed');

    kbCtrl.keyboardShortcutsValue = true;
    let replayed = 0;
    let resolveKb;
    kbCtrl.loadKeyboardModule = () => new Promise((resolve) => {
        resolveKb = () => resolve({ handleKeydown: () => { replayed += 1; } });
    });
    let lbOpenNow = false;
    kbCtrl.isLightboxOpen = () => lbOpenNow;
    const prevDocKb = globalThis.document;
    globalThis.document = { activeElement: null };
    try {
        const pKey = kbCtrl.onKeydown({ key: 'ArrowRight', code: 'ArrowRight', preventDefault() {} });
        lbOpenNow = true;
        resolveKb();
        await pKey;
        assert.equal(replayed, 0, 'onKeydown must NOT replay stale keypress if lightbox opened during lazy load');
    } finally {
        globalThis.document = prevDocKb;
    }

    // 5. onTreeRowKeydown chevron arrow handling & depth-1 ArrowLeft fallback to volume root + move_modal Arrow nav
    const treeCtrl = new BrowserController();
    treeCtrl.volumeValue = 'local';
    let focusedTarget = null;
    const volRootRow = { dataset: { volume: 'local', path: '' }, focus: () => { focusedTarget = 'volRoot'; } };
    const childRow = {
        dataset: { volume: 'local', path: 'docs' },
        getAttribute: () => null,
        querySelector: () => null,
        closest: (sel) => (sel === 'li' ? { parentElement: { closest: () => null } } : null),
    };
    treeCtrl.hasTreeTarget = true;
    treeCtrl.treeTarget = { querySelectorAll: () => [volRootRow] };
    treeCtrl.findTreeNodeRow = (_root, _v, p) => (p === '' ? volRootRow : null);
    let navCalled = 0;
    treeCtrl.navigate = () => { navCalled += 1; };
    const chevronEl = { closest: (sel) => (sel === '.liveux-fm-tree-chevron' ? chevronEl : null) };
    treeCtrl.onTreeRowKeydown({ key: 'Enter', target: chevronEl, currentTarget: childRow, preventDefault() {}, stopPropagation() {} });
    assert.equal(navCalled, 0, 'Enter on tree chevron must still be ignored by onTreeRowKeydown');
    treeCtrl.onTreeRowKeydown({ key: 'ArrowLeft', target: chevronEl, currentTarget: childRow, preventDefault() {}, stopPropagation() {} });
    assert.equal(focusedTarget, 'volRoot', 'ArrowLeft from chevron on depth-1 node must focus volume root row');

    // Move modal ArrowDown navigation
    let mvFocused = null;
    const mvRow0 = { dataset: { mpPick: '' }, getAttribute: () => null, querySelector: () => null, closest: () => null, focus: () => { mvFocused = 'root'; } };
    const mvRow1 = { dataset: { mpPick: 'sub' }, getAttribute: () => 'false', querySelector: () => null, closest: () => null, focus: () => { mvFocused = 'sub'; } };
    let mvKeyHandler = null;
    const mvTreeBox = {
        innerHTML: '',
        contains: () => true,
        querySelector: (sel) => (sel === '[data-mp-pick=""]' ? mvRow0 : null),
        querySelectorAll: (sel) => (sel === '[role="treeitem"]' ? [mvRow0, mvRow1] : []),
        addEventListener: (ev, fn) => { if (ev === 'keydown') { mvKeyHandler = fn; } },
    };
    const mvCtrl2 = new BrowserController();
    mvCtrl2.isDisconnected = false;
    mvCtrl2.volumeValue = 'local';
    mvCtrl2.pathValue = '';
    mvCtrl2.treeCache = new Map([['local', [{ path: 'sub', name: 'sub', parent: '' }]]]);
    mvCtrl2.capabilitiesValue = { move: true, copy: true };
    mvCtrl2.i18nValue = { 'actions.move': 'Move', 'actions.cancel': 'Cancel', 'actions.move_verb': 'Move', 'actions.copy_verb': 'Copy', 'modals.location': 'Location', 'modals.target': 'Target' };
    mvCtrl2.hasModalBackdropTarget = true;
    mvCtrl2.hasModalTitleTarget = true;
    mvCtrl2.hasModalBodyTarget = true;
    mvCtrl2.modalBackdropTarget = createFakeElement('div');
    mvCtrl2.modalTitleTarget = createFakeElement('h6');
    mvCtrl2.modalBodyTarget = {
        querySelector: (sel) => (sel === '[data-move-tree-box]' ? mvTreeBox : null),
        querySelectorAll: () => [],
    };
    moveModalMod.openMoveModal(mvCtrl2, ['a.txt'], 'a.txt', false);
    mvKeyHandler({ key: 'ArrowDown', target: { closest: (sel) => (sel === '[data-mp-pick]' ? mvRow0 : null) }, preventDefault() {} });
    assert.equal(mvFocused, 'sub', 'Move modal tree must support ArrowDown focus navigation');

    // 6. syncSharedAssetCache merges existing keys + DialogController omitShared=1 gate
    const prevWinShared = globalThis.window;
    globalThis.window = {};
    try {
        const sCtrl1 = new BrowserController();
        sCtrl1.profileValue = 'r15_merge';
        sCtrl1.localeValue = 'en';
        sCtrl1.iconSetNameValue = 'classic';
        sCtrl1.i18nValue = { 'footer.hint': 'Click to select', 'actions.open': 'Open' };
        sCtrl1.iconSetValue = { builtin: 'classic', defaultFolderColor: '#2563eb' };
        sCtrl1.syncSharedAssetCache();

        const sCtrl2 = new BrowserController();
        sCtrl2.profileValue = 'r15_merge';
        sCtrl2.localeValue = 'en';
        sCtrl2.iconSetNameValue = 'classic';
        sCtrl2.i18nValue = { 'actions.open': 'Open', 'actions.rename': 'Rename' };
        sCtrl2.iconSetValue = { builtin: 'classic', defaultFolderColor: '#2563eb' };
        sCtrl2.syncSharedAssetCache();
        const mergedMap = globalThis.window.__liveuxFmSharedAssets.i18n['r15_merge|en'];
        assert.equal(mergedMap['footer.hint'], 'Click to select', 'syncSharedAssetCache must merge existing keys instead of overwriting');
        assert.equal(mergedMap['actions.rename'], 'Rename');

        // DialogController omitShared=1 must NOT be emitted when cached map lacks footer.hint & fullI18n
        globalThis.window.__liveuxFmSharedAssets = {
            i18n: { 'r15_inline|en': { 'actions.open': 'Open' } },
            iconSets: { classic: { builtin: 'classic' } },
            profileDefaults: { r15_inline: { locale: 'en', iconSet: 'classic', docLang: '' } },
        };
        const dlg = new DialogController();
        dlg.frameUrlValue = '/_liveux-file-manager/dialog';
        dlg.profileValue = 'r15_inline';
        dlg.hasDialogTarget = true;
        dlg.dialogTarget = createFakeElement('dialog');
        dlg.dialogTarget.showModal = () => { dlg.dialogTarget.open = true; };
        dlg.hasBodyTarget = true;
        dlg.bodyTarget = createFakeElement('div');
        dlg.renderLoading = () => {};
        dlg.renderError = () => {};
        dlg.loadRuntimeModule = () => Promise.reject(new Error('stop'));
        let fetchedUrl = '';
        const prevFetch = globalThis.fetch;
        globalThis.fetch = async (url) => { fetchedUrl = String(url); throw new Error('abort'); };
        try {
            await dlg.open({ profile: 'r15_inline', locale: 'en', iconSet: 'classic' });
            assert.doesNotMatch(fetchedUrl, /omitShared=1/, 'DialogController must NOT emit omitShared=1 when inline-pruned i18n lacks footer.hint/fullI18n');
            globalThis.window.__liveuxFmSharedAssets.i18n['r15_inline|en']['footer.hint'] = 'Select';
            await dlg.open({ profile: 'r15_inline', locale: 'en', iconSet: 'classic' });
            assert.match(fetchedUrl, /omitShared=1/, 'DialogController must emit omitShared=1 when footer.hint is present');
        } finally {
            globalThis.fetch = prevFetch;
        }
    } finally {
        globalThis.window = prevWinShared;
    }

    // 7. exitTrashAndRestoreView single-request coalescing
    let coalescedOpts = null;
    let separateTreeCalls = 0;
    const trCtrl = {
        trashMode: true,
        navToken: 3,
        volumeValue: 's3',
        pathValue: 'docs',
        listUrlValue: '/fm/api/list',
        treeUrlValue: '/fm/api/tree',
        dirCache: new Map(),
        treeCache: new Map(),
        cacheKey: (v, p) => `${v}::${p}`,
        syncTrashUi: () => {},
        refreshDirectoryAndTree: async (opts) => { coalescedOpts = opts; return true; },
        refreshFullTree: async () => { separateTreeCalls += 1; },
        applyClientView: () => {},
    };
    await trashMod.exitTrashAndRestoreView(trCtrl);
    assert.deepEqual(coalescedOpts, { allowFallback: true, includeTree: true }, 'exitTrashAndRestoreView must coalesce dir+tree miss into single refreshDirectoryAndTree call');
    assert.equal(separateTreeCalls, 0);

    // 8. isExternalFileDrag non-alloc DOMStringList.contains() + window blur cleanup
    const prevWinDrag = globalThis.window;
    const winListeners = new Map();
    globalThis.window = {
        addEventListener: (ev, fn) => { winListeners.set(ev, fn); },
        removeEventListener: (ev) => { winListeners.delete(ev); },
    };
    try {
        const dCtrl = new BrowserController();
        dCtrl.dragging = null;
        dCtrl.trashMode = false;
        dCtrl.capabilitiesValue = { upload: true, allowDropzoneUpload: true };
        dCtrl.externalDragDepth = 0;
        dCtrl.pathValue = '';
        dCtrl.showDropOverlay = () => {};
        dCtrl.loadDragDropModule = () => Promise.resolve();
        const domStringList = { contains: (t) => t === 'Files' };
        assert.equal(dCtrl.isExternalFileDrag({ dataTransfer: { types: domStringList } }), true, 'isExternalFileDrag must support DOMStringList.contains without Array.from');
        dCtrl.onDropZoneDragEnter({ preventDefault() {}, dataTransfer: { types: domStringList } });
        assert.equal(dCtrl._isExternalFileDragActive, true);
        assert.equal(winListeners.has('blur'), true, 'onDropZoneDragEnter must attach one-shot window blur/dragend/drop cleanup');
        winListeners.get('blur')();
        assert.equal(dCtrl._isExternalFileDragActive, false, 'Aborted OS drag blur must reset _isExternalFileDragActive');
        assert.equal(winListeners.size, 0, 'hideDropOverlay must detach window cleanup listeners');
    } finally {
        globalThis.window = prevWinDrag;
    }

    // 9. toggleFullscreen awaits overlay CSS before adding .is-fullscreen & body overflow hidden
    const prevDocFs = globalThis.document;
    const prevWinFs = globalThis.window;
    let resolveOverlayCss;
    globalThis.document = { body: { style: { overflow: '' } } };
    globalThis.window = { __liveuxFmOverlayCssLoaded: false };
    try {
        const fsRoot = createFakeElement('div');
        fsRoot.closest = () => null;
        const fsCtrl = {
            element: fsRoot,
            isDisconnected: false,
            prevBodyOverflow: null,
            ensureOverlayCssLoaded: () => new Promise((r) => { resolveOverlayCss = r; }),
            syncFullscreenButton: () => {},
            _detachFullscreenListener: () => {},
        };
        const fsPromise = navAsyncMod.toggleFullscreen(fsCtrl);
        assert.equal(fsRoot.classList.contains('is-fullscreen'), false, 'toggleFullscreen must NOT add .is-fullscreen before overlay CSS loads');
        assert.equal(globalThis.document.body.style.overflow, '', 'toggleFullscreen must NOT lock body overflow before overlay CSS loads');
        resolveOverlayCss();
        await fsPromise;
        assert.equal(fsRoot.classList.contains('is-fullscreen'), true, 'toggleFullscreen must add .is-fullscreen once overlay CSS resolves');
        assert.equal(globalThis.document.body.style.overflow, 'hidden');
    } finally {
        globalThis.document = prevDocFs;
        globalThis.window = prevWinFs;
    }

    // 10. Derived API URLs from listUrlValue ending in /api/list (0 DOM writes) & picker_gallery_module formatCount
    const urlCtrl = new BrowserController();
    let setAttrCalls = 0;
    urlCtrl.element = { setAttribute: () => { setAttrCalls += 1; }, getAttribute: () => null };
    urlCtrl.listUrlValue = '/admin/fm/api/list';
    urlCtrl.showTreeValue = true;
    urlCtrl.capabilitiesValue = { upload: true, editImage: false, downloadZip: true, trashEnabled: true };
    urlCtrl.directUploadValue = { enabled: true };
    urlCtrl.treeUrlValue = '';
    urlCtrl.trashUrlValue = '';
    urlCtrl.previewTextUrlValue = '';
    urlCtrl.actionUrlValue = '';
    urlCtrl.uploadUrlValue = '';
    urlCtrl.imageEditUrlValue = '';
    urlCtrl.zipUrlValue = '/custom/zip';
    urlCtrl.presignUrlValue = '';
    urlCtrl.presignCompleteUrlValue = '';
    urlCtrl.presignAbortUrlValue = '';
    urlCtrl._deriveMissingApiUrls();
    assert.equal(setAttrCalls, 0, '_deriveMissingApiUrls must perform zero setAttribute DOM writes');
    assert.equal(urlCtrl._getApiUrl('treeUrlValue'), '/admin/fm/api/tree');
    assert.equal(urlCtrl._getApiUrl('trashUrlValue'), '/admin/fm/api/trash');
    assert.equal(urlCtrl._getApiUrl('previewTextUrlValue'), '/admin/fm/api/preview-text');
    assert.equal(urlCtrl._getApiUrl('actionUrlValue'), '/admin/fm/api/action');
    assert.equal(urlCtrl._getApiUrl('uploadUrlValue'), '/admin/fm/upload');
    assert.equal(urlCtrl._getApiUrl('imageEditUrlValue'), '', 'Disabled capability must not derive imageEditUrlValue');
    assert.equal(urlCtrl._getApiUrl('zipUrlValue'), '/custom/zip', 'Explicit URL attribute must never be overwritten');
    assert.equal(urlCtrl._getApiUrl('presignUrlValue'), '/admin/fm/upload/presign');
    assert.equal(urlCtrl._getApiUrl('presignCompleteUrlValue'), '/admin/fm/upload/presign/complete');
    assert.equal(urlCtrl._getApiUrl('presignAbortUrlValue'), '/admin/fm/upload/presign/abort');

    const pCtrl = new PickerController();
    pCtrl.localeValue = 'en';
    pCtrl._galleryModule = pickerGalleryMod;
    assert.equal(pCtrl.formatCount(1234), '1,234', 'PickerController.formatCount must delegate to picker_gallery_module when loaded');

    // 11. Round 15 CSS/SSR invariants: :where() dialog spinner precedence, eager pager/pinned CSS, lazy picker-gallery.css & Twig SSR trims
    const distDialogCssR15 = fs.readFileSync(path.join(assetsDir, 'dist/styles/dialog.css'), 'utf8');
    const distBrowserCssR15 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const distOverlaysCssR15 = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser-overlays.css'), 'utf8');
    const distPickerCssR15 = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker.css'), 'utf8');
    const distPickerGalleryCssR15 = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker-gallery.css'), 'utf8');
    const baseSpinnerPos = distDialogCssR15.indexOf(':where(dialog.liveux-fm-dialog) .liveux-fm-spinner');
    const lgSpinnerPos = distDialogCssR15.indexOf('.liveux-fm-spinner.is-lg');
    assert.ok(baseSpinnerPos >= 0 && lgSpinnerPos > baseSpinnerPos, 'dialog.css must place :where(dialog.liveux-fm-dialog) .liveux-fm-spinner before .liveux-fm-spinner.is-lg');
    assert.match(distBrowserCssR15, /\[data-page-jump-input\]/, 'browser.css must retain pager jump input styles to prevent FOUC/CLS');
    assert.match(distBrowserCssR15, /\.liveux-fm-pinned-label\b/, 'browser.css must retain .liveux-fm-pinned-label to prevent first-paint FOUC');
    assert.doesNotMatch(distBrowserCssR15, /\.liveux-fm-banner\b/, 'browser.css must offload .liveux-fm-banner to browser-overlays.css');
    assert.match(distOverlaysCssR15, /\.liveux-fm-banner\b/, 'browser-overlays.css must own .liveux-fm-banner');
    assert.ok(distPickerCssR15.length < 11500, `dist/styles/picker.css must stay under 11.5 KB min after gallery split (got ${distPickerCssR15.length} B)`);
    assert.match(distPickerGalleryCssR15, /--liveux-fm-picker-gallery-css:1/, 'picker-gallery.css must declare sentinel --liveux-fm-picker-gallery-css:1');
    assert.match(distPickerGalleryCssR15, /\.liveux-fm-picker-card\b/, 'picker-gallery.css must own multi-picker gallery item rules');

    const browserTwigR15 = fs.readFileSync(path.resolve(assetsDir, '../templates/components/Browser.html.twig'), 'utf8');
    const dialogHostTwigR15 = fs.readFileSync(path.resolve(assetsDir, '../templates/components/DialogHost.html.twig'), 'utf8');
    const mainPartTwigR15 = fs.readFileSync(path.resolve(assetsDir, '../templates/base/parts/_main.html.twig'), 'utf8');
    assert.match(browserTwigR15, /apiOverrides/, 'Browser.html.twig must derive canonical sibling API URLs via listUrl + apiOverrides');
    assert.match(dialogHostTwigR15, /app\.request is not null/, 'DialogHost.html.twig must guard app.request is not null when resolving request locale');
    assert.doesNotMatch(mainPartTwigR15, /footerStatus">\{\{\s*t\['footer\.hint'\]\s*\}\}/, '_main.html.twig must not pre-fill footer.hint inside inline footerStatus');
});

test('Performance Round 16: Paket 1B P0 FOUC/SWR/a11y/URL fixes, Paket 2 disabled-feature gating, and Paket 3 JS modularization', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const navAsyncMod = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const inspectorMod = await import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href);
    const crudMod = await import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href);
    const sidebarAsyncMod = await import(pathToFileURL(path.join(assetsDir, 'js/sidebar_async_module.js')).href);

    // 1. Paket 1B #1: package.json exports ./styles/picker-gallery.css + sheet === null stylesheet FOUC wait
    const pkgJson = JSON.parse(fs.readFileSync(path.join(assetsDir, 'package.json'), 'utf8'));
    assert.equal(pkgJson.exports['./styles/picker-gallery.css'], './dist/styles/picker-gallery.css');

    const makePendingLink = (href) => {
        const listeners = new Map();
        return {
            href,
            sheet: null,
            getAttribute: (k) => (k === 'href' ? href : null),
            addEventListener: (ev, fn) => listeners.set(ev, fn),
            removeEventListener: (ev) => listeners.delete(ev),
            fireLoad() { this.sheet = {}; listeners.get('load')?.(); },
        };
    };
    const prevDocCss = globalThis.document;
    const prevWinCss = globalThis.window;
    try {
        const pgLink = makePendingLink('/assets/@liveux/file-manager-bundle/styles/picker-gallery.css');
        globalThis.window = {};
        globalThis.document = {
            querySelector: (sel) => (sel.includes('picker-gallery') ? pgLink : null),
            querySelectorAll: () => [pgLink],
        };
        const pCtrlCss = new PickerController();
        let pgResolved = false;
        const pgPromise = pCtrlCss.ensurePickerGalleryCssLoaded().then(() => { pgResolved = true; });
        await Promise.resolve();
        assert.equal(pgResolved, false, 'ensurePickerGalleryCssLoaded must await load when link.sheet === null');
        pgLink.fireLoad();
        await pgPromise;
        assert.equal(pgResolved, true);

        const ovLink = makePendingLink('/assets/@liveux/file-manager-bundle/styles/browser-overlays.css');
        globalThis.window = {};
        globalThis.document = {
            querySelector: (sel) => (sel.includes('browser-overlays') ? ovLink : null),
            querySelectorAll: () => [ovLink],
        };
        const bCtrlCss = new BrowserController();
        let ovResolved = false;
        const ovPromise = bCtrlCss.ensureOverlayCssLoaded().then(() => { ovResolved = true; });
        assert.ok(globalThis.window.__liveuxFmOverlayCssPromise, 'ensureOverlayCssLoaded must track in-flight promise while link.sheet === null');
        await Promise.resolve();
        assert.equal(ovResolved, false, 'ensureOverlayCssLoaded must await load when link.sheet === null');
        ovLink.fireLoad();
        await ovPromise;
        assert.equal(ovResolved, true);
        assert.equal(globalThis.window.__liveuxFmOverlayCssPromise, null);
    } finally {
        globalThis.document = prevDocCss;
        globalThis.window = prevWinCss;
    }

    // 2. Paket 1B #2: omitShared=1 requires non-empty <html lang> when locale omitted + syncSharedAssetCache empty-i18n recovery
    const prevDocOmit = globalThis.document;
    const prevWinOmit = globalThis.window;
    const prevFetchOmit = globalThis.fetch;
    try {
        globalThis.window = {
            __liveuxFmSharedAssets: {
                i18n: { 'r16_p|en': { 'footer.hint': 'Select' } },
                iconSets: { classic: { builtin: 'classic' } },
                profileDefaults: { r16_p: { locale: 'en', iconSet: 'classic', docLang: '' } },
            },
        };
        globalThis.document = { documentElement: { lang: '' } };
        let lastUrl = '';
        globalThis.fetch = async (u) => { lastUrl = String(u); throw new Error('stop'); };
        const dlg = new DialogController();
        dlg.frameUrlValue = '/_liveux-file-manager/dialog';
        dlg.profileValue = 'r16_p';
        dlg.hasDialogTarget = true;
        dlg.dialogTarget = createFakeElement('dialog');
        dlg.dialogTarget.showModal = () => { dlg.dialogTarget.open = true; };
        dlg.hasBodyTarget = true;
        dlg.bodyTarget = createFakeElement('div');
        dlg.renderLoading = () => {};
        dlg.renderError = () => {};
        dlg.loadRuntimeModule = () => Promise.reject(new Error('stop'));

        await dlg.open({ profile: 'r16_p' });
        assert.doesNotMatch(lastUrl, /omitShared=1/, 'Empty <html lang=""> without explicit locale must NOT emit omitShared=1');

        globalThis.window.__liveuxFmSharedAssets.profileDefaults.r16_p.docLang = 'en';
        globalThis.document.documentElement.lang = 'en';
        await dlg.open({ profile: 'r16_p' });
        assert.match(lastUrl, /omitShared=1/, 'Matching non-empty <html lang="en"> must emit omitShared=1');

        // syncSharedAssetCache empty i18n recovery
        globalThis.window.__liveuxFmSharedAssets = { i18n: Object.create(null), iconSets: Object.create(null), profileDefaults: Object.create(null) };
        const missCtrl = new BrowserController();
        missCtrl.isDisconnected = false;
        missCtrl.profileValue = 'r16_miss';
        missCtrl.localeValue = 'tr';
        missCtrl.i18nValue = {};
        missCtrl.iconSetValue = {};
        missCtrl.iconSetNameValue = 'classic';
        missCtrl.i18nUrlValue = '/_liveux-file-manager/api/i18n?locale=tr';
        let fullI18nCalled = 0;
        let rerenders = 0;
        missCtrl.ensureFullI18nLoaded = async () => { fullI18nCalled += 1; };
        missCtrl.applyClientView = () => { rerenders += 1; };
        missCtrl.syncSortDirButton = () => { rerenders += 1; };
        missCtrl.syncFullscreenButton = () => { rerenders += 1; };
        missCtrl.syncSharedAssetCache();
        await Promise.resolve();
        await Promise.resolve();
        assert.equal(fullI18nCalled, 1, 'syncSharedAssetCache must fetch full i18n immediately on empty cache miss');
        assert.equal(rerenders, 3, 'syncSharedAssetCache recovery must re-render view, sortDir & fullscreen buttons');
    } finally {
        globalThis.document = prevDocOmit;
        globalThis.window = prevWinOmit;
        globalThis.fetch = prevFetchOmit;
    }

    // 3. Paket 1B #3: _pendingSessionTrees TTL, invalidateScope/clearSessionTrees timer cancellation & disconnect() flush
    const swrStore = new Map();
    const prevSS = globalThis.sessionStorage;
    globalThis.sessionStorage = {
        get length() { return swrStore.size; },
        getItem: (k) => (swrStore.has(k) ? swrStore.get(k) : null),
        setItem: (k, v) => { swrStore.set(k, String(v)); },
        removeItem: (k) => { swrStore.delete(k); },
        key: (i) => Array.from(swrStore.keys())[i] ?? null,
    };
    try {
        const swrCtrl = new BrowserController();
        swrCtrl.profileValue = 'r16_swr';
        swrCtrl.volumeValue = 'vol1';
        swrCtrl.getAvailableVolumeNames = () => new Set(['vol1', 'vol2']);
        swrCtrl.persistSessionTree('vol1', [{ path: 'docs', name: 'docs' }], 'e1');
        const entry = swrCtrl._pendingSessionTrees.get('vol1');
        assert.ok(entry && typeof entry.ts === 'number' && entry.etag === 'e1', '_pendingSessionTrees must store { folders, etag, ts }');

        // Expired pending entry must be evicted by readSessionTree
        entry.ts = Date.now() - 120000;
        assert.equal(swrCtrl.readSessionTree('vol1'), null, 'readSessionTree must expire _pendingSessionTrees entries older than 60s');
        assert.equal(swrCtrl._pendingSessionTrees.has('vol1'), false);

        // invalidateScope(tree:true) must cancel pending persist timer
        let timerFired = false;
        const tId = setTimeout(() => { timerFired = true; }, 20);
        swrCtrl._sessionTreePersistTimers = new Map([['vol1', { type: 'timeout', id: tId }]]);
        swrCtrl.invalidateScope('vol1', [], { tree: true });
        assert.equal(swrCtrl._sessionTreePersistTimers.has('vol1'), false, 'invalidateScope(tree:true) must cancel & delete pending persist timer');
        assert.equal(timerFired, false);

        // clearSessionTrees must cancel all timers (both BrowserController and sidebar_async_module)
        const tId2 = setTimeout(() => { timerFired = true; }, 20);
        swrCtrl._sessionTreePersistTimers.set('vol2', { type: 'timeout', id: tId2 });
        sidebarAsyncMod.clearSessionTrees(swrCtrl);
        assert.equal(swrCtrl._sessionTreePersistTimers.size, 0, 'sidebar_async_module.clearSessionTrees must cancel pending timers');

        // disconnect() flushes non-expired <=2000 _pendingSessionTrees to sessionStorage even without sidebar_async_module
        swrCtrl.persistSessionTree('vol1', [{ path: 'fresh', pinned: true }], 'e-fresh');
        swrCtrl._pendingSessionTrees.set('volExpired', { folders: [{ path: 'old' }], etag: '', ts: Date.now() - 90000 });
        swrCtrl._pendingSessionTrees.set('volHuge', { folders: new Array(2001).fill('x'), etag: '', ts: Date.now() });
        swrCtrl.disconnect();
        assert.ok(swrStore.has('liveux_fm_swr_tree:r16_swr:vol1'), 'disconnect() must flush fresh _pendingSessionTrees to sessionStorage');
        assert.equal(swrStore.has('liveux_fm_swr_tree:r16_swr:volExpired'), false, 'disconnect() must skip expired _pendingSessionTrees');
        assert.equal(swrStore.has('liveux_fm_swr_tree:r16_swr:volHuge'), false, 'disconnect() must skip >2000 folder _pendingSessionTrees');
    } finally {
        globalThis.sessionStorage = prevSS;
    }

    // 4. Paket 1B #4: toggleFullscreen cold double-click cancel, sync requestFullscreen on user gesture, syncFullscreenButton a11y
    const fsCold = new BrowserController();
    let resolveNavMod;
    let modFsCalls = 0;
    fsCold.ensureOverlayCssLoaded = () => Promise.resolve();
    fsCold.loadNavigationAsyncModule = () => new Promise((r) => {
        resolveNavMod = () => r({ toggleFullscreen: () => { modFsCalls += 1; } });
    });
    const coldP1 = fsCold.toggleFullscreen();
    assert.equal(fsCold._pendingFullscreen, true);
    fsCold.toggleFullscreen(); // cold double-click cancels
    assert.equal(fsCold._pendingFullscreen, false);
    resolveNavMod();
    await coldP1;
    assert.equal(modFsCalls, 0, 'Cold double-click on toggleFullscreen must cancel pending fullscreen enter');

    // Sync requestFullscreen on user gesture before overlay CSS resolves
    const prevDocFs16 = globalThis.document;
    const prevWinFs16 = globalThis.window;
    try {
        let resolveFsCss;
        let nativeReqCount = 0;
        const ancestor = { parentElement: null };
        const fsEl = createFakeElement('div');
        fsEl.parentElement = ancestor;
        fsEl.closest = () => null;
        fsEl.requestFullscreen = () => { nativeReqCount += 1; return Promise.resolve(); };
        globalThis.document = { body: { style: { overflow: '' } }, documentElement: {}, addEventListener: () => {}, removeEventListener: () => {} };
        globalThis.window = {
            __liveuxFmOverlayCssLoaded: false,
            getComputedStyle: (el) => (el === ancestor ? { transform: 'translateX(1px)' } : { transform: 'none' }),
        };
        const fsGestureCtrl = {
            element: fsEl,
            isDisconnected: false,
            prevBodyOverflow: null,
            ensureOverlayCssLoaded: () => new Promise((r) => { resolveFsCss = r; }),
            syncFullscreenButton: () => {},
            onNativeFullscreenChange: () => {},
            _detachFullscreenListener: () => {},
        };
        const gp = navAsyncMod.toggleFullscreen(fsGestureCtrl);
        assert.equal(nativeReqCount, 1, 'toggleFullscreen must invoke requestFullscreen synchronously on user gesture before awaiting overlay CSS');
        assert.equal(fsEl.classList.contains('is-fullscreen'), false, 'is-fullscreen class must still wait for overlay CSS');
        resolveFsCss();
        await gp;
        assert.equal(fsEl.classList.contains('is-fullscreen'), true);
    } finally {
        globalThis.document = prevDocFs16;
        globalThis.window = prevWinFs16;
    }

    // syncFullscreenButton a11y
    const fsBtnCtrl = new BrowserController();
    const fsBtn = createFakeElement('button');
    fsBtnCtrl.hasFullscreenBtnTarget = true;
    fsBtnCtrl.fullscreenBtnTarget = fsBtn;
    fsBtnCtrl.i18nValue = { 'actions.fullscreen': 'Fullscreen', 'actions.exit_fullscreen': 'Exit Fullscreen' };
    fsBtnCtrl.iconSetValue = {};
    fsBtnCtrl.keyboardShortcutsValue = false;
    fsBtnCtrl.isFullscreen = false;
    fsBtnCtrl.syncFullscreenButton();
    assert.equal(fsBtn.title, 'Fullscreen', 'title must omit (F) when keyboardShortcutsValue is false');
    assert.equal(fsBtn.getAttribute('aria-label'), 'Fullscreen');
    assert.equal(fsBtn.getAttribute('aria-pressed'), 'false');
    fsBtnCtrl.keyboardShortcutsValue = true;
    fsBtnCtrl.isFullscreen = true;
    fsBtnCtrl.syncFullscreenButton();
    assert.equal(fsBtn.title, 'Exit Fullscreen (F)');
    assert.equal(fsBtn.getAttribute('aria-label'), 'Exit Fullscreen');
    assert.equal(fsBtn.getAttribute('aria-pressed'), 'true');

    // 5. Paket 1B #5: toggleRecursiveSearch awaits errors + fetchRecursiveSearch triggers ensureOverlayCssLoaded
    const recErrCtrl = new BrowserController();
    recErrCtrl.isDisconnected = false;
    recErrCtrl.i18nValue = { 'errors.action_failed': 'Failed' };
    let recErrStatus = null;
    recErrCtrl.showStatus = (m, t) => { recErrStatus = { m, t }; };
    recErrCtrl.loadNavigationAsyncModule = async () => ({ toggleRecursiveSearch: async () => { throw new Error('boom'); } });
    await recErrCtrl.toggleRecursiveSearch();
    assert.deepEqual(recErrStatus, { m: 'Failed', t: 'danger' }, 'toggleRecursiveSearch must await mod.toggleRecursiveSearch so rejections are caught');

    let recOverlayCalled = 0;
    const prevFetchRec = globalThis.fetch;
    globalThis.fetch = async () => ({ ok: true, json: async () => ({ ok: true, items: [] }) });
    try {
        await navAsyncMod.fetchRecursiveSearch({
            isDisconnected: false,
            trashMode: false,
            listUrlValue: '/fm/api/list',
            rawSearchQuery: 'invoice',
            searchQuery: 'invoice',
            volumeValue: 'local',
            pathValue: '',
            typeFilterValue: 'all',
            localeValue: 'en',
            profileValue: 'default',
            isRecursiveQueryReady: () => true,
            ensureOverlayCssLoaded: () => { recOverlayCalled += 1; },
            setLoading: () => {},
            expandCompactItems: (x) => x,
            updatePerfBadge: () => {},
            applyClientView: () => {},
        });
        assert.equal(recOverlayCalled, 1, 'fetchRecursiveSearch must ensure overlay CSS is loaded');
    } finally {
        globalThis.fetch = prevFetchRec;
    }

    // 6. Paket 1B #6: showStatus A11y live region + CSS-aware auto-hide timer
    const prevWinSt = globalThis.window;
    try {
        const stCtrl = new BrowserController();
        stCtrl.isDisconnected = false;
        stCtrl.hasStatusBannerTarget = true;
        let hiddenWrites = [];
        const stEl = createFakeElement('div');
        Object.defineProperty(stEl, 'hidden', {
            get() { return this._h ?? false; },
            set(v) { this._h = v; hiddenWrites.push(v); },
        });
        stCtrl.statusBannerTarget = stEl;
        stCtrl.ensureOverlayCssLoaded = () => Promise.resolve();
        globalThis.window = { __liveuxFmOverlayCssLoaded: true, __liveuxFmOverlayCssPromise: null };

        stCtrl.showStatus('Error!', 'danger');
        assert.equal(stEl.getAttribute('role'), 'alert');
        assert.equal(stEl.getAttribute('aria-live'), 'assertive');
        assert.equal(stEl.textContent, 'Error!');
        assert.equal(hiddenWrites.includes(true), false, 'showStatus must not set hidden=true when overlay CSS is already loaded');
        clearTimeout(stCtrl.statusTimer);

        // Pending overlay CSS defers textContent & timer until CSS ready
        let resolveStCss;
        const pendingCss = new Promise((r) => { resolveStCss = r; });
        globalThis.window = { __liveuxFmOverlayCssLoaded: true, __liveuxFmOverlayCssPromise: pendingCss };
        stEl.textContent = '';
        stCtrl.statusTimer = null;
        stCtrl.showStatus('Saved!', 'success');
        assert.equal(stEl.getAttribute('role'), 'status');
        assert.equal(stEl.getAttribute('aria-live'), 'polite');
        assert.equal(stEl.textContent, '', 'showStatus must defer textContent while overlay CSS is pending');
        assert.equal(stCtrl.statusTimer, null, 'showStatus must defer auto-hide timer while overlay CSS is pending');
        resolveStCss();
        await pendingCss;
        await Promise.resolve();
        assert.equal(stEl.textContent, 'Saved!');
        assert.equal(stEl.hidden, false);
        assert.ok(stCtrl.statusTimer !== null, 'showStatus must start auto-hide timer once overlay CSS resolves');
        clearTimeout(stCtrl.statusTimer);
    } finally {
        globalThis.window = prevWinSt;
    }

    // 7. Paket 2: Inspector thumbnailsEnabledValue=false, toggleThumbnails, showSearch=false tags, dead listener & matchMedia gating, toggleTrash guard, smart runIdlePrewarm
    const prevImg = globalThis.Image;
    let imgProbed = 0;
    globalThis.Image = class { constructor() { imgProbed += 1; } };
    try {
        const inspEl = createFakeElement('aside');
        const inspCtrl = new BrowserController();
        inspCtrl.hasInspectorTarget = true;
        inspCtrl.inspectorTarget = inspEl;
        inspCtrl.inspectorModeValue = 'always';
        inspCtrl.thumbnailsEnabledValue = false;
        inspCtrl.capabilitiesValue = { showSearch: false, download: false };
        inspCtrl.i18nValue = { 'inspector.title': 'Details', 'inspector.size': 'Size', 'inspector.type': 'Type', 'inspector.modified': 'Modified', 'inspector.path': 'Path' };
        inspCtrl.iconSetValue = { builtin: 'classic' };
        inspCtrl.imageDimsCache = null;
        inspectorMod.renderInspectorPanel(inspCtrl, ['photo.jpg'], {
            kind: 'file', name: 'photo.jpg', path: 'photo.jpg', extension: 'jpg', isImage: true,
            size: 1024, url: '/uploads/photo.jpg', thumbUrl: '/thumb?path=photo.jpg', lastModified: 1700000000,
            meta: { tags: ['hero'] },
        });
        assert.doesNotMatch(inspEl.innerHTML, /<img\b/, 'Inspector must NOT render <img> when thumbnailsEnabledValue is false');
        assert.equal(imgProbed, 0, 'Inspector must skip image dimension probe when thumbnailsEnabledValue is false');
        assert.equal(inspCtrl.imageDimsCache, null, 'imageDimsCache must stay null until first write');
        assert.match(inspEl.innerHTML, /<span class="liveux-fm-tag">#hero<\/span>/, 'Inspector must render non-interactive tag span when caps.showSearch === false');
        assert.doesNotMatch(inspEl.innerHTML, /data-insp-filter-tag/, 'Inspector must not render clickable tag filter buttons when caps.showSearch === false');

        // crud_modals_module.toggleThumbnails refreshes inspector
        let inspRefreshed = 0;
        crudMod.toggleThumbnails({
            trashMode: false,
            hasInspectorTarget: true,
            inspectorModeValue: 'always',
            selectedMap: new Map([['photo.jpg', {}]]),
            applyClientView: () => {},
            renderInspector: () => { inspRefreshed += 1; },
        }, false);
        assert.equal(inspRefreshed, 1, 'toggleThumbnails must refresh inspector so stale thumbnails clear immediately');
    } finally {
        globalThis.Image = prevImg;
    }

    // Minimal read-only picker: zero dead listeners, zero matchMedia, null imageDimsCache, empty expandedFolders, zero idle prewarm, toggleTrash guarded
    const docListeners = new Set();
    const elListeners = new Set();
    const caListeners = new Set();
    let matchMediaCalls = 0;
    const prevDocGate = globalThis.document;
    const prevWinGate = globalThis.window;
    globalThis.document = {
        documentElement: { lang: 'en' },
        addEventListener: (ev) => docListeners.add(ev),
        removeEventListener: (ev) => docListeners.delete(ev),
        querySelector: () => null,
    };
    globalThis.window = {
        matchMedia: () => { matchMediaCalls += 1; return { matches: false, addEventListener() {}, removeEventListener() {} }; },
        requestIdleCallback: () => 999,
        cancelIdleCallback: () => {},
    };
    try {
        const minCtrl = new BrowserController();
        const rootEl = createFakeElement('div');
        rootEl.addEventListener = (ev) => elListeners.add(ev);
        rootEl.removeEventListener = (ev) => elListeners.delete(ev);
        const caEl = createFakeElement('div');
        caEl.addEventListener = (ev) => caListeners.add(ev);
        caEl.removeEventListener = (ev) => caListeners.delete(ev);
        minCtrl.element = rootEl;
        minCtrl.hasContentAreaTarget = true;
        minCtrl.contentAreaTarget = caEl;
        minCtrl.hasSidebarTarget = false;
        minCtrl.hasInspectorTarget = false;
        minCtrl.hasSettingsPopoverTarget = false;
        minCtrl.inspectorModeValue = 'hidden';
        minCtrl.pathValue = 'a/b';
        minCtrl.volumeValue = 'local';
        minCtrl.profileValue = 'readonly';
        minCtrl.rememberLastDirValue = false;
        minCtrl.capabilitiesValue = {
            upload: false, copy: false, move: false, allowContextMenu: false, showSettingsButton: false,
            allowDragMove: false, allowDropzoneUpload: false, showFolderTree: false, trashEnabled: false,
            createFolder: false, rename: false, delete: false, editImage: false, editMetadata: false,
            share: false, showFullscreenButton: false, showQuotaDetails: false,
        };
        minCtrl.i18nValue = { 'empty.folder': 'Empty' };
        minCtrl.iconSetValue = { builtin: 'classic' };
        minCtrl.initialItemsValue = [];
        minCtrl.initialTreeValue = [];
        minCtrl.connect();
        assert.equal(docListeners.has('paste'), false, 'Read-only picker must NOT attach document paste listener');
        assert.equal(docListeners.has('click'), false, 'Read-only picker must NOT attach document outsideClick listener');
        assert.equal(elListeners.has('contextmenu'), false, 'Read-only picker must NOT attach contextmenu listener');
        assert.equal(caListeners.has('dragstart'), false, 'Disabled allowDragMove must NOT attach dragstart listener');
        assert.equal(caListeners.has('drop'), false, 'Disabled dragMove & upload must NOT attach drop listener');
        assert.equal(matchMediaCalls, 0, 'Disabled sidebar & hidden inspector must NOT call window.matchMedia');
        assert.equal(minCtrl.imageDimsCache, null, 'connect() must lazy-allocate imageDimsCache as null');
        assert.equal(minCtrl.expandedFolders.size, 0, 'showFolderTree=false must skip populating expandedFolders');
        assert.equal(minCtrl._idlePrewarmHandle, null, 'Minimal read-only picker must skip idle overlay CSS + i18n prewarm');

        // toggleTrash guard
        let trashLoaded = 0;
        minCtrl.loadTrashModule = async () => { trashLoaded += 1; return { enterTrashMode: async () => {} }; };
        await minCtrl.toggleTrash();
        assert.equal(trashLoaded, 0, 'toggleTrash must be a no-op when capabilities.trashEnabled === false');
        minCtrl.disconnect();
    } finally {
        globalThis.document = prevDocGate;
        globalThis.window = prevWinGate;
    }

    // 8. Paket 3: dead hasDangerousUrlSegments removed, action_runtime_module built & functional
    assert.equal(typeof BrowserController.prototype.hasDangerousUrlSegments, 'undefined', 'Dead hasDangerousUrlSegments must be removed from BrowserController');
    assert.ok(fs.existsSync(path.join(assetsDir, 'dist/js/action_runtime_module.js')), 'dist/js/action_runtime_module.js must be built');
    const actCtrl = new BrowserController();
    actCtrl.isDisconnected = false;
    actCtrl.listUrlValue = '/fm/api/list';
    actCtrl.profileValue = 'default';
    actCtrl.volumeValue = 'local';
    actCtrl.capabilitiesValue = {};
    actCtrl._deriveMissingApiUrls();
    const prevFetchAct = globalThis.fetch;
    let actUrlSeen = '';
    globalThis.fetch = async (u) => { actUrlSeen = String(u); return { ok: true, json: async () => ({ ok: true }) }; };
    try {
        const res = await actCtrl.callActionJson('ping', {}, { silent: true });
        assert.equal(res?.ok, true);
        assert.equal(actUrlSeen, '/fm/api/action', 'Lazy action_runtime_module.callActionJson must resolve derived actionUrlValue via _getApiUrl');
    } finally {
        globalThis.fetch = prevFetchAct;
    }
});

test('Deep Audit Hardening: GrapesJS/Editor.js HTML escaping, sanitizeInlineSvg prefix/quote-safe resize, builtin_icons prototype guard, dialog showModal recovery', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const { openFileManagerForGrapesJs } = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/grapesjs_adapter.js')).href);
    const { openFileManagerForEditorJs } = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/editorjs_adapter.js')).href);
    const builtinIconsMod = await import(pathToFileURL(path.join(assetsDir, 'js/builtin_icons_module.js')).href);

    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    const prevDOMParser = globalThis.DOMParser;
    const prevXMLSerializer = globalThis.XMLSerializer;
    const prevFetch = globalThis.fetch;

    try {
        // 1. [SEC-1] GrapesJS link content HTML escaping
        const xssTitle = 'Report <img src=x onerror="alert(1)"> & "quotes"';
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [{ url: '/uploads/report.pdf', name: xssTitle, isImage: false }],
            },
        };
        globalThis.document = undefined;
        const gjsComponents = [];
        await openFileManagerForGrapesJs({
            getSelected: () => null,
            addComponents: (cmp) => gjsComponents.push(cmp),
        }, { multiple: true });
        assert.equal(gjsComponents.length, 1);
        assert.equal(gjsComponents[0].type, 'link');
        assert.ok(!gjsComponents[0].content.includes('<img'), 'GrapesJS link content must escape HTML tags');
        assert.ok(gjsComponents[0].content.includes('&lt;img') && gjsComponents[0].content.includes('&quot;quotes&quot;'));

        // 2. [SEC-2] Editor.js image caption HTML escaping (both image and simpleImage block types)
        const xssCaption = 'Cap <svg onload=alert(1)> & "test"';
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [{ url: '/uploads/pic.png', name: 'pic.png', isImage: true, meta: { caption: xssCaption } }],
            },
        };
        const ejsBlocks = [];
        const fakeEjs = { blocks: { insert: (type, data) => ejsBlocks.push({ type, data }) } };
        await openFileManagerForEditorJs(fakeEjs, { imageBlockType: 'image' });
        await openFileManagerForEditorJs(fakeEjs, { imageBlockType: 'simpleImage' });
        assert.equal(ejsBlocks.length, 2);
        for (const blk of ejsBlocks) {
            assert.ok(!blk.data.caption.includes('<svg'), `Editor.js ${blk.type} caption must escape HTML tags`);
            assert.ok(blk.data.caption.includes('&lt;svg') && blk.data.caption.includes('&quot;test&quot;'));
        }

        // 3. [SEC-3] sanitizeInlineSvg rejects namespace-prefixed SVG roots & resizes templates with '>' inside quoted attrs
        const SVG_NS = 'http://www.w3.org/2000/svg';
        const bCtrl = new BrowserController();
        globalThis.DOMParser = class {
            parseFromString(src) {
                if (src.includes('x:svg')) {
                    return {
                        documentElement: {
                            localName: 'svg',
                            prefix: 'x',
                            namespaceURI: SVG_NS,
                            attributes: [],
                            querySelectorAll: () => [],
                        },
                        querySelector: () => null,
                    };
                }
                const svgEl = {
                    localName: 'svg',
                    prefix: null,
                    namespaceURI: SVG_NS,
                    attributes: [
                        { name: 'viewBox', localName: 'viewBox', value: '0 0 24 24' },
                        { name: 'aria-label', localName: 'aria-label', value: 'a > b' },
                        { name: 'width', localName: 'width', value: '24' },
                        { name: 'height', localName: 'height', value: '24' },
                    ],
                    querySelectorAll: () => [],
                    setAttribute() {},
                    removeAttribute() {},
                };
                return {
                    documentElement: svgEl,
                    querySelector: () => null,
                    createTreeWalker: () => ({ nextNode: () => null }),
                };
            }
        };
        globalThis.XMLSerializer = class {
            serializeToString() {
                return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-label="a > b" width="24" height="24"><path d="M0 0h24v24H0z"/></svg>';
            }
        };

        const prefixedRes = bCtrl.sanitizeInlineSvg('<x:svg xmlns:x="http://www.w3.org/2000/svg"><x:path d="M0 0"/></x:svg>', 24);
        assert.equal(prefixedRes, '', 'sanitizeInlineSvg must reject namespace-prefixed SVG roots');

        const quoteGtSrc = '<svg xmlns="http://www.w3.org/2000/svg" aria-label="a > b" width="24" height="24"><path d="M0 0h24v24H0z"/></svg>';
        const firstPass = bCtrl.sanitizeInlineSvg(quoteGtSrc, 24);
        assert.ok(firstPass.includes('aria-label="a > b"'));
        const cachedResize = bCtrl.sanitizeInlineSvg(quoteGtSrc, 48);
        assert.ok(cachedResize.includes('aria-label="a > b"'), 'Cached SVG resize must preserve quoted attributes containing >');
        assert.ok(cachedResize.includes('width="48" height="48">'), `Cached SVG resize must cleanly inject new dimensions, got: ${cachedResize}`);
        assert.ok(!cachedResize.includes('width="24"'), 'Cached SVG resize must strip previous width attribute');

        // 4. [SEC-4] builtin_icons_module.patchPendingBuiltinIcons guards prototype keys
        let outerHtmlMutated = false;
        let removedAttrs = [];
        const protoSlot = {
            dataset: { pendingBuiltinFolder: 'toString', iconPx: '22' },
            firstElementChild: {
                tagName: 'svg',
                set outerHTML(_) { outerHtmlMutated = true; },
            },
            removeAttribute(a) { removedAttrs.push(a); },
        };
        builtinIconsMod.patchPendingBuiltinIcons({
            isDisconnected: false,
            element: {
                querySelectorAll(sel) {
                    return sel === '[data-pending-builtin-folder]' ? [protoSlot] : [];
                },
            },
        }, () => '');
        assert.equal(outerHtmlMutated, false, 'patchPendingBuiltinIcons must NOT read Object.prototype properties such as toString');
        assert.ok(removedAttrs.includes('data-pending-builtin-folder'));

        // 5. [BUG-1] DialogController.handleGlobalOpen recovers cleanly when dialog.showModal() throws InvalidStateError
        const dlgCtrl = new DialogController();
        let scrollLockArg = null;
        let fetchCalled = false;
        globalThis.fetch = async () => { fetchCalled = true; return { ok: true, text: async () => '' }; };
        dlgCtrl.hasDialogTarget = true;
        dlgCtrl.dialogTarget = {
            open: false,
            removeAttribute() {},
            setAttribute() {},
            showModal() {
                const err = new Error('The element is not connected.');
                err.name = 'InvalidStateError';
                throw err;
            },
        };
        dlgCtrl.frameUrlValue = '/_liveux-file-manager/dialog';
        dlgCtrl.profileValue = 'default';
        dlgCtrl.isBrowserCssLoaded = () => true;
        dlgCtrl.applyDialogLocale = () => {};
        dlgCtrl.syncScrollLock = (v) => { scrollLockArg = v; };

        let resolvedFiles = null;
        await dlgCtrl.handleGlobalOpen({
            detail: {
                resolve: (files) => { resolvedFiles = files; },
            },
        });
        assert.deepEqual(resolvedFiles, [], 'handleGlobalOpen must resolve pendingResolve([]) when dialog.showModal() throws');
        assert.equal(dlgCtrl.pendingResolve, null, 'handleGlobalOpen must clear pendingResolve on showModal() failure');
        assert.equal(scrollLockArg, false, 'handleGlobalOpen must call syncScrollLock(false) on showModal() failure');
        assert.equal(fetchCalled, false, 'handleGlobalOpen must return early without fetching when showModal() throws');

        // 6. Verify dead internal exports were removed from assets/js/*.js
        const [cssMod, imgEdMod, inspMod, kbMod, navMod, themeMod, upEngMod, upModMod, urlMod] = await Promise.all([
            import(pathToFileURL(path.join(assetsDir, 'js/css_sanitizer_module.js')).href),
            import(pathToFileURL(path.join(assetsDir, 'js/image_editor_module.js')).href),
            import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href),
            import(pathToFileURL(path.join(assetsDir, 'js/keyboard_module.js')).href),
            import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
            import(pathToFileURL(path.join(assetsDir, 'js/theme_css_module.js')).href),
            import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href),
            import(pathToFileURL(path.join(assetsDir, 'js/upload_modal_module.js')).href),
            import(pathToFileURL(path.join(assetsDir, 'js/url_guard_module.js')).href),
        ]);
        const removedChecks = [
            ['css_sanitizer_module.hasDangerousCssTokens', cssMod.hasDangerousCssTokens],
            ['image_editor_module.openImageEditorModalImpl', imgEdMod.openImageEditorModalImpl],
            ['inspector_module.detachInspectorDelegation', inspMod.detachInspectorDelegation],
            ['keyboard_module.trapFocusInOverlay', kbMod.trapFocusInOverlay],
            ['navigation_async_module.ensurePagerListeners', navMod.ensurePagerListeners],
            ['theme_css_module.waitForStylesheetLink', themeMod.waitForStylesheetLink],
            ['theme_css_module.isCoreCssPresent', themeMod.isCoreCssPresent],
            ['upload_engine_module.uploadPartViaPresignedPut', upEngMod.uploadPartViaPresignedPut],
            ['upload_engine_module.processDirectMultipartJob', upEngMod.processDirectMultipartJob],
            ['upload_engine_module.processDirectUploadJob', upEngMod.processDirectUploadJob],
            ['upload_engine_module.hasActiveImageConstraints', upEngMod.hasActiveImageConstraints],
            ['upload_engine_module.stopAndNotifyCancelledJob', upEngMod.stopAndNotifyCancelledJob],
            ['upload_modal_module.formatImageConstraintsHint', upModMod.formatImageConstraintsHint],
            ['upload_modal_module.parseAspectRatioValue', upModMod.parseAspectRatioValue],
            ['upload_modal_module.openCancelUploadConfirmModal', upModMod.openCancelUploadConfirmModal],
            ['upload_modal_module.detachUploadQueueDelegation', upModMod.detachUploadQueueDelegation],
            ['url_guard_module.UNSAFE_URL_CONTROL_RE', urlMod.UNSAFE_URL_CONTROL_RE],
            ['url_guard_module.URL_FILLER_RE', urlMod.URL_FILLER_RE],
            ['url_guard_module.ENCODED_CONTROL_URL_RE', urlMod.ENCODED_CONTROL_URL_RE],
            ['url_guard_module.SAFE_ROOT_URL_RE', urlMod.SAFE_ROOT_URL_RE],
        ];
        for (const [label, val] of removedChecks) {
            assert.equal(val, undefined, `Internal helper/constant ${label} must not be exported`);
        }
    } finally {
        globalThis.window = prevWindow;
        globalThis.document = prevDocument;
        globalThis.DOMParser = prevDOMParser;
        globalThis.XMLSerializer = prevXMLSerializer;
        globalThis.fetch = prevFetch;
    }
});

test('Deep Audit Hardening 2: PDF iframe fail-closed, S3 multipart retry reset & progress guard, preFlightError retry guard, detached context-menu leak & crop bounds', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const previewMod = await import(pathToFileURL(path.join(assetsDir, 'js/preview_lightbox_module.js')).href);
    const uploadEngMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);
    const ctxMod = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);
    const crudMod = await import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href);
    const clipMod = await import(pathToFileURL(path.join(assetsDir, 'js/clipboard_bulk_module.js')).href);
    const trixMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/trix_adapter.js')).href);

    const prevFetch = globalThis.fetch;
    const prevXhr = globalThis.XMLHttpRequest;
    const prevWindow = globalThis.window;

    try {
        // 1a. PDF lightbox fails closed when downloadUrl is missing (never falls back to raw item.url in unsandboxed <iframe>)
        const bPdf = new BrowserController();
        bPdf.i18nValue = { 'errors.preview_unsupported': 'Preview not supported', 'preview.loading': 'Loading...' };
        bPdf.capabilitiesValue = { allowPdfPreview: true, download: true };
        bPdf.profileValue = 'default';
        bPdf.volumeValue = 'local';
        bPdf.localeValue = 'en';
        const stageEl = createFakeElement('div');
        bPdf.hasLightboxStageTarget = true;
        bPdf.lightboxStageTarget = stageEl;
        bPdf.hasLightboxCounterTarget = false;
        bPdf.hasLightboxTitleTarget = false;
        bPdf.hasLightboxDownloadTarget = false;
        bPdf.hasLightboxMetaTarget = false;
        bPdf.hasLightboxPrevTarget = false;
        bPdf.hasLightboxNextTarget = false;
        bPdf.lightboxItems = [{
            kind: 'file',
            name: 'polyglot.pdf',
            path: 'polyglot.pdf',
            extension: 'pdf',
            url: '/uploads/polyglot.pdf',
            downloadUrl: '',
        }];
        bPdf.lightboxIndex = 0;
        bPdf.isLightboxOpen = () => true;

        await previewMod.renderLightboxCurrent(bPdf);
        assert.doesNotMatch(stageEl.innerHTML, /<iframe\b/i, 'PDF without hardened downloadUrl must NOT render an <iframe>');
        assert.match(stageEl.innerHTML, /Preview not supported/, 'PDF without hardened downloadUrl must show preview_unsupported fallback');

        // 1b. previewTextUrl guards empty URL and uses & when query string already exists
        let fetchedTextUrls = [];
        globalThis.fetch = async (url) => {
            fetchedTextUrls.push(String(url));
            return { ok: true, json: async () => ({ ok: true, content: 'hello' }) };
        };
        bPdf.lightboxItems = [{ kind: 'file', name: 'readme.txt', path: 'readme.txt', extension: 'txt' }];
        bPdf.lightboxIndex = 0;
        bPdf.previewTextUrlValue = '';
        await previewMod.renderLightboxCurrent(bPdf);
        assert.equal(fetchedTextUrls.length, 0, 'Empty previewTextUrl must not call fetch');
        assert.match(stageEl.innerHTML, /Preview not supported/);

        bPdf.previewTextUrlValue = '/_liveux-file-manager/preview-text?v=1';
        await previewMod.renderLightboxCurrent(bPdf);
        assert.equal(fetchedTextUrls.length, 1);
        assert.match(fetchedTextUrls[0], /\/preview-text\?v=1&profile=default/, 'previewTextUrl with existing query must append with &');

        // 2a. Direct S3 multipart fatal part error clears job.directMultipart and best-effort aborts completionToken
        const abortedTokens = [];
        let capturedProgressHandler = null;
        let xhrMode = 'missing-etag';
        globalThis.XMLHttpRequest = class FakeXhr {
            constructor() {
                this.upload = {};
                this.status = 200;
            }
            open() {}
            setRequestHeader() {}
            abort() { this.onabort?.(); }
            getResponseHeader(name) {
                if (xhrMode === 'ok' && name.toLowerCase() === 'etag') {
                    return '"etag-part-1"';
                }
                return null;
            }
            send() {
                capturedProgressHandler = this.upload.onprogress || null;
                if (xhrMode === 'progress-only') {
                    return;
                }
                queueMicrotask(() => {
                    this.onload?.();
                });
            }
        };

        globalThis.fetch = async (url, init) => {
            const u = String(url);
            if (u.includes('/presign-abort')) {
                const body = JSON.parse(init.body);
                abortedTokens.push(body.completionToken);
                return { ok: true, json: async () => ({ ok: true }) };
            }
            if (u.includes('/presign-complete')) {
                return { ok: false, status: 400, json: async () => ({ ok: false, error: 'Expired upload token' }) };
            }
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    ok: true,
                    mode: 'multipart',
                    completionToken: 'tok-mp-fatal',
                    partSize: 5242880,
                    parts: [{ partNumber: 1, size: 1024, uploadUrl: 'https://s3.example.com/bucket/part1' }],
                }),
            };
        };

        const makeUploadCtrl = () => ({
            isDisconnected: false,
            profileValue: 'default',
            volumeValue: 's3',
            maxRetriesValue: 0,
            parallelUploadsValue: 1,
            directUploadValue: { enabled: true, fallbackToServer: false },
            presignUrlValue: '/_liveux-file-manager/presign',
            presignCompleteUrlValue: '/_liveux-file-manager/presign-complete',
            presignAbortUrlValue: '/_liveux-file-manager/presign-abort',
            uploadJobs: [],
            activeUploads: 1,
            shouldUseDirectUpload: () => true,
            maybeFlushPostUploadRefresh: async () => {},
            csrfHeaders: () => ({}),
            t: (k) => k,
            showStatus: () => {},
            renderUploadQueue: () => {},
            pumpUploadQueue: () => {},
        });

        const uCtrl = makeUploadCtrl();
        const mpJob = {
            id: 'job-mp-1',
            file: { name: 'big.bin', size: 1024, type: 'application/octet-stream', slice: () => new Uint8Array(1024) },
            targetDir: '',
            volume: 's3',
            status: 'uploading',
            paused: false,
            cancelled: false,
            error: null,
            retryCount: 0,
            totalChunks: 1,
            chunkIndex: 0,
            directUpload: true,
            directMultipart: null,
        };
        uCtrl.uploadJobs = [mpJob];
        await uploadEngMod.processUploadJob(uCtrl, mpJob);
        assert.equal(mpJob.status, 'error');
        assert.equal(mpJob.directMultipart, null, 'Fatal part error must clear job.directMultipart so Retry re-presigns cleanly');
        assert.deepEqual(abortedTokens, ['tok-mp-fatal'], 'Fatal part error must best-effort abort presigned multipart upload');

        // 2b. Non-5xx presignComplete failure (400) clears job.directMultipart and best-effort aborts completionToken
        abortedTokens.length = 0;
        xhrMode = 'ok';
        const mpJob2 = {
            id: 'job-mp-2',
            file: { name: 'big2.bin', size: 1024, type: 'application/octet-stream', slice: () => new Uint8Array(1024) },
            targetDir: '',
            volume: 's3',
            status: 'uploading',
            paused: false,
            cancelled: false,
            error: null,
            retryCount: 0,
            totalChunks: 1,
            chunkIndex: 0,
            directUpload: true,
            directMultipart: null,
        };
        uCtrl.uploadJobs = [mpJob2];
        uCtrl.activeUploads = 1;
        await uploadEngMod.processUploadJob(uCtrl, mpJob2);
        assert.equal(mpJob2.status, 'error');
        assert.equal(mpJob2.directMultipart, null, 'Non-5xx presignComplete failure must clear job.directMultipart');
        assert.deepEqual(abortedTokens, ['tok-mp-fatal'], 'Non-5xx presignComplete failure must best-effort abort completionToken');

        // 2c. Multipart onprogress guard ignores stale progress after job is paused
        xhrMode = 'progress-only';
        capturedProgressHandler = null;
        let progressRenderCalls = 0;
        const uCtrlProg = makeUploadCtrl();
        uCtrlProg.renderUploadQueue = () => { progressRenderCalls += 1; };
        const mpJobProg = {
            id: 'job-mp-3',
            file: { name: 'prog.bin', size: 1024, type: 'application/octet-stream', slice: () => new Uint8Array(1024) },
            targetDir: '',
            volume: 's3',
            status: 'uploading',
            paused: false,
            cancelled: false,
            error: null,
            retryCount: 0,
            totalChunks: 1,
            chunkIndex: 0,
            directUpload: true,
            directMultipart: null,
        };
        uCtrlProg.uploadJobs = [mpJobProg];
        const pumpPromise = uploadEngMod.processUploadJob(uCtrlProg, mpJobProg);
        await new Promise((r) => setTimeout(r, 10));
        assert.equal(typeof capturedProgressHandler, 'function');
        const stateRef = mpJobProg.directMultipart;
        mpJobProg.paused = true;
        const rendersBeforeStaleProgress = progressRenderCalls;
        capturedProgressHandler({ lengthComputable: true, loaded: 512 });
        assert.equal(stateRef.inFlightBytes.size, 0, 'Paused job must ignore stale multipart onprogress events');
        assert.equal(progressRenderCalls, rendersBeforeStaleProgress, 'Paused job must not re-render queue on stale progress');
        mpJobProg.abortController?.abort();
        await pumpPromise;

        // 3. resumeUploadJob refuses to resume preFlightError jobs
        let pumpedPreFlight = false;
        const pfCtrl = makeUploadCtrl();
        pfCtrl.pumpUploadQueue = () => { pumpedPreFlight = true; };
        const pfJob = {
            id: 'job-pf-1',
            status: 'error',
            error: 'File too large',
            preFlightError: true,
            paused: false,
            cancelled: false,
        };
        pfCtrl.uploadJobs = [pfJob];
        uploadEngMod.resumeUploadJob(pfCtrl, 'job-pf-1');
        assert.equal(pumpedPreFlight, false, 'resumeUploadJob must NOT resume preFlightError jobs');
        assert.equal(pfJob.status, 'error');
        assert.equal(pfJob.error, 'File too large');

        // 4. Context menu delegation extracts elVolume instead of retaining live DOM element el
        const menuEl = createFakeElement('div');
        let menuClickHandler = null;
        menuEl.addEventListener = (ev, fn) => {
            if (ev === 'click') {
                menuClickHandler = fn;
            }
        };
        menuEl.contains = () => true;
        let navigated = null;
        const bCtx = new BrowserController();
        bCtx.i18nValue = { 'actions.open': 'Open' };
        bCtx.capabilitiesValue = { allowContextMenu: true };
        bCtx.volumeValue = 'local';
        bCtx.pathValue = '';
        bCtx.hasContextMenuTarget = true;
        bCtx.contextMenuTarget = menuEl;
        bCtx.hasContentAreaTarget = false;
        bCtx.selectedMap = new Map();
        bCtx.pinnedFolders = new Set();
        bCtx.hideContextMenu = () => {};
        bCtx.closeSettingsPopover = () => {};
        bCtx.navigateTo = (p, v) => { navigated = { p, v }; };
        globalThis.window = { innerWidth: 1280, innerHeight: 800 };

        const folderEl = createFakeElement('div');
        folderEl.dataset = { ctxKind: 'folder', path: 'docs', name: 'docs', volume: 'archive' };
        ctxMod.showContextMenuForElement(bCtx, folderEl, 20, 20);
        // Mutate the original DOM element's dataset to prove state stored primitive elVolume, not live el
        folderEl.dataset.volume = 'mutated';
        assert.equal(typeof menuClickHandler, 'function');
        const openBtn = { dataset: { ctx: 'open' }, closest: (sel) => (sel === '[data-ctx]' ? openBtn : null) };
        await menuClickHandler({ target: openBtn, stopPropagation: () => {} });
        assert.deepEqual(navigated, { p: 'docs', v: 'archive' }, 'Context menu must use snapshotted elVolume rather than live DOM el');

        // 5. Image editor crop bounds clamp sx/sy to [0, rotW - 1] / [0, rotH - 1]
        const imgEdSrc = fs.readFileSync(path.join(assetsDir, 'js/image_editor_module.js'), 'utf8');
        assert.match(imgEdSrc, /Math\.min\(Math\.max\(0,\s*rotW\s*-\s*1\),\s*Math\.max\(0,\s*Math\.round\(rect\.x\s*\*\s*rotW\)\)\)/);
        assert.match(imgEdSrc, /Math\.min\(Math\.max\(0,\s*rotH\s*-\s*1\),\s*Math\.max\(0,\s*Math\.round\(rect\.y\s*\*\s*rotH\)\)\)/);

        // 6. Post-await isDisconnected guards in crud_modals_module & clipboard_bulk_module + trix_adapter .catch
        let trashFetched = false;
        let dirRefreshed = false;
        const discCtrl = {
            isDisconnected: false,
            trashMode: true,
            volumeValue: 'local',
            pathValue: '',
            capabilitiesValue: { confirmDelete: false, usageGuard: false, clearCache: true },
            getCapabilities: () => ({ confirmDelete: false, usageGuard: false, clearCache: true }),
            closeSettingsPopover: () => {},
            callAction: async () => {
                discCtrl.isDisconnected = true;
                return true;
            },
            pruneClipboardPaths: () => {},
            clearSelection: () => {},
            invalidateClientCaches: () => {},
            invalidateScope: () => {},
            fetchTrash: async () => { trashFetched = true; },
            refreshFullTree: async () => { dirRefreshed = true; },
            refreshDirectoryAndTree: async () => { dirRefreshed = true; },
        };
        await crudMod.openDeleteModal(discCtrl, ['a.txt'], 'a.txt');
        assert.equal(trashFetched, false, 'openDeleteModal must not call fetchTrash after controller disconnects');
        assert.equal(dirRefreshed, false, 'openDeleteModal must not refresh tree after controller disconnects');

        discCtrl.isDisconnected = false;
        await clipMod.clearCache(discCtrl, 'dir');
        assert.equal(dirRefreshed, false, 'clearCache must not refresh tree/directory after controller disconnects');

        // trix_adapter bindTrixFileManager swallows rejected openFileManagerForTrix without unhandled rejection
        globalThis.window = {
            LiveUXFileManager: {
                open: () => Promise.reject(new Error('dialog unavailable')),
            },
        };
        let clickCb = null;
        const fakeBtn = {
            addEventListener: (ev, fn) => { if (ev === 'click') { clickCb = fn; } },
            removeEventListener: () => {},
        };
        const unbind = trixMod.bindTrixFileManager({ editor: {} }, fakeBtn);
        assert.equal(typeof clickCb, 'function');
        clickCb({ preventDefault: () => {} });
        await new Promise((r) => setTimeout(r, 10));
        unbind();
    } finally {
        globalThis.fetch = prevFetch;
        globalThis.XMLHttpRequest = prevXhr;
        globalThis.window = prevWindow;
    }
});

test('Deep Audit Hardening 3: fetchDirectory import-failure cleanup, picker writeGalleryValues/clearSingle, cancelTrashState, drop sourceVolume snapshot & dead-code removal', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const [navMod, dragMod, trashMod, sidebarMod, cssMod] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/drag_drop_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/sidebar_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/css_sanitizer_module.js')).href),
    ]);

    const prevFetch = globalThis.fetch;
    try {
        // 1. fetchDirectory() lazy import failure recovery
        let capturedSignal = null;
        globalThis.fetch = (_url, init) => {
            capturedSignal = init?.signal || null;
            return new Promise(() => {});
        };
        const fdCtrl = new BrowserController();
        fdCtrl.isDisconnected = false;
        fdCtrl.listUrlValue = '/_liveux-file-manager/list';
        fdCtrl.profileValue = 'default';
        fdCtrl.volumeValue = 'local';
        fdCtrl.localeValue = 'en';
        fdCtrl.dirCache = new Map();
        fdCtrl.dirMeta = new Map();
        fdCtrl.dirEtags = new Map();
        fdCtrl.i18nValue = { 'errors.network': 'Network error', 'errors.action_failed': 'Action failed' };
        const loadingStates = [];
        const statusCalls = [];
        fdCtrl.setLoading = (v) => loadingStates.push(v);
        fdCtrl.showStatus = (msg, type) => statusCalls.push({ msg, type });
        fdCtrl.loadNavigationAsyncModule = async () => { throw new Error('chunk 404'); };

        const fdRes = await fdCtrl.fetchDirectory('local', '', false);
        assert.equal(fdRes, false, 'fetchDirectory must return false when lazy navigation module fails to load');
        assert.equal(capturedSignal?.aborted, true, 'fetchDirectory must abort in-flight fetch on lazy import failure');
        assert.equal(fdCtrl.abortController, null, 'fetchDirectory must clear abortController on lazy import failure');
        assert.deepEqual(loadingStates, [true, false], 'fetchDirectory must reset loading state to false');
        assert.equal(statusCalls.length, 1);
        assert.equal(statusCalls[0].msg, 'Network error');
        assert.equal(statusCalls[0].type, 'danger');

        // Silent mode must not emit toast
        statusCalls.length = 0;
        const fdSilent = await fdCtrl.fetchDirectory('local', '', true);
        assert.equal(fdSilent, false);
        assert.equal(statusCalls.length, 0, 'silent fetchDirectory must not call showStatus on lazy import failure');

        // 2. _tryLoad and copyTextToClipboard swallow lazy chunk rejections cleanly
        statusCalls.length = 0;
        fdCtrl.loadClipboardBulkModule = async () => { throw new Error('offline'); };
        const tryRes = await fdCtrl._tryLoad('loadClipboardBulkModule');
        assert.equal(tryRes, null);
        assert.equal(statusCalls.length, 1);
        assert.equal(statusCalls[0].msg, 'Action failed');

        const copyRes = await fdCtrl.copyTextToClipboard('https://example.com/a.jpg');
        assert.equal(copyRes, false, 'copyTextToClipboard must return false on lazy module load failure');

        // Event-driven methods using _tryLoad must not leak unhandled rejections
        fdCtrl.loadDragDropModule = async () => { throw new Error('offline'); };
        fdCtrl.hideContextMenu = () => {};
        fdCtrl.hideDropOverlay = () => {};
        fdCtrl.cancelSearchTimers = () => {};
        fdCtrl.cancelRecursiveSearch = () => {};
        assert.equal(await fdCtrl.navigateTo('docs', 'local'), null);
        assert.equal(await fdCtrl.refreshCurrent(), undefined);
        assert.equal(await fdCtrl.refreshDirectoryAndTree(), null);
        assert.equal(await fdCtrl.fetchServerPage(2), null);

        // 3. Missing target guards: drag_drop_module, trash_module, PickerController.clearSingle
        const modalLessCtrl = new BrowserController();
        modalLessCtrl.dirCache = new Map();
        modalLessCtrl.selectedMap = new Map();
        modalLessCtrl.confirmMoveValue = true;
        modalLessCtrl.volumeValue = 'volA';
        modalLessCtrl.volumeLabelValue = 'Vol A';
        modalLessCtrl.capabilitiesValue = { move: true, copy: true };
        modalLessCtrl.i18nValue = {
            'modals.move_confirm_title': 'Confirm Move',
            'modals.move_confirm_message': 'Move {name} to {target}?',
            'modals.target': 'Target',
            'actions.move_verb': 'Move',
            'actions.cancel': 'Cancel',
            'trash.confirm_purge_title': 'Purge',
            'trash.confirm_purge_message': 'Purge?',
            'trash.confirm_empty_title': 'Empty',
            'trash.confirm_empty_message': 'Empty?',
            'actions.delete_permanent': 'Delete',
            'actions.empty_trash': 'Empty',
        };
        modalLessCtrl.hasModalBodyTarget = false;
        modalLessCtrl.openModal = () => {};
        modalLessCtrl.runActiveDragCleanup = () => {};
        modalLessCtrl.ensureOverlayCssLoaded = async () => {};
        modalLessCtrl.trashMode = true;
        await assert.doesNotReject(async () => {
            await dragMod.handleFolderDropSnapshot(modalLessCtrl, {
                targetDir: 'dest',
                targetVolume: 'volA',
                sourceVolume: 'volA',
                ctrlKey: false,
                altKey: false,
                dragItem: { path: 'a.txt', name: 'a.txt', hasFolder: false },
                snapshot: { items: [], files: [] },
            });
            await trashMod.purgeTrash(modalLessCtrl, 'trash-1');
            await trashMod.emptyTrash(modalLessCtrl);
        });

        const picker = new PickerController();
        picker.hasInputTarget = false;
        picker.isDisabled = () => false;
        assert.doesNotThrow(() => picker.clearSingle(), 'clearSingle must guard missing inputTarget');

        // 4. cancelTrashState aborts trashAbortController, resets flags, bumps token & syncs UI
        let trashAborted = false;
        let trashUiSynced = 0;
        const trashCtrl = {
            _pendingTrashEnter: true,
            _trashToggleToken: 4,
            trashAbortController: { abort: () => { trashAborted = true; } },
            trashMode: true,
            syncTrashUi: () => { trashUiSynced += 1; },
        };
        navMod.cancelTrashState(trashCtrl);
        assert.equal(trashAborted, true);
        assert.equal(trashCtrl.trashAbortController, null);
        assert.equal(trashCtrl._pendingTrashEnter, false);
        assert.equal(trashCtrl._trashToggleToken, 5);
        assert.equal(trashCtrl.trashMode, false);
        assert.equal(trashUiSynced, 1);

        // 5. onFolderDrop snapshots sourceVolume before lazy drag-drop import resolves
        let receivedDropCtx = null;
        const dropCtrl = new BrowserController();
        dropCtrl.volumeValue = 'vol_source';
        dropCtrl.trashMode = false;
        dropCtrl.isDisconnected = false;
        dropCtrl.dragging = { path: 'photo.jpg', name: 'photo.jpg', hasFolder: false };
        dropCtrl.hideDropOverlay = () => {};
        dropCtrl.snapshotDataTransfer = () => ({ items: [], files: [] });
        dropCtrl.loadDragDropModule = async () => {
            // Simulate user switching active volume while lazy module is loading
            dropCtrl.volumeValue = 'vol_switched';
            return {
                handleFolderDropSnapshot: (_c, ctx) => {
                    receivedDropCtx = ctx;
                },
            };
        };
        await dropCtrl.onFolderDrop({
            preventDefault: () => {},
            stopPropagation: () => {},
            currentTarget: {
                classList: { remove: () => {} },
                dataset: { folderPath: 'archive', volume: 'vol_dest' },
            },
            ctrlKey: false,
            altKey: false,
            dataTransfer: null,
        });
        assert.equal(receivedDropCtx?.sourceVolume, 'vol_source', 'onFolderDrop must snapshot sourceVolume synchronously');

        // Verify handleFolderDropSnapshot forwards dropCtx.sourceVolume to callAction
        const moveCalls = [];
        const moveCtrl = new BrowserController();
        moveCtrl.dirCache = new Map();
        moveCtrl.selectedMap = new Map();
        moveCtrl.volumeValue = 'vol_switched';
        moveCtrl.confirmMoveValue = false;
        moveCtrl.capabilitiesValue = { move: true, copy: true };
        moveCtrl.runActiveDragCleanup = () => {};
        moveCtrl.pruneClipboardPaths = () => {};
        moveCtrl.clearSelection = () => {};
        moveCtrl.invalidateScope = () => {};
        moveCtrl.refreshDirectoryAndTree = async () => {};
        moveCtrl.callAction = async (action, payload) => {
            moveCalls.push({ action, payload });
            return true;
        };
        await dragMod.handleFolderDropSnapshot(moveCtrl, {
            targetDir: 'archive',
            targetVolume: 'vol_dest',
            sourceVolume: 'vol_source',
            ctrlKey: false,
            altKey: false,
            dragItem: { path: 'photo.jpg', name: 'photo.jpg', hasFolder: false },
            snapshot: { items: [], files: [] },
        });
        assert.equal(moveCalls.length, 1);
        assert.equal(moveCalls[0].payload.volume, 'vol_source', 'handleFolderDropSnapshot must use snapshotted dropCtx.sourceVolume');

        // 6. PickerController.writeGalleryValues filters invalid entries before serializing & dispatching
        const galleryPicker = new PickerController();
        galleryPicker.multipleValue = true;
        galleryPicker.hasInputTarget = true;
        galleryPicker.inputTarget = { value: '' };
        galleryPicker.notifyInputUpdated = () => {};
        let dispatchedDetail = null;
        galleryPicker.element = {
            dispatchEvent: (ev) => { dispatchedDetail = ev.detail; },
        };
        galleryPicker.writeGalleryValues(['a.jpg', '', null, 42, 'b.png']);
        assert.equal(galleryPicker.inputTarget.value, JSON.stringify(['a.jpg', 'b.png']));
        assert.deepEqual(dispatchedDetail?.values, ['a.jpg', 'b.png']);

        // 7. Verified dead code removed
        assert.equal(sidebarMod.readSessionTree, undefined, 'Dead sidebar_async_module.readSessionTree must be removed');
        assert.equal(typeof DialogController.prototype.prewarmThemeCss, 'undefined', 'Dead DialogController.prewarmThemeCss must be removed');
        assert.equal(typeof BrowserController.prototype.hasFixedContainingBlockAncestor, 'undefined', 'Dead BrowserController.hasFixedContainingBlockAncestor must be removed');
        assert.equal(typeof BrowserController.prototype.applyLightboxZoom, 'undefined', 'Dead BrowserController.applyLightboxZoom must be removed');
        assert.equal(typeof PickerController.prototype.hasDangerousUrlSegments, 'undefined', 'Dead PickerController.hasDangerousUrlSegments must be removed');
        assert.equal(cssMod.decodeCssEscapes, undefined, 'css_sanitizer_module.decodeCssEscapes must not be exported');
        assert.equal(cssMod.stripCssCommentsPreservingStrings, undefined, 'css_sanitizer_module.stripCssCommentsPreservingStrings must not be exported');
    } finally {
        globalThis.fetch = prevFetch;
    }
});

test('Deep Audit Hardening 4: modalBodyTarget guards, lightbox controls/isDisconnected guards, canvas ctx null guard & dead code removal', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const [uploadMod, secMod, moveMod, crudMod, previewMod] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/upload_modal_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/secondary_modals_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/move_modal_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/preview_lightbox_module.js')).href),
    ]);

    const prevFetch = globalThis.fetch;
    try {
        // 1. Missing hasModalBodyTarget guards after openModal() in upload, secondary, move & crud modals
        const makeModalLessCtrl = () => {
            const ctrl = new BrowserController();
            ctrl.isDisconnected = false;
            ctrl.volumeValue = 'local';
            ctrl.volumeLabelValue = 'Local';
            ctrl.pathValue = '';
            ctrl.trashMode = false;
            ctrl.uploadJobs = [];
            ctrl.uploadMaxSizeValue = 10485760;
            ctrl.uploadMaxSizeLabelValue = '10 MB';
            ctrl.capabilitiesValue = {
                upload: true,
                importUrl: true,
                move: true,
                copy: true,
                delete: true,
                confirmDelete: true,
                usageGuard: false,
                folderColor: true,
                metadata: true,
                shareLink: true,
                showQuota: true,
            };
            ctrl.i18nValue = {};
            ctrl.hasModalBodyTarget = false;
            Object.defineProperty(ctrl, 'modalBodyTarget', {
                get() {
                    throw new Error('modalBodyTarget must not be accessed when hasModalBodyTarget is false');
                },
            });
            ctrl.openModal = () => {};
            ctrl.closeSettingsPopover = () => {};
            ctrl.ensureOverlayCssLoaded = async () => {};
            ctrl.getCapabilities = () => ctrl.capabilitiesValue;
            ctrl.treeCache = new Map([['local', []]]);
            ctrl.dirCache = new Map([['local::', []]]);
            ctrl.currentItems = () => [];
            return ctrl;
        };

        await assert.doesNotReject(async () => {
            uploadMod.openUploadModal(makeModalLessCtrl(), '');
            await secMod.openQuotaDetailsModal(makeModalLessCtrl());
            secMod.openFolderColorModal(makeModalLessCtrl(), { kind: 'dir', path: 'docs', name: 'docs' });
            secMod.openFileMetadataModal(makeModalLessCtrl(), { kind: 'file', path: 'a.jpg', name: 'a.jpg', isImage: true, url: '/uploads/a.jpg' });
            secMod.openShareLinkModal(makeModalLessCtrl(), { kind: 'file', path: 'a.jpg', name: 'a.jpg' });
            await moveMod.openMoveModal(makeModalLessCtrl(), ['a.jpg'], 'move');
            await crudMod.openDeleteModal(makeModalLessCtrl(), ['a.jpg'], 'a.jpg');
        }, 'Modal openers must bail out cleanly when hasModalBodyTarget is false');

        // 2. hasLightboxControlsTarget guard in openPreview & openLightbox
        const lbCtrl = new BrowserController();
        lbCtrl.isDisconnected = false;
        lbCtrl.hasLightboxTarget = true;
        lbCtrl.lightboxTarget = createFakeElement('div');
        lbCtrl.hasLightboxStageTarget = true;
        lbCtrl.lightboxStageTarget = createFakeElement('div');
        lbCtrl.hasLightboxControlsTarget = false;
        Object.defineProperty(lbCtrl, 'lightboxControlsTarget', {
            get() {
                throw new Error('lightboxControlsTarget must not be accessed when hasLightboxControlsTarget is false');
            },
        });
        lbCtrl.hasLightboxCaptionTarget = false;
        lbCtrl.hasLightboxCounterTarget = false;
        lbCtrl.hasLightboxPrevBtnTarget = false;
        lbCtrl.hasLightboxNextBtnTarget = false;
        lbCtrl.hasInspectorTarget = false;
        lbCtrl.lightboxItems = [];
        lbCtrl.lightboxIndex = 0;
        const sampleItem = { kind: 'file', path: 'photo.jpg', name: 'photo.jpg', isImage: true, url: '/uploads/photo.jpg' };
        lbCtrl.currentDisplayedItems = [sampleItem];
        lbCtrl.getActiveItemList = () => [sampleItem];
        lbCtrl.ensureOverlayCssLoaded = async () => {};
        assert.doesNotThrow(() => {
            previewMod.openPreview(lbCtrl, sampleItem);
            previewMod.openLightbox(lbCtrl, '/uploads/photo.jpg', 'photo.jpg');
        }, 'openPreview and openLightbox must guard lightboxControlsTarget with hasLightboxControlsTarget');

        // 3. isDisconnected guards in renderLightboxCurrent (text preview resolve & reject paths)
        const textLbCtrl = new BrowserController();
        textLbCtrl.isDisconnected = false;
        textLbCtrl.volumeValue = 'local';
        textLbCtrl.profileValue = 'default';
        textLbCtrl.previewTextUrlValue = '/_liveux-file-manager/api/preview-text';
        textLbCtrl.hasLightboxTarget = true;
        textLbCtrl.lightboxTarget = createFakeElement('div');
        textLbCtrl.lightboxTarget.hidden = false;
        textLbCtrl.hasLightboxStageTarget = true;
        textLbCtrl.lightboxStageTarget = createFakeElement('div');
        textLbCtrl.hasLightboxCaptionTarget = false;
        textLbCtrl.hasLightboxCounterTarget = false;
        textLbCtrl.hasLightboxPrevBtnTarget = false;
        textLbCtrl.hasLightboxNextBtnTarget = false;
        textLbCtrl.hasLightboxControlsTarget = false;
        textLbCtrl.lightboxItems = [{ kind: 'file', path: 'notes.txt', name: 'notes.txt', extension: 'txt', category: 'text' }];
        textLbCtrl.lightboxIndex = 0;
        textLbCtrl.isLightboxOpen = () => true;

        // 3a. Disconnected during successful fetch
        globalThis.fetch = async () => {
            textLbCtrl.isDisconnected = true;
            return { ok: true, json: async () => ({ ok: true, content: 'should not render' }) };
        };
        await previewMod.renderLightboxCurrent(textLbCtrl);
        assert.doesNotMatch(textLbCtrl.lightboxStageTarget.innerHTML, /should not render/, 'renderLightboxCurrent must not write preview after disconnect');

        // 3b. Disconnected during rejected fetch
        textLbCtrl.isDisconnected = false;
        textLbCtrl.i18nValue = { 'errors.network': 'NET_ERR_SENTINEL', 'preview.loading': 'Loading...' };
        globalThis.fetch = async () => {
            textLbCtrl.isDisconnected = true;
            throw new Error('network down');
        };
        await previewMod.renderLightboxCurrent(textLbCtrl);
        assert.doesNotMatch(textLbCtrl.lightboxStageTarget.innerHTML, /NET_ERR_SENTINEL/, 'renderLightboxCurrent catch must not write error HTML after disconnect');

        // 4. Canvas 2D context null guard in image_editor_module.js::renderCropOverlay
        const imgEdSrc = fs.readFileSync(path.join(assetsDir, 'js/image_editor_module.js'), 'utf8');
        assert.match(
            imgEdSrc,
            /const renderCropOverlay\s*=\s*\(\)\s*=>\s*\{[\s\S]*?const ctx = canvas\.getContext\('2d'\);\s*if \(!ctx\)\s*\{\s*return;\s*\}/,
            'renderCropOverlay must guard null 2D canvas context before clearRect/drawImage',
        );

        // 5. Dead code removed from Browser.html.twig and core.css
        const browserTwigSrc = fs.readFileSync(path.resolve(__dirname, '../../templates/components/Browser.html.twig'), 'utf8');
        assert.doesNotMatch(browserTwigSrc, /\{%\s*set\s+apiPrefix\s*=/, 'Unused apiPrefix variable must be removed from Browser.html.twig');

        const coreCssSrc = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
        assert.doesNotMatch(coreCssSrc, /@liveux-slice:(dark-)?theme-variants-(start|end)/, 'Unused theme-variants slice markers must be removed from core.css');
    } finally {
        globalThis.fetch = prevFetch;
    }
});

test('Deep Audit Hardening 5: picker hasInputTarget guards, stale fetch abort, disconnect focus refs, editorjs string-holder removal, dialog focus guard & 0.2.2 version sync', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const editorJsMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/editorjs_adapter.js')).href);

    const prevFetch = globalThis.fetch;
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    try {
        // 1. PickerController guards missing inputTarget across readGalleryValues, writeGalleryValues, notifyInputUpdated, open, removeGalleryItem
        const p = new PickerController();
        p.hasInputTarget = false;
        p.multipleValue = true;
        Object.defineProperty(p, 'inputTarget', {
            get() {
                throw new Error('inputTarget must not be accessed when hasInputTarget is false');
            },
        });
        assert.deepEqual(p.readGalleryValues(), [], 'readGalleryValues must return [] when hasInputTarget is false');
        assert.doesNotThrow(() => {
            p.writeGalleryValues(['/uploads/a.jpg']);
            p.notifyInputUpdated();
            p.removeGalleryItem({ currentTarget: { dataset: { index: '0' } } });
        }, 'writeGalleryValues, notifyInputUpdated, and removeGalleryItem must guard hasInputTarget');
        await assert.doesNotReject(async () => {
            await p.open();
        }, 'open() must guard hasInputTarget');

        // 2a. BrowserController.fetchDirectory aborts controller on stale/superseded branch
        const b = new BrowserController();
        b.listUrlValue = '/_liveux-file-manager/api/list';
        b.profileValue = 'default';
        b.localeValue = 'en';
        b.volumeValue = 'local';
        b.pathValue = '';
        b.pageValue = 1;
        b.perPageValue = 24;
        b.sortByValue = 'name';
        b.sortDirValue = 'asc';
        b.typeFilterValue = 'all';
        b.dirCache = new Map();
        b.dirMeta = new Map();
        b.dirEtags = new Map();
        b.dirRequestToken = 0;
        b.isDisconnected = false;
        b.trashMode = false;
        b._navigationAsyncModule = null;
        b.setLoading = () => {};
        let capturedSignal = null;
        globalThis.fetch = (_url, opts) => {
            capturedSignal = opts?.signal || null;
            return new Promise(() => {});
        };
        b.loadNavigationAsyncModule = async () => {
            b.dirRequestToken += 1;
            return {
                completeFetchDirectory: () => {
                    throw new Error('completeFetchDirectory must not run for superseded request');
                },
            };
        };
        const staleRes = await b.fetchDirectory('local', 'stale-folder', true);
        assert.equal(staleRes, null, 'Superseded fetchDirectory must return null');
        assert.equal(capturedSignal?.aborted, true, 'Superseded fetchDirectory must abort in-flight AbortController');
        assert.equal(b.abortController, null, 'Superseded fetchDirectory must clear abortController');

        // 2b. BrowserController.disconnect clears lightbox/context-menu/settings return focus refs and has no dead _bcp47Cache
        const bDisc = new BrowserController();
        bDisc._lastFocusedBeforeLightbox = createFakeElement('button');
        bDisc._ctxMenuReturnFocus = createFakeElement('button');
        bDisc._settingsReturnFocus = createFakeElement('button');
        bDisc.detachPagerListeners = () => {};
        bDisc.detachDelegatedSurfaceListeners = () => {};
        bDisc.hideDropOverlay = () => {};
        bDisc.disconnect();
        assert.equal(bDisc._lastFocusedBeforeLightbox, null, 'disconnect() must null _lastFocusedBeforeLightbox');
        assert.equal(bDisc._ctxMenuReturnFocus, null, 'disconnect() must null _ctxMenuReturnFocus');
        assert.equal(bDisc._settingsReturnFocus, null, 'disconnect() must null _settingsReturnFocus');
        const browserSrc = fs.readFileSync(path.join(assetsDir, 'controllers/browser_controller.js'), 'utf8');
        assert.doesNotMatch(browserSrc, /\b_bcp47Cache\b/, 'Dead _bcp47Cache reference must be removed from browser_controller.js');

        // 3. Editor.js adapter aborts insertion when string-ID holder disappears while modal is open
        let holderMounted = true;
        globalThis.document = {
            getElementById: (id) => (id === 'editorjs-holder' && holderMounted ? { isConnected: true } : null),
        };
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => {
                    holderMounted = false;
                    return [{ url: '/uploads/photo.jpg', name: 'photo.jpg', isImage: true }];
                },
            },
        };
        let editorInsertCount = 0;
        const fakeEditor = {
            configuration: { holder: 'editorjs-holder' },
            blocks: { insert: () => { editorInsertCount += 1; } },
        };
        const editorResult = await editorJsMod.openFileManagerForEditorJs(fakeEditor, { profile: 'default' });
        assert.deepEqual(editorResult, [], 'Editor.js adapter must abort when string-ID holder is removed during picker await');
        assert.equal(editorInsertCount, 0, 'Editor.js adapter must not insert blocks after string-ID holder removal');

        // 4. DialogController.focusDialogInitial guards hasDialogTarget !== false before reading dialogTarget
        const d = new DialogController();
        d.isDisconnected = false;
        d._runtimeModule = null;
        d.hasDialogTarget = false;
        Object.defineProperty(d, 'dialogTarget', {
            get() {
                throw new Error('dialogTarget must not be accessed when hasDialogTarget is false');
            },
        });
        let focusModCalled = false;
        d.loadRuntimeModule = async () => ({
            focusDialogInitial: () => { focusModCalled = true; },
        });
        d.focusDialogInitial();
        await new Promise((r) => setTimeout(r, 0));
        assert.equal(focusModCalled, false, 'focusDialogInitial must not invoke runtime helper when hasDialogTarget is false');

        // 5. Version sync (0.2.3) across package.json, package-lock.json, and crud_modals_module.js
        const pkgRaw = fs.readFileSync(path.join(assetsDir, 'package.json'), 'utf8');
        assert.equal(pkgRaw.endsWith('\n'), true, 'assets/package.json must end with a trailing newline');
        assert.equal(JSON.parse(pkgRaw).version, '0.2.3', 'assets/package.json version must be 0.2.3');

        const lockJson = JSON.parse(fs.readFileSync(path.join(assetsDir, 'package-lock.json'), 'utf8'));
        assert.equal(lockJson.version, '0.2.3', 'assets/package-lock.json root version must be 0.2.3');
        assert.equal(lockJson.packages[''].version, '0.2.3', 'assets/package-lock.json root package version must be 0.2.3');

        const crudSrc = fs.readFileSync(path.join(assetsDir, 'js/crud_modals_module.js'), 'utf8');
        assert.match(crudSrc, /ctrl\.bundleVersionValue\s*\|\|\s*'0\.2\.3'/, 'crud_modals_module.js fallback version must be 0.2.3');
    } finally {
        globalThis.fetch = prevFetch;
        globalThis.window = prevWindow;
        globalThis.document = prevDocument;
    }
});

test('UI options: inspector_on_folder default false hides folder-only Inspector & context_menu_size presets in CSS', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const folderItem = { kind: 'folder', name: 'docs', path: 'docs' };
    const fileItem = { kind: 'file', name: 'hero.png', path: 'hero.png', extension: 'png', isImage: true, size: 123 };

    const makeCtrl = (inspectorOnFolder) => {
        const ctrl = new BrowserController();
        ctrl.inspectorModeValue = 'on_select';
        ctrl.hasInspectorTarget = true;
        ctrl.inspectorTarget = createFakeElement('aside');
        ctrl.inspectorTarget.hidden = false;
        ctrl.hasFooterStatusTarget = false;
        ctrl.isInspectorBreakpointHidden = () => false;
        ctrl.cancelInspectorImageProbe = () => { };
        ctrl.releaseMediaElements = () => { };
        ctrl.getCapabilities = () => ({ inspectorOnFolder });
        ctrl.getActiveItemsByPathMap = () => new Map([['docs', folderItem], ['hero.png', fileItem]]);
        let rendered = 0;
        ctrl._tryLoad = async () => ({
            renderInspectorPanel() {
                rendered += 1;
            },
        });
        ctrl._getRendered = () => rendered;
        return ctrl;
    };

    // 1. Default inspectorOnFolder=false: clicking a folder hides Inspector and never loads module
    const ctrlDefault = makeCtrl(false);
    ctrlDefault.selectedMap = new Map([['docs', folderItem]]);
    await ctrlDefault.renderInspector();
    assert.equal(ctrlDefault.inspectorTarget.hidden, true, 'Folder-only selection must hide Inspector when inspectorOnFolder is false');
    assert.equal(ctrlDefault.inspectorTarget.classList.contains('liveux-fm-hidden'), true);
    assert.equal(ctrlDefault._getRendered(), 0);

    // 2. Default inspectorOnFolder=false: selecting a file opens Inspector normally
    ctrlDefault.selectedMap = new Map([['hero.png', fileItem]]);
    await ctrlDefault.renderInspector();
    assert.equal(ctrlDefault.inspectorTarget.hidden, false, 'File selection must open Inspector when inspectorOnFolder is false');
    assert.equal(ctrlDefault._getRendered(), 1);

    // 3. Opt-in inspectorOnFolder=true: clicking a folder opens Inspector
    const ctrlOptIn = makeCtrl(true);
    ctrlOptIn.selectedMap = new Map([['docs', folderItem]]);
    await ctrlOptIn.renderInspector();
    assert.equal(ctrlOptIn.inspectorTarget.hidden, false, 'Folder selection must open Inspector when inspectorOnFolder is true');
    assert.equal(ctrlOptIn._getRendered(), 1);

    // 4. Context menu CSS defaults to compact (164px) and provides normal & comfortable presets
    const cssSrc = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    assert.match(cssSrc, /\.liveux-fm-ctx-menu\s*\{[^}]*min-width:\s*164px/s, 'Default context menu must be compact (164px)');
    assert.match(cssSrc, /\.liveux-fm-root\[data-ctx-size="normal"\]\s+\.liveux-fm-ctx-menu/, 'Normal context menu preset must exist');
    assert.match(cssSrc, /\.liveux-fm-root\[data-ctx-size="comfortable"\]\s+\.liveux-fm-ctx-menu/, 'Comfortable context menu preset must exist');
});

test('Deep Audit Hardening 6: closed submenu focus skip, CSS scoping, ctx menu reset/clamp/clearance, single-PUT totalChunks, lazy keyboard', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const kbMod = await import(pathToFileURL(path.join(assetsDir, 'js/keyboard_module.js')).href);
    const ctxMod = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);
    const uploadMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);

    const prevDoc = globalThis.document;
    const prevWin = globalThis.window;
    const prevFetch = globalThis.fetch;
    const prevXhr = globalThis.XMLHttpRequest;

    try {
        // 1. keyboard_module.js: skip items inside closed .liveux-fm-ctx-submenu, include once parent has is-open
        const subWrapClosed = createFakeElement('div');
        const subPanelClosed = { parentElement: subWrapClosed };
        let kbFocused = null;
        const topBtn1 = {
            closest: () => null,
            focus: () => { kbFocused = 'top1'; },
        };
        const hiddenSubBtn = {
            closest: (sel) => (sel === '.liveux-fm-ctx-submenu' ? subPanelClosed : null),
            focus: () => { kbFocused = 'sub1'; },
        };
        const topBtn2 = {
            closest: () => null,
            focus: () => { kbFocused = 'top2'; },
        };

        globalThis.document = { activeElement: topBtn1 };
        const kbCtrl = {
            isFileManagerActive: () => true,
            isContextMenuOpen: () => true,
            hasContextMenuTarget: true,
            contextMenuTarget: { querySelectorAll: () => [topBtn1, hiddenSubBtn, topBtn2] },
        };
        kbMod.handleKeydown(kbCtrl, { key: 'ArrowDown', preventDefault() {} });
        assert.equal(kbFocused, 'top2', 'ArrowDown must skip buttons inside closed .liveux-fm-ctx-submenu');

        subWrapClosed.classList.add('is-open');
        globalThis.document = { activeElement: topBtn1 };
        kbMod.handleKeydown(kbCtrl, { key: 'ArrowDown', preventDefault() {} });
        assert.equal(kbFocused, 'sub1', 'ArrowDown must visit submenu buttons when parent submenu wrapper has is-open');

        // 2. core.css: ctx-action-btn density presets scoped to .liveux-fm-ctx-menu & mobile submenu reset includes [data-ctx-size]
        const cssSrc = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
        assert.match(cssSrc, /\.liveux-fm-root\[data-ctx-size="normal"\]\s+\.liveux-fm-ctx-menu\s+\.liveux-fm-ctx-action-btn\s*\{/, 'normal ctx-action-btn preset must be scoped to .liveux-fm-ctx-menu');
        assert.match(cssSrc, /\.liveux-fm-root\[data-ctx-size="comfortable"\]\s+\.liveux-fm-ctx-menu\s+\.liveux-fm-ctx-action-btn\s*\{/, 'comfortable ctx-action-btn preset must be scoped to .liveux-fm-ctx-menu');
        assert.doesNotMatch(cssSrc, /\.liveux-fm-root\[data-ctx-size="(?:normal|comfortable)"\]\s+\.liveux-fm-ctx-action-btn\s*\{/, 'ctx-action-btn preset must not leak to inspector actions');
        const mobileBlockMatch = cssSrc.match(/@media\s*\(max-width:\s*575\.98px\)\s*\{\s*\.liveux-fm-ctx-menu[\s\S]*?\.liveux-fm-ctx-submenu::before/);
        assert.ok(mobileBlockMatch, 'Mobile 575.98px media query block must exist');
        assert.match(mobileBlockMatch[0], /\.liveux-fm-root\[data-ctx-size\]\s+\.liveux-fm-ctx-submenu/, 'Mobile submenu reset must override desktop [data-ctx-size] presets');

        // 3. context_menu_module.js: reset left/top before getBoundingClientRect, clamp left before flip check, dynamic ctxSize clearance
        globalThis.window = { innerWidth: 600, innerHeight: 600 };
        globalThis.document = { activeElement: null, body: {} };
        const makeMenu = (width) => {
            const m = createFakeElement('div');
            m.style.left = '580px';
            m.style.top = '580px';
            m._rectStyleSnapshot = null;
            m.getBoundingClientRect = () => {
                m._rectStyleSnapshot = { left: m.style.left, top: m.style.top };
                return { width, height: 180 };
            };
            m.querySelector = () => null;
            return m;
        };

        // 3a. Stale left/top reset before measurement + compact clearance (180) vs normal (200) vs comfortable (224)
        // Viewport 600, menuW 200, clientX 200 -> clampedLeft = 200.
        // compact: 200 + 200 + 180 = 580 <= 600 -> no flip
        // normal:  200 + 200 + 200 = 600 <= 600 -> no flip
        // comfortable: 200 + 200 + 224 = 624 > 600 -> flip!
        const makeCtxCtrl = (ctxSize, rtl = false) => ({
            closeSettingsPopover: () => {},
            isRtl: () => rtl,
            element: { dataset: ctxSize ? { ctxSize } : {} },
        });

        const menuCompact = makeMenu(200);
        ctxMod.positionAndOpenContextMenu(makeCtxCtrl('compact'), menuCompact, 200, 100);
        assert.deepEqual(menuCompact._rectStyleSnapshot, { left: '0px', top: '0px' }, 'positionAndOpenContextMenu must reset left/top to 0px before getBoundingClientRect()');
        assert.equal(menuCompact.style.left, '200px');
        assert.equal(menuCompact.classList.contains('is-flip-x'), false, 'compact clearance (180) should not flip at 200+200+180=580 <= 600');

        const menuNormal = makeMenu(200);
        ctxMod.positionAndOpenContextMenu(makeCtxCtrl('normal'), menuNormal, 205, 100);
        assert.equal(menuNormal.classList.contains('is-flip-x'), true, 'normal clearance (200) must flip at 205+200+200=605 > 600');

        const menuComf = makeMenu(200);
        ctxMod.positionAndOpenContextMenu(makeCtxCtrl('comfortable'), menuComf, 200, 100);
        assert.equal(menuComf.classList.contains('is-flip-x'), true, 'comfortable clearance (224) must flip at 200+200+224=624 > 600');

        // 3b. clampedLeft used for both menu.style.left and shouldFlipX (narrow viewport where clientX - menuW < 0)
        globalThis.window = { innerWidth: 210, innerHeight: 600 };
        const menuNarrow = makeMenu(200);
        ctxMod.positionAndOpenContextMenu(makeCtxCtrl('compact', false), menuNarrow, -50, 50);
        assert.equal(menuNarrow.style.left, '8px', 'left must clamp to minimum 8px');
        assert.equal(menuNarrow.classList.contains('is-flip-x'), true, 'shouldFlipX must use clampedLeft (8+200+180=388 > 210), not raw negative left');

        // 4. upload_engine_module.js: single-PUT direct upload sets totalChunks=1, chunkIndex=0 and renders before PUT
        let snapshotAtPut = null;
        let renderCallsBeforePut = 0;
        let putStarted = false;
        globalThis.fetch = async (url) => {
            if (String(url).includes('presign-complete')) {
                return { ok: true, json: async () => ({ ok: true, path: 'big.bin' }) };
            }
            return {
                ok: true,
                json: async () => ({
                    ok: true,
                    mode: 'single',
                    uploadUrl: 'https://s3.example.test/put-single',
                    headers: { 'Content-Type': 'application/octet-stream' },
                    completionToken: 'tok-single',
                }),
            };
        };
        globalThis.XMLHttpRequest = class {
            constructor() {
                this.upload = {};
                this.status = 200;
            }
            open() {}
            setRequestHeader() {}
            getResponseHeader() { return '"etag-1"'; }
            abort() {}
            send() {
                putStarted = true;
                snapshotAtPut = { totalChunks: singleJob.totalChunks, chunkIndex: singleJob.chunkIndex, renderCallsBeforePut };
                if (typeof this.onload === 'function') {
                    this.onload();
                }
            }
        };
        const upCtrl = new BrowserController();
        upCtrl.isDisconnected = false;
        upCtrl.presignUrlValue = '/_liveux-file-manager/api/upload/presign';
        upCtrl.presignCompleteUrlValue = '/_liveux-file-manager/api/upload/presign-complete';
        upCtrl.profileValue = 'default';
        upCtrl.volumeValue = 'local';
        upCtrl.localeValue = 'en';
        upCtrl.directUploadValue = { enabled: true, fallbackToServer: false };
        upCtrl.shouldUseDirectUpload = () => true;
        upCtrl.isSafePresignedUploadUrl = () => true;
        upCtrl.csrfHeaders = () => ({});
        upCtrl.renderUploadQueue = () => {
            if (!putStarted) {
                renderCallsBeforePut += 1;
            }
        };
        upCtrl.maybeFlushPostUploadRefresh = async () => {};
        upCtrl.showStatus = () => {};
        upCtrl.t = (k) => k;
        const singleJob = {
            id: 'up-single-put-1',
            file: { name: 'big.bin', size: 10 * 1024 * 1024, type: 'application/octet-stream' },
            targetDir: '',
            volume: 'local',
            chunkIndex: 0,
            totalChunks: 5,
            chunkSize: 2 * 1024 * 1024,
            status: 'uploading',
            paused: false,
            cancelled: false,
            retryCount: 0,
        };
        upCtrl.uploadJobs = [singleJob];
        await uploadMod.processUploadJob(upCtrl, singleJob);
        assert.ok(snapshotAtPut, 'Single-PUT XHR send must have executed');
        assert.equal(snapshotAtPut.totalChunks, 1, 'Single-PUT direct upload must set job.totalChunks = 1 before PUT');
        assert.equal(snapshotAtPut.chunkIndex, 0, 'Single-PUT direct upload must set job.chunkIndex = 0 before PUT');
        assert.ok(snapshotAtPut.renderCallsBeforePut >= 2, 'Single-PUT direct upload must call renderUploadQueue() after resetting totalChunks=1 and before PUT');

        // 5. browser_controller.js: onRootPointerDown must NOT eagerly load keyboard_module.js
        const ptrCtrl = new BrowserController();
        ptrCtrl.keyboardShortcutsValue = true;
        ptrCtrl._keyboardModule = null;
        ptrCtrl._keyboardModulePromise = null;
        ptrCtrl.isConstrainedNetwork = () => false;
        let kbEagerLoads = 0;
        ptrCtrl.loadKeyboardModule = async () => { kbEagerLoads += 1; return {}; };
        let focusedRoot = false;
        ptrCtrl.element = {
            contains: () => false,
            focus: () => { focusedRoot = true; },
        };
        globalThis.document = { activeElement: null };
        ptrCtrl.onRootPointerDown({ type: 'pointerdown', pointerType: 'mouse', target: { tagName: 'DIV' } });
        ptrCtrl.onRootPointerDown({ type: 'focusin', target: { tagName: 'DIV' } });
        assert.equal(kbEagerLoads, 0, 'onRootPointerDown must NOT eagerly call loadKeyboardModule() on pointerdown/focusin');
        assert.equal(focusedRoot, true, 'onRootPointerDown must still focus the file manager root element');
    } finally {
        globalThis.document = prevDoc;
        globalThis.window = prevWin;
        globalThis.fetch = prevFetch;
        globalThis.XMLHttpRequest = prevXhr;
    }
});

test('Deep Audit Hardening 7: preview_lightbox_module post-await hasLightboxStageTarget guard', async () => {
    const lbSrc = fs.readFileSync(path.join(assetsDir, 'js/preview_lightbox_module.js'), 'utf8');
    assert.match(lbSrc, /\|\|\s*!ctrl\.hasLightboxStageTarget/, 'renderLightboxCurrent post-await success guard must check ctrl.hasLightboxStageTarget');
    assert.match(lbSrc, /if\s*\(\s*ctrl\.isLightboxOpen\(\)\s*&&\s*!ctrl\.isDisconnected\s*&&\s*ctrl\.hasLightboxStageTarget\s*\)/, 'renderLightboxCurrent catch block must check ctrl.hasLightboxStageTarget');

    const lbMod = await import(pathToFileURL(path.join(assetsDir, 'js/preview_lightbox_module.js')).href);
    const prevFetch = globalThis.fetch;
    try {
        const fakeCtrl = {
            hasLightboxStageTarget: true,
            lightboxStageTarget: createFakeElement('div'),
            hasLightboxCaptionTarget: false,
            hasLightboxCounterTarget: false,
            hasLightboxControlsTarget: false,
            isDisconnected: false,
            profileValue: 'default',
            volumeValue: 'local',
            localeValue: 'en',
            previewTextUrlValue: '/_liveux-file-manager/api/preview-text',
            lightboxItems: [{ path: 'readme.txt', name: 'readme.txt', ext: 'txt' }],
            lightboxIndex: 0,
            getPreviewKind: () => 'text',
            resolveInlineImageUrl: () => '',
            escapeAttr: (s) => s,
            escapeHtml: (s) => s,
            t: (k) => k,
            cancelLightboxTextFetch: () => {},
            releaseMediaElements: () => {},
            isLightboxOpen: () => true,
        };
        globalThis.fetch = async () => {
            fakeCtrl.hasLightboxStageTarget = false;
            fakeCtrl.lightboxStageTarget = null;
            return { ok: true, json: async () => ({ ok: true, content: 'hello' }) };
        };
        await lbMod.renderLightboxCurrent(fakeCtrl);

        fakeCtrl.hasLightboxStageTarget = true;
        fakeCtrl.lightboxStageTarget = createFakeElement('div');
        globalThis.fetch = async () => {
            fakeCtrl.hasLightboxStageTarget = false;
            fakeCtrl.lightboxStageTarget = null;
            throw new Error('network');
        };
        await lbMod.renderLightboxCurrent(fakeCtrl);
    } finally {
        globalThis.fetch = prevFetch;
    }
});

test('Deep Audit Hardening 8: trash_module, clipboard_bulk_module, and move_modal_module post-await disconnect guards', async () => {
    const trashMod = await import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href);
    const clipMod = await import(pathToFileURL(path.join(assetsDir, 'js/clipboard_bulk_module.js')).href);

    const prevFetch = globalThis.fetch;
    try {
        // 1. trash_module.js: fetchTrash() must not call showStatus() or setLoading(false) after disconnect
        const calls = [];
        const trashCtrl = {
            isDisconnected: false,
            trashMode: true,
            profileValue: 'default',
            volumeValue: 'local',
            localeValue: 'en',
            trashUrlValue: '/_liveux-file-manager/api/trash',
            t: (k) => k,
            setLoading: (v) => calls.push(['setLoading', v]),
            showStatus: (msg) => calls.push(['showStatus', msg]),
        };
        globalThis.fetch = async () => {
            trashCtrl.isDisconnected = true;
            throw new Error('network down');
        };
        await trashMod.fetchTrash(trashCtrl);
        assert.deepEqual(calls, [['setLoading', true]], 'fetchTrash must skip showStatus and setLoading(false) once disconnected');

        // 2. clipboard_bulk_module.js: pasteClipboard() must guard clearSelection() and syncClipboardUi() against disconnect
        const clipCalls = [];
        const clipCtrl = {
            isDisconnected: false,
            isPasting: false,
            trashMode: false,
            pathValue: '',
            volumeValue: 'vol_b',
            hasClipboardPasteBtnTarget: false,
            clipboard: { mode: 'copy', volume: 'vol_a', paths: ['doc.txt'], kinds: { 'doc.txt': 'file' } },
            getCapabilities: () => ({ copy: true, move: true }),
            getActiveItemsByPathMap: () => new Map(),
            callAction: async () => {
                clipCtrl.isDisconnected = true;
                return true;
            },
            clearSelection: () => clipCalls.push('clearSelection'),
            invalidateScope: () => {},
            syncClipboardUi: () => clipCalls.push('syncClipboardUi'),
        };
        await clipMod.pasteClipboard(clipCtrl);
        assert.deepEqual(clipCalls, [], 'pasteClipboard must skip clearSelection and syncClipboardUi when disconnected');

        // 3. move_modal_module.js: submit handler guards clearSelection() with !ctrl.isDisconnected
        const moveSrc = fs.readFileSync(path.join(assetsDir, 'js/move_modal_module.js'), 'utf8');
        assert.match(moveSrc, /if\s*\(\s*!ctrl\.isDisconnected\s*\)\s*\{\s*ctrl\.clearSelection\(\);\s*\}/, 'move_modal_module must guard ctrl.clearSelection() with !ctrl.isDisconnected');
    } finally {
        globalThis.fetch = prevFetch;
    }
});

test('Deep Audit Hardening 9: upload_engine, navigation_async, context_menu, crud_modals & drag_drop disconnect guards', async () => {
    const uploadMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);
    const navMod = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const ctxMod = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);

    const prevFetch = globalThis.fetch;
    const prevWin = globalThis.window;
    const prevDoc = globalThis.document;
    try {
        // 1. upload_engine_module.js: pumpUploadQueue() & processUploadJob() finally respect isDisconnected
        const disconnectedUploadCtrl = {
            isDisconnected: true,
            activeUploads: 0,
            parallelUploadsValue: 2,
            uploadJobs: [{ id: 'j1', status: 'queued', paused: false, cancelled: false, error: null, activeWorkers: 0 }],
            processUploadJob: () => { throw new Error('must not start job when disconnected'); },
        };
        uploadMod.pumpUploadQueue(disconnectedUploadCtrl);
        assert.equal(disconnectedUploadCtrl.uploadJobs[0].status, 'queued');

        const finallyCalls = [];
        const processCtrl = {
            isDisconnected: false,
            activeUploads: 1,
            profileValue: 'default',
            volumeValue: 'local',
            localeValue: 'en',
            uploadUrlValue: '/_liveux-file-manager/upload',
            uploadJobs: [],
            shouldUseDirectUpload: () => false,
            csrfHeaders: () => ({}),
            t: (k) => k,
            showStatus: () => {},
            renderUploadQueue: () => {},
            pumpUploadQueue: () => finallyCalls.push('pumpUploadQueue'),
            maybeFlushPostUploadRefresh: async () => finallyCalls.push('maybeFlushPostUploadRefresh'),
        };
        const job = {
            id: 'j2',
            file: { name: 'a.txt', size: 3, slice: () => new Blob(['abc']) },
            targetDir: '',
            chunkIndex: 0,
            totalChunks: 1,
            chunkSize: 262144,
            retryCount: 0,
            paused: false,
            cancelled: false,
        };
        globalThis.fetch = async () => {
            processCtrl.isDisconnected = true;
            return { ok: true, json: async () => ({ ok: true, completed: true }) };
        };
        await uploadMod.processUploadJob(processCtrl, job);
        assert.deepEqual(finallyCalls, [], 'processUploadJob finally must skip pumpUploadQueue & maybeFlushPostUploadRefresh when disconnected');

        // 2. navigation_async_module.js: fetchServerPage() & completeFetchDirectory() skip setLoading(false) when disconnected
        const serverPageCalls = [];
        const navCtrl = {
            isDisconnected: false,
            trashMode: false,
            listUrlValue: '/_liveux-file-manager/list',
            profileValue: 'default',
            volumeValue: 'local',
            pathValue: '',
            localeValue: 'en',
            perPageValue: 24,
            sortByValue: 'name',
            sortDirValue: 'asc',
            typeFilterValue: 'all',
            dirRequestToken: 0,
            abortController: null,
            t: (k) => k,
            setLoading: (v) => serverPageCalls.push(['setLoading', v]),
            showStatus: () => serverPageCalls.push(['showStatus']),
        };
        globalThis.fetch = async () => {
            navCtrl.isDisconnected = true;
            throw new Error('network error');
        };
        await navMod.fetchServerPage(navCtrl, 1);
        assert.deepEqual(serverPageCalls, [['setLoading', true]], 'fetchServerPage finally must skip setLoading(false) once disconnected');

        const completeCalls = [];
        const dummyAbort = {};
        const completeCtrl = {
            isDisconnected: false,
            trashMode: false,
            dirRequestToken: 1,
            abortController: dummyAbort,
            t: (k) => k,
            setLoading: (v) => completeCalls.push(['setLoading', v]),
            showStatus: () => completeCalls.push(['showStatus']),
        };
        const rejectedFetch = (async () => {
            completeCtrl.isDisconnected = true;
            throw new Error('aborted');
        })();
        await navMod.completeFetchDirectory(completeCtrl, rejectedFetch, dummyAbort, {
            volume: 'local',
            path: '',
            silent: false,
            expectedCacheKey: 'local::',
            requestToken: 1,
        });
        assert.deepEqual(completeCalls, [], 'completeFetchDirectory finally must skip setLoading(false) once disconnected');

        // 3. context_menu_module.js: copyUrl & delegated onClick guard c.isDisconnected
        const menuEl = createFakeElement('div');
        let clickHandler = null;
        menuEl.addEventListener = (type, fn) => {
            if (type === 'click') { clickHandler = fn; }
        };
        menuEl.contains = () => true;
        menuEl.getBoundingClientRect = () => ({ width: 200, height: 180 });
        menuEl.focus = () => {};
        const ctxCalls = [];
        const ctxCtrl = {
            isDisconnected: false,
            volumeValue: 'local',
            hasContextMenuTarget: true,
            contextMenuTarget: menuEl,
            hasContentAreaTarget: false,
            selectedMap: new Map(),
            clipboard: null,
            getCapabilities: () => ({ download: true }),
            getPreviewKind: () => null,
            isSafeUrl: () => true,
            isSafeHttpOrPathUrl: () => true,
            isEditableRasterExtension: () => false,
            isRtl: () => false,
            closeSettingsPopover: () => {},
            hideContextMenu: () => {},
            escapeAttr: (s) => String(s ?? ''),
            escapeHtml: (s) => String(s ?? ''),
            t: (k) => k,
            uiIcon: () => '<svg></svg>',
            ctxIcon: () => '<svg></svg>',
            copyTextToClipboard: async () => {
                ctxCtrl.isDisconnected = true;
                return true;
            },
            showStatus: () => ctxCalls.push('showStatus'),
        };
        globalThis.window = { innerWidth: 1280, innerHeight: 800 };
        globalThis.document = { activeElement: null };
        ctxMod.showContextMenuForElement(ctxCtrl, {
            dataset: { ctxKind: 'file', path: 'a.txt', name: 'a.txt', url: '/uploads/a.txt', downloadUrl: '/dl/a.txt' },
        }, 20, 20);
        const copyBtn = { dataset: { ctx: 'copyUrl' }, closest: (sel) => (sel === '[data-ctx]' ? copyBtn : null) };
        await clickHandler({ target: copyBtn, stopPropagation: () => {} });
        assert.deepEqual(ctxCalls, [], 'context_menu copyUrl must skip showStatus when controller disconnects during clipboard copy');

        // 4. crud_modals_module.js & drag_drop_module.js guard clearSelection() with !ctrl.isDisconnected
        const crudSrc = fs.readFileSync(path.join(assetsDir, 'js/crud_modals_module.js'), 'utf8');
        const dragSrc = fs.readFileSync(path.join(assetsDir, 'js/drag_drop_module.js'), 'utf8');
        assert.match(crudSrc, /if\s*\(\s*!ctrl\.isDisconnected\s*\)\s*\{\s*ctrl\.clearSelection\(\);\s*\}/);
        assert.match(dragSrc, /if\s*\(\s*!ctrl\.isDisconnected\s*\)\s*\{\s*ctrl\.clearSelection\(\);\s*\}/);
    } finally {
        globalThis.fetch = prevFetch;
        globalThis.window = prevWin;
        globalThis.document = prevDoc;
    }
});

test('Deep Audit Hardening 10: query-param image misclassification, fetchServerPage spinner reset, crud_modals checkUsage dedupe & move_modal treeBox guard', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');

    // 1. _url_guard.js & picker_controller.js must NOT classify PDFs as images when query ends in .png/.jpg
    const urlGuardSrc = fs.readFileSync(path.join(assetsDir, 'js/integrations/_url_guard.js'), 'utf8');
    const isImageFn = new Function(
        'IMAGE_EXT_REGEX',
        'return function isImageUrl(url) {' + urlGuardSrc.match(/export function isImageUrl\(url\)\s*\{([\s\S]*?)\n\}/)[1] + '}',
    )(/\.(jpe?g|png|gif|webp|avif|svg|bmp|ico)$/i);

    assert.equal(isImageFn('/_liveux-file-manager/download?path=docs/report.pdf&thumb=icon.png'), false);
    assert.equal(isImageFn('https://cdn.example.com/manual.pdf?ref=logo.jpg'), false);
    assert.equal(isImageFn('/_liveux-file-manager/download?path=photos/hero.webp&v=2'), true);

    const picker = new PickerController();
    assert.equal(picker.isImageValue('https://cdn.example.com/manual.pdf?ref=logo.jpg'), false);
    assert.equal(picker.isImageValue('https://cdn.example.com/hero.png?v=1'), true);

    // 2. fetchServerPage resets loading spinner on early bailout after aborting prior request
    const b = new BrowserController();
    const loadingCalls = [];
    let aborted = false;
    b.isDisconnected = false;
    b.trashMode = false;
    b.listUrlValue = '/api/list';
    b.dirRequestToken = 0;
    b.abortController = { abort: () => { aborted = true; } };
    b.setLoading = (v) => loadingCalls.push(v);
    b._tryLoad = async () => {
        b.trashMode = true;
        return {};
    };
    const pageRes = await b.fetchServerPage(2, true);
    assert.equal(aborted, true);
    assert.equal(pageRes, null);
    assert.deepEqual(loadingCalls, [false]);

    // 3. crud_modals_module.js tracks usagePreloaded so failed checkUsage preflight is not retried redundantly
    const crudSrc = fs.readFileSync(path.join(assetsDir, 'js/crud_modals_module.js'), 'utf8');
    assert.match(crudSrc, /let usagePreloaded = false;/);
    assert.match(crudSrc, /const report = usagePreloaded \? preloadedUsage : await ctrl\.callActionJson/);

    // 4. move_modal_module.js guards missing treeBox in renderPickerTree()
    const moveSrc = fs.readFileSync(path.join(assetsDir, 'js/move_modal_module.js'), 'utf8');
    assert.match(moveSrc, /const renderPickerTree = \(\) => \{\s*if \(!treeBox\) \{\s*return;\s*\}/);
});

test('Deep Audit Hardening 11: direct-upload preflight effectiveMax, cold-click requestFullscreen & shared ctrl.clampUnit/isConstrainedNetwork', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const b = new BrowserController();
    b.volumeValue = 's3';
    b.uploadMaxSizeValue = 10 * 1024 * 1024;
    b.uploadMaxSizeLabelValue = '10 MB';
    b.getDirectUpload = () => ({
        enabled: true,
        maxSize: 5 * 1024 * 1024 * 1024,
        volumeDrivers: { s3: 'AwsS3' },
        volumeMaxSizes: {},
    });

    const directMax = b.getEffectiveMaxUploadForVolume('s3', true);
    assert.equal(directMax.bytes, 5 * 1024 * 1024 * 1024);
    assert.equal(b.clampUnit(1.5), 1);
    assert.equal(b.clampUnit(-0.2), 0);
    assert.equal(b.clampUnit('bad'), 0.5);

    const engineSrc = fs.readFileSync(path.join(assetsDir, 'js/upload_engine_module.js'), 'utf8');
    assert.match(engineSrc, /isDirectUploadEligibleForPreflight\(ctrl, file, jobVolume\)/);

    const modalSrc = fs.readFileSync(path.join(assetsDir, 'js/upload_modal_module.js'), 'utf8');
    assert.doesNotMatch(modalSrc, /export function getEffectiveMaxUploadForVolume/);

    const inspSrc = fs.readFileSync(path.join(assetsDir, 'js/inspector_module.js'), 'utf8');
    assert.doesNotMatch(inspSrc, /function clampUnit/);
    assert.match(inspSrc, /ctrl\.isConstrainedNetwork\?\.\(\)/);
});

test('Deep Audit Hardening 12: ui_icons_module dead sun/moon/quota removed & restoreLastVisitedLocation reuses probeSavedLocation', () => {
    const uiIconsSrc = fs.readFileSync(path.join(assetsDir, 'js/ui_icons_module.js'), 'utf8');
    assert.doesNotMatch(uiIconsSrc, /\bsun\s*:/);
    assert.doesNotMatch(uiIconsSrc, /\bmoon\s*:/);
    assert.doesNotMatch(uiIconsSrc, /\bquota\s*:/);

    const navSrc = fs.readFileSync(path.join(assetsDir, 'js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /ctrl\.probeSavedLocation\(true\)/);
});

test('Deep Audit Hardening 13: turbo:before-cache cleanup, dialog focusin/Escape isolation, top-layer active guard, isSafeSameOriginPath(..), noCreatedAt & Tiptap multi-image', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const urlGuard = await import('../../assets/js/url_guard_module.js');

    // 1. isSafeSameOriginPath blocks dot-segment traversal & HPP path[]
    assert.equal(urlGuard.isSafeSameOriginPath('/file-manager/dialog'), true);
    assert.equal(urlGuard.isSafeSameOriginPath('/file-manager/../admin'), false);
    assert.equal(urlGuard.isSafeSameOriginPath('/file-manager/%2e%2e/admin'), false);
    assert.equal(urlGuard.isSafeSameOriginPath('/file-manager/download?path[]=a'), false);

    // 2. DialogController isolates focusin & Escape from parent modals and cleans up on turbo:before-cache
    const dlg = new DialogController();
    let focusStopped = false;
    let escStopped = false;
    let tabStopped = false;
    dlg.onDialogFocusIn({ stopPropagation: () => { focusStopped = true; } });
    dlg.onDialogKeydown({ key: 'Escape', stopPropagation: () => { escStopped = true; } });
    dlg.onDialogKeydown({ key: 'Tab', stopPropagation: () => { tabStopped = true; } });
    assert.equal(focusStopped, true);
    assert.equal(escStopped, true);
    assert.equal(tabStopped, false);

    let dialogClosed = false;
    let bodyCleared = false;
    dlg.hasDialogTarget = true;
    dlg.hasBodyTarget = true;
    dlg.loadedKey = 'default||||modal|0||||all';
    dlg.loadedShellKey = 'default|||';
    dlg.dialogTarget = {
        open: true,
        close: () => { dialogClosed = true; dlg.dialogTarget.open = false; },
        removeAttribute: () => {},
    };
    dlg.bodyTarget = {
        replaceChildren: () => { bodyCleared = true; },
    };
    dlg.syncScrollLock = () => {};
    dlg.handleBeforeCache();
    assert.equal(dialogClosed, true);
    assert.equal(bodyCleared, true);
    assert.equal(dlg.loadedKey, null);
    assert.equal(dlg.loadedShellKey, null);

    // 3. Inline BrowserController yields isFileManagerActive() when a top-layer picker <dialog> is open
    const inlineCtrl = new BrowserController();
    const fakeTopDialog = { open: true };
    const origDoc = globalThis.document;
    try {
        globalThis.document = {
            querySelector: (sel) => (sel === 'dialog.liveux-fm-dialog[open]' ? fakeTopDialog : null),
            activeElement: {},
        };
        inlineCtrl.isFullscreen = true;
        inlineCtrl.element = { closest: () => null, contains: () => true };
        assert.equal(inlineCtrl.isFileManagerActive(), false);

        const dialogCtrl = new BrowserController();
        dialogCtrl.element = { closest: () => fakeTopDialog, contains: () => false };
        assert.equal(dialogCtrl.isFileManagerActive(), true);
    } finally {
        globalThis.document = origDoc;
    }

    // 4. expandCompactItems honors urlBases.noCreatedAt on cloud volumes while preserving local fallback
    const cloudCtrl = new BrowserController();
    cloudCtrl.profileValue = 'default';
    const cloudItems = cloudCtrl.expandCompactItems(
        [{ kind: 'file', name: 'doc.pdf', size: 100, lastModified: 1700000000 }],
        { download: '/fm/dl', noCreatedAt: true },
        's3',
    );
    assert.equal(cloudItems[0].createdAt, null);
    const localItems = cloudCtrl.expandCompactItems(
        [{ kind: 'file', name: 'doc.pdf', size: 100, lastModified: 1700000000 }],
        { download: '/fm/dl' },
        'local',
    );
    assert.equal(localItems[0].createdAt, 1700000000);

    // 5. Image editor preserves ratio lock on click & caps export at 8192px / 40MP; Tiptap inserts 2nd+ images sequentially
    const editorSrc = fs.readFileSync(path.join(assetsDir, 'js/image_editor_module.js'), 'utf8');
    assert.match(editorSrc, /const MAX_EXPORT_PIXELS = 40_000_000;/);
    assert.match(editorSrc, /if \(cropRatio && cropRatio !== 'free'\)\s*\{\s*applyCenteredRatioCrop\(cropRatio\);/);

    const tiptapSrc = fs.readFileSync(path.join(assetsDir, 'js/integrations/tiptap_adapter.js'), 'utf8');
    assert.match(tiptapSrc, /chain\.insertContent\(\{\s*type:\s*imageNodeName,\s*attrs:\s*imgAttrs\s*\}\)/);
});

test('Deep Audit Hardening 14: dialog capture keydown fallback, upload fallback chunk reset, multi-drag self-filter, tiptap schema guard, fullscreen root cleanup & modal alert dedup', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const tiptapMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);
    const uploadEngineMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);

    // 1. BrowserController inside <dialog> attaches capture-phase document keydown fallback when focus drops to body
    const dlgListeners = [];
    const docCaptureListeners = [];
    const fakeDialog = {
        open: true,
        contains: () => false,
        setAttribute: () => {},
        removeAttribute: () => {},
        hasAttribute: () => false,
        addEventListener: (ev, fn) => { dlgListeners.push({ ev, fn }); },
        removeEventListener: () => {},
    };
    const origDoc = globalThis.document;
    const origWin = globalThis.window;
    let keydownSeen = 0;
    let escStopped = false;
    try {
        globalThis.document = {
            body: { style: { overflow: '' } },
            activeElement: {},
            querySelector: (sel) => (sel === 'dialog.liveux-fm-dialog[open]' ? fakeDialog : null),
            addEventListener: (ev, fn, cap) => { if (ev === 'keydown' && cap === true) { docCaptureListeners.push(fn); } },
            removeEventListener: (ev, fn, cap) => {
                if (ev === 'keydown' && cap === true) {
                    const idx = docCaptureListeners.indexOf(fn);
                    if (idx !== -1) { docCaptureListeners.splice(idx, 1); }
                }
            },
            createElement: (tag) => createFakeElement(tag),
        };
        globalThis.window = { LiveUXFileManager: {} };

        const ctrl = new BrowserController();
        ctrl.element = createFakeElement('div');
        ctrl.element.classList.add('is-fullscreen');
        ctrl.element.closest = (sel) => (sel === 'dialog' ? fakeDialog : null);
        ctrl.element.dataset = {};
        ctrl.capabilitiesValue = {};
        ctrl.profileValue = 'default';
        ctrl.volumeValue = 'local';
        ctrl.pathValue = '';
        ctrl.onKeydown = () => { keydownSeen += 1; };
        ctrl.syncFullscreenButton = () => {};
        ctrl.hasStatusBannerTarget = false;
        ctrl.connect();

        assert.equal(ctrl.element.classList.contains('is-fullscreen'), false, 'connect() must clear stale .is-fullscreen from this.element');
        assert.equal(docCaptureListeners.length, 1, 'dialog-hosted BrowserController must attach capture-phase document keydown listener');
        docCaptureListeners[0]({ key: 'Escape', target: globalThis.document.body, stopPropagation: () => { escStopped = true; } });
        assert.equal(keydownSeen, 1);
        assert.equal(escStopped, true);

        // 2. onTurboBeforeCache clears .is-fullscreen on this.element (not shellTarget)
        ctrl.isFullscreen = true;
        ctrl.element.classList.add('is-fullscreen');
        ctrl.onTurboBeforeCache();
        assert.equal(ctrl.element.classList.contains('is-fullscreen'), false);
        assert.equal(ctrl.isFullscreen, false);

        // 3. showStatus() inside open modal displays modal alert and does not duplicate onto background statusBannerTarget
        const statusBanner = createFakeElement('div');
        const modalBody = createFakeElement('div');
        let prependedAlert = null;
        modalBody.querySelector = () => null;
        modalBody.prepend = (el) => { prependedAlert = el; };
        ctrl.hasStatusBannerTarget = true;
        ctrl.statusBannerTarget = statusBanner;
        ctrl.hasModalBackdropTarget = true;
        ctrl.modalBackdropTarget = createFakeElement('div');
        ctrl.modalBackdropTarget.classList.add('is-open');
        ctrl.hasModalBodyTarget = true;
        ctrl.modalBodyTarget = modalBody;
        ctrl.ensureOverlayCssLoaded = () => {};
        ctrl.showStatus('Validation failed', 'danger');
        assert.ok(prependedAlert, 'showStatus must render [data-fm-modal-alert] inside open modal');
        assert.equal(statusBanner.textContent, '', 'showStatus must not duplicate danger alert into occluded background statusBannerTarget');

        ctrl.disconnect();
        assert.equal(docCaptureListeners.length, 0, 'disconnect() must detach capture-phase document keydown listener');
    } finally {
        globalThis.document = origDoc;
        globalThis.window = origWin;
    }

    // 4. onFolderDragOver allows multi-selection drag containing target folder when other items are valid
    const dragCtrl = new BrowserController();
    dragCtrl.volumeValue = 'local';
    dragCtrl.getCapabilities = () => ({ move: true, copy: true });
    dragCtrl.dragging = { paths: ['photos', 'doc.pdf'] };
    const folderTarget = createFakeElement('div');
    folderTarget.dataset = { folderPath: 'photos', volume: 'local' };
    const dt = { dropEffect: 'none' };
    dragCtrl.onFolderDragOver({
        currentTarget: folderTarget,
        ctrlKey: false,
        altKey: false,
        dataTransfer: dt,
        preventDefault: () => {},
        stopPropagation: () => {},
    });
    assert.equal(dt.dropEffect, 'move', 'Multi-selection drag containing target folder + valid sibling must remain droppable');

    // 5. Tiptap adapter falls back to link when editor schema has no image node and no chain.setImage
    const origWinTiptap = globalThis.window;
    const insertedPayloads = [];
    try {
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [{ url: '/uploads/pic.png', name: 'pic.png', isImage: true }],
            },
        };
        const fakeEditor = {
            isDestroyed: false,
            schema: { nodes: { doc: {}, paragraph: {}, text: {} }, marks: { link: {} } },
            chain: () => {
                const chainObj = {
                    focus: () => chainObj,
                    insertContent: (payload) => { insertedPayloads.push(payload); return chainObj; },
                    run: () => true,
                };
                return chainObj;
            },
        };
        const out = await tiptapMod.insertFromFileManager(fakeEditor, { multiple: false });
        assert.equal(out.length, 1);
        assert.equal(insertedPayloads[0]?.type, 'text');
        assert.equal(insertedPayloads[0]?.marks?.[0]?.type, 'link');
    } finally {
        globalThis.window = origWinTiptap;
    }

    // 6. upload_engine_module.js restores totalChunks when direct upload falls back to chunked server upload
    const engineSrc = fs.readFileSync(path.join(assetsDir, 'js/upload_engine_module.js'), 'utf8');
    assert.match(engineSrc, /job\.totalChunks\s*=\s*\(ctrl\.chunkEnabledValue\s*&&\s*job\.file\.size\s*>\s*chunkBytes\)/);
    assert.ok(typeof uploadEngineMod.processUploadJob === 'function');
});

test('Deep Audit Hardening 15: abort loading cleanup, fullscreen pending reset, directUploadFallback persistence, Turbo cache hygiene, CKEditor5 cursor advance, cold Tab menu close, trash type-filter page reset, inspector aria/probe guard & drag-drop label', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const trashMod = await import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href);
    const navAsyncMod = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const ckeditorMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const inspectorMod = await import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href);

    // 1. cancelRecursiveSearch() and exitTrashAndRestoreView() / cancelTrashState() clear stuck loading overlay on abort
    const loadCtrl = new BrowserController();
    let loadingStates = [];
    loadCtrl.setLoading = (v) => { loadingStates.push(v); };
    let searchAborted = false;
    loadCtrl.searchAbortController = { abort: () => { searchAborted = true; } };
    loadCtrl.cancelRecursiveSearch();
    assert.equal(searchAborted, true);
    assert.deepEqual(loadingStates, [false], 'cancelRecursiveSearch must clear loading when no other request is active');

    loadingStates = [];
    let trashAborted = false;
    loadCtrl.trashAbortController = { abort: () => { trashAborted = true; } };
    loadCtrl.trashMode = true;
    loadCtrl.volumeValue = 'local';
    loadCtrl.pathValue = '';
    loadCtrl.dirCache = new Map([['local::', []]]);
    loadCtrl.treeCache = new Map([['local', []]]);
    loadCtrl.syncTrashUi = () => {};
    loadCtrl.applyClientView = () => {};
    await trashMod.exitTrashAndRestoreView(loadCtrl);
    assert.equal(trashAborted, true);
    assert.equal(loadingStates.includes(false), true, 'exitTrashAndRestoreView must clear loading after aborting trashAbortController');

    loadingStates = [];
    loadCtrl.trashAbortController = { abort: () => {} };
    loadCtrl.trashMode = true;
    navAsyncMod.cancelTrashState(loadCtrl);
    assert.deepEqual(loadingStates, [false], 'cancelTrashState must clear loading after aborting trashAbortController');

    // 2. onNativeFullscreenChange clears _pendingFullscreen & bumps _fsToken on both cold and warm paths
    const fsCtrl = new BrowserController();
    fsCtrl.element = createFakeElement('div');
    fsCtrl.usingNativeFullscreen = true;
    fsCtrl._pendingFullscreen = true;
    fsCtrl._fsToken = 4;
    fsCtrl.syncFullscreenButton = () => {};
    const origDocFs = globalThis.document;
    try {
        globalThis.document = { fullscreenElement: null, webkitFullscreenElement: null };
        fsCtrl.onNativeFullscreenChange();
        assert.equal(fsCtrl._pendingFullscreen, false);
        assert.equal(fsCtrl._fsToken, 5);

        fsCtrl.usingNativeFullscreen = true;
        fsCtrl._pendingFullscreen = true;
        navAsyncMod.onNativeFullscreenChange(fsCtrl);
        assert.equal(fsCtrl._pendingFullscreen, false);
        assert.equal(fsCtrl._fsToken, 6);
    } finally {
        globalThis.document = origDocFs;
    }

    // 3. upload_engine_module persists job.directUploadFallback across Pause/Resume and Retry
    const engineSrc = fs.readFileSync(path.join(assetsDir, 'js/upload_engine_module.js'), 'utf8');
    assert.match(engineSrc, /job\.directUploadFallback\s*=\s*true;/);
    assert.match(engineSrc, /!job\.directUploadFallback\s*&&\s*ctrl\.shouldUseDirectUpload\(/);

    // 4. onTurboBeforeCache cleans transient DOM (uploadQueue, bulkBar, clipboardBar, recursiveSearchBtn, trashMode)
    const turboCtrl = new BrowserController();
    turboCtrl.element = createFakeElement('div');
    turboCtrl.trashMode = true;
    turboCtrl.hasUploadQueueTarget = true;
    turboCtrl.uploadQueueTarget = createFakeElement('div');
    turboCtrl.uploadQueueTarget.innerHTML = '<div>stale</div>';
    turboCtrl.uploadQueueTarget.replaceChildren = () => { turboCtrl.uploadQueueTarget.innerHTML = ''; };
    turboCtrl.hasBulkBarTarget = true;
    turboCtrl.bulkBarTarget = createFakeElement('div');
    turboCtrl.hasClipboardBarTarget = true;
    turboCtrl.clipboardBarTarget = createFakeElement('div');
    turboCtrl.hasRecursiveSearchBtnTarget = true;
    turboCtrl.recursiveSearchBtnTarget = createFakeElement('button');
    turboCtrl.recursiveSearchBtnTarget.classList.add('is-active');
    turboCtrl.recursiveSearchBtnTarget.setAttribute('aria-pressed', 'true');
    turboCtrl.syncTrashUi = () => {};
    turboCtrl.syncFullscreenButton = () => {};
    turboCtrl.onTurboBeforeCache();
    assert.equal(turboCtrl.trashMode, false);
    assert.equal(turboCtrl.uploadQueueTarget.innerHTML, '');
    assert.equal(turboCtrl.uploadQueueTarget.classList.contains('liveux-fm-hidden'), true);
    assert.equal(turboCtrl.bulkBarTarget.classList.contains('liveux-fm-hidden'), true);
    assert.equal(turboCtrl.clipboardBarTarget.classList.contains('liveux-fm-hidden'), true);
    assert.equal(turboCtrl.recursiveSearchBtnTarget.classList.contains('is-active'), false);
    assert.equal(turboCtrl.recursiveSearchBtnTarget.getAttribute('aria-pressed'), 'false');

    // 5. CKEditor5 adapter advances model selection past inserted image widget before inserting a following PDF link
    const origWinCk = globalThis.window;
    const insertedNodes = [];
    let selectionMovedTo = null;
    try {
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [
                    { url: '/uploads/pic.png', name: 'pic.png', isImage: true },
                    { url: '/uploads/brochure.pdf', name: 'brochure.pdf', isImage: false },
                ],
            },
        };
        const selectedImgEl = { name: 'imageBlock' };
        const fakeEditor = {
            commands: { get: () => ({ isEnabled: true }) },
            execute: (cmd) => { insertedNodes.push({ cmd }); },
            model: {
                document: {
                    selection: {
                        getSelectedElement: () => selectedImgEl,
                        getFirstPosition: () => ({ parent: { name: '$root' } }),
                    },
                },
                schema: {
                    checkChild: (parent, child) => !(parent?.name === '$root' && child === '$text'),
                },
                change: (fn) => {
                    const writer = {
                        createPositionAfter: (el) => ({ parent: { name: '$root' }, after: el }),
                        createElement: (name) => ({ name }),
                        insert: (el, pos) => { insertedNodes.push({ el, pos }); },
                        setSelection: (target, place) => { selectionMovedTo = { target, place }; },
                        createText: (text, attrs) => ({ text, attrs }),
                    };
                    fn(writer);
                },
                insertContent: (node) => { insertedNodes.push({ node }); },
            },
        };
        const ckRes = await ckeditorMod.openFileManagerForCKEditor5(fakeEditor, { multiple: true });
        assert.equal(ckRes.length, 2);
        assert.equal(selectionMovedTo?.target?.name, 'paragraph', 'CKEditor5 must move selection into a new paragraph after image widget before inserting link');
        assert.equal(selectionMovedTo?.place, 0);
    } finally {
        globalThis.window = origWinCk;
    }

    // 6. Cold-path Tab closes open context menu without awaiting keyboard_module
    const tabCtrl = new BrowserController();
    tabCtrl.isFileManagerActive = () => true;
    tabCtrl.keyboardShortcutsValue = true;
    tabCtrl.hasModalBackdropTarget = false;
    tabCtrl.hasLightboxTarget = false;
    tabCtrl.hasContextMenuTarget = true;
    tabCtrl.contextMenuTarget = createFakeElement('div');
    tabCtrl.contextMenuTarget.classList.add('is-open');
    let menuHidden = false;
    tabCtrl.hideContextMenu = () => { menuHidden = true; };
    tabCtrl.loadKeyboardModule = async () => { throw new Error('Should not load keyboard_module on cold Tab with context menu open'); };
    await tabCtrl.onKeydown({ key: 'Tab', preventDefault: () => {} });
    assert.equal(menuHidden, true, 'Cold-path Tab must close open context menu synchronously');

    // 7. onDialogOpened resets pageValue = 1 when exiting Trash with hadTypeChange
    const dlgNavCtrl = new BrowserController();
    dlgNavCtrl.element = createFakeElement('div');
    dlgNavCtrl.selectedMap = new Map();
    dlgNavCtrl.trashMode = true;
    dlgNavCtrl.pageValue = 3;
    dlgNavCtrl.typeFilterValue = 'all';
    dlgNavCtrl.volumeValue = 'local';
    dlgNavCtrl.pathValue = '';
    dlgNavCtrl.profileValue = 'default';
    dlgNavCtrl.rememberLastDirValue = false;
    dlgNavCtrl.dirCache = new Map([['local::', []]]);
    dlgNavCtrl.treeCache = new Map([['local', []]]);
    dlgNavCtrl.syncTrashUi = () => {};
    dlgNavCtrl.syncSelectionUi = () => {};
    dlgNavCtrl.syncLocaleAttributes = () => {};
    dlgNavCtrl.syncSortDirButton = () => {};
    let observedPageOnRender = null;
    dlgNavCtrl.applyClientView = () => { observedPageOnRender = dlgNavCtrl.pageValue; };
    dlgNavCtrl.syncTypeButtons = () => {};
    dlgNavCtrl.syncSelectionToolbar = () => {};
    dlgNavCtrl.syncInspector = () => {};
    dlgNavCtrl.syncFullscreenButton = () => {};
    await navAsyncMod.onDialogOpened(dlgNavCtrl, { detail: { type: 'image' } });
    assert.equal(dlgNavCtrl.pageValue, 1, 'onDialogOpened must reset pageValue = 1 when exiting Trash with hadTypeChange');
    assert.equal(observedPageOnRender, 1, 'applyClientView inside wasTrash branch must render Page 1');

    // 8. inspector_module adds aria-label on close button and hides Dimensions row when resolveInlineImageUrl is empty
    const inspCtrl = new BrowserController();
    inspCtrl.hasInspectorTarget = true;
    inspCtrl.inspectorTarget = createFakeElement('aside');
    inspCtrl.inspectorModeValue = 'on_select';
    inspCtrl.volumeValue = 'local';
    inspCtrl.localeValue = 'en';
    inspCtrl.iconSetValue = { icons: {}, ui: {}, badges: {} };
    const secretImg = { kind: 'file', name: 'secret.png', path: 'secret.png', isImage: true, extension: 'png', size: 123 };
    inspCtrl.selectedMap = new Map([['secret.png', secretImg]]);
    inspCtrl.i18nValue = { 'inspector.title': 'Details', 'actions.close': 'Close', 'inspector.dimensions': 'Dimensions', 'inspector.size': 'Size', 'inspector.type': 'Type', 'inspector.path': 'Path' };
    inspCtrl.getCapabilities = () => ({ showInspector: true });
    inspCtrl.resolveInlineImageUrl = () => '';
    inspCtrl.cancelInspectorImageProbe = () => {};
    inspectorMod.renderInspectorPanel(inspCtrl, ['secret.png'], secretImg);
    assert.match(inspCtrl.inspectorTarget.innerHTML, /aria-label="Close"/, 'Inspector close button must include aria-label');
    assert.doesNotMatch(inspCtrl.inspectorTarget.innerHTML, /data-fm-inspector-dims/, 'Inspector must hide Dimensions row when image has no probeable URL');

    // 9. drag_drop_module uses validPaths[0] basename for confirm label when dragItem.path was filtered out; core.css styles .liveux-fm-tag-chip
    const dragSrc = fs.readFileSync(path.join(assetsDir, 'js/drag_drop_module.js'), 'utf8');
    assert.match(dragSrc, /const singleLabel = \(validPaths\[0\] === dragItem\.path && dragItem\.name\)/);
    const coreCss = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    assert.match(coreCss, /\.liveux-fm-tag,\s*\.liveux-fm-tag-chip\s*\{/);
});

test('Deep Audit Hardening 16: subfolder drop dedup, scoped setLoading, versioned inline URLs, upload pause/disconnect/volumeMaxSize, fullscreen import fail, pointerdown closest, Lexical unmount, focal wrapper & crop vertical drag', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const uploadEngineMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);
    const lexicalMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/lexical_adapter.js')).href);
    const inspectorMod = await import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href);

    // 1. onDropZoneDragOver & onDropZoneDrop bail out when targeting a [data-fm-folder-card] inside contentAreaTarget (no double-upload)
    const dropCtrl = new BrowserController();
    dropCtrl.hasContentAreaTarget = true;
    const folderCard = createFakeElement('div');
    const childInsideCard = createFakeElement('span');
    childInsideCard.closest = (sel) => (sel === '[data-fm-folder-card]' ? folderCard : null);
    dropCtrl.contentAreaTarget = { contains: (el) => el === folderCard };
    dropCtrl.isExternalFileDrag = () => true;
    let dropZoneHandled = 0;
    let overlayShown = 0;
    dropCtrl.showDropOverlay = () => { overlayShown += 1; };
    dropCtrl.hideDropOverlay = () => {};
    dropCtrl.handleDataTransferDrop = () => { dropZoneHandled += 1; };
    dropCtrl.onDropZoneDragOver({ target: childInsideCard, dataTransfer: { dropEffect: 'none' }, preventDefault: () => {} });
    dropCtrl.onDropZoneDrop({ target: childInsideCard, dataTransfer: {}, preventDefault: () => {} });
    assert.equal(overlayShown, 0, 'onDropZoneDragOver must yield to subfolder card handler');
    assert.equal(dropZoneHandled, 0, 'onDropZoneDrop must yield to subfolder card handler to prevent double upload');

    // 2. Scoped setLoading keeps spinner visible while concurrent scopes overlap and clears on disconnect/Turbo cache
    const loadCtrl = new BrowserController();
    loadCtrl.hasSpinnerTarget = true;
    loadCtrl.spinnerTarget = createFakeElement('div');
    loadCtrl.spinnerTarget.classList.add('liveux-fm-hidden');
    loadCtrl.setLoading(true, 'dir');
    loadCtrl.setLoading(true, 'search');
    assert.equal(loadCtrl.spinnerTarget.classList.contains('liveux-fm-hidden'), false);
    loadCtrl.setLoading(false, 'search');
    assert.equal(loadCtrl.spinnerTarget.classList.contains('liveux-fm-hidden'), false, 'Completing faster scope must not hide spinner while dir is still loading');
    loadCtrl.setLoading(false, 'dir');
    assert.equal(loadCtrl.spinnerTarget.classList.contains('liveux-fm-hidden'), true);

    loadCtrl.setLoading(true, 'zip');
    loadCtrl.element = createFakeElement('div');
    loadCtrl.syncFullscreenButton = () => {};
    loadCtrl.onTurboBeforeCache();
    assert.equal(loadCtrl.spinnerTarget.classList.contains('liveux-fm-hidden'), true);

    // 3. resolveInlineImageUrl appends v=<lastModified> on standard URLs and leaves data:/signed URLs untouched
    const imgCtrl = new BrowserController();
    assert.equal(
        imgCtrl.resolveInlineImageUrl({ extension: 'jpg', url: '/uploads/banner.jpg', lastModified: 1700000123 }),
        '/uploads/banner.jpg?v=1700000123',
    );
    assert.equal(
        imgCtrl.resolveInlineImageUrl({ extension: 'jpg', url: 'https://s3.example.test/b.jpg?X-Amz-Signature=abc', lastModified: 1700000123 }),
        'https://s3.example.test/b.jpg?X-Amz-Signature=abc',
    );

    // 4. shouldUseDirectUpload honors volumeMaxSizes; pauseUploadJob blocks completing & active single-chunk jobs; disconnect aborts open multipart
    const upCtrl = new BrowserController();
    upCtrl.volumeValue = 's3_vid';
    upCtrl.presignUrlValue = '/fm/upload/presign';
    upCtrl.presignCompleteUrlValue = '/fm/upload/presign/complete';
    upCtrl.directUploadValue = { enabled: true, minSize: 1000, maxSize: 10000, volumeDrivers: { s3_vid: 'AwsS3' }, volumeMaxSizes: { s3_vid: { bytes: 50000, label: '50 KB' } } };
    upCtrl.uploadMaxSizeValue = 10000;
    assert.equal(
        uploadEngineMod.shouldUseDirectUpload(upCtrl, { size: 30000 }, 's3_vid'),
        true,
        'shouldUseDirectUpload must respect per-volume upload_max_size override',
    );
    upCtrl.uploadJobs = [
        { id: 'j1', status: 'uploading', totalChunks: 1, cancelled: false, paused: false, error: null },
        { id: 'j2', status: 'uploading', totalChunks: 4, completing: true, cancelled: false, paused: false, error: null },
    ];
    upCtrl.renderUploadQueue = () => {};
    assert.equal(uploadEngineMod.pauseUploadJob(upCtrl, 'j1'), false, 'Active single-chunk job must not be pausable');
    assert.equal(uploadEngineMod.pauseUploadJob(upCtrl, 'j2'), false, 'Completing multipart job must not be pausable');

    const origFetchUp = globalThis.fetch;
    const abortCalls = [];
    try {
        globalThis.fetch = async (url, opts) => { abortCalls.push({ url, opts }); return { ok: true }; };
        const dcCtrl = new BrowserController();
        dcCtrl.profileValue = 'default';
        dcCtrl.volumeValue = 's3_vid';
        dcCtrl.presignAbortUrlValue = '/fm/upload/presign/abort';
        dcCtrl.uploadJobs = [{ id: 'j3', directUpload: true, totalChunks: 3, status: 'uploading', directMultipart: { completionToken: 'tok-xyz' } }];
        dcCtrl.element = createFakeElement('div');
        dcCtrl.disconnect();
        assert.equal(abortCalls.length, 1);
        assert.equal(abortCalls[0].url, '/fm/upload/presign/abort');
        assert.equal(abortCalls[0].opts.keepalive, true);
    } finally {
        globalThis.fetch = origFetchUp;
    }

    // 5. toggleFullscreen cleans up native fullscreen listener on module import failure; onRootPointerDown ignores SVG inside button
    const fsCtrl = new BrowserController();
    fsCtrl.element = createFakeElement('div');
    fsCtrl.element.closest = () => null;
    fsCtrl.element.requestFullscreen = () => Promise.resolve();
    fsCtrl._hasAncestorContainingBlock = () => true;
    fsCtrl.loadNavigationAsyncModule = () => Promise.reject(new Error('network'));
    fsCtrl.showStatus = () => {};
    let detached = 0;
    fsCtrl._detachFullscreenListener = () => { detached += 1; };
    await fsCtrl.toggleFullscreen();
    assert.equal(fsCtrl._pendingFullscreen, false);
    assert.equal(fsCtrl.usingNativeFullscreen, false);
    assert.ok(detached >= 1, 'Failed fullscreen import must detach fullscreenchange listener');

    let rootFocused = false;
    const ptrCtrl = new BrowserController();
    ptrCtrl.element = createFakeElement('div');
    ptrCtrl.element.focus = () => { rootFocused = true; };
    ptrCtrl.element.contains = () => false;
    const svgIcon = createFakeElement('svg');
    svgIcon.closest = (sel) => (sel.includes('button') ? {} : null);
    ptrCtrl.onRootPointerDown({ target: svgIcon });
    assert.equal(rootFocused, false, 'Clicking SVG inside a button must not steal focus onto root element');
    assert.equal(typeof ptrCtrl._unregisterModalCloseCleanup, 'undefined', 'Dead _unregisterModalCloseCleanup helper must be removed');

    // 6. Lexical adapter bails out when editor unmounts (getRootElement() becomes null) while modal is open
    const origWinLex = globalThis.window;
    let lexicalDispatched = 0;
    try {
        let mountedEl = { isConnected: true };
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => {
                    mountedEl = null;
                    return [{ url: '/uploads/a.png', name: 'a.png', isImage: true }];
                },
            },
        };
        const res = await lexicalMod.openFileManagerForLexical({
            getRootElement: () => mountedEl,
            dispatchCommand: () => { lexicalDispatched += 1; },
        });
        assert.deepEqual(res, []);
        assert.equal(lexicalDispatched, 0, 'Lexical adapter must bail out when editor unmounts to null root element');
    } finally {
        globalThis.window = origWinLex;
    }

    // 7. Inspector wraps focal dot + img inside .liveux-fm-stage-img-wrap; image_editor vertical crop & drag_drop MAX_SCAN_DEPTH truncation
    const inspCtrl = new BrowserController();
    inspCtrl.hasInspectorTarget = true;
    inspCtrl.inspectorTarget = createFakeElement('aside');
    inspCtrl.inspectorModeValue = 'on_select';
    inspCtrl.volumeValue = 'local';
    inspCtrl.localeValue = 'en';
    inspCtrl.iconSetValue = { icons: {}, ui: {}, badges: {} };
    const focalImg = { kind: 'file', name: 'tall.jpg', path: 'tall.jpg', isImage: true, extension: 'jpg', size: 500, thumbUrl: '/th?p=tall.jpg', meta: { focalPoint: { x: 0.25, y: 0.75 } } };
    inspCtrl.i18nValue = { 'inspector.title': 'Details', 'actions.close': 'Close' };
    inspCtrl.getCapabilities = () => ({ showInspector: true });
    inspCtrl.resolveInlineImageUrl = () => '/uploads/tall.jpg';
    inspCtrl.cancelInspectorImageProbe = () => {};
    inspectorMod.renderInspectorPanel(inspCtrl, ['tall.jpg'], focalImg);
    assert.match(inspCtrl.inspectorTarget.innerHTML, /<span class="liveux-fm-stage-img-wrap"><img[^>]+><span class="liveux-fm-focal-dot"/);

    const imgEdSrc = fs.readFileSync(path.join(assetsDir, 'js/image_editor_module.js'), 'utf8');
    assert.match(imgEdSrc, /Math\.max\(Math\.abs\(dx\) \* rotW,\s*Math\.abs\(dy\) \* rotH \* targetRatio\)/);
    const dragSrc29 = fs.readFileSync(path.join(assetsDir, 'js/drag_drop_module.js'), 'utf8');
    assert.match(dragSrc29, /if \(depth > MAX_SCAN_DEPTH\)\s*\{\s*scanTruncated = true;\s*return;\s*\}/);
});

test('Deep Audit Hardening 17 (Sweep 30): Editor.js destroyed guard, clipboard paste validation, single-picker ctx menu, lightbox focus, RTL submenu arrows, modal/picker a11y, Material card radii & build hygiene', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const editorJsMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/editorjs_adapter.js')).href);
    const clipMod = await import(pathToFileURL(path.join(assetsDir, 'js/clipboard_bulk_module.js')).href);
    const ctxMod = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);
    const lbMod = await import(pathToFileURL(path.join(assetsDir, 'js/preview_lightbox_module.js')).href);
    const kbMod = await import(pathToFileURL(path.join(assetsDir, 'js/keyboard_module.js')).href);
    const secMod = await import(pathToFileURL(path.join(assetsDir, 'js/secondary_modals_module.js')).href);
    const upModalMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_modal_module.js')).href);

    // 1. Editor.js adapter bails out safely when editor.destroy() deletes blocks/configuration during modal open
    const origWin = globalThis.window;
    const origDoc = globalThis.document;
    try {
        const fakeHolder = { isConnected: true };
        globalThis.document = { getElementById: (id) => (id === 'editorjs' ? fakeHolder : null) };
        const destroyedEditor = {
            configuration: { holder: 'editorjs' },
            blocks: { insert: () => { throw new Error('Should not insert after destroy'); } },
        };
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => {
                    delete destroyedEditor.blocks;
                    delete destroyedEditor.configuration;
                    return [{ url: '/uploads/a.png', name: 'a.png', isImage: true }];
                },
            },
        };
        const res = await editorJsMod.openFileManagerForEditorJs(destroyedEditor);
        assert.deepEqual(res, [], 'Destroyed Editor.js instance must return [] without throwing TypeError');
    } finally {
        globalThis.window = origWin;
        globalThis.document = origDoc;
    }

    // 2. Clipboard Paste button disables on mixed invalid cut (folder + child while inside folder) AND while isPasting
    const clipCtrl = new BrowserController();
    clipCtrl.volumeValue = 'local';
    clipCtrl.pathValue = 'docs';
    clipCtrl.hasClipboardBarTarget = true;
    clipCtrl.clipboardBarTarget = createFakeElement('div');
    clipCtrl.hasClipboardCountTarget = true;
    clipCtrl.clipboardCountTarget = createFakeElement('span');
    clipCtrl.hasClipboardLabelTarget = true;
    clipCtrl.clipboardLabelTarget = createFakeElement('span');
    clipCtrl.hasClipboardPasteBtnTarget = true;
    clipCtrl.clipboardPasteBtnTarget = { disabled: false };
    clipCtrl.i18nValue = { 'messages.clipboard_cut': 'Cut', 'messages.clipboard_copied': 'Copied' };
    clipCtrl.clipboard = { mode: 'move', volume: 'local', paths: ['docs', 'docs/report.pdf'] };
    clipMod.renderClipboardBar(clipCtrl);
    assert.equal(clipCtrl.clipboardPasteBtnTarget.disabled, true, 'Mixed invalid folder+child cut into same folder must disable Paste');
    clipCtrl.clipboard = { mode: 'copy', volume: 'local', paths: ['other/file.txt'] };
    clipCtrl.isPasting = true;
    clipMod.renderClipboardBar(clipCtrl);
    assert.equal(clipCtrl.clipboardPasteBtnTarget.disabled, true, 'Paste button must remain disabled while isPasting is true');
    clipCtrl.isPasting = false;
    clipMod.renderClipboardBar(clipCtrl);
    assert.equal(clipCtrl.clipboardPasteBtnTarget.disabled, false);

    // 3. Empty-area context menu hides Select All in single-picker mode
    const singleCtrl = new BrowserController();
    singleCtrl.modeValue = 'dialog';
    singleCtrl.multipleValue = false;
    singleCtrl.renderedPaths = ['a.jpg', 'b.jpg'];
    singleCtrl.capabilitiesValue = { allowContextMenu: true, createFolder: true };
    singleCtrl.i18nValue = { 'actions.select_all': 'Select All', 'actions.new_folder': 'New Folder', 'sort.title': 'Sort', 'sort.limit': 'Per page' };
    singleCtrl.iconSetValue = { icons: {}, ui: {}, badges: {} };
    singleCtrl.hasContextMenuTarget = true;
    singleCtrl.contextMenuTarget = createFakeElement('div');
    singleCtrl.contextMenuTarget.getBoundingClientRect = () => ({ width: 180, height: 180 });
    singleCtrl.contextMenuTarget.focus = () => {};
    singleCtrl.history = [{ volume: 'local', path: '' }];
    singleCtrl.historyIndex = 0;
    const prevWinCtx = globalThis.window;
    globalThis.window = { innerWidth: 1280, innerHeight: 800 };
    try {
        ctxMod.showEmptyAreaContextMenu(singleCtrl, 50, 50);
        assert.doesNotMatch(singleCtrl.contextMenuTarget.innerHTML, /data-ctx="selectAll"/, 'Single-picker mode must omit Select All from empty-area context menu');
    } finally {
        globalThis.window = prevWinCtx;
    }

    // 4. Lightbox restores opener focus from _ctxMenuReturnFocus when opened from context menu
    const prevDocLb = globalThis.document;
    try {
        const cardBtn = { isConnected: true, hidden: false, focused: false, focus() { this.focused = true; } };
        const fakeBody = {};
        globalThis.document = { activeElement: fakeBody, body: fakeBody };
        const lbCtrl = new BrowserController();
        lbCtrl.hasLightboxTarget = true;
        lbCtrl.lightboxTarget = createFakeElement('div');
        lbCtrl.lightboxTarget.classList.add('liveux-fm-hidden');
        lbCtrl.lightboxTarget.contains = () => false;
        lbCtrl.hasLightboxBodyTarget = true;
        lbCtrl.lightboxBodyTarget = createFakeElement('div');
        lbCtrl.hasLightboxTitleTarget = true;
        lbCtrl.lightboxTitleTarget = createFakeElement('span');
        lbCtrl.hasLightboxCounterTarget = true;
        lbCtrl.lightboxCounterTarget = createFakeElement('span');
        lbCtrl.hasLightboxMetaTarget = true;
        lbCtrl.lightboxMetaTarget = createFakeElement('span');
        lbCtrl.hasLightboxDownloadTarget = false;
        lbCtrl.hasLightboxEditTarget = false;
        lbCtrl.hasLightboxCaptionTarget = false;
        lbCtrl.hasLightboxZoomBarTarget = false;
        lbCtrl.currentDisplayedItems = [{ kind: 'file', path: 'a.jpg', name: 'a.jpg', isImage: true, extension: 'jpg', url: '/uploads/a.jpg', size: 100 }];
        lbCtrl._ctxMenuReturnFocus = { el: cardBtn, at: Date.now() };
        lbCtrl.i18nValue = {};
        lbCtrl.capabilitiesValue = {};
        lbCtrl.getCapabilities = () => ({});
        lbMod.openPreview(lbCtrl, 'a.jpg');
        assert.strictEqual(lbCtrl._lastFocusedBeforeLightbox, cardBtn, 'Lightbox opened from context menu must preserve _ctxMenuReturnFocus');
    } finally {
        globalThis.document = prevDocLb;
    }

    // 5. Context menu submenus support ArrowRight/ArrowLeft (RTL-mirrored) keyboard navigation
    const prevDocKb = globalThis.document;
    try {
        let subItemFocused = false;
        let triggerFocused = false;
        const subWrapClasses = new Set(['liveux-fm-ctx-sub']);
        const triggerAttrs = { 'aria-expanded': 'false' };
        const subItem = {
            focus() { subItemFocused = true; },
            closest: (sel) => (sel === '.liveux-fm-ctx-submenu' ? subMenu : null),
        };
        const triggerBtn = {
            setAttribute(k, v) { triggerAttrs[k] = v; },
            focus() { triggerFocused = true; },
            closest: (sel) => (sel === '.liveux-fm-ctx-sub' ? subWrap : null),
        };
        const subWrap = {
            classList: {
                add(c) { subWrapClasses.add(c); },
                remove(c) { subWrapClasses.delete(c); },
                contains(c) { return subWrapClasses.has(c); },
            },
            querySelector: (sel) => {
                if (sel.includes('aria-haspopup')) { return triggerBtn; }
                if (sel.includes('liveux-fm-ctx-submenu')) { return subItem; }
                return null;
            },
        };
        const subMenu = { parentElement: subWrap };
        const kbCtrl = {
            isContextMenuOpen: () => true,
            hasContextMenuTarget: true,
            isRtl: () => true,
            contextMenuTarget: {
                querySelectorAll: () => [],
            },
        };
        globalThis.document = { activeElement: triggerBtn };
        let prevented = false;
        kbMod.handleKeydown(kbCtrl, { key: 'ArrowLeft', preventDefault() { prevented = true; } });
        assert.equal(prevented, true);
        assert.equal(subWrapClasses.has('is-open'), true, 'RTL ArrowLeft must open submenu');
        assert.equal(triggerAttrs['aria-expanded'], 'true');
        assert.equal(subItemFocused, true, 'Opening submenu via arrow must focus first submenu item');

        globalThis.document = { activeElement: subItem };
        kbMod.handleKeydown(kbCtrl, { key: 'ArrowRight', preventDefault() {} });
        assert.equal(subWrapClasses.has('is-open'), false, 'RTL ArrowRight inside submenu must close submenu');
        assert.equal(triggerAttrs['aria-expanded'], 'false');
        assert.equal(triggerFocused, true, 'Closing submenu via arrow must restore focus to parent trigger');
    } finally {
        globalThis.document = prevDocKb;
    }

    // 6. Modals & move tree emit accessible names, aria-pressed, and tabindex="-1" on nested tree chevron
    let modalHtml = '';
    const a11yCtrl = new BrowserController();
    a11yCtrl.openModal = (_title, html) => { modalHtml = html; };
    a11yCtrl.hasModalBodyTarget = false;
    a11yCtrl.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
    a11yCtrl.i18nValue = { 'modals.share_title': 'Share Link', 'modals.tab_url': 'From URL', 'modals.folder_icon_none': 'None' };
    a11yCtrl.capabilitiesValue = { remoteImport: true, allowDragDrop: true };
    await secMod.openFolderColorModal(a11yCtrl, 'docs', 'docs', '#2563eb', '');
    assert.match(modalHtml, /data-pick-color="#2563eb"[^>]*aria-label=|aria-label="[^"]+"[^>]*aria-pressed="true"[^>]*data-pick-color="#2563eb"/);
    assert.match(modalHtml, /data-pick-icon=""[^>]*aria-label="None"[^>]*aria-pressed="true"/);

    secMod.openShareLinkModal(a11yCtrl, { path: 'a.pdf', name: 'a.pdf' });
    assert.match(modalHtml, /dir="ltr"[^>]*aria-label="Share Link"[^>]*data-share-url-input/);

    upModalMod.openUploadModal(a11yCtrl);
    assert.match(modalHtml, /name="url"[^>]*aria-label="From URL"/);

    const moveSrc = fs.readFileSync(path.join(assetsDir, 'js/move_modal_module.js'), 'utf8');
    assert.match(moveSrc, /<button type="button" tabindex="-1" class="liveux-fm-tree-chevron"/);

    // 7. PickerController.removeGalleryItem restores focus to sibling item (or open fallback when empty)
    const prevDocPk = globalThis.document;
    try {
        const pk = new PickerController();
        pk.multipleValue = true;
        pk.hasInputTarget = true;
        pk.inputTarget = createFakeElement('input');
        pk.inputTarget.value = JSON.stringify(['/uploads/a.jpg', '/uploads/b.jpg']);
        pk.hasGalleryGridTarget = true;
        let siblingFocused = false;
        let openBtnFocused = false;
        const activeRemoveBtn = {};
        const siblingRemoveBtn = { focus() { siblingFocused = true; } };
        const openBtn = { focus() { openBtnFocused = true; } };
        pk.galleryGridTarget = {
            contains: (el) => el === activeRemoveBtn,
            querySelector: (sel) => (sel === '[data-reorder-index="0"]'
                ? { querySelector: () => siblingRemoveBtn }
                : null),
        };
        pk.element = { querySelector: () => openBtn };
        pk.removeGalleryDomInPlace = () => true;
        pk.syncView = () => {};
        pk.dispatchChanged = () => {};
        pk.notifyInputUpdated = () => {};
        globalThis.document = { activeElement: activeRemoveBtn };
        pk.removeGalleryItem({ currentTarget: { dataset: { index: '0' } } });
        assert.equal(siblingFocused, true, 'Removing focused gallery item must focus remaining sibling remove button');

        pk.galleryGridTarget.querySelector = () => null;
        pk.removeGalleryItem({ currentTarget: { dataset: { index: '0' } } });
        assert.equal(openBtnFocused, true, 'Removing last focused gallery item must focus open/add fallback button');
    } finally {
        globalThis.document = prevDocPk;
    }

    // 8. Built dist CSS & build.mjs enforce Material card radii, forced-colors outlines, z-base restore banner, 24px touch targets & orphan guard
    const distBrowserCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser.css'), 'utf8');
    const distOverlayCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/browser-overlays.css'), 'utf8');
    const distPickerGalleryCss = fs.readFileSync(path.join(assetsDir, 'dist/styles/picker-gallery.css'), 'utf8');
    assert.match(distOverlayCss, /\.liveux-fm-focal-stage\{[^}]*border-radius:var\(--liveux-fm-radius-card\)/);
    assert.match(distOverlayCss, /textarea\.liveux-fm-textarea\{[^}]*border-radius:var\(--liveux-fm-radius-card\)/);
    assert.match(distPickerGalleryCss, /\.liveux-fm-picker-card\{[^}]*border-radius:var\(--liveux-fm-radius-card\)/);
    assert.match(distBrowserCss, /\.liveux-fm-restore-banner\{[^}]*z-index:calc\(var\(--liveux-fm-z-base,\s*1050\)\s*\+\s*14\)/);
    assert.match(distBrowserCss, /\.liveux-fm-search-group:focus-within\{[^}]*outline:2px solid transparent/);
    assert.match(distPickerGalleryCss, /pointer:\s*coarse\)[^}]*\.liveux-fm-picker-remove\{[^}]*min-width:24px/);
    const buildSrc = fs.readFileSync(path.join(assetsDir, 'build.mjs'), 'utf8');
    assert.match(buildSrc, /UNLISTED:/);
    assert.match(buildSrc, /ORPHAN:/);
});

test('Deep Audit Hardening 18 (Sweep 32): synchronous clearSessionTrees, _callFilterNav clearFilters/sortByColumn, pinned/settings/clipboard cold-load race guards', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');

    // 1. clearSessionTrees purges sessionStorage synchronously without lazy-loading sidebar_async_module
    const prevStorage = globalThis.sessionStorage;
    try {
        const store = new Map([
            ['liveux_fm_swr_tree:default:volA', '{"folders":[]}'],
            ['liveux_fm_swr_tree:default:volB', '{"folders":[]}'],
            ['liveux_fm_swr_tree:other:volA', '{"folders":[]}'],
        ]);
        globalThis.sessionStorage = {
            get length() { return store.size; },
            key(i) { return Array.from(store.keys())[i] ?? null; },
            removeItem(k) { store.delete(k); },
        };
        const ctrl = new BrowserController();
        ctrl.profileValue = 'default';
        let lazyCalled = false;
        ctrl.loadSidebarAsyncModule = async () => { lazyCalled = true; return {}; };
        ctrl.clearSessionTrees();
        assert.equal(lazyCalled, false, 'clearSessionTrees must run synchronously without lazy import');
        assert.equal(store.has('liveux_fm_swr_tree:default:volA'), false);
        assert.equal(store.has('liveux_fm_swr_tree:default:volB'), false);
        assert.equal(store.has('liveux_fm_swr_tree:other:volA'), true);
    } finally {
        globalThis.sessionStorage = prevStorage;
    }

    // 2. clearFilters & sortByColumn route through _callFilterNav (preserving token/nav/trash guards)
    const navCtrl = new BrowserController();
    const filterCalls = [];
    navCtrl._callFilterNav = (fnName, getArgs) => {
        filterCalls.push({ fnName, args: getArgs ? getArgs() : [] });
    };
    navCtrl.clearFilters();
    navCtrl.sortByColumn({ currentTarget: { dataset: { sortCol: 'size' } } });
    assert.deepEqual(filterCalls, [
        { fnName: 'clearFilters', args: [] },
        { fnName: 'sortByColumn', args: ['size'] },
    ]);

    // 3. renderPinnedFolders aborts stale cold-load render when volume switches or newer render arrives
    const pinCtrl = new BrowserController();
    pinCtrl.hasPinnedFoldersTarget = true;
    pinCtrl.pinnedFoldersTarget = createFakeElement('div');
    pinCtrl.volumeValue = 'volA';
    let resolveSidebar = null;
    let renderedPinnedCount = 0;
    pinCtrl.loadSidebarAsyncModule = () => new Promise((r) => { resolveSidebar = r; });
    pinCtrl.renderPinnedFolders([{ path: 'a', name: 'A', pinned: true }]);
    pinCtrl.volumeValue = 'volB';
    pinCtrl.renderPinnedFolders([]);
    resolveSidebar({ renderPinnedFolders: () => { renderedPinnedCount += 1; } });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(renderedPinnedCount, 0, 'Stale cold-load renderPinnedFolders must not overwrite newer volume state');

    // 4. copyToClipboard cold-load is cancelled if clearClipboard runs before module resolves
    const clipCtrl = new BrowserController();
    clipCtrl.volumeValue = 'local';
    clipCtrl.selectedMap = new Map([['a.txt', { kind: 'file' }]]);
    clipCtrl.getActiveItemsByPathMap = () => new Map();
    clipCtrl.syncSelectionUi = () => {};
    let resolveClip = null;
    let copiedCalled = false;
    clipCtrl.loadClipboardBulkModule = () => new Promise((r) => { resolveClip = r; });
    const pendingCopy = clipCtrl.copyToClipboard('copy');
    clipCtrl.clearClipboard();
    resolveClip({ copyToClipboard: () => { copiedCalled = true; } });
    await pendingCopy;
    assert.equal(copiedCalled, false, 'clearClipboard must cancel pending cold-load copyToClipboard');

    // 5. onOutsideClick calls closeSettingsPopover even while popover is still loading (not yet open)
    const setCtrl = new BrowserController();
    setCtrl.hasContextMenuTarget = false;
    setCtrl.hasSettingsPopoverTarget = true;
    setCtrl.settingsPopoverTarget = { contains: () => false };
    let closeSettingsCalls = 0;
    setCtrl.closeSettingsPopover = () => { closeSettingsCalls += 1; };
    setCtrl.onOutsideClick({ target: {} });
    assert.equal(closeSettingsCalls, 1, 'onOutsideClick must cancel pending cold toggleSettings even before popover opens');
});






