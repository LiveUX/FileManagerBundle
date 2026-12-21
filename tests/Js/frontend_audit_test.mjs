import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const assetsDir = path.resolve(__dirname, '../../assets');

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

function createFakeEl(tag = 'div') {
    const classes = new Set();
    const attrs = new Map();
    const el = {
        tagName: tag.toUpperCase(),
        innerHTML: '',
        textContent: '',
        value: '',
        title: '',
        dir: '',
        lang: '',
        disabled: false,
        isConnected: true,
        dataset: {},
        style: { setProperty() { } },
        classList: {
            add: (...c) => c.forEach((x) => classes.add(x)),
            remove: (...c) => c.forEach((x) => classes.delete(x)),
            toggle: (c, f) => (f === undefined ? (classes.has(c) ? classes.delete(c) : classes.add(c)) : (f ? classes.add(c) : classes.delete(c))),
            contains: (c) => classes.has(c),
        },
        setAttribute: (k, v) => {
            attrs.set(k, String(v));
            if (k === 'dir') el.dir = String(v);
            if (k === 'lang') el.lang = String(v);
        },
        getAttribute: (k) => attrs.get(k) ?? null,
        removeAttribute: (k) => attrs.delete(k),
        querySelector: () => null,
        querySelectorAll: () => [],
        replaceChildren: () => { },
        appendChild: () => { },
        addEventListener: () => { },
        removeEventListener: () => { },
        contains: () => false,
        closest: () => null,
        focus: () => { },
        scrollIntoView: () => { },
        dispatchEvent: () => true,
        open: false,
        showModal() { this.open = true; },
        close() { this.open = false; },
    };
    return el;
}

test('1. Stimulus auto-registration & WYSIWYG adapters work even without preloaded window.LiveUXFileManager', async () => {
    const dispatched = [];
    globalThis.window = {
        dispatchEvent: (ev) => {
            if (ev?.type !== 'liveux:file-manager:open') {
                return true;
            }
            dispatched.push(ev.detail);
            ev.preventDefault();
            ev.detail.resolve([{ url: '/uploads/auto.jpg', path: 'auto.jpg', name: 'auto.jpg', isImage: true }]);
            return false;
        },
        addEventListener: () => { },
        removeEventListener: () => { },
    };

    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const tinyMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tinymce_adapter.js')).href);
    const tipMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);

    const dlg = new DialogController();
    dlg.element = createFakeEl('div');
    dlg.connect();
    assert.equal(typeof globalThis.window.LiveUXFileManager?.open, 'function');

    // Delete window.LiveUXFileManager to verify direct openFileManager fallback in Picker & all 3 adapters
    delete globalThis.window.LiveUXFileManager;

    const picker = new PickerController();
    picker.profileValue = 'products';
    picker.returnTypeValue = 'url';
    picker.multipleValue = false;
    picker.hasInputTarget = true;
    picker.inputTarget = createFakeEl('input');
    picker.syncView = () => { };
    picker.dispatchChanged = () => { };
    await picker.open();
    assert.equal(picker.inputTarget.value, '/uploads/auto.jpg');

    let ckInserted = null;
    await ckMod.openFileManagerForCKEditor5({
        model: { change: () => { } },
        commands: { get: () => true },
        execute: (_cmd, args) => { ckInserted = args.source; },
    });
    assert.deepEqual(ckInserted, ['/uploads/auto.jpg']);

    let tinyPicked = null;
    await tinyMod.createTinyMceFilePicker()((url) => { tinyPicked = url; }, '', { filetype: 'image' });
    assert.equal(tinyPicked, '/uploads/auto.jpg');

    let tipPicked = null;
    await tipMod.insertFromFileManager({
        chain: () => ({
            focus() { return this; },
            setImage(args) { tipPicked = args.src; return this; },
            insertContent() { return this; },
            run() { },
        }),
    });
    assert.equal(tipPicked, '/uploads/auto.jpg');
    assert.equal(dispatched.length, 4);
});

test('2. Picker URL encoding & filename extraction handles banner #2.png, 50%off.png, spaces, +, and private /download?path=...', async () => {
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const p = new PickerController();

    // Raw relative paths (return_type: 'path'): literal % is allowed, while unencoded ? / # are rejected like PHP
    assert.equal(p.extractExtension('a.svg?x=1'), 'SVG');

    assert.equal(p.extractFilename('products/50%off.png'), '50%off.png');
    assert.equal(p.isImageValue('products/50%off.png'), true);

    assert.equal(p.extractFilename('products/summer + winter.webp'), 'summer + winter.webp');
    assert.equal(p.isImageValue('products/summer + winter.webp'), true);

    // previewSrc encodes %, spaces, + per path segment; unencoded ? and # in raw relative paths are blocked
    p.previewUrlPrefixValue = '/uploads';
    assert.equal(p.isSafeRelativePath('products/banner #2.png'), false);
    assert.equal(p.previewSrc('products/banner #2.png'), '');
    assert.equal(p.previewSrc('products/50%off.png'), '/uploads/products/50%25off.png');
    assert.equal(p.previewSrc('products/summer + winter.webp'), '/uploads/products/summer%20%2B%20winter.webp');
    assert.equal(p.isSafeRelativePath('products/a + b?1.jpg'), false);
    assert.equal(p.previewSrc('products/a + b?1.jpg'), '');
    p.previewUrlPrefixValue = 'https://cdn.example.com/assets';
    assert.equal(p.previewSrc('katalog/summer + winter.png'), 'https://cdn.example.com/assets/katalog/summer%20%2B%20winter.png');
    assert.equal(p.previewSrc('katalog/banner #2.png'), '');

    // Private volume controller URLs with ?path=...
    const privHash = '/_liveux-file-manager/download?profile=default&volume=docs&path=invoices%2Fbanner%20%232.png&inline=1';
    assert.equal(p.extractFilename(privHash), 'banner #2.png');
    assert.equal(p.isImageValue(privHash), true);

    const privPct = '/_liveux-file-manager/download?profile=default&volume=docs&path=invoices%2F50%25off.png&inline=1';
    assert.equal(p.extractFilename(privPct), '50%off.png');
    assert.equal(p.isImageValue(privPct), true);

    const privPlus = '/_liveux-file-manager/download?profile=default&volume=docs&path=invoices%2Fa+%2B+b.webp&inline=1';
    assert.equal(p.extractFilename(privPlus), 'a + b.webp');
    assert.equal(p.isImageValue(privPlus), true);

    // Malformed percent-encoding in ?path= never throws URIError
    const privMalformed = '/_liveux-file-manager/download?path=invoices%2Fbad%ZZname.png';
    assert.equal(p.extractFilename(privMalformed), 'bad%ZZname.png');
    assert.equal(p.isImageValue(privMalformed), true);
});

test('3. Private SVG prefers thumbUrl, Canvas Image Editor restricted to jpg/jpeg/png/webp & uses same-origin downloadUrl?inline=1', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const b = new BrowserController();
    b.i18nValue = { 'modals.edit_image_title': 'Edit', 'modals.file_meta_title': 'Meta', 'ui.auto_placeholder': 'auto' };
    b.capabilitiesValue = { editImage: true, editMetadata: true, download: true };
    b.imageEditUrlValue = '/_liveux-file-manager/image-edit';
    b.dirCache = new Map();
    b.selectedMap = new Map();
    b.volumeValue = 'priv';
    b.pathValue = '';

    const svgItem = {
        kind: 'file',
        name: 'logo.svg',
        path: 'logo.svg',
        extension: 'svg',
        isImage: true,
        url: '/_liveux-file-manager/download?profile=default&volume=priv&path=logo.svg&inline=1',
        downloadUrl: '/_liveux-file-manager/download?profile=default&volume=priv&path=logo.svg',
        thumbUrl: '/_liveux-file-manager/thumb?profile=default&volume=priv&path=logo.svg&v=1',
    };

    // Lightbox uses thumbUrl for SVG
    b.hasLightboxStageTarget = true;
    b.lightboxStageTarget = createFakeEl('div');
    b.lightboxItems = [svgItem];
    b.lightboxIndex = 0;
    await b.renderLightboxCurrent();
    assert.match(b.lightboxStageTarget.innerHTML, /\/_liveux-file-manager\/thumb\?/);

    // Metadata focal-point stage uses thumbUrl for SVG
    b.hasModalBackdropTarget = true;
    b.modalBackdropTarget = createFakeEl('div');
    b.modalTitleTarget = createFakeEl('h6');
    b.modalBodyTarget = createFakeEl('div');
    await b.openFileMetadataModal(svgItem);
    assert.match(b.modalBodyTarget.innerHTML, /\/_liveux-file-manager\/thumb\?/);

    // Non-editable formats blocked from Edit Image
    for (const ext of ['svg', 'gif', 'avif', 'bmp', 'ico']) {
        assert.equal(b.isEditableRasterExtension(ext), false);
        b.modalBodyTarget.innerHTML = '';
        await b.openImageEditorModal(`x.${ext}`, `x.${ext}`, `/uploads/x.${ext}`);
        assert.equal(b.modalBodyTarget.innerHTML, '', `.${ext} must not open Canvas Image Editor`);
    }

    // Editable raster format prefers same-origin downloadUrl + inline=1 over cross-origin S3 URL
    let loadedImgSrc = null;
    globalThis.document = {
        createElement: (tag) => ({ ...createFakeEl(tag), toDataURL: () => 'data:image/webp;base64,' }),
    };
    globalThis.Image = class FakeImg { set src(v) { loadedImgSrc = v; } };
    await b.openImageEditorModal(
        'hero.jpg',
        'hero.jpg',
        'https://s3.amazonaws.com/bucket/hero.jpg',
        '/_liveux-file-manager/download?profile=default&volume=s3&path=hero.jpg',
    );
    assert.match(loadedImgSrc, /^\/_liveux-file-manager\/download\?profile=default&volume=s3&path=hero\.jpg&inline=1&proxy=1&v=\d+$/);
});

test('4. Multi-instance remember_last_dir isolation, onDialogOpened reset, race cancellation, double-submit guards, slugged folder drop, clipboard prune & multi-drag', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');

    // A. Explicit volume picker never hijacks or gets hijacked by another volume in localStorage
    const storage = new Map([
        ['liveux_fm_last_vol:default', 'docs'],
        ['liveux_fm_last_dir:default', 'invoices'],
        ['liveux_fm_last_dir:default:photos', '2026/summer'],
    ]);
    globalThis.localStorage = {
        getItem: (k) => (storage.has(k) ? storage.get(k) : null),
        setItem: (k, v) => storage.set(k, String(v)),
        removeItem: (k) => storage.delete(k),
    };

    const bVol = new BrowserController();
    bVol.profileValue = 'default';
    bVol.volumeValue = 'photos';
    bVol.pathValue = '';
    bVol.rememberLastDirValue = true;
    bVol.explicitVolumeRequested = true;
    bVol.element = createFakeEl('div');
    let navigatedArgs = null;
    bVol.navigateTo = async (p, v) => { navigatedArgs = { p, v }; return true; };
    await bVol.restoreLastVisitedLocation();
    assert.deepEqual(navigatedArgs, { p: '2026/summer', v: 'photos' }, 'Explicit volume picker must stay on photos and restore photos-scoped dir');

    // B. Double-submit guards on pasteClipboard, extractZipArchive, toggleFolderPin
    const bGuard = new BrowserController();
    bGuard.capabilitiesValue = { move: true, copy: true };
    bGuard.volumeValue = 'local';
    bGuard.pathValue = 'target';
    bGuard.clipboard = { mode: 'copy', volume: 'local', paths: ['a.jpg'] };
    bGuard.dirCache = new Map();
    bGuard.treeCache = new Map();
    bGuard.selectedMap = new Map();
    let actionCount = 0;
    let releaseAction;
    bGuard.callAction = () => new Promise((r) => { actionCount += 1; releaseAction = () => r(true); });
    bGuard.fetchDirectory = async () => true;
    bGuard.refreshFullTree = async () => { };
    bGuard.syncSelectionUi = () => { };
    bGuard.syncClipboardUi = () => { };

    const p1 = bGuard.pasteClipboard();
    const p2 = bGuard.pasteClipboard();
    await new Promise((r) => setTimeout(r, 15));
    assert.equal(actionCount, 1, 'Second concurrent pasteClipboard must be ignored');
    releaseAction();
    await Promise.all([p1, p2]);

    // C. OS Folder Drop createFolder=false guard & slugged path mapping
    const bDrop = new BrowserController();
    bDrop.volumeValue = 'local';
    bDrop.i18nValue = { 'errors.access_denied': 'Forbidden' };
    let statusMsg = null;
    bDrop.showStatus = (m) => { statusMsg = m; };
    bDrop.capabilitiesValue = { upload: true, createFolder: false };

    const makeFakeDirDataTransfer = () => ({
        items: [{
            webkitGetAsEntry: () => ({
                isDirectory: true,
                isFile: false,
                name: 'My Folder',
                createReader: () => {
                    let read = false;
                    return {
                        readEntries: (cb) => {
                            if (read) { cb([]); return; }
                            read = true;
                            cb([{
                                isDirectory: false,
                                isFile: true,
                                name: 'pic.jpg',
                                file: (fcb) => fcb({ name: 'pic.jpg', size: 10, type: 'image/jpeg' }),
                            }]);
                        },
                    };
                },
            }),
        }],
    });

    await bDrop.handleDataTransferDrop(makeFakeDirDataTransfer(), 'base');
    assert.equal(statusMsg, 'Forbidden', 'Folder drop must fail with error when createFolder=false');

    bDrop.capabilitiesValue = { upload: true, createFolder: true };
    const createdCalls = [];
    const uploadedTargets = [];
    bDrop.callActionJson = async (_act, payload) => {
        createdCalls.push(payload);
        return { ok: true, path: 'base/my-folder' };
    };
    bDrop.enqueueFiles = (_files, dir) => { uploadedTargets.push(dir); };
    await bDrop.handleDataTransferDrop(makeFakeDirDataTransfer(), 'base');
    assert.deepEqual(createdCalls, [{ profile: '', locale: '', volume: 'local', parentPath: 'base', name: 'My Folder', ifNotExists: true }]);
    assert.deepEqual(uploadedTargets, ['base/my-folder'], 'Files must upload into server-slugged path');

    // Failed createFolder (e.g. 403/422) must NOT fall back to un-slugified raw folder name or upload child files
    const failedUploads = [];
    const nestedCalls = [];
    bDrop.callActionJson = async (_act, payload) => {
        nestedCalls.push(payload);
        return null; // Simulate 403 / 422 failure
    };
    bDrop.enqueueFiles = (_files, dir) => { failedUploads.push(dir); };
    const makeNestedForbiddenDrop = () => ({
        items: [{
            webkitGetAsEntry: () => ({
                isDirectory: true,
                isFile: false,
                name: 'Locked Folder',
                createReader: () => {
                    let read = false;
                    return {
                        readEntries: (cb) => {
                            if (read) { cb([]); return; }
                            read = true;
                            cb([
                                {
                                    isDirectory: true,
                                    isFile: false,
                                    name: 'child',
                                    createReader: () => {
                                        let r2 = false;
                                        return {
                                            readEntries: (cb2) => {
                                                if (r2) { cb2([]); return; }
                                                r2 = true;
                                                cb2([{
                                                    isDirectory: false,
                                                    isFile: true,
                                                    name: 'secret.jpg',
                                                    file: (fcb) => fcb({ name: 'secret.jpg', size: 10, type: 'image/jpeg' }),
                                                }]);
                                            },
                                        };
                                    },
                                },
                                {
                                    isDirectory: false,
                                    isFile: true,
                                    name: 'top.jpg',
                                    file: (fcb) => fcb({ name: 'top.jpg', size: 10, type: 'image/jpeg' }),
                                },
                            ]);
                        },
                    };
                },
            }),
        }],
    });
    await bDrop.handleDataTransferDrop(makeNestedForbiddenDrop(), 'base');
    assert.equal(nestedCalls.length, 1, 'Child subdirectories of a failed ancestor must be skipped');
    assert.deepEqual(failedUploads, [], 'Files inside failed folders must never fall back to raw paths or be enqueued');

    // D. Clipboard pruning & Multi-selection drag-and-drop
    const bClip = new BrowserController();
    bClip.volumeValue = 'local';
    bClip.syncSelectionUi = () => { };
    bClip.clipboard = { mode: 'copy', volume: 'local', paths: ['docs/a.pdf', 'docs/sub/b.pdf', 'keep.png'] };
    await bClip.loadClipboardBulkModule();
    bClip.pruneClipboardPaths(['docs'], 'local');
    assert.deepEqual(bClip.clipboard.paths, ['keep.png']);
    bClip.pruneClipboardPaths(['keep.png'], 'local');
    assert.equal(bClip.clipboard, null);

    bClip.capabilitiesValue = { allowDragMove: true, copy: true, move: true };
    bClip.confirmMoveValue = false;
    bClip.dirCache = new Map();
    bClip.treeCache = new Map();
    bClip.selectedMap = new Map([
        ['a.jpg', { kind: 'file', path: 'a.jpg', name: 'a.jpg' }],
        ['b.jpg', { kind: 'file', path: 'b.jpg', name: 'b.jpg' }],
        ['dest', { kind: 'folder', path: 'dest', name: 'dest' }],
    ]);
    bClip.fetchDirectory = async () => true;
    bClip.refreshFullTree = async () => { };
    let bulkMovePayload = null;
    bClip.callAction = async (act, payload) => {
        if (act === 'bulkMove') {
            bulkMovePayload = payload;
        }
        return true;
    };
    const dragEl = createFakeEl('div');
    dragEl.dataset = { path: 'a.jpg', name: 'a.jpg' };
    bClip.onItemDragStart({ currentTarget: dragEl, dataTransfer: { setData() { } } });
    assert.deepEqual(bClip.dragging.paths, ['a.jpg', 'b.jpg', 'dest']);

    const dropTarget = createFakeEl('div');
    dropTarget.dataset = { folderPath: 'dest', volume: 'local' };
    await bClip.onFolderDrop({
        currentTarget: dropTarget,
        ctrlKey: false,
        altKey: false,
        preventDefault() { },
        stopPropagation() { },
        dataTransfer: { files: [], types: [], getData: () => '' },
    });
    assert.deepEqual(bulkMovePayload.paths, ['a.jpg', 'b.jpg'], 'Multi-drag onto selected folder filters out self target and bulk-moves remaining items');

    // E. Visual geometry ArrowDown / ArrowUp across mixed column grids
    const bNav = new BrowserController();
    bNav.trashMode = false;
    bNav.viewModeValue = 'grid';
    bNav.volumeValue = 'local';
    bNav.renderedPaths = ['f1', 'f2', 'f3', 'img1', 'img2', 'img3', 'img4'];
    bNav.dirCache = new Map([['local::', bNav.renderedPaths.map((p, idx) => ({ kind: idx < 3 ? 'folder' : 'file', path: p, name: p }))]]);
    bNav.selectedMap = new Map([['f3', { kind: 'folder', path: 'f3', name: 'f3' }]]);
    bNav.lastSelectedPath = 'f3';
    bNav.syncSelectionUi = () => { };
    bNav.hasContentAreaTarget = true;

    const boxes = {
        f1: { left: 0, right: 200, top: 0, bottom: 40, width: 200, height: 40 },
        f2: { left: 210, right: 410, top: 0, bottom: 40, width: 200, height: 40 },
        f3: { left: 420, right: 620, top: 0, bottom: 40, width: 200, height: 40 }, // centerX = 520
        img1: { left: 0, right: 140, top: 60, bottom: 200, width: 140, height: 140 },
        img2: { left: 150, right: 290, top: 60, bottom: 200, width: 140, height: 140 },
        img3: { left: 300, right: 440, top: 60, bottom: 200, width: 140, height: 140 }, // centerX = 370
        img4: { left: 450, right: 590, top: 60, bottom: 200, width: 140, height: 140 }, // centerX = 520 (exact column match!)
    };
    bNav.contentAreaTarget = {
        querySelectorAll: () => bNav.renderedPaths.map((p) => ({
            dataset: { path: p },
            getBoundingClientRect: () => boxes[p],
            scrollIntoView: () => { },
        })),
    };
    await bNav.navigateSelectionByArrow('ArrowDown');
    assert.equal(bNav.lastSelectedPath, 'img4', 'ArrowDown from f3 (centerX=520) lands on visually aligned img4 (centerX=520), not f3+3=img3');
    await bNav.navigateSelectionByArrow('ArrowUp');
    assert.equal(bNav.lastSelectedPath, 'f3', 'ArrowUp from img4 returns to visually aligned f3');
});

test('5. onDialogOpened resets stale Trash/Search/TypeFilter/Volume, async races are aborted, and inline fullscreen retains Escape/focus', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');

    // A. onDialogOpened resets trashMode, searchQuery, recursiveItems, typeFilter, and diverged explicit volume
    const bOpen = new BrowserController();
    bOpen.volumeValue = 's3_other';
    bOpen.pathValue = 'deep/sub';
    bOpen.initialVolume = 'photos';
    bOpen.initialPath = '';
    bOpen.initialTypeFilter = 'image';
    bOpen.explicitVolumeRequested = true;
    bOpen.rememberLastDirValue = false;
    bOpen.trashMode = true;
    bOpen.searchQuery = 'stale';
    bOpen.recursiveSearch = true;
    bOpen.recursiveItems = [{ kind: 'file', path: 'x.png', name: 'x.png' }];
    bOpen.typeFilterValue = 'doc';
    bOpen.hasSearchInputTarget = true;
    bOpen.searchInputTarget = createFakeEl('input');
    bOpen.searchInputTarget.value = 'stale';
    bOpen.hasRecursiveSearchBtnTarget = true;
    bOpen.recursiveSearchBtnTarget = createFakeEl('button');
    bOpen.recursiveSearchBtnTarget.classList.add('is-active');
    bOpen.hasTypeFiltersTarget = true;
    bOpen.typeFiltersTarget = createFakeEl('select');
    bOpen.selectedMap = new Map();
    bOpen.dirCache = new Map();
    for (const fn of ['hideContextMenu', 'closeLightbox', 'closeModal', 'syncFullscreenButton', 'clearSelection', 'syncTrashUi']) {
        bOpen[fn] = () => { };
    }
    let reopenedNav = null;
    bOpen.navigateTo = async (p, v) => {
        reopenedNav = { p, v };
        bOpen.pathValue = p;
        bOpen.volumeValue = v;
        return true;
    };
    await bOpen.onDialogOpened({ detail: { volume: 'photos', explicitVolume: true, path: '', type: 'image' } });
    assert.equal(bOpen.trashMode, false);
    assert.equal(bOpen.searchQuery, '');
    assert.equal(bOpen.searchInputTarget.value, '');
    assert.equal(bOpen.recursiveItems, null);
    assert.equal(bOpen.typeFilterValue, 'image');
    assert.deepEqual(reopenedNav, { p: '', v: 'photos' });

    // B. In-flight recursive search does NOT overwrite navigateTo()
    const savedFetch = globalThis.fetch;
    try {
        const bRace = new BrowserController();
        bRace.listUrlValue = '/api/list';
        bRace.profileValue = 'default';
        bRace.volumeValue = 'local';
        bRace.pathValue = 'dirA';
        bRace.searchQuery = 'logo';
        bRace.recursiveSearch = true;
        bRace.dirCache = new Map([['local::dirB', []]]);
        bRace.history = [{ volume: 'local', path: 'dirA' }];
        bRace.historyIndex = 0;
        bRace.expandedFolders = new Set();
        bRace.selectedMap = new Map();
        for (const fn of ['setLoading', 'showStatus', 'updatePerfBadge', 'applyClientView', 'clearSelection', 'syncTrashButton', 'syncTrashToolbarState', 'syncNavButtons', 'persistLastLocation', 'renderBreadcrumbs', 'renderSidebarTree']) {
            bRace[fn] = () => { };
        }

        let resolveSearch;
        globalThis.fetch = () => new Promise((r) => { resolveSearch = r; });
        await bRace.loadNavigationAsyncModule();
        const searchPromise = bRace.fetchRecursiveSearch();
        await new Promise((r) => setTimeout(r, 10));
        await bRace.navigateTo('dirB', 'local');
        resolveSearch({ ok: true, json: async () => ({ ok: true, items: [{ path: 'stale.png' }] }) });
        await searchPromise;
        assert.equal(bRace.recursiveItems, null, 'Superseded recursive search must NOT populate recursiveItems after navigateTo');

        // C. toggleTrash() supersedes in-flight navigateTo() so navigation failure cannot roll back trashMode
        let rejectDir;
        globalThis.fetch = (_url, opts) => new Promise((resolve, reject) => {
            if (String(_url).includes('trash')) {
                resolve({ ok: true, json: async () => ({ ok: true, entries: [] }) });
                return;
            }
            rejectDir = () => reject(new Error('network fail'));
            opts?.signal?.addEventListener?.('abort', () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' })));
        });
        bRace.trashUrlValue = '/api/trash';
        bRace.renderTrash = () => { };
        bRace.syncTrashUi = () => { };
        const navInFlight = bRace.navigateTo('slowDir', 'local', true);
        await bRace.toggleTrash();
        if (rejectDir) {
            rejectDir();
        }
        await navInFlight;
        assert.equal(bRace.trashMode, true, 'In-flight navigateTo must not roll back trashMode=true');
    } finally {
        globalThis.fetch = savedFetch;
    }

    // D. Inline fullscreen keeps isFileManagerActive() === true and closeModal restores root focus
    const bFocus = new BrowserController();
    let rootFocused = 0;
    const rootEl = createFakeEl('div');
    rootEl.focus = () => { rootFocused += 1; };
    bFocus.element = rootEl;
    bFocus.isFullscreen = true;
    globalThis.document = { activeElement: createFakeEl('body'), body: createFakeEl('body') };
    assert.equal(bFocus.isFileManagerActive(), true, 'isFileManagerActive() must return true whenever isFullscreen === true');

    bFocus.hasModalBackdropTarget = true;
    bFocus.modalBackdropTarget = createFakeEl('div');
    bFocus.modalBackdropTarget.classList.add('is-open');
    bFocus.closeModal();
    assert.equal(rootFocused, 1, 'Closing an open modal restores focus to root element');
});

test('6. Pass-5 regressions: Picker private SVG previewSrc, Browser foldersFirst=false, t() prototype safety, and ImageEditor delete permission', async () => {
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');

    // A. Picker previewSrc() rewrites private /download?... to /thumb?... for .svg while leaving .png and public SVGs intact
    const p = new PickerController();
    const privSvg = '/_liveux-file-manager/download?profile=default&volume=priv&path=icons%2Fbrand-logo.svg&inline=1';
    const privSvgAbs = 'https://app.example.com/panel/_liveux-file-manager/download?profile=docs&path=vec.SVG';
    const privPng = '/_liveux-file-manager/download?profile=default&volume=priv&path=photos%2Fbanner.png&inline=1';
    const pubSvg = '/uploads/icons/brand-logo.svg';
    const cdnSvg = 'https://cdn.example.com/assets/brand-logo.svg?v=2';
    const shareSvg = '/_liveux-file-manager/share?profile=default&path=icons%2Fbrand-logo.svg&_hash=abc';

    assert.equal(
        p.previewSrc(privSvg),
        '/_liveux-file-manager/thumb?profile=default&volume=priv&path=icons%2Fbrand-logo.svg&inline=1',
        'Private download endpoint SVG must rewrite /download? to /thumb?',
    );
    assert.equal(
        p.previewSrc(privSvgAbs),
        'https://app.example.com/panel/_liveux-file-manager/thumb?profile=docs&path=vec.SVG',
        'Prefixed/absolute download endpoint SVG must rewrite /download? to /thumb?',
    );
    assert.equal(
        p.previewSrc(privPng),
        '/_liveux-file-manager/thumb?profile=default&volume=priv&path=photos%2Fbanner.png&inline=1',
        'Private raster PNG download URL rewrites /download? to lightweight /thumb? preview',
    );
    assert.equal(p.previewSrc(pubSvg), pubSvg, 'Public SVG URL must remain untouched');
    assert.equal(p.previewSrc(cdnSvg), cdnSvg, 'CDN SVG URL with query string must remain untouched');
    assert.equal(p.previewSrc(shareSvg), shareSvg, 'Signed share SVG URL must not be rewritten to /thumb');

    // B. Browser foldersFirst: false sorts folders alongside files instead of forcing folders first
    const bSort = new BrowserController();
    bSort.volumeValue = 'local';
    bSort.pathValue = '';
    bSort.sortByValue = 'name';
    bSort.sortDirValue = 'asc';
    bSort.perPageValue = 24;
    bSort.pageValue = 1;
    bSort.viewModeValue = 'list';
    bSort.typeFilterValue = 'all';
    bSort.searchQuery = '';
    bSort.selectedMap = new Map();
    bSort.hasContentAreaTarget = true;
    bSort.contentAreaTarget = createFakeEl('div');
    bSort.updatePagination = () => { };
    bSort.syncSelectionUi = () => { };
    bSort.renderListHeader = () => '';
    bSort.renderListItem = (item) => `<div data-item="${item.path}"></div>`;

    const mixedItems = [
        { kind: 'folder', path: 'zebra', name: 'zebra', size: 0, lastModified: 10 },
        { kind: 'file', path: 'alpha.jpg', name: 'alpha.jpg', extension: 'jpg', size: 100, lastModified: 30 },
        { kind: 'folder', path: 'beta', name: 'beta', size: 0, lastModified: 20 },
        { kind: 'file', path: 'middle.pdf', name: 'middle.pdf', extension: 'pdf', size: 50, lastModified: 40 },
    ];
    bSort.dirCache = new Map([['local::', mixedItems]]);

    bSort.capabilitiesValue = { foldersFirst: true };
    bSort.applyClientView();
    assert.deepEqual(bSort.renderedPaths, ['beta', 'zebra', 'alpha.jpg', 'middle.pdf'], 'foldersFirst=true keeps folders before files');

    bSort.capabilitiesValue = { foldersFirst: false };
    bSort.applyClientView();
    assert.deepEqual(bSort.renderedPaths, ['alpha.jpg', 'beta', 'middle.pdf', 'zebra'], 'foldersFirst=false sorts folders alongside files by name');

    // C. Browser t() prototype safety (toString / constructor / valueOf keys)
    const bI18n = new BrowserController();
    bI18n.i18nValue = { 'actions.save': 'Save %name%' };
    assert.equal(bI18n.t('toString'), 'toString');
    assert.equal(bI18n.t('constructor'), 'constructor');
    assert.equal(bI18n.t('valueOf'), 'valueOf');
    assert.equal(bI18n.t('__proto__'), '__proto__');
    assert.equal(bI18n.t('actions.save', { name: 'File' }), 'Save File');
    bI18n.i18nValue = null;
    assert.equal(bI18n.t('toString'), 'toString');

    // D. Image Editor disables Overwrite when capabilities.delete is false & keeps modal open on save error
    const bEd = new BrowserController();
    bEd.i18nValue = { 'modals.edit_image_title': 'Edit', 'ui.auto_placeholder': 'auto', 'errors.access_denied': 'Denied', 'errors.action_failed': 'Failed', 'messages.saved': 'Saved' };
    bEd.capabilitiesValue = { editImage: true, delete: false };
    bEd.imageEditUrlValue = '/_liveux-file-manager/image-edit';
    bEd.hasModalBackdropTarget = true;
    bEd.modalBackdropTarget = createFakeEl('div');
    bEd.modalTitleTarget = createFakeEl('h6');
    bEd.modalBodyTarget = createFakeEl('div');
    let lastEdStatus = null;
    bEd.showStatus = (msg, type) => { lastEdStatus = { msg, type }; };
    bEd.setLoading = () => { };
    bEd.invalidateClientCaches = () => { };
    bEd.fetchDirectory = async () => true;

    let copyClickHandler = null;
    const copyBtnEl = { ...createFakeEl('button'), dataset: { edSave: 'copy' }, disabled: false, addEventListener: (ev, fn) => { if (ev === 'click') copyClickHandler = fn; } };
    const overwriteBtnEl = { ...createFakeEl('button'), dataset: { edSave: 'overwrite' }, disabled: true, addEventListener: () => { } };
    bEd.modalBodyTarget.querySelector = (sel) => {
        if (sel === '[data-ed-save="overwrite"]') return overwriteBtnEl;
        if (sel === '[data-ed-save="copy"]') return copyBtnEl;
        return null;
    };
    bEd.modalBodyTarget.querySelectorAll = (sel) => (sel === '[data-ed-save]' ? [overwriteBtnEl, copyBtnEl] : []);

    let blobRunner = null;
    const fakeWorkCanvas = {
        ...createFakeEl('canvas'),
        width: 100,
        height: 80,
        getContext: () => ({ clearRect() { }, save() { }, translate() { }, rotate() { }, scale() { }, drawImage() { }, restore() { }, fillRect() { } }),
        toDataURL: () => 'data:image/webp;base64,',
        toBlob: (cb) => { blobRunner = cb; },
    };
    globalThis.document = {
        createElement: (tag) => {
            if (tag === 'canvas') {
                return { ...fakeWorkCanvas };
            }
            return createFakeEl(tag);
        },
    };
    globalThis.Image = class FakeImg {
        set src(v) {
            this._src = v;
            this.naturalWidth = 100;
            this.naturalHeight = 80;
            this.onload?.();
        }
    };
    await bEd.openImageEditorModal('photo.jpg', 'photo.jpg', '/uploads/photo.jpg');
    assert.match(
        bEd.modalBodyTarget.innerHTML,
        /data-ed-save="overwrite"\s+disabled/,
        'Overwrite button must be disabled in HTML when capabilities.delete is false',
    );
    assert.equal(overwriteBtnEl.disabled, true, 'syncFormatUi keeps overwriteBtn disabled when delete=false');

    // Trigger Save Copy with failing HTTP 422 response: modal MUST stay open and re-enable Save Copy
    const origFetch = globalThis.fetch;
    try {
        let closeModalCalls = 0;
        bEd.closeModal = () => { closeModalCalls += 1; };

        globalThis.fetch = async () => ({ ok: false, status: 422, json: async () => ({ ok: false, error: 'Quota exceeded' }) });
        copyClickHandler();
        assert.equal(copyBtnEl.disabled, true, 'Save Copy disabled while saving to prevent double-submit');
        await blobRunner(new Blob(['img'], { type: 'image/jpeg' }));
        assert.equal(closeModalCalls, 0, 'Modal MUST remain open when image-edit save fails');
        assert.deepEqual(lastEdStatus, { msg: 'Quota exceeded', type: 'danger' });
        assert.equal(copyBtnEl.disabled, false, 'Save Copy re-enabled after save failure');
        assert.equal(overwriteBtnEl.disabled, true, 'Overwrite remains disabled when delete=false after failure');

        // Trigger Save Copy with 200 OK response: modal closes now
        globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ ok: true, message: 'Saved OK' }) });
        copyClickHandler();
        await blobRunner(new Blob(['img'], { type: 'image/jpeg' }));
        assert.equal(closeModalCalls, 1, 'Modal closes after image-edit save succeeds');
    } finally {
        globalThis.fetch = origFetch;
    }
});

test('7. Pass-6 BCP-47 Intl safety: underscore/POSIX locales never throw RangeError in sort, date, inspector, share modal, or formatBytes', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const localesToTest = ['pt_BR', 'zh_Hans_CN', 'zh_CN', 'fr_FR', 'ar_SA', 'en_US.UTF-8', 'sr_RS@latin', 'invalid_$$$_locale'];

    for (const loc of localesToTest) {
        const b = new BrowserController();
        b.localeValue = loc;
        b.volumeValue = 'local';
        b.volumeLabelValue = 'Local';
        b.pathValue = '';
        b.perPageValue = 24;
        b.pageValue = 1;
        b.viewModeValue = 'grid';
        b.typeFilterValue = 'all';
        b.sortDirValue = 'asc';
        b.capabilitiesValue = { foldersFirst: true, share: true, download: true };
        b.i18nValue = {
            'units.b': 'o',
            'units.kb': 'Ko',
            'units.mb': 'Mo',
            'units.gb': 'Go',
            'modals.clone_default_name': 'copie-%name%',
            'modals.share_expires_at': 'Expires',
        };
        b.iconSetValue = { defaultFolderColor: '#2563eb', icons: {}, ui: {}, badges: {} };
        b.hasContentAreaTarget = true;
        b.contentAreaTarget = createFakeEl('div');
        b.hasInspectorTarget = true;
        b.inspectorTarget = createFakeEl('aside');
        b.inspectorModeValue = 'always';
        b.hasModalBackdropTarget = true;
        b.modalBackdropTarget = createFakeEl('div');
        b.modalTitleTarget = createFakeEl('h6');
        b.modalBodyTarget = createFakeEl('div');
        b.hasTreeTarget = true;
        const treeChildBox = createFakeEl('div');
        treeChildBox.dataset = { volumeTreeContainer: 'local' };
        b.treeTarget = {
            ...createFakeEl('div'),
            querySelectorAll: (sel) => (sel === '[data-volume-tree-container]' ? [treeChildBox] : []),
        };

        const items = [
            { kind: 'file', path: 'item-10.png', name: 'item-10.png', extension: 'png', size: 2097152, createdAt: 1730000000, lastModified: 1732000000, url: '/uploads/item-10.png' },
            { kind: 'file', path: 'item-2.png', name: 'item-2.png', extension: 'png', size: 1024, createdAt: 1730000000, lastModified: 1732000100, url: '/uploads/item-2.png' },
            { kind: 'file', path: 'doc-1.pdf', name: 'doc-1.pdf', extension: 'pdf', size: 512, createdAt: 1730000000, lastModified: 1732000200, url: '/uploads/doc-1.pdf' },
        ];
        b.dirCache = new Map([['local::', items]]);
        b.treeCache = new Map([['local', [
            { path: 'folder-10', name: 'folder-10', parent: '' },
            { path: 'folder-2', name: 'folder-2', parent: '' },
        ]]]);
        b.expandedFolders = new Set();
        b.selectedMap = new Map([['item-10.png', items[0]]]);

        // 1. Name sort & Type sort (with natural numeric name tie-breaker) never throw RangeError
        b.sortByValue = 'name';
        assert.doesNotThrow(() => b.applyClientView(), `applyClientView(name) threw for locale ${loc}`);
        assert.deepEqual(b.renderedPaths, ['doc-1.pdf', 'item-2.png', 'item-10.png'], `Natural numeric name sort failed for ${loc}`);

        b.sortByValue = 'type';
        assert.doesNotThrow(() => b.applyClientView(), `applyClientView(type) threw for locale ${loc}`);
        assert.deepEqual(b.renderedPaths, ['doc-1.pdf', 'item-2.png', 'item-10.png'], `Type sort with numeric name tie-breaker failed for ${loc}`);

        // 2. Sidebar tree & Move modal tree sort identically using getCollator()
        assert.doesNotThrow(() => b.renderSidebarTree(), `renderSidebarTree threw for ${loc}`);
        const idx2 = treeChildBox.innerHTML.indexOf('folder-2');
        const idx10 = treeChildBox.innerHTML.indexOf('folder-10');
        assert.ok(idx2 >= 0 && idx2 < idx10, `Sidebar tree must natural-sort folder-2 before folder-10 for ${loc}`);

        // 3. formatDate, formatDateTime, formatNumber, formatBytes, renderInspector & openShareLinkModal
        const formattedDate = b.formatDate(1732000000);
        assert.notEqual(formattedDate, '—');
        await b.renderInspector();
        assert.match(b.inspectorTarget.innerHTML, /item-10\.png/);

        let shareGenHandler = null;
        const shareGenBtn = { ...createFakeEl('button'), isConnected: true, addEventListener: (ev, fn) => { if (ev === 'click') shareGenHandler = fn; } };
        const shareExpiryEl = createFakeEl('div');
        b.modalBodyTarget.querySelector = (sel) => {
            if (sel === '[data-share-generate]') return shareGenBtn;
            if (sel === '[data-share-expiry]') return shareExpiryEl;
            return null;
        };
        b.callActionJson = async () => ({ ok: true, url: '/_liveux-file-manager/share?t=1', expiresAt: 1735000000 });
        await b.openShareLinkModal(items[0]);
        await shareGenHandler();
        assert.match(shareExpiryEl.textContent, /^Expires:\s+\S+/);

        // 4. Localized formatBytes & openCloneModal
        assert.match(b.formatBytes(500), /\s+o$/);
        assert.match(b.formatBytes(2048), /\s+Ko$/);
        assert.match(b.formatBytes(2097152), /\s+Mo$/);
        b.modalBodyTarget.querySelector = () => null;
        await b.openCloneModal('doc-1.pdf', 'doc-1.pdf');
        assert.match(b.modalBodyTarget.innerHTML, /value="copie-doc-1\.pdf"/);
    }

    const bCanon = new BrowserController();
    assert.equal(bCanon.bcp47Locale('pt_BR'), 'pt-BR');
    assert.equal(bCanon.bcp47Locale('zh_Hans_CN'), 'zh-Hans-CN');
    assert.equal(bCanon.bcp47Locale('en_US.UTF-8'), 'en-US');
    assert.equal(bCanon.bcp47Locale('invalid_$$$'), undefined);
});

test('8. Pass-6 IME composition guards, 1-char CJK recursive search, NFC + Turkish İ/I/ı search folding, global tag commas & surrogate-safe badges', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');

    // A. IME isComposing / keyCode === 229 on Escape and Enter NEVER closes modals or clears selections
    const bIme = new BrowserController();
    bIme.isFileManagerActive = () => true;
    bIme.keyboardShortcutsValue = true;
    bIme.hasModalBackdropTarget = true;
    bIme.modalBackdropTarget = createFakeEl('div');
    bIme.modalBackdropTarget.classList.add('is-open');
    bIme.selectedMap = new Map([['kanji.png', { kind: 'file', path: 'kanji.png', name: 'kanji.png' }]]);

    for (const imeEvt of [
        { key: 'Escape', isComposing: true },
        { key: 'Escape', isComposing: false, keyCode: 229 },
        { key: 'Enter', isComposing: true },
        { key: 'Enter', isComposing: false, keyCode: 229 },
    ]) {
        let prevented = false;
        bIme.onKeydown({ ...imeEvt, preventDefault: () => { prevented = true; } });
        assert.equal(prevented, false);
        assert.equal(bIme.modalBackdropTarget.classList.contains('is-open'), true, 'IME candidate Escape/Enter must NOT close open modal');
        assert.equal(bIme.selectedMap.size, 1, 'IME candidate Escape/Enter must NOT clear selection');
    }

    // Even when modal is closed, IME Escape must NOT clear selection
    bIme.modalBackdropTarget.classList.remove('is-open');
    bIme.onKeydown({ key: 'Escape', isComposing: true, preventDefault: () => { } });
    bIme.onKeydown({ key: 'Escape', keyCode: 229, preventDefault: () => { } });
    assert.equal(bIme.selectedMap.size, 1, 'IME Escape outside modal must still preserve selection');

    // Picker dropzone keydown ignores IME composition
    const pIme = new PickerController();
    let pickerOpened = 0;
    pIme.open = () => { pickerOpened += 1; };
    const dz = {};
    pIme.onDropzoneKeydown({ key: 'Enter', isComposing: true, target: dz, currentTarget: dz, preventDefault: () => { } });
    pIme.onDropzoneKeydown({ key: 'Enter', keyCode: 229, target: dz, currentTarget: dz, preventDefault: () => { } });
    assert.equal(pickerOpened, 0, 'Picker dropzone must ignore IME Enter');

    // B. 1-character CJK recursive search readiness + deferred recursive fetch during IME composition
    assert.equal(bIme.isRecursiveQueryReady('猫'), true);
    assert.equal(bIme.isRecursiveQueryReady('車'), true);
    assert.equal(bIme.isRecursiveQueryReady('집'), true);
    assert.equal(bIme.isRecursiveQueryReady('#猫'), true);
    assert.equal(bIme.isRecursiveQueryReady('＃猫'), true);
    assert.equal(bIme.isRecursiveQueryReady('a'), false);
    assert.equal(bIme.isRecursiveQueryReady('#a'), false);
    assert.equal(bIme.isRecursiveQueryReady('ab'), true);

    const bRec = new BrowserController();
    bRec.recursiveSearch = true;
    bRec.trashMode = false;
    bRec.applyClientView = () => { };
    let recursiveFetchCalls = 0;
    bRec.fetchRecursiveSearch = async () => { recursiveFetchCalls += 1; };

    await bRec.onSearchInput({ isComposing: true, currentTarget: { value: '猫' } });
    assert.equal(Boolean(bRec.recursiveTimer), false, 'Must not schedule recursive search while IME isComposing=true');
    assert.equal(recursiveFetchCalls, 0);

    await bRec.onSearchInput({ isComposing: false, currentTarget: { value: '猫' } });
    assert.notEqual(bRec.recursiveTimer, null, 'compositionend schedules recursive search for 1-char CJK query');
    clearTimeout(bRec.recursiveTimer);

    // C. NFD/NFC + Turkish İ/I/ı search folding across foldSearch, itemMatchesSearch & renderSidebarTree
    assert.equal(bRec.foldSearch('Cafe\u0301'), bRec.foldSearch('café'));
    assert.equal(bRec.foldSearch('か\u3099'), bRec.foldSearch('が'));
    assert.equal(bRec.foldSearch('İletişim'), bRec.foldSearch('iletişim'));
    assert.equal(bRec.foldSearch('IMG_001'), bRec.foldSearch('img_001'));
    assert.equal(bRec.foldSearch('Işık'), bRec.foldSearch('ışık'));
    assert.equal(bRec.foldSearch('＃猫'), '#猫');

    const cafeItem = { kind: 'file', name: 'Cafe\u0301-menu.pdf', meta: { tags: ['İletişim', 'がぞう'], alt: 'Işık Raporu' } };
    assert.equal(bRec.itemMatchesSearch(cafeItem, 'café'), true);
    assert.equal(bRec.itemMatchesSearch(cafeItem, 'iletişim'), true);
    assert.equal(bRec.itemMatchesSearch(cafeItem, '#iletişim'), true);
    assert.equal(bRec.itemMatchesSearch(cafeItem, '＃か\u3099ぞう'), true);
    assert.equal(bRec.itemMatchesSearch(cafeItem, 'ışık'), true);

    // D. Global tag commas (, ， 、 ،) in openFileMetadataModal & surrogate-safe extension badges
    const bMeta = new BrowserController();
    bMeta.i18nValue = { 'modals.file_meta_title': 'Meta' };
    bMeta.capabilitiesValue = { editMetadata: true };
    bMeta.dirCache = new Map();
    bMeta.hasModalBackdropTarget = true;
    bMeta.modalBackdropTarget = createFakeEl('div');
    bMeta.modalTitleTarget = createFakeEl('h6');
    let formSubmitHandler = null;
    const fakeMetaForm = {
        ...createFakeEl('form'),
        addEventListener: (ev, fn) => { if (ev === 'submit') formSubmitHandler = fn; },
    };
    bMeta.modalBodyTarget = {
        ...createFakeEl('div'),
        querySelector: (sel) => (sel === '[data-fm-file-meta-form]' ? fakeMetaForm : null),
    };
    const origFormData = globalThis.FormData;
    try {
        globalThis.FormData = class FakeFD {
            get(k) {
                return k === 'tags' ? 'design, 设计，デザイン、تصميم' : '';
            }
        };
        let savedMetaPayload = null;
        bMeta.callAction = async (_act, payload) => { savedMetaPayload = payload; return false; };
        await bMeta.openFileMetadataModal({ kind: 'file', path: 'poster.png', name: 'poster.png', isImage: false });
        await formSubmitHandler({ preventDefault() { } });
        assert.deepEqual(savedMetaPayload.tags, ['design', '设计', 'デザイン', 'تصميم']);
    } finally {
        globalThis.FormData = origFormData;
    }

    // Surrogate-safe emoji extension slicing (never emits lone surrogates \uD800-\uDFFF)
    const emojiBadge = bMeta.renderFileTypeSvg('🎨🖼️📷🎬🎵🚀');
    assert.equal(/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/.test(emojiBadge), false, 'Browser badge must not split surrogate pairs');
    const pBadge = new PickerController();
    pBadge.fileLabelValue = 'DOSYA';
    assert.equal(pBadge.extractExtension('README'), 'DOSYA');
    const extEmoji = pBadge.extractExtension('archive.🎨🖼️📷🎬🎵🚀');
    const emojiGraphemes = typeof Intl?.Segmenter === 'function'
        ? Array.from(new Intl.Segmenter(undefined, { granularity: 'grapheme' }).segment(extEmoji), (s) => s.segment)
        : Array.from(extEmoji);
    assert.equal(emojiGraphemes.length, 5);
    assert.equal(extEmoji.includes('🖼️'), true, 'Picker badge must preserve VS16 emoji grapheme cluster');
    assert.equal(/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/.test(extEmoji), false, 'Picker badge must not split surrogate pairs');
});

test('9. Pass-6 RTL detection, Dialog lang/dir sync, RTL sidebar resize drag math, and RTL grid ArrowLeft/ArrowRight inversion', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');

    const b = new BrowserController();
    b.element = createFakeEl('div');

    for (const rtlLoc of ['ar', 'ar_SA', 'he', 'fa', 'ckb', 'pa_Arab', 'ur_PK']) {
        b.localeValue = rtlLoc;
        b.syncLocaleAttributes();
        assert.equal(b.isRtl(), true, `${rtlLoc} must resolve as RTL`);
        assert.equal(b.element.dir, 'rtl', `element.dir must be rtl for ${rtlLoc}`);
    }
    for (const ltrLoc of ['uz_Latn', 'en_US', 'zh_CN', 'zh_Hans_CN', 'fr_FR', 'pa_Guru']) {
        b.localeValue = ltrLoc;
        b.syncLocaleAttributes();
        assert.equal(b.isRtl(), false, `${ltrLoc} must resolve as LTR even after previous RTL state`);
        assert.equal(b.element.dir, 'ltr', `element.dir must switch back to ltr for ${ltrLoc}`);
    }

    // DialogController sets dialogTarget.dir and dialogTarget.lang on open()
    const dlg = new DialogController();
    dlg.element = createFakeEl('div');
    dlg.dialogTarget = createFakeEl('dialog');
    dlg.bodyTarget = createFakeEl('div');
    dlg.frameUrlValue = 'invalid-for-early-stop';
    globalThis.window = { addEventListener() { }, removeEventListener() { } };
    globalThis.document = { createElement: (t) => createFakeEl(t), documentElement: { dir: 'ltr', lang: 'en' } };
    dlg.connect();

    await dlg.open({ locale: 'ar_SA', mode: 'offcanvas', position: 'end' });
    assert.equal(dlg.dialogTarget.dir, 'rtl');
    assert.equal(dlg.dialogTarget.lang, 'ar-SA');

    await dlg.open({ locale: 'pt_BR', mode: 'offcanvas', position: 'end' });
    assert.equal(dlg.dialogTarget.dir, 'ltr');
    assert.equal(dlg.dialogTarget.lang, 'pt-BR');

    // RTL sidebar resize: dragging left (clientX < startX) increases sidebar width in RTL
    const bDrag = new BrowserController();
    bDrag.localeValue = 'ar';
    bDrag.hasSidebarTarget = true;
    bDrag.sidebarTarget = {
        ...createFakeEl('aside'),
        style: { width: '200px' },
        getBoundingClientRect: () => ({ width: 200 }),
    };
    let moveListener = null;
    let upListener = null;
    globalThis.document = {
        body: { style: {} },
        addEventListener: (ev, fn) => {
            if (ev === 'mousemove') moveListener = fn;
            if (ev === 'mouseup') upListener = fn;
        },
        removeEventListener: () => { },
    };
    globalThis.window = { addEventListener() { }, removeEventListener() { } };
    await bDrag.loadDragDropModule();
    bDrag.startSidebarResize({ preventDefault() { }, currentTarget: createFakeEl('div'), clientX: 500 });
    moveListener({ clientX: 440 }); // Dragged 60px to the left in RTL -> +60px wider!
    assert.equal(bDrag.sidebarTarget.style.width, '260px');
    upListener();

    // RTL grid ArrowLeft / ArrowRight inversion (while List view stays un-inverted)
    const bArrow = new BrowserController();
    bArrow.localeValue = 'ar';
    bArrow.trashMode = false;
    bArrow.viewModeValue = 'grid';
    bArrow.volumeValue = 'local';
    bArrow.renderedPaths = ['a.jpg', 'b.jpg', 'c.jpg'];
    bArrow.dirCache = new Map([['local::', bArrow.renderedPaths.map((p) => ({ kind: 'file', path: p, name: p }))]]);
    bArrow.selectedMap = new Map([['a.jpg', { kind: 'file', path: 'a.jpg', name: 'a.jpg' }]]);
    bArrow.lastSelectedPath = 'a.jpg';
    bArrow.syncSelectionUi = () => { };

    await bArrow.navigateSelectionByArrow('ArrowLeft');
    assert.equal(bArrow.lastSelectedPath, 'b.jpg', 'In RTL grid, ArrowLeft advances to next item (+1)');
    await bArrow.navigateSelectionByArrow('ArrowRight');
    assert.equal(bArrow.lastSelectedPath, 'a.jpg', 'In RTL grid, ArrowRight moves to previous item (-1)');

    bArrow.viewModeValue = 'list';
    await bArrow.navigateSelectionByArrow('ArrowRight');
    assert.equal(bArrow.lastSelectedPath, 'b.jpg', 'In RTL list view, ArrowRight stays standard (+1)');
});

test('10. Pass-6 Picker private return_type=path thumbUrl preview, SVG CSS comment-in-string sanitizer, Folder drop truncation/error toast & ImageEditor stale modal guard', async () => {
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');

    // A. Picker return_type: 'path' on private volume (previewUrlPrefix: '', thumbUrl: '/_liveux-file-manager/thumb')
    const pPriv = new PickerController();
    pPriv.profileValue = 'vault';
    pPriv.volumeValue = 'private_docs';
    pPriv.previewUrlPrefixValue = '';
    pPriv.thumbUrlValue = '/_liveux-file-manager/thumb';

    assert.equal(
        pPriv.previewSrc('contracts/2026/scan + 1.png'),
        '/_liveux-file-manager/thumb?profile=vault&volume=private_docs&path=contracts%2F2026%2Fscan%20%2B%201.png',
        'Private volume relative path must resolve via thumbUrl instead of 404 /contracts/...',
    );

    // Public volume relative paths prefer thumbUrl when configured and fall back to previewUrlPrefix when absent
    pPriv.previewUrlPrefixValue = '/uploads/vault';
    assert.equal(
        pPriv.previewSrc('icons/brand.svg'),
        '/_liveux-file-manager/thumb?profile=vault&volume=private_docs&path=icons%2Fbrand.svg',
    );
    assert.equal(
        pPriv.previewSrc('photos/hero.webp'),
        '/_liveux-file-manager/thumb?profile=vault&volume=private_docs&path=photos%2Fhero.webp',
    );
    pPriv.thumbUrlValue = '';
    assert.equal(
        pPriv.previewSrc('photos/hero.webp'),
        '/uploads/vault/photos/hero.webp',
    );

    // B. Inline SVG CSS comment-in-string bypass & unclosed comment detection
    const bCss = new BrowserController();
    assert.equal(
        bCss.hasUnsafeSvgCss('a { content: "/*"; } @import "https://evil.example/steal.css"; b { content: "*/"; }'),
        true,
        'CSS comment delimiters inside string literals must NOT mask @import!',
    );
    assert.equal(
        bCss.hasUnsafeSvgCss('a { fill: #2563eb; } /* unclosed comment @import "x"'),
        true,
        'Unclosed /* comment must be rejected',
    );
    assert.equal(
        bCss.hasUnsafeSvgCss('/* normal comment */ .icon { fill: currentColor; stroke-width: 1.5; }'),
        false,
        'Clean SVG CSS with closed comments is allowed',
    );

    // C. Folder drop passes { silent: true }, shows error summary on failed folder, and warns on > MAX_SCAN_FILES truncation
    const bDrop = new BrowserController();
    bDrop.volumeValue = 'local';
    bDrop.capabilitiesValue = { upload: true, createFolder: true };
    bDrop.i18nValue = { 'errors.folder_drop_truncated': 'Truncated at %max% files' };
    const callOptionsSeen = [];
    const statusHistory = [];
    bDrop.showStatus = (msg, type) => { statusHistory.push({ msg, type }); };
    bDrop.enqueueFiles = () => { };
    bDrop.callActionJson = async (_act, _payload, opts) => {
        callOptionsSeen.push(opts);
        return { ok: true, path: 'big-dir' };
    };

    const manyEntries = Array.from({ length: 505 }, (_, idx) => ({
        isDirectory: false,
        isFile: true,
        name: `img_${idx}.jpg`,
        file: (cb) => cb({ name: `img_${idx}.jpg`, size: 10, type: 'image/jpeg' }),
    }));
    const bigDrop = {
        items: [{
            webkitGetAsEntry: () => ({
                isDirectory: true,
                isFile: false,
                name: 'big-dir',
                createReader: () => {
                    let done = false;
                    return {
                        readEntries: (cb) => {
                            if (done) { cb([]); return; }
                            done = true;
                            cb(manyEntries);
                        },
                    };
                },
            }),
        }],
    };
    await bDrop.handleDataTransferDrop(bigDrop, '');
    assert.deepEqual(callOptionsSeen, [{ silent: true, returnError: true }], 'createFolder inside folder drop loop must pass { silent: true, returnError: true }');
    assert.deepEqual(statusHistory, [{ msg: 'Truncated at 500 files', type: 'warning' }]);

    // D. openImageEditorModal guard does NOT close a different modal that replaced modalBodyTarget during async save
    const bEdGuard = new BrowserController();
    bEdGuard.i18nValue = { 'modals.edit_image_title': 'Edit', 'ui.auto_placeholder': 'auto', 'messages.saved': 'Saved' };
    bEdGuard.capabilitiesValue = { editImage: true, delete: true };
    bEdGuard.imageEditUrlValue = '/_liveux-file-manager/image-edit';
    bEdGuard.hasModalBackdropTarget = true;
    bEdGuard.modalBackdropTarget = createFakeEl('div');
    bEdGuard.modalTitleTarget = createFakeEl('h6');
    bEdGuard.hasModalBodyTarget = true;
    bEdGuard.modalBodyTarget = createFakeEl('div');
    bEdGuard.showStatus = () => { };
    bEdGuard.setLoading = () => { };
    bEdGuard.invalidateClientCaches = () => { };
    bEdGuard.fetchDirectory = async () => true;

    const editorCanvas = createFakeEl('canvas');
    let saveClick = null;
    const saveBtn = { ...createFakeEl('button'), dataset: { edSave: 'copy' }, disabled: false, addEventListener: (ev, fn) => { if (ev === 'click') saveClick = fn; } };
    let canvasStillMounted = false;
    bEdGuard.modalBodyTarget.contains = (node) => node === editorCanvas && canvasStillMounted;
    bEdGuard.modalBodyTarget.querySelector = (sel) => {
        if (sel === '[data-editor-canvas]') return editorCanvas;
        if (sel === '[data-ed-save="copy"]') return saveBtn;
        return null;
    };
    bEdGuard.modalBodyTarget.querySelectorAll = (sel) => (sel === '[data-ed-save]' ? [saveBtn] : []);

    let runBlob = null;
    globalThis.document = {
        createElement: (tag) => (tag === 'canvas'
            ? {
                ...createFakeEl('canvas'),
                width: 50,
                height: 50,
                getContext: () => ({ clearRect() { }, save() { }, translate() { }, rotate() { }, scale() { }, drawImage() { }, restore() { }, fillRect() { } }),
                toDataURL: () => 'data:image/webp;base64,',
                toBlob: (cb) => { runBlob = cb; },
            }
            : createFakeEl(tag)),
    };
    globalThis.Image = class FakeImg {
        set src(v) {
            this._src = v;
            this.naturalWidth = 100;
            this.naturalHeight = 80;
            this.onload?.();
        }
    };
    await bEdGuard.openImageEditorModal('pic.jpg', 'pic.jpg', '/uploads/pic.jpg');

    const prevFetch = globalThis.fetch;
    try {
        let closeCalls = 0;
        bEdGuard.closeModal = () => { closeCalls += 1; };
        globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ ok: true }) });
        // Simulate another modal replacing modalBodyTarget while save was in flight (contains(canvas) === false)
        canvasStillMounted = false;
        await saveClick();
        await runBlob(new Blob(['x'], { type: 'image/jpeg' }));
        assert.equal(closeCalls, 0, 'Must NOT close modal if another modal replaced the Image Editor canvas');
    } finally {
        globalThis.fetch = prevFetch;
    }
});

test('11. Pass-7 regressions: W3C CSS url(#x?a=/*) desync defense, URL userinfo rejection, localized item/quota/trash formatting, RTL trash arrow, and Greek sigma + IME tree search', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const tinyMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tinymce_adapter.js')).href);
    const tipMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);

    // 1. G-01: W3C CSS unquoted url(#x?a=/*) comment-lexer desynchronization defense
    const bCss = new BrowserController();
    assert.equal(
        bCss.hasUnsafeSvgCss('rect { filter: url(#x?a=/*); } @import "https://evil.example/xss.css"; c { filter: url(#y?b=*/); }'),
        true,
        'Unquoted url(#x?a=/*) comment desync smuggling @import must be rejected',
    );
    assert.equal(
        bCss.hasUnsafeSvgCss('.shape { fill: url(#grad-1); clip-path: url("#clip_2"); mask: url(\'#mask:3\'); }'),
        false,
        'Strict local SVG fragment ID url(#grad-1) must be allowed',
    );
    assert.equal(
        bCss.hasUnsafeSvgCss('.shape { fill: url(https://evil.example/track.svg#id); }'),
        true,
        'External URL in url(...) must be rejected',
    );

    // 2. G-09: Embedded credentials in https://user:pass@host/ rejected across Browser, Picker, and WYSIWYG adapters
    const credUrl = 'https://user:pass@cdn.example.com/a.jpg';
    const userOnlyUrl = 'https://user@cdn.example.com/a.jpg';
    const cleanUrl = 'https://cdn.example.com/a.jpg';
    const pUrl = new PickerController();

    assert.equal(bCss.isSafeHttpOrPathUrl(credUrl), false);
    assert.equal(bCss.isSafeUrl(credUrl), false);
    assert.equal(bCss.isSafeUrl(userOnlyUrl), false);
    assert.equal(bCss.isSafeUrl(cleanUrl), true);
    assert.equal(pUrl.isSafeUrl(credUrl), false);
    assert.equal(pUrl.isSafeUrl(userOnlyUrl), false);
    assert.equal(pUrl.isSafeUrl(cleanUrl), true);

    globalThis.window = {
        LiveUXFileManager: {
            open: async () => [{ url: credUrl, path: 'a.jpg', name: 'a.jpg', isImage: true }],
        },
    };
    let ckCalled = false;
    await ckMod.openFileManagerForCKEditor5({
        model: { change: () => { } },
        commands: { get: () => true },
        execute: () => { ckCalled = true; },
    });
    assert.equal(ckCalled, false, 'CKEditor 5 adapter must reject URL with embedded credentials');

    let tinyCalled = false;
    await tinyMod.createTinyMceFilePicker()(() => { tinyCalled = true; }, '', { filetype: 'image' });
    assert.equal(tinyCalled, false, 'TinyMCE adapter must reject URL with embedded credentials');

    let tipCalled = false;
    await tipMod.insertFromFileManager({
        chain: () => ({
            focus() { return this; },
            setImage() { tipCalled = true; return this; },
            insertContent() { tipCalled = true; return this; },
            run() { },
        }),
    });
    assert.equal(tipCalled, false, 'Tiptap adapter must reject URL with embedded credentials');

    // 3. U-05 & U-07: Localized formatBytes for file items & quota in fr_FR (Mo / Ko) + RTL trash arrow & deletedAtTs
    const bLoc = new BrowserController();
    bLoc.localeValue = 'fr_FR';
    bLoc.i18nValue = {
        'units.b': 'o',
        'units.kb': 'Ko',
        'units.mb': 'Mo',
        'units.gb': 'Go',
        'trash.title': 'Corbeille',
        'trash.back': 'Retour',
        'quota.used': 'Utilisé',
        'quota.remaining': 'Restant',
    };
    bLoc.capabilitiesValue = { showQuota: true };
    bLoc.hasQuotaTextTarget = true;
    bLoc.quotaTextTarget = createFakeEl('span');

    const fileItem = {
        kind: 'file',
        path: 'brochure.pdf',
        name: 'brochure.pdf',
        extension: 'pdf',
        size: 2097152,
        sizeFormatted: '2.00 MB',
        url: '/uploads/brochure.pdf',
    };
    assert.match(bLoc.renderGridItem(fileItem), /Mo/, 'Grid card must format numeric item.size using localized unit Mo');
    assert.match(bLoc.renderListItem(fileItem), /Mo/, 'List row must format numeric item.size using localized unit Mo');

    bLoc.renderQuota({
        enabled: true,
        percent: 25,
        usedBytes: 2097152,
        usedFormatted: '2.00 MB',
        maxBytes: 10485760,
        maxFormatted: '10.00 MB',
    });
    assert.match(bLoc.quotaTextTarget.textContent, /Mo.*\/.*Mo/, 'Quota bar must use localized formatBytes for numeric byte counts');

    const secMod = await import(pathToFileURL(path.join(assetsDir, 'js/secondary_modals_module.js')).href);
    const quotaModalHtml = secMod.renderQuotaDetailsHtml(bLoc, {
        summary: { enabled: true, percent: 25, usedBytes: 2097152, maxBytes: 10485760, remainingBytes: 8388608 },
        counts: { files: 1, folders: 1, trashBytes: 1024, trashFiles: 1, trashPercent: 1 },
        categories: [{ key: 'doc', bytes: 2097152, count: 1, percent: 25 }],
        topFolders: [{ path: 'docs', bytes: 2097152, fileCount: 1 }],
        largestFiles: [{ name: 'brochure.pdf', path: 'docs/brochure.pdf', folder: 'docs', bytes: 2097152 }],
    });
    assert.match(quotaModalHtml, /Mo/);
    assert.match(quotaModalHtml, /Ko/);

    const bRtl = new BrowserController();
    bRtl.element = createFakeEl('div');
    bRtl.localeValue = 'ar_SA';
    bRtl.i18nValue = { 'trash.title': 'سلة المحذوفات', 'trash.back': 'رجوع' };
    bRtl.syncLocaleAttributes();
    bRtl.hasContentAreaTarget = true;
    bRtl.contentAreaTarget = createFakeEl('div');
    await bRtl.renderTrash([{ id: 't1', name: 'old.png', originalPath: 'img/old.png', isFolder: false, deletedAt: '2026-11-24 12:00', deletedAtTs: 1732000000 }]);
    assert.match(bRtl.contentAreaTarget.innerHTML, /→\s*رجوع/, 'RTL Trash Back button must use right-pointing arrow →');
    assert.equal(bRtl.contentAreaTarget.innerHTML.includes('2026-11-24 12:00'), false, 'renderTrash must format numeric deletedAtTs with locale formatDate instead of raw ISO string');

    // 4. U-06: Greek final sigma (ς -> σ) folding & onTreeSearchInput IME composition guard
    assert.equal(bLoc.foldSearch('Ὀδυσσεύς'), bLoc.foldSearch('ὀδυσσεύσ'));
    let treeRenderCalls = 0;
    bLoc.renderSidebarTree = () => { treeRenderCalls += 1; };
    bLoc.treeSearchQuery = 'initial';
    bLoc.onTreeSearchInput({ isComposing: true, currentTarget: { value: 'かん' } });
    assert.equal(bLoc.treeSearchQuery, 'initial', 'onTreeSearchInput must ignore IME isComposing=true events');
    assert.equal(treeRenderCalls, 0);
    bLoc.onTreeSearchInput({ isComposing: false, currentTarget: { value: '漢字' } });
    assert.equal(bLoc.treeSearchQuery, '漢字');
    assert.equal(treeRenderCalls, 1);
});

test('12. Pass-8 regressions: hasUnsafeSvgCss escape/comment smuggling, sanitizeInlineSvg presentation/href/xml:base scrub, TEXT_PREVIEW_EXTENSIONS, imageDimsCache, C1/BiDi/CJK path checks, and RTL Lightbox keys', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const tinyMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tinymce_adapter.js')).href);
    const tipMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);

    // 1. T-01: hasUnsafeSvgCss blocking escaped comment opener + split @import and backslash-newline continuation in url()
    const b = new BrowserController();
    assert.equal(
        b.hasUnsafeSvgCss('@unknown \\/*; @im/**/port "https://evil.example/xss.css";'),
        true,
        'Escaped \\/* followed by @im/**/port must be blocked',
    );
    assert.equal(
        b.hasUnsafeSvgCss('fill: u\\\nrl(https://evil.example/a)'),
        true,
        'CSS backslash-newline continuation inside url(...) must be blocked',
    );
    assert.equal(
        b.hasUnsafeSvgCss('fill: u\\\r\nrl(https://evil.example/a)'),
        true,
        'CSS backslash-CRLF continuation inside url(...) must be blocked',
    );

    // 2. T-01: sanitizeInlineSvg stripping xml:base, unsafe fill="url(https://evil.example/x)", and non-ID href="#javascript:alert(1)"
    const prevDOMParser = globalThis.DOMParser;
    const prevXMLSerializer = globalThis.XMLSerializer;
    try {
        const makeAttr = (name, value) => ({
            name,
            localName: name.includes(':') ? name.split(':').pop() : name,
            value,
        });
        const makeSvgEl = (tag, initialAttrs) => {
            const attrMap = new Map(initialAttrs.map((a) => [a.name, a]));
            return {
                nodeType: 1,
                localName: tag,
                namespaceURI: 'http://www.w3.org/2000/svg',
                get attributes() { return Array.from(attrMap.values()); },
                setAttribute(k, v) { attrMap.set(k, makeAttr(k, String(v))); },
                getAttribute(k) { return attrMap.get(k)?.value ?? null; },
                removeAttribute(k) { attrMap.delete(k); },
                remove() { },
            };
        };

        const childUse = makeSvgEl('path', [
            makeAttr('xml:base', 'https://evil.example/'),
            makeAttr('fill', 'url(https://evil.example/x)'),
            makeAttr('filter', 'url(#safe-filter)'),
            makeAttr('href', '#javascript:alert(1)'),
            makeAttr('xlink:href', '#valid_icon-1'),
        ]);
        const rootSvg = makeSvgEl('svg', [
            makeAttr('xml:base', 'https://evil.example/root'),
            makeAttr('stroke', 'u\\\nrl(https://evil.example/s)'),
        ]);
        rootSvg.querySelectorAll = () => [childUse];

        globalThis.DOMParser = class FakeDOMParser {
            parseFromString() {
                return {
                    documentElement: rootSvg,
                    querySelector: () => null,
                    createTreeWalker: () => ({ nextNode: () => null }),
                };
            }
        };
        globalThis.XMLSerializer = class FakeXMLSerializer {
            serializeToString() {
                const dump = (el) => el.attributes.map((a) => `${a.name}="${a.value}"`).join(' ');
                return `<svg ${dump(rootSvg)}><path ${dump(childUse)}/></svg>`;
            }
        };

        const sanitized = b.sanitizeInlineSvg('<svg></svg>', 32);
        assert.equal(sanitized.includes('xml:base'), false, 'xml:base must be stripped');
        assert.equal(sanitized.includes('evil.example'), false, 'External url(...) in fill/stroke must be stripped');
        assert.equal(sanitized.includes('javascript:alert'), false, 'Non-ID href="#javascript:alert(1)" must be stripped');
        assert.equal(sanitized.includes('filter="url(#safe-filter)"'), true, 'Safe local fragment ID url(#safe-filter) must be kept');
        assert.equal(sanitized.includes('xlink:href="#valid_icon-1"'), true, 'Valid local fragment ID #valid_icon-1 must be kept');
    } finally {
        globalThis.DOMParser = prevDOMParser;
        globalThis.XMLSerializer = prevXMLSerializer;
    }

    // 3. T-07: TEXT_PREVIEW_EXTENSIONS excludes xml, js, mjs while keeping txt, md, json, yaml, css, sql
    b.previewTextUrlValue = '/_liveux-file-manager/api/preview-text';
    for (const blockedExt of ['xml', 'js', 'mjs']) {
        assert.equal(
            b.getPreviewKind({ kind: 'file', name: `file.${blockedExt}`, extension: blockedExt, isImage: false }),
            null,
            `TEXT_PREVIEW_EXTENSIONS must exclude .${blockedExt}`,
        );
    }
    for (const allowedExt of ['txt', 'md', 'json', 'yaml', 'css', 'sql']) {
        assert.equal(
            b.getPreviewKind({ kind: 'file', name: `file.${allowedExt}`, extension: allowedExt, isImage: false }),
            'text',
            `TEXT_PREVIEW_EXTENSIONS must still allow .${allowedExt}`,
        );
    }

    // 4. P8-12: renderInspector caches image dimensions in imageDimsCache without re-fetching on repeat selection
    const prevImage = globalThis.Image;
    try {
        let imageConstructCount = 0;
        let lastCreatedProbe = null;
        globalThis.Image = class ProbeImage {
            constructor() {
                imageConstructCount += 1;
                this.naturalWidth = 1920;
                this.naturalHeight = 1080;
                this.onload = null;
                this.onerror = null;
                lastCreatedProbe = this;
            }
            set src(v) {
                this._src = v;
                if (v && typeof this.onload === 'function') {
                    this.onload();
                }
            }
        };

        const bInsp = new BrowserController();
        bInsp.volumeValue = 'local';
        bInsp.pathValue = '';
        bInsp.inspectorModeValue = 'always';
        bInsp.capabilitiesValue = {};
        bInsp.i18nValue = {};
        bInsp.hasInspectorTarget = true;
        const dimsEl = createFakeEl('span');
        bInsp.inspectorTarget = {
            ...createFakeEl('aside'),
            querySelector: (sel) => (sel === '[data-insp-dims]' ? dimsEl : null),
            querySelectorAll: () => [],
        };
        const imgItem = {
            kind: 'file',
            path: 'hero.webp',
            name: 'hero.webp',
            extension: 'webp',
            isImage: true,
            size: 4096,
            lastModified: 1732000000,
            url: '/uploads/hero.webp',
            thumbUrl: '/uploads/hero.webp',
        };
        bInsp.dirCache = new Map([['local::', [imgItem]]]);
        bInsp.selectedMap = new Map([['hero.webp', imgItem]]);

        await bInsp.renderInspector();
        await new Promise((r) => setTimeout(r, 220));
        const expectedDims = `${bInsp.formatNumber(1920)} × ${bInsp.formatNumber(1080)} px`;
        assert.equal(imageConstructCount, 1, 'First selection probes image dimensions once');
        assert.equal(dimsEl.textContent, expectedDims);
        assert.equal(bInsp.imageDimsCache.get('::local::hero.webp::1732000000::4096'), expectedDims);

        dimsEl.textContent = '…';
        await bInsp.renderInspector();
        assert.equal(imageConstructCount, 1, 'Repeat selection of same image must read from imageDimsCache without creating new Image()');
        assert.equal(dimsEl.textContent, expectedDims);
        assert.ok(lastCreatedProbe !== null);
    } finally {
        globalThis.Image = prevImage;
    }

    // 5. P8-13: isSafeUrl / isSafeRelativePath blocking C1/BiDi/zero-width controls and CJK dot traversal
    const p = new PickerController();
    p.previewUrlPrefixValue = '/uploads';
    const d = new DialogController();

    for (const badControlUrl of [
        '/uploads/a\u0085b.jpg', // C1 control NEL
        '/uploads/a\u200Bb.jpg', // Zero-width space
        '/uploads/a\u202Eb.jpg', // RLO BiDi override
        '/uploads/a\u2028b.jpg', // Line separator
        '/uploads/a\u2066b.jpg', // LRI BiDi isolate
        '/uploads/a\uFEFFb.jpg', // BOM
        '/uploads/a\u061Cb.jpg', // Arabic letter mark
    ]) {
        assert.equal(b.isSafeUrl(badControlUrl), false, `Browser isSafeUrl must block ${JSON.stringify(badControlUrl)}`);
        assert.equal(p.isSafeUrl(badControlUrl), false, `Picker isSafeUrl must block ${JSON.stringify(badControlUrl)}`);
        assert.equal(d.isSafeSameOriginPath(badControlUrl), false, `Dialog isSafeSameOriginPath must block ${JSON.stringify(badControlUrl)}`);
    }

    assert.equal(p.isSafeRelativePath('。\u{3002}/a.jpg'), false, 'CJK ideographic fullstop traversal 。。/a.jpg must be blocked');
    assert.equal(p.isSafeRelativePath('.\uFF0E/a.jpg'), false, 'Fullwidth fullstop traversal .．/a.jpg must be blocked');
    assert.equal(p.isSafeRelativePath('.trash/a.jpg'), false, '.trash/a.jpg must be blocked');
    assert.equal(p.isSafeRelativePath('sub/.trash/a.jpg'), false, 'sub/.trash/a.jpg must be blocked');
    assert.equal(p.isSafeRelativePath('.hidden/a.jpg'), false, 'Leading-dot segment must be blocked');
    assert.equal(p.isSafeRelativePath('/abs/a.jpg'), false, 'Leading slash must be blocked in relative path');
    assert.equal(p.isSafeRelativePath('\\abs\\a.jpg'), false, 'Leading backslash must be blocked in relative path');
    assert.equal(p.isSafeRelativePath('products/\u202Egpj.exe'), false, 'BiDi override in relative path must be blocked');
    assert.equal(p.isSafeRelativePath('products/2026/hero.jpg'), true, 'Clean relative path must be allowed');
    assert.equal(p.previewSrc('。\u{3002}/a.jpg'), '', 'previewSrc must return empty string for CJK dot traversal');
    assert.equal(p.previewSrc('.trash/a.jpg'), '', 'previewSrc must return empty string for .trash path');

    // Verify WYSIWYG adapters also block BiDi/C1/zero-width URLs
    globalThis.window = {
        LiveUXFileManager: {
            open: async () => [{ url: 'https://cdn.example.com/\u202Egpj.exe', path: 'a.jpg', name: 'a.jpg', isImage: true }],
        },
    };
    let adapterAccepted = false;
    await ckMod.openFileManagerForCKEditor5({
        model: { change: () => { } },
        commands: { get: () => true },
        execute: () => { adapterAccepted = true; },
    });
    await tinyMod.createTinyMceFilePicker()(() => { adapterAccepted = true; }, '', { filetype: 'image' });
    await tipMod.insertFromFileManager({
        chain: () => ({
            focus() { return this; },
            setImage() { adapterAccepted = true; return this; },
            insertContent() { adapterAccepted = true; return this; },
            run() { },
        }),
    });
    assert.equal(adapterAccepted, false, 'All 3 WYSIWYG adapters must reject URLs containing BiDi overrides');

    // 6. P8-14: RTL Lightbox ArrowLeft / ArrowRight inversion
    const bLb = new BrowserController();
    bLb.element = createFakeEl('div');
    bLb.keyboardShortcutsValue = true;
    bLb.isFileManagerActive = () => true;
    bLb.isLightboxOpen = () => true;
    let prevCalls = 0;
    let nextCalls = 0;
    bLb.lightboxPrev = () => { prevCalls += 1; };
    bLb.lightboxNext = () => { nextCalls += 1; };

    bLb.localeValue = 'ar_SA';
    bLb.syncLocaleAttributes();
    await bLb.loadKeyboardModule();
    bLb.onKeydown({ key: 'ArrowLeft', preventDefault() { } });
    assert.equal(nextCalls, 1, 'In RTL Lightbox, ArrowLeft must advance to next slide (lightboxNext)');
    assert.equal(prevCalls, 0);
    bLb.onKeydown({ key: 'ArrowRight', preventDefault() { } });
    assert.equal(prevCalls, 1, 'In RTL Lightbox, ArrowRight must move to previous slide (lightboxPrev)');

    bLb.localeValue = 'en_US';
    bLb.syncLocaleAttributes();
    bLb.onKeydown({ key: 'ArrowLeft', preventDefault() { } });
    assert.equal(prevCalls, 2, 'In LTR Lightbox, ArrowLeft calls lightboxPrev');
    bLb.onKeydown({ key: 'ArrowRight', preventDefault() { } });
    assert.equal(nextCalls, 2, 'In LTR Lightbox, ArrowRight calls lightboxNext');
});

test('13. Pass-9 regressions: Dialog CSS comment/escape sanitizer & frameUrl query sep, Picker path hardening, RTL marquee, IME onSearchInput, Inspector probe & Lightbox abort', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');

    // 1. DialogController::sanitizeHtmlFragment() CSS comment/escape/line-continuation blocking + frameUrl '?' vs '&'
    const d = new DialogController();
    const prevDomParser = globalThis.DOMParser;
    const prevDoc = globalThis.document;
    const prevWin = globalThis.window;
    const prevFetch = globalThis.fetch;
    try {
        const makeEl = (tag, attrsObj) => {
            const attrs = new Map(Object.entries(attrsObj).map(([k, v]) => [k, { name: k, localName: k.split(':').pop(), value: v }]));
            return {
                tagName: tag.toUpperCase(),
                get attributes() { return Array.from(attrs.values()); },
                removeAttribute(k) { attrs.delete(k); },
                getAttribute(k) { return attrs.get(k)?.value ?? null; },
                querySelectorAll: () => [],
            };
        };

        const testNodes = [
            makeEl('div', { id: 'comment', style: 'background: u/*x*/rl(https://evil.example/x)' }),
            makeEl('div', { id: 'escape', style: 'background: \\75rl(https://evil.example/x)' }),
            makeEl('div', { id: 'cont', style: 'background: u\\\nrl(https://evil.example/x)' }),
            makeEl('div', { id: 'import', style: '@im/**/port "https://evil.example/a.css"' }),
            makeEl('div', { id: 'moz', style: '-moz-binding: url("https://evil.example/xbl.xml#x")' }),
            makeEl('div', { id: 'behav', style: 'behavior: url(https://evil.example/a.htc)' }),
            makeEl('div', { id: 'imgset', style: 'background-image: image-set("https://evil.example/a.png" 1x)' }),
            makeEl('div', { id: 'wkimgset', style: 'background-image: -webkit-image-set("https://evil.example/a.png" 1x)' }),
            makeEl('div', { id: 'svgdata', style: 'background: url(data:image/svg+xml;base64,PHN2Zz4=)' }),
            makeEl('path', { id: 'desync', fill: 'url(#x?a=/*)', filter: 'url(#safe-grad)' }),
            makeEl('div', { id: 'safe', style: 'width: 120px; color: var(--liveux-fm-accent);' }),
        ];

        globalThis.DOMParser = class FakeDOMParser {
            parseFromString() {
                let consumed = false;
                return {
                    body: {
                        querySelectorAll: (sel) => (sel === '*' ? testNodes : []),
                        get firstChild() {
                            if (consumed) return null;
                            consumed = true;
                            return testNodes[0];
                        },
                    },
                };
            }
        };
        globalThis.document = {
            documentElement: { dir: 'ltr', lang: 'en' },
            createElement: (t) => createFakeEl(t),
            createDocumentFragment: () => ({ children: [], appendChild(n) { this.children.push(n); } }),
        };

        const dlgRuntime9 = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
        dlgRuntime9.sanitizeHtmlFragment('<div>test</div>');
        for (const n of testNodes.slice(0, 9)) {
            assert.equal(n.getAttribute('style'), null, `Unsafe CSS on #${n.getAttribute('id')} must be stripped`);
        }
        assert.equal(testNodes[9].getAttribute('fill'), null, 'W3C comment desync url(#x?a=/*) on SVG fill must be stripped');
        assert.equal(testNodes[9].getAttribute('filter'), 'url(#safe-grad)', 'Safe local SVG fragment url(#safe-grad) must remain');
        assert.equal(testNodes[10].getAttribute('style'), 'width: 120px; color: var(--liveux-fm-accent);', 'Safe inline style must remain');

        // frameUrlValue with pre-existing query string uses '&' instead of '?'
        d.dialogTarget = createFakeEl('dialog');
        d.bodyTarget = createFakeEl('div');
        d.hasBodyTarget = true;
        d.frameUrlValue = '/_liveux-file-manager/dialog?tenant=acme';
        d.profileValue = 'default';
        d.errorMessageValue = 'Err';
        let seenFetchUrl = '';
        globalThis.fetch = async (url) => {
            seenFetchUrl = String(url);
            return { ok: false, status: 500, text: async () => '' };
        };
        await d.handleGlobalOpen({ detail: { profile: 'default' } });
        assert.match(seenFetchUrl, /^\/_liveux-file-manager\/dialog\?tenant=acme&profile=default/);
    } finally {
        globalThis.DOMParser = prevDomParser;
        globalThis.document = prevDoc;
        globalThis.window = prevWin;
        globalThis.fetch = prevFetch;
    }

    // 2. PickerController::isSafeRelativePath() & extractExtension('a.svg?x=1')
    const p = new PickerController();
    for (const unsafeRel of [
        'a\uFF0Fb.jpg',
        'a\u2215b.jpg',
        'a\u2044b.jpg',
        'a\uFF3Cb.jpg',
        '%2e%2e/a.jpg',
        'sub/%2e%2e/a.jpg',
        'a%2fb.jpg',
        'a%5cb.jpg',
        'a%00b.jpg',
        'con.jpg',
        'CON',
        'sub/prn.png',
        'aux.webp',
        'nul.jpg',
        'com1.png',
        'lpt9.jpg',
        'conin$.jpg',
        'conout$.png',
        'C:secret.jpg',
        'c:\\windows\\win.ini',
        'a.svg?x=1',
        'a.png#frag',
    ]) {
        assert.equal(p.isSafeRelativePath(unsafeRel), false, `isSafeRelativePath MUST reject: ${JSON.stringify(unsafeRel)}`);
    }
    assert.equal(p.isSafeRelativePath('products/50%off.png'), true);
    assert.equal(p.isSafeRelativePath('products/2026/hero.webp'), true);
    assert.equal(p.extractExtension('a.svg?x=1'), 'SVG');

    // 3. BrowserController RTL marquee: left-scrollbar guard, deferred card query, negative scrollLeft, 0-selection anchor reset & file volume
    try {
        const bMarq = new BrowserController();
        bMarq.element = createFakeEl('div');
        bMarq.localeValue = 'ar_SA';
        bMarq.syncLocaleAttributes();
        bMarq.trashMode = false;
        bMarq.modeValue = 'inline';
        bMarq.multipleValue = true;
        bMarq.volumeValue = 'media';
        bMarq.hasContentAreaTarget = true;
        bMarq.selectedMap = new Map();
        bMarq.lastSelectedPath = 'stale.jpg';
        bMarq.syncSelectionUi = () => { };
        bMarq.renderInspector = () => { };

        let queryCalls = 0;
        let rectCalls = 0;
        let appendedMarquee = null;
        const listeners = new Map();
        globalThis.document = {
            body: { style: {} },
            createElement: (t) => createFakeEl(t),
            addEventListener: (ev, fn) => listeners.set(ev, fn),
            removeEventListener: (ev) => listeners.delete(ev),
        };
        globalThis.window = {
            addEventListener: (ev, fn) => listeners.set(`w:${ev}`, fn),
            removeEventListener: (ev) => listeners.delete(`w:${ev}`),
        };

        const fakeFileCard = {
            ...createFakeEl('div'),
            dataset: { path: 'rtl-pic.jpg', name: 'rtl-pic.jpg', url: '/uploads/rtl-pic.jpg', volume: 'media' },
            hasAttribute: () => false,
            getBoundingClientRect: () => {
                rectCalls += 1;
                // Inside scrolled RTL container (scrollLeft = -120): cr.left - (0 + 16) + (-120) = -46 .. 54
                return { left: 90, right: 190, top: 20, bottom: 120 };
            },
        };
        const fakeContainer = {
            clientLeft: 16,
            clientTop: 0,
            clientWidth: 484,
            clientHeight: 400,
            scrollWidth: 700,
            scrollHeight: 600,
            scrollLeft: -120,
            scrollTop: 0,
            getBoundingClientRect: () => ({ left: 0, top: 0, width: 500, height: 400 }),
            querySelectorAll: () => {
                queryCalls += 1;
                return [fakeFileCard];
            },
            appendChild: (node) => { appendedMarquee = node; },
        };
        bMarq.contentAreaTarget = fakeContainer;

        // 3a. Click on RTL left scrollbar (startClientX = 8 < 0 + 16) is ignored immediately
        await bMarq.loadDragDropModule();
        bMarq.onContentMouseDown({ button: 0, clientX: 8, clientY: 50, target: { closest: () => null } });
        assert.equal(listeners.has('mousemove'), false, 'RTL left-scrollbar click must NOT start marquee listeners');

        // 3b. Click inside content area defers querySelectorAll / getBoundingClientRect until dx/dy >= 6
        bMarq.onContentMouseDown({ button: 0, clientX: 70, clientY: 15, target: { closest: () => null } });
        assert.equal(queryCalls, 0, 'Must NOT query cards synchronously on mousedown');
        assert.equal(rectCalls, 0, 'Must NOT measure card rects on mousedown');
        listeners.get('mousemove')({ clientX: 73, clientY: 18 }); // dx=3, dy=3 (< 6)
        assert.equal(queryCalls, 0, 'Must NOT query cards before 6px threshold');

        // Drag across negative scrollLeft area in RTL (left = -46..64) selects rtl-pic.jpg with volume
        listeners.get('mousemove')({ clientX: 200, clientY: 130 });
        assert.equal(queryCalls, 1, 'Queries cards once active transitions to true');
        assert.match(String(appendedMarquee?.style?.transform || ''), /^translate3d\(-66px,/, 'RTL negative scrollLeft must preserve negative left coordinate without clamping to 0');
        assert.equal(bMarq.selectedMap.get('rtl-pic.jpg')?.volume, 'media');
        assert.equal(bMarq.lastSelectedPath, 'rtl-pic.jpg');
        listeners.get('mouseup')();

        // 3c. Dragging marquee in empty area (0 items selected) resets lastSelectedPath to null
        bMarq.onContentMouseDown({ button: 0, clientX: 300, clientY: 300, target: { closest: () => null } });
        listeners.get('mousemove')({ clientX: 350, clientY: 350 });
        listeners.get('mouseup')();
        assert.equal(bMarq.selectedMap.size, 0);
        assert.equal(bMarq.lastSelectedPath, null, 'Empty marquee drag must reset lastSelectedPath to null');

        // 4. onSearchInput IME isComposing guard + itemMatchesSearch(item, query, true) + RTL Alt+Arrow + Inspector probe cancel + Lightbox AbortController
        const bSearch = new BrowserController();
        bSearch.searchQuery = 'kept';
        bSearch.rawSearchQuery = 'kept';
        bSearch.recursiveSearch = false;
        bSearch.trashMode = false;
        let searchViewCalls = 0;
        bSearch.applyClientView = () => { searchViewCalls += 1; };
        await bSearch.onSearchInput({ isComposing: true, currentTarget: { value: 'か' } });
        assert.equal(bSearch.searchQuery, 'kept', 'onSearchInput must return early during IME isComposing');
        assert.equal(searchViewCalls, 0, 'onSearchInput must not call applyClientView during IME isComposing');
        assert.equal(bSearch.itemMatchesSearch({ kind: 'file', name: 'İletişim.pdf' }, 'iletişim', true), true);

        // Lazily-folded treeCache entries stay null on boot and populate on first renderSidebarTree search
        const folded = bSearch.normalizeTreeFolders([{ name: 'İletişim', path: 'kurumsal/iletişim', parent: '' }]);
        assert.equal(folded[0]._foldedName, null);
        assert.equal(folded[0]._foldedPath, null);
        bSearch.volumeValue = 'local';
        bSearch.treeCache = new Map([['local', folded]]);
        bSearch.expandedFolders = new Set();
        bSearch.hasTreeTarget = true;
        const treeChildBox = createFakeEl('div');
        bSearch.treeTarget = { ...createFakeEl('div'), querySelector: () => treeChildBox, querySelectorAll: () => [] };
        bSearch.treeSearchQuery = 'iletişim';
        bSearch.renderSidebarTree();
        assert.equal(folded[0]._foldedName, 'iletişim');
        assert.equal(folded[0]._foldedPath, 'kurumsal/iletişim');

        // RTL Alt+ArrowLeft / Alt+ArrowRight
        const bHist = new BrowserController();
        bHist.element = createFakeEl('div');
        bHist.localeValue = 'ar_SA';
        bHist.syncLocaleAttributes();
        bHist.isFileManagerActive = () => true;
        bHist.keyboardShortcutsValue = true;
        bHist.isLightboxOpen = () => false;
        bHist.isModalOpen = () => false;
        bHist.isContextMenuOpen = () => false;
        bHist.isSettingsPopoverOpen = () => false;
        let histNav = [];
        bHist.goBack = () => histNav.push('back');
        bHist.goForward = () => histNav.push('forward');
        globalThis.document = { activeElement: bHist.element, body: createFakeEl('body') };
        await bHist.loadKeyboardModule();
        bHist.onKeydown({ key: 'ArrowLeft', altKey: true, ctrlKey: false, metaKey: false, preventDefault() { } });
        bHist.onKeydown({ key: 'ArrowRight', altKey: true, ctrlKey: false, metaKey: false, preventDefault() { } });
        assert.deepEqual(histNav, ['forward', 'back'], 'RTL Alt+ArrowLeft goes forward and Alt+ArrowRight goes back');

        // Inspector probe cancellation on early return (inspectorMode = hidden)
        const bInspCancel = new BrowserController();
        bInspCancel.hasFooterStatusTarget = false;
        bInspCancel.hasInspectorTarget = true;
        bInspCancel.inspectorTarget = createFakeEl('aside');
        bInspCancel.inspectorModeValue = 'hidden';
        const staleProbe = { onload: () => { }, onerror: () => { }, src: '/uploads/old.png' };
        bInspCancel._inspectorImageProbe = staleProbe;
        bInspCancel.selectedMap = new Map();
        bInspCancel.dirCache = new Map();
        await bInspCancel.renderInspector();
        assert.equal(bInspCancel._inspectorImageProbe, null, 'renderInspector must clear active image probe before early return');
        assert.equal(staleProbe.src, '', 'renderInspector must cancel in-flight Image probe src before early return');

        // Lightbox text fetch aborts previous request on closeLightbox()
        const bLbAbort = new BrowserController();
        bLbAbort.profileValue = 'default';
        bLbAbort.volumeValue = 'local';
        bLbAbort.previewTextUrlValue = '/_liveux-file-manager/api/preview-text';
        bLbAbort.hasLightboxTarget = true;
        bLbAbort.lightboxTarget = createFakeEl('div');
        bLbAbort.hasLightboxStageTarget = true;
        bLbAbort.lightboxStageTarget = createFakeEl('div');
        bLbAbort.lightboxItems = [{ kind: 'file', name: 'notes.txt', path: 'notes.txt', extension: 'txt' }];
        bLbAbort.lightboxIndex = 0;
        bLbAbort.i18nValue = { 'preview.loading': 'Loading...' };
        let lbSignal = null;
        globalThis.fetch = (_url, opts) => new Promise(() => { lbSignal = opts?.signal; });
        const lbPending = bLbAbort.renderLightboxCurrent();
        await new Promise((r) => setTimeout(r, 15));
        assert.equal(lbSignal?.aborted, false);
        bLbAbort.closeLightbox();
        assert.equal(lbSignal?.aborted, true, 'closeLightbox must abort pending lightbox text fetch');
        void lbPending;
    } finally {
        globalThis.document = prevDoc;
        globalThis.window = prevWin;
        globalThis.fetch = prevFetch;
    }
});

test('14. Pass-10 regressions: ZWNJ/ZWJ global scripts, Dialog stale fetch & namespaced href, Browser MIME wildcards, disconnect/trashMode guards, dirCache LRU cap, media release, RTL/Intl formatting & core.css/package.json', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const tinyMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tinymce_adapter.js')).href);
    const tipMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);

    const prevDoc = globalThis.document;
    const prevWin = globalThis.window;
    const prevFetch = globalThis.fetch;
    const prevDomParser = globalThis.DOMParser;

    try {
        // 1. P10-01: ZWNJ (Persian/Indic) and ZWJ (Emoji/scripts) allowed inside valid filenames/URLs,
        // while edge ZWNJ/ZWJ, extension-splitting ZWNJ/ZWJ, and U+2024 traversal are rejected.
        const p = new PickerController();
        const b = new BrowserController();
        const d = new DialogController();

        const validZwnjRel = 'گالری/می‌روم.jpg';
        const validZwjRel = 'emoji/👨‍👩‍👧.png';
        const validZwnjUrl = '/uploads/می‌روم.jpg';
        const validZwjUrl = 'https://cdn.example.com/👨‍👩‍👧.png';

        assert.equal(p.isSafeRelativePath(validZwnjRel), true);
        assert.equal(p.isSafeRelativePath(validZwjRel), true);
        assert.equal(p.isSafeUrl(validZwnjUrl), true);
        assert.equal(p.isSafeUrl(validZwjUrl), true);
        assert.equal(b.isSafeUrl(validZwnjUrl), true);
        assert.equal(b.isSafeUrl(validZwjUrl), true);
        assert.equal(d.isSafeSameOriginPath(validZwnjUrl), true);
        assert.equal(d.isSafeSameOriginPath(`/uploads/${'👨‍👩‍👧'}.png`), true);

        for (const badRel of [
            '\u200Csecret.jpg',
            'secret.jpg\u200D',
            'xss.s\u200Cvg',
            'shell.p\u200Dhp',
            '‥/etc/passwd',
            'dir/‥/secret.txt',
        ]) {
            assert.equal(p.isSafeRelativePath(badRel), false, `Must reject spoofed path: ${JSON.stringify(badRel)}`);
        }

        // Editor adapters preserve valid ZWNJ/ZWJ URLs (not rejected by [\u200B-\u200F])
        globalThis.window = {
            dispatchEvent: (ev) => {
                ev.preventDefault();
                ev.detail.resolve([
                    { url: validZwnjUrl, path: validZwnjRel, name: 'می‌روم.jpg', isImage: true },
                    { url: validZwjUrl, path: validZwjRel, name: '👨‍👩‍👧.png', isImage: true },
                ]);
                return false;
            },
            addEventListener: () => { },
            removeEventListener: () => { },
        };
        let ckImgs = [];
        await ckMod.openFileManagerForCKEditor5(
            { model: { change: () => { } }, commands: { get: () => true }, execute: (_c, a) => { ckImgs = a.source; } },
            { multiple: true },
        );
        assert.deepEqual(ckImgs, [validZwnjUrl, validZwjUrl]);

        let tinyUrl = null;
        await tinyMod.createTinyMceFilePicker()((u) => { tinyUrl = u; }, '', { filetype: 'image' });
        assert.equal(tinyUrl, validZwnjUrl);

        let tipSrc = null;
        await tipMod.insertFromFileManager({
            chain: () => ({ focus() { return this; }, setImage(a) { tipSrc = a.src; }, run() { } }),
        });
        assert.equal(tipSrc, validZwnjUrl);

        // 2. P10-02: DialogController.sanitizeHtmlFragment strips namespaced attributes (localName === 'href'/'src')
        const removedAttrs = [];
        const svgUseEl = {
            tagName: 'USE',
            attributes: [{ name: 'svg:href', localName: 'href', value: 'javascript:alert(1)' }],
            removeAttribute: (n) => removedAttrs.push(n),
        };
        globalThis.DOMParser = class FakeDOMParser {
            parseFromString() {
                return {
                    body: {
                        firstChild: null,
                        querySelectorAll: (sel) => (sel === '*' ? [svgUseEl] : []),
                    },
                };
            }
        };
        globalThis.document = {
            createElement: (t) => createFakeEl(t),
            createDocumentFragment: () => ({ appendChild() { }, querySelectorAll: () => [] }),
        };
        const dlgRuntime10 = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
        dlgRuntime10.sanitizeHtmlFragment('<svg><use svg:href="javascript:alert(1)"></use></svg>');
        assert.deepEqual(removedAttrs, ['svg:href'], 'Namespaced svg:href javascript: URI must be stripped');

        // 3. P10-03: upload_engine_module matchesMimePatternList supports image/*, */*, and ;charset parameters
        const uploadEngMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);
        assert.equal(uploadEngMod.matchesMimePatternList('image/webp', ['image/*']), true);
        assert.equal(uploadEngMod.matchesMimePatternList('image/png; charset=utf-8', ['image/png']), true);
        assert.equal(uploadEngMod.matchesMimePatternList('application/pdf', ['*/*']), true);
        assert.equal(uploadEngMod.matchesMimePatternList('text/html', ['image/*', 'application/pdf']), false);

        // 4. P10-13: DialogController.handleGlobalOpen ignores superseded response before DOM mutation
        const dlgRace = new DialogController();
        dlgRace.element = createFakeEl('div');
        dlgRace.dialogTarget = createFakeEl('dialog');
        dlgRace.bodyTarget = createFakeEl('div');
        dlgRace.hasBodyTarget = true;
        dlgRace.frameUrlValue = '/_fm/dialog';
        let fetchCount = 0;
        let resolveFirst = null;
        globalThis.fetch = () => {
            fetchCount += 1;
            const seq = fetchCount;
            if (seq === 1) {
                return new Promise((resolve) => {
                    resolveFirst = () => resolve({
                        ok: true,
                        headers: new Map([['content-type', 'text/html'], ['x-liveux-fm-dialog', '1']]),
                        text: async () => '<div>STALE</div>',
                    });
                });
            }
            return Promise.resolve({
                ok: true,
                headers: new Map([['content-type', 'text/html'], ['x-liveux-fm-dialog', '1']]),
                text: async () => '<div>FRESH</div>',
            });
        };
        const fragTexts = [];
        dlgRace.sanitizeHtmlFragment = (html) => ({ querySelector: () => null, _html: html });
        dlgRace.bodyTarget.replaceChildren = (frag) => { fragTexts.push(frag._html); };
        const p1 = dlgRace.handleGlobalOpen({ detail: { profile: 'a' } });
        const p2 = dlgRace.handleGlobalOpen({ detail: { profile: 'b' } });
        resolveFirst();
        await Promise.all([p1, p2]);
        assert.deepEqual(fragTexts, ['<div>FRESH</div>'], 'Superseded DialogController fetch must never overwrite fresher modal body');

        // 5. P10-13: disconnect() guards enqueueFiles/pumpUploadQueue/fetchDirectory, resets needsPostUploadRefresh & releases media
        const bLife = new BrowserController();
        const fakeSource = { removeAttribute: (a) => removedAttrs.push(`source:${a}`) };
        let mediaPaused = 0;
        let mediaLoaded = 0;
        let mediaSrcCleared = false;
        const fakeMedia = {
            pause: () => { mediaPaused += 1; },
            removeAttribute: (a) => { if (a === 'src') mediaSrcCleared = true; },
            querySelectorAll: () => [fakeSource],
            load: () => { mediaLoaded += 1; },
        };
        bLife.element = {
            ...createFakeEl('div'),
            querySelectorAll: (sel) => (sel === 'video, audio' ? [fakeMedia] : []),
        };
        bLife.needsPostUploadRefresh = true;
        bLife.listUrlValue = '/api/list';
        bLife.uploadJobs = [];
        globalThis.document = { removeEventListener() { } };
        bLife.disconnect();
        assert.equal(bLife.needsPostUploadRefresh, false);
        assert.equal(mediaPaused, 1);
        assert.equal(mediaSrcCleared, true);
        assert.equal(mediaLoaded, 1);
        assert.equal(await bLife.fetchDirectory('local', ''), null, 'Disconnected controller must not fetch directory');
        await bLife.enqueueFiles([{ name: 'a.jpg', size: 10, type: 'image/jpeg' }], '');
        assert.equal(bLife.uploadJobs.length, 0, 'Disconnected controller must not enqueue upload jobs');

        // maybeFlushPostUploadRefresh skips fetchDirectory when trashMode === true
        const bTrashFlush = new BrowserController();
        bTrashFlush.isDisconnected = false;
        bTrashFlush.uploadJobs = [];
        bTrashFlush.activeUploads = 0;
        bTrashFlush.needsPostUploadRefresh = true;
        bTrashFlush.trashMode = true;
        bTrashFlush.invalidateClientCaches = () => { };
        let fetchDirCalls = 0;
        let refreshTreeCalls = 0;
        bTrashFlush.fetchDirectory = async () => { fetchDirCalls += 1; return true; };
        bTrashFlush.refreshFullTree = async () => { refreshTreeCalls += 1; };
        await bTrashFlush.maybeFlushPostUploadRefresh();
        assert.equal(fetchDirCalls, 0, 'Must not overwrite trash view with fetchDirectory after background upload');
        assert.equal(refreshTreeCalls, 1);

        // 6. P10-13: setDirCache LRU cap at 64 & Intl formatter caching with locale invalidation
        const bCache = new BrowserController();
        for (let i = 0; i < 70; i += 1) {
            bCache.setDirCache(`local::dir_${i}`, [{ name: `f${i}` }]);
        }
        assert.equal(bCache.dirCache.size, 64, 'dirCache must be capped at 64 entries');
        assert.equal(bCache.dirCache.has('local::dir_0'), false, 'Oldest entries must be evicted');
        assert.equal(bCache.dirCache.has('local::dir_69'), true);

        bCache.localeValue = 'en_US';
        const fmt1 = bCache.getNumberFormatter(0);
        const fmt2 = bCache.getNumberFormatter(0);
        assert.equal(fmt1, fmt2, 'Intl.NumberFormat must be reused from _intlCache for same locale');
        assert.equal(bCache.formatNumber(1280), '1,280');
        bCache.localeValue = 'de_DE';
        const fmtDe = bCache.getNumberFormatter(0);
        assert.notEqual(fmtDe, fmt1, 'Changing locale must use distinct Intl formatter');
        assert.equal(bCache.formatNumber(1280), '1.280');

        // RTL dir="ltr" and localized number on lightboxCounterTarget & inspector
        const bRtlUi = new BrowserController();
        bRtlUi.localeValue = 'de_DE';
        bRtlUi.hasLightboxCounterTarget = true;
        bRtlUi.lightboxCounterTarget = createFakeEl('span');
        bRtlUi.hasLightboxStageTarget = true;
        bRtlUi.lightboxStageTarget = createFakeEl('div');
        bRtlUi.lightboxItems = Array.from({ length: 1200 }, (_, i) => ({ kind: 'file', name: `f${i}.jpg`, url: '/uploads/a.jpg', isImage: true }));
        bRtlUi.lightboxIndex = 999;
        await bRtlUi.renderLightboxCurrent();
        assert.equal(bRtlUi.lightboxCounterTarget.dir, 'ltr');
        assert.equal(bRtlUi.lightboxCounterTarget.textContent, '1.000 / 1.200');

        // 7. Static file checks: picker.html.twig, core.css & assets/package.json
        const bundleRoot = path.resolve(__dirname, '../..');
        const pickerTwig = fs.readFileSync(path.join(bundleRoot, 'templates/form/picker.html.twig'), 'utf8');
        assert.match(pickerTwig, /data-fm-color-scheme="/);

        const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
        const darkTailwindOccurrences = coreCss.match(/\.liveux-fm-picker\[data-fm-color-scheme="dark"\]\[data-liveux-theme="tailwind"\]/g) || [];
        assert.equal(darkTailwindOccurrences.length, 1, 'Duplicate standalone Tailwind picker dark rule in core.css must be removed');
        assert.match(coreCss, /\[data-share-url-input\]/);

        const pkgJson = JSON.parse(fs.readFileSync(path.join(bundleRoot, 'assets/package.json'), 'utf8'));
        assert.equal(pkgJson.type, 'module');
    } finally {
        globalThis.document = prevDoc;
        globalThis.window = prevWin;
        globalThis.fetch = prevFetch;
        globalThis.DOMParser = prevDomParser;
    }
});

test('15. Pass-11 regressions: picker previewSrc host scope, encoded-slash URL guards, global RTL/search folding, disconnect hygiene & accessible Twig/CSS', async () => {
    const prevDoc = globalThis.document;
    const prevFetch = globalThis.fetch;

    try {
        const PickerController = await loadStimulusController('controllers/picker_controller.js');
        const BrowserController = await loadStimulusController('controllers/browser_controller.js');
        const DialogController = await loadStimulusController('controllers/dialog_controller.js');

        // 1. P11-06 / T11-09: Picker previewSrc() does not rewrite third-party CDN /download URLs
        const p = new PickerController();
        const cdnDownloadSvg = 'https://cdn.example.com/download?path=brand-logo.svg';
        const bundleDownloadSvg = 'https://app.example.com/admin/_liveux-file-manager/download?profile=docs&path=vec.SVG';
        const rootDownloadSvg = '/download?profile=docs&path=vec.svg';
        assert.equal(p.previewSrc(cdnDownloadSvg), cdnDownloadSvg, 'Third-party /download URLs must never be rewritten to /thumb');
        assert.equal(
            p.previewSrc(bundleDownloadSvg),
            'https://app.example.com/admin/_liveux-file-manager/thumb?profile=docs&path=vec.SVG',
        );
        assert.equal(p.previewSrc(rootDownloadSvg), '/thumb?profile=docs&path=vec.svg');

        // 2. P11-07: Encoded slash/backslash bypasses right after leading '/' are rejected across controllers
        assert.equal(p.isSafeUrl('/%2fevil.com/a.png'), false);
        assert.equal(p.isSafeUrl('/%5cevil.com/a.png'), false);
        assert.equal(p.isSafeUrl('/uploads/safe.png'), true);

        const d = new DialogController();
        assert.equal(d.isSafeSameOriginPath('/%2fevil'), false);
        assert.equal(d.isSafeSameOriginPath('/%5Cevil'), false);
        assert.equal(d.isSafeSameOriginPath('/_liveux-file-manager/dialog'), true);

        const b = new BrowserController();
        assert.equal(b.isSafeHttpOrPathUrl('/%2Fevil.com'), false);
        assert.equal(b.isSafeHttpOrPathUrl('/%5cevil.com'), false);
        assert.equal(b.isSafeHttpOrPathUrl('/uploads/ok.jpg'), true);

        // 3. P11-12: Global RTL script detection (Arabic/Hebrew vs Greek/Armenian/Georgian/Bengali) & German ß / Greek ς / Turkish İ search folding
        assert.equal(d.isRtlLocale('sd-Arab'), true);
        assert.equal(d.isRtlLocale('sd-Deva'), false);
        assert.equal(b.isRtlLocale('ks-Arab'), true);
        assert.equal(b.isRtlLocale('ks-Grek'), false);
        assert.equal(b.isRtlLocale('ka-Geor'), false);

        assert.equal(b.foldSearch('Straße'), 'strasse');
        assert.equal(b.foldSearch('STRAẞE'), 'strasse');
        assert.equal(b.foldSearch('İstanbul'), 'istanbul');
        assert.equal(b.foldSearch('λόγος'), 'λόγοσ');
        assert.equal(b.foldSearch('مرحبًا'), 'مرحبًا');

        // 4. P11-12: SVG CSS guard blocks data: URLs consistently with DialogRuntime
        const dlgRuntime11 = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
        assert.equal(b.hasUnsafeSvgCss('background: data:text/plain,abc'), true);
        assert.equal(dlgRuntime11.hasUnsafeCssValue('background: data:text/plain,abc'), true);

        // 5. P11-12: Disconnected controller clears/ignores refreshFullTree & fetchTrash
        const bTree = new BrowserController();
        bTree.isDisconnected = true;
        bTree.treeUrlValue = '/api/tree';
        bTree.volumeValue = 'local';
        bTree.treeCache = new Map();
        globalThis.fetch = async () => ({
            ok: true,
            json: async () => ({ ok: true, folders: [{ name: 'Stale', path: 'stale' }] }),
        });
        await bTree.refreshFullTree(true);
        assert.equal(bTree.treeCache.size, 0, 'Disconnected BrowserController must not populate treeCache');
        assert.equal(bTree.treeAbortController, null, 'refreshFullTree must clear treeAbortController in finally');

        // 6. Editor adapters delegate URL guards to shared _url_guard.js which rejects encoded slashes after '/'
        const adapterNames = ['ckeditor5_adapter.js', 'tinymce_adapter.js', 'tiptap_adapter.js'];
        const bundleRoot = path.resolve(__dirname, '../..');
        const guardMod11 = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/_url_guard.js')).href);
        assert.equal(guardMod11.isSafeUrl('/%2fevil.com/x.png'), false, 'Shared adapter guard must block /%2f URLs');
        assert.equal(guardMod11.isSafeUrl('/%5cevil.com/x.png'), false, 'Shared adapter guard must block /%5c URLs');
        for (const adapterFile of adapterNames) {
            const src = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations', adapterFile), 'utf8');
            assert.match(src, /from '\.\/_url_guard\.js'/, `${adapterFile} must import shared _url_guard.js`);
        }

        // 7. Static Twig, CSS, Skill & Doc checks (T11-06, T11-07, accessibility, RTL)
        const topbarTwig = fs.readFileSync(path.join(bundleRoot, 'templates/base/parts/_topbar.html.twig'), 'utf8');
        assert.match(topbarTwig, /aria-live="polite"/);
        const sidebarTwig = fs.readFileSync(path.join(bundleRoot, 'templates/base/parts/_sidebar.html.twig'), 'utf8');
        assert.match(sidebarTwig, /class="liveux-fm-quota-more"\s+aria-hidden="true"/);

        const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
        assert.match(coreCss, /\[data-page-jump-input\]/);
        assert.match(coreCss, /\.liveux-fm-path-bar code/);

        const themeSkill = fs.readFileSync(path.join(bundleRoot, 'skills/liveux-file-manager-theming-and-icons/SKILL.md'), 'utf8');
        assert.equal(themeSkill.includes("{% extends '@!LiveUXFileManager"), false, 'Theming SKILL.md must not instruct broken @!LiveUXFileManager extends');
        assert.match(themeSkill, /theme:\s*'file_manager\/corporate_layout\.html\.twig'/);
    } finally {
        globalThis.document = prevDoc;
        globalThis.fetch = prevFetch;
    }
});

test('16. Pass-12 Global UI, Folder Count, CSS/SVG XSS, Encoded URL, Non-Latin Shortcuts & LocalStorage Regression', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');

    const bundleRoot = path.resolve(__dirname, '../..');
    const b = new BrowserController();
    const d = new DialogController();
    const p = new PickerController();

    // 1. P12 CSS image() / cross-fade() blocking in both BrowserController & DialogRuntime
    const dlgRuntime12 = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
    assert.equal(b.hasUnsafeSvgCss('background: image("https://evil.test/x.png")'), true);
    assert.equal(b.hasUnsafeSvgCss('background: -webkit-cross-fade(url(https://evil.test/a.png), url(https://evil.test/b.png), 50%)'), true);
    assert.equal(dlgRuntime12.hasUnsafeCssValue('background: image("https://evil.test/x.png")'), true);
    assert.equal(dlgRuntime12.hasUnsafeCssValue('background: cross-fade(url(https://evil.test/a.png), 50%)'), true);

    // 2. P12 Double-encoded slash/backslash & leading space bypasses blocked consistently
    for (const bad of ['/%252fevil.com/x.png', '/%255cevil.com/x.png', '/ evil.com/x.png']) {
        assert.equal(b.isSafeHttpOrPathUrl(bad), false);
        assert.equal(d.isSafeSameOriginPath(bad), false);
        assert.equal(p.isSafeUrl(bad), false);
    }

    // 3. Editor adapters delegate to shared _url_guard.js which blocks %25 double-encoded slashes too
    const guardMod12 = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/_url_guard.js')).href);
    assert.equal(guardMod12.isSafeUrl('/%252fevil.com/x.png'), false, 'Shared adapter guard must block /%252f URLs');
    assert.equal(guardMod12.isSafeUrl('/%255cevil.com/x.png'), false, 'Shared adapter guard must block /%255c URLs');
    for (const adapterFile of ['ckeditor5_adapter.js', 'tinymce_adapter.js', 'tiptap_adapter.js']) {
        const src = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations', adapterFile), 'utf8');
        assert.match(src, /from '\.\/_url_guard\.js'/, `${adapterFile} must use shared _url_guard.js`);
    }

    // 4. PickerController custom prefix previewSrc() + Hangul invisible filler / trailing dot guard
    p.thumbUrlValue = '/media/fm/thumb';
    assert.equal(
        p.previewSrc('/media/fm/download?profile=docs&path=logo.svg'),
        '/media/fm/thumb?profile=docs&path=logo.svg',
    );
    assert.equal(
        p.previewSrc('https://cdn.example.com/download?path=logo.svg'),
        'https://cdn.example.com/download?path=logo.svg',
    );
    assert.equal(p.isSafeRelativePath('folder/file\u3164.png'), false);
    assert.equal(p.isSafeRelativePath('folder/name.'), false);

    // 5. Global folding (Fullwidth ASCII, German Eszett, Greek final sigma, Turkish dotted I) + multilingual digits
    assert.equal(b.foldSearch('ＰＤＦ'), 'pdf');
    assert.equal(b.foldSearch('Straße'), 'strasse');
    assert.equal(b.foldSearch('λόγος'), 'λόγοσ');
    assert.equal(b.foldSearch('İstanbul'), 'istanbul');
    assert.equal(b.parseLocalizedInt('١٢'), 12);
    assert.equal(b.parseLocalizedInt('۴۵'), 45);
    assert.equal(b.parseLocalizedInt('२३'), 23);

    // 6. Folder item counts render with dir="ltr" + 'text' variant and localized formatter
    b.capabilitiesValue = { showFolderItemCount: true };
    b.localeValue = 'en';
    assert.equal(b.renderFolderCountHtml(12, 'tile'), '<span class="liveux-fm-folder-count" dir="ltr">12</span>');
    assert.equal(b.renderFolderCountHtml(12, 'tree'), '<span class="liveux-fm-tree-count" dir="ltr">12</span>');
    assert.equal(b.renderFolderCountHtml(12, 'text'), '12');

    // 7. Non-Latin keyboard shortcuts resolve via event.code fallback (e.g. Cyrillic Ctrl+Ф/KeyA)
    const prevDoc = globalThis.document;
    globalThis.document = { activeElement: null };
    try {
        let selectedAllCalled = false;
        b.trashMode = false;
        b.selectedMap = new Map();
        b.element = { closest: () => null, contains: () => true };
        b.capabilitiesValue = { showFolderItemCount: true, keyboardShortcuts: true };
        b.keyboardShortcutsValue = true;
        b.isModalOpen = () => false;
        b.isFileManagerActive = () => true;
        b.selectAllVisible = () => { selectedAllCalled = true; };
        let prevented = false;
        await b.loadKeyboardModule();
        b.onKeydown({
            ctrlKey: true,
            metaKey: false,
            key: 'ф',
            code: 'KeyA',
            target: null,
            preventDefault: () => { prevented = true; },
        });
        assert.equal(prevented, true);
        assert.equal(selectedAllCalled, true);

        // 8. doubleClickFile in dialog falls back to preview when doubleClickToSelect is false
        let previewOpened = false;
        b.element = { closest: (sel) => (sel === 'dialog' ? {} : null) };
        b.doubleClickToSelectValue = false;
        b.selectFile = () => { };
        b.getActiveItemList = () => [{ path: 'photo.jpg', kind: 'file', isImage: true }];
        b.getPreviewKind = () => 'image';
        b.openPreview = () => { previewOpened = true; };
        b.doubleClickFile({
            ctrlKey: false,
            metaKey: false,
            shiftKey: false,
            target: { closest: () => null },
            currentTarget: { dataset: { path: 'photo.jpg' } },
        });
        assert.equal(previewOpened, true);
    } finally {
        globalThis.document = prevDoc;
    }

    // 9. Static Dialog SVG attribute scrubbers & core.css folder tile selection/BiDi rules
    const dlgSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/dialog_runtime_module.js'), 'utf8');
    assert.match(dlgSrc, /'poster'[\s\S]*'srcset'[\s\S]*'imagesrcset'/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss, /\.liveux-fm-folder-tile\.is-selected\s+\.liveux-fm-folder-count/);
    assert.match(coreCss, /\.liveux-fm-folder-tile:focus-within\s+\.liveux-fm-folder-count/);
    assert.match(coreCss, /unicode-bidi:\s*isolate/);
});

test('17. Pass-13 hardening: cross-origin drag token, ImageEditor onload guard, upload pause/resume worker lock, AltGr & CJK/grouped numerals, VS16 emoji paths, compact tile padding, and adapter path checks', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const tinyMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tinymce_adapter.js')).href);
    const tiptapMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);

    // 1. Drag instance token prevents cross-origin / cross-instance drag spoofing
    const bDrag = new BrowserController();
    bDrag.dragInstanceToken = 'inst-alpha';
    bDrag.capabilitiesValue = { allowDragMove: true, copy: true };
    bDrag.trashMode = false;
    bDrag.volumeValue = 'local';
    let spoofCalled = false;
    bDrag.callAction = async () => { spoofCalled = true; return true; };
    await bDrag.onFolderDrop({
        preventDefault: () => { },
        stopPropagation: () => { },
        ctrlKey: false,
        altKey: false,
        currentTarget: { dataset: { folderPath: 'target', volume: 'local' }, classList: { remove: () => { } } },
        dataTransfer: {
            files: [],
            types: ['application/x-liveux-fm'],
            getData: (t) => (t === 'application/x-liveux-fm' ? JSON.stringify({ path: 'secret.txt', paths: ['secret.txt'], token: 'evil-origin' }) : ''),
        },
    });
    assert.equal(spoofCalled, false, 'Mismatched drag instance token MUST NOT trigger move');

    // 2. Image Editor keeps Save Copy & Overwrite disabled until img.onload completes
    const bImg = new BrowserController();
    bImg.i18nValue = { 'modals.edit_image_title': 'Edit', 'ui.auto_placeholder': 'auto' };
    bImg.capabilitiesValue = { editImage: true, delete: true };
    bImg.hasModalBackdropTarget = true;
    bImg.modalBackdropTarget = createFakeEl('div');
    bImg.modalTitleTarget = createFakeEl('h6');
    bImg.modalBodyTarget = createFakeEl('div');
    const edCopyBtn = { ...createFakeEl('button'), dataset: { edSave: 'copy' }, disabled: false, addEventListener: () => { } };
    const edOverBtn = { ...createFakeEl('button'), dataset: { edSave: 'overwrite' }, disabled: false, addEventListener: () => { } };
    bImg.modalBodyTarget.querySelector = (sel) => {
        if (sel === '[data-ed-save="copy"]') return edCopyBtn;
        if (sel === '[data-ed-save="overwrite"]') return edOverBtn;
        return null;
    };
    bImg.modalBodyTarget.querySelectorAll = (sel) => (sel === '[data-ed-save]' ? [edOverBtn, edCopyBtn] : []);
    const prevDoc2 = globalThis.document;
    const prevImg2 = globalThis.Image;
    let deferredImg = null;
    try {
        globalThis.document = {
            createElement: (tag) => (tag === 'canvas'
                ? { ...createFakeEl('canvas'), width: 300, height: 150, getContext: () => ({ clearRect() { }, save() { }, translate() { }, rotate() { }, scale() { }, drawImage() { }, restore() { }, fillRect() { } }) }
                : createFakeEl(tag)),
        };
        globalThis.Image = class DeferredImg {
            set src(v) { this._src = v; deferredImg = this; }
        };
        await bImg.openImageEditorModal('photo.jpg', 'photo.jpg', '/uploads/photo.jpg');
        assert.equal(edCopyBtn.disabled, true, 'Save Copy must stay disabled before img.onload');
        assert.equal(edOverBtn.disabled, true, 'Overwrite must stay disabled before img.onload');
        deferredImg.naturalWidth = 640;
        deferredImg.naturalHeight = 480;
        deferredImg.onload();
        assert.equal(edCopyBtn.disabled, false, 'Save Copy enables once img.onload finishes');
        assert.equal(edOverBtn.disabled, false, 'Overwrite enables once img.onload finishes');
    } finally {
        globalThis.document = prevDoc2;
        globalThis.Image = prevImg2;
    }

    // 3. Upload Pause -> Resume does not launch duplicate worker while old worker is in flight
    const bUp = new BrowserController();
    bUp.activeUploads = 0;
    bUp.uploadUrlValue = '/_liveux-file-manager/upload';
    bUp.parallelUploadsValue = 3;
    bUp.maxRetriesValue = 0;
    bUp.csrfHeaders = () => ({});
    bUp.renderUploadQueue = () => { };
    bUp.showStatus = () => { };
    bUp.invalidateClientCaches = () => { };
    bUp.refreshFullTree = async () => { };
    bUp.fetchDirectory = async () => true;
    const job = {
        id: 'u1',
        file: { name: 'big.bin', size: 100, slice: () => new Blob(['x']) },
        chunkSize: 100,
        chunkIndex: 0,
        totalChunks: 2,
        targetDir: '',
        volume: 'local',
        status: 'queued',
        paused: false,
        cancelled: false,
        retryCount: 0,
        retrying: false,
        error: null,
        activeWorkers: 0,
        runToken: 0,
    };
    bUp.uploadJobs = [job];
    let resolveFetch1 = null;
    let fetchCalls = 0;
    const prevFetch2 = globalThis.fetch;
    try {
        globalThis.fetch = () => {
            fetchCalls += 1;
            if (fetchCalls === 1) {
                return new Promise((r) => { resolveFetch1 = r; });
            }
            return Promise.resolve({ ok: true, status: 200, json: async () => ({ ok: true }) });
        };
        await bUp.loadUploadEngine();
        bUp.pumpUploadQueue();
        await new Promise((r) => setTimeout(r, 15));
        assert.equal(fetchCalls, 1);
        assert.equal(job.activeWorkers, 1);
        bUp.pauseUploadJob('u1');
        bUp.resumeUploadJob('u1');
        assert.equal(fetchCalls, 1, 'Resuming while old worker still unwinding must wait for old worker finally before spawning next worker');
        resolveFetch1({ ok: true, status: 200, json: async () => ({ ok: true }) });
        await new Promise((r) => setTimeout(r, 20));
        // Round 14: the superseded (stale runToken) worker discards its late response instead of mutating chunkIndex,
        // so the resumed single worker re-sends chunk 0 then chunk 1 (2 fresh requests after the stale one).
        assert.equal(fetchCalls, 3, 'After old worker unwinds, resumed job proceeds cleanly with single worker');
        assert.equal(job.activeWorkers, 0);
    } finally {
        globalThis.fetch = prevFetch2;
    }

    // 4. Multilingual numerals (CJK fullwidth, Bengali, Thai, grouped numbers) & AltGr guard
    const bNum = new BrowserController();
    assert.equal(bNum.parseLocalizedInt('１２３'), 123);
    assert.equal(bNum.parseLocalizedInt('১,২৩৪'), 1234);
    assert.equal(bNum.parseLocalizedInt('๔๕'), 45);
    assert.equal(bNum.parseLocalizedInt('1,250'), 1250);
    assert.equal(bNum.parseLocalizedInt('1.250'), 1250);
    assert.equal(bNum.formatNumber(1234, false), '1234');

    const prevDoc3 = globalThis.document;
    globalThis.document = { activeElement: null };
    try {
        let altGrHitShortcut = false;
        bNum.trashMode = false;
        bNum.isModalOpen = () => false;
        bNum.isFileManagerActive = () => true;
        bNum.hasSearchInputTarget = true;
        bNum.searchInputTarget = { focus: () => { altGrHitShortcut = true; } };
        bNum.capabilitiesValue = { showSearch: true };
        bNum.keyboardShortcutsValue = true;
        bNum.onKeydown({
            ctrlKey: true,
            altKey: true,
            metaKey: false,
            key: 'f',
            code: 'KeyF',
            getModifierState: (m) => m === 'AltGraph',
            preventDefault: () => { altGrHitShortcut = true; },
        });
        assert.equal(altGrHitShortcut, false, 'AltGr chord must never trigger keyboard shortcuts');
    } finally {
        globalThis.document = prevDoc3;
    }

    // 5. Picker allows non-leading Emoji/CJK variation selector stems while still blocking extension spoofing
    const p = new PickerController();
    assert.equal(p.isSafeRelativePath('photos/❤️.png'), true);
    assert.equal(p.isSafeRelativePath('photos/葛\u{E0100}.pdf'), true);
    assert.equal(p.isSafeRelativePath('photos/\u{FE0F}bad.png'), false);
    assert.equal(p.isSafeRelativePath('photos/bad.p\u{FE0F}ng'), false);
    assert.equal(p.isSafeRelativePath('photos/bad.\u{FE0F}'), false);

    // 6. Compact folder tile preserves padding-inline-end & editors block .trash/dot URLs and CKEditor5 links when insertImage missing
    const pkgRoot = path.resolve(assetsDir, '..');
    const coreCss13 = fs.readFileSync(path.join(pkgRoot, 'assets/styles/core.css'), 'utf8');
    assert.doesNotMatch(coreCss13, /data-size-tier="compact"\]\s*\.liveux-fm-folder-tile\s*\{[^}]*padding-inline:\s*8px\s+26px/);
    assert.match(coreCss13, /data-size-tier="compact"\]\s*\.liveux-fm-folder-tile\s*\{[^}]*padding-inline-start:\s*8px/);

    const guardMod13 = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/_url_guard.js')).href);
    assert.equal(guardMod13.isSafeUrl('/uploads/../secret.png'), false, 'Shared adapter guard must reject dot/traversal URL path segments');
    for (const adapterFile of ['ckeditor5_adapter.js', 'tinymce_adapter.js', 'tiptap_adapter.js']) {
        const src = fs.readFileSync(path.join(pkgRoot, 'assets/js/integrations', adapterFile), 'utf8');
        assert.match(src, /from '\.\/_url_guard\.js'/, `${adapterFile} must delegate dot/traversal checks to _url_guard.js`);
    }

    const prevWin = globalThis.window;
    let ckLinkCreated = false;
    try {
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [
                    { url: 'https://cdn.example.com/.trash/leak.png', name: 'leak.png', isImage: true },
                    { url: 'https://cdn.example.com/media/banner.png', name: 'banner.png', isImage: true },
                ],
            },
        };
        const fakeEditor = {
            commands: { get: () => null },
            model: {
                document: { selection: {} },
                change: (fn) => fn({ createText: (t, attrs) => ({ t, attrs }) }),
                insertContent: (node) => { if (node?.attrs?.linkHref === 'https://cdn.example.com/media/banner.png') ckLinkCreated = true; },
            },
            editing: { view: { focus: () => { } } },
        };
        const insertedCk = await ckMod.openFileManagerForCKEditor5(fakeEditor, { multiple: true });
        assert.equal(insertedCk.length, 1, 'CKEditor5 must drop .trash URL and insert safe image');
        assert.equal(ckLinkCreated, true, 'CKEditor5 must fall back to inserting image link when insertImage command is absent');
    } finally {
        globalThis.window = prevWin;
    }

    const skillRef = fs.readFileSync(path.join(pkgRoot, 'skills/liveux-file-manager-forms-and-editors/references/picker-and-js-api.md'), 'utf8');
    assert.match(skillRef, /`color_scheme`/);
    assert.ok(tinyMod && tiptapMod);
});

test('18. Pass-14 hardening: lazy folder tree, Pause->Resume runToken abort guard, WYSIWYG query/double-decode/filler bypasses, Picker live:connect/disabled/skeleton parity, SVG data-* strip, DevTools chord, Dialog defaultPrevented, CSS & Twig RTL/a11y', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const apiMod = await import(pathToFileURL(path.join(assetsDir, 'js/file_manager_api.js')).href);
    const pkgRoot = path.resolve(assetsDir, '..');

    // 1. Lazy folder tree when show_folder_tree=false: toggleSidebar() forces /api/tree fetch when unseeded,
    //    but does NOT re-fetch on subsequent toggles for a flat root volume with 0 cached subfolders.
    const bLazy = new BrowserController();
    bLazy.volumeValue = 'local';
    bLazy.showTreeValue = false;
    bLazy.hasSidebarTarget = true;
    bLazy.sidebarTarget = createFakeEl('aside');
    bLazy.treeCache = new Map();
    let forcedTreeCalls = 0;
    bLazy.refreshFullTree = async (force) => {
        if (force) {
            forcedTreeCalls += 1;
            bLazy.treeCache.set('local', []);
        }
    };
    bLazy.toggleSidebar();
    assert.equal(forcedTreeCalls, 1, 'toggleSidebar() must force refreshFullTree(true) when treeCache is unseeded');
    bLazy.toggleSidebar(); // close
    bLazy.toggleSidebar(); // reopen with empty [] cache
    assert.equal(forcedTreeCalls, 1, 'toggleSidebar() must NOT re-fetch when empty [] tree is already cached');

    // 2. Upload Pause -> Resume: old worker AbortError must NOT kill resumed upload or clobber Worker 2 abortController
    const bRace = new BrowserController();
    bRace.isDisconnected = false;
    bRace.activeUploads = 0;
    bRace.uploadUrlValue = '/_liveux-file-manager/upload';
    bRace.parallelUploadsValue = 2;
    bRace.maxRetriesValue = 0;
    bRace.csrfHeaders = () => ({});
    bRace.renderUploadQueue = () => { };
    bRace.showStatus = () => { };
    bRace.invalidateClientCaches = () => { };
    bRace.refreshFullTree = async () => { };
    bRace.fetchDirectory = async () => true;
    const job = {
        id: 'u14',
        file: { name: 'vid.mp4', size: 100, slice: () => new Blob(['x']) },
        chunkSize: 100,
        chunkIndex: 0,
        totalChunks: 2,
        targetDir: '',
        volume: 'local',
        status: 'queued',
        paused: false,
        cancelled: false,
        retryCount: 0,
        retrying: false,
        error: null,
        activeWorkers: 0,
        runToken: 0,
    };
    bRace.uploadJobs = [job];
    let rejectFirst = null;
    let resolveSecond = null;
    let calls = 0;
    const prevFetch = globalThis.fetch;
    try {
        globalThis.fetch = () => {
            calls += 1;
            if (calls === 1) {
                return new Promise((_res, rej) => { rejectFirst = rej; });
            }
            if (calls === 2) {
                return new Promise((res) => { resolveSecond = res; });
            }
            return Promise.resolve({ ok: true, status: 200, json: async () => ({ ok: true }) });
        };
        await bRace.loadUploadEngine();
        bRace.pumpUploadQueue();
        await new Promise((r) => setTimeout(r, 15));
        bRace.pauseUploadJob('u14');
        // Resume immediately while Worker 1 is still rejecting
        bRace.resumeUploadJob('u14');
        // Simulate Worker 1 AbortError settling AFTER job.paused became false and runToken bumped
        rejectFirst(Object.assign(new Error('Aborted'), { name: 'AbortError' }));
        await new Promise((r) => setTimeout(r, 20));
        assert.notEqual(job.status, 'error', 'Stale worker AbortError after Resume must never mark job as error');
        if (resolveSecond) {
            resolveSecond({ ok: true, status: 200, json: async () => ({ ok: true }) });
        }
        await new Promise((r) => setTimeout(r, 20));
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 3. WYSIWYG adapter rejects ?path= traversal, double-encoded %252e%252e, invisible filler \u3164.trash, and raw .. before new URL() collapse
    const prevWin = globalThis.window;
    try {
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [
                    { url: '/_liveux-file-manager/download?profile=default&path=../.env', name: 'a.png', isImage: true },
                    { url: '/uploads/%252e%252e/secret.png', name: 'b.png', isImage: true },
                    { url: '/uploads/%E3%85%A4.trash/leak.png', name: 'c.png', isImage: true },
                    { url: 'https://cdn.example.com/a/../secret.png', name: 'd.png', isImage: true },
                    { url: '/_liveux-file-manager/download?path=../../.env&path=ok.png', name: 'e.png', isImage: true },
                    { url: 'https://cdn.example.com/media/clean.webp', name: 'clean.webp', isImage: true },
                ],
            },
        };
        const fakeEditor = {
            commands: { get: () => true },
            execute: () => { },
            model: { change: () => { } },
        };
        const kept = await ckMod.openFileManagerForCKEditor5(fakeEditor, { multiple: true });
        assert.deepEqual(kept.map((f) => f.url), ['https://cdn.example.com/media/clean.webp']);
    } finally {
        globalThis.window = prevWin;
    }

    // 4. PickerController: skeleton reserved name, trailing space, VS1..VS16, dangerous URL query/path segments & bubbling live:connect guard
    const p = new PickerController();
    assert.equal(p.isSafeRelativePath('con\uFE0F.png'), false, 'Skeleton Windows reserved name con+VS16 must be rejected');
    assert.equal(p.isSafeRelativePath('dir \uFE0F/a.png'), false, 'Trailing whitespace before VS16 must be rejected');
    assert.equal(p.isSafeRelativePath('sub /file.png'), false, 'Untrimmed segment whitespace must be rejected');
    assert.equal(p.isSafeRelativePath('photos/❤️.png'), true);
    assert.equal(p.isSafeUrl('/_liveux-file-manager/download?path=../.env'), false);
    assert.equal(p.isSafeUrl('/uploads/.trash/a.png'), false);
    assert.equal(p.isSafeUrl('/uploads/gallery/hero.webp'), true);

    // Bubbling live:connect from nested child component must NOT replace parent liveComponent
    const parentComp = { on() { }, off() { } };
    const childComp = { on() { }, off() { } };
    p.element = { closest: () => null, classList: { toggle() { } } };
    p.hasInputTarget = false;
    p.connect();
    const fakeLiveRoot = {};
    p.liveRoot = fakeLiveRoot;
    p.liveComponent = parentComp;
    p.boundLiveConnect({ target: {}, detail: { component: childComp } });
    assert.equal(p.liveComponent, parentComp, 'Nested child live:connect event must NOT hijack parent liveComponent');

    // 5. BrowserController: recursiveItems cleared on invalidateClientCaches, Ctrl+Shift+C DevTools not hijacked, sanitizeInlineSvg strips data-action & ev:onclick
    const bSec = new BrowserController();
    bSec.dirCache = new Map();
    bSec.treeCache = new Map();
    bSec.recursiveItems = [{ path: 'stale.png' }];
    bSec.invalidateClientCaches();
    assert.equal(bSec.recursiveItems, null, 'invalidateClientCaches must clear recursiveItems');

    let copyTriggered = false;
    bSec.isFileManagerActive = () => true;
    bSec.keyboardShortcutsValue = true;
    bSec.capabilitiesValue = { copy: true };
    bSec.selectedMap = new Map([['a.png', { path: 'a.png' }]]);
    bSec.isModalOpen = () => false;
    bSec.isLightboxOpen = () => false;
    bSec.isContextMenuOpen = () => false;
    bSec.isSettingsPopoverOpen = () => false;
    bSec.copyToClipboard = () => { copyTriggered = true; };
    const prevDoc = globalThis.document;
    try {
        globalThis.document = { activeElement: null };
        bSec.onKeydown({ ctrlKey: true, shiftKey: true, metaKey: false, altKey: false, key: 'C', code: 'KeyC', preventDefault() { } });
        assert.equal(copyTriggered, false, 'Ctrl+Shift+C (DevTools Inspect) must not be hijacked');
    } finally {
        globalThis.document = prevDoc;
    }

    // 6. DialogController ignores already-defaultPrevented events & openFileManager(null) does not throw
    const d = new DialogController();
    let handled = false;
    d.dialogTarget = { removeAttribute() { handled = true; } };
    await d.handleGlobalOpen({ defaultPrevented: true, preventDefault() { }, detail: {} });
    assert.equal(handled, false, 'Second DialogHost must skip already defaultPrevented open event');

    const prevWin2 = globalThis.window;
    const prevCE = globalThis.CustomEvent;
    try {
        globalThis.CustomEvent = class FakeCE { constructor(t, init) { this.type = t; this.detail = init?.detail; } };
        globalThis.window = { dispatchEvent: () => true };
        const resNull = await apiMod.openFileManager(null);
        assert.deepEqual(resNull, []);
    } finally {
        globalThis.window = prevWin2;
        globalThis.CustomEvent = prevCE;
    }

    // 7. Static CSS & Twig checks: 100dvh, touch checkboxes, [data-job-status] BiDi, RTL Lightbox arrows & removed dead groupedVolumes
    const coreCss14 = fs.readFileSync(path.join(pkgRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss14, /height:\s*100dvh;/);
    assert.match(coreCss14, /\.liveux-fm-card-check:focus-visible/);
    assert.match(coreCss14, /\[data-job-status\]/);

    const lightboxModSrc = fs.readFileSync(path.join(pkgRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lightboxModSrc, /data-lb-nav="prev"[^>]*>(?:‹|\$\{prevGlyph\})<\/button>/);
    assert.match(lightboxModSrc, /data-lb-nav="next"[^>]*>(?:›|\$\{nextGlyph\})<\/button>/);
    assert.match(coreCss14, /\[data-lb-nav\]/);
    const layoutTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/layout.html.twig'), 'utf8');
    assert.equal(layoutTwig.includes('this.groupedVolumes'), false, 'layout.html.twig must not perform unused this.groupedVolumes call');
});

test('19. Pass-15 hardening: leading-space HPP & backslash URL guards, CSS newline/element() & ev:onclick, upload final-chunk & paused-at-100%, lazy tree gating, 2x2 ImageEditor flip, Picker dynamic disabled & POSIX formatCount, Dialog focus restore, shortcuts & a11y/i18n parity', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const tinyMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tinymce_adapter.js')).href);
    const tipMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);
    const pkgRoot = path.resolve(assetsDir, '..');

    // 1. Leading-space query HPP, backslash authority/path bypass & encoded controls blocked across Picker, Browser & ALL 3 WYSIWYG adapters
    const hostileUrls = [
        '/_liveux-file-manager/download?%20path=../../etc/passwd',
        '/_liveux-file-manager/download?+path=..%2Fsecret.png',
        '/_liveux-file-manager/download?path=ok.png&+path=../../etc/passwd',
        '/_liveux-file-manager/download?+path[]=ok.png',
        'https://cdn.example.com\\..\\.trash\\secret.png',
        '/uploads/file%00.png',
        '/uploads/file%0d%0a.png',
    ];
    const pSec = new PickerController();
    const bSec = new BrowserController();
    for (const bad of hostileUrls) {
        assert.equal(pSec.isSafeUrl(bad), false, `Picker must reject ${bad}`);
        assert.equal(bSec.isSafeHttpOrPathUrl(bad), false, `Browser must reject ${bad}`);
    }
    // Encoded %70ath SVG download rewrite
    pSec.returnTypeValue = 'url';
    assert.equal(
        pSec.previewSrc('/_liveux-file-manager/download?profile=default&%70ath=logo.svg'),
        '/_liveux-file-manager/thumb?profile=default&%70ath=logo.svg',
    );
    // POSIX locale suffix in Picker formatCount
    pSec.localeValue = 'ar_SA.UTF-8';
    assert.equal(typeof pSec.formatCount(1234), 'string');
    assert.ok(pSec.formatCount(1234).length > 0);

    // WYSIWYG adapters reject hostile URLs, respect destroyed editor & handle Tiptap without link mark
    const prevWin = globalThis.window;
    try {
        for (const bad of hostileUrls) {
            globalThis.window = {
                LiveUXFileManager: { open: async () => [{ url: bad, name: 'x.png', isImage: true }] },
            };
            let tinyCalled = false;
            await tinyMod.createTinyMceFilePicker()(() => { tinyCalled = true; }, '', { filetype: 'image' });
            assert.equal(tinyCalled, false, `TinyMCE must reject ${bad}`);
            const ckRes = await ckMod.openFileManagerForCKEditor5({ model: { change() { } }, commands: { get: () => true }, execute() { } });
            assert.deepEqual(ckRes, [], `CKEditor5 must reject ${bad}`);
            const tipRes = await tipMod.insertFromFileManager({ chain: () => ({ focus() { return this; }, setImage() { return this; }, insertContent() { return this; }, run() { } }) });
            assert.deepEqual(tipRes, [], `Tiptap must reject ${bad}`);
        }
        // Destroyed editors after await must no-op cleanly
        globalThis.window = { LiveUXFileManager: { open: async () => [{ url: '/uploads/a.png', name: 'a.png', isImage: true }] } };
        let ckExec = false;
        assert.deepEqual(await ckMod.openFileManagerForCKEditor5({ state: 'destroyed', model: { change() { } }, commands: { get: () => true }, execute() { ckExec = true; } }), []);
        assert.equal(ckExec, false);
        let tipRun = false;
        assert.deepEqual(await tipMod.insertFromFileManager({ isDestroyed: true, chain: () => ({ focus() { return this; }, run() { tipRun = true; } }) }), []);
        assert.equal(tipRun, false);
        // Tiptap without link mark falls back to plain text node without throwing
        globalThis.window = { LiveUXFileManager: { open: async () => [{ url: '/uploads/doc.pdf', name: 'doc.pdf', isImage: false }] } };
        const tipNodes = [];
        await tipMod.insertFromFileManager({
            schema: { marks: {} },
            chain: () => ({
                focus() { return this; },
                insertContent(node) { tipNodes.push(node); return this; },
                run() { },
            }),
        });
        assert.equal(tipNodes[0]?.type, 'text');
        assert.equal(tipNodes[0]?.marks, undefined, 'Tiptap must omit link mark when schema lacks link extension');
    } finally {
        globalThis.window = prevWin;
    }

    // 2. CSS W3C newline-terminating string + element() + Dialog focus restore & namespaced ev:onclick scrub
    const dSec = new DialogController();
    const dlgRuntime15 = await import(pathToFileURL(path.join(assetsDir, 'js/dialog_runtime_module.js')).href);
    assert.equal(dlgRuntime15.hasUnsafeCssValue("background: \"x\n\" url(https://evil.example/a)"), true);
    assert.equal(dlgRuntime15.hasUnsafeCssValue('background: -moz-element(#secret)'), true);
    assert.equal(bSec.hasUnsafeSvgCss("fill: \"x\n\" url(https://evil.example/a)"), true);
    assert.equal(bSec.hasUnsafeSvgCss('filter: element(#x)'), true);

    let triggerFocused = false;
    const prevBtn = { isConnected: true, focus() { triggerFocused = true; } };
    dSec.previousActiveElement = prevBtn;
    dSec.onDialogClose();
    assert.equal(triggerFocused, true, 'DialogController.onDialogClose() must restore focus to previousActiveElement');

    // 3. Upload final-chunk completed:false data-loss guard & Paused-at-100% completion + chunk 0 cancel cleanup
    const bUp = new BrowserController();
    bUp.isDisconnected = false;
    bUp.activeUploads = 0;
    bUp.uploadUrlValue = '/_liveux-file-manager/upload';
    bUp.actionUrlValue = '/_liveux-file-manager/action';
    bUp.maxRetriesValue = 0;
    bUp.csrfHeaders = () => ({});
    bUp.renderUploadQueue = () => { };
    bUp.showStatus = () => { };
    bUp.pumpUploadQueue = () => { };
    bUp.maybeFlushPostUploadRefresh = async () => { };
    bUp.t = (k) => k;

    const prevFetch = globalThis.fetch;
    try {
        // Case A: Final chunk returns ok:true, completed:false -> MUST NOT silently discard; resets chunkIndex=0 & marks error
        globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ ok: true, completed: false }) });
        const lostJob = { id: 'u15a', file: { name: 'a.bin', size: 100, slice: () => new Blob(['x']) }, chunkSize: 50, chunkIndex: 1, totalChunks: 2, targetDir: '', volume: 'local', status: 'uploading', paused: false, cancelled: false, retryCount: 0, error: null, runToken: 0, activeWorkers: 0 };
        bUp.uploadJobs = [lostJob];
        await bUp.processUploadJob(lostJob);
        assert.equal(lostJob.status, 'error', 'Final chunk with completed:false must fail instead of silently discarding');
        assert.equal(lostJob.chunkIndex, 0, 'Final chunk with completed:false must reset chunkIndex to 0 for clean retry');
        assert.equal(bUp.uploadJobs.length, 1);

        // Case B: Paused mid-flight on final chunk -> server already committed, so job MUST complete and schedule refresh
        const pausedFinalJob = { id: 'u15b', file: { name: 'b.bin', size: 100, slice: () => new Blob(['x']) }, chunkSize: 100, chunkIndex: 0, totalChunks: 1, targetDir: '', volume: 'local', status: 'uploading', paused: false, cancelled: false, retryCount: 0, error: null, runToken: 0, activeWorkers: 0 };
        globalThis.fetch = async () => {
            pausedFinalJob.paused = true;
            return { ok: true, status: 200, json: async () => ({ ok: true, completed: true }) };
        };
        bUp.uploadJobs = [pausedFinalJob];
        bUp.needsPostUploadRefresh = false;
        await bUp.processUploadJob(pausedFinalJob);
        assert.equal(bUp.uploadJobs.length, 0, 'Final chunk committed server-side must complete even if paused mid-flight');
        assert.equal(bUp.needsPostUploadRefresh, true);

        // Case C: Cancelling chunked job while uploading chunk 0 still sends abortUpload cleanup
        let abortedId = null;
        bUp.callAction = async (act, payload) => { if (act === 'abortUpload') abortedId = payload.uploadId; };
        const chunk0Job = { id: 'u15c', file: { name: 'c.bin', size: 500 }, totalChunks: 5, chunkIndex: 0, status: 'uploading', preFlightError: false, volume: 'local', targetDir: '' };
        bUp.uploadJobs = [chunk0Job];
        bUp.cancelUploadJob('u15c');
        assert.equal(abortedId, 'u15c', 'Cancelling active chunk-0 multi-chunk upload must trigger server abortUpload');
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 4. Lazy tree gating when show_folder_tree=false: refreshFullTree() skips fetch unless allowHidden=true
    const bGate = new BrowserController();
    bGate.volumeValue = 'local';
    bGate.showTreeValue = false;
    bGate.hasSidebarTarget = true;
    bGate.treeUrlValue = '/_liveux-file-manager/tree';
    bGate.treeCache = new Map([['local', [{ path: 'old' }]]]);
    let treeFetched = 0;
    const prevFetch2 = globalThis.fetch;
    try {
        globalThis.fetch = async () => { treeFetched += 1; return { ok: true, json: async () => ({ ok: true, folders: [] }) }; };
        await bGate.refreshFullTree(true, false, false);
        assert.equal(treeFetched, 0, 'Hidden sidebar refreshFullTree must not fetch /tree');
        assert.equal(bGate.treeCache.has('local'), false, 'Hidden forced refresh must evict stale treeCache entry');
        bGate.renderSidebarTree = () => { };
        await bGate.refreshFullTree(false, false, true);
        assert.equal(treeFetched, 1, 'openMoveModal allowHidden=true must fetch /tree on demand');
    } finally {
        globalThis.fetch = prevFetch2;
    }

    // 5. Picker dynamic disabled (<fieldset disabled> via :disabled + post-await disabled guard)
    const pDis = new PickerController();
    pDis.hasInputTarget = true;
    pDis.inputTarget = { ...createFakeEl('input'), disabled: false, matches: (sel) => sel === ':disabled' };
    assert.equal(pDis.isDisabled(), true, 'Picker must detect inherited <fieldset disabled> via :disabled');

    // 6. BrowserController shortcuts: AZERTY/Arabic zoom & '?' (U+061F)
    const bKey = new BrowserController();
    bKey.keyboardShortcutsValue = true;
    bKey.isFileManagerActive = () => true;
    bKey.isModalOpen = () => false;
    bKey.isContextMenuOpen = () => false;
    bKey.isSettingsPopoverOpen = () => false;
    let zoomInCount = 0;
    let zoomResetCount = 0;
    let shortcutsOpened = 0;
    bKey.lightboxZoomIn = () => { zoomInCount += 1; };
    bKey.lightboxZoomReset = () => { zoomResetCount += 1; };
    bKey.openShortcutsModal = () => { shortcutsOpened += 1; };
    const prevDoc = globalThis.document;
    try {
        globalThis.document = { activeElement: null };
        await bKey.loadKeyboardModule();
        bKey.isLightboxOpen = () => true;
        bKey.onKeydown({ key: 'à', code: 'Digit0', ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, preventDefault() { } });
        bKey.onKeydown({ key: '٪', code: 'Equal', ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, preventDefault() { } });
        assert.equal(zoomResetCount, 1, 'Digit0 code must reset Lightbox zoom on AZERTY/non-Latin keyboards');
        assert.equal(zoomInCount, 1, 'Equal code must zoom in Lightbox on non-Latin keyboards');
        bKey.isLightboxOpen = () => false;
        bKey.onKeydown({ key: '؟', code: 'Slash', ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, preventDefault() { } });
        assert.equal(shortcutsOpened, 1, 'Arabic question mark U+061F must open shortcuts modal');
    } finally {
        globalThis.document = prevDoc;
    }

    // 7. Static Twig, CSS & 3-language YAML translation key parity assertions
    const topbarTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/parts/_topbar.html.twig'), 'utf8');
    const sidebarTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/parts/_sidebar.html.twig'), 'utf8');
    const pickerTwig = fs.readFileSync(path.join(pkgRoot, 'templates/form/picker.html.twig'), 'utf8');
    const coreCss15 = fs.readFileSync(path.join(pkgRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(topbarTwig, /aria-haspopup="true"/);
    assert.match(topbarTwig, /ui\.select_volume/);
    assert.match(topbarTwig, /this\.isRtl \? 'Alt\+→' : 'Alt\+←'/);
    assert.match(sidebarTwig, /class="liveux-fm-tree"\s+role="tree"/);
    assert.match(pickerTwig, /<div class="liveux-fm-picker-dropzone"[^>]*data-\{\{ ctrl \}\}-target="dropzone"/);
    assert.match(coreCss15, /\.liveux-fm-sort-group:focus-within/);
    assert.match(coreCss15, /\.liveux-fm-tree-row:focus-visible/);
    for (const lang of ['en', 'tr', 'fr']) {
        const yaml = fs.readFileSync(path.join(pkgRoot, `translations/LiveUXFileManagerBundle.${lang}.yaml`), 'utf8');
        for (const key of ['key_delete:', 'key_space:', 'key_backspace:', 'select_volume:']) {
            assert.equal(yaml.includes(key), true, `${lang} translation must define ${key}`);
        }
    }
});

test('20. Mobile-first modal & offcanvas UX: mobile_dialog_mode API/Dialog/Picker wiring, auto-collapsed mobile sidebar drawer, backdrop & auto-close, clean 2-row topbar & zero-overflow footer', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const apiMod = await import(pathToFileURL(path.join(assetsDir, 'js/file_manager_api.js')).href);
    const pkgRoot = path.resolve(assetsDir, '..');

    // 1. openFileManager() forwards mobileMode option
    const prevWin = globalThis.window;
    const prevCE = globalThis.CustomEvent;
    let capturedDetail = null;
    try {
        globalThis.CustomEvent = class FakeCE { constructor(t, init) { this.type = t; this.detail = init?.detail; } };
        globalThis.window = {
            dispatchEvent(ev) {
                capturedDetail = ev.detail;
                ev.detail.resolve([]);
                return false;
            },
        };
        await apiMod.openFileManager({ mode: 'modal', mobileMode: 'sheet' });
        assert.equal(capturedDetail?.mobileMode, 'sheet');
    } finally {
        globalThis.window = prevWin;
        globalThis.CustomEvent = prevCE;
    }

    // 2. DialogController validates mobileMode allowlist & inherits data-mobile-dialog-mode from profile when unset
    const dlg = new DialogController();
    dlg.dialogTarget = createFakeEl('dialog');
    dlg.bodyTarget = createFakeEl('div');
    dlg.frameUrlValue = '/_liveux-file-manager/dialog';
    dlg.loadedKey = JSON.stringify(['default', '', '', 'modal', 0, '', '', '', 'all']);
    const fakeInner = createFakeEl('div');
    fakeInner.setAttribute('data-mobile-dialog-mode', 'sheet');
    dlg.bodyTarget.querySelector = () => fakeInner;
    await dlg.handleGlobalOpen({ detail: { profile: 'default', mode: 'modal', mobileMode: 'bogus_mode' } });
    assert.equal(dlg.dialogTarget.getAttribute('data-mobile-mode'), 'sheet', 'Unrecognized mobileMode must fall back to profile data-mobile-dialog-mode');
    await dlg.handleGlobalOpen({ detail: { profile: 'default', mode: 'modal', mobileMode: 'fullscreen' } });
    assert.equal(dlg.dialogTarget.getAttribute('data-mobile-mode'), 'fullscreen', 'Explicit mobileMode=fullscreen must override profile default');

    // 3. PickerController forwards mobileModeValue to openFn
    const prevWinPicker = globalThis.window;
    let pickerOpenOpts = null;
    try {
        globalThis.window = {
            LiveUXFileManager: {
                open: async (opts) => { pickerOpenOpts = opts; return []; },
            },
        };
        const p = new PickerController();
        p.profileValue = 'default';
        p.modeValue = 'offcanvas';
        p.positionValue = 'end';
        p.mobileModeValue = 'sheet';
        p.hasInputTarget = true;
        p.inputTarget = createFakeEl('input');
        await p.open();
        assert.equal(pickerOpenOpts?.mobileMode, 'sheet');
    } finally {
        globalThis.window = prevWinPicker;
    }

    // 4. BrowserController mobile viewport: sidebar auto-collapses on mobile, closes on navigate/toggleTrash/Escape, and empty footer pager hides cleanly
    const prevWinMob = globalThis.window;
    try {
        globalThis.window = { matchMedia: (q) => ({ matches: q.includes('767.98px') }) };
        const b = new BrowserController();
        b.hasSidebarTarget = true;
        b.sidebarTarget = createFakeEl('aside');
        b.hasShellTarget = true;
        b.shellTarget = createFakeEl('div');
        b.showTreeValue = true;
        assert.equal(b.isMobileViewport(), true);
        assert.equal(b.isMobileSidebarOpen(), true);

        // navigate() auto-closes mobile sidebar drawer
        let navCalled = false;
        b.navigateTo = async () => { navCalled = true; };
        await b.navigate({ currentTarget: { dataset: { path: 'photos', volume: 'local' } } });
        assert.equal(navCalled, true);
        assert.equal(b.showTreeValue, false);
        assert.equal(b.sidebarTarget.classList.contains('liveux-fm-hidden'), true);
        assert.equal(b.shellTarget.dataset.sidebarOpen, 'false');

        // Escape closes open mobile sidebar before closing outer dialog
        b.showTreeValue = true;
        b.sidebarTarget.classList.remove('liveux-fm-hidden');
        b.shellTarget.dataset.sidebarOpen = 'true';
        let cancelPrevented = false;
        b.isContextMenuOpen = () => false;
        b.isLightboxOpen = () => false;
        b.isModalOpen = () => false;
        b.isSettingsPopoverOpen = () => false;
        b.hideContextMenu = () => { };
        b.closeLightbox = () => { };
        b.closeModal = () => { };
        b.onDialogCancel({ preventDefault() { cancelPrevented = true; } });
        assert.equal(cancelPrevented, true, 'onDialogCancel must close open mobile sidebar instead of dismissing outer dialog');
        assert.equal(b.showTreeValue, false);

        // Single-page modal footer hides empty .liveux-fm-footer-pager even when showFooter=true
        b.capabilitiesValue = { showFooter: true, showPerPageSelector: true };
        b.perPageOptionsValue = [24, 48];
        b.perPageValue = 24;
        b.hasPaginationBarTarget = true;
        b.paginationBarTarget = createFakeEl('div');
        b.paginationBarTarget.classList.add('liveux-fm-footer-pager');
        b.hasPagerGroupTarget = true;
        b.pagerGroupTarget = createFakeEl('div');
        b.updatePagination(5, 1, 1);
        assert.equal(b.paginationBarTarget.classList.contains('liveux-fm-hidden'), true, 'Empty mobile footer pager must hide on single-page dialogs');
    } finally {
        globalThis.window = prevWinMob;
    }

    // 5. Static Twig & CSS mobile architecture checks
    const dialogHostTwig = fs.readFileSync(path.join(pkgRoot, 'templates/components/DialogHost.html.twig'), 'utf8');
    const browserTwig = fs.readFileSync(path.join(pkgRoot, 'templates/components/Browser.html.twig'), 'utf8');
    const layoutTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/layout.html.twig'), 'utf8');
    const topbarTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/parts/_topbar.html.twig'), 'utf8');
    const footerTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/parts/_footer.html.twig'), 'utf8');
    const coreCss = fs.readFileSync(path.join(pkgRoot, 'assets/styles/core.css'), 'utf8');

    assert.match(dialogHostTwig, /data-mobile-mode="auto"/);
    assert.match(browserTwig, /data-mobile-dialog-mode="\{\{\s*this\.resolvedMobileDialogMode\s*\}\}"/);
    assert.match(layoutTwig, /liveux-fm-sidebar-backdrop/);
    assert.match(topbarTwig, /liveux-fm-topbar-end/);
    assert.match(topbarTwig, /liveux-fm-topbar-close/);
    assert.match(footerTwig, /liveux-fm-footer-actions/);
    assert.match(coreCss, /dialog\.liveux-fm-dialog\s+\.liveux-fm-body\s*\{\s*min-height:\s*0;/);
    assert.match(coreCss, /data-mobile-mode="sheet"/);
    assert.match(coreCss, /data-mobile-mode="fullscreen"/);
    assert.match(coreCss, /env\(safe-area-inset-bottom/);
    assert.match(coreCss, /\.liveux-fm-footer-actions\s*\{[\s\S]*grid-template-columns:\s*repeat\(2,/);
    assert.match(coreCss, /html\.liveux-fm-scroll-lock\s*\{\s*overflow:\s*hidden;/);
    assert.match(coreCss, /\.liveux-fm-shell\s+\.liveux-fm-sidebar-fallback\s*\{\s*display:\s*none\s*!important;/);
    assert.match(coreCss, /@media\s*\(hover:\s*none\),\s*\(pointer:\s*coarse\)[\s\S]*\.liveux-fm-folder-tile:hover\s+\.liveux-fm-folder-count[\s\S]*opacity:\s*1;/);
});

test('21. Pass-16 hardening: mobile CSS specificity, dialog loading/error close & async close race, unstyled opaque surfaces, hidden inspector bandwidth guard, dialog clipboard, single-pass t() & picker inheritance', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const pkgRoot = path.resolve(assetsDir, '..');
    const coreCss = fs.readFileSync(path.join(pkgRoot, 'assets/styles/core.css'), 'utf8');
    const dialogHostTwig = fs.readFileSync(path.join(pkgRoot, 'templates/components/DialogHost.html.twig'), 'utf8');
    const pickerTwig = fs.readFileSync(path.join(pkgRoot, 'templates/form/picker.html.twig'), 'utf8');

    // 1. Mobile CSS specificity (0,4,1), unstyled opaque elevated tokens, fallback close, modal footer wrap & ctx safe-area
    assert.match(coreCss, /dialog\.liveux-fm-dialog\[data-mode\]\[data-position\]\[data-mobile-mode="fullscreen"\]/);
    assert.match(coreCss, /dialog\.liveux-fm-dialog\[data-mode\]\[data-position\]\[data-mobile-mode="sheet"\]/);
    assert.match(coreCss, /--liveux-fm-elevated-bg:\s*#ffffff;/);
    assert.match(coreCss, /dialog\.liveux-fm-dialog\s+\[data-liveux-theme="unstyled"\]/);
    assert.match(coreCss, /\.liveux-fm-dialog-fallback-close\s*\{/);
    assert.match(coreCss, /\.liveux-fm-modal-footer\s*\{[\s\S]*flex-wrap:\s*wrap;/);
    assert.match(coreCss, /padding:\s*10px 12px calc\(18px \+ env\(safe-area-inset-bottom/);
    assert.match(dialogHostTwig, /data-liveux--file-manager-bundle--dialog-close-label-value=/);
    assert.match(pickerTwig, /mobile_mode\|default\(''\)/);

    // 2. DialogController: loading/error states render close button & onDialogClose ignores stale close when reopened
    const prevDoc = globalThis.document;
    const makeTreeEl = (tag) => {
        const el = createFakeEl(tag);
        el.children = [];
        el.appendChild = (child) => { el.children.push(child); return child; };
        el.replaceChildren = (...nodes) => { el.children = [...nodes]; };
        return el;
    };
    try {
        globalThis.document = {
            createElement: (tag) => makeTreeEl(tag),
            documentElement: { dir: 'ltr', lang: 'en' },
        };
        const dlg = new DialogController();
        dlg.dialogTarget = makeTreeEl('dialog');
        dlg.bodyTarget = makeTreeEl('div');
        dlg.closeLabelValue = 'Kapat';
        dlg.errorMessageValue = 'Load failed';

        dlg.renderLoading();
        const loadingCard = dlg.bodyTarget.children[0];
        assert.equal(loadingCard?.className, 'liveux-fm-dialog-loading');
        assert.equal(loadingCard?.children[0]?.className, 'liveux-fm-dialog-fallback-close');
        assert.equal(loadingCard?.children[0]?.getAttribute('aria-label'), 'Kapat');

        dlg.renderError('Network lost');
        const errCard = dlg.bodyTarget.children[0];
        assert.equal(errCard?.className, 'liveux-fm-dialog-error');
        assert.equal(errCard?.textContent, 'Network lost');
        assert.equal(errCard?.children[0]?.className, 'liveux-fm-dialog-fallback-close');

        // Stale async native 'close' event must NOT abort a reopened dialog
        let aborted = false;
        let resolvedPrematurely = false;
        dlg.dialogTarget.open = true;
        dlg.fetchController = { abort() { aborted = true; } };
        dlg.pendingResolve = () => { resolvedPrematurely = true; };
        dlg.onDialogClose({ type: 'close' });
        assert.equal(aborted, false, 'Stale close event while dialog.open=true must not abort new fetch');
        assert.equal(resolvedPrematurely, false, 'Stale close event while dialog.open=true must not resolve new promise');
    } finally {
        globalThis.document = prevDoc;
    }

    // 3. PickerController defaults mobileMode to '' so profile ui.mobile_dialog_mode is inherited
    const prevWinPicker = globalThis.window;
    try {
        let seenOpts = null;
        globalThis.window = {
            LiveUXFileManager: {
                open: async (opts) => { seenOpts = opts; return []; },
            },
        };
        const p = new PickerController();
        p.profileValue = 'default';
        p.modeValue = 'modal';
        p.positionValue = 'end';
        p.mobileModeValue = '';
        p.hasInputTarget = true;
        p.inputTarget = createFakeEl('input');
        await p.open();
        assert.equal(seenOpts?.mobileMode, '');
    } finally {
        globalThis.window = prevWinPicker;
    }

    // 4. BrowserController: single-pass t(), toggleSidebar re-render, hidden mobile inspector probe guard,
    //    closeSettingsPopover aria-expanded, dialog-scoped clipboard textarea, uploadTargetDir lifecycle & Trash wrap
    const prevWinB = globalThis.window;
    const prevDocB = globalThis.document;
    const prevImage = globalThis.Image;
    const prevNav = globalThis.navigator;
    try {
        let imageProbeCreated = 0;
        globalThis.Image = class {
            constructor() { imageProbeCreated++; }
        };
        globalThis.window = {
            matchMedia: (q) => ({ matches: q.includes('991.98px') || q.includes('767.98px') }),
        };

        const b = new BrowserController();
        b.i18nValue = {
            'move.msg': 'Move %name% to %target%',
            'footer.selected_single': '%name% (%size%)',
            'trash.title': 'Trash',
            'trash.back': 'Back',
            'trash.empty': 'Empty',
        };
        assert.equal(
            b.t('move.msg', { name: 'sale_%target%.jpg', target: 'archive' }),
            'Move sale_%target%.jpg to archive',
            'Single-pass t() must not expand placeholder tokens inside filenames',
        );

        // toggleSidebar re-renders cached tree on reopen
        let treeRendered = 0;
        b.hasSidebarTarget = true;
        b.sidebarTarget = createFakeEl('aside');
        b.hasShellTarget = true;
        b.shellTarget = createFakeEl('div');
        b.showTreeValue = false;
        b.volumeValue = 's3';
        b.treeCache = new Map([['s3', []]]);
        b.renderSidebarTree = () => { treeRendered++; };
        b.toggleSidebar();
        assert.equal(treeRendered, 1, 'toggleSidebar() must re-render sidebar tree even on cache hit');

        // Hidden mobile inspector skips Image probe while still updating footer status
        b.hasInspectorTarget = true;
        b.inspectorTarget = createFakeEl('aside');
        b.inspectorModeValue = 'on_select';
        b.hasFooterStatusTarget = true;
        b.footerStatusTarget = createFakeEl('span');
        b.capabilitiesValue = { showFooter: true };
        b.selectedMap = new Map([['hero.jpg', { path: 'hero.jpg' }]]);
        b.getActiveItemList = () => [{ path: 'hero.jpg', name: 'hero.jpg', kind: 'file', isImage: true, size: 1024, url: '/uploads/hero.jpg' }];
        b.renderInspector();
        assert.equal(b.isInspectorHidden(), true);
        assert.equal(imageProbeCreated, 0, 'Hidden mobile inspector must not download full-resolution images');
        assert.match(b.footerStatusTarget.textContent, /hero\.jpg/);

        // closeSettingsPopover resets aria-expanded="false"
        const settingsBtn = createFakeEl('button');
        settingsBtn.setAttribute('aria-expanded', 'true');
        b.element = createFakeEl('div');
        b.element.querySelector = (sel) => (sel.includes('toggleSettings') ? settingsBtn : null);
        b.hasSettingsPopoverTarget = true;
        b.settingsPopoverTarget = createFakeEl('div');
        b.settingsPopoverTarget.classList.add('is-open');
        b.closeSettingsPopover();
        assert.equal(b.settingsPopoverTarget.classList.contains('is-open'), false);
        assert.equal(settingsBtn.getAttribute('aria-expanded'), 'false');

        // copyTextToClipboard mounts textarea inside enclosing <dialog> (not inert document.body)
        const fakeDialog = createFakeEl('dialog');
        const fakeBody = createFakeEl('body');
        b.element.closest = (sel) => (sel === 'dialog' ? fakeDialog : null);
        let mountedInDialog = false;
        const origAppend = fakeDialog.appendChild.bind(fakeDialog);
        fakeDialog.appendChild = (node) => { mountedInDialog = true; return origAppend(node); };
        Object.defineProperty(globalThis, 'navigator', { value: {}, configurable: true });
        globalThis.document = {
            body: fakeBody,
            createElement: (tag) => {
                const el = createFakeEl(tag);
                el.select = () => { };
                el.remove = () => { };
                return el;
            },
            execCommand: () => true,
        };
        const copied = await b.copyTextToClipboard('/uploads/a.jpg');
        assert.equal(copied, true);
        assert.equal(mountedInDialog, true, 'Fallback clipboard textarea must mount inside <dialog> to avoid top-layer inertness');

        // uploadTargetDir stays set during onFileInputChange while upload modal is open, clears on closeModal()
        b.uploadTargetDir = 'invoices';
        b.hasModalBackdropTarget = true;
        b.modalBackdropTarget = createFakeEl('div');
        b.modalBackdropTarget.classList.add('is-open');
        b.hasModalBodyTarget = true;
        b.modalBodyTarget = createFakeEl('div');
        b.enqueueFiles = () => { };
        b.onFileInputChange({ target: { files: [{ name: 'a.pdf' }], value: 'x' } });
        assert.equal(b.uploadTargetDir, 'invoices');
        b.closeModal();
        assert.equal(b.uploadTargetDir, null);

        // renderTrash header includes liveux-fm-row-wrap & context quickbar rejects data:image href
        b.hasContentAreaTarget = true;
        b.contentAreaTarget = createFakeEl('div');
        await b.renderTrash([]);
        assert.match(b.contentAreaTarget.innerHTML, /liveux-fm-row-between liveux-fm-row-wrap/);
        const ctxMod21 = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);
        const quickHtml = ctxMod21.buildItemQuickBarHtml(b, {
            isFolder: false,
            caps: { download: true },
            isPinned: false,
            downloadUrl: 'data:image/png;base64,AAAA',
        });
        assert.doesNotMatch(quickHtml, /href="data:/);
    } finally {
        globalThis.window = prevWinB;
        globalThis.document = prevDocB;
        globalThis.Image = prevImage;
        Object.defineProperty(globalThis, 'navigator', { value: prevNav, configurable: true });
    }
});

test('22. Pass-17 hardening: percent-encoded BiDi/C1 URL guards across all 6 JS files, 5-theme dark/unstyled/daisyui tokens, DnD overlay unlock, inline modal/lightbox Escape & Tab trap, touch/keyboard picker reorder, fallback history & RTL/mobile polish', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const ckMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/ckeditor5_adapter.js')).href);
    const tinyMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tinymce_adapter.js')).href);
    const tipMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href);
    const pkgRoot = path.resolve(assetsDir, '..');

    // 1. Percent-encoded BiDi RLO (%E2%80%AE), ZWSP (%E2%80%8B), BOM (%EF%BB%BF), C1 (%C2%85) rejected across all 6 JS files
    const pSec = new PickerController();
    const bSec = new BrowserController();
    const dSec = new DialogController();
    const spoofUrls = [
        '/uploads/report%E2%80%AEgnp.exe',
        '/uploads/a%E2%80%8Bb.png',
        '/uploads/%EF%BB%BFhidden.jpg',
        '/uploads/ctrl%C2%85file.png',
        '/uploads/double%25E2%2580%25AE.png',
    ];
    for (const u of spoofUrls) {
        assert.equal(pSec.isSafeUrl(u), false, `Picker must reject ${u}`);
        assert.equal(bSec.isSafeHttpOrPathUrl(u), false, `Browser must reject ${u}`);
        assert.equal(dSec.isSafeSameOriginPath(u), false, `Dialog must reject ${u}`);
    }
    assert.equal(pSec.extractFilename('/uploads/report%E2%80%AEgnp.exe'), 'reportgnp.exe', 'extractFilename must strip decoded BiDi RLO control chars');

    // Verify all 3 WYSIWYG adapters reject percent-encoded BiDi URLs
    const prevWinAd = globalThis.window;
    try {
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [{ url: '/uploads/report%E2%80%AEgnp.exe', name: 'bad.png', isImage: true }],
            },
        };
        let ckInserted = false;
        await ckMod.openFileManagerForCKEditor5({ model: { change() { ckInserted = true; } } });
        assert.equal(ckInserted, false, 'CKEditor5 adapter must reject percent-encoded BiDi URL');

        let tinyCb = null;
        await tinyMod.createTinyMceFilePicker()((u) => { tinyCb = u; }, '', {});
        assert.equal(tinyCb, null, 'TinyMCE adapter must reject percent-encoded BiDi URL');

        let tipRan = false;
        await tipMod.insertFromFileManager({
            schema: { marks: {} },
            chain: () => ({ focus() { return this; }, insertContent() { tipRan = true; return this; }, run() { } }),
        });
        assert.equal(tipRan, false, 'Tiptap adapter must reject percent-encoded BiDi URL');
    } finally {
        globalThis.window = prevWinAd;
    }

    // 2. DnD overlay unlock on onFolderDragLeave when externalDragDepth === 0 + stale this.dragging cleared on applyClientView
    const bDnd = new BrowserController();
    bDnd.dragging = null;
    bDnd.externalDragDepth = 0;
    let overlayHidden = 0;
    bDnd.hideDropOverlay = () => { overlayHidden += 1; };
    bDnd.showDropOverlay = () => { };
    const fakeFolderNode = createFakeEl('div');
    fakeFolderNode.contains = () => false;
    bDnd.onFolderDragLeave({ currentTarget: fakeFolderNode, relatedTarget: null });
    assert.equal(overlayHidden, 1, 'Leaving sidebar/breadcrumb folder with externalDragDepth=0 must hide drop overlay');

    bDnd.dragging = { path: 'a.jpg' };
    bDnd.hasContentAreaTarget = false;
    bDnd.cancelScheduledRender = () => { };
    bDnd.applyClientView();
    assert.equal(bDnd.dragging, null, 'applyClientView must clear stale internal dragging state');

    // 3. Inline mode Escape & Tab trap when focus drops to document.body inside open modal/lightbox
    const prevDocA11y = globalThis.document;
    try {
        const fakeBody = createFakeEl('body');
        const btnA = createFakeEl('button');
        const btnB = createFakeEl('button');
        let focusedBtn = null;
        btnA.focus = () => { focusedBtn = btnA; };
        btnB.focus = () => { focusedBtn = btnB; };
        globalThis.document = { body: fakeBody, activeElement: fakeBody };

        const bA11y = new BrowserController();
        bA11y.isFullscreen = false;
        bA11y.element = createFakeEl('div');
        bA11y.element.contains = () => false;
        bA11y.hasModalBackdropTarget = true;
        bA11y.modalBackdropTarget = createFakeEl('div');
        bA11y.modalBackdropTarget.classList.add('is-open');
        bA11y.modalBackdropTarget.querySelector = () => null;
        bA11y.modalBackdropTarget.querySelectorAll = () => [btnA, btnB];
        bA11y.modalBackdropTarget.contains = (el) => el === btnA || el === btnB;
        assert.equal(bA11y.isFileManagerActive(), true, 'Open modal must keep isFileManagerActive() true even when activeElement is document.body');

        // Tab wraps cleanly from outside/last -> first
        let tabPrevented = false;
        bA11y.onKeydown({ key: 'Tab', shiftKey: false, preventDefault() { tabPrevented = true; } });
        assert.equal(tabPrevented, true);
        assert.equal(focusedBtn, btnA, 'Tab must trap focus into first modal focusable');

        // Shift+Tab on first wraps to last
        globalThis.document.activeElement = btnA;
        tabPrevented = false;
        bA11y.onKeydown({ key: 'Tab', shiftKey: true, preventDefault() { tabPrevented = true; } });
        assert.equal(tabPrevented, true);
        assert.equal(focusedBtn, btnB, 'Shift+Tab on first control must wrap to last modal focusable');
    } finally {
        globalThis.document = prevDocA11y;
    }

    // 4. Touch & Keyboard multi-picker gallery reorder
    const pRe = new PickerController();
    pRe.hasInputTarget = true;
    pRe.inputTarget = createFakeEl('input');
    pRe.inputTarget.value = JSON.stringify(['/uploads/a.jpg', '/uploads/b.jpg', '/uploads/c.jpg']);
    pRe.hasGalleryGridTarget = true;
    pRe.galleryGridTarget = createFakeEl('div');
    pRe.element = createFakeEl('div');
    pRe.variantValue = 'card';
    pRe.multipleValue = true;
    pRe.syncView = () => { };
    await pRe.loadGalleryModule();
    pRe.moveGalleryItem({ currentTarget: { dataset: { index: '0', delta: '1' } }, preventDefault() { }, stopPropagation() { } });
    assert.deepEqual(JSON.parse(pRe.inputTarget.value), ['/uploads/b.jpg', '/uploads/a.jpg', '/uploads/c.jpg']);
    pRe.renderGallery();
    assert.match(pRe.galleryGridTarget.innerHTML, /liveux-fm-picker-reorder-btn/, 'Gallery cards must render touch-accessible reorder buttons');

    // 5. Fallback history reconciliation & switchVolume rollback safety
    const bHist = new BrowserController();
    bHist.expandedFolders = new Set(['local::dead', 'local::dead/child', 'local::alive']);
    bHist.history = [
        { volume: 'local', path: '' },
        { volume: 'local', path: 'dead' },
        { volume: 'local', path: 'dead/child' },
    ];
    bHist.historyIndex = 2;
    bHist.syncNavButtons = () => { };
    await bHist.reconcileFallbackNavigationState('local', 'dead/child', '');
    assert.equal(bHist.expandedFolders.has('local::dead/child'), false);
    assert.deepEqual(bHist.history[bHist.historyIndex], { volume: 'local', path: '' });

    const bVol = new BrowserController();
    bVol.volumeValue = 'local';
    bVol.volumeLabelValue = 'Local Disk';
    let labelAtNavStart = null;
    bVol.navigateTo = async () => { labelAtNavStart = bVol.volumeLabelValue; return false; };
    await bVol.switchVolume({ currentTarget: { value: 's3', selectedIndex: 0, options: [{ text: 'Broken S3' }] } });
    assert.equal(labelAtNavStart, 'Local Disk', 'switchVolume must not overwrite volumeLabelValue before navigateTo captures navRollbackBase');

    // 6. DialogHost loadingLabel aria-label & stale data-fm-color-scheme cleared on profile switch
    const makeTreeNode = (tag) => {
        const el = createFakeEl(tag);
        el.children = [];
        el.appendChild = (c) => { el.children.push(c); return c; };
        return el;
    };
    const dlg2 = new DialogController();
    dlg2.dialogTarget = makeTreeNode('dialog');
    dlg2.dialogTarget.setAttribute('data-fm-color-scheme', 'dark');
    dlg2.bodyTarget = makeTreeNode('div');
    dlg2.frameUrlValue = '/_liveux-file-manager/dialog';
    dlg2.loadingLabelValue = 'Yükleniyor…';
    const prevFetchDlg = globalThis.fetch;
    const prevDocDlg = globalThis.document;
    try {
        globalThis.document = {
            documentElement: makeTreeNode('html'),
            createElement: (tag) => makeTreeNode(tag),
        };
        globalThis.fetch = async () => ({ ok: false, text: async () => 'fail' });
        await dlg2.handleGlobalOpen({ detail: { profile: 'other' } });
        assert.equal(dlg2.dialogTarget.getAttribute('data-fm-color-scheme'), null, 'Switching profiles must clear stale data-fm-color-scheme on dialog');
        dlg2.bodyTarget.children = [];
        dlg2.renderLoading();
        const wrap = dlg2.bodyTarget.children[0];
        const spinner = wrap?.children?.find((c) => c.getAttribute('role') === 'status');
        assert.equal(spinner?.getAttribute('aria-label'), 'Yükleniyor…', 'Dialog loading spinner must include localized aria-label');
    } finally {
        globalThis.fetch = prevFetchDlg;
        globalThis.document = prevDocDlg;
    }

    // 7. Static CSS & Twig checks for all 5 theme fixes, BiDi isolation, mobile wraps & picker dir="ltr"
    const coreCss = fs.readFileSync(path.join(pkgRoot, 'assets/styles/core.css'), 'utf8');
    const pickerTwig = fs.readFileSync(path.join(pkgRoot, 'templates/form/picker.html.twig'), 'utf8');
    const mainTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/parts/_main.html.twig'), 'utf8');
    const dialogTwig = fs.readFileSync(path.join(pkgRoot, 'templates/components/DialogHost.html.twig'), 'utf8');

    assert.match(coreCss, /\[data-fm-color-scheme="dark"\]\s*\[data-liveux-theme="tabler"\][\s\S]*--liveux-fm-accent-soft:\s*rgba\(107,\s*166,\s*255/);
    assert.match(coreCss, /\[data-fm-color-scheme="dark"\]\s*\[data-liveux-theme="preline"\][\s\S]*--liveux-fm-accent-soft:\s*rgba\(96,\s*165,\s*250/);
    assert.match(coreCss, /\[data-fm-color-scheme="dark"\]\s*\[data-liveux-theme="shadcn"\][\s\S]*--liveux-fm-ring:\s*rgba\(250,\s*250,\s*250/);
    assert.match(coreCss, /\[data-fm-color-scheme="light"\]\s*\[data-liveux-theme="daisyui"\]/);
    assert.match(coreCss, /\[data-liveux-theme="unstyled"\]\s*\.liveux-fm-lightbox/);
    assert.match(coreCss, /\[data-liveux-theme="unstyled"\]\s*\.liveux-fm-list-header/);
    assert.match(coreCss, /\[data-position="top"\]\s*:is\(\.liveux-fm-shell,\s*\.liveux-fm-dialog-loading,\s*\.liveux-fm-dialog-error\)/);
    assert.match(coreCss, /\[data-url-import-form\]\s*input\[type="url"\]/);
    assert.match(coreCss, /@media\s*\(max-width:\s*575\.98px\)[\s\S]*\.liveux-fm-picker-single\s*\{[\s\S]*flex-wrap:\s*wrap/);
    assert.match(pickerTwig, /\(hasValue and attr\.dir is not defined\) \? 'dir="ltr"' : ''/);
    assert.match(mainTwig, /liveux-fm-row-sm liveux-fm-row-wrap/);
    assert.match(dialogTwig, /data-liveux--file-manager-bundle--dialog-loading-label-value=/);
});

test('23. Pass-18 regressions: unstyled dark lightbox & WCAG contrast tokens, restoreLastVisitedLocation abort race, context menu focus/keyboard guard, tree focus & ARIA roles, picker RTL dir sync & localized reorder aria-label, mobile folder/avatar/ctx CSS & RTL shortcuts', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');

    // 1. P18-16: navigateTo returns `null` when superseded/aborted so restoreLastVisitedLocation does NOT clobber newer user navigation or wipe localStorage
    const bNav = new BrowserController();
    bNav.profileValue = 'default';
    bNav.volumeValue = 'local';
    bNav.volumeLabelValue = 'Local';
    bNav.pathValue = '';
    bNav.trashMode = false;
    bNav.navToken = 1;
    bNav.history = [{ volume: 'local', path: '' }];
    bNav.historyIndex = 0;
    bNav.dirCache = new Map();
    bNav.selectedMap = new Map();
    bNav.expandedFolders = new Set();
    bNav.getAvailableVolumeNames = () => new Set(['local', 's3']);
    bNav.syncTrashButton = () => { };
    bNav.syncTrashToolbarState = () => { };
    bNav.renderBreadcrumbs = () => { };
    bNav.syncNavButtons = () => { };
    bNav.renderSidebarTree = () => { };
    bNav.buildBreadcrumbs = () => [];
    bNav.fetchDirectory = async () => null; // Aborted / superseded by newer user click
    const navRes = await bNav.navigateTo('archive', 's3', false, { silent: true, allowFallback: true });
    assert.equal(navRes, null, 'Superseded/aborted navigateTo() must return null, not false');

    let clearedStorage = false;
    let rolledBack = false;
    const prevStorage = globalThis.localStorage;
    try {
        globalThis.localStorage = {
            getItem: (k) => (k === 'liveux_fm_last_vol:default' ? 's3' : (k === 'liveux_fm_last_dir:default:s3' ? 'slow-dir' : null)),
            removeItem: () => { clearedStorage = true; },
        };
        const bRest = new BrowserController();
        bRest.profileValue = 'default';
        bRest.volumeValue = 'local';
        bRest.volumeLabelValue = 'Local';
        bRest.pathValue = '';
        bRest.navToken = 1;
        bRest.isDisconnected = false;
        bRest.explicitVolumeRequested = false;
        bRest.getAvailableVolumeNames = () => new Set(['local', 's3']);
        bRest.renderSidebarTree = () => { rolledBack = true; };
        bRest.renderBreadcrumbs = () => { };
        bRest.navigateTo = async () => {
            // Simulate user clicking another folder mid-restore (increments navToken & aborts restore -> returns null)
            bRest.navToken += 2;
            bRest.volumeValue = 'local';
            bRest.pathValue = 'user-clicked';
            return null;
        };
        await bRest.restoreLastVisitedLocation();
        assert.equal(clearedStorage, false, 'Aborted restoreLastVisitedLocation must NOT wipe localStorage');
        assert.equal(rolledBack, false, 'Aborted restoreLastVisitedLocation must NOT roll back over newer navigation');
        assert.equal(bRest.pathValue, 'user-clicked');
    } finally {
        globalThis.localStorage = prevStorage;
    }

    // 2. P18-18: Context menu focus management, arrow navigation, Escape focus restore & background grid shortcut guard
    const prevDocCtx = globalThis.document;
    const prevWinCtx = globalThis.window;
    try {
        const triggerBtn = createFakeEl('button');
        triggerBtn.isConnected = true;
        let focusedEl = triggerBtn;
        triggerBtn.focus = () => { focusedEl = triggerBtn; globalThis.document.activeElement = triggerBtn; };

        const item1 = createFakeEl('button');
        const item2 = createFakeEl('button');
        item1.focus = () => { focusedEl = item1; globalThis.document.activeElement = item1; };
        item2.focus = () => { focusedEl = item2; globalThis.document.activeElement = item2; };

        globalThis.window = { innerWidth: 1024, innerHeight: 768 };
        globalThis.document = { body: createFakeEl('body'), activeElement: triggerBtn };

        const bCtx = new BrowserController();
        bCtx.element = createFakeEl('div');
        bCtx.element.contains = () => false;
        bCtx.keyboardShortcutsValue = true;
        bCtx.hasContextMenuTarget = true;
        bCtx.contextMenuTarget = createFakeEl('div');
        bCtx.contextMenuTarget.querySelector = () => item1;
        bCtx.contextMenuTarget.querySelectorAll = () => [item1, item2];
        bCtx.contextMenuTarget.contains = (el) => el === item1 || el === item2;
        bCtx.closeSettingsPopover = () => { };
        bCtx.isRtl = () => false;
        let gridArrowCalled = false;
        bCtx.navigateSelectionByArrow = () => { gridArrowCalled = true; };

        const ctxMod23 = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);
        await bCtx.loadKeyboardModule();
        ctxMod23.positionAndOpenContextMenu(bCtx, bCtx.contextMenuTarget, 100, 100);
        assert.equal(focusedEl, item1, 'Opening context menu must focus first interactive menu item');
        assert.equal(bCtx.isFileManagerActive(), true, 'Open context menu must keep isFileManagerActive() true');

        let arrowPrevented = false;
        bCtx.onKeydown({ key: 'ArrowDown', preventDefault() { arrowPrevented = true; } });
        assert.equal(arrowPrevented, true);
        assert.equal(focusedEl, item2, 'ArrowDown inside open context menu must cycle to next menu item');
        assert.equal(gridArrowCalled, false, 'ArrowDown while context menu is open must NOT move background grid selection');

        let escPrevented = false;
        bCtx.onKeydown({ key: 'Escape', preventDefault() { escPrevented = true; } });
        assert.equal(escPrevented, true);
        assert.equal(bCtx.isContextMenuOpen(), false, 'Escape must close context menu');
        assert.equal(focusedEl, triggerBtn, 'Escape closing context menu must restore focus to trigger element');
    } finally {
        globalThis.document = prevDocCtx;
        globalThis.window = prevWinCtx;
    }

    // 3. P18-20 & P18-21: Picker inputTarget dir="ltr" sync on select/clear & localized reorder aria-label
    const pRtl = new PickerController();
    pRtl.hasInputTarget = true;
    pRtl.inputTarget = createFakeEl('input');
    pRtl.inputTarget.type = 'text';
    pRtl.inputTarget.value = '/uploads/photo.jpg';
    pRtl.element = createFakeEl('div');
    pRtl.element.querySelectorAll = () => [];
    pRtl.isDisabled = () => false;
    pRtl.renderSinglePreview();
    assert.equal(pRtl.inputTarget.getAttribute('dir'), 'ltr', 'Populated compact/input picker must set dir="ltr" on inputTarget');
    pRtl.inputTarget.value = '';
    pRtl.renderSinglePreview();
    assert.equal(pRtl.inputTarget.getAttribute('dir'), null, 'Cleared compact/input picker must remove dir="ltr" so RTL placeholder aligns naturally');

    const pGal = new PickerController();
    pGal.hasInputTarget = true;
    pGal.inputTarget = createFakeEl('input');
    pGal.inputTarget.value = JSON.stringify(['/uploads/1.jpg', '/uploads/2.jpg']);
    pGal.hasGalleryGridTarget = true;
    pGal.galleryGridTarget = createFakeEl('div');
    pGal.element = createFakeEl('div');
    pGal.variantValue = 'avatar';
    pGal.multipleValue = true;
    pGal.movePrevLabelValue = 'Önceki';
    pGal.moveNextLabelValue = 'Sonraki';
    pGal.bindGalleryReorder = () => { };
    await pGal.loadGalleryModule();
    pGal.renderGallery();
    assert.match(pGal.galleryGridTarget.innerHTML, /aria-label="Önceki"/, 'Reorder prev button must use localized movePrevLabelValue');
    assert.match(pGal.galleryGridTarget.innerHTML, /aria-label="Sonraki"/, 'Reorder next button must use localized moveNextLabelValue');

    // 4. P18-22: toggleTreeBranch restores focus to rebuilt chevron
    const rebuiltChevron = createFakeEl('button');
    rebuiltChevron.dataset = { folderPath: 'docs/2026' };
    let chevronFocused = false;
    rebuiltChevron.focus = () => { chevronFocused = true; };
    const bTree = new BrowserController();
    bTree.volumeValue = 'local';
    bTree.expandedFolders = new Set();
    bTree.hasTreeTarget = true;
    bTree.treeTarget = createFakeEl('div');
    bTree.treeTarget.querySelectorAll = () => [rebuiltChevron];
    bTree.renderSidebarTree = () => { };
    bTree.toggleTreeBranch({ stopPropagation() { }, currentTarget: { dataset: { folderPath: 'docs/2026' } } });
    assert.equal(chevronFocused, true, 'toggleTreeBranch must restore keyboard focus to rebuilt chevron');

    // 5. Static CSS & Twig checks for Pass-18 contrast, layout, ARIA & RTL fixes
    const pkgRoot = path.resolve(__dirname, '../..');
    const coreCss = fs.readFileSync(path.join(pkgRoot, 'assets/styles/core.css'), 'utf8');
    const pickerTwig = fs.readFileSync(path.join(pkgRoot, 'templates/form/picker.html.twig'), 'utf8');
    const sidebarTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/parts/_sidebar.html.twig'), 'utf8');
    const overlaysTwig = fs.readFileSync(path.join(pkgRoot, 'templates/base/parts/_overlays.html.twig'), 'utf8');
    const browserJs = fs.readFileSync(path.join(pkgRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    const moveModalJs = fs.readFileSync(path.join(pkgRoot, 'assets/js/move_modal_module.js'), 'utf8');
    const crudModalsJs = fs.readFileSync(path.join(pkgRoot, 'assets/js/crud_modals_module.js'), 'utf8');
    const imageEditorJs = fs.readFileSync(path.join(pkgRoot, 'assets/js/image_editor_module.js'), 'utf8');

    assert.match(coreCss, /--liveux-fm-elevated-text:\s*#f1f5f9/, 'Unstyled dark mode must define --liveux-fm-elevated-text for Lightbox contrast');
    assert.match(coreCss, /--liveux-fm-danger-solid:\s*#dc2626/, 'Dark mode must define WCAG AA --liveux-fm-danger-solid');
    assert.match(coreCss, /--liveux-fm-success-solid:\s*#15803d/, 'Must define WCAG AA --liveux-fm-success-solid for success badges');
    assert.match(coreCss, /\.liveux-fm-picker-avatar-chip\s*\{[\s\S]*height:\s*auto/);
    assert.doesNotMatch(coreCss, /\.liveux-fm-picker\s+input\.liveux-fm-mono,/);
    assert.match(coreCss, /\.liveux-fm-ctx-menu\s*\{[\s\S]*overflow:\s*visible/);
    assert.match(coreCss, /\.liveux-fm-ctx-menu\s*\{[\s\S]*max-height:\s*75dvh/);
    assert.match(coreCss, /\.liveux-fm-folder-tile\s*>\s*\.liveux-fm-folder-count\s*\{[\s\S]*position:\s*static/);
    assert.match(pickerTwig, /move-prev-label-value=/);
    assert.match(pickerTwig, /move-next-label-value=/);
    assert.match(sidebarTwig, /class="liveux-fm-pinned-box liveux-fm-hidden" role="tree"/);
    assert.match(crudModalsJs, /ctrl\.isRtl\(\) \? 'Alt\+→ \/ ←' : 'Alt\+← \/ →'/);
    assert.match(moveModalJs, /role="tree" aria-label="[^"]*" data-tree-lines=.*data-move-tree-box/);
    const navAsyncJs = fs.readFileSync(path.join(assetsDir, 'js/navigation_async_module.js'), 'utf8');
    assert.match(navAsyncJs, /aria-current="page"/);
    assert.match(crudModalsJs, /ctrl\.t\('ui\.key_delete'\)/);
    assert.match(imageEditorJs, /class="liveux-fm-range"[^>]*data-ed-quality/);
});

test('24. Sweep-33 regressions: Trash recursive-search quick clear restores directory & hover prefetch timer resets', async () => {
    const navAsyncMod = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    let exitedTrash = false;
    let appliedClientView = false;
    let fetchedRecursive = false;
    const ctrl = {
        trashMode: true,
        recursiveSearch: true,
        isDisconnected: false,
        searchQuery: '',
        searchInputTarget: { value: 'ab' },
        hasSearchInputTarget: true,
        recursiveTimer: null,
        _clientSearchTimer: null,
        foldSearch(v) { return String(v ?? '').toLowerCase(); },
        isRecursiveQueryReady() { return this.searchQuery.length >= 2; },
        cancelSearchTimers() {
            if (this.recursiveTimer) {
                clearTimeout(this.recursiveTimer);
                this.recursiveTimer = null;
            }
        },
        cancelRecursiveSearch() { },
        fetchRecursiveSearch() { fetchedRecursive = true; },
        async exitTrashAndRestoreView() { exitedTrash = true; this.trashMode = false; },
        scheduleCoalescedRender(_k, fn) { appliedClientView = true; fn(); },
        applyClientView() { appliedClientView = true; },
        syncClearSearchButton() { },
    };

    // Typing a ready query while in Trash must NOT immediately clear trashMode before the 280ms debounce fires
    await navAsyncMod.onSearchInput(ctrl, 'ab');
    assert.equal(ctrl.trashMode, true, 'trashMode must remain true until the 280ms recursive search debounce fires');
    assert.notEqual(ctrl.recursiveTimer, null);

    // Clearing the input before 280ms must route through exitTrashAndRestoreView() instead of applyClientView()
    await navAsyncMod.onSearchInput(ctrl, '');
    assert.equal(exitedTrash, true, 'Clearing search before debounce must call exitTrashAndRestoreView()');
    assert.equal(appliedClientView, false, 'Must not render stale evicted dirCache via applyClientView()');
    assert.equal(fetchedRecursive, false);

    // Sweep 34: renderGallery() must reset stale _dragFromIndex after mid-drag DOM re-render
    const galleryMod = await import(pathToFileURL(path.join(assetsDir, 'js/picker_gallery_module.js')).href);
    const pickerCtrl = {
        hasGalleryGridTarget: true,
        galleryGridTarget: createFakeEl('div'),
        variantValue: 'gallery',
        maxFilesValue: 0,
        _dragFromIndex: 0,
        readGalleryValues() { return []; },
        isDisabled() { return false; },
        hasCountLabelTarget: false,
        hasDropzoneTarget: false,
        hasEmptyStateTarget: false,
        hasClearAllBtnTarget: false,
        hasAddBtnTarget: false,
        escapeAttr(s) { return String(s ?? ''); },
        escapeHtml(s) { return String(s ?? ''); },
        syncDisabledUi() { },
    };
    galleryMod.renderGallery(pickerCtrl);
    assert.equal(pickerCtrl._dragFromIndex, null, 'renderGallery must reset stale _dragFromIndex to null');

    // Sweep 36: disconnect() must preserve _derivedApiUrls until after _abortDisconnectedUploadJobs()
    const bSrc = fs.readFileSync(path.join(assetsDir, 'controllers/browser_controller.js'), 'utf8');
    const nullDerivedIdx = bSrc.indexOf('this._derivedApiUrls = null;');
    const abortJobsIdx = bSrc.indexOf('this._abortDisconnectedUploadJobs(jobsToClean);');
    assert.ok(abortJobsIdx > 0 && nullDerivedIdx > abortJobsIdx, 'disconnect() must null _derivedApiUrls AFTER _abortDisconnectedUploadJobs()');

    // Sweep 37: upload_engine_module captures presignAbortUrl synchronously before await fetch() for post-disconnect abort
    const ueSrc = fs.readFileSync(path.join(assetsDir, 'js/upload_engine_module.js'), 'utf8');
    assert.match(ueSrc, /const presignAbortUrl = ctrl\._getApiUrl\?\.\('presignAbortUrlValue'\)/);
    assert.match(ueSrc, /abortPresignedMultipartUpload\(ctrl, presignData\.completionToken, jobVolume, ctrl\.isDisconnected, presignAbortUrl, jobProfile\)/);

    // Sweep 41: Lightbox layout-box zoom, touch context-submenu sticky-hover gate & WAI-ARIA submenu containment
    const coreCss41 = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    assert.match(coreCss41, /\.liveux-fm-lightbox-img\s*\{[^}]*max-height:\s*78vh;[^}]*flex-shrink:\s*0;/);
    assert.match(coreCss41, /@media\s*\(hover:\s*hover\)\s*and\s*\(pointer:\s*fine\)\s*\{\s*\.liveux-fm-ctx-sub:hover\s*>\s*\.liveux-fm-ctx-submenu/);
    assert.match(coreCss41, /(?:^|\n)\.liveux-fm-ctx-sub\.is-open\s*>\s*\.liveux-fm-ctx-submenu\s*\{\s*display:\s*block;\s*\}/);

    const lbMod = await import(pathToFileURL(path.join(assetsDir, 'js/preview_lightbox_module.js')).href);
    const lbImg = createFakeEl('img');
    lbImg.clientWidth = 800;
    lbImg.clientHeight = 600;
    lbImg.dataset = {};
    const lbStage = createFakeEl('div');
    lbStage.clientWidth = 500;
    lbStage.clientHeight = 400;
    lbStage.scrollWidth = 800;
    lbStage.scrollHeight = 600;
    lbStage.querySelector = (sel) => (sel === '.liveux-fm-lightbox-img' ? lbImg : null);
    const lbCtrl = { hasLightboxStageTarget: true, lightboxStageTarget: lbStage, lightboxZoom: 2 };
    lbMod.applyLightboxZoom(lbCtrl);
    assert.equal(lbImg.style.width, '1600px', 'Lightbox zoom must scale layout box width instead of CSS transform');
    assert.equal(lbImg.style.height, '1200px', 'Lightbox zoom must scale layout box height');
    assert.equal(lbImg.style.maxWidth, 'none');
    assert.equal(lbImg.style.transform, '');
    lbCtrl.lightboxZoom = 1;
    lbMod.applyLightboxZoom(lbCtrl);
    assert.equal(lbImg.style.width, '');
    assert.equal(lbImg.style.maxWidth, '');

    const kbMod = await import(pathToFileURL(path.join(assetsDir, 'js/keyboard_module.js')).href);
    const kbSrc = fs.readFileSync(path.join(assetsDir, 'js/keyboard_module.js'), 'utf8');
    assert.match(kbSrc, /inOpenSubmenu\s*\?\s*Array\.from\(activeSubmenu\.querySelectorAll/);
    assert.match(bSrc, /if\s*\(!prePrevented\s*&&\s*ctxMenuOpen\)\s*\{\s*prePrevented\s*=\s*\/\^\(ArrowUp\|ArrowDown\|ArrowLeft\|ArrowRight\|Home\|End\)\$\/\.test\(key\)/);

    const prevDoc41 = globalThis.document;
    try {
        const subWrap = createFakeEl('div');
        subWrap.classList.add('liveux-fm-ctx-sub', 'is-open');
        const subMenu = createFakeEl('div');
        subMenu.classList.add('liveux-fm-ctx-submenu');
        subMenu.parentElement = subWrap;
        const subBtn1 = createFakeEl('button');
        const subBtn2 = createFakeEl('button');
        const topBtn = createFakeEl('button');
        subBtn1.closest = (s) => (s === '.liveux-fm-ctx-submenu' ? subMenu : null);
        subBtn2.closest = (s) => (s === '.liveux-fm-ctx-submenu' ? subMenu : null);
        topBtn.closest = () => null;
        let focusedSub = null;
        subBtn1.focus = () => { focusedSub = subBtn1; globalThis.document.activeElement = subBtn1; };
        subBtn2.focus = () => { focusedSub = subBtn2; globalThis.document.activeElement = subBtn2; };
        subMenu.querySelectorAll = () => [subBtn1, subBtn2];

        const ctxMenu = createFakeEl('div');
        ctxMenu.querySelectorAll = (sel) => (sel.includes('is-open') ? [subWrap] : [topBtn, subBtn1, subBtn2]);
        globalThis.document = { activeElement: subBtn1 };
        const ctxCtrl = {
            hasContextMenuTarget: true,
            contextMenuTarget: ctxMenu,
            isFileManagerActive: () => true,
            isModalOpen: () => false,
            isContextMenuOpen: () => true,
            hideContextMenu: () => { },
        };
        kbMod.handleKeydown(ctxCtrl, { key: 'ArrowDown', target: subBtn1, preventDefault: () => { } });
        assert.equal(focusedSub, subBtn2, 'ArrowDown inside open submenu must cycle only within submenu items');
        kbMod.handleKeydown(ctxCtrl, { key: 'ArrowDown', target: subBtn2, preventDefault: () => { } });
        assert.equal(focusedSub, subBtn1, 'ArrowDown at end of open submenu must wrap to first submenu item');
    } finally {
        globalThis.document = prevDoc41;
    }

    // Sweep 42: Lightbox pre-load zoom defer, RTL horizontal scroll preserve, .is-zoomed cursor & context/mobile-sidebar focus restoration
    assert.match(coreCss41, /\.liveux-fm-lightbox-stage\.is-zoomed\s+\.liveux-fm-lightbox-img\s*\{\s*cursor:\s*zoom-out;\s*\}/);
    assert.doesNotMatch(coreCss41, /\.liveux-fm-lightbox-img\s*\{[^}]*transition:\s*transform/);

    const pendingImg = createFakeEl('img');
    pendingImg.complete = false;
    pendingImg.naturalWidth = 0;
    pendingImg.naturalHeight = 0;
    pendingImg.clientWidth = 40;
    pendingImg.clientHeight = 18;
    pendingImg.dataset = {};
    const loadHandlers = [];
    pendingImg.addEventListener = (evt, fn) => {
        if (evt === 'load') {
            loadHandlers.push(fn);
        }
    };
    const pendingStage = createFakeEl('div');
    pendingStage.clientWidth = 500;
    pendingStage.clientHeight = 400;
    pendingStage.scrollWidth = 500;
    pendingStage.scrollHeight = 400;
    pendingStage.querySelector = (sel) => (sel === '.liveux-fm-lightbox-img' ? pendingImg : null);
    const pendingCtrl = { hasLightboxStageTarget: true, lightboxStageTarget: pendingStage, lightboxZoom: 2 };
    lbMod.applyLightboxZoom(pendingCtrl);
    assert.equal(pendingImg.dataset.baseWidth, undefined, 'Must not cache placeholder alt-box width before load completes');
    assert.equal(pendingImg.style.transform, 'scale(2)');
    assert.equal(loadHandlers.length, 1);
    pendingImg.complete = true;
    pendingImg.naturalWidth = 800;
    pendingImg.naturalHeight = 600;
    pendingImg.clientWidth = 800;
    pendingImg.clientHeight = 600;
    loadHandlers[0]();
    assert.equal(pendingImg.style.width, '1600px', 'After load completes, pending zoom must promote cleanly to layout-box scaling');
    assert.equal(pendingImg.style.transform, '');

    const rtlImg = createFakeEl('img');
    rtlImg.complete = true;
    rtlImg.naturalWidth = 800;
    rtlImg.naturalHeight = 600;
    rtlImg.clientWidth = 800;
    rtlImg.clientHeight = 600;
    rtlImg.dataset = {};
    const rtlStage = createFakeEl('div');
    rtlStage.clientWidth = 400;
    rtlStage.clientHeight = 300;
    rtlStage.scrollWidth = 800;
    rtlStage.scrollHeight = 600;
    rtlStage.scrollLeft = -200;
    rtlStage.scrollTop = 150;
    rtlStage.querySelector = (sel) => (sel === '.liveux-fm-lightbox-img' ? rtlImg : null);
    const rtlCtrl = { hasLightboxStageTarget: true, lightboxStageTarget: rtlStage, lightboxZoom: 2, isRtl: () => true };
    const origGetComputedStyle = globalThis.getComputedStyle;
    try {
        globalThis.getComputedStyle = () => ({ direction: 'rtl' });
        lbMod.applyLightboxZoom(rtlCtrl);
        assert.ok(rtlStage.scrollLeft < 0, `RTL zoom must preserve negative scrollLeft offset, got ${rtlStage.scrollLeft}`);
    } finally {
        globalThis.getComputedStyle = origGetComputedStyle;
    }

    const BrowserCtrl42 = await loadStimulusController('controllers/browser_controller.js');
    const bFocus = new BrowserCtrl42();
    let rootRestored = 0;
    bFocus.hasContextMenuTarget = true;
    bFocus.contextMenuTarget = createFakeEl('div');
    bFocus.contextMenuTarget.classList.add('is-open');
    bFocus.restoreRootFocus = () => { rootRestored += 1; };
    bFocus._lastFocusedBeforeCtxMenu = null;
    bFocus.hideContextMenu(true);
    assert.equal(rootRestored, 1, 'hideContextMenu(true) must fall back to restoreRootFocus() when opener is null');

    const prevDocSide = globalThis.document;
    try {
        let toggleFocused = false;
        const sideItem = createFakeEl('button');
        const toggleBtn = createFakeEl('button');
        toggleBtn.focus = () => { toggleFocused = true; };
        const sidebarEl = createFakeEl('aside');
        sidebarEl.contains = (el) => el === sideItem;
        globalThis.document = { activeElement: sideItem };
        const bSide = new BrowserCtrl42();
        bSide.hasSidebarTarget = true;
        bSide.sidebarTarget = sidebarEl;
        bSide.element = createFakeEl('div');
        bSide.element.querySelectorAll = (sel) => (sel.includes('toggleSidebar') ? [toggleBtn] : []);
        bSide.syncSidebarToggleAria = () => { };
        bSide.closeMobileSidebar();
        assert.equal(toggleFocused, true, 'closeMobileSidebar() must restore focus to toggleSidebar button when focus was inside drawer');
    } finally {
        globalThis.document = prevDocSide;
    }

    const ctxSrc = fs.readFileSync(path.join(assetsDir, 'js/context_menu_module.js'), 'utf8');
    assert.match(ctxSrc, /c\.hideContextMenu\(!modalActions\.has\(action\)\)/);
    assert.match(fs.readFileSync(path.join(assetsDir, 'js/keyboard_module.js'), 'utf8'), /activeEl\.getAttribute\?\.\('role'\)\s*===\s*'menuitem'/);

    // Sweep 43: Lightbox zoom-out stage click + stale .is-zoomed clearing, cold-load Enter submenu guard, Trash focus preservation & mobile Quota drawer close
    const clickImg = createFakeEl('img');
    clickImg.closest = (s) => (s === '.liveux-fm-lightbox-img' ? clickImg : null);
    const clickStage = createFakeEl('div');
    clickStage.classList.add('is-zoomed');
    clickStage.querySelector = () => clickImg;
    const clickCtrl = { hasLightboxStageTarget: true, lightboxStageTarget: clickStage, lightboxZoom: 2 };
    lbMod.onLightboxStageClick(clickCtrl, { target: clickImg });
    assert.equal(clickCtrl.lightboxZoom, 1, 'Clicking zoomed lightbox image must reset zoom to 1');
    assert.equal(clickStage.classList.contains('is-zoomed'), false, 'Resetting zoom via stage click must clear .is-zoomed');

    clickStage.classList.add('is-zoomed');
    lbMod.renderLightboxCurrent({
        hasLightboxStageTarget: true,
        lightboxStageTarget: clickStage,
        lightboxItems: [{ name: 'doc.txt', path: 'doc.txt', url: '/doc.txt' }],
        lightboxIndex: 0,
        lightboxZoom: 1,
        hasLightboxCaptionTarget: false,
        hasLightboxCounterTarget: false,
        hasLightboxControlsTarget: false,
        cancelLightboxTextFetch: () => { },
        releaseMediaElements: () => { },
        cancelPendingImages: () => { },
        resolveInlineImageUrl: () => '',
        getPreviewKind: () => 'unknown',
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        formatNumber: (n) => String(n),
        uiIcon: () => '',
        t: (k) => k,
    });
    assert.equal(clickStage.classList.contains('is-zoomed'), false, 'renderLightboxCurrent must clear stale .is-zoomed');

    const bLbClose = new BrowserCtrl42();
    bLbClose.hasLightboxStageTarget = true;
    bLbClose.lightboxStageTarget = clickStage;
    bLbClose.hasLightboxTarget = true;
    bLbClose.lightboxTarget = createFakeEl('div');
    clickStage.classList.add('is-zoomed');
    bLbClose.releaseMediaElements = () => { };
    bLbClose.cancelPendingImages = () => { };
    bLbClose.cancelLightboxTextFetch = () => { };
    bLbClose.isLightboxOpen = () => true;
    bLbClose.isModalOpen = () => false;
    bLbClose.closeLightbox();
    assert.equal(clickStage.classList.contains('is-zoomed'), false, 'closeLightbox must clear stale .is-zoomed');

    const bSrc43 = fs.readFileSync(path.join(assetsDir, 'controllers/browser_controller.js'), 'utf8');
    assert.match(bSrc43, /\(key === 'Enter' \|\| key === ' ' \|\| key === 'Spacebar'\)\s*&&\s*Boolean\(activeEl\?\.closest\?\.\('\.liveux-fm-ctx-sub > \.liveux-fm-ctx-item'\)\)/);

    const trashMod43 = await import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href);
    const prevDocTrash = globalThis.document;
    try {
        let trashBackFocused = false;
        const oldTrashBtn = createFakeEl('button');
        const newBackBtn = createFakeEl('button');
        newBackBtn.focus = () => { trashBackFocused = true; };
        const contentArea = createFakeEl('div');
        contentArea.contains = (el) => el === oldTrashBtn;
        contentArea.querySelector = (sel) => (sel.includes('toggleTrash') ? newBackBtn : null);
        globalThis.document = { activeElement: oldTrashBtn };
        trashMod43.renderTrash({
            hasContentAreaTarget: true,
            contentAreaTarget: contentArea,
            caps: {},
            can: () => false,
            isRtl: () => false,
            escapeHtml: (s) => String(s ?? ''),
            formatNumber: (n) => String(n),
            t: (k) => k,
        }, []);
        assert.equal(trashBackFocused, true, 'renderTrash must restore focus to toggleTrash when focused element inside contentArea detached');
    } finally {
        globalThis.document = prevDocTrash;
    }

    const secMod43 = fs.readFileSync(path.join(assetsDir, 'js/secondary_modals_module.js'), 'utf8');
    assert.match(secMod43, /if\s*\(ctrl\.isMobileSidebarOpen\?\.\(\)\)\s*\{\s*ctrl\.closeMobileSidebar\(\);\s*\}/);
});

test('26. Sweep-44 regressions: _callLightbox forwarding, dialog Escape guard, media lightbox trap/shortcuts, sidebar toggle focus, quota modal error focus, trash more focus & empty settings cache', async () => {
    const [
        BrowserCtrl44,
        kbMod44,
        secMod44,
        trashMod44,
        crudMod44,
    ] = await Promise.all([
        loadStimulusController('controllers/browser_controller.js'),
        import(pathToFileURL(path.join(assetsDir, 'js/keyboard_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/secondary_modals_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href),
    ]);

    // 1. _callLightbox forwards args (event) so onLightboxStageClick resets zoom
    const bLb44 = new BrowserCtrl44();
    let stageClickArg = null;
    bLb44._previewLightboxModule = {
        onLightboxStageClick(ctrl, ev) {
            stageClickArg = ev;
            ctrl.lightboxZoom = 1;
        },
    };
    bLb44.lightboxZoom = 2;
    const clickEv = { target: { closest: () => ({}) } };
    bLb44.onLightboxStageClick(clickEv);
    assert.equal(stageClickArg, clickEv, '_callLightbox must forward event to module handler');
    assert.equal(bLb44.lightboxZoom, 1, 'onLightboxStageClick must reset zoom through controller wrapper');

    // 2. boundDialogDocKeydown does not swallow Escape when target is in a stacked open <dialog> or unhandled
    const prevDoc44 = globalThis.document;
    const prevWin44 = globalThis.window;
    let bDlg44 = null;
    try {
        const docListeners = [];
        const hostDialog = createFakeEl('dialog');
        hostDialog.open = true;
        hostDialog.contains = () => false;
        hostDialog.addEventListener = () => { };
        hostDialog.removeEventListener = () => { };
        const stackedDialog = createFakeEl('dialog');
        globalThis.document = {
            body: { style: { overflow: '' } },
            activeElement: {},
            querySelector: (s) => (s === 'dialog.liveux-fm-dialog[open]' ? hostDialog : null),
            addEventListener(type, fn, cap) { docListeners.push({ type, fn, cap }); },
            removeEventListener() { },
            createElement: (tag) => createFakeEl(tag),
        };
        globalThis.window = { LiveUXFileManager: {} };
        bDlg44 = new BrowserCtrl44();
        bDlg44.element = createFakeEl('div');
        bDlg44.element.closest = (s) => (s === 'dialog' ? hostDialog : null);
        bDlg44.element.querySelector = () => null;
        bDlg44.element.querySelectorAll = () => [];
        bDlg44.element.addEventListener = () => { };
        bDlg44.element.removeEventListener = () => { };
        bDlg44.element.dataset = {};
        bDlg44.capabilitiesValue = {};
        bDlg44.profileValue = 'default';
        bDlg44.pathValue = '';
        bDlg44.volumeValue = 'default';
        bDlg44.treeCache = new Map();
        bDlg44.syncFullscreenButton = () => { };
        bDlg44.hasStatusBannerTarget = false;
        bDlg44.isFileManagerActive = () => true;
        bDlg44.onKeydown = () => { /* does not preventDefault */ };
        bDlg44.connect();
        const docKeyEntry = docListeners.find((l) => l.type === 'keydown' && l.cap === true);
        assert.ok(docKeyEntry, 'connect must register capture keydown listener on document');

        let stopped = false;
        docKeyEntry.fn({
            key: 'Escape',
            defaultPrevented: false,
            target: { closest: (s) => (s === 'dialog[open]' ? stackedDialog : null) },
            stopPropagation: () => { stopped = true; },
        });
        assert.equal(stopped, false, 'Escape inside stacked open dialog must NOT be stopped');

        docKeyEntry.fn({
            key: 'Escape',
            defaultPrevented: false,
            target: { closest: () => null },
            stopPropagation: () => { stopped = true; },
        });
        assert.equal(stopped, false, 'Unhandled Escape must NOT stopPropagation');

        bDlg44.onKeydown = (ev) => { ev.defaultPrevented = true; };
        docKeyEntry.fn({
            key: 'Escape',
            defaultPrevented: false,
            target: { closest: () => null },
            stopPropagation: () => { stopped = true; },
        });
        assert.equal(stopped, true, 'Handled Escape (defaultPrevented) must stopPropagation');
    } finally {
        try { bDlg44?.disconnect?.(); } catch (_) { }
        globalThis.document = prevDoc44;
        globalThis.window = prevWin44;
    }

    // 3 & 4. Lightbox Tab trap includes video[controls]/audio[controls]/iframe, and shortcuts respect modifiers & media focus
    const prevDocKb44 = globalThis.document;
    try {
        let focusedMedia = false;
        const vid = createFakeEl('video');
        vid.focus = () => { focusedMedia = true; };
        const lbContainer = {
            contains: () => true,
            querySelectorAll: (sel) => {
                assert.match(sel, /video\[controls\]/);
                assert.match(sel, /audio\[controls\]/);
                assert.match(sel, /iframe/);
                return [vid];
            },
        };
        globalThis.document = { activeElement: vid };
        let kbPrevented = false;
        let zoomCalled = false;
        let navCalled = false;
        const kbCtrl = {
            isFileManagerActive: () => true,
            isContextMenuOpen: () => false,
            isModalOpen: () => false,
            isLightboxOpen: () => true,
            lightboxTarget: lbContainer,
            hasLightboxTarget: true,
            lightboxItems: [{ path: 'a.mp4' }, { path: 'b.mp4' }],
            hasLightboxStageTarget: true,
            lightboxStageTarget: { querySelector: () => null },
            keyboardShortcutsValue: true,
            lightboxZoomIn: () => { zoomCalled = true; },
            lightboxPrev: () => { navCalled = true; },
        };
        kbMod44.handleKeydown(kbCtrl, { key: 'Tab', shiftKey: false, preventDefault: () => { kbPrevented = true; } });
        assert.equal(kbPrevented, true);
        assert.equal(focusedMedia, true, 'Lightbox Tab trap must keep video[controls]/audio[controls]/iframe focusable');

        let ctrlPlusPrevented = false;
        kbMod44.handleKeydown(kbCtrl, { key: '=', code: 'Equal', ctrlKey: true, preventDefault: () => { ctrlPlusPrevented = true; } });
        assert.equal(ctrlPlusPrevented, false, 'Ctrl+= browser zoom must not be hijacked in lightbox');
        assert.equal(zoomCalled, false);

        let videoArrowPrevented = false;
        kbMod44.handleKeydown(kbCtrl, { key: 'ArrowLeft', preventDefault: () => { videoArrowPrevented = true; } });
        assert.equal(videoArrowPrevented, false, 'ArrowLeft on focused <video controls> must not hijack media seeking');
        assert.equal(navCalled, false);
    } finally {
        globalThis.document = prevDocKb44;
    }

    // 5. toggleSidebar() restores focus when hiding focused sidebar
    const prevDocSb44 = globalThis.document;
    try {
        let toggleBtnFocused = false;
        const treeNode = createFakeEl('button');
        const toggleBtn = createFakeEl('button');
        toggleBtn.focus = () => { toggleBtnFocused = true; };
        const bSb = new BrowserCtrl44();
        bSb.hasSidebarTarget = true;
        bSb.sidebarTarget = createFakeEl('aside');
        bSb.sidebarTarget.contains = (el) => el === treeNode;
        bSb.showTreeValue = true;
        bSb._isFocusTargetVisible = () => true;
        bSb.element = { querySelectorAll: (s) => (s.includes('#toggleSidebar') ? [toggleBtn] : []) };
        bSb.syncSidebarToggleAria = () => { };
        globalThis.document = { activeElement: treeNode };
        bSb.toggleSidebar();
        assert.equal(toggleBtnFocused, true, 'toggleSidebar() closing focused sidebar must restore focus to toggle button');
    } finally {
        globalThis.document = prevDocSb44;
    }

    // 6. openQuotaDetailsModal() focuses [data-fm-cancel] on error
    let errorCloseFocused = false;
    const errCloseBtn = createFakeEl('button');
    errCloseBtn.focus = () => { errorCloseFocused = true; };
    const loadingNode = createFakeEl('div');
    const modalBody = {
        contains: (el) => el === loadingNode,
        querySelector: (s) => {
            if (s === '.liveux-fm-usage-loading') { return loadingNode; }
            if (s === '[data-fm-cancel]') { return errCloseBtn; }
            return null;
        },
        _innerHTML: '',
        set innerHTML(v) { this._innerHTML = v; },
        get innerHTML() { return this._innerHTML; },
    };
    await secMod44.openQuotaDetailsModal({
        isDisconnected: false,
        isModalOpen: () => true,
        hasModalBodyTarget: true,
        modalBodyTarget: modalBody,
        closeSettingsPopover: () => { },
        escapeHtml: (s) => String(s ?? ''),
        t: (k) => k,
        openModal: () => { },
        createModalActionSignal: () => null,
        callActionJson: async () => null,
        closeModal: () => { },
    });
    assert.equal(errorCloseFocused, true, 'openQuotaDetailsModal error branch must focus [data-fm-cancel]');

    // 7. renderTrash incremental "+N" chunk focuses next row or toggleTrash when focused moreWrap is removed
    const prevDocTr44 = globalThis.document;
    try {
        let nextRowFocused = false;
        const oldMoreBtn = createFakeEl('button');
        const moreWrap = createFakeEl('div');
        moreWrap.contains = (el) => el === oldMoreBtn;
        moreWrap.remove = () => { };
        const firstNewBtn = createFakeEl('button');
        firstNewBtn.focus = () => { nextRowFocused = true; };
        const fakeTpl = {
            _html: '',
            set innerHTML(v) { this._html = v; },
            content: { firstElementChild: { querySelector: () => firstNewBtn } },
        };
        const existingList = { appendChild: () => { } };
        const entries = [
            { id: '1', name: 'a.txt', originalPath: 'a.txt', isFolder: false, size: 1, deletedAt: 1700000000 },
            { id: '2', name: 'b.txt', originalPath: 'b.txt', isFolder: false, size: 1, deletedAt: 1700000000 },
        ];
        globalThis.document = {
            activeElement: oldMoreBtn,
            createElement: (tag) => (tag === 'template' ? fakeTpl : createFakeEl(tag)),
        };
        const trCtrl = {
            hasContentAreaTarget: true,
            contentAreaTarget: {
                querySelector: (s) => {
                    if (s === '[data-fm-trash-list]') { return existingList; }
                    if (s === '[data-fm-trash-more-wrap]') { return moreWrap; }
                    return null;
                },
            },
            _lastTrashEntries: entries,
            _trashVisibleLimit: 1,
            getCapabilities: () => ({ trashRestore: true, trashPurge: true }),
            can: () => true,
            isRtl: () => false,
            escapeHtml: (s) => String(s ?? ''),
            escapeAttr: (s) => String(s ?? ''),
            formatDate: () => 'now',
            formatNumber: (n) => String(n),
            t: (k) => k,
        };
        trashMod44.renderTrash(trCtrl, entries, 2);
        assert.equal(nextRowFocused, true, 'Removing final trash "+N" wrap must move focus to first newly appended row action');
    } finally {
        globalThis.document = prevDocTr44;
    }

    // 8. populateSettingsPopover omits empty Cache section when cacheEnabled=false and thumbnails disabled
    const popEl = { dataset: { initialPerf: '', thumbFormat: '' }, innerHTML: '' };
    crudMod44.populateSettingsPopover({
        hasSettingsPopoverTarget: true,
        settingsPopoverTarget: popEl,
        identifier: 'fm',
        getCapabilities: () => ({ clearCache: true, cacheEnabled: false, quota: false }),
        thumbnailsEnabledValue: false,
        keyboardShortcutsValue: false,
        showHiddenValue: false,
        viewModeValue: 'grid',
        thumbSizeValue: 112,
        themeValue: '',
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        formatNumber: (n) => String(n),
        uiIcon: () => '',
        t: (k) => k,
    });
    assert.equal(popEl.innerHTML.includes('settings.cache_title'), false, 'Empty cache section must not render when cacheBtns is empty');
});

test('27. Sweep-45 regressions: toggleTrash closes modal/lightbox, onFolderDrop nav/modal/dialog race guards, onTurboBeforeCache popover/trash cleanup & openDeleteModal precheck signal', async () => {
    const [
        BrowserCtrl45,
        crudMod45,
    ] = await Promise.all([
        loadStimulusController('controllers/browser_controller.js'),
        import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href),
    ]);

    // 1. toggleTrash() synchronously closes lightbox and modal & cancels pending opens
    const bTrash45 = new BrowserCtrl45();
    let lbClosed = 0;
    let modClosed = 0;
    bTrash45.getCapabilities = () => ({ trashEnabled: true });
    bTrash45.hideContextMenu = () => { };
    bTrash45.closeLightbox = () => { lbClosed += 1; bTrash45._lightboxOpenToken = (bTrash45._lightboxOpenToken || 0) + 1; };
    bTrash45.closeModal = () => { modClosed += 1; bTrash45._modalOpenToken = (bTrash45._modalOpenToken || 0) + 1; };
    bTrash45.closeSettingsPopover = () => { };
    bTrash45.hideDropOverlay = () => { };
    bTrash45.cancelSearchTimers = () => { };
    bTrash45.cancelRecursiveSearch = () => { };
    bTrash45.isMobileSidebarOpen = () => false;
    bTrash45._pendingTrashEnter = true;
    await bTrash45.toggleTrash();
    assert.equal(lbClosed, 1, 'toggleTrash() must call closeLightbox()');
    assert.equal(modClosed, 1, 'toggleTrash() must call closeModal()');

    // 2. onFolderDrop() aborts across lazy load if navToken, modalToken, trashMode, or dialog open state changes
    let dropHandlerCalls = 0;
    const makeDropController = (mutateDuringLoad) => {
        const ctrl = new BrowserCtrl45();
        ctrl.navToken = 1;
        ctrl._modalOpenToken = 1;
        ctrl.trashMode = false;
        ctrl.volumeValue = 'default';
        ctrl.dragging = { path: 'a.txt', kind: 'file' };
        ctrl.getCapabilities = () => ({ allowDropzoneUpload: true });
        ctrl.hideDropOverlay = () => { };
        ctrl.snapshotDataTransfer = () => null;
        ctrl.element = { closest: () => null };
        ctrl._tryLoad = async () => {
            mutateDuringLoad(ctrl);
            return {
                handleFolderDropSnapshot: () => { dropHandlerCalls += 1; },
            };
        };
        return ctrl;
    };
    const dropEv = {
        preventDefault: () => { },
        stopPropagation: () => { },
        currentTarget: { classList: { remove: () => { } }, dataset: { folderPath: 'dest' } },
        dataTransfer: null,
    };

    const ctrlNavRace = makeDropController((c) => { c.navToken = 2; });
    await ctrlNavRace.onFolderDrop(dropEv);
    assert.equal(ctrlNavRace.dragging, null);

    const ctrlModalRace = makeDropController((c) => { c._modalOpenToken = 99; });
    await ctrlModalRace.onFolderDrop(dropEv);
    assert.equal(ctrlModalRace.dragging, null);

    const ctrlTrashRace = makeDropController((c) => { c.trashMode = true; });
    await ctrlTrashRace.onFolderDrop(dropEv);
    assert.equal(ctrlTrashRace.dragging, null);

    const ctrlDialogClosedRace = makeDropController((c) => {
        c.element = { closest: (s) => (s === 'dialog' ? { open: false } : null) };
    });
    await ctrlDialogClosedRace.onFolderDrop(dropEv);
    assert.equal(dropHandlerCalls, 0, 'onFolderDrop must bail out when navigation/modal/trash/dialog changed during async load');

    // 3 & 4. onTurboBeforeCache() resets lazily built settingsPopoverTarget and clears stale Trash DOM
    const bCache45 = new BrowserCtrl45();
    bCache45.hasSpinnerTarget = false;
    bCache45.hasSettingsPopoverTarget = true;
    bCache45.settingsPopoverTarget = {
        innerHTML: '<input type="checkbox" checked>',
        dataset: { fmSettingsBuilt: '1', initialPerf: '5ms', thumbFormat: 'webp' },
    };
    bCache45.hasContentAreaTarget = true;
    bCache45.contentAreaTarget = { innerHTML: '<div data-fm-trash-list>trash</div>' };
    bCache45.trashMode = true;
    bCache45.volumeValue = 'local';
    bCache45.pathValue = '';
    bCache45.dirCache = new Map();
    bCache45.hideDropOverlay = () => { };
    bCache45.hideContextMenu = () => { };
    bCache45.closeLightbox = () => { };
    bCache45.closeModal = () => { };
    bCache45.closeSettingsPopover = () => { };
    bCache45.isMobileViewport = () => false;
    bCache45.syncTrashButton = () => { };
    bCache45.syncTrashToolbarState = () => { };
    bCache45.clearSearchTimers = () => { };
    bCache45.cancelRecursiveSearch = () => { };
    bCache45.abortRequests = () => { };
    bCache45._detachFullscreenListener = () => { };
    bCache45.syncFullscreenButton = () => { };
    bCache45.onTurboBeforeCache();
    assert.equal(bCache45.settingsPopoverTarget.innerHTML, '', 'onTurboBeforeCache must clear settingsPopoverTarget HTML');
    assert.equal(bCache45.settingsPopoverTarget.dataset.fmSettingsBuilt, undefined, 'onTurboBeforeCache must delete fmSettingsBuilt flag');
    assert.equal(bCache45.settingsPopoverTarget.dataset.thumbFormat, 'webp', 'onTurboBeforeCache must preserve outer data-* config attributes');
    assert.equal(bCache45.contentAreaTarget.innerHTML, '', 'onTurboBeforeCache must clear uncached Trash DOM when exiting trashMode');

    // 5. openDeleteModal() uses an isolated local AbortController (never clobbers an unrelated modal signal) and bails if aborted on disconnect
    let unrelatedModalSignalCalled = false;
    let receivedSignal = null;
    let deleteExecuted = false;
    const cleanups45 = new Map();
    await crudMod45.openDeleteModal({
        getCapabilities: () => ({ delete: true, confirmDelete: false, usageGuard: true }),
        _modalOpenToken: 1,
        navToken: 1,
        volumeValue: 'local',
        _disconnectCleanups: cleanups45,
        _registerDisconnectCleanup: (k, fn) => cleanups45.set(k, fn),
        createModalActionSignal: () => { unrelatedModalSignalCalled = true; return { aborted: false }; },
        callActionJson: async (_action, _payload, opts) => {
            receivedSignal = opts?.signal ?? null;
            for (const fn of cleanups45.values()) {
                fn();
            }
            return { totalUsages: 0, blocked: false };
        },
        callAction: async () => { deleteExecuted = true; },
        openModal: () => { deleteExecuted = true; },
    }, ['a.txt'], { skipUsageGuard: false });
    assert.equal(unrelatedModalSignalCalled, false, 'openDeleteModal pre-check must not abort an unrelated open modal via createModalActionSignal');
    assert.equal(receivedSignal?.aborted, true, 'openDeleteModal pre-check must abort its isolated signal on disconnect cleanup');
    assert.equal(deleteExecuted, false, 'openDeleteModal must abort when isolated precheck signal is aborted');
});

test('28. Sweep-46 regressions: presign 5xx fallback vs 4xx stop, toggleTrash lock settle, paste/drop selection preservation, editor loading UI & dark WCAG tokens', async () => {
    const [
        BrowserCtrl46,
        uploadMod46,
        clipMod46,
        dragMod46,
        inspMod46,
        imgEdMod46,
    ] = await Promise.all([
        loadStimulusController('controllers/browser_controller.js'),
        import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/clipboard_bulk_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/drag_drop_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/image_editor_module.js')).href),
    ]);

    // 1. upload_engine_module: HTTP 503 presign falls back to chunked server upload, whereas HTTP 403 fails immediately
    const prevFetch46 = globalThis.fetch;
    try {
        const calls = [];
        globalThis.fetch = async (url) => {
            calls.push(url);
            if (url === '/presign') {
                return { ok: false, status: 503, json: async () => ({ ok: false }) };
            }
            return { ok: true, status: 200, json: async () => ({ ok: true, completed: true, entry: { name: 'a.txt', path: 'a.txt' } }) };
        };
        const mkUploadCtrl = () => ({
            isDisconnected: false,
            volumeValue: 's3vol',
            profileValue: 'default',
            localeValue: 'en',
            chunkSizeValue: 1024,
            chunkEnabledValue: true,
            maxRetriesValue: 0,
            presignUrlValue: '/presign',
            presignAbortUrlValue: '/presign-abort',
            uploadUrlValue: '/upload',
            activeUploads: 1,
            uploadJobs: [],
            directUploadValue: { enabled: true, fallbackToServer: true },
            csrfHeaders: () => ({}),
            t: (k) => k,
            showStatus: () => { },
            renderUploadQueue: () => { },
            pumpUploadQueue: () => { },
            maybeFlushPostUploadRefresh: async () => { },
            shouldUseDirectUpload: () => true,
            isSafePresignedUploadUrl: () => true,
        });
        const job503 = {
            id: 'j503',
            file: new Blob(['hello'], { type: 'text/plain' }),
            volume: 's3vol',
            targetDir: '',
            status: 'uploading',
            chunkIndex: 0,
            totalChunks: 1,
            cancelled: false,
            paused: false,
        };
        job503.file.name = 'a.txt';
        const uploadCtrl503 = mkUploadCtrl();
        uploadCtrl503.uploadJobs = [job503];
        await uploadMod46.processUploadJob(uploadCtrl503, job503);
        assert.equal(job503.directUploadFallback, true, '503 presign must fall back to server upload when fallbackToServer is enabled');
        assert.equal(uploadCtrl503.uploadJobs.length, 0, 'fallback server upload must complete and remove job from queue');
        assert.equal(calls.includes('/upload'), true);

        globalThis.fetch = async () => ({
            ok: false,
            status: 403,
            json: async () => ({ ok: false, code: 'errors.access_denied', error: 'Forbidden' }),
        });
        const job403 = {
            id: 'j403',
            file: new Blob(['hello'], { type: 'text/plain' }),
            volume: 's3vol',
            targetDir: '',
            status: 'uploading',
            chunkIndex: 0,
            totalChunks: 1,
            cancelled: false,
            paused: false,
        };
        job403.file.name = 'b.txt';
        await uploadMod46.processUploadJob(mkUploadCtrl(), job403);
        assert.equal(job403.status, 'error', '403 presign must stop immediately without falling back');
        assert.equal(job403.error, 'Forbidden');
    } finally {
        globalThis.fetch = prevFetch46;
    }

    // 2. browser_controller: toggleTrash holds _pendingTrashEnter until enterTrashMode settles & onTurboBeforeCache resets it
    const bTrash46 = new BrowserCtrl46();
    let pendingInsideEnter = null;
    bTrash46.getCapabilities = () => ({ trashEnabled: true });
    bTrash46.hideContextMenu = () => { };
    bTrash46.closeLightbox = () => { };
    bTrash46.closeModal = () => { };
    bTrash46.closeSettingsPopover = () => { };
    bTrash46.hideDropOverlay = () => { };
    bTrash46.cancelSearchTimers = () => { };
    bTrash46.cancelRecursiveSearch = () => { };
    bTrash46.isMobileSidebarOpen = () => false;
    bTrash46.loadTrashModule = async () => ({
        prefetchTrash: () => ({ promise: Promise.resolve(null), controller: null }),
        abortPrefetch: () => { },
        enterTrashMode: async (c) => { pendingInsideEnter = c._pendingTrashEnter; },
    });
    await bTrash46.toggleTrash();
    assert.equal(pendingInsideEnter, true, '_pendingTrashEnter must stay true while enterTrashMode awaits');
    assert.equal(bTrash46._pendingTrashEnter, false, '_pendingTrashEnter must reset in finally after enterTrashMode');

    bTrash46._pendingTrashEnter = true;
    const tokBefore = (bTrash46._trashToggleToken = 7);
    bTrash46.trashMode = false;
    bTrash46.hasSpinnerTarget = false;
    bTrash46.hasSettingsPopoverTarget = false;
    bTrash46.isMobileViewport = () => false;
    bTrash46.clearSearchTimers = () => { };
    bTrash46.cancelRecursiveSearch = () => { };
    bTrash46.abortRequests = () => { };
    bTrash46.onTurboBeforeCache();
    assert.equal(bTrash46._pendingTrashEnter, false, 'onTurboBeforeCache must reset _pendingTrashEnter');
    assert.equal(bTrash46._trashToggleToken, tokBefore + 1, 'onTurboBeforeCache must bump _trashToggleToken');

    // 3. clipboard_bulk_module & drag_drop_module preserve selection when volume changes mid-flight
    let clipCleared = 0;
    const clipCtrl46 = {
        isPasting: false,
        isDisconnected: false,
        trashMode: false,
        volumeValue: 'volA',
        pathValue: 'dest',
        moveUrlValue: '/move',
        clipboard: { mode: 'copy', volume: 'volA', paths: ['src.txt'], kinds: { 'src.txt': 'file' } },
        getCapabilities: () => ({ copy: true, move: true }),
        clearSelection: () => { clipCleared += 1; },
        syncClipboardUi: () => { },
        invalidateClientCaches: () => { },
        invalidateVolumeCaches: () => { },
        invalidateTreeCache: () => { },
        renderClipboardBar: () => { },
        showStatus: () => { },
        refreshDirectoryAndTree: async () => { },
        t: (k) => k,
        callAction: async () => {
            clipCtrl46.volumeValue = 'volB';
            return true;
        },
    };
    await clipMod46.pasteClipboard(clipCtrl46);
    assert.equal(clipCleared, 0, 'pasteClipboard must not clear selection after user switches volume mid-flight');

    let dropCleared = 0;
    const dropCtrl46 = {
        isDisconnected: false,
        trashMode: false,
        volumeValue: 'volA',
        pathValue: '',
        moveUrlValue: '/move',
        capabilitiesValue: { move: true, copy: true, allowDragMove: true },
        getCapabilities: () => ({ move: true, copy: true, allowDragMove: true }),
        clearSelection: () => { dropCleared += 1; },
        pruneClipboardPaths: () => { },
        syncClipboardUi: () => { },
        invalidateClientCaches: () => { },
        invalidateVolumeCaches: () => { },
        invalidateTreeCache: () => { },
        showStatus: () => { },
        refreshDirectoryAndTree: async () => { },
        t: (k) => k,
        callAction: async () => {
            dropCtrl46.volumeValue = 'volB';
            return true;
        },
    };
    await dragMod46.handleFolderDropSnapshot(dropCtrl46, {
        targetDir: 'dest',
        targetVolume: 'volA',
        ctrlKey: false,
        altKey: false,
        snapshot: null,
        dragItem: { path: 'a.txt', paths: ['a.txt'], name: 'a.txt' },
    });
    assert.equal(dropCleared, 0, 'handleFolderDropSnapshot must not clear selection after user switches volume mid-flight');

    // 4. inspector_module tag filter routes trashMode to renderTrashView without server pagination
    let trashRendered46 = 0;
    let serverPageCalls46 = 0;
    const inspHost = createFakeEl('div');
    const tagBtn = createFakeEl('button');
    tagBtn.dataset.inspFilterTag = 'hero';
    tagBtn.hasAttribute = (attr) => attr === 'data-insp-filter-tag';
    inspHost.closest = () => null;
    inspHost.querySelector = () => null;
    inspHost.contains = () => true;
    const inspCtrl46 = {
        trashMode: true,
        isDisconnected: false,
        inspectorModeValue: 'always',
        hasInspectorTarget: true,
        inspectorTarget: inspHost,
        pageValue: 2,
        searchInputTarget: { value: '' },
        hasSearchInputTarget: true,
        getCapabilities: () => ({ showSearch: true }),
        foldSearch: (s) => s.toLowerCase(),
        isRecursiveQueryReady: () => false,
        fetchServerPage: () => { serverPageCalls46 += 1; },
        exitTrashAndRestoreView: async () => { trashRendered46 += 1; },
        formatDateTime: () => 'now',
        renderFolderSvg: () => '',
        formatNumber: (n) => String(n),
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        t: (k) => k,
    };
    let clickHandler46 = null;
    inspHost.addEventListener = (ev, fn) => {
        if (ev === 'click') clickHandler46 = fn;
    };
    inspMod46.renderInspectorPanel(inspCtrl46, ['docs'], { path: 'docs', name: 'docs', kind: 'folder', lastModified: 0 });
    await clickHandler46({ target: { closest: (sel) => (sel.includes('data-insp-') ? tagBtn : null) } });
    assert.equal(trashRendered46, 1, 'inspector tag click in trashMode must call exitTrashAndRestoreView');
    assert.equal(serverPageCalls46, 0, 'inspector tag click in trashMode must not call fetchServerPage');

    // 5. image_editor_module syncFormatUi leaves overwrite tooltip blank while loading & disables transform/crop buttons
    const prevDocEd46 = globalThis.document;
    const prevImgEd46 = globalThis.Image;
    try {
        const overwriteBtn = createFakeEl('button');
        const opBtn = createFakeEl('button');
        const ratioBtn = createFakeEl('button');
        const resetBtn = createFakeEl('button');
        const canvasEl = createFakeEl('canvas');
        canvasEl.getContext = () => ({ clearRect() { }, drawImage() { } });
        const modalBody = createFakeEl('div');
        modalBody.querySelector = (sel) => {
            if (sel === '[data-ed-save="overwrite"]') return overwriteBtn;
            if (sel === '[data-editor-canvas]') return canvasEl;
            if (sel === '[data-ed-crop-reset]') return resetBtn;
            return null;
        };
        modalBody.querySelectorAll = (sel) => {
            if (sel === '[data-ed-op], [data-ed-ratio], [data-ed-crop-reset]') return [opBtn, ratioBtn, resetBtn];
            if (sel === '[data-ed-op]') return [opBtn];
            if (sel === '[data-ed-ratio]') return [ratioBtn];
            return [];
        };
        globalThis.document = {
            createElement: () => ({ width: 0, height: 0, getContext: () => null }),
            addEventListener: () => { },
            removeEventListener: () => { },
        };
        globalThis.Image = class FakeImage { };
        const edCtrl = {
            isDisconnected: false,
            volumeValue: 'local',
            hasModalBodyTarget: true,
            modalBodyTarget: modalBody,
            capabilitiesValue: { imageEditor: true, delete: true },
            isEditableRasterExtension: () => true,
            isSafeUrl: () => true,
            openModal: () => { },
            registerDragCleanup: () => { },
            unregisterDragCleanup: () => { },
            buildActionUrl: (_b, p) => `/dl?p=${p}`,
            formatNumber: (n) => String(n),
            escapeHtml: (s) => String(s ?? ''),
            escapeAttr: (s) => String(s ?? ''),
            t: (k) => k,
        };
        imgEdMod46.openImageEditorModal(edCtrl, 'img.png', 'img.png', '/preview/img.png');
        assert.equal(overwriteBtn.title, '', 'overwriteBtn.title must stay empty while image is still loading');
        assert.equal(opBtn.disabled, true, 'transform button must be disabled before image loads');
        assert.equal(ratioBtn.disabled, true, 'ratio button must be disabled before image loads');
        assert.equal(resetBtn.disabled, true, 'reset button must be disabled before image loads');
    } finally {
        globalThis.document = prevDocEd46;
        globalThis.Image = prevImgEd46;
    }

    // 6. core.css uses high-contrast dark accent colors instead of low-contrast dark blue (#2563eb / #206bc4)
    const coreCss46 = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    assert.equal(coreCss46.includes('--liveux-fm-accent: #60a5fa;'), true, 'Dark themes must use WCAG-AA #60a5fa accent');
    assert.equal(coreCss46.includes('--liveux-fm-accent: #7cb4ff;'), true, 'Tabler dark theme must use WCAG-AA #7cb4ff accent');
});

test('29. Sweep-47 regressions: 304 recursive search reload, multipart & serverMaxBytes upload fallbacks, move/crud/dnd/clipboard guards & WCAG AA contrast', async () => {
    const [
        navMod47,
        uploadMod47,
        moveMod47,
        crudMod47,
        dragMod47,
        clipMod47,
    ] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/move_modal_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/drag_drop_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/clipboard_bulk_module.js')).href),
    ]);

    // 1. completeFetchDirectory HTTP 304 re-fetches active invalidated recursive search
    let recursiveFetches47 = 0;
    const navCtrl47 = {
        isDisconnected: false,
        trashMode: false,
        volumeValue: 'local',
        pathValue: '',
        dirRequestToken: 5,
        recursiveSearch: true,
        recursiveItems: null,
        searchAbortController: null,
        dirCache: new Map([['local::', []]]),
        persistLastLocation: () => { },
        buildBreadcrumbs: () => [],
        renderBreadcrumbs: () => { },
        updatePerfBadge: () => { },
        applyClientView: () => { },
        isRecursiveQueryReady: () => true,
        fetchRecursiveSearch: () => { recursiveFetches47 += 1; },
        expandCompactItems: (x) => x,
        cacheKey: (v, p) => `${v}::${p}`,
        setLoading: () => { },
    };
    const res304 = await navMod47.completeFetchDirectory(
        navCtrl47,
        Promise.resolve({ ok: false, status: 304, headers: { get: () => null }, json: async () => ({}) }),
        new AbortController(),
        {
            volume: 'local',
            path: '',
            silent: true,
            expectedCacheKey: 'local::',
            activeType: 'all',
            activeSearch: '',
            sortBy: 'name',
            sortDir: 'asc',
            perPage: 24,
            requestToken: 5,
        },
    );
    assert.equal(res304, true);
    assert.equal(recursiveFetches47, 1, 'HTTP 304 completeFetchDirectory must re-fetch active invalidated recursive search');

    // 2. upload_engine_module: DEFAULT_UPLOAD_DENY includes new active MIMEs & serverMaxBytes caps presign fallback
    assert.equal(uploadMod47.DEFAULT_UPLOAD_DENY.includes('application/vnd.microsoft.portable-executable'), true);
    assert.equal(uploadMod47.DEFAULT_UPLOAD_DENY.includes('text/x-msdos-batch'), true);

    const prevFetch47 = globalThis.fetch;
    try {
        let serverUploads47 = 0;
        globalThis.fetch = async (url) => {
            if (url === '/presign') {
                return { ok: false, status: 503, json: async () => ({ ok: false, error: 'Presign down' }) };
            }
            serverUploads47 += 1;
            return { ok: true, status: 200, json: async () => ({ ok: true, completed: true }) };
        };
        const bigJob47 = {
            id: 'big47',
            file: { size: 5000, name: 'huge.bin', slice: () => new Blob(['x']) },
            volume: 's3vol',
            targetDir: '',
            status: 'uploading',
            chunkIndex: 0,
            totalChunks: 1,
            cancelled: false,
            paused: false,
        };
        const cappedCtrl47 = {
            isDisconnected: false,
            volumeValue: 's3vol',
            profileValue: 'default',
            localeValue: 'en',
            chunkSizeValue: 1024,
            chunkEnabledValue: true,
            maxRetriesValue: 0,
            presignUrlValue: '/presign',
            presignAbortUrlValue: '/presign-abort',
            uploadUrlValue: '/upload',
            activeUploads: 1,
            uploadJobs: [bigJob47],
            directUploadValue: { enabled: true, fallbackToServer: true },
            getEffectiveMaxUploadForVolume: (_v, isDirect) => ({ bytes: isDirect ? 10000 : 2048 }),
            csrfHeaders: () => ({}),
            t: (k) => k,
            showStatus: () => { },
            renderUploadQueue: () => { },
            pumpUploadQueue: () => { },
            maybeFlushPostUploadRefresh: async () => { },
            shouldUseDirectUpload: () => true,
            isSafePresignedUploadUrl: () => true,
        };
        await uploadMod47.processUploadJob(cappedCtrl47, bigJob47);
        assert.equal(bigJob47.status, 'error', 'Presign 503 must NOT fall back to server when file exceeds serverMaxBytes');
        assert.equal(serverUploads47, 0);
    } finally {
        globalThis.fetch = prevFetch47;
    }

    // Check multipart fallback source guard in upload_engine_module.js
    const uploadSrc47 = fs.readFileSync(path.join(assetsDir, 'js/upload_engine_module.js'), 'utf8');
    assert.match(uploadSrc47, /let fatalFallbackEligible = false;/);
    assert.match(uploadSrc47, /if \(fallbackEnabled && fatalFallbackEligible && \(serverMaxBytes <= 0 \|\| job\.file\.size <= serverMaxBytes\)\)/);

    // 3. crud_modals_module guards volumeValue during Trash refresh & drag_drop/clipboard refresh folder tree in Trash mode
    const crudSrc47 = fs.readFileSync(path.join(assetsDir, 'js/crud_modals_module.js'), 'utf8');
    const dragSrc47 = fs.readFileSync(path.join(assetsDir, 'js/drag_drop_module.js'), 'utf8');
    const clipSrc47 = fs.readFileSync(path.join(assetsDir, 'js/clipboard_bulk_module.js'), 'utf8');
    assert.match(crudSrc47, /if \(ctrl\.trashMode && ctrl\.volumeValue === sourceVolume\)/);
    assert.match(dragSrc47, /else if \(!ctrl\.isDisconnected && ctrl\.trashMode && ctrl\.volumeValue === viewVolume && needsTree\)/);
    assert.match(clipSrc47, /else if \(!ctrl\.isDisconnected && ctrl\.trashMode && ctrl\.volumeValue === viewVolume && needsTree\)/);
    assert.equal(typeof moveMod47.openMoveModal, 'function');
    assert.equal(typeof crudMod47.openDeleteModal, 'function');
    assert.equal(typeof dragMod47.handleFolderDropSnapshot, 'function');
    assert.equal(typeof clipMod47.pasteClipboard, 'function');

    // 4. core.css WCAG 2.1 AA contrast tokens (light & dark hover)
    const coreCss47 = fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8');
    assert.equal(coreCss47.includes('--liveux-fm-success: #15803d;'), true, 'Light --liveux-fm-success must be WCAG-AA #15803d');
    assert.equal(coreCss47.includes('--liveux-fm-warning: #b45309;'), true, 'Light --liveux-fm-warning must be WCAG-AA #b45309');
    assert.equal(coreCss47.includes('--liveux-fm-accent: #4f46e5;'), true, 'Light Tailwind theme must use WCAG-AA #4f46e5 accent');
    assert.equal(coreCss47.includes('--liveux-fm-accent-hover: #a5b4fc;'), true, 'Dark Tailwind hover must use WCAG-AA #a5b4fc');
    assert.equal(coreCss47.includes('--liveux-fm-accent-hover: #b0b8ff;'), true, 'Dark DaisyUI hover must use WCAG-AA #b0b8ff');
});

test('30. Sweep-48 regressions: inspector tag exit-trash, 304 mid-flight cache eviction retries, segmented aria-pressed sync & WCAG AA theme tokens', async () => {
    const [
        navMod48,
        sidebarMod48,
        inspSrc48,
        upModalSrc48,
        moveModalSrc48,
        crudModalSrc48,
        browserSrc48,
        imgEdSrc48,
        coreCss48,
    ] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/sidebar_async_module.js')).href),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'js/inspector_module.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'js/upload_modal_module.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'js/move_modal_module.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'js/crud_modals_module.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'controllers/browser_controller.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'js/image_editor_module.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8')),
    ]);

    // 1. inspector_module must exit Trash via exitTrashAndRestoreView() instead of dead renderTrashView()
    assert.equal(inspSrc48.includes('renderTrashView'), false, 'inspector_module.js must not call non-existent renderTrashView()');
    assert.match(inspSrc48, /if \(curCtrl\.trashMode\) \{\s*await curCtrl\.exitTrashAndRestoreView\(\);/);

    // 2. HTTP 304 after mid-flight cache eviction retries once without If-None-Match (fetchServerPage, completeFetchDirectory, refreshFullTree)
    const prevFetch48 = globalThis.fetch;
    try {
        const pageEtagsSeen = [];
        const spEtags = new Map([['profile=default&volume=local&path=&locale=en&page=1&perPage=24&sortBy=name&sortDir=asc&type=all&search=&compact=1', '"etag1"']]);
        const spCache = new Map([['profile=default&volume=local&path=&locale=en&page=1&perPage=24&sortBy=name&sortDir=asc&type=all&search=&compact=1', { activeKey: 'local::', items: [], meta: { page: 1 } }]]);
        globalThis.fetch = async (_url, opts = {}) => {
            pageEtagsSeen.push(opts.headers?.['If-None-Match'] || null);
            if (pageEtagsSeen.length === 1) {
                spCache.clear();
                return { ok: false, status: 304, headers: { get: () => null }, json: async () => ({}) };
            }
            return { ok: true, status: 200, headers: { get: () => '"etag2"' }, json: async () => ({ ok: true, items: [], volume: 'local', path: '', page: 1, total: 0, perPage: 24, totalPages: 1 }) };
        };
        const spCtrl = {
            isDisconnected: false,
            trashMode: false,
            listUrlValue: '/list',
            profileValue: 'default',
            volumeValue: 'local',
            pathValue: '',
            localeValue: 'en',
            perPageValue: 24,
            sortByValue: 'name',
            sortDirValue: 'asc',
            typeFilterValue: 'all',
            rawSearchQuery: '',
            searchQuery: '',
            pageValue: 1,
            dirRequestToken: 0,
            abortController: null,
            _serverPageCache: spCache,
            _serverPageEtags: spEtags,
            dirMeta: new Map(),
            dirEtags: new Map(),
            expandCompactItems: () => [],
            cacheKey: (v, p) => `${v}::${p}`,
            setDirCache: () => { },
            setLoading: () => { },
            updatePerfBadge: () => { },
            applyClientView: () => { },
            showStatus: () => { throw new Error('Should not show error banner on recovered 304'); },
            t: (k) => k,
        };
        const spRes = await navMod48.fetchServerPage(spCtrl, 1, true);
        assert.equal(spRes, true);
        assert.deepEqual(pageEtagsSeen, ['"etag1"', null], 'fetchServerPage 304 eviction retry must strip If-None-Match');

        // completeFetchDirectory 304 eviction retry
        let dirRetries = 0;
        const dirEtags = new Map([['local::', '"de1"']]);
        const dirCtrl = {
            isDisconnected: false,
            trashMode: false,
            dirRequestToken: 3,
            abortController: null,
            dirCache: new Map(),
            dirEtags,
            setLoading: () => { },
            fetchDirectory: async (_v, _p, _s, serverRefresh) => {
                dirRetries += 1;
                assert.equal(serverRefresh, true);
                return true;
            },
        };
        const dirRetryOk = await navMod48.completeFetchDirectory(
            dirCtrl,
            Promise.resolve({ ok: false, status: 304 }),
            null,
            { volume: 'local', path: '', silent: false, expectedCacheKey: 'local::', activeType: 'all', activeSearch: '', requestToken: 3 },
        );
        assert.equal(dirRetryOk, true);
        assert.equal(dirRetries, 1);
        assert.equal(dirEtags.has('local::'), false);

        // refreshFullTree 304 eviction retry
        const treeHeadersSeen = [];
        const treeCache = new Map([['local', []]]);
        const treeEtags = new Map([['local', '"te1"']]);
        globalThis.fetch = async (_url, opts = {}) => {
            treeHeadersSeen.push(opts.headers?.['If-None-Match'] || null);
            if (treeHeadersSeen.length === 1) {
                treeCache.clear();
                return { ok: false, status: 304, headers: { get: () => null }, json: async () => ({}) };
            }
            return { ok: true, status: 200, headers: { get: () => '"te2"' }, json: async () => ({ ok: true, folders: [{ name: 'docs', path: 'docs', parent: '' }] }) };
        };
        const treeCtrl = {
            isDisconnected: false,
            volumeValue: 'local',
            profileValue: 'default',
            localeValue: 'en',
            showTreeValue: true,
            hasSidebarTarget: true,
            treeUrlValue: '/tree',
            treeAbortController: null,
            _treeLoadToken: 1,
            treeCache,
            treeEtags,
            normalizeTreeFolders: (f) => f,
            renderSidebarTree: () => { },
        };
        await sidebarMod48.refreshFullTree(treeCtrl, true, false, false, 'local', 1);
        assert.deepEqual(treeHeadersSeen, ['"te1"', null], 'refreshFullTree 304 eviction retry must omit If-None-Match');
        assert.equal(treeCache.has('local'), true);
    } finally {
        globalThis.fetch = prevFetch48;
    }

    // 3. Segmented toggle groups set and sync aria-pressed
    assert.match(upModalSrc48, /aria-pressed="true" data-up-tab="device"/);
    assert.match(upModalSrc48, /b\.setAttribute\('aria-pressed', active \? 'true' : 'false'\)/);
    assert.match(moveModalSrc48, /aria-pressed="\$\{mode === 'move' \? 'true' : 'false'\}" data-move-mode="move"/);
    assert.match(crudModalSrc48, /aria-pressed="\$\{scheme === 'auto' \? 'true' : 'false'\}" data-scheme="auto"/);
    assert.match(crudModalSrc48, /aria-pressed="\$\{fStyle === 'tile' \? 'true' : 'false'\}" data-folder-style="tile"/);
    assert.match(browserSrc48, /btn\.setAttribute\('aria-pressed', active \? 'true' : 'false'\)/);
    assert.match(imgEdSrc48, /aria-pressed="true" data-ed-ratio="free"/);

    // 4. core.css WCAG AA tokens across light & dark themes
    assert.equal(coreCss48.includes('--liveux-fm-danger: #c81e1e;'), true);
    assert.equal(coreCss48.includes('--liveux-fm-accent: #0b5ed7;'), true);
    assert.equal(coreCss48.includes('--liveux-fm-text-muted: #526074;'), true);
    assert.equal(coreCss48.includes('--liveux-fm-accent: #949eff;'), true);
    assert.equal(coreCss48.includes('--liveux-fm-accent: #7cb7fb;'), true);
});

test('31. Sweep-49 regressions: bounded 304 retry & spinner cleanup, Trash->serverPaginated filter sync, valid empty-area Paste, aria-pressed parity, share timer & dark contrast', async () => {
    const [
        navMod49,
        trashMod49,
        ctxMod49,
        inspSrc49,
        secModalSrc49,
        browserSrc49,
        topbarTwig49,
        sidebarTwig49,
        coreCss49,
    ] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'js/inspector_module.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'js/secondary_modals_module.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'controllers/browser_controller.js'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(path.dirname(assetsDir), 'templates/base/parts/_topbar.html.twig'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(path.dirname(assetsDir), 'templates/base/parts/_sidebar.html.twig'), 'utf8')),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'styles/core.css'), 'utf8')),
    ]);

    // 1. Bounded 304 retry stops when serverRefresh is already true & preserves allowFallback/includeTree
    let retryCalls49 = 0;
    let errShown49 = 0;
    const dirCtrl49 = {
        isDisconnected: false,
        trashMode: false,
        dirRequestToken: 7,
        abortController: null,
        dirCache: new Map(),
        dirEtags: new Map([['local::sub', '"e49"']]),
        setLoading: () => { },
        showStatus: () => { errShown49 += 1; },
        t: (k) => k,
        fetchDirectory: async (_v, _p, _s, serverRefresh, allowFallback, includeTree) => {
            retryCalls49 += 1;
            assert.equal(serverRefresh, true);
            assert.equal(allowFallback, true);
            assert.equal(includeTree, true);
            return true;
        },
    };
    const r1 = await navMod49.completeFetchDirectory(
        dirCtrl49,
        Promise.resolve({ ok: false, status: 304 }),
        null,
        { volume: 'local', path: 'sub', silent: false, expectedCacheKey: 'local::sub', activeType: 'all', activeSearch: '', requestToken: 7, serverRefresh: false, allowFallback: true, includeTree: true },
    );
    assert.equal(r1, true);
    assert.equal(retryCalls49, 1);

    const r2 = await navMod49.completeFetchDirectory(
        dirCtrl49,
        Promise.resolve({ ok: false, status: 304 }),
        null,
        { volume: 'local', path: 'sub', silent: false, expectedCacheKey: 'local::sub', activeType: 'all', activeSearch: '', requestToken: 7, serverRefresh: true, allowFallback: true, includeTree: true },
    );
    assert.equal(r2, false);
    assert.equal(retryCalls49, 1, 'serverRefresh=true must NOT infinitely recurse on 304');
    assert.equal(errShown49, 1);

    // 2. exitTrashAndRestoreView fetches server page when serverPaginated cache meta mismatches current filter/search
    let serverPageFetched49 = 0;
    let applyClientCalled49 = 0;
    await trashMod49.exitTrashAndRestoreView({
        isDisconnected: false,
        trashMode: true,
        navToken: 1,
        volumeValue: 'local',
        pathValue: '',
        typeFilterValue: 'image',
        rawSearchQuery: '',
        searchQuery: '',
        sortByValue: 'name',
        sortDirValue: 'asc',
        perPageValue: 24,
        pageValue: 1,
        listUrlValue: '/list',
        dirCache: new Map([['local::', []]]),
        treeCache: new Map([['local', []]]),
        dirMeta: new Map([['local::', { serverPaginated: true, typeFilter: 'all', search: '', sortBy: 'name', sortDir: 'asc', perPage: 24, page: 1 }]]),
        cacheKey: (v, p) => `${v}::${p}`,
        syncTrashUi: () => { },
        setLoading: () => { },
        fetchServerPage: async () => { serverPageFetched49 += 1; },
        applyClientView: () => { applyClientCalled49 += 1; },
    });
    assert.equal(serverPageFetched49, 1, 'exitTrashAndRestoreView must call fetchServerPage when serverPaginated filter changed while in Trash');
    assert.equal(applyClientCalled49, 0);

    // 3. inspector_module calls cancelSearchTimers() + cancelRecursiveSearch() & exits Trash cleanly
    assert.match(inspSrc49, /curCtrl\.cancelSearchTimers\?\.\(\);/);
    assert.match(inspSrc49, /await curCtrl\.exitTrashAndRestoreView\(\);\s*return;/);

    // 4. showEmptyAreaContextMenu hides Paste when move clipboard targets are already in current directory
    const emptyMenuEl = createFakeEl('div');
    const ctxCtrl49 = {
        hasContextMenuTarget: true,
        contextMenuTarget: emptyMenuEl,
        hasContentAreaTarget: true,
        contentAreaTarget: { getBoundingClientRect: () => ({ top: 0, left: 0, width: 400, height: 300, right: 400, bottom: 300 }) },
        isPasting: false,
        volumeValue: 'local',
        pathValue: 'docs',
        renderedPaths: ['docs/a.txt'],
        sortByValue: 'name',
        sortDirValue: 'asc',
        perPageValue: 24,
        clipboard: { mode: 'move', volume: 'local', paths: ['docs/a.txt', 'docs'] },
        getCapabilities: () => ({ showContextNav: false, move: true, copy: true, createFolder: true, upload: true }),
        getPerPageOptions: () => [24],
        registerUiIconFallbacks: () => { },
        closeSettingsPopover: () => { },
        ctxIcon: () => '',
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        t: (k) => k,
        isRtl: () => false,
        positionAndOpenContextMenu: () => { },
        element: createFakeEl('div'),
    };
    const prevDoc49 = globalThis.document;
    try {
        globalThis.document = { body: createFakeEl('body') };
        ctxMod49.showEmptyAreaContextMenu(ctxCtrl49, 10, 10);
    } finally {
        globalThis.document = prevDoc49;
    }
    assert.equal(emptyMenuEl.innerHTML.includes('data-ctx="paste"'), false, 'Empty area menu must hide Paste when no clipboard paths are valid for current dir');

    // 5. aria-pressed parity, share copy timer cleanup & WCAG dark tokens
    assert.match(topbarTwig49, /aria-pressed="false" data-\{\{ ctrl \}\}-target="trashBtn"/);
    assert.match(topbarTwig49, /aria-pressed="false" data-\{\{ ctrl \}\}-target="fullscreenBtn"/);
    assert.match(sidebarTwig49, /aria-pressed="false" data-\{\{ ctrl \}\}-target="sidebarTrashBtn"/);
    assert.match(browserSrc49, /this\.trashBtnTarget\.setAttribute\('aria-pressed', pressed\)/);
    assert.match(inspSrc49, /aria-pressed="\$\{activeItem\.pinned \? 'true' : 'false'\}" data-insp-pin/);
    assert.match(secModalSrc49, /_registerModalCloseCleanup\?\.\('shareModal:copyTimer'/);
    assert.equal(coreCss49.includes('--liveux-fm-text-muted: #929cad;'), true);
    assert.equal(coreCss49.includes('--liveux-fm-danger: #fca5a5;'), true);
});

test('32. Sweep-50 regressions: per-instance modal DOM IDs prevent multi-instance label/input collisions', async () => {
    const [crudMod50, secMod50] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/secondary_modals_module.js')).href),
    ]);

    const makeCtrl = (token) => {
        const modals = [];
        return {
            modals,
            ctrl: {
                dragInstanceToken: token,
                volumeValue: 'local',
                volumeLabelValue: 'Local',
                pathValue: '',
                modalBodyTarget: createFakeEl('div'),
                hasModalBodyTarget: false,
                t: (k) => k,
                escapeHtml: (s) => String(s ?? ''),
                escapeAttr: (s) => String(s ?? ''),
                sanitizeHexColor: (c) => c || '',
                sanitizeInlineSvg: (s) => s,
                renderFolderSvg: () => '<svg></svg>',
                resolveInlineImageUrl: () => '',
                getCapabilities: () => ({ aiEnrich: false }),
                getIconSet: () => ({ defaultFolderColor: '#2563eb', badges: {} }),
                openModal: (_title, html) => { modals.push(html); },
                closeModal: () => { },
            },
        };
    };

    const a = makeCtrl('inst-alpha');
    const b = makeCtrl('inst-beta');

    for (const entry of [a, b]) {
        crudMod50.openNewFolderModal(entry.ctrl);
        crudMod50.openRenameModal(entry.ctrl, 'a.jpg', 'a.jpg');
        crudMod50.openCloneModal(entry.ctrl, 'a.jpg', 'a.jpg');
        await secMod50.openFolderColorModal(entry.ctrl, 'docs', 'docs', '#2563eb', '');
        secMod50.openFileMetadataModal(entry.ctrl, { path: 'a.jpg', name: 'a.jpg', meta: {} });
        secMod50.openShareLinkModal(entry.ctrl, { path: 'a.jpg', name: 'a.jpg' });
    }

    const extractIds = (html) => Array.from(html.matchAll(/\bid="([^"]+)"/g), (m) => m[1]);
    const idsA = a.modals.flatMap(extractIds);
    const idsB = b.modals.flatMap(extractIds);

    assert.equal(idsA.length, 10);
    assert.equal(idsB.length, 10);
    assert.equal(idsA.every((id) => id.endsWith('-inst-alpha')), true);
    assert.equal(idsB.every((id) => id.endsWith('-inst-beta')), true);
    assert.equal(idsA.some((id) => idsB.includes(id)), false, 'Multi-instance Browser modals must never share DOM IDs');

    assert.match(a.modals[0], /for="liveux-fm-new-folder-name-inst-alpha"[\s\S]*id="liveux-fm-new-folder-name-inst-alpha"/);
    assert.match(a.modals[1], /for="liveux-fm-rename-input-inst-alpha"[\s\S]*id="liveux-fm-rename-input-inst-alpha"/);
    assert.match(a.modals[2], /for="liveux-fm-clone-input-inst-alpha"[\s\S]*id="liveux-fm-clone-input-inst-alpha"/);
    assert.match(a.modals[3], /for="liveux-fm-folder-color-hex-inst-alpha"[\s\S]*id="liveux-fm-folder-color-native-inst-alpha"[\s\S]*id="liveux-fm-folder-color-hex-inst-alpha"/);
    assert.match(a.modals[4], /for="liveux-fm-meta-alt-inst-alpha"[\s\S]*id="liveux-fm-meta-alt-inst-alpha"/);
    assert.match(a.modals[4], /for="liveux-fm-meta-title-inst-alpha"[\s\S]*id="liveux-fm-meta-title-inst-alpha"/);
    assert.match(a.modals[4], /for="liveux-fm-meta-caption-inst-alpha"[\s\S]*id="liveux-fm-meta-caption-inst-alpha"/);
    assert.match(a.modals[4], /for="liveux-fm-meta-tags-inst-alpha"[\s\S]*id="liveux-fm-meta-tags-inst-alpha"/);
    assert.match(a.modals[5], /for="liveux-fm-share-ttl-inst-alpha"[\s\S]*id="liveux-fm-share-ttl-inst-alpha"/);

    // Unsafe characters in dragInstanceToken are stripped from generated IDs/for attributes
    const unsafe = makeCtrl('a"b<c>');
    crudMod50.openRenameModal(unsafe.ctrl, 'x.txt', 'x.txt');
    assert.match(unsafe.modals[0], /for="liveux-fm-rename-input-abc"[\s\S]*id="liveux-fm-rename-input-abc"/);
});

test('33. Sweep-51 regressions: exitTrashAndRestoreView restores active recursive search on cached dir & move search a11y', async () => {
    const [trashMod51, moveMod51, inspSrc51] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/move_modal_module.js')).href),
        Promise.resolve(fs.readFileSync(path.join(assetsDir, 'js/inspector_module.js'), 'utf8')),
    ]);

    // 1. exitTrashAndRestoreView on a cached directory restores recursive search when recursiveItems === null
    let applyCount = 0;
    let recursiveFetchCount = 0;
    const ctrlCached = {
        isDisconnected: false,
        trashMode: true,
        navToken: 10,
        volumeValue: 'local',
        pathValue: '',
        listUrlValue: '/list',
        recursiveSearch: true,
        recursiveItems: null,
        searchAbortController: null,
        dirCache: new Map([['local::', []]]),
        treeCache: new Map([['local', []]]),
        dirMeta: new Map([['local::', { serverPaginated: false }]]),
        cacheKey: (v, p) => `${v}::${p}`,
        syncTrashUi: () => { },
        setLoading: () => { },
        isRecursiveQueryReady: () => true,
        applyClientView: () => { applyCount += 1; },
        fetchRecursiveSearch: async () => { recursiveFetchCount += 1; },
    };
    await trashMod51.exitTrashAndRestoreView(ctrlCached);
    assert.equal(applyCount, 1);
    assert.equal(recursiveFetchCount, 1, 'exitTrashAndRestoreView must re-fetch active recursive search on cached directory');

    // 2. Does not duplicate fetchRecursiveSearch when recursiveItems is already hydrated or fetch is in flight
    let skippedFetchCount = 0;
    await trashMod51.exitTrashAndRestoreView({
        ...ctrlCached,
        trashMode: true,
        recursiveItems: [],
        applyClientView: () => { },
        fetchRecursiveSearch: async () => { skippedFetchCount += 1; },
    });
    await trashMod51.exitTrashAndRestoreView({
        ...ctrlCached,
        trashMode: true,
        searchAbortController: { abort: () => { } },
        applyClientView: () => { },
        fetchRecursiveSearch: async () => { skippedFetchCount += 1; },
    });
    assert.equal(skippedFetchCount, 0);

    // 3. inspector_module tag filter cancels recursive search without duplicate post-exit fetch
    assert.match(inspSrc51, /curCtrl\.cancelRecursiveSearch\?\.\(\);/);

    // 4. openMoveModal search input has aria-label and decorative SVG has aria-hidden="true"
    let capturedMoveHtml = '';
    const moveCtrl = {
        volumeValue: 'local',
        volumeLabelValue: 'Local',
        treeCache: new Map([['local', []]]),
        hasModalBodyTarget: false,
        modalBodyTarget: { querySelector: () => null, querySelectorAll: () => [] },
        getCapabilities: () => ({ move: true, copy: true }),
        getActiveItemsByPathMap: () => new Map([['a.txt', { kind: 'file', name: 'a.txt', path: 'a.txt' }]]),
        getCollator: () => new Intl.Collator('en'),
        selectedMap: new Map(),
        formatNumber: (n) => String(n),
        t: (k) => k,
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        openModal: (_title, html) => { capturedMoveHtml = html; },
        closeModal: () => { },
    };
    await moveMod51.openMoveModal(moveCtrl, 'a.txt', 'a.txt', 'move');
    assert.match(capturedMoveHtml, /<svg[^>]*aria-hidden="true"[^>]*class="liveux-fm-search-icon"/);
    assert.match(capturedMoveHtml, /<input type="search"[^>]*aria-label="search\.target_folder"[^>]*data-move-search>/);
});

test('34. Sweep-52 regressions: inspector tag cancels recursive search without duplicate post-exit fetch, exitTrashAndRestoreView handles ok===null & token races, setTypeFilter clears recursiveTimer & cut paste preserves newer clipboard', async () => {
    const [inspMod52, trashMod52, navMod52, clipMod52] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/clipboard_bulk_module.js')).href),
    ]);

    // 1. Inspector tag filter cancels recursive state & does not duplicate fetchRecursiveSearch after exitTrashAndRestoreView
    const inspEl = createFakeEl('div');
    let tagClickHandler = null;
    inspEl.closest = () => null;
    inspEl.querySelector = () => null;
    inspEl.contains = () => true;
    inspEl.addEventListener = (evt, fn) => {
        if (evt === 'click') {
            tagClickHandler = fn;
        }
    };
    const fakeTagTrigger = createFakeEl('button');
    fakeTagTrigger.dataset.inspFilterTag = 'x';
    fakeTagTrigger.hasAttribute = (attr) => attr === 'data-insp-filter-tag';
    const makeTagEvent = () => ({
        preventDefault: () => { },
        target: { closest: (sel) => (sel.includes('data-insp-') ? fakeTagTrigger : null) },
    });

    const curCtrlState = {
        element: inspEl,
        hasInspectorTarget: true,
        inspectorTarget: inspEl,
        inspectorModeValue: 'always',
        hasSearchInputTarget: false,
        trashMode: false,
        recursiveSearch: true,
        rawSearchQuery: '',
        searchQuery: '',
        pageValue: 2,
        _filterActionToken: 0,
        cancelSearchTimersCalled: 0,
        cancelRecursiveSearchCalled: 0,
        applyClientCalls: 0,
        exitTrashCalls: 0,
        recursiveFetchCalls: 0,
        getCapabilities: () => ({ showSearch: true }),
        foldSearch: (s) => String(s || '').toLowerCase(),
        isRecursiveQueryReady: () => false,
        isServerPaginatedDirectory: () => false,
        formatDateTime: () => 'now',
        renderFolderSvg: () => '',
        formatNumber: (n) => String(n),
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        t: (k) => k,
        cancelSearchTimers() { this.cancelSearchTimersCalled += 1; },
        cancelRecursiveSearch() { this.cancelRecursiveSearchCalled += 1; },
        applyClientView() { this.applyClientCalls += 1; },
        async exitTrashAndRestoreView() { this.exitTrashCalls += 1; this.trashMode = false; },
        async fetchRecursiveSearch() { this.recursiveFetchCalls += 1; },
    };
    inspMod52.renderInspectorPanel(curCtrlState, ['docs'], { path: 'docs', name: 'docs', kind: 'folder', lastModified: 0 });
    assert.ok(tagClickHandler);
    await tagClickHandler(makeTagEvent());
    assert.equal(curCtrlState.cancelRecursiveSearchCalled, 1, '1-char tag in non-Trash must cancel in-flight recursive search');
    assert.equal(curCtrlState._filterActionToken, 1);
    assert.equal(curCtrlState.applyClientCalls, 1);

    // In Trash mode, inspector relies strictly on exitTrashAndRestoreView() (even if recursiveItems stays null on simulated failure)
    curCtrlState.trashMode = true;
    curCtrlState.isRecursiveQueryReady = () => true;
    await tagClickHandler(makeTagEvent());
    assert.equal(curCtrlState.exitTrashCalls, 1);
    assert.equal(curCtrlState.recursiveFetchCalls, 0, 'inspector_module must NOT double-call fetchRecursiveSearch after exitTrashAndRestoreView');

    // 2. exitTrashAndRestoreView bails out when dirMissed fetch returns null (superseded) or token changes during refreshFullTree
    let applySuperseded = 0;
    let serverSuperseded = 0;
    let recursiveSuperseded = 0;
    await trashMod52.exitTrashAndRestoreView({
        isDisconnected: false,
        trashMode: true,
        navToken: 1,
        _trashToggleToken: 0,
        _filterActionToken: 0,
        volumeValue: 'local',
        pathValue: '',
        listUrlValue: '/list',
        recursiveSearch: true,
        recursiveItems: null,
        searchAbortController: null,
        dirCache: new Map(),
        treeCache: new Map([['local', []]]),
        dirMeta: new Map(),
        cacheKey: (v, p) => `${v}::${p}`,
        syncTrashUi: () => { },
        setLoading: () => { },
        refreshDirectoryAndTree: async () => null,
        isRecursiveQueryReady: () => true,
        applyClientView: () => { applySuperseded += 1; },
        fetchServerPage: async () => { serverSuperseded += 1; },
        fetchRecursiveSearch: async () => { recursiveSuperseded += 1; },
    });
    assert.equal(applySuperseded + serverSuperseded + recursiveSuperseded, 0, 'Superseded dirMissed (ok === null) must bail out cleanly');

    let applyTreeRace = 0;
    const raceCtrl = {
        isDisconnected: false,
        trashMode: true,
        navToken: 1,
        _trashToggleToken: 0,
        _filterActionToken: 0,
        volumeValue: 'local',
        pathValue: '',
        listUrlValue: '/list',
        treeUrlValue: '/tree',
        dirCache: new Map([['local::', []]]),
        treeCache: new Map(),
        dirMeta: new Map(),
        cacheKey: (v, p) => `${v}::${p}`,
        syncTrashUi: () => { },
        setLoading: () => { },
        refreshFullTree: async () => {
            raceCtrl._filterActionToken += 1;
        },
        applyClientView: () => { applyTreeRace += 1; },
    };
    await trashMod52.exitTrashAndRestoreView(raceCtrl);
    assert.equal(applyTreeRace, 0, 'Filter/token change during refreshFullTree must prevent stale applyClientView');

    // 3. setTypeFilter clears pending ctrl.recursiveTimer
    const typeCtrl = {
        trashMode: false,
        typeFilterValue: 'all',
        pageValue: 2,
        hasTypeFiltersTarget: false,
        recursiveSearch: true,
        recursiveTimer: setTimeout(() => { }, 10000),
        cancelSearchTimers: () => { },
        isRecursiveQueryReady: () => true,
        fetchRecursiveSearch: async () => { },
    };
    await navMod52.setTypeFilter(typeCtrl, 'image');
    assert.equal(typeCtrl.recursiveTimer, null, 'setTypeFilter must clear armed recursiveTimer');

    // 4. pasteClipboard (cut mode) preserves newer clipboard written while bulkMove is in flight
    const oldClipboard = { mode: 'move', volume: 'local', paths: ['a.txt'], kinds: { 'a.txt': 'file' } };
    const newerClipboard = { mode: 'copy', volume: 'local', paths: ['b.txt'], kinds: { 'b.txt': 'file' } };
    const pasteCtrl = {
        trashMode: false,
        isPasting: false,
        volumeValue: 'local',
        pathValue: 'dest',
        clipboard: oldClipboard,
        hasClipboardPasteBtnTarget: false,
        getCapabilities: () => ({ move: true, copy: true }),
        getActiveItemsByPathMap: () => new Map(),
        invalidateScope: () => { },
        clearSelection: () => { },
        syncClipboardUi: () => { },
        syncSelectionUi: () => { },
        refreshDirectoryAndTree: async () => true,
        callAction: async () => {
            pasteCtrl.clipboard = newerClipboard;
            return true;
        },
    };
    await clipMod52.pasteClipboard(pasteCtrl, 'dest');
    assert.deepEqual(pasteCtrl.clipboard, newerClipboard, 'Cut paste must preserve newer clipboard created while bulkMove was in flight');
});

test('35. Sweep-53 regressions: Trash recursive-search entry points route through exitTrashAndRestoreView, fetchServerPage cancels serverSearchTimer & onDialogClosed clears timers/prefetches', async () => {
    const [navMod53, BrowserController] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        loadStimulusController('controllers/browser_controller.js'),
    ]);

    // 1. setTypeFilter, toggleRecursiveSearch, and onSearchInput (recursiveTimer) route Trash exits through exitTrashAndRestoreView()
    const makeTrashRecCtrl = () => {
        const ctrl = {
            isDisconnected: false,
            trashMode: true,
            recursiveSearch: true,
            typeFilterValue: 'all',
            pageValue: 1,
            hasTypeFiltersTarget: false,
            hasRecursiveSearchBtnTarget: false,
            recursiveTimer: null,
            _clientSearchTimer: null,
            cancelRecursiveCalled: 0,
            exitTrashCalled: 0,
            fetchRecursiveCalled: 0,
            cancelSearchTimers: () => { },
            cancelRecursiveSearch() { this.cancelRecursiveCalled += 1; },
            ensureOverlayCssLoaded: () => { },
            isRecursiveQueryReady: () => true,
            foldSearch: (s) => String(s || '').toLowerCase(),
            async exitTrashAndRestoreView() { this.exitTrashCalled += 1; this.trashMode = false; },
            async fetchRecursiveSearch() { this.fetchRecursiveCalled += 1; },
        };
        return ctrl;
    };

    const typeTrashCtrl = makeTrashRecCtrl();
    await navMod53.setTypeFilter(typeTrashCtrl, 'image');
    assert.equal(typeTrashCtrl.cancelRecursiveCalled, 1);
    assert.equal(typeTrashCtrl.exitTrashCalled, 1);
    assert.equal(typeTrashCtrl.fetchRecursiveCalled, 0);

    const toggleTrashCtrl = makeTrashRecCtrl();
    toggleTrashCtrl.recursiveSearch = false;
    await navMod53.toggleRecursiveSearch(toggleTrashCtrl);
    assert.equal(toggleTrashCtrl.cancelRecursiveCalled, 1);
    assert.equal(toggleTrashCtrl.exitTrashCalled, 1);
    assert.equal(toggleTrashCtrl.fetchRecursiveCalled, 0);

    const inputTrashCtrl = makeTrashRecCtrl();
    await navMod53.onSearchInput(inputTrashCtrl, 'logo');
    assert.ok(inputTrashCtrl.recursiveTimer);
    await new Promise((r) => setTimeout(r, 320));
    assert.equal(inputTrashCtrl.cancelRecursiveCalled, 1);
    assert.equal(inputTrashCtrl.exitTrashCalled, 1);
    assert.equal(inputTrashCtrl.fetchRecursiveCalled, 0);

    // 2. fetchServerPage cancels armed serverSearchTimer (module + controller)
    let modCancelCalls = 0;
    await navMod53.fetchServerPage({
        isDisconnected: true,
        trashMode: false,
        listUrlValue: '',
        cancelSearchTimers: () => { modCancelCalls += 1; },
    });
    assert.equal(modCancelCalls, 0);

    await navMod53.fetchServerPage({
        isDisconnected: false,
        trashMode: false,
        listUrlValue: '/list',
        profileValue: 'default',
        dirEtags: new Map(),
        abortController: null,
        cancelSearchTimers: () => { modCancelCalls += 1; },
        setLoading: () => { },
        syncListPaginationUi: () => { },
        handleErrorResponse: async () => { },
        showStatus: () => { },
        t: (k) => k,
    }).catch(() => { });
    // Even if fetch fails on Node mock, cancelSearchTimers() ran before fetch!
    assert.equal(modCancelCalls, 1);

    const bPage = new BrowserController();
    bPage.isDisconnected = false;
    bPage.trashMode = false;
    bPage.listUrlValue = '/list';
    bPage.serverSearchTimer = setTimeout(() => { }, 10000);
    bPage._navigationAsyncModule = { fetchServerPage: async () => ({ ok: true }) };
    await bPage.fetchServerPage(2);
    assert.equal(bPage.serverSearchTimer, null, 'BrowserController.fetchServerPage must cancel armed serverSearchTimer');

    // 3. onDialogClosed cancels search/prefetch/tree timers, searchAbortController, scheduled rAF renders & prefetch requests
    const bDlg = new BrowserController();
    bDlg.isDisconnected = false;
    bDlg.serverSearchTimer = setTimeout(() => { }, 10000);
    bDlg._clientSearchTimer = setTimeout(() => { }, 10000);
    bDlg.recursiveTimer = setTimeout(() => { }, 10000);
    bDlg._hoverPrefetchTimer = setTimeout(() => { }, 10000);
    bDlg._treeSearchTimer = setTimeout(() => { }, 10000);
    let searchAborted53 = false;
    let prefetchAborted53 = false;
    bDlg.searchAbortController = { abort: () => { searchAborted53 = true; } };
    bDlg._prefetchControllers = new Map([['dir', { abort: () => { prefetchAborted53 = true; } }]]);
    bDlg._prefetchInFlight = new Set(['dir']);
    bDlg.element = { closest: () => null };
    bDlg.setLoading = () => { };
    bDlg.cancelInspectorImageProbe = () => { };
    bDlg.runActiveDragCleanup = () => { };
    bDlg.releaseMediaElements = () => { };
    bDlg.closeLightbox = () => { };
    bDlg.closeModal = () => { };
    bDlg.closeSettingsPopover = () => { };
    bDlg.hideContextMenu = () => { };
    bDlg.onDialogClosed();
    assert.equal(bDlg.serverSearchTimer, null);
    assert.equal(bDlg._clientSearchTimer, null);
    assert.equal(bDlg.recursiveTimer, null);
    assert.equal(bDlg._hoverPrefetchTimer, null);
    assert.equal(bDlg._treeSearchTimer, null);
    assert.equal(searchAborted53, true);
    assert.equal(prefetchAborted53, true);
    assert.equal(bDlg._prefetchControllers.size, 0);
    assert.equal(bDlg._prefetchInFlight.size, 0);
});

test('36. Sweep-54 regressions: onDialogClosed bumps _dialogOpenToken/_fsToken, onDialogOpened wasTrash refreshes tree & serverPaginated sort mismatch, cancelTrashState removed', async () => {
    const [navMod54, BrowserController] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        loadStimulusController('controllers/browser_controller.js'),
    ]);

    // 1. Dead export cancelTrashState removed
    assert.equal(typeof navMod54.cancelTrashState, 'undefined', 'Dead cancelTrashState export must be removed');

    // 2. onDialogClosed increments _dialogOpenToken & _fsToken and resets _pendingFullscreen, invalidating in-flight onDialogOpened
    let resolveNavMod54;
    let modOpenedCalled = 0;
    const bCancelOpen = new BrowserController();
    bCancelOpen.isDisconnected = false;
    bCancelOpen._dialogOpenToken = 0;
    bCancelOpen._fsToken = 4;
    bCancelOpen._pendingFullscreen = true;
    bCancelOpen.element = { closest: () => null };
    bCancelOpen.setLoading = () => { };
    bCancelOpen.cancelInspectorImageProbe = () => { };
    bCancelOpen.runActiveDragCleanup = () => { };
    bCancelOpen.releaseMediaElements = () => { };
    bCancelOpen.closeLightbox = () => { };
    bCancelOpen.closeModal = () => { };
    bCancelOpen.closeSettingsPopover = () => { };
    bCancelOpen.hideContextMenu = () => { };
    bCancelOpen._tryLoad = () => new Promise((r) => { resolveNavMod54 = r; });

    const openPromise = bCancelOpen.onDialogOpened({ detail: { mode: 'browse', volume: 'local', path: '' } });
    bCancelOpen.onDialogClosed();
    assert.equal(bCancelOpen._dialogOpenToken >= 2, true);
    assert.equal(bCancelOpen._fsToken >= 5, true);
    assert.equal(bCancelOpen._pendingFullscreen, false);
    resolveNavMod54({ onDialogOpened: async () => { modOpenedCalled += 1; } });
    await openPromise;
    assert.equal(modOpenedCalled, 0, 'Closed dialog must ignore late-resolving navigation module on reopen');

    // 3. onDialogOpened with wasTrash: true recovers missing treeCache and re-fetches server-paginated view when sort/perPage changed in Trash
    let refreshTreeCalls = 0;
    let serverPageCalls = 0;
    let clientViewCalls = 0;
    const reopenCtrl = {
        _dialogOpenToken: 7,
        isDisconnected: false,
        trashMode: true,
        _trashToggleToken: 0,
        _pendingTrashEnter: false,
        _pendingVolume: '',
        multipleValue: false,
        modeValue: 'picker',
        localeValue: 'en',
        typeFilterValue: 'all',
        rawSearchQuery: '',
        searchQuery: '',
        searchQueryActive: false,
        volumeValue: 'local',
        pathValue: '',
        sortByValue: 'size',
        sortDirValue: 'asc',
        perPageValue: 24,
        pageValue: 1,
        rememberLastDirValue: false,
        initialPath: '',
        initialVolume: 'local',
        defaultVolume: 'local',
        initialTypeFilter: 'all',
        hasTypeFiltersTarget: false,
        hasRecursiveSearchBtnTarget: false,
        listUrlValue: '/list',
        treeUrlValue: '/tree',
        dirCache: new Map([['local::', []]]),
        treeCache: new Map(),
        dirMeta: new Map([['local::', { serverPaginated: true, typeFilter: 'all', search: '', sortBy: 'name', sortDir: 'asc', perPage: 24, page: 1 }]]),
        selectedMap: new Map(),
        volumesValue: [],
        cacheKey: (v, p) => `${v}::${p}`,
        syncTrashUi: () => { },
        syncSelectionUi: () => { },
        syncLocaleAttributes: () => { },
        syncSortDirButton: () => { },
        syncTypeFilterUi: () => { },
        syncSortUi: () => { },
        clearSelection: () => { },
        closeModal: () => { },
        closeLightbox: () => { },
        closeSettingsPopover: () => { },
        hideContextMenu: () => { },
        cancelSearchTimers: () => { },
        cancelRecursiveSearch: () => { },
        persistLastVisitedLocation: () => { },
        syncDocumentLanguageAndDirection: () => { },
        hasSearchInputTarget: false,
        hasTrashAbort: false,
        trashAbortController: null,
        refreshFullTree: async () => { refreshTreeCalls += 1; },
        fetchServerPage: async () => { serverPageCalls += 1; },
        applyClientView: () => { clientViewCalls += 1; },
    };
    await navMod54.onDialogOpened(reopenCtrl, { detail: {} }, 7);
    assert.equal(refreshTreeCalls, 1, 'onDialogOpened wasTrash must refresh missing treeCache even when dirCache hits');
    assert.equal(serverPageCalls, 1, 'onDialogOpened wasTrash must refetch serverPaginated directory when sortBy changed while in Trash');
    assert.equal(clientViewCalls, 0);
});

test('37. Sweep-55 regressions: onDialogOpened Trash rollback & failed fetchServerPage fallback, stale-token guard after refreshFullTree, and exitTrashAndRestoreView failed fetchServerPage fallback', async () => {
    const [navMod55, trashMod55] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
    ]);

    const makeBaseCtrl = (overrides = {}) => ({
        _dialogOpenToken: 10,
        isDisconnected: false,
        trashMode: true,
        _trashToggleToken: 0,
        _filterActionToken: 0,
        navToken: 3,
        _pendingTrashEnter: false,
        multipleValue: false,
        modeValue: 'picker',
        localeValue: 'en',
        typeFilterValue: 'all',
        rawSearchQuery: '',
        searchQuery: '',
        volumeValue: 'local',
        pathValue: 'docs',
        sortByValue: 'name',
        sortDirValue: 'asc',
        perPageValue: 24,
        pageValue: 1,
        rememberLastDirValue: false,
        initialPath: '',
        initialVolume: 'local',
        defaultVolume: 'local',
        initialTypeFilter: 'all',
        hasRecursiveSearchBtnTarget: false,
        hasSearchInputTarget: false,
        listUrlValue: '/list',
        treeUrlValue: '/tree',
        dirCache: new Map([['local::docs', []]]),
        treeCache: new Map([['local', []]]),
        dirMeta: new Map(),
        selectedMap: new Map(),
        cacheKey: (v, p) => `${v}::${p}`,
        syncTrashUi: () => { },
        syncSelectionUi: () => { },
        syncLocaleAttributes: () => { },
        syncSortDirButton: () => { },
        syncNavButtons: () => { },
        cancelSearchTimers: () => { },
        cancelRecursiveSearch: () => { },
        trashAbortController: null,
        ...overrides,
    });

    // 1. onDialogOpened from Trash targeting another path whose navigateTo fails (returns false) falls back to applyClientView
    let clientView1 = 0;
    let navCalls1 = 0;
    const ctrl1 = makeBaseCtrl({
        initialPath: 'secret',
        navigateTo: async () => { navCalls1 += 1; return false; },
        applyClientView: () => { clientView1 += 1; },
    });
    await navMod55.onDialogOpened(ctrl1, { detail: {} }, 10);
    assert.equal(navCalls1, 1);
    assert.equal(clientView1, 1, 'Failed navigateTo from Trash rollback must fall through to applyClientView');

    // 2. onDialogOpened from Trash with serverPaginated mismatch whose fetchServerPage returns false falls back to applyClientView
    let clientView2 = 0;
    let serverCalls2 = 0;
    const ctrl2 = makeBaseCtrl({
        initialPath: 'docs',
        sortByValue: 'size',
        dirMeta: new Map([['local::docs', { serverPaginated: true, typeFilter: 'all', search: '', sortBy: 'name', sortDir: 'asc', perPage: 24, page: 1 }]]),
        fetchServerPage: async () => { serverCalls2 += 1; return false; },
        applyClientView: () => { clientView2 += 1; },
    });
    await navMod55.onDialogOpened(ctrl2, { detail: {} }, 10);
    assert.equal(serverCalls2, 1);
    assert.equal(clientView2, 1, 'Failed fetchServerPage during onDialogOpened wasTrash recovery must fall back to applyClientView');

    // 3. onDialogOpened wasTrash aborts via isStale() if navToken increments while awaiting refreshFullTree
    let resolveTree3;
    let clientView3 = 0;
    let serverCalls3 = 0;
    const ctrl3 = makeBaseCtrl({
        initialPath: 'docs',
        sortByValue: 'size',
        treeCache: new Map(),
        dirMeta: new Map([['local::docs', { serverPaginated: true, typeFilter: 'all', search: '', sortBy: 'name', sortDir: 'asc', perPage: 24, page: 1 }]]),
        refreshFullTree: () => new Promise((r) => { resolveTree3 = r; }),
        fetchServerPage: async () => { serverCalls3 += 1; return true; },
        applyClientView: () => { clientView3 += 1; },
    });
    const open3 = navMod55.onDialogOpened(ctrl3, { detail: {} }, 10);
    ctrl3.navToken += 1;
    resolveTree3();
    await open3;
    assert.equal(serverCalls3, 0, 'Stale navToken after refreshFullTree must not invoke fetchServerPage');
    assert.equal(clientView3, 0, 'Stale navToken after refreshFullTree must not invoke applyClientView');

    // 4. exitTrashAndRestoreView with serverPaginated mismatch whose fetchServerPage returns false falls back to applyClientView
    let clientView4 = 0;
    let serverCalls4 = 0;
    const ctrl4 = makeBaseCtrl({
        sortByValue: 'size',
        dirMeta: new Map([['local::docs', { serverPaginated: true, typeFilter: 'all', search: '', sortBy: 'name', sortDir: 'asc', perPage: 24, page: 1 }]]),
        fetchServerPage: async () => { serverCalls4 += 1; return false; },
        applyClientView: () => { clientView4 += 1; },
    });
    await trashMod55.exitTrashAndRestoreView(ctrl4);
    assert.equal(serverCalls4, 1);
    assert.equal(clientView4, 1, 'Failed fetchServerPage during exitTrashAndRestoreView must fall back to applyClientView');
});

test('38. Sweep-56 regressions: real BrowserController navigateTo token increment during onDialogOpened Trash/filter rollback, and lazy chunk load failure returning false', async () => {
    const [navMod56, BrowserController] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        loadStimulusController('controllers/browser_controller.js'),
    ]);

    const setupController = ({ trashMode = true, searchQuery = '' } = {}) => {
        const ctrl = new BrowserController();
        ctrl.isDisconnected = false;
        ctrl._dialogOpenToken = 20;
        ctrl.navToken = 1;
        ctrl._trashToggleToken = 1;
        ctrl._filterActionToken = 1;
        ctrl.trashMode = trashMode;
        ctrl._pendingTrashEnter = false;
        ctrl.multipleValue = false;
        ctrl.modeValue = 'picker';
        ctrl.localeValue = 'en';
        ctrl.typeFilterValue = 'all';
        ctrl.initialTypeFilter = 'all';
        ctrl.rawSearchQuery = searchQuery;
        ctrl.searchQuery = searchQuery;
        ctrl.volumeValue = 'local';
        ctrl.initialVolume = 'local';
        ctrl.defaultVolume = 'local';
        ctrl.pathValue = 'docs';
        ctrl.initialPath = 'missing';
        ctrl.sortByValue = 'name';
        ctrl.sortDirValue = 'asc';
        ctrl.perPageValue = 24;
        ctrl.pageValue = 1;
        ctrl.rememberLastDirValue = false;
        ctrl.listUrlValue = '/list';
        ctrl.treeUrlValue = '/tree';
        ctrl.dirCache = new Map([['local::docs', []]]);
        ctrl.treeCache = new Map([['local', []]]);
        ctrl.dirMeta = new Map();
        ctrl.selectedMap = new Map();
        ctrl.hasRecursiveSearchBtnTarget = false;
        ctrl.hasSearchInputTarget = false;
        ctrl.hasVolumeSelectTarget = false;
        ctrl.hideContextMenu = () => { };
        ctrl.closeSettingsPopover = () => { };
        ctrl.hideDropOverlay = () => { };
        ctrl.cancelSearchTimers = () => { };
        ctrl.cancelRecursiveSearch = () => { };
        ctrl.syncTrashUi = () => { };
        ctrl.syncSelectionUi = () => { };
        ctrl.syncLocaleAttributes = () => { };
        ctrl.syncSortDirButton = () => { };
        ctrl.syncNavButtons = () => { };
        ctrl.setLoading = () => { };
        ctrl.isServerPaginatedDirectory = () => false;
        ctrl._navigationAsyncModule = { navigateTo: async () => false };
        return ctrl;
    };

    // 1. Real BrowserController.navigateTo() increments _trashToggleToken / _filterActionToken; Trash rollback must STILL execute applyClientView()
    const trashCtrl = setupController({ trashMode: true });
    let trashClientViewCalls = 0;
    trashCtrl.applyClientView = () => { trashClientViewCalls += 1; };
    await navMod56.onDialogOpened(trashCtrl, { detail: {} }, 20);
    assert.equal(trashClientViewCalls, 1, 'Real BrowserController.navigateTo() token bump must not skip onDialogOpened wasTrash recovery');

    // 2. Non-Trash dialog reopen with active search cleared on failed navigateTo() must re-render rolled-back directory via applyClientView()
    const filterCtrl = setupController({ trashMode: false, searchQuery: 'foo' });
    let filterClientViewCalls = 0;
    filterCtrl.applyClientView = () => { filterClientViewCalls += 1; };
    await navMod56.onDialogOpened(filterCtrl, { detail: {} }, 20);
    assert.equal(filterClientViewCalls, 1, 'Cleared search/type filter before failed navigateTo() must fall through to applyClientView()');

    // 3. Real BrowserController lazy chunk load failure (!mod) must return false (failure), not null (superseded)
    const lazyFailCtrl = new BrowserController();
    lazyFailCtrl.isDisconnected = false;
    lazyFailCtrl.trashMode = false;
    lazyFailCtrl.listUrlValue = '/list';
    lazyFailCtrl._navigationAsyncModule = null;
    lazyFailCtrl._tryLoad = async () => null;
    lazyFailCtrl.hideContextMenu = () => { };
    lazyFailCtrl.closeSettingsPopover = () => { };
    lazyFailCtrl.hideDropOverlay = () => { };
    lazyFailCtrl.cancelSearchTimers = () => { };
    lazyFailCtrl.cancelRecursiveSearch = () => { };
    lazyFailCtrl.setLoading = () => { };

    assert.equal(await lazyFailCtrl.navigateTo('sub', 'local'), false, 'navigateTo() must return false when navigation_async_module fails to load');
    assert.equal(await lazyFailCtrl.refreshDirectoryAndTree(), false, 'refreshDirectoryAndTree() must return false when navigation_async_module fails to load');
    assert.equal(await lazyFailCtrl.fetchServerPage(1), false, 'fetchServerPage() must return false when navigation_async_module fails to load');
});

test('39. Sweep-57 regressions: toggleTrash during in-flight fetchTrash & guarded finally, prefetch-wait Trash dir spinner cleanup, fullscreen stale-token _pendingFullscreen guard, fetchServerPage dirRequestToken NaN guard, and onDialogOpened non-trash stale guard', async () => {
    const [navMod57, trashMod57, BrowserController] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
        loadStimulusController('controllers/browser_controller.js'),
    ]);

    // 1. toggleTrash() clears _pendingTrashEnter before awaiting fetchTrash so a second toggleTrash() exits cleanly
    let resolveFetchTrash;
    let exitCalls = 0;
    const tCtrl = new BrowserController();
    tCtrl.isDisconnected = false;
    tCtrl._trashToggleToken = 0;
    tCtrl._filterActionToken = 0;
    tCtrl.navToken = 0;
    tCtrl.trashMode = false;
    tCtrl._pendingTrashEnter = false;
    tCtrl.profileValue = 'default';
    tCtrl.volumeValue = 'local';
    tCtrl.localeValue = 'en';
    tCtrl.selectedMap = new Map();
    tCtrl.hasPaginationBarTarget = false;
    tCtrl.cancelRecursiveSearch = () => { };
    tCtrl.isMobileSidebarOpen = () => false;
    tCtrl._getApiUrl = () => '';
    tCtrl.setLoading = () => { };
    tCtrl.syncTrashUi = () => { };
    tCtrl.syncNavButtons = () => { };
    tCtrl.showStatus = () => { };
    tCtrl.exitTrashAndRestoreView = async () => { exitCalls += 1; tCtrl.trashMode = false; };
    tCtrl.loadTrashModule = async () => ({
        enterTrashMode: async (c) => {
            c.trashMode = true;
            await new Promise((r) => { resolveFetchTrash = r; });
        },
    });

    const enterP = tCtrl.toggleTrash();
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(tCtrl.trashMode, true);
    assert.equal(tCtrl._pendingTrashEnter, true, '_pendingTrashEnter stays true while enterTrashMode awaits fetchTrash');
    await tCtrl.toggleTrash();
    assert.equal(exitCalls, 1, 'Second toggleTrash() during in-flight fetchTrash() must call exitTrashAndRestoreView()');
    assert.equal(tCtrl._pendingTrashEnter, false);
    assert.equal(tCtrl.trashMode, false);
    resolveFetchTrash();
    await enterP;

    // 1b. Stale superseded loadTrashModule finally block must NOT clobber newer call _pendingTrashEnter = true
    let resolveLoad1;
    let resolveLoad2;
    let loadCount = 0;
    const raceCtrl = new BrowserController();
    raceCtrl.isDisconnected = false;
    raceCtrl._trashToggleToken = 0;
    raceCtrl._filterActionToken = 0;
    raceCtrl.navToken = 0;
    raceCtrl.trashMode = false;
    raceCtrl._pendingTrashEnter = false;
    raceCtrl.cancelRecursiveSearch = () => { };
    raceCtrl.isMobileSidebarOpen = () => false;
    raceCtrl._getApiUrl = () => '';
    raceCtrl.setLoading = () => { };
    raceCtrl.showStatus = () => { };
    raceCtrl.loadTrashModule = () => new Promise((r) => {
        loadCount += 1;
        if (loadCount === 1) resolveLoad1 = r;
        else resolveLoad2 = r;
    });
    const pRace1 = raceCtrl.toggleTrash();
    // Simulate navigateTo() superseding _trashToggleToken while Call 1 awaits loadTrashModule
    raceCtrl._trashToggleToken += 1;
    raceCtrl._pendingTrashEnter = false;
    const pRace2 = raceCtrl.toggleTrash();
    assert.equal(raceCtrl._pendingTrashEnter, true);
    resolveLoad1({ enterTrashMode: async () => { } });
    await pRace1;
    assert.equal(raceCtrl._pendingTrashEnter, true, 'Superseded toggleTrash() finally must not clear newer _pendingTrashEnter');
    let entered2 = false;
    resolveLoad2({ enterTrashMode: async () => { entered2 = true; } });
    await pRace2;
    assert.equal(entered2, true, 'Newer toggleTrash() call must still execute enterTrashMode');

    // 2. enterTrashMode() clears dir loading even when abortController is null (prefetch-wait scenario), and navigateTo() prefetch-wait finally clears dir when !abortController
    const dirLoadingLog = [];
    await trashMod57.enterTrashMode({
        abortController: null,
        isDisconnected: false,
        navToken: 1,
        dirRequestToken: 1,
        trashMode: false,
        trashUrlValue: '',
        hasPaginationBarTarget: false,
        hasTrashContainerTarget: false,
        selectedMap: new Map(),
        setLoading: (v, scope) => dirLoadingLog.push([v, scope]),
        syncTrashUi: () => { },
        syncNavButtons: () => { },
        renderTrashError: () => { },
        showStatus: () => { },
        t: (k) => k,
    });
    assert.ok(dirLoadingLog.some(([v, s]) => v === false && s === 'dir'), 'enterTrashMode must clear dir loading even when abortController is null');

    let navResolvePrefetch;
    const navDirLog = [];
    const navPrefCtrl = {
        isDisconnected: false,
        navToken: 1,
        dirRequestToken: 0,
        trashMode: false,
        volumeValue: 'local',
        pathValue: '',
        history: ['local::'],
        historyIndex: 0,
        cacheKey: (v, p) => `${v}::${p}`,
        dirCache: new Map(),
        _prefetchInFlight: new Map([['local::sub', new Promise((r) => { navResolvePrefetch = r; })]]),
        expandedFolders: new Set(),
        hasVolumeSelectTarget: false,
        abortController: null,
        syncTrashButton: () => { },
        syncTrashToolbarState: () => { },
        getCapabilities: () => ({ showFolderTree: false }),
        getCachedTreeByParent: () => null,
        setLoading: (v, scope) => navDirLog.push([v, scope]),
        syncNavButtons: () => { },
    };
    const navP = navMod57.navigateTo(navPrefCtrl, 'sub', 'local', false, {}, 1, false);
    navPrefCtrl.navToken = 2; // Trash bumped navToken mid-wait
    navResolvePrefetch();
    await navP;
    assert.ok(navDirLog.some(([v, s]) => v === false && s === 'dir'), 'navigateTo prefetch-wait finally must clear dir loading when !abortController even if navToken changed');

    // 3. Stale fullscreen promise must NOT overwrite newer _pendingFullscreen = true (controller & nav module)
    let resolveFsMod;
    const fsCtrl = new BrowserController();
    fsCtrl.isDisconnected = false;
    fsCtrl.isFullscreen = false;
    fsCtrl._fsToken = 0;
    fsCtrl._pendingFullscreen = false;
    fsCtrl._navigationAsyncModule = null;
    fsCtrl._detachFullscreenListener = () => { };
    fsCtrl.ensureOverlayCssLoaded = () => { };
    fsCtrl.loadNavigationAsyncModule = () => new Promise((r) => { resolveFsMod = r; });
    const fsP1 = fsCtrl.toggleFullscreen();
    fsCtrl._fsToken = 99;
    fsCtrl._pendingFullscreen = true;
    resolveFsMod({ toggleFullscreen: async () => { } });
    await fsP1;
    assert.equal(fsCtrl._pendingFullscreen, true, 'Stale BrowserController.toggleFullscreen promise must not reset newer _pendingFullscreen');

    let resolveFsCss;
    const navFsCtrl = {
        isDisconnected: false,
        isFullscreen: false,
        _fsToken: 5,
        _pendingFullscreen: false,
        element: createFakeEl('div'),
        syncFullscreenButton: () => { },
        _detachFullscreenListener: () => { },
        ensureOverlayCssLoaded: () => new Promise((r) => { resolveFsCss = r; }),
    };
    const prevWin57 = globalThis.window;
    const prevDoc57 = globalThis.document;
    globalThis.window = { __liveuxFmOverlayCssLoaded: false, __liveuxFmOverlayCssPromise: null };
    globalThis.document = { body: { style: { overflow: '' } } };
    try {
        const fsNavP = navMod57.toggleFullscreen(navFsCtrl);
        navFsCtrl._fsToken = 100;
        navFsCtrl._pendingFullscreen = true;
        resolveFsCss();
        await fsNavP;
        assert.equal(navFsCtrl._pendingFullscreen, true, 'Stale navigation_async_module.toggleFullscreen promise must not reset newer _pendingFullscreen');
    } finally {
        globalThis.window = prevWin57;
        globalThis.document = prevDoc57;
    }

    // 4. navMod.fetchServerPage initializes dirRequestToken cleanly instead of producing NaN
    const pageNanCtrl = {
        isDisconnected: false,
        trashMode: false,
        listUrlValue: '/list',
        profileValue: 'default',
        volumeValue: 'local',
        pathValue: '',
        dirEtags: new Map(),
        abortController: null,
        cancelSearchTimers: () => { },
        setLoading: () => { },
        syncListPaginationUi: () => { },
        handleErrorResponse: async () => { },
        showStatus: () => { },
        t: (k) => k,
    };
    await navMod57.fetchServerPage(pageNanCtrl, 1, false).catch(() => { });
    assert.equal(pageNanCtrl.dirRequestToken, 1, 'fetchServerPage must initialize undefined dirRequestToken to 1, never NaN');

    // 5. onDialogOpened non-trash server-paginated failed fetchServerPage aborts cleanly if _dialogOpenToken changed mid-flight
    let resolveServer5;
    let clientView5 = 0;
    const staleOpenCtrl = {
        _dialogOpenToken: 1,
        isDisconnected: false,
        trashMode: false,
        _trashToggleToken: 0,
        _filterActionToken: 0,
        navToken: 1,
        _pendingTrashEnter: false,
        multipleValue: false,
        modeValue: 'picker',
        localeValue: 'en',
        typeFilterValue: 'all',
        initialTypeFilter: 'all',
        rawSearchQuery: 'foo',
        searchQuery: 'foo',
        volumeValue: 'local',
        initialVolume: 'local',
        defaultVolume: 'local',
        pathValue: '',
        initialPath: '',
        sortByValue: 'name',
        sortDirValue: 'asc',
        perPageValue: 24,
        pageValue: 1,
        rememberLastDirValue: false,
        hasRecursiveSearchBtnTarget: false,
        hasSearchInputTarget: false,
        cancelSearchTimers: () => { },
        cancelRecursiveSearch: () => { },
        syncTrashUi: () => { },
        syncSelectionUi: () => { },
        syncLocaleAttributes: () => { },
        syncSortDirButton: () => { },
        isServerPaginatedDirectory: () => true,
        fetchServerPage: () => new Promise((r) => { resolveServer5 = r; }),
        applyClientView: () => { clientView5 += 1; },
    };
    const openP5 = navMod57.onDialogOpened(staleOpenCtrl, { detail: {} }, 1);
    staleOpenCtrl._dialogOpenToken = 2; // closed/reopened while fetchServerPage in flight
    resolveServer5(false);
    await openP5;
    assert.equal(clientView5, 0, 'onDialogOpened non-trash error fallback must bail if _dialogOpenToken changed mid-flight');
});

test('40. Sweep-58 regressions: concurrent prefetch-wait dirRequestToken ownership, stale fetchServerPage spinner preservation, _callFilterNav/inspector cancelling _pendingTrashEnter, and restoreLastVisitedLocation _pendingTrashEnter guard', async () => {
    const [navMod58, inspMod58, BrowserController] = await Promise.all([
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href),
        loadStimulusController('controllers/browser_controller.js'),
    ]);

    // 1. Concurrent prefetch-wait navigateTo(A) and navigateTo(B): A settling first must NOT clear dir spinner owned by B
    let resPrefA;
    let resPrefB;
    const loadingStates1 = [];
    const concurrentCtrl = {
        isDisconnected: false,
        navToken: 0,
        dirRequestToken: 0,
        trashMode: false,
        volumeValue: 'local',
        pathValue: '',
        history: ['local::'],
        historyIndex: 0,
        cacheKey: (v, p) => `${v}::${p}`,
        dirCache: new Map(),
        _prefetchInFlight: new Map([
            ['local::a', new Promise((r) => { resPrefA = r; })],
            ['local::b', new Promise((r) => { resPrefB = r; })],
        ]),
        expandedFolders: new Set(),
        hasVolumeSelectTarget: false,
        abortController: null,
        syncTrashButton: () => { },
        syncTrashToolbarState: () => { },
        getCapabilities: () => ({ showFolderTree: false }),
        getCachedTreeByParent: () => null,
        setLoading: (v, scope) => loadingStates1.push([v, scope]),
        syncNavButtons: () => { },
        fetchDirectory: async () => null,
    };

    const navA = navMod58.navigateTo(concurrentCtrl, 'a', 'local', false, {}, 1, false);
    concurrentCtrl.navToken = 2;
    const navB = navMod58.navigateTo(concurrentCtrl, 'b', 'local', false, {}, 2, false);
    assert.equal(concurrentCtrl.dirRequestToken, 2);

    resPrefA();
    await navA;
    assert.equal(loadingStates1.some(([v, s]) => v === false && s === 'dir'), false, 'Superseded prefetch-wait navigateTo(A) must not clear dir spinner owned by navigateTo(B)');

    resPrefB();
    await navB;
    assert.equal(loadingStates1.some(([v, s]) => v === false && s === 'dir'), true, 'Current owner navigateTo(B) must clear dir spinner when prefetch settles');

    // 2. Stale fetchServerPage() resuming while newer navigateTo() awaits prefetch must NOT call setLoading(false, 'dir')
    let resolveLazyPage;
    const stalePageLoading = [];
    const stalePageCtrl = new BrowserController();
    stalePageCtrl.isDisconnected = false;
    stalePageCtrl.trashMode = false;
    stalePageCtrl.listUrlValue = '/list';
    stalePageCtrl.dirRequestToken = 0;
    stalePageCtrl.abortController = null;
    stalePageCtrl._navigationAsyncModule = null;
    stalePageCtrl._tryLoad = () => new Promise((r) => { resolveLazyPage = r; });
    stalePageCtrl.cancelSearchTimers = () => { };
    stalePageCtrl.setLoading = (v, s) => stalePageLoading.push([v, s]);

    const pagePromise = stalePageCtrl.fetchServerPage(2);
    // Simulate concurrent navigateTo bumping dirRequestToken for its prefetch-wait while abortController remains null
    stalePageCtrl.dirRequestToken += 1;
    resolveLazyPage({ fetchServerPage: async () => true });
    assert.equal(await pagePromise, null);
    assert.equal(stalePageLoading.some(([v, s]) => v === false && s === 'dir'), false, 'Stale fetchServerPage must not clear dir spinner held by another prefetch-wait');

    // 3. _callFilterNav & inspector tag click cancel _pendingTrashEnter, bump _trashToggleToken, and abort trashAbortController
    let trashAborted3 = false;
    const filterCtrl3 = new BrowserController();
    filterCtrl3.isDisconnected = false;
    filterCtrl3._filterActionToken = 0;
    filterCtrl3._trashToggleToken = 5;
    filterCtrl3._pendingTrashEnter = true;
    filterCtrl3.navToken = 1;
    filterCtrl3.trashMode = false;
    filterCtrl3.trashAbortController = { abort: () => { trashAborted3 = true; } };
    filterCtrl3.setLoading = () => { };
    filterCtrl3.loadNavigationAsyncModule = async () => ({ setTypeFilter: async () => 'applied' });
    const fRes = await filterCtrl3._callFilterNav('setTypeFilter', () => ['image']);
    assert.equal(fRes, 'applied');
    assert.equal(filterCtrl3._pendingTrashEnter, false);
    assert.equal(filterCtrl3._trashToggleToken, 6);
    assert.equal(trashAborted3, true);

    let inspAborted = false;
    let inspApplied = 0;
    let tagClickHandler = null;
    const inspEl = createFakeEl('aside');
    inspEl.closest = () => null;
    inspEl.querySelector = () => null;
    inspEl.contains = () => true;
    inspEl.addEventListener = (evt, fn) => {
        if (evt === 'click') {
            tagClickHandler = fn;
        }
    };
    const tagBtn = createFakeEl('button');
    tagBtn.dataset.inspFilterTag = 'hero';
    tagBtn.hasAttribute = (attr) => attr === 'data-insp-filter-tag';
    const inspCtrl3 = {
        isDisconnected: false,
        trashMode: false,
        _pendingTrashEnter: true,
        _trashToggleToken: 2,
        _filterActionToken: 0,
        trashAbortController: { abort: () => { inspAborted = true; } },
        _cancelPendingTrashEnter() {
            this._pendingTrashEnter = false;
            this._trashToggleToken += 1;
            this.trashAbortController?.abort();
            this.trashAbortController = null;
        },
        getCapabilities: () => ({ showSearch: true }),
        selectedMap: new Map([['a.jpg', { path: 'a.jpg', name: 'a.jpg', kind: 'file', lastModified: 0 }]]),
        dirCache: new Map([['local::', [{ path: 'a.jpg', name: 'a.jpg', kind: 'file', lastModified: 0 }]]]),
        volumeValue: 'local',
        pathValue: '',
        inspectorModeValue: 'always',
        cacheKey: (v, p) => `${v}::${p}`,
        cancelSearchTimers: () => { },
        cancelRecursiveSearch: () => { },
        foldSearch: (s) => s,
        formatDateTime: () => 'now',
        renderFolderSvg: () => '',
        formatNumber: (n) => String(n),
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        t: (k) => k,
        hasSearchInputTarget: false,
        isRecursiveQueryReady: () => false,
        isServerPaginatedDirectory: () => false,
        applyClientView: () => { inspApplied += 1; },
        inspectorTarget: inspEl,
        hasInspectorTarget: true,
    };
    inspEl.innerHTML = '';
    inspMod58.renderInspectorPanel(inspCtrl3, ['docs'], { path: 'docs', name: 'docs', kind: 'folder', lastModified: 0 });
    assert.ok(tagClickHandler, 'inspector click handler should be bound');
    await tagClickHandler({
        target: { closest: (sel) => (sel.includes('data-insp-') ? tagBtn : null) },
        preventDefault() { },
    });
    assert.equal(inspCtrl3._pendingTrashEnter, false);
    assert.equal(inspCtrl3._trashToggleToken, 3);
    assert.equal(inspAborted, true);
    assert.equal(inspApplied, 1);

    // 4. restoreLastVisitedLocation respects _pendingTrashEnter in both BrowserController and navigation_async_module
    let resolveRestoreMod;
    let restoreNavCalls = 0;
    const restoreCtrl = new BrowserController();
    restoreCtrl.isDisconnected = false;
    restoreCtrl.trashMode = false;
    restoreCtrl._pendingTrashEnter = false;
    restoreCtrl.navToken = 1;
    restoreCtrl.loadNavigationAsyncModule = () => new Promise((r) => { resolveRestoreMod = r; });
    restoreCtrl.navigateTo = async () => { restoreNavCalls += 1; };
    restoreCtrl.applyClientView = () => { restoreNavCalls += 1; };
    const restoreP = restoreCtrl.restoreLastVisitedLocation(true);
    restoreCtrl._pendingTrashEnter = true;
    resolveRestoreMod({ restoreLastVisitedLocation: async () => { restoreNavCalls += 1; } });
    await restoreP;
    assert.equal(restoreNavCalls, 0, 'BrowserController.restoreLastVisitedLocation must bail when _pendingTrashEnter became true');

    let modClientFallback = 0;
    await navMod58.restoreLastVisitedLocation({
        isDisconnected: false,
        trashMode: false,
        _pendingTrashEnter: true,
        dirCache: new Map([['local::', []]]),
        cacheKey: (v, p) => `${v}::${p}`,
        volumeValue: 'local',
        pathValue: '',
        probeSavedLocation: () => ({ hasRestorable: false }),
        applyClientView: () => { modClientFallback += 1; },
    }, true);
    assert.equal(modClientFallback, 0, 'navigation_async_module.restoreLastVisitedLocation renderFallbackRoot must bail when _pendingTrashEnter is true');
});

test('41. Sweep-59 regressions: onDialogClosed aborts nav/tree, prevents post-close prefetch-wait fetchDirectory & restores navRollbackBase; cold/warm toggleFullscreen _nativeFsToken guards stale rejection/resolution', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod59 = await import('../../assets/js/navigation_async_module.js');

    // 1. onDialogClosed aborts in-flight prefetch-wait navigateTo BEFORE it can fire a new fetchDirectory(), and restores navRollbackBase
    let fetchDirCalls = 0;
    let navAborted = false;
    let treeAborted = false;
    let navLoadedResult = 'pending';
    let resolvePrefetch;
    const prefetchP = new Promise((r) => { resolvePrefetch = r; });

    const dlgCtrl = new BrowserController();
    dlgCtrl.isDisconnected = false;
    dlgCtrl.showTreeValue = false;
    dlgCtrl.volumeValue = 'local';
    dlgCtrl.volumeLabelValue = 'Local';
    dlgCtrl.pathValue = '';
    dlgCtrl.trashMode = false;
    dlgCtrl.history = [{ volume: 'local', path: '' }];
    dlgCtrl.historyIndex = 0;
    dlgCtrl.navToken = 1;
    dlgCtrl.dirRequestToken = 1;
    dlgCtrl.dirCache = new Map();
    dlgCtrl.selectedMap = new Map();
    dlgCtrl._loadingScopes = new Set(['dir']);
    dlgCtrl._prefetchInFlight = new Map([['local::reports', prefetchP]]);
    dlgCtrl._prefetchControllers = new Map([['local::reports', { abort: () => { resolvePrefetch(false); } }]]);
    dlgCtrl.abortController = { abort: () => { navAborted = true; } };
    dlgCtrl.treeAbortController = { abort: () => { treeAborted = true; } };
    dlgCtrl.getCapabilities = () => ({ showFolderTree: false });
    dlgCtrl.cacheKey = (v, p) => `${v}::${p}`;
    dlgCtrl.syncTrashButton = () => { };
    dlgCtrl.syncTrashToolbarState = () => { };
    dlgCtrl.syncNavButtons = () => { };
    dlgCtrl.renderBreadcrumbs = () => { };
    dlgCtrl.buildBreadcrumbs = (p) => (p ? [p] : []);
    dlgCtrl.renderSidebarTree = () => { };
    dlgCtrl.clearSelection = () => { };
    dlgCtrl.persistLastLocation = () => { };
    dlgCtrl.fetchDirectory = async () => { fetchDirCalls += 1; return true; };

    const navP = navMod59.navigateTo(dlgCtrl, 'reports', 'local', false, {}, 1, false).then((r) => {
        navLoadedResult = r;
    });
    assert.equal(dlgCtrl.pathValue, 'reports');
    assert.ok(dlgCtrl.navRollbackBase);

    dlgCtrl.onDialogClosed();
    await navP;

    assert.equal(navAborted, true);
    assert.equal(treeAborted, true);
    assert.equal(fetchDirCalls, 0, 'onDialogClosed during prefetch-wait must bump navToken and prevent post-close fetchDirectory');
    assert.equal(navLoadedResult, null);
    assert.equal(dlgCtrl.pathValue, '', 'onDialogClosed must roll back uncommitted navRollbackBase.path');
    assert.equal(dlgCtrl.navRollbackBase, null);
    assert.equal(dlgCtrl._loadingScopes.has('dir'), false, 'onDialogClosed must clear dir loading scope');

    // 2. Cold & warm toggleFullscreen _nativeFsToken prevents stale requestFullscreen() rejection from clobbering newer session
    const prevDoc = globalThis.document;
    const prevGetComputedStyle = globalThis.getComputedStyle;
    const prevWindow = globalThis.window;
    const fsListeners = new Set();
    try {
        let rejectP1;
        let resolveP2;
        let callNum = 0;
        const parentEl = { parentElement: null };
        const rootEl = createFakeEl('div');
        rootEl.parentElement = parentEl;
        rootEl.requestFullscreen = () => {
            callNum += 1;
            if (callNum === 1) {
                return new Promise((_, rej) => { rejectP1 = rej; });
            }
            return new Promise((res) => { resolveP2 = res; });
        };

        const fakeCs = () => ({ transform: 'translateZ(0)', filter: 'none', perspective: 'none', backdropFilter: 'none', contain: 'none' });
        globalThis.getComputedStyle = fakeCs;
        globalThis.document = {
            documentElement: {},
            body: createFakeEl('body'),
            fullscreenElement: null,
            addEventListener: (ev, fn) => { if (ev === 'fullscreenchange') fsListeners.add(fn); },
            removeEventListener: (ev, fn) => { if (ev === 'fullscreenchange') fsListeners.delete(fn); },
            exitFullscreen: () => Promise.resolve(),
        };
        globalThis.window = { __liveuxFmOverlayCssLoaded: true, __liveuxFmOverlayCssPromise: null, getComputedStyle: fakeCs };

        const fsCtrl = new BrowserController();
        fsCtrl.element = rootEl;
        fsCtrl.isDisconnected = false;
        fsCtrl._navigationAsyncModule = navMod59;
        fsCtrl.ensureOverlayCssLoaded = () => null;
        fsCtrl.syncFullscreenButton = () => { };
        fsCtrl.t = (k) => k;

        // Warm path: Click 1 enters (starts P1) -> Click 2 cancels -> Click 3 re-enters (starts P2) -> P1 rejects late
        fsCtrl.toggleFullscreen();
        assert.equal(fsCtrl.usingNativeFullscreen, true);
        assert.equal(fsListeners.size, 1);

        fsCtrl.toggleFullscreen();
        assert.equal(fsCtrl.usingNativeFullscreen, false);

        fsCtrl.toggleFullscreen();
        assert.equal(fsCtrl.usingNativeFullscreen, true);
        assert.equal(fsListeners.size, 1);

        rejectP1(new Error('stale rejection'));
        await Promise.resolve();
        await Promise.resolve();

        assert.equal(fsCtrl.usingNativeFullscreen, true, 'Stale P1 rejection must not clobber newer usingNativeFullscreen=true');
        assert.equal(fsListeners.size, 1, 'Stale P1 rejection must not detach newer fullscreenchange listener');
        resolveP2();

        // Cold -> warm single-click handoff still cleans up on single rejection (regression check for separate _nativeFsToken)
        let rejectCold;
        let resolveWarmMod;
        const coldEl = createFakeEl('div');
        coldEl.parentElement = parentEl;
        coldEl.requestFullscreen = () => new Promise((_, rej) => { rejectCold = rej; });
        const coldCtrl = new BrowserController();
        coldCtrl.element = coldEl;
        coldCtrl.isDisconnected = false;
        coldCtrl._navigationAsyncModule = null;
        coldCtrl.ensureOverlayCssLoaded = () => null;
        coldCtrl.loadNavigationAsyncModule = () => new Promise((r) => { resolveWarmMod = r; });
        coldCtrl.syncFullscreenButton = () => { };
        coldCtrl.t = (k) => k;

        const coldP = coldCtrl.toggleFullscreen();
        resolveWarmMod(navMod59);
        await coldP;
        assert.equal(coldCtrl.usingNativeFullscreen, true);
        rejectCold(new Error('denied'));
        await Promise.resolve();
        await Promise.resolve();
        assert.equal(coldCtrl.usingNativeFullscreen, false, 'Single-click cold->warm handoff rejection must clean up usingNativeFullscreen');
    } finally {
        globalThis.document = prevDoc;
        globalThis.getComputedStyle = prevGetComputedStyle;
        globalThis.window = prevWindow;
    }
});

test('42. Sweep-60 regressions: enterTrashMode/toggleTrash restore navRollbackBase & cancel search timers, completeFetchDirectory clears dangling navRollbackBase, in-flight sort/filter preserves grid & rollback re-renders, and navigateTo volumeChanged checks committed prevVolume', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod60 = await import('../../assets/js/navigation_async_module.js');
    const trashMod60 = await import('../../assets/js/trash_module.js');

    // 1. enterTrashMode restores navRollbackBase, aborts treeAbortController, cancels searchTimers/recursiveSearch & discards wrong-volume cold prefetch
    let abortCalled = 0;
    let treeAbortCalled = 0;
    let cancelTimersCalled = 0;
    let cancelRecCalled = 0;
    let stalePrefetchAborted = 0;
    let fetchTrashUrl = '';
    const prevFetch = globalThis.fetch;
    try {
        globalThis.fetch = async (url) => {
            fetchTrashUrl = String(url);
            return {
                ok: true,
                status: 200,
                json: async () => ({ ok: true, entries: [], total: 0 }),
            };
        };

        const trashCtrl = new BrowserController();
        trashCtrl.isDisconnected = false;
        trashCtrl.volumeValue = 'v2';
        trashCtrl.volumeLabelValue = 'V2';
        trashCtrl.pathValue = 'dirB';
        trashCtrl.history = [{ volume: 'v1', path: 'dirA' }, { volume: 'v2', path: 'dirB' }];
        trashCtrl.historyIndex = 1;
        trashCtrl.navRollbackBase = {
            volume: 'v1',
            volumeLabel: 'V1',
            path: 'dirA',
            trashMode: false,
            history: [{ volume: 'v1', path: 'dirA' }],
            historyIndex: 0,
        };
        trashCtrl.volumeSelectTarget = createFakeEl('select');
        trashCtrl.volumeSelectTarget.value = 'v2';
        trashCtrl.hasVolumeSelectTarget = true;
        trashCtrl.abortController = { abort: () => { abortCalled += 1; } };
        trashCtrl.treeAbortController = { abort: () => { treeAbortCalled += 1; } };
        trashCtrl.trashUrlValue = '/api/trash';
        trashCtrl.profileValue = 'default';
        trashCtrl.localeValue = 'en';
        trashCtrl._loadingScopes = new Set(['dir']);
        trashCtrl.selectedMap = new Map();
        trashCtrl.treeCache = new Map();
        trashCtrl.cancelSearchTimers = () => { cancelTimersCalled += 1; };
        trashCtrl.cancelRecursiveSearch = () => { cancelRecCalled += 1; };
        trashCtrl.syncTrashUi = () => { };
        trashCtrl.syncNavButtons = () => { };
        trashCtrl.getCapabilities = () => ({ showTrash: true });
        trashCtrl.clearSelection = () => { };

        await trashMod60.enterTrashMode(trashCtrl, {
            volume: 'v2',
            controller: { abort: () => { stalePrefetchAborted += 1; } },
            promise: Promise.resolve({ ok: true }),
        });

        assert.equal(abortCalled, 1);
        assert.equal(treeAbortCalled, 1);
        assert.equal(cancelTimersCalled, 1);
        assert.equal(cancelRecCalled, 1);
        assert.equal(stalePrefetchAborted, 1, 'enterTrashMode must abort wrong-volume cold prefetch');
        assert.equal(trashCtrl.volumeValue, 'v1', 'enterTrashMode must restore committed rollback volume');
        assert.equal(trashCtrl.pathValue, 'dirA', 'enterTrashMode must restore committed rollback path');
        assert.equal(trashCtrl.volumeSelectTarget.value, 'v1');
        assert.equal(trashCtrl.navRollbackBase, null);
        assert.ok(fetchTrashUrl.includes('volume=v1'), 'fetchTrash must request committed volume v1');
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 2. Cold-start toggleTrash prefetches navRollbackBase.volume instead of uncommitted volumeValue
    let togglePrefetchUrl = '';
    const prevFetch2 = globalThis.fetch;
    let resolveTrashMod;
    try {
        globalThis.fetch = (url) => {
            togglePrefetchUrl = String(url);
            return new Promise(() => { });
        };
        const tCtrl = new BrowserController();
        tCtrl.isDisconnected = false;
        tCtrl.trashMode = false;
        tCtrl.profileValue = 'default';
        tCtrl.volumeValue = 'v2';
        tCtrl.navRollbackBase = { volume: 'v1', volumeLabel: 'V1', path: 'dirA', trashMode: false, history: [], historyIndex: 0 };
        tCtrl.trashUrlValue = '/api/trash';
        tCtrl._getApiUrl = () => '/api/trash';
        tCtrl.loadTrashModule = () => new Promise((r) => { resolveTrashMod = r; });
        tCtrl.cancelRecursiveSearch = () => { };
        tCtrl.isMobileSidebarOpen = () => false;

        const p = tCtrl.toggleTrash();
        assert.ok(togglePrefetchUrl.includes('volume=v1'), 'Cold toggleTrash must prefetch committed navRollbackBase.volume');
        tCtrl._pendingTrashEnter = false;
        tCtrl._trashToggleToken += 1;
        resolveTrashMod(trashMod60);
        await p;
    } finally {
        globalThis.fetch = prevFetch2;
    }

    // 3. completeFetchDirectory clears dangling navRollbackBase on commit so onDialogClosed does not roll back committed navigation
    let applyCount = 0;
    const commitCtrl = new BrowserController();
    commitCtrl.isDisconnected = false;
    commitCtrl.trashMode = false;
    commitCtrl.volumeValue = 'local';
    commitCtrl.pathValue = 'dirB';
    commitCtrl.dirRequestToken = 5;
    commitCtrl.navRollbackBase = { volume: 'local', volumeLabel: 'Local', path: 'dirA', trashMode: false, history: [{ volume: 'local', path: 'dirA' }], historyIndex: 0 };
    commitCtrl._commitDirectoryData = (data) => ({
        resolvedVol: 'local',
        resolvedPath: 'dirB',
        pageNum: 1,
        includedTree: false,
    });
    commitCtrl.persistLastLocation = () => { };
    commitCtrl.renderBreadcrumbs = () => { };
    commitCtrl.buildBreadcrumbs = (p) => [p];
    commitCtrl.updatePerfBadge = () => { };
    commitCtrl.applyClientView = () => { applyCount += 1; };
    commitCtrl.dirCache = new Map();
    commitCtrl.setLoading = () => { };

    const okCommit = await navMod60.completeFetchDirectory(
        commitCtrl,
        Promise.resolve({ ok: true, status: 200, json: async () => ({ ok: true, items: [] }) }),
        null,
        { volume: 'local', path: 'dirB', silent: true, expectedCacheKey: 'local::dirB', requestToken: 5, sortBy: 'name', sortDir: 'asc', perPage: 24 },
    );
    assert.equal(okCommit, true);
    assert.equal(commitCtrl.navRollbackBase, null, 'completeFetchDirectory must clear dangling navRollbackBase on commit');
    commitCtrl.onDialogClosed();
    assert.equal(commitCtrl.pathValue, 'dirB', 'onDialogClosed after commit must stay on dirB');

    // 4. In-flight sort/typeFilter skips applyClientView while navRollbackBase is set, and failed navigateTo rollback re-renders committed view
    let rollbackApplyCalls = 0;
    const sortCtrl = new BrowserController();
    sortCtrl.isDisconnected = false;
    sortCtrl.trashMode = false;
    sortCtrl.volumeValue = 'local';
    sortCtrl.volumeLabelValue = 'Local';
    sortCtrl.pathValue = 'dirA';
    sortCtrl.history = [{ volume: 'local', path: 'dirA' }];
    sortCtrl.historyIndex = 0;
    sortCtrl.navToken = 1;
    sortCtrl.dirCache = new Map([['local::dirA', [{ path: 'dirA/file.txt', name: 'file.txt', kind: 'file' }]]]);
    sortCtrl.selectedMap = new Map();
    sortCtrl._prefetchInFlight = new Map();
    sortCtrl.getCapabilities = () => ({ showFolderTree: false, showSort: true });
    sortCtrl.cacheKey = (v, p) => `${v}::${p}`;
    sortCtrl.syncTrashButton = () => { };
    sortCtrl.syncTrashToolbarState = () => { };
    sortCtrl.syncNavButtons = () => { };
    sortCtrl.syncSortDirButton = () => { };
    sortCtrl.renderBreadcrumbs = () => { };
    sortCtrl.buildBreadcrumbs = (p) => [p];
    sortCtrl.renderSidebarTree = () => { };
    sortCtrl.isServerPaginatedDirectory = () => false;
    sortCtrl.applyClientView = () => { rollbackApplyCalls += 1; };

    let triggerFailDir;
    sortCtrl.fetchDirectory = () => new Promise((res) => { triggerFailDir = res; });

    const failNavP = navMod60.navigateTo(sortCtrl, 'dirB', 'local', false, {}, 1, false);
    assert.ok(sortCtrl.navRollbackBase);

    sortCtrl.toggleSortDir();
    await navMod60.setTypeFilter(sortCtrl, 'images');
    assert.equal(rollbackApplyCalls, 0, 'Sort/filter actions while navRollbackBase is active must not wipe contentArea to empty');

    triggerFailDir(false);
    const failRes = await failNavP;
    assert.equal(failRes, false);
    assert.equal(sortCtrl.pathValue, 'dirA');
    assert.equal(rollbackApplyCalls, 1, 'navigateTo rollback must re-render committed dirA view with updated sort/filter');

    // 5. navigateTo computes volumeChanged against prevVolume when ctrl.volumeValue is already uncommitted targetVolume
    let fullTreeCalls = 0;
    const volCtrl = new BrowserController();
    volCtrl.isDisconnected = false;
    volCtrl.showTreeValue = true;
    volCtrl._sidebarTreeRendered = true;
    volCtrl.trashMode = false;
    volCtrl.volumeValue = 'v2';
    volCtrl.volumeLabelValue = 'V2';
    volCtrl.pathValue = '';
    volCtrl.history = [{ volume: 'v1', path: '' }];
    volCtrl.historyIndex = 0;
    volCtrl.navRollbackBase = { volume: 'v1', volumeLabel: 'V1', path: '', trashMode: false, history: [{ volume: 'v1', path: '' }], historyIndex: 0 };
    volCtrl.navToken = 2;
    volCtrl.dirCache = new Map([['v2::sub', []]]);
    volCtrl.treeCache = new Map([['v2', []]]);
    volCtrl.expandedFolders = new Set();
    volCtrl.selectedMap = new Map();
    volCtrl.getCapabilities = () => ({ showFolderTree: true });
    volCtrl.cacheKey = (v, p) => `${v}::${p}`;
    volCtrl.syncTrashButton = () => { };
    volCtrl.syncTrashToolbarState = () => { };
    volCtrl.syncNavButtons = () => { };
    volCtrl.renderBreadcrumbs = () => { };
    volCtrl.buildBreadcrumbs = (p) => [p];
    volCtrl.persistLastLocation = () => { };
    volCtrl.applyClientView = () => { };
    volCtrl.renderSidebarTree = () => { fullTreeCalls += 1; };
    volCtrl.syncActiveTreeNode = () => { throw new Error('Should not fast-sync sidebar tree across uncommitted volume change'); };

    await navMod60.navigateTo(volCtrl, 'sub', 'v2', false, {}, 2, false);
    assert.ok(fullTreeCalls >= 1, 'navigateTo must call renderSidebarTree() when prevVolume !== targetVolume');
});

test('43. Sweep-61 regressions: completeFetchDirectory filter/search drift, pageValue preservation on navRollbackBase, trash rollback tree render & navRollbackBase UI guards', async () => {
    const [
        BrowserController,
        navMod61,
        trashMod61,
        ctxMod61,
        crudMod61,
    ] = await Promise.all([
        loadStimulusController('controllers/browser_controller.js'),
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href),
    ]);

    // 1. completeFetchDirectory triggers fetchServerPage(1) when typeFilterValue or searchQuery drifts from serverPaginated filterApplied response
    const mkCompleteCtrl = () => {
        const ctrl = new BrowserController();
        ctrl.isDisconnected = false;
        ctrl.trashMode = false;
        ctrl.volumeValue = 'local';
        ctrl.volumeLabelValue = 'Local';
        ctrl.pathValue = 'big';
        ctrl.pageValue = 1;
        ctrl.perPageValue = 24;
        ctrl.sortByValue = 'name';
        ctrl.sortDirValue = 'asc';
        ctrl.typeFilterValue = 'image';
        ctrl.rawSearchQuery = 'cat';
        ctrl.searchQuery = 'cat';
        ctrl.dirRequestToken = 10;
        ctrl.dirCache = new Map();
        ctrl.dirMeta = new Map();
        ctrl.dirEtags = new Map();
        ctrl.treeCache = new Map();
        ctrl.cacheKey = (v, p) => `${v}::${p}`;
        ctrl.persistLastLocation = () => { };
        ctrl.renderBreadcrumbs = () => { };
        ctrl.buildBreadcrumbs = (p) => [p];
        ctrl.updatePerfBadge = () => { };
        ctrl.setLoading = () => { };
        ctrl.expandCompactItems = (items) => items;
        ctrl.setDirCache = (k, items) => ctrl.dirCache.set(k, items);
        ctrl.getCapabilities = () => ({ foldersFirst: true });
        return ctrl;
    };

    const ctrlClearDrift = mkCompleteCtrl();
    let driftServerPageCalls = [];
    let driftApplyCalls = 0;
    ctrlClearDrift.fetchServerPage = async (p) => { driftServerPageCalls.push(p); return true; };
    ctrlClearDrift.applyClientView = () => { driftApplyCalls += 1; };
    // Simulate user clicking Clear Filters in flight after image+cat request left
    ctrlClearDrift.typeFilterValue = 'all';
    ctrlClearDrift.rawSearchQuery = '';
    ctrlClearDrift.searchQuery = '';
    await navMod61.completeFetchDirectory(
        ctrlClearDrift,
        Promise.resolve({
            status: 200,
            ok: true,
            headers: new Map(),
            json: async () => ({
                ok: true,
                volume: 'local',
                path: 'big',
                serverPaginated: true,
                filterApplied: true,
                total: 2,
                page: 1,
                perPage: 24,
                totalPages: 1,
                items: [{ path: 'big/cat.jpg', name: 'cat.jpg', kind: 'file' }],
            }),
        }),
        new AbortController(),
        {
            volume: 'local',
            path: 'big',
            expectedCacheKey: 'local::big',
            activeType: 'image',
            activeSearch: 'cat',
            sortBy: 'name',
            sortDir: 'asc',
            perPage: 24,
            requestToken: 10,
        },
    );
    assert.deepEqual(driftServerPageCalls, [1], 'Clearing filter in flight must trigger fetchServerPage(1) when filterApplied=true response returns');
    assert.equal(driftApplyCalls, 0);

    const ctrlChangeDrift = mkCompleteCtrl();
    driftServerPageCalls = [];
    ctrlChangeDrift.fetchServerPage = async (p) => { driftServerPageCalls.push(p); return true; };
    ctrlChangeDrift.applyClientView = () => { };
    // Simulate user changing typeFilter to video while image request was in flight
    ctrlChangeDrift.typeFilterValue = 'video';
    await navMod61.completeFetchDirectory(
        ctrlChangeDrift,
        Promise.resolve({
            status: 200,
            ok: true,
            headers: new Map(),
            json: async () => ({
                ok: true,
                volume: 'local',
                path: 'big',
                serverPaginated: true,
                filterApplied: true,
                total: 2,
                page: 1,
                perPage: 24,
                totalPages: 1,
                items: [{ path: 'big/cat.jpg', name: 'cat.jpg', kind: 'file' }],
            }),
        }),
        new AbortController(),
        {
            volume: 'local',
            path: 'big',
            expectedCacheKey: 'local::big',
            activeType: 'image',
            activeSearch: 'cat',
            sortBy: 'name',
            sortDir: 'asc',
            perPage: 24,
            requestToken: 10,
        },
    );
    assert.deepEqual(driftServerPageCalls, [1], 'Changing typeFilter in flight must trigger fetchServerPage(1) even when filterApplied=true');

    // 2. navRollbackBase saves & restores pageValue, pager guard prevents pageValue mutation, and server-paginated drift reconciles on nav failure (but NOT onDialogClosed)
    const pageCtrl = new BrowserController();
    pageCtrl.isDisconnected = false;
    pageCtrl.trashMode = false;
    pageCtrl.showTreeValue = false;
    pageCtrl.volumeValue = 'local';
    pageCtrl.volumeLabelValue = 'Local';
    pageCtrl.pathValue = 'big';
    pageCtrl.pageValue = 3;
    pageCtrl.totalPages = 5;
    pageCtrl.perPageValue = 24;
    pageCtrl.sortByValue = 'name';
    pageCtrl.sortDirValue = 'asc';
    pageCtrl.typeFilterValue = 'all';
    pageCtrl.rawSearchQuery = '';
    pageCtrl.searchQuery = '';
    pageCtrl.history = [{ volume: 'local', path: 'big' }];
    pageCtrl.historyIndex = 0;
    pageCtrl.navToken = 1;
    pageCtrl.dirCache = new Map([['local::big', []]]);
    pageCtrl.dirMeta = new Map([['local::big', {
        serverPaginated: true, page: 3, perPage: 24, sortBy: 'name', sortDir: 'asc', typeFilter: 'all', search: '',
    }]]);
    pageCtrl.treeCache = new Map();
    pageCtrl.expandedFolders = new Set();
    pageCtrl.selectedMap = new Map();
    pageCtrl.getCapabilities = () => ({ showFolderTree: false });
    pageCtrl.cacheKey = (v, p) => `${v}::${p}`;
    pageCtrl.syncTrashButton = () => { };
    pageCtrl.syncTrashToolbarState = () => { };
    pageCtrl.syncNavButtons = () => { };
    pageCtrl.renderBreadcrumbs = () => { };
    pageCtrl.buildBreadcrumbs = (p) => [p];
    pageCtrl.renderSidebarTree = () => { };
    let restoredServerPages = [];
    let restoredClientApplies = 0;
    pageCtrl.fetchServerPage = async (p) => { restoredServerPages.push(p); return true; };
    pageCtrl.applyClientView = () => { restoredClientApplies += 1; };

    const pagerEl = createFakeEl('div');
    const pagerListeners = {};
    pagerEl.addEventListener = (evt, fn) => { pagerListeners[evt] = fn; };
    const pageBtn1 = createFakeEl('button');
    pageBtn1.dataset.goPage = '1';
    pageBtn1.closest = (sel) => (sel === '[data-go-page]' ? pageBtn1 : null);
    pagerEl.contains = () => true;
    pageCtrl.hasPagerGroupTarget = true;
    pageCtrl.pagerGroupTarget = pagerEl;
    navMod61.renderMultiPagePager(pageCtrl, 3, 5);

    let resolveSubNav;
    pageCtrl.fetchDirectory = () => new Promise((r) => { resolveSubNav = r; });
    const navFailP = navMod61.navigateTo(pageCtrl, 'big/sub', 'local', false, {}, 1, false);
    assert.equal(pageCtrl.navRollbackBase.page, 3, 'navRollbackBase must capture pageValue=3');

    // Click Page 1 during navRollbackBase: must NOT mutate pageValue once nav settles (wait: navigateTo set pageValue=1 for sub, set pageCtrl.pageValue=2 transiently shouldn't trigger from pager)
    pageCtrl.pageValue = 4;
    pagerListeners.click?.({ target: pageBtn1 });
    assert.equal(pageCtrl.pageValue, 4, 'Pager click while navRollbackBase is active must not mutate pageValue or call fetchServerPage');
    assert.equal(restoredServerPages.length, 0);

    resolveSubNav(false);
    await navFailP;
    assert.equal(pageCtrl.pageValue, 3, 'Failed navigateTo rollback must restore pageValue=3');
    assert.equal(restoredClientApplies, 1, 'Rollback to un-drifted cached Page 3 renders immediately without refetch');
    assert.equal(restoredServerPages.length, 0);

    // Rollback with in-flight sort drift on serverPaginated source triggers fetchServerPage(1)
    let resolveSubNav2;
    pageCtrl.fetchDirectory = () => new Promise((r) => { resolveSubNav2 = r; });
    const navFailP2 = navMod61.navigateTo(pageCtrl, 'big/sub2', 'local', false, {}, 1, false);
    pageCtrl.sortByValue = 'size';
    resolveSubNav2(false);
    await navFailP2;
    assert.deepEqual(restoredServerPages, [1], 'Failed navigateTo rollback to server-paginated source with drifted sort must fetchServerPage(1)');

    // onDialogClosed restores pageValue silently without network calls
    let dialogFetchCalls = 0;
    pageCtrl.sortByValue = 'name';
    pageCtrl.pageValue = 1;
    pageCtrl.fetchServerPage = async () => { dialogFetchCalls += 1; return true; };
    pageCtrl.navRollbackBase = {
        volume: 'local', volumeLabel: 'Local', path: 'big', page: 3, trashMode: false, history: [{ volume: 'local', path: 'big' }], historyIndex: 0,
    };
    pageCtrl.hasSpinnerTarget = false;
    pageCtrl.hasSettingsPopoverTarget = false;
    pageCtrl.isMobileViewport = () => false;
    pageCtrl.clearSearchTimers = () => { };
    pageCtrl.cancelRecursiveSearch = () => { };
    pageCtrl.cancelInspectorImageProbe = () => { };
    pageCtrl.onDialogClosed();
    assert.equal(pageCtrl.pageValue, 3, 'onDialogClosed must restore pageValue from navRollbackBase');
    assert.equal(dialogFetchCalls, 0, 'onDialogClosed rollback must not initiate network fetches');

    // 3. enterTrashMode rolls back navRollbackBase, restores pageValue and re-renders sidebar tree
    let trashRollbackTreeCalls = 0;
    const trashRbCtrl = {
        isDisconnected: false,
        trashMode: false,
        volumeValue: 'volB',
        volumeLabelValue: 'Vol B',
        pathValue: 'other',
        pageValue: 1,
        history: [],
        historyIndex: -1,
        hasVolumeSelectTarget: false,
        hasPaginationBarTarget: false,
        selectedMap: new Map(),
        navRollbackBase: {
            volume: 'volA', volumeLabel: 'Vol A', path: 'docs', page: 3, trashMode: false, history: [{ volume: 'volA', path: 'docs' }], historyIndex: 0,
        },
        syncTrashUi: () => { },
        syncNavButtons: () => { },
        renderSidebarTree: () => { trashRollbackTreeCalls += 1; },
        setLoading: () => { },
        clearSelection: () => { },
        cancelSearchTimers: () => { },
        cancelRecursiveSearch: () => { },
        renderTrashView: () => { },
        trashUrlValue: '/api/trash',
        t: (k) => k,
        showStatus: () => { },
    };
    await trashMod61.enterTrashMode(trashRbCtrl, { volume: 'volA', promise: Promise.resolve({ ok: true, items: [], count: 0 }), controller: null });
    assert.equal(trashRbCtrl.volumeValue, 'volA');
    assert.equal(trashRbCtrl.pageValue, 3, 'enterTrashMode rollback must restore pageValue');
    assert.equal(trashRollbackTreeCalls, 1, 'enterTrashMode rollback must re-render sidebar tree for rolled-back volume');

    // 4. Context-menu sort/limit, recursive typeFilter/toggleRecursiveSearch/onSearchInput, setViewMode, setFolderStyle, toggleThumbnails respect navRollbackBase
    let leakedRenderCalls = 0;
    let leakedServerPageCalls = 0;
    let leakedRecursiveCalls = 0;
    const guardCtrl = new BrowserController();
    guardCtrl.isDisconnected = false;
    guardCtrl.trashMode = false;
    guardCtrl.navRollbackBase = { volume: 'local', volumeLabel: 'Local', path: 'a', page: 2, trashMode: false, history: [], historyIndex: 0 };
    guardCtrl.recursiveSearch = true;
    guardCtrl.rawSearchQuery = 'hello';
    guardCtrl.searchQuery = 'hello';
    guardCtrl.viewModeValue = 'grid';
    guardCtrl.isServerPaginatedDirectory = () => true;
    guardCtrl.isRecursiveQueryReady = () => true;
    guardCtrl.applyClientView = () => { leakedRenderCalls += 1; };
    guardCtrl.fetchServerPage = async () => { leakedServerPageCalls += 1; return true; };
    guardCtrl.fetchRecursiveSearch = async () => { leakedRecursiveCalls += 1; };
    guardCtrl.cancelRecursiveSearch = () => { };
    guardCtrl.hideContextMenu = () => { };
    guardCtrl.syncSortDirButton = () => { };
    guardCtrl.syncFolderStyleUi = () => { };
    guardCtrl.ensureOverlayCssLoaded = () => { };
    guardCtrl.cancelSearchTimers = () => { };
    guardCtrl.renderInspector = () => { };
    guardCtrl.hasInspectorTarget = false;
    guardCtrl.hasSortBySelectTarget = false;
    guardCtrl.hasPerPageSelectTarget = false;
    guardCtrl.hasTypeFiltersTarget = false;
    guardCtrl.hasRecursiveSearchBtnTarget = false;
    guardCtrl.hasViewButtonsTarget = false;

    const menuEl = createFakeEl('div');
    const menuListeners = {};
    menuEl.addEventListener = (evt, fn) => { menuListeners[evt] = fn; };
    menuEl.contains = () => true;
    menuEl.getBoundingClientRect = () => ({ width: 200, height: 200 });
    menuEl.querySelectorAll = () => [];
    menuEl.focus = () => { };
    guardCtrl.hasContextMenuTarget = true;
    guardCtrl.contextMenuTarget = menuEl;
    guardCtrl.renderedPaths = [];
    guardCtrl.getCapabilities = () => ({ showContextNav: false, showSort: true, showPerPageSelector: true });
    guardCtrl.perPageOptionsValue = [24, 48];
    guardCtrl.t = (k) => k;
    guardCtrl.escapeHtml = (s) => String(s);
    guardCtrl.escapeAttr = (s) => String(s);
    guardCtrl.formatNumber = (n) => String(n);
    guardCtrl.ctxIcon = () => '';
    guardCtrl.registerUiIconFallbacks = () => { };
    guardCtrl.canGoBack = () => false;
    guardCtrl.canGoForward = () => false;
    guardCtrl.canGoUp = () => false;
    guardCtrl.closeSettingsPopover = () => { };
    guardCtrl.isRtl = () => false;
    guardCtrl.positionAndOpenContextMenu = () => { };
    ctxMod61.showEmptyAreaContextMenu(guardCtrl, 10, 10);
    for (const [attr, val] of [['ctxSortBy', 'size'], ['ctxSortDir', 'desc'], ['ctxLimit', '48']]) {
        const b = createFakeEl('button');
        b.dataset[attr] = val;
        b.closest = (sel) => (sel.includes(attr === 'ctxSortBy' ? 'sort-by' : attr === 'ctxSortDir' ? 'sort-dir' : 'limit') ? b : null);
        menuListeners.click({ target: b, stopPropagation: () => { } });
    }
    await navMod61.setTypeFilter(guardCtrl, 'image');
    await navMod61.toggleRecursiveSearch(guardCtrl); // turns OFF while navRollbackBase
    await navMod61.toggleRecursiveSearch(guardCtrl); // turns ON while navRollbackBase
    await navMod61.onSearchInput(guardCtrl, 'world');
    await navMod61.onSearchInput(guardCtrl, '');
    guardCtrl.setViewMode({ currentTarget: { dataset: { view: 'list' } } });
    guardCtrl.viewModeValue = 'grid';
    crudMod61.setFolderStyle(guardCtrl, 'card');
    crudMod61.toggleThumbnails(guardCtrl, false);

    assert.equal(leakedRenderCalls, 0, 'Guarded controls must not call applyClientView while navRollbackBase is active');
    assert.equal(leakedServerPageCalls, 0, 'Guarded controls must not call fetchServerPage while navRollbackBase is active');
    assert.equal(leakedRecursiveCalls, 0, 'Guarded controls must not call fetchRecursiveSearch while navRollbackBase is active');
    if (guardCtrl.recursiveTimer) {
        clearTimeout(guardCtrl.recursiveTimer);
        guardCtrl.recursiveTimer = null;
    }
});

test('44. Sweep-62 regressions: onDialogOpened serverPaginated drift reconcile, exitTrash/wasTrash page reset on filter drift, inspector tag navRollbackBase guard, settings perf badge re-translation & HYDRATED_INITIAL_STATE perPage check', async () => {
    const [
        BrowserController,
        navMod62,
        trashMod62,
        inspMod62,
        crudMod62,
    ] = await Promise.all([
        loadStimulusController('controllers/browser_controller.js'),
        import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/crud_modals_module.js')).href),
    ]);

    // 1. onDialogOpened reconciles deferred serverPaginated sort/perPage drift after onDialogClosed rollback
    const reopenCtrl = new BrowserController();
    reopenCtrl.isDisconnected = false;
    reopenCtrl.trashMode = false;
    reopenCtrl.volumeValue = 'local';
    reopenCtrl.defaultVolume = 'local';
    reopenCtrl.volumeLabelValue = 'Local';
    reopenCtrl.initialPath = 'big';
    reopenCtrl.pathValue = 'big';
    reopenCtrl.pageValue = 1;
    reopenCtrl.perPageValue = 48; // changed while navRollbackBase was active before close
    reopenCtrl.sortByValue = 'size';
    reopenCtrl.sortDirValue = 'desc';
    reopenCtrl.typeFilterValue = 'all';
    reopenCtrl.rawSearchQuery = '';
    reopenCtrl.searchQuery = '';
    reopenCtrl.recursiveSearch = false;
    reopenCtrl.navToken = 1;
    reopenCtrl.dirCache = new Map([['local::big', []]]);
    reopenCtrl.dirMeta = new Map([['local::big', {
        serverPaginated: true, page: 1, perPage: 24, sortBy: 'name', sortDir: 'asc', typeFilter: 'all', search: '',
    }]]);
    reopenCtrl.treeCache = new Map([['local', []]]);
    reopenCtrl.expandedFolders = new Set();
    reopenCtrl.selectedMap = new Map();
    reopenCtrl.cacheKey = (v, p) => `${v}::${p}`;
    reopenCtrl.getCapabilities = () => ({ showFolderTree: false });
    reopenCtrl.isRecursiveQueryReady = () => false;
    reopenCtrl.syncTrashUi = () => { };
    reopenCtrl.syncTrashButton = () => { };
    reopenCtrl.syncTrashToolbarState = () => { };
    reopenCtrl.syncNavButtons = () => { };
    reopenCtrl.renderBreadcrumbs = () => { };
    reopenCtrl.buildBreadcrumbs = (p) => [p];
    reopenCtrl.renderSidebarTree = () => { };
    reopenCtrl.persistLastLocation = () => { };
    reopenCtrl.cancelSearchTimers = () => { };
    reopenCtrl.cancelRecursiveSearch = () => { };
    reopenCtrl.cancelInspectorImageProbe = () => { };
    reopenCtrl.hideContextMenu = () => { };
    reopenCtrl.closeSettingsPopover = () => { };
    reopenCtrl.hideDropOverlay = () => { };
    reopenCtrl.syncSelectionUi = () => { };
    reopenCtrl.syncLocaleAttributes = () => { };
    reopenCtrl.syncSortDirButton = () => { };
    reopenCtrl.rememberLastDirValue = false;
    reopenCtrl.applyClientView = () => { };
    let reopenFetchedPages = [];
    reopenCtrl.fetchServerPage = async (p) => { reopenFetchedPages.push(p); return true; };
    reopenCtrl._dialogOpenToken = 1;
    reopenCtrl.navRollbackBase = {
        volume: 'local', volumeLabel: 'Local', path: 'big', page: 1, trashMode: false, history: [{ volume: 'local', path: 'big' }], historyIndex: 0,
    };
    reopenCtrl.onDialogClosed(); // must restore cleanly with 0 network calls
    assert.deepEqual(reopenFetchedPages, []);
    await navMod62.onDialogOpened(reopenCtrl, { detail: {} }, 2);
    assert.deepEqual(reopenFetchedPages, [1], 'onDialogOpened must reconcile deferred serverPaginated sort/perPage drift left by onDialogClosed');

    // 2. exitTrashAndRestoreView & onDialogOpened(wasTrash) reset pageValue to 1 on sort/filter drift instead of reusing stale page=5
    const exitCtrl = new BrowserController();
    exitCtrl.isDisconnected = false;
    exitCtrl.trashMode = true;
    exitCtrl.volumeValue = 'local';
    exitCtrl.pathValue = 'big';
    exitCtrl.pageValue = 5;
    exitCtrl.perPageValue = 24;
    exitCtrl.sortByValue = 'size'; // drifted vs meta.sortBy='name'
    exitCtrl.sortDirValue = 'asc';
    exitCtrl.typeFilterValue = 'all';
    exitCtrl.rawSearchQuery = '';
    exitCtrl.searchQuery = '';
    exitCtrl.dirCache = new Map([['local::big', []]]);
    exitCtrl.dirMeta = new Map([['local::big', {
        serverPaginated: true, page: 5, perPage: 24, sortBy: 'name', sortDir: 'asc', typeFilter: 'all', search: '',
    }]]);
    exitCtrl.treeCache = new Map([['local', []]]);
    exitCtrl.cacheKey = (v, p) => `${v}::${p}`;
    exitCtrl.syncTrashUi = () => { };
    let exitFetchedPages = [];
    exitCtrl.fetchServerPage = async (p) => { exitFetchedPages.push(p); return true; };
    exitCtrl.applyClientView = () => { };
    await trashMod62.exitTrashAndRestoreView(exitCtrl);
    assert.deepEqual(exitFetchedPages, [1], 'exitTrashAndRestoreView must fetch page 1 on sort/filter drift instead of stale page 5');
    assert.equal(exitCtrl.pageValue, 1);

    const wasTrashCtrl = new BrowserController();
    wasTrashCtrl.isDisconnected = false;
    wasTrashCtrl.trashMode = true;
    wasTrashCtrl.volumeValue = 'local';
    wasTrashCtrl.defaultVolume = 'local';
    wasTrashCtrl.initialPath = 'big';
    wasTrashCtrl.pathValue = 'big';
    wasTrashCtrl.pageValue = 5;
    wasTrashCtrl.perPageValue = 48; // drifted vs meta.perPage=24
    wasTrashCtrl.sortByValue = 'name';
    wasTrashCtrl.sortDirValue = 'asc';
    wasTrashCtrl.typeFilterValue = 'all';
    wasTrashCtrl.rawSearchQuery = '';
    wasTrashCtrl.searchQuery = '';
    wasTrashCtrl.navToken = 1;
    wasTrashCtrl._dialogOpenToken = 5;
    wasTrashCtrl.dirCache = new Map([['local::big', []]]);
    wasTrashCtrl.dirMeta = new Map([['local::big', {
        serverPaginated: true, page: 5, perPage: 24, sortBy: 'name', sortDir: 'asc', typeFilter: 'all', search: '',
    }]]);
    wasTrashCtrl.treeCache = new Map([['local', []]]);
    wasTrashCtrl.selectedMap = new Map();
    wasTrashCtrl.cacheKey = (v, p) => `${v}::${p}`;
    wasTrashCtrl.syncTrashUi = () => { };
    wasTrashCtrl.hideContextMenu = () => { };
    wasTrashCtrl.closeSettingsPopover = () => { };
    wasTrashCtrl.hideDropOverlay = () => { };
    wasTrashCtrl.cancelSearchTimers = () => { };
    wasTrashCtrl.cancelRecursiveSearch = () => { };
    wasTrashCtrl.syncSelectionUi = () => { };
    wasTrashCtrl.syncLocaleAttributes = () => { };
    wasTrashCtrl.syncSortDirButton = () => { };
    wasTrashCtrl.rememberLastDirValue = false;
    wasTrashCtrl.getCapabilities = () => ({ showFolderTree: false });
    wasTrashCtrl.isRecursiveQueryReady = () => false;
    let wasTrashFetchedPages = [];
    wasTrashCtrl.fetchServerPage = async (p) => { wasTrashFetchedPages.push(p); return true; };
    wasTrashCtrl.applyClientView = () => { };
    await navMod62.onDialogOpened(wasTrashCtrl, { detail: {} }, 5);
    assert.deepEqual(wasTrashFetchedPages, [1], 'onDialogOpened(wasTrash) must fetch page 1 on perPage/sort/filter drift');
    assert.equal(wasTrashCtrl.pageValue, 1);

    // 3. Inspector tag click respects navRollbackBase & cancelSearchTimers cancels _searchRenderRaf
    let inspLeaks = 0;
    const inspEl = createFakeEl('div');
    const inspHandlers = {};
    inspEl.addEventListener = (evt, fn) => { inspHandlers[evt] = fn; };
    inspEl.contains = () => true;
    const tagBtn = createFakeEl('button');
    tagBtn.dataset.inspFilterTag = 'promo';
    tagBtn.hasAttribute = (a) => a === 'data-insp-filter-tag';
    tagBtn.closest = () => tagBtn;
    const inspCtrl = new BrowserController();
    inspCtrl.isDisconnected = false;
    inspCtrl.trashMode = false;
    inspCtrl.navRollbackBase = { volume: 'local', path: 'a', page: 1, trashMode: false, history: [], historyIndex: 0 };
    inspCtrl.hasInspectorTarget = true;
    inspCtrl.inspectorTarget = inspEl;
    inspCtrl.hasSearchInputTarget = false;
    inspCtrl.getCapabilities = () => ({ showSearch: true });
    inspCtrl.foldSearch = (s) => s.toLowerCase();
    inspCtrl.cancelSearchTimers = () => { };
    inspCtrl.cancelRecursiveSearch = () => { };
    inspCtrl._cancelPendingTrashEnter = () => { };
    inspCtrl.isRecursiveQueryReady = () => false;
    inspCtrl.isServerPaginatedDirectory = () => true;
    inspCtrl.fetchServerPage = () => { inspLeaks += 1; };
    inspCtrl.fetchRecursiveSearch = () => { inspLeaks += 1; };
    inspCtrl.applyClientView = () => { inspLeaks += 1; };
    inspMod62.renderInspectorPanel(inspCtrl, ['a/doc.pdf'], { path: 'a/doc.pdf', name: 'doc.pdf', kind: 'file', meta: { tags: ['promo'] }, lastModified: 0 });
    await inspHandlers.click?.({ target: tagBtn });
    assert.equal(inspLeaks, 0, 'Inspector tag filter click must not fetch/render while navRollbackBase is active');

    let rafCancelled = null;
    const cancelCtrl = new BrowserController();
    cancelCtrl._searchRenderRaf = 999;
    cancelCtrl.cancelScheduledRender = (k) => { rafCancelled = k; };
    cancelCtrl.cancelSearchTimers();
    assert.equal(rafCancelled, '_searchRenderRaf', 'cancelSearchTimers must cancel queued _searchRenderRaf');

    // 4. updatePerfBadge records raw _lastPerfBadge so populateSettingsPopover formats with full i18n later
    const perfCtrl = new BrowserController();
    let i18nLoaded = false;
    perfCtrl.i18nValue = {};
    perfCtrl.getI18n = () => (i18nLoaded ? { 'ui.cache_hit': 'Cached Hit', 'settings.cache_title': 'Cache' } : {});
    perfCtrl.t = (k) => perfCtrl.getI18n()[k] || k;
    perfCtrl.formatNumber = (n) => String(n);
    perfCtrl.escapeHtml = (s) => String(s);
    perfCtrl.escapeAttr = (s) => String(s);
    perfCtrl.uiIcon = () => '';
    perfCtrl.updatePerfBadge(true, 1.2);
    assert.equal(perfCtrl._lastPerfBadgeText, 'ui.cache_hit • 1.2ms');
    i18nLoaded = true;
    const popEl = createFakeEl('div');
    popEl.dataset = {};
    perfCtrl.hasSettingsPopoverTarget = true;
    perfCtrl.settingsPopoverTarget = popEl;
    perfCtrl.profileValue = 'default';
    perfCtrl.keyboardShortcutsValue = false;
    perfCtrl.thumbnailsEnabledValue = false;
    perfCtrl.treeLinesValue = false;
    perfCtrl.activeColorScheme = 'auto';
    perfCtrl.activeFolderStyle = 'tile';
    perfCtrl.getCapabilities = () => ({ clearCache: true, cacheEnabled: true });
    crudMod62.populateSettingsPopover(perfCtrl);
    assert.equal(popEl.innerHTML.includes('Cached Hit • 1.2ms'), true, 'Settings popover must format _lastPerfBadge dynamically with loaded i18n');

    // 5. HYDRATED_INITIAL_STATE invalidates restored server-paginated SSR snapshot when perPage changes across reconnect
    const prevDoc62 = globalThis.document;
    globalThis.document = undefined;
    try {
        const el = createFakeEl('div');
        const removedAttrs = [];
        el.hasAttribute = (name) => !removedAttrs.includes(name);
        el.removeAttribute = (name) => { removedAttrs.push(name); };
        const initCtrl = new BrowserController();
        initCtrl.element = el;
        initCtrl.profileValue = 'default';
        initCtrl.localeValue = 'en';
        initCtrl.volumeValue = 'local';
        initCtrl.volumeLabelValue = 'Local';
        initCtrl.pathValue = 'big';
        initCtrl.pageValue = 1;
        initCtrl.perPageValue = 24;
        initCtrl.sortByValue = 'name';
        initCtrl.sortDirValue = 'asc';
        initCtrl.typeFilterValue = 'all';
        initCtrl.initialServerPaginatedValue = true;
        initCtrl.initialTotalValue = 100;
        initCtrl.initialItemsValue = [{ path: 'big/f1.txt', name: 'f1.txt', kind: 'file' }];
        initCtrl.initialTreeValue = [];
        initCtrl.initialUrlBasesValue = null;
        initCtrl.showTreeValue = false;
        initCtrl.hasFolderCountsTarget = false;
        initCtrl.syncSharedAssetCache = () => { };
        initCtrl.bindGlobalListeners = () => { };
        initCtrl.applyInitialState = () => { };
        initCtrl.getCapabilities = () => ({ showFolderTree: false, showSettingsButton: false });
        try { initCtrl.connect(); } catch (_) { }

        const reCtrl = new BrowserController();
        reCtrl.element = el; // ds.fmHydrated === '1' and initial-items attr was removed
        reCtrl.profileValue = 'default';
        reCtrl.localeValue = 'en';
        reCtrl.volumeValue = 'local';
        reCtrl.volumeLabelValue = 'Local';
        reCtrl.pathValue = 'big';
        reCtrl.pageValue = 1;
        reCtrl.perPageValue = 48; // changed from 24 -> 48!
        reCtrl.sortByValue = 'name';
        reCtrl.sortDirValue = 'asc';
        reCtrl.typeFilterValue = 'all';
        reCtrl.initialServerPaginatedValue = true;
        reCtrl.showTreeValue = false;
        reCtrl.syncSharedAssetCache = () => { };
        reCtrl.getCapabilities = () => ({ showFolderTree: false, showSettingsButton: false });
        try { reCtrl.connect(); } catch (_) { }
        assert.equal(reCtrl._needsPostReconnectFetch, true, 'HYDRATED_INITIAL_STATE must invalidate snapshot when perPage changed on serverPaginated dir');
    } finally {
        globalThis.document = prevDoc62;
    }
});

test('45. Sweep 63: omitShared filtered-empty i18n guard, onDialogOpened filtered-empty hydration, and empty-i18n cache/quota/perf refresh', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const DialogController = await loadStimulusController('controllers/dialog_controller.js');
    const navMod63 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const runtimeMod63 = await import(pathToFileURL(path.join(assetsDir, 'js/action_runtime_module.js')).href);

    // 1. DialogController does not send omitShared=1 when type !== 'all' and cachedI18n lacks empty.filtered / actions.clear_filters
    const prevWin = globalThis.window;
    const prevDoc = globalThis.document;
    const prevFetch = globalThis.fetch;
    const fetchedUrls = [];
    try {
        globalThis.document = {
            documentElement: { lang: 'en' },
            createElement: (t) => createFakeEl(t),
            querySelectorAll: () => [],
            addEventListener: () => { },
            removeEventListener: () => { },
        };
        globalThis.window = {
            __liveuxFmSharedAssets: {
                i18n: { 'default|en': { 'footer.hint': 'Click' } },
                iconSets: { lucide: {} },
                profileDefaults: { default: { locale: 'en', iconSet: 'lucide', docLang: 'en' } },
                fullI18n: {},
            },
            location: { origin: 'https://example.test' },
            addEventListener: () => { },
            removeEventListener: () => { },
        };
        globalThis.fetch = async (url) => {
            fetchedUrls.push(String(url));
            return { ok: true, status: 200, text: async () => '<div data-controller="liveux-fm-browser"></div>' };
        };

        const dlg = new DialogController();
        dlg._runtimeModule = {
            completeDialogResponse: async () => { },
            focusDialogInitial: () => { },
            syncDialogFromInnerBrowser: () => { },
        };
        dlg.dialogTarget = createFakeEl('dialog');
        dlg.dialogTarget.showModal = () => { dlg.dialogTarget.open = true; };
        dlg.bodyTarget = createFakeEl('div');
        dlg.bodyTarget.querySelector = () => createFakeEl('div');
        dlg.frameUrlValue = '/_fm/dialog';
        dlg.hasCancelButtonTarget = false;
        dlg.hasConfirmButtonTarget = false;
        await dlg.handleGlobalOpen({ detail: { profile: 'default', mode: 'modal', type: 'image' } });
        assert.equal(fetchedUrls.length, 1);
        assert.equal(fetchedUrls[0].includes('omitShared=1'), false, 'Dialog must not omit shared i18n when type!=all and filtered-empty keys are missing');

        globalThis.window.__liveuxFmSharedAssets.i18n['default|en']['empty.filtered'] = 'No matching images';
        globalThis.window.__liveuxFmSharedAssets.i18n['default|en']['actions.clear_filters'] = 'Clear filters';
        dlg.loadedKey = '';
        await dlg.handleGlobalOpen({ detail: { profile: 'default', mode: 'modal', type: 'image' } });
        assert.equal(fetchedUrls.length, 2);
        assert.equal(fetchedUrls[1].includes('omitShared=1'), true, 'Dialog may send omitShared=1 once filtered-empty keys are cached');
    } finally {
        globalThis.window = prevWin;
        globalThis.document = prevDoc;
        globalThis.fetch = prevFetch;
    }

    // 2. navigation_async_module::onDialogOpened hydrates full i18n when type != all and empty.filtered/actions.clear_filters are missing
    const openCtrl = new BrowserController();
    openCtrl.isDisconnected = false;
    openCtrl.trashMode = false;
    openCtrl._pendingTrashEnter = false;
    openCtrl.navRollbackBase = null;
    openCtrl._dialogOpenToken = 7;
    openCtrl.volumeValue = 'local';
    openCtrl.defaultVolume = 'local';
    openCtrl.pathValue = 'docs';
    openCtrl.initialPath = 'docs';
    openCtrl.typeFilterValue = 'all';
    openCtrl.rememberLastDirValue = false;
    openCtrl.selectedMap = new Map();
    openCtrl.hideContextMenu = () => { };
    openCtrl.closeSettingsPopover = () => { };
    openCtrl.hideDropOverlay = () => { };
    openCtrl.cancelSearchTimers = () => { };
    openCtrl.cancelRecursiveSearch = () => { };
    openCtrl.syncSelectionUi = () => { };
    openCtrl.syncLocaleAttributes = () => { };
    openCtrl.syncSortDirButton = () => { };
    openCtrl.getI18n = () => ({ 'footer.hint': 'Click' });
    let ensuredFull = 0;
    let reappliedView = 0;
    let resolveFullI18n = null;
    openCtrl.ensureFullI18nLoaded = () => {
        ensuredFull += 1;
        return new Promise((r) => { resolveFullI18n = r; });
    };
    openCtrl.applyClientView = () => { reappliedView += 1; };
    await navMod63.onDialogOpened(openCtrl, { detail: { type: 'image' } }, 7);
    assert.equal(ensuredFull, 1, 'onDialogOpened with type=image and slim i18n must hydrate full i18n');
    const beforeResolveRenders = reappliedView;
    resolveFullI18n();
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(reappliedView, beforeResolveRenders + 1, 'onDialogOpened must re-render after full i18n resolves');

    // 3. ensureFullI18nLoaded & syncSharedAssetCache clear _formatBytesCache and re-render quota & perf badge in non-English locale
    const prevWinCache = globalThis.window;
    const prevFetchCache = globalThis.fetch;
    try {
        globalThis.window = { __liveuxFmSharedAssets: { i18n: Object.create(null), iconSets: Object.create(null), profileDefaults: Object.create(null), fullI18n: Object.create(null) } };
        globalThis.fetch = async () => ({
            ok: true,
            json: async () => ({ 'units.b': 'o', 'units.kb': 'Ko', 'ui.cache_hit': 'Cache FR' }),
        });

        const frCtrl = new BrowserController();
        frCtrl.isDisconnected = false;
        frCtrl.trashMode = false;
        frCtrl.navRollbackBase = null;
        frCtrl.profileValue = 'fr_prof';
        frCtrl.localeValue = 'fr';
        frCtrl.i18nUrlValue = '/_fm/i18n?locale=fr';
        frCtrl.i18nValue = {};
        frCtrl._formatBytesCache = new Map([['fr|1024', '1 KB']]);
        frCtrl._lastQuota = { enabled: true, usedBytes: 1024, maxBytes: 2048, percent: 50 };
        frCtrl._lastPerfBadge = { fromCache: true, durationMs: 2.5 };
        frCtrl.getCapabilities = () => ({ showQuota: true });
        frCtrl.hasQuotaTextTarget = true;
        frCtrl.quotaTextTarget = createFakeEl('span');
        frCtrl.hasPerfBadgeTarget = true;
        frCtrl.perfBadgeTarget = createFakeEl('span');
        frCtrl.applyClientView = () => { };
        frCtrl.syncSortDirButton = () => { };
        frCtrl.syncFullscreenButton = () => { };

        frCtrl.ensureFullI18nLoaded = () => runtimeMod63.ensureFullI18nLoaded(frCtrl, frCtrl.i18nUrlValue);
        frCtrl.syncSharedAssetCache();
        await new Promise((r) => setTimeout(r, 20));
        assert.equal(frCtrl._formatBytesCache.get('fr|1024'), '1,0 Ko', 'applyCatalog must clear stale cached byte units so quota re-caches French units');
        assert.equal(frCtrl.quotaTextTarget.textContent, '1,0 Ko / 2,0 Ko', 'Empty-i18n recovery must re-render quota in French units');
        assert.equal(frCtrl.perfBadgeTarget.textContent.startsWith('Cache FR'), true, 'Empty-i18n recovery must re-render perf badge in French');
    } finally {
        globalThis.window = prevWinCache;
        globalThis.fetch = prevFetchCache;
    }
});

test('46. Sweep 64: syncSharedAssetCache empty-i18n recovery invalidates _lastPagerSig and refreshes pinnedFoldersTarget', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod64 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const sideMod64 = await import(pathToFileURL(path.join(assetsDir, 'js/sidebar_async_module.js')).href);
    const runtimeMod64 = await import(pathToFileURL(path.join(assetsDir, 'js/action_runtime_module.js')).href);

    const prevWin = globalThis.window;
    const prevFetch = globalThis.fetch;
    try {
        globalThis.window = { __liveuxFmSharedAssets: { i18n: Object.create(null), iconSets: Object.create(null), profileDefaults: Object.create(null), fullI18n: Object.create(null) } };
        globalThis.fetch = async () => ({
            ok: true,
            json: async () => ({
                'pagination.first': 'Premiere',
                'pagination.prev': 'Precedente',
                'pagination.next': 'Suivante',
                'pagination.last': 'Derniere',
                'ui.page_label': 'Page',
                'ui.key_enter': 'Entree',
                'sidebar.pinned': 'Dossiers epingles',
            }),
        });

        const ctrl = new BrowserController();
        ctrl.isDisconnected = false;
        ctrl.trashMode = false;
        ctrl.navRollbackBase = null;
        ctrl.profileValue = 'fr_sw64';
        ctrl.localeValue = 'fr';
        ctrl.volumeValue = 'local';
        ctrl.pathValue = '';
        ctrl.pageValue = 1;
        ctrl.perPageValue = 24;
        ctrl.i18nUrlValue = '/_fm/i18n?locale=fr';
        ctrl.i18nValue = {};
        ctrl._navigationAsyncModule = navMod64;
        ctrl._sidebarAsyncModule = sideMod64;
        ctrl.getCapabilities = () => ({ showFooter: true, showPerPageSelector: true, showFolderTree: true });
        ctrl.hasPagerGroupTarget = true;
        ctrl.pagerGroupTarget = createFakeEl('div');
        ctrl.hasPinnedFoldersTarget = true;
        ctrl.pinnedFoldersTarget = createFakeEl('div');
        ctrl.treeCache = new Map([['local', [{ name: 'Fav', path: 'fav', pinned: true, icon: null, color: null }]]]);
        ctrl.applyClientView = () => { ctrl.updatePagination(120, 1, 5); };
        ctrl.syncSortDirButton = () => { };
        ctrl.syncFullscreenButton = () => { };

        // Cold render with empty i18n sets _lastPagerSig and renders raw translation keys
        ctrl.applyClientView();
        ctrl.renderPinnedFolders(ctrl.treeCache.get('local'));
        assert.equal(ctrl.pagerGroupTarget.innerHTML.includes('pagination.next'), true);
        assert.equal(ctrl.pinnedFoldersTarget.innerHTML.includes('sidebar.pinned'), true);

        // Empty-i18n recovery must reset _lastPagerSig and refresh both pager and pinned folders
        ctrl.ensureFullI18nLoaded = () => runtimeMod64.ensureFullI18nLoaded(ctrl, ctrl.i18nUrlValue);
        ctrl.syncSharedAssetCache();
        await new Promise((r) => setTimeout(r, 20));
        assert.equal(ctrl.pagerGroupTarget.innerHTML.includes('Suivante'), true, 'Pager buttons must re-render with hydrated i18n');
        assert.equal(ctrl.pagerGroupTarget.innerHTML.includes('pagination.next'), false, 'Raw pagination.next must be replaced after hydration');
        assert.equal(ctrl.pinnedFoldersTarget.innerHTML.includes('Dossiers epingles'), true, 'Pinned folders label must re-render with hydrated i18n');
        assert.equal(ctrl.pinnedFoldersTarget.innerHTML.includes('sidebar.pinned'), false, 'Raw sidebar.pinned must be replaced after hydration');
    } finally {
        globalThis.window = prevWin;
        globalThis.fetch = prevFetch;
    }
});

test('47. Sweep 65: empty-i18n clears _lastPagerSig across navRollbackBase, failed navigateTo restores recursive search, and sort/perPage/pager cancel _pendingTrashEnter', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod65 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const trashMod65 = await import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href);
    const runtimeMod65 = await import(pathToFileURL(path.join(assetsDir, 'js/action_runtime_module.js')).href);

    // 1. syncSharedAssetCache clears _lastPagerSig even if navRollbackBase is active when i18n resolves
    const prevWin = globalThis.window;
    const prevFetch = globalThis.fetch;
    try {
        globalThis.window = { __liveuxFmSharedAssets: { i18n: Object.create(null), iconSets: Object.create(null), profileDefaults: Object.create(null), fullI18n: Object.create(null) } };
        globalThis.fetch = async () => ({
            ok: true,
            json: async () => ({ 'pagination.next': 'Sonraki', 'ui.page_label': 'Sayfa', 'ui.key_enter': 'Giris' }),
        });

        const rbPagerCtrl = new BrowserController();
        rbPagerCtrl.isDisconnected = false;
        rbPagerCtrl.trashMode = false;
        rbPagerCtrl.navRollbackBase = { volume: 'local', path: '', page: 1, trashMode: false, history: [], historyIndex: 0 };
        rbPagerCtrl.profileValue = 'tr_sw65';
        rbPagerCtrl.localeValue = 'tr';
        rbPagerCtrl.perPageValue = 24;
        rbPagerCtrl.i18nUrlValue = '/_fm/i18n?locale=tr';
        rbPagerCtrl.i18nValue = {};
        rbPagerCtrl._navigationAsyncModule = navMod65;
        rbPagerCtrl.getCapabilities = () => ({ showFooter: true, showPerPageSelector: true });
        rbPagerCtrl.hasPagerGroupTarget = true;
        rbPagerCtrl.pagerGroupTarget = createFakeEl('div');
        rbPagerCtrl.applyClientView = () => { rbPagerCtrl.updatePagination(120, 1, 5); };
        rbPagerCtrl.syncSortDirButton = () => { };
        rbPagerCtrl.syncFullscreenButton = () => { };

        rbPagerCtrl.applyClientView();
        assert.equal(rbPagerCtrl.pagerGroupTarget.innerHTML.includes('pagination.next'), true);
        rbPagerCtrl.ensureFullI18nLoaded = () => runtimeMod65.ensureFullI18nLoaded(rbPagerCtrl, rbPagerCtrl.i18nUrlValue);
        rbPagerCtrl.syncSharedAssetCache();
        await new Promise((r) => setTimeout(r, 20));
        assert.equal(rbPagerCtrl._lastPagerSig, null, 'Empty-i18n recovery must clear _lastPagerSig even while navRollbackBase is active');
        rbPagerCtrl.navRollbackBase = null;
        rbPagerCtrl.applyClientView();
        assert.equal(rbPagerCtrl.pagerGroupTarget.innerHTML.includes('Sonraki'), true, 'Rollback re-render must translate pager buttons');
    } finally {
        globalThis.window = prevWin;
        globalThis.fetch = prevFetch;
    }

    // 2. Failed navigateTo out of recursive search restores searchQuery, rawSearchQuery, searchInputTarget.value, and restarts fetchRecursiveSearch
    const searchCtrl = new BrowserController();
    searchCtrl.isDisconnected = false;
    searchCtrl.trashMode = false;
    searchCtrl.volumeValue = 'local';
    searchCtrl.volumeLabelValue = 'Local';
    searchCtrl.pathValue = 'root';
    searchCtrl.pageValue = 1;
    searchCtrl.history = [{ volume: 'local', path: 'root' }];
    searchCtrl.historyIndex = 0;
    searchCtrl.recursiveSearch = true;
    searchCtrl.searchQuery = 'invoice';
    searchCtrl.rawSearchQuery = 'invoice';
    searchCtrl.hasSearchInputTarget = true;
    searchCtrl.searchInputTarget = createFakeEl('input');
    searchCtrl.searchInputTarget.value = 'invoice';
    searchCtrl.recursiveItems = null;
    searchCtrl.searchAbortController = null;
    searchCtrl.navToken = 10;
    searchCtrl.expandedFolders = new Set();
    searchCtrl.selectedMap = new Map();
    searchCtrl.treeCache = new Map();
    searchCtrl.dirCache = new Map([['local::root', [{ path: 'root/a.txt', name: 'a.txt', kind: 'file' }]]]);
    searchCtrl.dirMeta = new Map();
    searchCtrl.isRecursiveQueryReady = () => Boolean((searchCtrl.rawSearchQuery || '').trim());
    let restartedRec = 0;
    searchCtrl.fetchDirectory = async () => false;
    searchCtrl.fetchRecursiveSearch = () => { restartedRec += 1; };
    searchCtrl.syncSelectionUi = () => { };
    searchCtrl.cancelSearchTimers = () => { };
    searchCtrl.cancelRecursiveSearch = () => { };
    searchCtrl.syncTrashButton = () => { };
    searchCtrl.syncTrashToolbarState = () => { };
    searchCtrl.buildBreadcrumbs = () => [];
    searchCtrl.renderBreadcrumbs = () => { };
    searchCtrl.syncNavButtons = () => { };
    searchCtrl.renderSidebarTree = () => { };
    searchCtrl.applyClientView = () => { };

    const navOk = await navMod65.navigateTo(searchCtrl, 'sub', 'local', false, {}, 10, true);
    assert.equal(navOk, false);
    assert.equal(searchCtrl.searchQuery, 'invoice');
    assert.equal(searchCtrl.rawSearchQuery, 'invoice');
    assert.equal(searchCtrl.searchInputTarget.value, 'invoice');
    assert.equal(restartedRec, 1, 'Failed navigation from recursive search must restore search state and call fetchRecursiveSearch()');

    // enterTrashMode rolling back navRollbackBase with clearedSearch preserves query for Trash exit
    const trashRecCtrl = new BrowserController();
    trashRecCtrl.isDisconnected = false;
    trashRecCtrl.volumeValue = 'subvol';
    trashRecCtrl.volumeLabelValue = 'Sub';
    trashRecCtrl.pathValue = 'sub';
    trashRecCtrl.pageValue = 1;
    trashRecCtrl.history = [{ volume: 'subvol', path: 'sub' }];
    trashRecCtrl.historyIndex = 0;
    trashRecCtrl.navRollbackBase = {
        volume: 'local', volumeLabel: 'Local', path: 'root', page: 1,
        trashMode: false, clearedSearch: true, searchQuery: 'report', rawSearchQuery: 'report',
        history: [{ volume: 'local', path: 'root' }], historyIndex: 0,
    };
    trashRecCtrl.hasSearchInputTarget = true;
    trashRecCtrl.searchInputTarget = createFakeEl('input');
    trashRecCtrl.searchInputTarget.value = '';
    trashRecCtrl.cancelSearchTimers = () => { };
    trashRecCtrl.cancelRecursiveSearch = () => { };
    trashRecCtrl.fetchTrash = async () => { };
    trashRecCtrl.syncTrashUi = () => { };
    await trashMod65.enterTrashMode(trashRecCtrl);
    assert.equal(trashRecCtrl.rawSearchQuery, 'report');
    assert.equal(trashRecCtrl.searchInputTarget.value, 'report');

    // 3. setPerPage, setSortBy, toggleSortDir, and pager click/Enter block trashMode and cancel _pendingTrashEnter
    let cancelledPending = 0;
    const actCtrl = new BrowserController();
    actCtrl.trashMode = false;
    actCtrl.navRollbackBase = null;
    actCtrl.pageValue = 1;
    actCtrl.totalPages = 3;
    actCtrl.perPageValue = 24;
    actCtrl.sortByValue = 'name';
    actCtrl.sortDirValue = 'asc';
    actCtrl._cancelPendingTrashEnter = () => { cancelledPending += 1; };
    actCtrl.isServerPaginatedDirectory = () => false;
    actCtrl.applyClientView = () => { };
    actCtrl.syncSortDirButton = () => { };
    actCtrl.parseLocalizedInt = (v) => parseInt(v, 10);

    actCtrl.setPerPage({ currentTarget: { value: '48' } });
    actCtrl.setSortBy({ currentTarget: { value: 'size' } });
    actCtrl.toggleSortDir();
    assert.equal(cancelledPending, 3);

    const pagerEl = createFakeEl('div');
    const pagerHandlers = {};
    pagerEl.addEventListener = (evt, fn) => { pagerHandlers[evt] = fn; };
    pagerEl.contains = () => true;
    actCtrl.hasPagerGroupTarget = true;
    actCtrl.pagerGroupTarget = pagerEl;
    actCtrl.detachPagerListeners = () => { };
    actCtrl.ensureOverlayCssLoaded = () => { };
    actCtrl.uiIcon = () => '';
    navMod65.renderMultiPagePager(actCtrl, 1, 3);
    pagerHandlers.click?.({ target: { closest: () => ({ disabled: false, dataset: { goPage: '2' } }) } });
    pagerHandlers.keydown?.({ isComposing: false, keyCode: 13, key: 'Enter', preventDefault() { }, target: { closest: () => ({ value: '3' }) } });
    assert.equal(cancelledPending, 5, 'Pager click and Enter jump must cancel _pendingTrashEnter');
    assert.equal(actCtrl.pageValue, 3);

    actCtrl.trashMode = true;
    actCtrl.setPerPage({ currentTarget: { value: '12' } });
    actCtrl.setSortBy({ currentTarget: { value: 'date' } });
    actCtrl.toggleSortDir();
    pagerHandlers.click?.({ target: { closest: () => ({ disabled: false, dataset: { goPage: '1' } }) } });
    assert.equal(actCtrl.perPageValue, 48, 'setPerPage must be ignored during trashMode');
    assert.equal(actCtrl.sortByValue, 'size', 'setSortBy must be ignored during trashMode');
    assert.equal(actCtrl.sortDirValue, 'desc', 'toggleSortDir must be ignored during trashMode');
    assert.equal(actCtrl.pageValue, 3, 'Pager click must be ignored during trashMode');
});

test('48. Sweep 66: onDialogOpened cancels in-flight nav/rollback & recovers non-trash cache misses, context-menu sort/limit & sortByColumn guard trashMode/_pendingTrashEnter', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod66 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const ctxMod66 = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);

    // 1. BrowserController.onDialogOpened aborts active abortController/treeAbortController, bumps navToken/dirRequestToken, and restores stale navRollbackBase
    let navAborted = false;
    let treeAborted = false;
    let clearedLoadingCount = 0;
    const dlgOpenCtrl = new BrowserController();
    dlgOpenCtrl.isDisconnected = false;
    dlgOpenCtrl._dialogOpenToken = 0;
    dlgOpenCtrl.navToken = 10;
    dlgOpenCtrl.dirRequestToken = 20;
    dlgOpenCtrl.abortController = { abort() { navAborted = true; } };
    dlgOpenCtrl.treeAbortController = { abort() { treeAborted = true; } };
    dlgOpenCtrl.setLoading = (_on, scope) => { if (!_on && scope === 'dir') { clearedLoadingCount += 1; } };
    dlgOpenCtrl.trashAbortController = null;
    dlgOpenCtrl.trashMode = true;
    dlgOpenCtrl.volumeValue = 'main';
    dlgOpenCtrl.volumeLabelValue = 'Main';
    dlgOpenCtrl.pathValue = 'new-folder';
    dlgOpenCtrl.pageValue = 2;
    dlgOpenCtrl.navRollbackBase = {
        volume: 'main',
        volumeLabel: 'Main',
        path: 'old-folder',
        page: 1,
        trashMode: true,
        clearedSearch: true,
        searchQuery: 'secret',
        rawSearchQuery: 'secret',
        history: ['old-folder'],
        historyIndex: 0,
    };
    dlgOpenCtrl.cancelSearchTimers = () => { };
    dlgOpenCtrl.hideDropOverlay = () => { };
    dlgOpenCtrl.hideContextMenu = () => { };
    dlgOpenCtrl.closeLightbox = () => { };
    dlgOpenCtrl.closeModal = () => { };
    dlgOpenCtrl.isMobileViewport = () => false;
    dlgOpenCtrl.closeSettingsPopover = () => { };
    dlgOpenCtrl.syncFullscreenButton = () => { };
    dlgOpenCtrl.syncTrashUi = () => { };
    dlgOpenCtrl.syncNavButtons = () => { };
    dlgOpenCtrl.renderSidebarTree = () => { };
    dlgOpenCtrl._tryLoad = async () => null;

    await dlgOpenCtrl.onDialogOpened({ detail: {} });
    assert.equal(navAborted, true, 'onDialogOpened must abort in-flight abortController');
    assert.equal(treeAborted, true, 'onDialogOpened must abort in-flight treeAbortController');
    assert.equal(dlgOpenCtrl.navToken, 11, 'onDialogOpened must bump navToken');
    assert.equal(dlgOpenCtrl.dirRequestToken, 21, 'onDialogOpened must bump dirRequestToken');
    assert.equal(clearedLoadingCount, 1, 'onDialogOpened must clear loading state for aborted dir request');
    assert.equal(dlgOpenCtrl.navRollbackBase, null, 'onDialogOpened must restore/clear stale navRollbackBase before awaiting lazy module');
    assert.equal(dlgOpenCtrl.pathValue, 'old-folder');
    assert.equal(dlgOpenCtrl.searchQuery, 'secret');

    // 2. navigation_async_module.onDialogOpened refetches dirCache/treeCache misses when wasTrash === false, while skipping fetch when cache is warm
    let refreshedCalls = [];
    const missCtrl = new BrowserController();
    missCtrl.isDisconnected = false;
    missCtrl.trashMode = false;
    missCtrl._pendingTrashEnter = false;
    missCtrl._dialogOpenToken = 3;
    missCtrl.navToken = 5;
    missCtrl._trashToggleToken = 0;
    missCtrl._filterActionToken = 0;
    missCtrl.volumeValue = 'main';
    missCtrl.pathValue = 'docs';
    missCtrl.listUrlValue = '/api/list';
    missCtrl.treeUrlValue = '/api/tree';
    missCtrl.typeFilterValue = 'all';
    missCtrl.initialTypeFilter = 'all';
    missCtrl.explicitVolumeRequested = true;
    missCtrl.initialVolume = 'main';
    missCtrl.rememberLastDirValue = false;
    missCtrl.initialPath = 'docs';
    missCtrl.dirCache = new Map();
    missCtrl.dirMeta = new Map();
    missCtrl.treeCache = new Map();
    missCtrl.cacheKey = (v, p) => `${v}::${p}`;
    missCtrl.cancelSearchTimers = () => { };
    missCtrl.cancelRecursiveSearch = () => { };
    missCtrl.syncSelectionUi = () => { };
    missCtrl.syncLocaleAttributes = () => { };
    missCtrl.syncSortDirButton = () => { };
    missCtrl.refreshDirectoryAndTree = async (opts) => {
        refreshedCalls.push(opts);
        missCtrl.dirCache.set('main::docs', []);
        missCtrl.treeCache.set('main', []);
        return true;
    };
    await navMod66.onDialogOpened(missCtrl, { detail: {} }, 3);
    assert.equal(refreshedCalls.length, 1, 'onDialogOpened must refetch dirCache miss even when wasTrash === false');
    assert.equal(refreshedCalls[0].includeTree, true);

    await navMod66.onDialogOpened(missCtrl, { detail: {} }, 3);
    assert.equal(refreshedCalls.length, 1, 'Warm dirCache & treeCache on non-trash reopen must perform zero fetches');

    // 3. context_menu_module sort/limit & navigation_async_module.sortByColumn guard trashMode and cancel _pendingTrashEnter
    let ctxCancelled = 0;
    let ctxApplied = 0;
    const menuEl = createFakeEl('div');
    const menuListeners = {};
    menuEl.addEventListener = (evt, fn) => { menuListeners[evt] = fn; };
    menuEl.contains = () => true;
    const ctxCtrl = new BrowserController();
    ctxCtrl.element = createFakeEl('div');
    ctxCtrl.hasContextMenuTarget = true;
    ctxCtrl.contextMenuTarget = menuEl;
    ctxCtrl.trashMode = false;
    ctxCtrl.navRollbackBase = null;
    ctxCtrl.sortByValue = 'name';
    ctxCtrl.sortDirValue = 'asc';
    ctxCtrl.perPageValue = 24;
    ctxCtrl.pageValue = 2;
    ctxCtrl.hideContextMenu = () => { };
    ctxCtrl._cancelPendingTrashEnter = () => { ctxCancelled += 1; };
    ctxCtrl.syncSortDirButton = () => { };
    ctxCtrl.isServerPaginatedDirectory = () => false;
    ctxCtrl.applyClientView = () => { ctxApplied += 1; };
    ctxCtrl.getCapabilities = () => ({ showSort: true, showContextNav: false, showPerPage: true });
    ctxCtrl.perPageOptionsValue = [24, 48];
    ctxCtrl.closeSettingsPopover = () => { };
    ctxCtrl.renderedPaths = [];
    ctxCtrl.registerUiIconFallbacks = () => { };
    ctxCtrl.ctxIcon = () => '';
    ctxCtrl.t = (k) => k;
    ctxCtrl.escapeHtml = (s) => String(s);

    ctxMod66.showEmptyAreaContextMenu(ctxCtrl, 10, 10);
    const makeClosest = (selectorMatch, datasetObj) => ({
        stopPropagation() { },
        target: {
            closest(sel) {
                return sel === selectorMatch ? { dataset: datasetObj } : null;
            },
        },
    });
    menuListeners.click?.(makeClosest('[data-ctx-sort-by]', { ctxSortBy: 'size' }));
    menuListeners.click?.(makeClosest('[data-ctx-sort-dir]', { ctxSortDir: 'desc' }));
    menuListeners.click?.(makeClosest('[data-ctx-limit]', { ctxLimit: '48' }));
    assert.equal(ctxCancelled, 3, 'Context menu sort/limit must cancel _pendingTrashEnter');
    assert.equal(ctxApplied, 3);
    assert.equal(ctxCtrl.sortByValue, 'size');
    assert.equal(ctxCtrl.sortDirValue, 'desc');
    assert.equal(ctxCtrl.perPageValue, 48);

    ctxCtrl.trashMode = true;
    menuListeners.click?.(makeClosest('[data-ctx-sort-by]', { ctxSortBy: 'date' }));
    menuListeners.click?.(makeClosest('[data-ctx-sort-dir]', { ctxSortDir: 'asc' }));
    menuListeners.click?.(makeClosest('[data-ctx-limit]', { ctxLimit: '12' }));
    navMod66.sortByColumn(ctxCtrl, 'name');
    assert.equal(ctxCtrl.sortByValue, 'size', 'Context menu sortBy and sortByColumn must ignore trashMode');
    assert.equal(ctxCtrl.sortDirValue, 'desc', 'Context menu sortDir must ignore trashMode');
    assert.equal(ctxCtrl.perPageValue, 48, 'Context menu limit must ignore trashMode');
    assert.equal(ctxApplied, 3);
});

test('49. Sweep 67: fetchServerPage captures request pageMeta & guards debounce drift, sort/limit/pager bump _filterActionToken, fetchRecursiveSearch guards query/type/mode drift', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod67 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const ctxMod67 = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);

    // 1. fetchServerPage captures request filter/sort/search into pageMeta and aborts DOM/dirMeta commit on debounce drift
    const prevFetch = globalThis.fetch;
    try {
        let resolvePage2Fetch;
        let fetchedUrls = [];
        globalThis.fetch = (url) => {
            fetchedUrls.push(String(url));
            return new Promise((resolve) => { resolvePage2Fetch = resolve; });
        };

        const spCtrl = new BrowserController();
        spCtrl.isDisconnected = false;
        spCtrl.trashMode = false;
        spCtrl.listUrlValue = '/api/list';
        spCtrl.profileValue = 'default';
        spCtrl.volumeValue = 'local';
        spCtrl.pathValue = 'docs';
        spCtrl.localeValue = 'en';
        spCtrl.pageValue = 2;
        spCtrl.perPageValue = 24;
        spCtrl.sortByValue = 'name';
        spCtrl.sortDirValue = 'asc';
        spCtrl.typeFilterValue = 'all';
        spCtrl.rawSearchQuery = '';
        spCtrl.searchQuery = '';
        spCtrl._serverPageCache = new Map();
        spCtrl._serverPageEtags = new Map();
        spCtrl.dirCache = new Map();
        spCtrl.dirMeta = new Map();
        spCtrl.dirEtags = new Map();
        spCtrl.cacheKey = (v, p) => `${v}::${p}`;
        spCtrl.cancelSearchTimers = () => { };
        spCtrl.setLoading = () => { };
        spCtrl.expandCompactItems = (items) => items;
        let renderedCount = 0;
        spCtrl.applyClientView = () => { renderedCount += 1; };
        spCtrl.updatePerfBadge = () => { };
        spCtrl.showStatus = () => { };

        const page2Promise = navMod67.fetchServerPage(spCtrl, 2, false);
        assert.equal(fetchedUrls.length, 1);

        // User starts typing a debounced search while Page 2 is in flight
        spCtrl.rawSearchQuery = 'invoice';
        spCtrl.searchQuery = 'invoice';
        spCtrl.pageValue = 1;
        spCtrl.serverSearchTimer = 123;

        resolvePage2Fetch({
            status: 200,
            ok: true,
            headers: { get: () => '"etag-p2"' },
            json: async () => ({
                ok: true,
                page: 2,
                perPage: 24,
                total: 60,
                totalPages: 3,
                items: [{ name: 'unfiltered.pdf', path: 'docs/unfiltered.pdf', kind: 'file' }],
            }),
        });

        const result = await page2Promise;
        assert.equal(result, null, 'fetchServerPage must return null when pending debounce search drifts filter state');
        assert.equal(renderedCount, 0, 'Drifted Page 2 response must not render stale unfiltered items under active search');
        assert.equal(spCtrl.dirMeta.has('local::docs'), false, 'Drifted response must not write mismatched pageMeta into dirMeta');
        const cachedEntry = Array.from(spCtrl._serverPageCache.values())[0];
        assert.equal(cachedEntry?.meta?.search, '', 'Cached pageMeta must record the empty search actually sent in request, not post-await invoice');

        // Without a pending timer, non-search drift (e.g. sort change while in-flight) automatically triggers Page 1 fetch
        spCtrl.serverSearchTimer = null;
        spCtrl.rawSearchQuery = '';
        spCtrl.searchQuery = '';
        let resolveSortReq1;
        let resolveSortReq2;
        fetchedUrls = [];
        let reqIdx = 0;
        globalThis.fetch = (url) => {
            fetchedUrls.push(String(url));
            const idx = ++reqIdx;
            return new Promise((resolve) => {
                if (idx === 1) { resolveSortReq1 = resolve; } else { resolveSortReq2 = resolve; }
            });
        };
        const p2Sort = navMod67.fetchServerPage(spCtrl, 2, true);
        spCtrl.sortByValue = 'size';
        spCtrl.pageValue = 1;
        resolveSortReq1({
            status: 200,
            ok: true,
            headers: { get: () => null },
            json: async () => ({ ok: true, page: 2, perPage: 24, total: 60, totalPages: 3, items: [] }),
        });
        for (let tick = 0; tick < 15 && typeof resolveSortReq2 !== 'function'; tick += 1) {
            await Promise.resolve();
        }
        resolveSortReq2({
            status: 200,
            ok: true,
            headers: { get: () => null },
            json: async () => ({ ok: true, page: 1, perPage: 24, total: 60, totalPages: 3, items: [] }),
        });
        const sortRes = await p2Sort;
        assert.equal(sortRes, true);
        assert.equal(fetchedUrls.length, 2, 'Sort drift with no pending timer must re-fetch Page 1');
        assert.match(fetchedUrls[1], /[?&]sortBy=size\b/);
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 2. Toolbar sort/limit, context-menu sort/limit, and pager handlers all bump _filterActionToken
    const tokCtrl = new BrowserController();
    tokCtrl.trashMode = false;
    tokCtrl.navRollbackBase = null;
    tokCtrl._filterActionToken = 10;
    tokCtrl.perPageValue = 24;
    tokCtrl.sortByValue = 'name';
    tokCtrl.sortDirValue = 'asc';
    tokCtrl.pageValue = 1;
    tokCtrl.totalPages = 3;
    tokCtrl._cancelPendingTrashEnter = () => { };
    tokCtrl.isServerPaginatedDirectory = () => false;
    tokCtrl.applyClientView = () => { };
    tokCtrl.syncSortDirButton = () => { };
    tokCtrl.parseLocalizedInt = (v) => parseInt(v, 10);
    tokCtrl.setPerPage({ currentTarget: { value: '48' } });
    assert.equal(tokCtrl._filterActionToken, 11);
    tokCtrl.setSortBy({ currentTarget: { value: 'size' } });
    assert.equal(tokCtrl._filterActionToken, 12);
    tokCtrl.toggleSortDir();
    assert.equal(tokCtrl._filterActionToken, 13);

    const pagerEl67 = createFakeEl('div');
    const pagerHandlers67 = {};
    pagerEl67.addEventListener = (evt, fn) => { pagerHandlers67[evt] = fn; };
    pagerEl67.contains = () => true;
    tokCtrl.hasPagerGroupTarget = true;
    tokCtrl.pagerGroupTarget = pagerEl67;
    tokCtrl.detachPagerListeners = () => { };
    tokCtrl.ensureOverlayCssLoaded = () => { };
    tokCtrl.uiIcon = () => '';
    navMod67.renderMultiPagePager(tokCtrl, 1, 3);
    pagerHandlers67.click?.({ target: { closest: () => ({ disabled: false, dataset: { goPage: '2' } }) } });
    assert.equal(tokCtrl._filterActionToken, 14);
    pagerHandlers67.keydown?.({ isComposing: false, keyCode: 13, key: 'Enter', preventDefault() { }, target: { closest: () => ({ value: '3' }) } });
    assert.equal(tokCtrl._filterActionToken, 15);

    const menuEl67 = createFakeEl('div');
    const menuListeners67 = {};
    menuEl67.addEventListener = (evt, fn) => { menuListeners67[evt] = fn; };
    menuEl67.contains = () => true;
    tokCtrl.element = createFakeEl('div');
    tokCtrl.hasContextMenuTarget = true;
    tokCtrl.contextMenuTarget = menuEl67;
    tokCtrl.hideContextMenu = () => { };
    tokCtrl.getCapabilities = () => ({ showSort: true, showContextNav: false, showPerPage: true });
    tokCtrl.perPageOptionsValue = [24, 48];
    tokCtrl.closeSettingsPopover = () => { };
    tokCtrl.renderedPaths = [];
    tokCtrl.registerUiIconFallbacks = () => { };
    tokCtrl.ctxIcon = () => '';
    tokCtrl.t = (k) => k;
    tokCtrl.escapeHtml = (s) => String(s);
    ctxMod67.showEmptyAreaContextMenu(tokCtrl, 5, 5);
    const makeCtxEvt = (sel, ds) => ({
        stopPropagation() { },
        target: { closest(q) { return q === sel ? { dataset: ds } : null; } },
    });
    menuListeners67.click?.(makeCtxEvt('[data-ctx-sort-by]', { ctxSortBy: 'date' }));
    assert.equal(tokCtrl._filterActionToken, 16);
    menuListeners67.click?.(makeCtxEvt('[data-ctx-sort-dir]', { ctxSortDir: 'asc' }));
    assert.equal(tokCtrl._filterActionToken, 17);
    menuListeners67.click?.(makeCtxEvt('[data-ctx-limit]', { ctxLimit: '24' }));
    assert.equal(tokCtrl._filterActionToken, 18);

    // 3. fetchRecursiveSearch caches response under requested key without overwriting live drifted query state
    const prevRecFetch = globalThis.fetch;
    try {
        let resolveRecFetch;
        globalThis.fetch = () => new Promise((resolve) => { resolveRecFetch = resolve; });

        const recCtrl67 = new BrowserController();
        recCtrl67.isDisconnected = false;
        recCtrl67.trashMode = false;
        recCtrl67.recursiveSearch = true;
        recCtrl67.listUrlValue = '/api/list';
        recCtrl67.profileValue = 'default';
        recCtrl67.volumeValue = 'local';
        recCtrl67.pathValue = '';
        recCtrl67.typeFilterValue = 'all';
        recCtrl67.localeValue = 'en';
        recCtrl67.rawSearchQuery = 'report';
        recCtrl67.searchQuery = 'report';
        recCtrl67._recursiveSearchCache = new Map();
        recCtrl67.recursiveItems = [{ name: 'newer.txt', path: 'newer.txt', kind: 'file' }];
        recCtrl67.isRecursiveQueryReady = (q) => Boolean((q || '').trim());
        recCtrl67.setLoading = () => { };
        recCtrl67.expandCompactItems = (items) => items;
        let recRendered = 0;
        recCtrl67.applyClientView = () => { recRendered += 1; };
        recCtrl67.updatePerfBadge = () => { };

        const recPromise = navMod67.fetchRecursiveSearch(recCtrl67, undefined, true);
        recCtrl67.rawSearchQuery = 'report2026';
        recCtrl67.searchQuery = 'report2026';

        resolveRecFetch({
            ok: true,
            json: async () => ({ ok: true, items: [{ name: 'stale.txt', path: 'stale.txt', kind: 'file' }] }),
        });
        await recPromise;
        assert.equal(recCtrl67._recursiveSearchCache.size, 1, 'Completed response still warms _recursiveSearchCache for original query');
        assert.deepEqual(recCtrl67.recursiveItems, [{ name: 'newer.txt', path: 'newer.txt', kind: 'file' }], 'Drifted recursive response must not clobber recursiveItems');
        assert.equal(recRendered, 0, 'Drifted recursive response must not re-render stale items');
    } finally {
        globalThis.fetch = prevRecFetch;
    }
});

test('50. Sweep 68: fetchServerPage guards mid-flight recursiveSearch activation, toggleRecursiveSearch aborts active dir fetch, and failed pager fetchServerPage rolls back pageValue', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod68 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);

    // 1. fetchServerPage resolving after recursiveSearch flips ON (with matching search query) must not overwrite pageValue or render stale items
    const prevFetch = globalThis.fetch;
    try {
        let resolveP2;
        globalThis.fetch = () => new Promise((resolve) => { resolveP2 = resolve; });

        const spCtrl68 = new BrowserController();
        spCtrl68.isDisconnected = false;
        spCtrl68.trashMode = false;
        spCtrl68.recursiveSearch = false;
        spCtrl68.listUrlValue = '/api/list';
        spCtrl68.profileValue = 'default';
        spCtrl68.volumeValue = 'local';
        spCtrl68.pathValue = 'docs';
        spCtrl68.localeValue = 'en';
        spCtrl68.pageValue = 2;
        spCtrl68.perPageValue = 24;
        spCtrl68.sortByValue = 'name';
        spCtrl68.sortDirValue = 'asc';
        spCtrl68.typeFilterValue = 'all';
        spCtrl68.rawSearchQuery = 'invoice';
        spCtrl68.searchQuery = 'invoice';
        spCtrl68.dirRequestToken = 1;
        spCtrl68._serverPageCache = new Map();
        spCtrl68._serverPageEtags = new Map();
        spCtrl68.dirCache = new Map();
        spCtrl68.dirMeta = new Map();
        spCtrl68.dirEtags = new Map();
        spCtrl68.cacheKey = (v, p) => `${v}::${p}`;
        spCtrl68.cancelSearchTimers = () => { };
        spCtrl68.setLoading = () => { };
        spCtrl68.isRecursiveQueryReady = (q = spCtrl68.rawSearchQuery) => (q || '').trim().length >= 2;
        spCtrl68.expandCompactItems = (items) => items;
        let p2Rendered = 0;
        let perfUpdates = 0;
        spCtrl68.applyClientView = () => { p2Rendered += 1; };
        spCtrl68.updatePerfBadge = () => { perfUpdates += 1; };
        spCtrl68.showStatus = () => { };

        const p2Promise = navMod68.fetchServerPage(spCtrl68, 2, false);
        spCtrl68.recursiveSearch = true;
        spCtrl68.pageValue = 1;

        resolveP2({
            status: 200,
            ok: true,
            headers: { get: () => null },
            json: async () => ({ ok: true, page: 2, perPage: 24, total: 60, totalPages: 3, items: [{ name: 'p2.pdf', path: 'docs/p2.pdf', kind: 'file' }] }),
        });

        const p2Res = await p2Promise;
        assert.equal(p2Res, null, 'fetchServerPage must abort commit when recursiveSearch becomes active mid-flight even without search query drift');
        assert.equal(spCtrl68.pageValue, 1, 'pageValue must remain 1 when recursiveSearch was turned ON mid-flight');
        assert.equal(p2Rendered, 0, 'Stale Page 2 must not overwrite recursive search view');
        assert.equal(perfUpdates, 0, 'Stale Page 2 must not overwrite perf badge');
        assert.equal(spCtrl68._serverPageCache.size, 1, 'Completed Page 2 still caches cleanly under its non-recursive cache key');
        assert.equal(await navMod68.fetchServerPage(spCtrl68, 2, false), null, 'Cache hit in fetchServerPage must also bail out while recursiveSearch is active');

        // 2. toggleRecursiveSearch turning ON with queryReady aborts in-flight abortController and bumps dirRequestToken
        let dirAborted = false;
        let clearedDirLoading = 0;
        let recStarted = 0;
        const togCtrl68 = new BrowserController();
        togCtrl68.isDisconnected = false;
        togCtrl68.trashMode = false;
        togCtrl68.navRollbackBase = null;
        togCtrl68.recursiveSearch = false;
        togCtrl68.pageValue = 2;
        togCtrl68.dirRequestToken = 7;
        togCtrl68.abortController = { abort() { dirAborted = true; } };
        togCtrl68.setLoading = (on, scope) => { if (!on && scope === 'dir') { clearedDirLoading += 1; } };
        togCtrl68.cancelSearchTimers = () => { };
        togCtrl68.cancelRecursiveSearch = () => { };
        togCtrl68.ensureOverlayCssLoaded = () => { };
        togCtrl68.isRecursiveQueryReady = () => true;
        togCtrl68.fetchRecursiveSearch = () => { recStarted += 1; };

        await navMod68.toggleRecursiveSearch(togCtrl68);
        assert.equal(dirAborted, true, 'toggleRecursiveSearch ON must abort active dir fetch');
        assert.equal(togCtrl68.abortController, null);
        assert.equal(togCtrl68.dirRequestToken, 8, 'toggleRecursiveSearch ON must bump dirRequestToken when aborting dir fetch');
        assert.equal(clearedDirLoading, 1);
        assert.equal(recStarted, 1);
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 3. ensurePagerListeners rolls back optimistic ctrl.pageValue & jumpInput.value when fetchServerPage rejects/returns false
    const pagerEl68 = createFakeEl('div');
    const pagerHandlers68 = {};
    pagerEl68.addEventListener = (evt, fn) => { pagerHandlers68[evt] = fn; };
    pagerEl68.contains = () => true;
    const pageCtrl68 = new BrowserController();
    pageCtrl68.isDisconnected = false;
    pageCtrl68.trashMode = false;
    pageCtrl68.navRollbackBase = null;
    pageCtrl68.navToken = 1;
    pageCtrl68._filterActionToken = 0;
    pageCtrl68.pageValue = 1;
    pageCtrl68.totalPages = 5;
    pageCtrl68.hasPagerGroupTarget = true;
    pageCtrl68.pagerGroupTarget = pagerEl68;
    pageCtrl68.detachPagerListeners = () => { };
    pageCtrl68.ensureOverlayCssLoaded = () => { };
    pageCtrl68.uiIcon = () => '';
    pageCtrl68._cancelPendingTrashEnter = () => { };
    pageCtrl68.isServerPaginatedDirectory = () => true;
    pageCtrl68.parseLocalizedInt = (v) => parseInt(v, 10);
    pageCtrl68.formatNumber = (n) => String(n);
    const requestedPages = [];
    let nextPageResult = false;
    pageCtrl68.fetchServerPage = async (p) => {
        requestedPages.push(p);
        return nextPageResult;
    };

    navMod68.renderMultiPagePager(pageCtrl68, 1, 5);
    pagerHandlers68.click?.({ target: { closest: () => ({ disabled: false, dataset: { goPage: '2' } }) } });
    await Promise.resolve();
    await Promise.resolve();
    assert.deepEqual(requestedPages, [2]);
    assert.equal(pageCtrl68.pageValue, 1, 'Failed pager click fetchServerPage must roll back pageValue to 1');

    nextPageResult = true;
    pagerHandlers68.click?.({ target: { closest: () => ({ disabled: false, dataset: { goPage: '2' } }) } });
    await Promise.resolve();
    await Promise.resolve();
    assert.deepEqual(requestedPages, [2, 2], 'Clicking Page 2 again after failed fetch must retry fetchServerPage(2)');
    assert.equal(pageCtrl68.pageValue, 2);

    const jumpInput68 = { value: '4', isConnected: true };
    nextPageResult = false;
    pagerHandlers68.keydown?.({ isComposing: false, keyCode: 13, key: 'Enter', preventDefault() { }, target: { closest: () => jumpInput68 } });
    await Promise.resolve();
    await Promise.resolve();
    assert.deepEqual(requestedPages, [2, 2, 4]);
    assert.equal(pageCtrl68.pageValue, 2, 'Failed page-jump fetchServerPage must roll back pageValue');
    assert.equal(jumpInput68.value, '2', 'Failed page-jump fetchServerPage must restore jump input display value');
});

test('51. Sweep 69: chained pager clicks/jumps roll back to original rendered page and recursive-search transitions abort dir fetches & suppress serverPage error banners', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod69 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const inspMod69 = await import(pathToFileURL(path.join(assetsDir, 'js/inspector_module.js')).href);

    // 1. Chained rapid server-paginated page clicks (1 -> 2 aborted -> 3 fails) roll back to rendered Page 1
    const pagerEl69 = createFakeEl('div');
    const pagerHandlers69 = {};
    pagerEl69.addEventListener = (evt, fn) => { pagerHandlers69[evt] = fn; };
    pagerEl69.contains = () => true;
    const chainCtrl = new BrowserController();
    chainCtrl.isDisconnected = false;
    chainCtrl.trashMode = false;
    chainCtrl.navRollbackBase = null;
    chainCtrl.navToken = 1;
    chainCtrl._filterActionToken = 0;
    chainCtrl.pageValue = 1;
    chainCtrl.totalPages = 5;
    chainCtrl.hasPagerGroupTarget = true;
    chainCtrl.pagerGroupTarget = pagerEl69;
    chainCtrl.detachPagerListeners = () => { };
    chainCtrl.ensureOverlayCssLoaded = () => { };
    chainCtrl.uiIcon = () => '';
    chainCtrl._cancelPendingTrashEnter = () => { };
    chainCtrl.isServerPaginatedDirectory = () => true;
    chainCtrl.parseLocalizedInt = (v) => parseInt(v, 10);
    chainCtrl.formatNumber = (n) => String(n);

    const pendingPageResolvers = new Map();
    const calledPages = [];
    chainCtrl.fetchServerPage = (p) => {
        calledPages.push(p);
        return new Promise((resolve) => { pendingPageResolvers.set(`${p}#${calledPages.length}`, resolve); });
    };

    navMod69.renderMultiPagePager(chainCtrl, 1, 5);
    pagerHandlers69.click?.({ target: { closest: () => ({ disabled: false, dataset: { goPage: '2' } }) } });
    assert.equal(chainCtrl.pageValue, 2);
    pagerHandlers69.click?.({ target: { closest: () => ({ disabled: false, dataset: { goPage: '3' } }) } });
    assert.equal(chainCtrl.pageValue, 3);

    // Page 2 aborted (null), then Page 3 fails (false)
    pendingPageResolvers.get('2#1')?.(null);
    await Promise.resolve();
    pendingPageResolvers.get('3#2')?.(false);
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(chainCtrl.pageValue, 1, 'Chained failed Page 3 must roll back to original rendered Page 1, not uncommitted Page 2');

    // Clicking Page 2 now works cleanly (not wedged!)
    pagerHandlers69.click?.({ target: { closest: () => ({ disabled: false, dataset: { goPage: '2' } }) } });
    assert.deepEqual(calledPages, [2, 3, 2]);
    pendingPageResolvers.get('2#3')?.(true);
    await Promise.resolve();
    assert.equal(chainCtrl.pageValue, 2);

    // Chained Enter page jumps (2 -> 3 aborted -> 4 fails -> rolls back to 2 & jumpInput '2')
    const jump69 = { value: '3', isConnected: true };
    pagerHandlers69.keydown?.({ isComposing: false, keyCode: 13, key: 'Enter', preventDefault() { }, target: { closest: () => jump69 } });
    jump69.value = '4';
    pagerHandlers69.keydown?.({ isComposing: false, keyCode: 13, key: 'Enter', preventDefault() { }, target: { closest: () => jump69 } });
    pendingPageResolvers.get('3#4')?.(null);
    await Promise.resolve();
    pendingPageResolvers.get('4#5')?.(false);
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(chainCtrl.pageValue, 2, 'Chained failed jump must roll back to last committed Page 2');
    assert.equal(jump69.value, '2', 'Chained failed jump must restore jumpInput to last committed Page 2');

    // 2. fetchServerPage HTTP 500 and catch reject suppress error banners when recursiveSearch is ready
    const prevFetch69 = globalThis.fetch;
    try {
        let statusCalls69 = 0;
        const makeSpCtrl = () => {
            const c = new BrowserController();
            c.isDisconnected = false;
            c.trashMode = false;
            c.recursiveSearch = false;
            c.listUrlValue = '/api/list';
            c.profileValue = 'default';
            c.volumeValue = 'local';
            c.pathValue = 'docs';
            c.localeValue = 'en';
            c.pageValue = 2;
            c.perPageValue = 24;
            c.sortByValue = 'name';
            c.sortDirValue = 'asc';
            c.typeFilterValue = 'all';
            c.rawSearchQuery = 'invoice';
            c.searchQuery = 'invoice';
            c.dirRequestToken = 1;
            c.cancelSearchTimers = () => { };
            c.setLoading = () => { };
            c.isRecursiveQueryReady = (q = c.rawSearchQuery) => (q || '').trim().length >= 2;
            c.showStatus = () => { statusCalls69 += 1; };
            return c;
        };

        let res500;
        globalThis.fetch = () => new Promise((r) => { res500 = r; });
        const c500 = makeSpCtrl();
        const p500 = navMod69.fetchServerPage(c500, 2, true);
        c500.recursiveSearch = true;
        res500({ status: 500, ok: false, headers: { get: () => null }, json: async () => ({ ok: false, error: 'boom' }) });
        assert.equal(await p500, null);
        assert.equal(statusCalls69, 0, 'HTTP 500 on abandoned fetchServerPage must not flash error banner over active recursive search');

        let rejErr;
        globalThis.fetch = () => new Promise((_, rej) => { rejErr = rej; });
        const cNet = makeSpCtrl();
        const pNet = navMod69.fetchServerPage(cNet, 2, true);
        cNet.recursiveSearch = true;
        rejErr(new Error('offline'));
        assert.equal(await pNet, null);
        assert.equal(statusCalls69, 0, 'Network error on abandoned fetchServerPage must not flash error banner over active recursive search');
    } finally {
        globalThis.fetch = prevFetch69;
    }

    // 3. onSearchInput, setTypeFilter, and inspector tag click abort in-flight abortController when entering ready recursive search
    const makeAbortCtrl = () => {
        const c = new BrowserController();
        c.isDisconnected = false;
        c.trashMode = false;
        c.navRollbackBase = null;
        c.recursiveSearch = true;
        c.dirRequestToken = 10;
        c.abortedCount = 0;
        c.clearedDir = 0;
        c.abortController = { abort() { c.abortedCount += 1; } };
        c.setLoading = (on, scope) => { if (!on && scope === 'dir') { c.clearedDir += 1; } };
        c.cancelSearchTimers = () => { };
        c.cancelRecursiveSearch = () => { };
        c.isRecursiveQueryReady = (q = c.rawSearchQuery) => (q || '').trim().length >= 2;
        c.foldSearch = (s) => String(s).toLowerCase();
        c.fetchRecursiveSearch = () => { };
        c.getCapabilities = () => ({ showSearch: true, showTypeFilter: true });
        return c;
    };

    const sCtrl = makeAbortCtrl();
    await navMod69.onSearchInput(sCtrl, 'invoice');
    if (sCtrl.recursiveTimer) { clearTimeout(sCtrl.recursiveTimer); sCtrl.recursiveTimer = null; }
    assert.equal(sCtrl.abortedCount, 1, 'onSearchInput entering ready recursive search must abort in-flight dir/page request');
    assert.equal(sCtrl.dirRequestToken, 11);
    assert.equal(sCtrl.clearedDir, 1);

    const tCtrl = makeAbortCtrl();
    tCtrl.rawSearchQuery = 'invoice';
    tCtrl.searchQuery = 'invoice';
    await navMod69.setTypeFilter(tCtrl, 'image');
    assert.equal(tCtrl.abortedCount, 1, 'setTypeFilter entering ready recursive search must abort in-flight dir/page request');
    assert.equal(tCtrl.dirRequestToken, 11);

    const inspEl69 = createFakeEl('div');
    const inspHandlers69 = {};
    inspEl69.addEventListener = (evt, fn) => { inspHandlers69[evt] = fn; };
    inspEl69.contains = () => true;
    const iCtrl = makeAbortCtrl();
    iCtrl.element = createFakeEl('div');
    iCtrl.hasInspectorTarget = true;
    iCtrl.inspectorTarget = inspEl69;
    iCtrl.inspectorPanelTarget = inspEl69;
    iCtrl.hasInspectorPanelTarget = true;
    iCtrl.uiIcon = () => '';
    iCtrl.t = (k) => k;
    iCtrl.escapeHtml = (s) => String(s);
    iCtrl.escapeAttr = (s) => String(s);
    iCtrl.formatBytes = (b) => `${b} B`;
    iCtrl.formatDate = () => '';
    iCtrl.syncInspector = () => { };
    iCtrl._cancelPendingTrashEnter = () => { };
    inspMod69.renderInspectorPanel(iCtrl, ['a.png'], { path: 'a.png', name: 'a.png', kind: 'file', meta: { tags: ['urgent'] }, lastModified: 0 });
    await inspHandlers69.click?.({
        target: {
            closest(sel) {
                if (typeof sel === 'string' && sel.includes('[data-insp-filter-tag]')) {
                    return { hasAttribute: (a) => a === 'data-insp-filter-tag', dataset: { inspFilterTag: 'urgent' } };
                }
                return null;
            },
        },
    });
    assert.equal(iCtrl.abortedCount, 1, 'Inspector tag filter entering ready recursive search must abort in-flight dir/page request');
    assert.equal(iCtrl.dirRequestToken, 11);
});

test('52. Sweep 70: navigateTo dirCache fast-path starts deferred recursive search only when ready and not already active', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod70 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);

    const makeNavFastPathCtrl = () => {
        const c = new BrowserController();
        c.isDisconnected = false;
        c.trashMode = false;
        c.navToken = 1;
        c.dirRequestToken = 0;
        c.abortController = null;
        c.navRollbackBase = null;
        c.volumeValue = 'local';
        c.volumeLabelValue = 'Local';
        c.pathValue = '';
        c.pageValue = 1;
        c.perPageValue = 24;
        c.sortByValue = 'name';
        c.sortDirValue = 'asc';
        c.typeFilterValue = 'all';
        c.searchQuery = '';
        c.rawSearchQuery = 'invoice';
        c.recursiveSearch = true;
        c.recursiveItems = null;
        c.searchAbortController = null;
        c.history = [{ volume: 'local', path: '' }];
        c.historyIndex = 0;
        c.selectedMap = new Map();
        c._prevSelectedPaths = new Set();
        c.expandedFolders = new Set();
        c.hasSearchInputTarget = false;
        c.hasVolumeSelectTarget = false;
        c.hasSidebarTarget = false;
        c.dirCache = new Map();
        c.dirMeta = new Map();
        c.cacheKey = (v, p) => `${v}::${p}`;
        c.dirCache.set('local::docs', [{ name: 'a.pdf', path: 'docs/a.pdf', kind: 'file' }]);
        c.dirMeta.set('local::docs', { serverPaginated: false });
        c.getCapabilities = () => ({ showFolderTree: false });
        c.setLoading = () => { };
        c.syncTrashButton = () => { };
        c.syncTrashToolbarState = () => { };
        c.syncNavButtons = () => { };
        c.persistLastLocation = () => { };
        c.buildBreadcrumbs = (p) => [{ label: p || 'Root', path: p }];
        c.renderBreadcrumbs = () => { };
        c.updatePerfBadge = () => { };
        c.applyClientView = () => { };
        c.renderSidebarTree = () => { };
        c.syncActiveTreeNode = () => { };
        c.isRecursiveQueryReady = (q = c.rawSearchQuery) => (q || '').trim().length >= 2;
        c.recFetchCount = 0;
        c.fetchRecursiveSearch = () => { c.recFetchCount += 1; };
        return c;
    };

    // Case A: dirCache fast-path during ready recursive search without active search request triggers fetchRecursiveSearch()
    const ctrlA = makeNavFastPathCtrl();
    const resA = await navMod70.navigateTo(ctrlA, 'docs', 'local', false, { persistLocation: false }, 1, false);
    assert.equal(resA, true);
    assert.equal(ctrlA.recFetchCount, 1, 'navigateTo dirCache fast-path must trigger fetchRecursiveSearch when recursiveItems is null and no search is in flight');

    // Case B: recursiveSearch turned ON while awaiting _prefetchInFlight before dirCache fast-path also triggers fetchRecursiveSearch()
    const ctrlB = makeNavFastPathCtrl();
    ctrlB.dirCache.clear();
    ctrlB.recursiveSearch = false;
    let resolvePrefetch;
    ctrlB._prefetchInFlight = new Map([['local::docs', new Promise((r) => { resolvePrefetch = r; })]]);
    const navPromiseB = navMod70.navigateTo(ctrlB, 'docs', 'local', false, { persistLocation: false }, 1, false);
    ctrlB.dirCache.set('local::docs', [{ name: 'a.pdf', path: 'docs/a.pdf', kind: 'file' }]);
    ctrlB.recursiveSearch = true;
    resolvePrefetch();
    const resB = await navPromiseB;
    assert.equal(resB, true);
    assert.equal(ctrlB.recFetchCount, 1, 'navigateTo resuming from _prefetchInFlight into dirCache fast-path must trigger fetchRecursiveSearch enabled mid-flight');

    // Case C: Already-fetched recursiveItems or in-flight searchAbortController must not double-trigger fetchRecursiveSearch()
    const ctrlC = makeNavFastPathCtrl();
    ctrlC.recursiveItems = [];
    await navMod70.navigateTo(ctrlC, 'docs', 'local', false, { persistLocation: false }, 1, false);
    assert.equal(ctrlC.recFetchCount, 0);

    const ctrlD = makeNavFastPathCtrl();
    ctrlD.searchAbortController = { abort() { } };
    await navMod70.navigateTo(ctrlD, 'docs', 'local', false, { persistLocation: false }, 1, false);
    assert.equal(ctrlD.recFetchCount, 0);
});

test('53. Sweep 71: _cancelPendingTrashEnter preserves committed trashMode fetchTrash during sortByColumn and toggleRecursiveSearch', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const trashMod71 = await import(pathToFileURL(path.join(assetsDir, 'js/trash_module.js')).href);
    const navMod71 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);

    const prevFetch71 = globalThis.fetch;
    try {
        // 1. While fetchTrash() is in-flight after enterTrashMode() commits trashMode=true, _pendingTrashEnter stays true (Tests 28/39),
        //    yet sortByColumn & toggleRecursiveSearch MUST NOT abort trashAbortController.
        const ctrl = new BrowserController();
        ctrl.isDisconnected = false;
        ctrl.trashMode = false;
        ctrl.navToken = 1;
        ctrl.dirRequestToken = 1;
        ctrl.profileValue = 'default';
        ctrl.volumeValue = 'local';
        ctrl.pathValue = 'docs';
        ctrl.localeValue = 'en';
        ctrl.trashUrlValue = '/api/trash';
        ctrl.recursiveSearch = true;
        ctrl.searchQuery = 'inv';
        ctrl.rawSearchQuery = 'inv';
        ctrl.recursiveItems = [{ name: 'inv.pdf', path: 'docs/inv.pdf', kind: 'file' }];
        ctrl.selectedMap = new Map();
        ctrl._prevSelectedPaths = new Set();
        ctrl.history = [{ volume: 'local', path: 'docs' }];
        ctrl.historyIndex = 0;
        ctrl.hasPaginationBarTarget = false;
        ctrl.hasContentAreaTarget = true;
        ctrl.contentAreaTarget = createFakeEl('div');
        ctrl.getCapabilities = () => ({ trashEnabled: true, showSearch: true, trashRestore: true, trashPurge: true });
        ctrl.hideContextMenu = () => { };
        ctrl.closeLightbox = () => { };
        ctrl.closeModal = () => { };
        ctrl.closeSettingsPopover = () => { };
        ctrl.hideDropOverlay = () => { };
        ctrl.cancelSearchTimers = () => { };
        ctrl.cancelRecursiveSearch = () => { };
        ctrl.isMobileSidebarOpen = () => false;
        ctrl.setLoading = () => { };
        ctrl.syncTrashUi = () => { };
        ctrl.syncNavButtons = () => { };
        ctrl.ensureDelegatedSurfaceListeners = () => { };
        ctrl.isRtl = () => false;
        ctrl.t = (k) => k;
        ctrl.escapeHtml = (s) => String(s);
        ctrl.escapeAttr = (s) => String(s);
        ctrl.formatDate = () => '2026-12-05';
        ctrl.formatBytes = (b) => `${b} B`;
        ctrl.formatNumber = (n) => String(n);
        ctrl.uiIcon = () => '';
        ctrl.showStatus = () => { };
        ctrl.loadTrashModule = async () => trashMod71;
        ctrl.loadNavigationAsyncModule = async () => navMod71;

        let resolveTrashFetch;
        let trashSignalAborted = false;

        globalThis.fetch = (_url, opts) => new Promise((resolve) => {
            opts?.signal?.addEventListener?.('abort', () => { trashSignalAborted = true; });
            resolveTrashFetch = resolve;
        });

        const trashEnterPromise = ctrl.toggleTrash();
        await Promise.resolve();
        await Promise.resolve();

        assert.equal(ctrl.trashMode, true, 'enterTrashMode must switch trashMode synchronously');
        assert.equal(ctrl._pendingTrashEnter, true, '_pendingTrashEnter stays true while enterTrashMode awaits fetchTrash');

        await ctrl.sortByColumn({ currentTarget: { dataset: { sortCol: 'name' } } });
        assert.equal(trashSignalAborted, false, 'sortByColumn during in-flight fetchTrash must not abort Trash load');

        await ctrl.toggleRecursiveSearch();
        assert.equal(ctrl.recursiveSearch, false);
        assert.equal(trashSignalAborted, false, 'toggleRecursiveSearch during in-flight fetchTrash must not abort Trash load');
        assert.equal(ctrl.trashMode, true);

        resolveTrashFetch({
            status: 200,
            ok: true,
            json: async () => ({
                ok: true,
                entries: [{ id: 't1', name: 'old.pdf', originalPath: 'docs/old.pdf', size: 120, deletedAt: 1700000000, isFolder: false }],
            }),
        });
        await trashEnterPromise;
        assert.equal(ctrl._pendingTrashEnter, false, '_pendingTrashEnter resets in finally after enterTrashMode settles');
        assert.match(ctrl.contentAreaTarget.innerHTML, /old\.pdf/, 'Completed Trash fetch must render normally after blocked sort/search actions');

        // 2. While loadTrashModule() is still pending (_pendingTrashEnter === true, trashMode === false), _cancelPendingTrashEnter STILL cancels speculative prefetch
        const coldCtrl = new BrowserController();
        coldCtrl.isDisconnected = false;
        coldCtrl.trashMode = false;
        coldCtrl.navToken = 1;
        coldCtrl.profileValue = 'default';
        coldCtrl.volumeValue = 'local';
        coldCtrl.localeValue = 'en';
        coldCtrl.trashUrlValue = '/api/trash';
        coldCtrl.getCapabilities = () => ({ trashEnabled: true });
        coldCtrl.hideContextMenu = () => { };
        coldCtrl.closeLightbox = () => { };
        coldCtrl.closeModal = () => { };
        coldCtrl.closeSettingsPopover = () => { };
        coldCtrl.hideDropOverlay = () => { };
        coldCtrl.cancelSearchTimers = () => { };
        coldCtrl.cancelRecursiveSearch = () => { };
        coldCtrl.isMobileSidebarOpen = () => false;
        coldCtrl.setLoading = () => { };

        let resolveLazyMod;
        let coldPrefetchAborted = false;
        let enterCalls = 0;
        coldCtrl.loadTrashModule = () => new Promise((r) => { resolveLazyMod = r; });
        globalThis.fetch = (_url, opts) => {
            opts?.signal?.addEventListener?.('abort', () => { coldPrefetchAborted = true; });
            return new Promise(() => { });
        };

        const coldPromise = coldCtrl.toggleTrash();
        assert.equal(coldCtrl._pendingTrashEnter, true);
        coldCtrl._cancelPendingTrashEnter();
        assert.equal(coldCtrl._pendingTrashEnter, false);
        assert.equal(coldPrefetchAborted, true, 'Cancelling before module loads must still abort cold prefetch');
        resolveLazyMod({ enterTrashMode: async () => { enterCalls += 1; } });
        await coldPromise;
        assert.equal(enterCalls, 0);
    } finally {
        globalThis.fetch = prevFetch71;
    }
});

test('54. Sweep 72: completeFetchDirectory handles follow-up fetchServerPage null/false safely and cold _callFilterNav keeps type/search/recursive state synced', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod72 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);

    const makeNavCtrl = (nextPageResult, responseStatus = 200) => {
        const c = new BrowserController();
        c.isDisconnected = false;
        c.trashMode = false;
        c.navToken = 1;
        c.dirRequestToken = 1;
        c.navRollbackBase = null;
        c.volumeValue = 'local';
        c.volumeLabelValue = 'Local';
        c.pathValue = '';
        c.pageValue = 1;
        c.perPageValue = 24;
        c.sortByValue = 'size';
        c.sortDirValue = 'asc';
        c.typeFilterValue = 'all';
        c.rawSearchQuery = '';
        c.searchQuery = '';
        c.recursiveSearch = false;
        c.showTreeValue = true;
        c.hasSidebarTarget = true;
        c.sidebarTarget = createFakeEl('aside');
        c.hasVolumeSelectTarget = false;
        c.hasSearchInputTarget = false;
        c.history = [{ volume: 'local', path: '' }];
        c.historyIndex = 0;
        c.selectedMap = new Map();
        c._prevSelectedPaths = new Set();
        c.expandedFolders = new Set();
        c.dirCache = new Map();
        c.dirMeta = new Map();
        c.treeCache = new Map([['local', []]]);
        c.cacheKey = (v, p) => `${v}::${p}`;
        c.persisted = [];
        c.treeRefreshes = 0;
        c.getCapabilities = () => ({ showFolderTree: true });
        c.setLoading = () => { };
        c.syncTrashButton = () => { };
        c.syncTrashToolbarState = () => { };
        c.syncNavButtons = () => { };
        c.persistLastLocation = (v, p) => { c.persisted.push(`${v}::${p}`); };
        c.buildBreadcrumbs = (p) => [{ label: p || 'Root', path: p }];
        c.renderBreadcrumbs = () => { };
        c.updatePerfBadge = () => { };
        c.applyClientView = () => { };
        c.renderSidebarTree = () => { };
        c.syncActiveTreeNode = () => { };
        c.isRecursiveQueryReady = () => false;
        c.refreshFullTree = async () => { c.treeRefreshes += 1; c.treeCache.set(c.volumeValue, []); };
        c._commitDirectoryData = (data, _res, opts) => {
            const resolvedVol = data.volume || opts.fallbackVol;
            const resolvedPath = data.path || '';
            const k = c.cacheKey(resolvedVol, resolvedPath);
            c.dirCache.set(k, data.items || []);
            c.dirMeta.set(k, {
                serverPaginated: Boolean(data.serverPaginated),
                sortBy: opts.sortBy,
                sortDir: opts.sortDir,
                perPage: opts.perPage,
                typeFilter: 'all',
                search: '',
                page: 1,
            });
            return { resolvedVol, resolvedPath, pageNum: 1, includedTree: Boolean(data.includedTree) };
        };
        c.fetchServerPage = async () => nextPageResult;
        c.fetchDirectory = async (vol, p, silent, serverRefresh, allowFallback, includeTree, persistLocation) => {
            const payload = {
                ok: true,
                volume: vol,
                volumeLabel: 'S3',
                path: p,
                serverPaginated: true,
                filterApplied: false,
                includedTree: false,
                items: [{ name: 'a.txt', path: 'a.txt', kind: 'file' }],
            };
            const fetchPromise = Promise.resolve({
                status: responseStatus,
                ok: responseStatus === 200,
                headers: { get: () => null },
                json: async () => payload,
            });
            if (responseStatus === 304) {
                const key304 = c.cacheKey(vol, p);
                c.dirCache.set(key304, [{ name: 'a.txt', path: 'a.txt', kind: 'file' }]);
                c.dirMeta.set(key304, {
                    serverPaginated: true,
                    sortBy: 'name',
                    sortDir: 'asc',
                    perPage: 24,
                    typeFilter: 'all',
                    search: '',
                    page: 1,
                });
            }
            return navMod72.completeFetchDirectory(c, fetchPromise, null, {
                volume: vol,
                path: p,
                silent,
                expectedCacheKey: c.cacheKey(vol, p),
                activeType: 'all',
                activeSearch: '',
                sortBy: 'name',
                sortDir: 'asc',
                perPage: 24,
                requestToken: 1,
                persistLocation,
                serverRefresh,
                allowFallback,
                includeTree,
            });
        };
        return c;
    };

    // 1. 200 branch: superseded follow-up fetchServerPage (null within same navToken) keeps sidebar tree sync + location persist
    const ctrl200Null = makeNavCtrl(null, 200);
    const res200Null = await navMod72.navigateTo(ctrl200Null, '', 's3', false, {}, 1, false);
    assert.equal(res200Null, true);
    assert.equal(ctrl200Null.volumeValue, 's3');
    assert.deepEqual(ctrl200Null.persisted, ['s3::'], '200 + fetchServerPage null in same navToken must persist committed location');
    assert.equal(ctrl200Null.treeRefreshes, 1, '200 + fetchServerPage null in same navToken must not skip sidebar tree sync');

    // 2. 200 branch: failed follow-up fetchServerPage (false) rolls back without persisting failed location
    const ctrl200Fail = makeNavCtrl(false, 200);
    const res200Fail = await navMod72.navigateTo(ctrl200Fail, '', 's3', false, {}, 1, false);
    assert.equal(res200Fail, false);
    assert.equal(ctrl200Fail.volumeValue, 'local', 'Failed follow-up fetchServerPage must roll back to previous volume');
    assert.deepEqual(ctrl200Fail.persisted, [], 'Failed follow-up fetchServerPage must never persist rolled-back location');

    // 3. 304 branch: null keeps tree sync + persists; false rolls back without persisting
    const ctrl304Null = makeNavCtrl(null, 304);
    const res304Null = await navMod72.navigateTo(ctrl304Null, 'folder', 's3', true, {}, 1, false);
    assert.equal(res304Null, true);
    assert.deepEqual(ctrl304Null.persisted, ['s3::folder']);
    assert.equal(ctrl304Null.treeRefreshes, 1);

    const ctrl304Fail = makeNavCtrl(false, 304);
    const res304Fail = await navMod72.navigateTo(ctrl304Fail, 'folder', 's3', true, {}, 1, false);
    assert.equal(res304Fail, false);
    assert.equal(ctrl304Fail.volumeValue, 'local');
    assert.deepEqual(ctrl304Fail.persisted, []);

    // 4. Cold _callFilterNav: superseded setTypeFilter, onSearchInput, and toggleRecursiveSearch keep controller state synced
    const cold = new BrowserController();
    cold.isDisconnected = false;
    cold.trashMode = false;
    cold.typeFilterValue = 'all';
    cold.rawSearchQuery = '';
    cold.searchQuery = '';
    cold.recursiveSearch = false;
    cold.pageValue = 3;
    cold.sortByValue = 'name';
    cold.sortDirValue = 'asc';
    cold._navigationAsyncModule = null;
    cold.isServerPaginatedDirectory = () => false;
    cold.applyClientView = () => { };
    let resolveColdMod;
    cold.loadNavigationAsyncModule = () => new Promise((r) => { resolveColdMod = r; });

    const pType = cold.setTypeFilter({ currentTarget: { value: 'image' } });
    assert.equal(cold.typeFilterValue, 'image', 'setTypeFilter must update typeFilterValue synchronously before async module resolves');
    cold.toggleSortDir(); // supersedes token from setTypeFilter
    resolveColdMod({
        setTypeFilter: async () => { },
        onSearchInput: async () => { },
        toggleRecursiveSearch: async () => { },
    });
    await pType;
    assert.equal(cold.typeFilterValue, 'image', 'Superseded cold setTypeFilter must retain image selection');

    let resolveColdMod2;
    cold._navigationAsyncModule = null;
    cold.loadNavigationAsyncModule = () => new Promise((r) => { resolveColdMod2 = r; });
    const pSearch = cold.onSearchInput({ currentTarget: { value: 'invoice' } });
    assert.equal(cold.rawSearchQuery, 'invoice');
    assert.equal(cold.searchQuery, 'invoice');
    cold.setSortBy({ currentTarget: { value: 'size' } }); // supersedes token from onSearchInput
    resolveColdMod2({
        setTypeFilter: async () => { },
        onSearchInput: async () => { },
        toggleRecursiveSearch: async () => { },
    });
    await pSearch;
    assert.equal(cold.rawSearchQuery, 'invoice', 'Superseded cold onSearchInput must retain rawSearchQuery');
    assert.equal(cold.searchQuery, 'invoice', 'Superseded cold onSearchInput must retain searchQuery');

    let resolveColdMod3;
    cold._navigationAsyncModule = null;
    cold.loadNavigationAsyncModule = () => new Promise((r) => { resolveColdMod3 = r; });
    const pRec = cold.toggleRecursiveSearch();
    assert.equal(cold.recursiveSearch, true, 'toggleRecursiveSearch must toggle recursiveSearch synchronously');
    cold.toggleSortDir(); // supersedes toggleRecursiveSearch
    resolveColdMod3({
        setTypeFilter: async () => { },
        onSearchInput: async () => { },
        toggleRecursiveSearch: async () => { },
    });
    await pRec;
    assert.equal(cold.recursiveSearch, true, 'Superseded cold toggleRecursiveSearch must retain recursiveSearch state');
});

test('55. Sweep 73: sort/limit actions superseding cold search/recursive-search start deferred fetchRecursiveSearch instead of rendering stale local items', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod73 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);

    const makeColdRecCtrl = () => {
        const c = new BrowserController();
        c.isDisconnected = false;
        c.trashMode = false;
        c.navRollbackBase = null;
        c.listUrlValue = '/api/list';
        c.recursiveSearch = false;
        c.recursiveItems = null;
        c.rawSearchQuery = '';
        c.searchQuery = '';
        c.searchAbortController = null;
        c.recursiveTimer = null;
        c.dirRequestToken = 5;
        c.sortByValue = 'name';
        c.sortDirValue = 'asc';
        c.perPageValue = 24;
        c._navigationAsyncModule = null;
        let dirAborted = false;
        c.abortController = { abort() { dirAborted = true; } };
        c._dirAborted = () => dirAborted;
        c.clearSpinnerCalls = 0;
        c.setLoading = (on, scope) => { if (!on && scope === 'dir') { c.clearSpinnerCalls += 1; } };
        c.ensureOverlayCssLoaded = () => { };
        c.syncSortDirButton = () => { };
        c.recFetchCount = 0;
        c.clientViewCount = 0;
        c.fetchRecursiveSearch = () => { c.recFetchCount += 1; };
        c.applyClientView = () => { c.clientViewCount += 1; };
        c.getCapabilities = () => ({ showSort: true, showSearch: true });
        c.hasSortBySelectTarget = false;
        return c;
    };

    // 1. Cold onSearchInput + toggleRecursiveSearch superseded by toggleSortDir, setSortBy, setPerPage
    for (const triggerSortOrLimit of [
        (c) => c.toggleSortDir(),
        (c) => c.setSortBy({ currentTarget: { value: 'size' } }),
        (c) => c.setPerPage({ currentTarget: { value: '48' } }),
        (c) => navMod73.sortByColumn(c, 'date'),
    ]) {
        const c = makeColdRecCtrl();
        const resolvers = [];
        c.loadNavigationAsyncModule = () => new Promise((r) => { resolvers.push(r); });

        const p1 = c.onSearchInput({ currentTarget: { value: 'report' } });
        const p2 = c.toggleRecursiveSearch();
        triggerSortOrLimit(c);

        assert.equal(c.recursiveSearch, true);
        assert.equal(c.rawSearchQuery, 'report');
        assert.equal(c._dirAborted(), true, 'Must abort in-flight dir request when starting deferred recursive search');
        assert.equal(c.dirRequestToken, 6);
        assert.equal(c.clearSpinnerCalls, 1);
        assert.equal(c.recFetchCount, 1, 'Sort/limit superseding cold recursive transition must trigger fetchRecursiveSearch');
        assert.equal(c.clientViewCount, 0, 'Must not flash stale local-only applyClientView before recursive results arrive');

        const stubMod = {
            onSearchInput: async () => { },
            toggleRecursiveSearch: async () => { },
            sortByColumn: () => { },
        };
        resolvers.forEach((r) => r(stubMod));
        await Promise.all([p1, p2]);
    }

    // 2. When recursiveItems is already populated ([]), toggleSortDir sorts locally via applyClientView without re-fetching
    const alreadyFetched = makeColdRecCtrl();
    alreadyFetched.recursiveSearch = true;
    alreadyFetched.rawSearchQuery = 'report';
    alreadyFetched.searchQuery = 'report';
    alreadyFetched.recursiveItems = [];
    alreadyFetched.abortController = null;
    alreadyFetched.toggleSortDir();
    assert.equal(alreadyFetched.recFetchCount, 0);
    assert.equal(alreadyFetched.clientViewCount, 1);
});

test('56. Sweep 76: onDialogOpened resets treeSearchQuery and sidebar input, and onTurboBeforeCache/connect clear search and tree search inputs', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod76 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);

    // 1. onDialogOpened clears stale treeSearchQuery & treeSearchWrapTarget.value and re-renders unfiltered sidebar on same volume
    const ctrl = new BrowserController();
    ctrl.isDisconnected = false;
    ctrl._dialogOpenToken = 1;
    ctrl.trashMode = false;
    ctrl._pendingTrashEnter = false;
    ctrl.volumeValue = 'local';
    ctrl.pathValue = 'docs';
    ctrl.typeFilterValue = 'all';
    ctrl.rememberLastDirValue = true;
    ctrl.searchQuery = '';
    ctrl.rawSearchQuery = '';
    ctrl.treeSearchQuery = 'invoices';
    ctrl._sidebarTreeRendered = true;
    ctrl.hasSearchInputTarget = true;
    ctrl.searchInputTarget = { value: '' };
    ctrl.hasTreeSearchWrapTarget = true;
    ctrl.treeSearchWrapTarget = { value: 'invoices' };
    ctrl.hasRecursiveSearchBtnTarget = false;
    ctrl.hasTypeFiltersTarget = false;
    ctrl.dirCache = new Map([['local::docs', []]]);
    ctrl.dirMeta = new Map();
    ctrl.treeCache = new Map([['local', [{ name: 'docs', path: 'docs', parent: '' }]]]);
    ctrl.selectedMap = new Map();
    ctrl._prevSelectedPaths = new Set();
    ctrl.cacheKey = (v, p) => `${v}::${p}`;
    let treeRenderCalls = 0;
    ctrl.renderSidebarTree = (allowFetch) => {
        if (allowFetch === false) {
            treeRenderCalls += 1;
        }
    };
    ctrl.applyClientView = () => { };
    ctrl.syncTrashToolbarState = () => { };
    ctrl.updatePerfBadge = () => { };
    ctrl.cancelSearchTimers = () => { };
    ctrl.cancelRecursiveSearch = () => { };
    ctrl.getCapabilities = () => ({ showFolderTree: true });
    ctrl.listUrlValue = '/api/list';

    await navMod76.onDialogOpened(ctrl, { detail: { profile: 'default', volume: 'local', path: 'docs' } }, 1);
    assert.equal(ctrl.treeSearchQuery, '', 'onDialogOpened must clear stale treeSearchQuery');
    assert.equal(ctrl.treeSearchWrapTarget.value, '', 'onDialogOpened must clear treeSearchWrapTarget.value');
    assert.equal(ctrl._sidebarTreeRendered, false, 'onDialogOpened must invalidate _sidebarTreeRendered when clearing tree filter');
    assert.equal(treeRenderCalls, 1, 'onDialogOpened must re-render unfiltered sidebar tree on same-volume reopen');

    // 2. onTurboBeforeCache & connect clear search/tree input DOM values & timers
    const turboCtrl = new BrowserController();
    turboCtrl.isDisconnected = false;
    turboCtrl.hasSpinnerTarget = false;
    turboCtrl.hasSettingsPopoverTarget = false;
    turboCtrl.hasStatusBannerTarget = false;
    turboCtrl.hasBulkBarTarget = false;
    turboCtrl.hasClipboardBarTarget = false;
    turboCtrl.hasUploadQueueTarget = false;
    turboCtrl.hasRecursiveSearchBtnTarget = false;
    turboCtrl.hasSearchInputTarget = true;
    turboCtrl.searchInputTarget = { value: 'logo' };
    turboCtrl.hasTreeSearchWrapTarget = true;
    turboCtrl.treeSearchWrapTarget = { value: '2026' };
    turboCtrl.isMobileViewport = () => false;
    turboCtrl.hideDropOverlay = () => { };
    turboCtrl.hideContextMenu = () => { };
    turboCtrl.closeLightbox = () => { };
    turboCtrl.closeModal = () => { };
    turboCtrl.closeSettingsPopover = () => { };
    turboCtrl.cancelSearchTimers = () => { };
    turboCtrl.cancelRecursiveSearch = () => { };
    turboCtrl.recursiveSearch = true;
    turboCtrl.searchQuery = 'logo';
    turboCtrl.rawSearchQuery = 'logo';
    turboCtrl.treeSearchQuery = '2026';
    let treeTimerCleared = false;
    turboCtrl._treeSearchTimer = setTimeout(() => { }, 1000);
    const origClearTimeout = globalThis.clearTimeout;
    let cancelledTreeRaf = 0;
    turboCtrl.cancelScheduledRender = (p) => { if (p === '_treeRenderRaf') { cancelledTreeRaf += 1; } };
    globalThis.clearTimeout = (id) => {
        if (id === turboCtrl._treeSearchTimer) { treeTimerCleared = true; }
        return origClearTimeout(id);
    };
    try {
        turboCtrl.onTurboBeforeCache();
    } finally {
        globalThis.clearTimeout = origClearTimeout;
    }
    assert.equal(treeTimerCleared, true);
    assert.equal(cancelledTreeRaf, 1);
    assert.equal(turboCtrl.recursiveSearch, false);
    assert.equal(turboCtrl.searchQuery, '');
    assert.equal(turboCtrl.rawSearchQuery, '');
    assert.equal(turboCtrl.treeSearchQuery, '');
    assert.equal(turboCtrl.searchInputTarget.value, '', 'onTurboBeforeCache must clear searchInputTarget.value');
    assert.equal(turboCtrl.treeSearchWrapTarget.value, '', 'onTurboBeforeCache must clear treeSearchWrapTarget.value');

    // Defensive clear in connect() against external Turbo/bfcache snapshots
    const reconnCtrl = new BrowserController();
    reconnCtrl.hasSearchInputTarget = true;
    reconnCtrl.searchInputTarget = { value: 'stale-query' };
    reconnCtrl.hasTreeSearchWrapTarget = true;
    reconnCtrl.treeSearchWrapTarget = { value: 'stale-folder' };
    reconnCtrl.element = createFakeEl('div');
    reconnCtrl.getCapabilities = () => ({ showFolderTree: false, showSettingsButton: false });
    reconnCtrl.isMobileViewport = () => false;
    reconnCtrl.modeValue = 'inline';
    reconnCtrl.profileValue = 'default';
    reconnCtrl.volumeValue = 'local';
    reconnCtrl.pathValue = '';
    reconnCtrl.initialItemsValue = [];
    reconnCtrl.initialFoldersValue = [];
    reconnCtrl.totalItemsValue = 0;
    reconnCtrl.serverPaginatedValue = false;
    try {
        reconnCtrl.connect();
    } catch (_) { }
    assert.equal(reconnCtrl.searchInputTarget.value, '', 'connect() must clear stale searchInputTarget.value');
    assert.equal(reconnCtrl.treeSearchWrapTarget.value, '', 'connect() must clear stale treeSearchWrapTarget.value');
    reconnCtrl.disconnect();
});

test('57. Sweep 77: HYDRATED_INITIAL_STATE invalidation on mutation/refresh, onTurboBeforeCache/connect selection & inspector cleanup, and per-request callActionJson loading scopes', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const actionRuntimeMod = await import(pathToFileURL(path.join(assetsDir, 'js', 'action_runtime_module.js')).href);
    const sidebarAsyncMod = await import(pathToFileURL(path.join(assetsDir, 'js', 'sidebar_async_module.js')).href);

    // 1. HYDRATED_INITIAL_STATE is preserved for unmutated same-element reconnect,
    //    and invalidated by invalidateScope, _commitDirectoryData, invalidateClientCaches, and refreshFullTree
    const prevDoc = globalThis.document;
    const prevFetch = globalThis.fetch;
    globalThis.document = undefined;
    try {
        const makeHydratedEl = () => {
            const el = createFakeEl('div');
            const removed = new Set();
            el.hasAttribute = (name) => !removed.has(name);
            el.removeAttribute = (name) => { removed.add(name); };
            return el;
        };
        const makeSnapCtrl = (el, pathVal = '') => {
            const c = new BrowserController();
            c.element = el;
            c.profileValue = 'default';
            c.localeValue = 'en';
            c.volumeValue = 'local';
            c.volumeLabelValue = 'Local';
            c.pathValue = pathVal;
            c.pageValue = 1;
            c.perPageValue = 24;
            c.sortByValue = 'name';
            c.sortDirValue = 'asc';
            c.typeFilterValue = 'all';
            c.initialServerPaginatedValue = false;
            c.initialItemsValue = [{ path: 'old.jpg', name: 'old.jpg', kind: 'file' }];
            c.initialTreeValue = [{ path: 'sub', name: 'sub' }];
            c.initialUrlBasesValue = null;
            c.showTreeValue = false;
            c.hasFolderCountsTarget = false;
            c.syncSharedAssetCache = () => { };
            c.bindGlobalListeners = () => { };
            c.applyInitialState = () => { };
            c.getCapabilities = () => ({ showFolderTree: false, showSettingsButton: false });
            return c;
        };

        // 1a. Baseline: unmutated reconnect restores from HYDRATED_INITIAL_STATE in 0ms
        const elA = makeHydratedEl();
        const ctrlA1 = makeSnapCtrl(elA, '');
        try { ctrlA1.connect(); } catch (_) { }
        const ctrlA2 = makeSnapCtrl(elA, '');
        try { ctrlA2.connect(); } catch (_) { }
        assert.notEqual(ctrlA2._needsPostReconnectFetch, true, 'Unmutated same-element reconnect must reuse HYDRATED_INITIAL_STATE');

        // 1b. invalidateScope('local', ['']) invalidates snapshot for ''
        ctrlA2.invalidateScope('local', ['']);
        const ctrlA3 = makeSnapCtrl(elA, '');
        try { ctrlA3.connect(); } catch (_) { }
        assert.equal(ctrlA3._needsPostReconnectFetch, true, 'invalidateScope() must invalidate HYDRATED_INITIAL_STATE for affected dir');

        // 1c. _commitDirectoryData invalidates snapshot for resolved dir
        const elB = makeHydratedEl();
        const ctrlB1 = makeSnapCtrl(elB, '');
        try { ctrlB1.connect(); } catch (_) { }
        ctrlB1._commitDirectoryData(
            { volume: 'local', path: '', items: [{ path: 'fresh.jpg', name: 'fresh.jpg', kind: 'file' }] },
            {},
            { fallbackVol: 'local', activeType: 'all', activeSearch: '', sortBy: 'name', sortDir: 'asc', perPage: 24 },
        );
        const ctrlB2 = makeSnapCtrl(elB, '');
        try { ctrlB2.connect(); } catch (_) { }
        assert.equal(ctrlB2._needsPostReconnectFetch, true, '_commitDirectoryData() must invalidate HYDRATED_INITIAL_STATE for resolved dir');

        // 1d. invalidateClientCaches() invalidates snapshot
        const elC = makeHydratedEl();
        const ctrlC1 = makeSnapCtrl(elC, '');
        try { ctrlC1.connect(); } catch (_) { }
        ctrlC1.invalidateClientCaches();
        const ctrlC2 = makeSnapCtrl(elC, '');
        try { ctrlC2.connect(); } catch (_) { }
        assert.equal(ctrlC2._needsPostReconnectFetch, true, 'invalidateClientCaches() must invalidate HYDRATED_INITIAL_STATE');

        // 1e. sidebar refreshFullTree invalidates snapshot when tree is refreshed
        const elD = makeHydratedEl();
        const ctrlD1 = makeSnapCtrl(elD, 'docs');
        try { ctrlD1.connect(); } catch (_) { }
        ctrlD1.treeUrlValue = '/fm/tree';
        ctrlD1.showTreeValue = true;
        ctrlD1.hasSidebarTarget = true;
        ctrlD1.renderSidebarTree = () => { };
        globalThis.fetch = async () => ({
            ok: true,
            status: 200,
            headers: { get: () => '"t-etag"' },
            json: async () => ({ ok: true, folders: [{ path: 'docs/new', name: 'new' }] }),
        });
        await sidebarAsyncMod.refreshFullTree(ctrlD1, true, false, true, 'local', null);
        const ctrlD2 = makeSnapCtrl(elD, 'docs');
        try { ctrlD2.connect(); } catch (_) { }
        assert.equal(ctrlD2._needsPostReconnectFetch, true, 'sidebar refreshFullTree() must invalidate HYDRATED_INITIAL_STATE when tree refreshes');
    } finally {
        globalThis.document = prevDoc;
        globalThis.fetch = prevFetch;
    }

    // 2. onTurboBeforeCache() clears selectedMap, clipboard, .is-selected/.is-cut cards, checkbox, media & open inspector;
    //    connect() also defensively closes stale open on_select inspector
    const cardCb = { checked: true };
    const cardEl = createFakeEl('div');
    cardEl.classList.add('is-selected', 'is-cut');
    cardEl.dataset.path = 'a.mp4';
    const turboCtrl = new BrowserController();
    turboCtrl.element = createFakeEl('div');
    turboCtrl.element.querySelectorAll = (sel) => (sel.includes('data-fm-file-card') ? [cardEl] : []);
    cardEl.querySelector = () => cardCb;
    turboCtrl.volumeValue = 'local';
    turboCtrl.pathValue = '';
    turboCtrl.modeValue = 'inline';
    turboCtrl.inspectorModeValue = 'on_select';
    turboCtrl.dirCache = new Map();
    turboCtrl.selectedMap = new Map([['a.mp4', { path: 'a.mp4', name: 'a.mp4', kind: 'file' }]]);
    turboCtrl._cardDomByPath = new Map([['a.mp4', { card: cardEl, cb: cardCb }]]);
    turboCtrl._prevSelectedPaths = new Set(['a.mp4']);
    turboCtrl._prevCutPaths = new Set(['a.mp4']);
    turboCtrl.clipboard = { mode: 'move', volume: 'local', paths: ['a.mp4'] };
    turboCtrl.lastSelectedPath = 'a.mp4';
    turboCtrl.hasInspectorTarget = true;
    let releasedMediaCount = 0;
    let cancelledProbeCount = 0;
    turboCtrl.cancelInspectorImageProbe = () => { cancelledProbeCount += 1; };
    turboCtrl.releaseMediaElements = () => { releasedMediaCount += 1; };
    turboCtrl.inspectorTarget = createFakeEl('aside');
    turboCtrl.inspectorTarget.hidden = false;
    turboCtrl.inspectorTarget.innerHTML = '<video src="/a.mp4"></video><button>Rename</button>';
    turboCtrl.hasFooterStatusTarget = false;
    turboCtrl.hasBulkBarTarget = true;
    turboCtrl.bulkBarTarget = createFakeEl('div');
    turboCtrl.bulkBarTarget.hidden = false;
    turboCtrl.hasClipboardBarTarget = true;
    turboCtrl.clipboardBarTarget = createFakeEl('div');
    turboCtrl.clipboardBarTarget.hidden = false;
    turboCtrl.syncClipboardUi = () => { };
    turboCtrl.syncFullscreenButton = () => { };
    turboCtrl.getCapabilities = () => ({ showFooter: false });
    turboCtrl.t = (k) => k;

    turboCtrl.onTurboBeforeCache();
    assert.equal(turboCtrl.selectedMap.size, 0, 'onTurboBeforeCache must clear selectedMap');
    assert.equal(turboCtrl.clipboard, null, 'onTurboBeforeCache must clear clipboard');
    assert.equal(cardEl.classList.contains('is-selected'), false, 'onTurboBeforeCache must remove .is-selected from card');
    assert.equal(cardEl.classList.contains('is-cut'), false, 'onTurboBeforeCache must remove .is-cut from card');
    assert.equal(cardCb.checked, false, 'onTurboBeforeCache must uncheck card checkbox');
    assert.equal(turboCtrl.inspectorTarget.hidden, true, 'onTurboBeforeCache must hide on_select inspector');
    assert.equal(turboCtrl.inspectorTarget.classList.contains('liveux-fm-hidden'), true, 'onTurboBeforeCache must add liveux-fm-hidden to on_select inspector');
    assert.equal(turboCtrl.inspectorTarget.innerHTML, '', 'onTurboBeforeCache must clear on_select inspector DOM');
    assert.ok(releasedMediaCount >= 1 && cancelledProbeCount >= 1, 'onTurboBeforeCache must release inspector media & probes');

    // Also verify inspectorMode === 'always' resets inspectorTarget to empty placeholder (no stale action buttons)
    turboCtrl.inspectorModeValue = 'always';
    turboCtrl.isInspectorBreakpointHidden = () => false;
    turboCtrl.selectedMap.set('a.mp4', { path: 'a.mp4', name: 'a.mp4', kind: 'file' });
    turboCtrl.inspectorTarget.innerHTML = '<button data-action="rename">Rename</button>';
    turboCtrl.onTurboBeforeCache();
    assert.equal(turboCtrl.inspectorTarget.innerHTML.includes('data-action'), false, 'onTurboBeforeCache must clear stale action buttons in always inspector');
    assert.equal(turboCtrl.inspectorTarget.innerHTML.includes('inspector.empty'), true, 'onTurboBeforeCache must reset always inspector to empty placeholder');

    // Defensive clear in connect() for open on_select inspector left in cached DOM
    const staleInspCtrl = new BrowserController();
    staleInspCtrl.element = createFakeEl('div');
    staleInspCtrl.modeValue = 'inline';
    staleInspCtrl.inspectorModeValue = 'on_select';
    staleInspCtrl.hasInspectorTarget = true;
    staleInspCtrl.inspectorTarget = createFakeEl('aside');
    staleInspCtrl.inspectorTarget.hidden = false;
    staleInspCtrl.inspectorTarget.innerHTML = '<button>Stale</button>';
    staleInspCtrl.getCapabilities = () => ({ showFolderTree: false, showSettingsButton: false });
    staleInspCtrl.isMobileViewport = () => false;
    staleInspCtrl.profileValue = 'default';
    staleInspCtrl.volumeValue = 'local';
    staleInspCtrl.pathValue = '';
    staleInspCtrl.initialItemsValue = [];
    staleInspCtrl.initialTreeValue = [];
    staleInspCtrl.initialUrlBasesValue = null;
    staleInspCtrl.showTreeValue = false;
    try { staleInspCtrl.connect(); } catch (_) { }
    assert.equal(staleInspCtrl.inspectorTarget.hidden, true, 'connect() must defensively hide stale open on_select inspector');
    assert.equal(staleInspCtrl.inspectorTarget.classList.contains('liveux-fm-hidden'), true);
    assert.equal(staleInspCtrl.inspectorTarget.innerHTML, '', 'connect() must clear stale open on_select inspector HTML');
    staleInspCtrl.disconnect();

    // 3. Concurrent non-silent callActionJson() requests use unique loading scopes
    const prevFetchAction = globalThis.fetch;
    try {
        const actionCtrl = new BrowserController();
        actionCtrl.profileValue = 'default';
        actionCtrl.volumeValue = 'local';
        actionCtrl.localeValue = 'en';
        actionCtrl.actionUrlValue = '/fm/action';
        actionCtrl.hasSpinnerTarget = true;
        actionCtrl.spinnerTarget = createFakeEl('div');
        actionCtrl.spinnerTarget.classList.add('liveux-fm-hidden');
        actionCtrl.csrfHeaders = (h) => h;
        actionCtrl.showStatus = () => { };
        actionCtrl.t = (k) => k;

        const resolvers = [];
        globalThis.fetch = () => new Promise((resolve) => {
            resolvers.push(resolve);
        });

        const p1 = actionRuntimeMod.callActionJson(actionCtrl, 'restoreTrash', { id: '1' });
        const p2 = actionRuntimeMod.callActionJson(actionCtrl, 'restoreTrash', { id: '2' });
        assert.equal(resolvers.length, 2, 'Two concurrent fetch calls must start');
        assert.equal(actionCtrl._loadingScopes.size, 2, 'Concurrent non-silent callActionJson calls must track distinct scopes');
        assert.equal(actionCtrl.spinnerTarget.classList.contains('liveux-fm-hidden'), false, 'Spinner must remain visible while both requests run');

        resolvers[0]({ ok: true, json: async () => ({ ok: true }) });
        await p1;
        assert.equal(actionCtrl._loadingScopes.size, 1, 'Finishing request #1 must leave request #2 loading scope active');
        assert.equal(actionCtrl.spinnerTarget.classList.contains('liveux-fm-hidden'), false, 'Spinner must NOT hide until all concurrent callActionJson requests finish');

        resolvers[1]({ ok: true, json: async () => ({ ok: true }) });
        await p2;
        assert.equal(actionCtrl._loadingScopes.size, 0, 'Finishing request #2 must clear all action loading scopes');
        assert.equal(actionCtrl.spinnerTarget.classList.contains('liveux-fm-hidden'), true, 'Spinner must hide once all concurrent callActionJson requests settle');
    } finally {
        globalThis.fetch = prevFetchAction;
    }
});

test('58. Sweep 78: fetchServerPage invalidates HYDRATED_INITIAL_STATE so same-element reconnect does not resurrect stale SSR page 1', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navigationAsyncMod = await import(pathToFileURL(path.join(assetsDir, 'js', 'navigation_async_module.js')).href);

    const prevDoc = globalThis.document;
    const prevFetch = globalThis.fetch;
    globalThis.document = undefined;
    try {
        const el = createFakeEl('div');
        const removed = new Set();
        el.hasAttribute = (name) => !removed.has(name);
        el.removeAttribute = (name) => { removed.add(name); };

        const makeCtrl = () => {
            const c = new BrowserController();
            c.element = el;
            c.profileValue = 'default';
            c.localeValue = 'en';
            c.volumeValue = 'local';
            c.volumeLabelValue = 'Local';
            c.pathValue = 'big';
            c.pageValue = 1;
            c.perPageValue = 24;
            c.sortByValue = 'name';
            c.sortDirValue = 'asc';
            c.typeFilterValue = 'all';
            c.initialServerPaginatedValue = true;
            c.initialTotalValue = 600;
            c.initialItemsValue = [{ path: 'big/stale.jpg', name: 'stale.jpg', kind: 'file' }];
            c.initialTreeValue = [];
            c.initialUrlBasesValue = null;
            c.showTreeValue = false;
            c.listUrlValue = '/fm/list';
            c.hasFolderCountsTarget = false;
            c.syncSharedAssetCache = () => { };
            c.bindGlobalListeners = () => { };
            c.applyInitialState = () => { };
            c.applyClientView = () => { };
            c.updatePerfBadge = () => { };
            c.setLoading = () => { };
            c.showStatus = () => { };
            c.t = (k) => k;
            c.getCapabilities = () => ({ showFolderTree: false, showSettingsButton: false });
            return c;
        };

        const ctrl1 = makeCtrl();
        try { ctrl1.connect(); } catch (_) { }

        // Baseline: unmutated reconnect restores from HYDRATED_INITIAL_STATE
        const ctrlWarm = makeCtrl();
        try { ctrlWarm.connect(); } catch (_) { }
        assert.notEqual(ctrlWarm._needsPostReconnectFetch, true, 'Unmutated serverPaginated reconnect must reuse HYDRATED_INITIAL_STATE');

        globalThis.fetch = async () => ({
            ok: true,
            status: 200,
            headers: { get: () => '"p1-etag"' },
            json: async () => ({
                ok: true,
                volume: 'local',
                path: 'big',
                page: 1,
                perPage: 24,
                total: 600,
                totalPages: 25,
                items: [{ path: 'big/fresh.jpg', name: 'fresh.jpg', kind: 'file' }],
            }),
        });

        const ok = await navigationAsyncMod.fetchServerPage(ctrl1, 1, true);
        assert.equal(ok, true, 'fetchServerPage must commit fresh Page 1 response');

        const reCtrl = makeCtrl();
        try { reCtrl.connect(); } catch (_) { }
        assert.equal(reCtrl._needsPostReconnectFetch, true, 'fetchServerPage() must invalidate HYDRATED_INITIAL_STATE so reconnect does not resurrect stale SSR page 1');
    } finally {
        globalThis.document = prevDoc;
        globalThis.fetch = prevFetch;
    }
});

test('59. Sweep 79: concurrent createFolder workers preserve specific server error via returnError instead of racing on ctrl.lastActionError', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const actionRuntimeMod = await import(pathToFileURL(path.join(assetsDir, 'js', 'action_runtime_module.js')).href);
    const dragDropMod = await import(pathToFileURL(path.join(assetsDir, 'js', 'drag_drop_module.js')).href);

    const prevFetch = globalThis.fetch;
    try {
        // 1. Unit contract on action_runtime_module.callActionJson()
        const unitCtrl = new BrowserController();
        unitCtrl.profileValue = 'default';
        unitCtrl.volumeValue = 'local';
        unitCtrl.localeValue = 'en';
        unitCtrl.actionUrlValue = '/fm/action';
        unitCtrl.csrfHeaders = (h) => h;
        unitCtrl.setLoading = () => { };
        unitCtrl.showStatus = () => { };
        unitCtrl.t = (k) => k;

        globalThis.fetch = async () => ({
            ok: false,
            status: 403,
            json: async () => ({ ok: false, error: 'Folder creation forbidden' }),
        });
        assert.equal(
            await actionRuntimeMod.callActionJson(unitCtrl, 'createFolder', { name: 'a' }, { silent: true }),
            null,
            'Default callActionJson must still return null on error for backward compatibility',
        );
        assert.deepEqual(
            await actionRuntimeMod.callActionJson(unitCtrl, 'createFolder', { name: 'a' }, { silent: true, returnError: true }),
            { ok: false, error: 'Folder creation forbidden' },
            'callActionJson with returnError: true must return structured server error on HTTP failure',
        );

        globalThis.fetch = async () => {
            throw new TypeError('Network down');
        };
        assert.deepEqual(
            await actionRuntimeMod.callActionJson(unitCtrl, 'createFolder', { name: 'a' }, { silent: true, returnError: true }),
            { ok: false, error: 'errors.network' },
            'callActionJson with returnError: true must return structured network error on fetch rejection',
        );

        // 2. Concurrent DIR_CONCURRENCY=4 folder-drop integration test:
        //    dir1 fails with specific error while dir2..dir5 wipe ctrl.lastActionError synchronously upon starting
        const dropCtrl = new BrowserController();
        dropCtrl.profileValue = 'default';
        dropCtrl.volumeValue = 'local';
        dropCtrl.localeValue = 'en';
        dropCtrl.pathValue = '';
        dropCtrl.actionUrlValue = '/fm/action';
        dropCtrl._actionRuntimeModule = actionRuntimeMod;
        dropCtrl.csrfHeaders = (h) => h;
        dropCtrl.setLoading = () => { };
        dropCtrl.invalidateClientCaches = () => { };
        dropCtrl.refreshDirectoryAndTree = async () => { };
        dropCtrl.getCapabilities = () => ({ createFolder: true });
        dropCtrl.getI18n = () => ({});
        dropCtrl.t = (k) => k;
        const shownStatuses = [];
        dropCtrl.showStatus = (msg, type) => { shownStatuses.push({ msg, type }); };

        const mkDirEntry = (name) => ({
            isDirectory: true,
            isFile: false,
            name,
            createReader: () => ({
                readEntries: (onSuccess) => onSuccess([]),
            }),
        });

        globalThis.fetch = async (_url, opts) => {
            const body = JSON.parse(opts.body);
            if (body.name === 'dir1') {
                return {
                    ok: false,
                    status: 403,
                    json: async () => ({ ok: false, error: 'Quota exceeded for folder' }),
                };
            }
            return {
                ok: true,
                status: 200,
                json: async () => ({ ok: true, path: body.name }),
            };
        };

        await dragDropMod.handleDataTransferSnapshot(
            dropCtrl,
            { entries: [mkDirEntry('dir1'), mkDirEntry('dir2'), mkDirEntry('dir3'), mkDirEntry('dir4'), mkDirEntry('dir5')], files: [] },
            '',
            'local',
        );

        assert.equal(shownStatuses.length, 1, 'Failed folder drop must show status banner once');
        assert.equal(shownStatuses[0].msg, 'Quota exceeded for folder', 'Concurrent workers must preserve exact server error instead of generic errors.action_failed');
        assert.equal(shownStatuses[0].type, 'danger');
    } finally {
        globalThis.fetch = prevFetch;
    }
});

test('60. Live benchmark optimizations: navigateTo/prefetch deduplication, split-CSS zero-reflow overlay check, and unique checkbox IDs', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');

    // 1. navigateTo cancels _hoverPrefetchTimer & prefetchDirectory skips in-flight fetchDirectory for the same key
    const prevFetch = globalThis.fetch;
    try {
        const ctrl = new BrowserController();
        ctrl.profileValue = 'default';
        ctrl.volumeValue = 'local';
        ctrl.pathValue = '';
        ctrl.localeValue = 'en';
        ctrl.listUrlValue = '/fm/list';
        ctrl.dirCache = new Map();
        ctrl.dirEtags = new Map();
        ctrl.dirMeta = new Map();
        ctrl.treeCache = new Map([['local', []]]);
        ctrl.expandedFolders = new Set();
        ctrl.history = [{ volume: 'local', path: '' }];
        ctrl.historyIndex = 0;
        ctrl.getCapabilities = () => ({ showFolderTree: false });
        ctrl.setLoading = () => { };
        ctrl.showStatus = () => { };
        ctrl.hideContextMenu = () => { };
        ctrl.closeSettingsPopover = () => { };
        ctrl.hideDropOverlay = () => { };
        ctrl.cancelSearchTimers = () => { };
        ctrl.cancelRecursiveSearch = () => { };
        ctrl.syncTrashButton = () => { };
        ctrl.syncTrashToolbarState = () => { };
        ctrl.syncNavButtons = () => { };
        ctrl.renderBreadcrumbs = () => { };
        ctrl.updatePerfBadge = () => { };
        ctrl.applyClientView = () => { };
        ctrl.persistLastLocation = () => { };
        ctrl.t = (k) => k;

        let hoverFired = 0;
        ctrl._hoverPrefetchTimer = setTimeout(() => { hoverFired += 1; }, 5);
        ctrl._navigationAsyncModule = {
            navigateTo: async () => true,
            completeFetchDirectory: async () => true,
        };
        await ctrl.navigateTo('resimler', 'local');
        assert.equal(ctrl._hoverPrefetchTimer, null, 'navigateTo must clear pending _hoverPrefetchTimer');
        await new Promise((r) => setTimeout(r, 20));
        assert.equal(hoverFired, 0, 'Cleared _hoverPrefetchTimer must not fire after navigateTo');

        let fetchCount = 0;
        let resolveFetch = null;
        globalThis.fetch = () => {
            fetchCount += 1;
            return new Promise((resolve) => { resolveFetch = resolve; });
        };
        const fdPromise = ctrl.fetchDirectory('local', 'resimler');
        assert.equal(fetchCount, 1, 'fetchDirectory must start 1 request');
        ctrl.prefetchDirectory('local', 'resimler');
        assert.equal(fetchCount, 1, 'prefetchDirectory must NOT start a duplicate request while fetchDirectory is in-flight for the same folder');
        resolveFetch({ ok: true, status: 200, headers: { get: () => null }, json: async () => ({ ok: true, items: [] }) });
        await fdPromise;
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 2. ensureOverlayCssLoaded skips getComputedStyle when split dialog/browser CSS link is present
    const prevDoc = globalThis.document;
    const prevWin = globalThis.window;
    let computedStyleCalls = 0;
    try {
        globalThis.window = {
            getComputedStyle: () => {
                computedStyleCalls += 1;
                return { getPropertyValue: () => '' };
            },
        };
        globalThis.document = {
            documentElement: {},
            querySelector: (sel) => (sel.includes('styles/dialog') ? { sheet: {} } : null),
            querySelectorAll: () => [],
        };
        const cssCtrl = new BrowserController();
        await cssCtrl.ensureOverlayCssLoaded().catch(() => { });
        assert.equal(computedStyleCalls, 0, 'ensureOverlayCssLoaded must not force getComputedStyle reflow when split stylesheet link exists');
    } finally {
        globalThis.document = prevDoc;
        globalThis.window = prevWin;
    }

    // 3. _fileCheckHtml emits unique id attributes and no name attribute
    const chkCtrl = new BrowserController();
    const h1 = chkCtrl._fileCheckHtml('liveux-fm-card-check', false, 'a.jpg', 'a.jpg', '/a.jpg');
    const h2 = chkCtrl._fileCheckHtml('liveux-fm-card-check', true, 'b.jpg', 'b.jpg', '/b.jpg');
    const id1 = h1.match(/\bid="([^"]+)"/)?.[1];
    const id2 = h2.match(/\bid="([^"]+)"/)?.[1];
    assert.ok(id1 && id2 && id1 !== id2, '_fileCheckHtml must emit unique id attributes per checkbox');
    assert.equal(/(?:^|\s)name="/.test(h1), false, '_fileCheckHtml must not emit name attribute that could leak into enclosing forms');
});

test('61. Sweep 82: fetchDirectory cancels same-key prefetch, navigateTo honors dirRequestToken across prefetch await, and overlay modalTitleId uses fmUid', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const navMod82 = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);

    // 1. fetchDirectory aborts in-flight prefetch for same expectedCacheKey and clears prefetch maps
    const prevFetch = globalThis.fetch;
    try {
        let prefetchAborted = false;
        const ctrl = new BrowserController();
        ctrl.profileValue = 'default';
        ctrl.volumeValue = 'local';
        ctrl.pathValue = 'docs';
        ctrl.localeValue = 'en';
        ctrl.listUrlValue = '/fm/list';
        ctrl.dirCache = new Map();
        ctrl.dirEtags = new Map();
        ctrl.dirMeta = new Map();
        ctrl._prefetchControllers = new Map([['local::docs', { abort() { prefetchAborted = true; } }]]);
        ctrl._prefetchInFlight = new Map([['local::docs', Promise.resolve()]]);
        ctrl._prefetchMeta = new Map([['local::docs', { sortBy: 'name', sortDir: 'asc', perPage: 24, typeFilter: 'all', search: '' }]]);
        ctrl.setLoading = () => { };
        ctrl._navigationAsyncModule = {
            completeFetchDirectory: async () => true,
        };
        globalThis.fetch = async () => ({
            ok: true,
            status: 200,
            headers: { get: () => null },
            json: async () => ({ ok: true, items: [] }),
        });

        await ctrl.fetchDirectory('local', 'docs', false, true);
        assert.equal(prefetchAborted, true, 'fetchDirectory must abort in-flight prefetch for the same cache key');
        assert.equal(ctrl._prefetchControllers.has('local::docs'), false, '_prefetchControllers must be cleared for fetched key');
        assert.equal(ctrl._prefetchInFlight.has('local::docs'), false, '_prefetchInFlight must be cleared for fetched key');
        assert.equal(ctrl._prefetchMeta.has('local::docs'), false, '_prefetchMeta must be cleared for fetched key');

        // 2. navigateTo returns null when dirRequestToken changes while awaiting _prefetchInFlight
        const navCtrl = new BrowserController();
        navCtrl.isDisconnected = false;
        navCtrl.trashMode = false;
        navCtrl.navToken = 5;
        navCtrl.dirRequestToken = 10;
        navCtrl.volumeValue = 'local';
        navCtrl.volumeLabelValue = 'Local';
        navCtrl.pathValue = '';
        navCtrl.pageValue = 1;
        navCtrl.perPageValue = 24;
        navCtrl.sortByValue = 'name';
        navCtrl.sortDirValue = 'asc';
        navCtrl.typeFilterValue = 'all';
        navCtrl.rawSearchQuery = '';
        navCtrl.searchQuery = '';
        navCtrl.recursiveSearch = false;
        navCtrl.dirCache = new Map();
        navCtrl.dirMeta = new Map();
        navCtrl.cacheKey = (v, p) => `${v}::${p}`;
        navCtrl.history = [{ volume: 'local', path: '' }];
        navCtrl.historyIndex = 0;
        navCtrl.selectedMap = new Map();
        navCtrl._prevSelectedPaths = new Set();
        navCtrl.expandedFolders = new Set();
        navCtrl.hasSearchInputTarget = false;
        navCtrl.hasVolumeSelectTarget = false;
        navCtrl.hasSidebarTarget = false;
        navCtrl.getCapabilities = () => ({ showFolderTree: false });
        navCtrl.setLoading = () => { };
        navCtrl.syncTrashButton = () => { };
        navCtrl.syncTrashToolbarState = () => { };
        navCtrl.syncNavButtons = () => { };
        navCtrl.persistLastLocation = () => { };
        navCtrl.buildBreadcrumbs = (p) => [{ label: p || 'Root', path: p }];
        navCtrl.renderBreadcrumbs = () => { };
        navCtrl.updatePerfBadge = () => { };
        navCtrl.renderSidebarTree = () => { };
        navCtrl.syncActiveTreeNode = () => { };
        navCtrl.isRecursiveQueryReady = () => false;

        let applyCalls = 0;
        let fetchDirCalls = 0;
        let newerAborted = false;
        navCtrl.applyClientView = () => { applyCalls += 1; };
        navCtrl.fetchDirectory = async () => { fetchDirCalls += 1; return true; };

        let resolvePrefetch;
        navCtrl._prefetchInFlight = new Map([['local::docs', new Promise((r) => { resolvePrefetch = r; })]]);

        const navPromise = navMod82.navigateTo(navCtrl, 'docs', 'local', false, { persistLocation: false }, 5, false);
        assert.equal(navCtrl.dirRequestToken, 11, 'navigateTo must allocate waitRequestToken before awaiting prefetch');
        // Simulate an explicit refresh/fetch starting while navigateTo is awaiting prefetch
        navCtrl.dirRequestToken += 1;
        navCtrl.abortController = { abort() { newerAborted = true; } };
        navCtrl.dirCache.set('local::docs', [{ name: 'stale.txt', path: 'docs/stale.txt', kind: 'file' }]);
        navCtrl.dirMeta.set('local::docs', { serverPaginated: false });
        resolvePrefetch();

        const navResult = await navPromise;
        assert.equal(navResult, null, 'navigateTo must return null when dirRequestToken changed during _prefetchInFlight await');
        assert.equal(newerAborted, false, 'Superseded navigateTo must not abort the newer dir fetch');
        assert.equal(applyCalls, 0, 'Superseded navigateTo must not render stale prefetched items');
        assert.equal(fetchDirCalls, 0, 'Superseded navigateTo must not issue a second fetchDirectory');
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 3. _overlays.html.twig modalTitleId uses per-render fmUid instead of request-scoped this.instanceId
    const overlaysTwig = fs.readFileSync(path.resolve(assetsDir, '..', 'templates/base/parts/_overlays.html.twig'), 'utf8');
    assert.match(overlaysTwig, /modalTitleId\s*=\s*'liveux-fm-modal-title-'\s*~\s*\(fmUid\b/, '_overlays.html.twig must derive modalTitleId from fmUid');
    assert.doesNotMatch(overlaysTwig, /modalTitleId\s*=\s*'liveux-fm-modal-title-'\s*~\s*this\.instanceId/, '_overlays.html.twig must not use request-scoped this.instanceId for modalTitleId');
});

test('62. Sweep 88: pauseAllUploads pauses eligible jobs in O(N) without O(N^2) find() and direct multipart progress tracks running completedBytes', async () => {
    const uploadMod = await import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href);

    let renderCalls = 0;
    const abortedIds = [];
    const jobs = [];
    for (let i = 0; i < 50; i += 1) {
        jobs.push({
            id: `queued-${i}`,
            status: 'queued',
            totalChunks: 1,
            paused: false,
            cancelled: false,
            error: null,
            completing: false,
            abortController: { abort() { abortedIds.push(`queued-${i}`); } },
        });
    }
    jobs.push({
        id: 'chunked-active',
        status: 'uploading',
        totalChunks: 4,
        paused: false,
        cancelled: false,
        error: null,
        completing: false,
        abortController: { abort() { abortedIds.push('chunked-active'); } },
    });
    jobs.push({
        id: 'single-active',
        status: 'uploading',
        totalChunks: 1,
        paused: false,
        cancelled: false,
        error: null,
        completing: false,
        abortController: { abort() { abortedIds.push('single-active'); } },
    });
    jobs.push({
        id: 'completing-job',
        status: 'uploading',
        totalChunks: 4,
        paused: false,
        cancelled: false,
        error: null,
        completing: true,
        abortController: { abort() { abortedIds.push('completing-job'); } },
    });

    const ctrl = {
        uploadJobs: jobs,
        renderUploadQueue() { renderCalls += 1; },
    };

    uploadMod.pauseAllUploads(ctrl);
    assert.equal(renderCalls, 1, 'pauseAllUploads must render queue once after pausing batch');
    assert.equal(abortedIds.length, 51, 'All 50 queued jobs + 1 chunked active job must be paused and aborted');
    assert.equal(jobs.find((j) => j.id === 'chunked-active').paused, true);
    assert.equal(jobs.find((j) => j.id === 'single-active').paused, false, 'Single-chunk active upload must not be paused');
    assert.equal(jobs.find((j) => j.id === 'completing-job').paused, false, 'Completing job must not be paused');

    // Static check that pauseAllUploads delegates to direct pauseJob() and updateProgress uses O(1) completedBytes + early throttle
    const src = fs.readFileSync(path.join(assetsDir, 'js/upload_engine_module.js'), 'utf8');
    assert.match(src, /function pauseJob\(job\)/, 'upload_engine_module.js must use direct pauseJob(job) helper');
    assert.match(src, /if \(!force && now - lastPaint < 120\)/, 'processDirectMultipartJob updateProgress must check 120ms throttle before summing bytes');
    assert.match(src, /let loaded = completedBytes;/, 'processDirectMultipartJob updateProgress must accumulate running completedBytes in O(1)');
});

test('63. Sweep 92: BrowserController.refreshCurrent cancels pending cold Trash enter and guards stale/duplicate async resolutions', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');

    const makeCtrl = () => {
        const ctrl = new BrowserController();
        ctrl.isDisconnected = false;
        ctrl.navToken = 1;
        ctrl.trashMode = false;
        ctrl._pendingTrashEnter = false;
        ctrl._trashToggleToken = 2;
        ctrl._refreshToken = 0;
        ctrl.trashAbortController = null;
        ctrl._navigationAsyncModule = null;
        ctrl.setLoading = () => { };
        return ctrl;
    };

    // 1. Refresh during pending cold Trash enter cancels pending Trash enter so Trash cannot hijack Refresh
    let trashAborted = 0;
    let modRefreshCalls1 = 0;
    const ctrl1 = makeCtrl();
    ctrl1._pendingTrashEnter = true;
    ctrl1.trashAbortController = { abort() { trashAborted += 1; } };
    ctrl1._tryLoad = async () => ({
        refreshCurrent: async () => { modRefreshCalls1 += 1; },
    });
    await ctrl1.refreshCurrent();
    assert.equal(ctrl1._pendingTrashEnter, false, 'refreshCurrent must clear _pendingTrashEnter');
    assert.equal(trashAborted, 1, 'refreshCurrent must abort in-flight trashAbortController');
    assert.equal(ctrl1._trashToggleToken, 3, 'refreshCurrent must bump _trashToggleToken via _cancelPendingTrashEnter');
    assert.equal(modRefreshCalls1, 1, 'refreshCurrent must proceed after cancelling pending Trash enter');

    // 2. Stale cold refreshCurrent skips execution when navToken advances before module resolves
    let resolveNavMod2;
    let modRefreshCalls2 = 0;
    const ctrl2 = makeCtrl();
    ctrl2._tryLoad = () => new Promise((r) => { resolveNavMod2 = r; });
    const p2 = ctrl2.refreshCurrent();
    ctrl2.navToken += 1;
    resolveNavMod2({ refreshCurrent: async () => { modRefreshCalls2 += 1; } });
    await p2;
    assert.equal(modRefreshCalls2, 0, 'Stale refreshCurrent must bail out when navToken changed');

    // 3. Stale cold refreshCurrent skips execution when Trash transition starts before module resolves
    let resolveNavMod3;
    let modRefreshCalls3 = 0;
    const ctrl3 = makeCtrl();
    ctrl3._tryLoad = () => new Promise((r) => { resolveNavMod3 = r; });
    const p3 = ctrl3.refreshCurrent();
    ctrl3._trashToggleToken += 1;
    ctrl3.trashMode = true;
    resolveNavMod3({ refreshCurrent: async () => { modRefreshCalls3 += 1; } });
    await p3;
    assert.equal(modRefreshCalls3, 0, 'Stale refreshCurrent must bail out when Trash state/token changed');

    // 4. Double-clicking cold refreshCurrent deduplicates via _refreshToken so mod.refreshCurrent runs only once
    const resolvers4 = [];
    let modRefreshCalls4 = 0;
    const ctrl4 = makeCtrl();
    ctrl4._tryLoad = () => new Promise((r) => { resolvers4.push(r); });
    const p4a = ctrl4.refreshCurrent();
    const p4b = ctrl4.refreshCurrent();
    const fakeMod4 = { refreshCurrent: async () => { modRefreshCalls4 += 1; } };
    resolvers4.forEach((r) => r(fakeMod4));
    await Promise.all([p4a, p4b]);
    assert.equal(modRefreshCalls4, 1, 'Concurrent cold refreshCurrent calls must deduplicate via _refreshToken');

    // 5. Refresh inside Trash mode still invokes mod.refreshCurrent without cancelling Trash
    let modRefreshCalls5 = 0;
    const ctrl5 = makeCtrl();
    ctrl5.trashMode = true;
    ctrl5._tryLoad = async () => ({
        refreshCurrent: async () => { modRefreshCalls5 += 1; },
    });
    await ctrl5.refreshCurrent();
    assert.equal(ctrl5.trashMode, true);
    assert.equal(modRefreshCalls5, 1, 'refreshCurrent inside Trash mode must still execute normally');
});

test('64. Sweep 94: Tiptap multi-file NodeSelection advance, direct-S3 policy/single-PUT retry & abort, Turbo before-cache rollback/search restore, subfolder quota sync & cross-volume Upload modal', async () => {
    const [BrowserController, tiptapMod, uploadEngineMod, uploadModalMod, ctxMenuMod] = await Promise.all([
        loadStimulusController('controllers/browser_controller.js'),
        import(pathToFileURL(path.join(assetsDir, 'js/integrations/tiptap_adapter.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/upload_engine_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/upload_modal_module.js')).href),
        import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href),
    ]);

    // 1. Tiptap multi-file insertion advances past block-image NodeSelection at end of doc instead of overwriting first image
    const prevWin = globalThis.window;
    try {
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [
                    { url: '/media/first.jpg', name: 'first.jpg', isImage: true },
                    { url: '/media/second.jpg', name: 'second.jpg', isImage: true },
                    { url: '/media/guide.pdf', name: 'guide.pdf', isImage: false },
                ],
            },
        };
        // Simulate ProseMirror doc array + selection [from, to]: inserting an image replaces [from, to] and leaves NodeSelection [idx, idx+1]
        const docNodes = [];
        class FakeSelection {
            constructor(from, to) {
                this.from = from;
                this.to = to;
                this.empty = from === to;
            }

            static near($pos) {
                // Simulate ProseMirror Selection.near($end, 1) bouncing backward onto the block image when no paragraph trails it
                const pos = $pos.pos;
                if (pos >= docNodes.length && docNodes.length > 0 && docNodes[docNodes.length - 1]?.type === 'image') {
                    return new FakeSelection(docNodes.length - 1, docNodes.length);
                }
                return new FakeSelection(pos, pos);
            }
        }
        const tr = {
            selection: new FakeSelection(0, 0),
            doc: {
                resolve: (pos) => ({
                    pos,
                    index: () => pos,
                    parent: {
                        contentMatchAt: () => ({
                            defaultType: { createAndFill: () => ({ type: 'paragraph', content: [] }) },
                        }),
                    },
                }),
            },
            setSelection(sel) { this.selection = sel; },
            insert(pos, node) { docNodes.splice(pos, 0, node); },
        };
        const ops = [];
        const chain = {
            focus() { return this; },
            command(fn) { ops.push(() => fn({ tr, state: { schema: { nodes: { paragraph: { createAndFill: () => ({ type: 'paragraph', content: [] }) } } } } })); return this; },
            setImage(attrs) {
                ops.push(() => {
                    docNodes.splice(tr.selection.from, tr.selection.to - tr.selection.from, { type: 'image', attrs });
                    tr.selection = new FakeSelection(tr.selection.from, tr.selection.from + 1);
                });
                return this;
            },
            insertContent(val) {
                ops.push(() => {
                    const node = typeof val === 'string' ? { type: 'text', text: val } : val;
                    docNodes.splice(tr.selection.from, tr.selection.to - tr.selection.from, node);
                    const isImg = node?.type === 'image';
                    tr.selection = isImg
                        ? new FakeSelection(tr.selection.from, tr.selection.from + 1)
                        : new FakeSelection(tr.selection.from + 1, tr.selection.from + 1);
                });
                return this;
            },
            run() { ops.forEach((fn) => fn()); return true; },
        };
        const inserted = await tiptapMod.insertFromFileManager({ chain: () => chain, isDestroyed: false }, { multiple: true });
        assert.equal(inserted.length, 3);
        const insertedImages = docNodes.filter((n) => n.type === 'image');
        const insertedLinks = docNodes.filter((n) => n.type === 'text' && Array.isArray(n.marks));
        assert.equal(insertedImages.length, 2, 'Tiptap multi-file insert must preserve BOTH images without NodeSelection overwrite');
        assert.equal(insertedImages[0].attrs.src, '/media/first.jpg');
        assert.equal(insertedImages[1].attrs.src, '/media/second.jpg');
        assert.equal(insertedLinks.length, 1, 'Tiptap multi-file insert must append trailing PDF link without overwriting second image');
    } finally {
        globalThis.window = prevWin;
    }

    // 2. shouldUseDirectUpload bypasses direct S3 for raster images when serverSideImages or imageConstraints are active, while keeping direct S3 for video
    const directPolicyCtrl = {
        volumeValue: 'r2',
        presignUrlValue: '/presign',
        presignCompleteUrlValue: '/presign/complete',
        getDirectUpload: () => ({ enabled: true, minSize: 0, maxSize: 100_000_000, serverSideImages: true, volumeDrivers: { r2: 'AwsS3' } }),
        getImageConstraints: () => ({}),
        getEffectiveMaxUploadForVolume: () => ({ bytes: 100_000_000 }),
    };
    assert.equal(uploadEngineMod.shouldUseDirectUpload(directPolicyCtrl, { name: 'photo.jpg', size: 1024, type: 'image/jpeg' }, 'r2'), false);
    assert.equal(uploadEngineMod.shouldUseDirectUpload(directPolicyCtrl, { name: 'movie.mp4', size: 1024, type: 'video/mp4' }, 'r2'), true);

    const constraintCtrl = {
        ...directPolicyCtrl,
        getDirectUpload: () => ({ enabled: true, minSize: 0, maxSize: 100_000_000, volumeDrivers: { r2: 'AwsS3' } }),
        getImageConstraints: () => ({ maxWidth: 1920 }),
    };
    assert.equal(uploadEngineMod.shouldUseDirectUpload(constraintCtrl, { name: 'hero.webp', size: 1024, type: 'image/webp' }, 'r2'), false);

    // 3. Cancel & disconnect of single-PUT direct upload send /upload/presign/abort for job.directSingle.completionToken
    const prevFetch = globalThis.fetch;
    try {
        const abortCalls = [];
        globalThis.fetch = async (url, opts) => {
            abortCalls.push({ url, body: JSON.parse(opts.body), keepalive: Boolean(opts.keepalive) });
            return { ok: true, status: 200, json: async () => ({ ok: true }) };
        };
        const cancelCtrl = {
            isDisconnected: false,
            profileValue: 'default',
            volumeValue: 'r2',
            presignAbortUrlValue: '/presign/abort',
            activeUploads: 0,
            uploadJobs: [{
                id: 'single-1',
                volume: 'r2',
                status: 'uploading',
                directUpload: true,
                totalChunks: 1,
                chunkIndex: 0,
                cancelled: false,
                paused: false,
                directSingle: { completionToken: 'tok-single-cancel', completedPut: false },
            }],
            csrfHeaders: () => ({ 'X-LiveUX-FM-CSRF': 'csrf1' }),
            pumpUploadQueue: () => { },
            renderUploadQueue: () => { },
        };
        uploadEngineMod.cancelUploadJob(cancelCtrl, 'single-1');
        assert.equal(abortCalls.length, 1);
        assert.equal(abortCalls[0].body.completionToken, 'tok-single-cancel');

        const discCtrl = new BrowserController();
        discCtrl.profileValue = 'default';
        discCtrl.volumeValue = 'r2';
        discCtrl.presignAbortUrlValue = '/presign/abort';
        discCtrl.csrfHeaders = () => ({});
        discCtrl._abortDisconnectedUploadJobs([{
            id: 'single-2',
            volume: 'r2',
            status: 'uploading',
            directUpload: true,
            totalChunks: 1,
            chunkIndex: 0,
            directSingle: { completionToken: 'tok-single-disc', completedPut: true },
        }]);
        assert.equal(abortCalls.length, 2);
        assert.equal(abortCalls[1].body.completionToken, 'tok-single-disc');
        assert.equal(abortCalls[1].keepalive, true);
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 4. maybeFlushPostUploadRefresh refreshes active directory (clearing cached ETag) when subfolder upload occurs with showFolderItemCount=false & active quota
    let refreshedQuota = 0;
    const dirEtags = new Map([['local::', '"etag-root"']]);
    const quotaCtrl = {
        isDisconnected: false,
        trashMode: false,
        recursiveSearch: false,
        volumeValue: 'local',
        pathValue: '',
        activeUploads: 0,
        uploadJobs: [],
        needsPostUploadRefresh: true,
        _postUploadCreatedDirs: false,
        _postUploadScopes: new Map([['local', new Set(['banners'])]]),
        _lastQuota: { enabled: true, used: 100, max: 1000, percent: 10 },
        dirEtags,
        cacheKey: (v, p) => `${v}::${p}`,
        getCapabilities: () => ({ showFolderItemCount: false, showQuota: true }),
        invalidateScope: () => { },
        refreshDirectoryAndTree: async () => { refreshedQuota += 1; },
    };
    await uploadEngineMod.maybeFlushPostUploadRefresh(quotaCtrl);
    assert.equal(refreshedQuota, 1, 'Subfolder upload on active volume with active quota must refresh /api/list to update quota bar');
    assert.equal(dirEtags.has('local::'), false, 'Cached root ETag must be cleared so /api/list returns 200 with fresh quota instead of 304');

    // 5. onTurboBeforeCache aborts active fetch, restores uncommitted navRollbackBase, and re-renders unfiltered directory & tree on active search
    let navAborted = false;
    let clientRendered = 0;
    let treeRendered = 0;
    let restoredRollback = 0;
    const turboCtrl = new BrowserController();
    turboCtrl.abortController = { abort() { navAborted = true; } };
    turboCtrl.navRollbackBase = { volume: 'local', volumeLabel: 'Local', path: 'dirA', page: 1 };
    turboCtrl._restoreNavRollbackBase = () => { restoredRollback += 1; turboCtrl.pathValue = 'dirA'; turboCtrl.navRollbackBase = null; };
    turboCtrl.volumeValue = 'local';
    turboCtrl.pathValue = 'dirB';
    turboCtrl.trashMode = false;
    turboCtrl.searchQuery = 'no_match';
    turboCtrl.rawSearchQuery = 'no_match';
    turboCtrl.treeSearchQuery = 'sub';
    turboCtrl.dirCache = new Map([['local::dirA', []]]);
    turboCtrl.treeCache = new Map([['local', []]]);
    turboCtrl.hasContentAreaTarget = true;
    turboCtrl.contentAreaTarget = createFakeEl('div');
    turboCtrl.hasTreeTarget = true;
    turboCtrl.treeTarget = createFakeEl('div');
    turboCtrl.cacheKey = (v, p) => `${v}::${p}`;
    turboCtrl.isServerPaginatedDirectory = () => false;
    turboCtrl.hideDropOverlay = () => { };
    turboCtrl.hideContextMenu = () => { };
    turboCtrl.closeLightbox = () => { };
    turboCtrl.closeModal = () => { };
    turboCtrl.closeSettingsPopover = () => { };
    turboCtrl.isMobileViewport = () => false;
    turboCtrl.applyClientView = () => { clientRendered += 1; };
    turboCtrl.renderSidebarTree = () => { treeRendered += 1; };
    turboCtrl.onTurboBeforeCache();
    assert.equal(navAborted, true, 'onTurboBeforeCache must abort in-flight directory fetch');
    assert.equal(restoredRollback, 1, 'onTurboBeforeCache must restore uncommitted navRollbackBase');
    assert.equal(clientRendered, 1, 'onTurboBeforeCache must re-render unfiltered directory when search was active');
    assert.equal(treeRendered, 1, 'onTurboBeforeCache must re-render unfiltered sidebar tree when tree search was active');

    // 6. Cross-volume sidebar context-menu uploadToFolder passes target volume through openUploadModal
    let openedHtml = '';
    const uploadModalCalls = [];
    const menuEl = createFakeEl('div');
    const crossRow = createFakeEl('div');
    crossRow.dataset = { ctxKind: 'folder', path: 'banners', name: 'banners', volume: 's3_media' };
    let capturedMenuClick = null;
    menuEl.addEventListener = (ev, fn) => { if (ev === 'click') { capturedMenuClick = fn; } };
    menuEl.contains = () => true;
    const crossCtrl = {
        hasContextMenuTarget: true,
        contextMenuTarget: menuEl,
        hasContentAreaTarget: true,
        contentAreaTarget: { contains: () => false },
        selectedMap: new Map(),
        volumeValue: 'local',
        volumeLabelValue: 'Local Disk',
        pathValue: '',
        chunkEnabledValue: true,
        chunkSizeValue: 2097152,
        hasModalBodyTarget: false,
        hasVolumeSelectTarget: true,
        volumeSelectTarget: { options: [{ value: 'local', textContent: 'Local Disk' }, { value: 's3_media', textContent: 'S3 Media' }] },
        getCapabilities: () => ({ upload: true, remoteImport: false }),
        getDirectUpload: () => ({ enabled: true, volumeDrivers: { local: 'LocalFileSystem', s3_media: 'AwsS3' } }),
        presignUrlValue: '/presign',
        presignCompleteUrlValue: '/presign/complete',
        getEffectiveMaxUploadForVolume: (vol, isDirect) => ({
            bytes: vol === 's3_media' && isDirect ? 5_000_000_000 : 10_000_000,
            label: vol === 's3_media' && isDirect ? '5 GB' : '10 MB',
        }),
        getIconSet: () => ({ defaultFolderColor: '#2563eb' }),
        sanitizeHexColor: (c) => c || '#2563eb',
        renderFolderSvg: () => '<svg></svg>',
        registerUiIconFallbacks: () => { },
        closeSettingsPopover: () => { },
        positionAndOpenContextMenu: () => { },
        hideContextMenu: () => { },
        ctxIcon: () => '',
        uiIcon: () => '',
        formatBytes: () => '2 MB',
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        t: (k, p) => (p?.size ? `${k}:${p.size}` : k),
        isRtl: () => false,
        openUploadModal(dir, vol) {
            uploadModalCalls.push({ dir, vol });
            uploadModalMod.openUploadModal(this, dir, vol);
        },
        openModal: (_t, html) => { openedHtml = html; },
    };
    ctxMenuMod.showContextMenuForElement(crossCtrl, crossRow, 10, 10);
    const fakeUploadBtn = { dataset: { ctx: 'uploadToFolder' } };
    await capturedMenuClick({
        stopPropagation: () => { },
        target: { closest: (sel) => (sel === '[data-ctx]' ? fakeUploadBtn : null) },
    });
    assert.deepEqual(uploadModalCalls, [{ dir: 'banners', vol: 's3_media' }]);
    assert.equal(crossCtrl.uploadTargetDir, 'banners');
    assert.equal(crossCtrl.uploadTargetVolume, 's3_media');
    assert.equal(openedHtml.includes('S3 Media: /banners'), true, 'Upload modal location must display target volume label');
    assert.equal(openedHtml.includes('modals.upload_max_size:5 GB'), true, 'Upload modal max-size hint must use target volume S3 direct limit');
});

test('65. Sweep 96: Cross-volume sidebar context menu & chevron, multi-instance inline focus/Lightbox guard, readonly PickerController, recursive-search flash & tag removal, warm dialog initialVolume sync, and 6 WYSIWYG adapter edge cases', async () => {
    const BrowserController = await loadStimulusController('controllers/browser_controller.js');
    const PickerController = await loadStimulusController('controllers/picker_controller.js');
    const ctxMenuMod = await import(pathToFileURL(path.join(assetsDir, 'js/context_menu_module.js')).href);
    const kbMod = await import(pathToFileURL(path.join(assetsDir, 'js/keyboard_module.js')).href);
    const navMod = await import(pathToFileURL(path.join(assetsDir, 'js/navigation_async_module.js')).href);
    const summernoteMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/summernote_adapter.js')).href);
    const quillMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/quill_adapter.js')).href);
    const lexicalMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/lexical_adapter.js')).href);
    const grapesMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/grapesjs_adapter.js')).href);
    const trixMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/trix_adapter.js')).href);
    const editorJsMod = await import(pathToFileURL(path.join(assetsDir, 'js/integrations/editorjs_adapter.js')).href);

    // 1. Cross-volume sidebar chevron toggle & context-menu folder actions target row's volume
    const treeCtrl = new BrowserController();
    treeCtrl.volumeValue = 'local';
    treeCtrl.pathValue = 'docs';
    treeCtrl.trashMode = false;
    treeCtrl.treeSearchQuery = '';
    treeCtrl.expandedFolders = new Set();
    treeCtrl.treeCache = new Map([
        ['s3_archive', [
            { path: 'docs', name: 'docs', parent: '' },
            { path: 'docs/2026', name: '2026', parent: 'docs' },
        ]],
    ]);
    treeCtrl.treeByParentCache = new Map();
    treeCtrl.getCapabilities = () => ({ showFolderItemCount: false });
    treeCtrl.getIconSet = () => ({ icons: {}, ui: {}, badges: {} });
    let insertedBranchHtml = '';
    let syncActiveCalls = 0;
    treeCtrl.syncActiveTreeNode = () => { syncActiveCalls += 1; };
    const fakeLi = {
        children: [],
        insertAdjacentHTML(_pos, html) { insertedBranchHtml = html; },
    };
    const fakeTreeItem = createFakeEl('div');
    fakeTreeItem.dataset = { volume: 's3_archive', path: 'docs' };
    const fakeChevBtn = createFakeEl('button');
    fakeChevBtn.dataset = { folderPath: 'docs' };
    fakeChevBtn.closest = (sel) => {
        if (sel === '[data-tree-node]' || sel === '[role="treeitem"]') { return fakeTreeItem; }
        if (sel === 'li') { return fakeLi; }
        return null;
    };
    treeCtrl.toggleTreeBranch({ stopPropagation() { }, currentTarget: fakeChevBtn });
    assert.equal(treeCtrl.expandedFolders.has('s3_archive::docs'), true, 'Chevron toggle must key expandedFolders by row volume');
    assert.equal(insertedBranchHtml.includes('data-volume="s3_archive"'), true, 'Expanded cross-volume child rows must carry target volume');
    assert.equal(insertedBranchHtml.includes('is-active'), false, 'Cross-volume child row must not mark active when active volume differs');
    assert.equal(syncActiveCalls, 0);

    const ctxCalls = [];
    const ctxMenuEl = createFakeEl('div');
    let onCtxClick = null;
    ctxMenuEl.addEventListener = (ev, fn) => { if (ev === 'click') { onCtxClick = fn; } };
    ctxMenuEl.contains = () => true;
    const crossRow = createFakeEl('div');
    crossRow.dataset = { ctxKind: 'folder', path: 'reports', name: 'reports', color: '#2563eb', icon: 'star', volume: 's3_archive' };
    const ctxCtrl = {
        hasContextMenuTarget: true,
        contextMenuTarget: ctxMenuEl,
        hasContentAreaTarget: true,
        contentAreaTarget: { contains: () => false },
        selectedMap: new Map(),
        volumeValue: 'local',
        pathValue: '',
        getCapabilities: () => ({
            createFolder: true, rename: true, delete: true, move: true, copy: true,
            pinFolders: true, folderColors: true,
        }),
        registerUiIconFallbacks: () => { },
        closeSettingsPopover: () => { },
        positionAndOpenContextMenu: () => { },
        hideContextMenu: () => { },
        ctxIcon: () => '',
        uiIcon: () => '',
        escapeHtml: (s) => String(s ?? ''),
        escapeAttr: (s) => String(s ?? ''),
        t: (k) => k,
        isRtl: () => false,
        openNewFolderModal: (p, v) => ctxCalls.push(['newSubfolder', p, v]),
        toggleFolderPin: (p, v) => ctxCalls.push(['togglePin', p, v]),
        copyToClipboard: (m, p, v) => ctxCalls.push([m, p, v]),
        openMoveModal: (p, n, f, v) => ctxCalls.push(['moveModal', p, n, f, v]),
        openRenameModal: (p, n, v) => ctxCalls.push(['rename', p, n, v]),
        openFolderColorModal: (p, n, c, ic, v) => ctxCalls.push(['color', p, n, c, ic, v]),
        openDeleteModal: (p, l, v) => ctxCalls.push(['delete', p, l, v]),
    };
    ctxMenuMod.showContextMenuForElement(ctxCtrl, crossRow, 5, 5);
    for (const act of ['newSubfolder', 'togglePin', 'cut', 'copy', 'move', 'rename', 'color', 'delete']) {
        const fakeBtn = { dataset: { ctx: act } };
        await onCtxClick({
            stopPropagation() { },
            target: { closest: (sel) => (sel === '[data-ctx]' ? fakeBtn : null) },
        });
    }
    assert.deepEqual(ctxCalls, [
        ['newSubfolder', 'reports', 's3_archive'],
        ['togglePin', 'reports', 's3_archive'],
        ['move', ['reports'], 's3_archive'],
        ['copy', ['reports'], 's3_archive'],
        ['moveModal', 'reports', 'reports', true, 's3_archive'],
        ['rename', 'reports', 'reports', 's3_archive'],
        ['color', 'reports', 'reports', '#2563eb', 'star', 's3_archive'],
        ['delete', ['reports'], 'reports', 's3_archive'],
    ]);

    // 2. Multi-instance inline isFileManagerActive yields to sibling Browser & host inputs, and Lightbox ignores text inputs
    const prevDoc = globalThis.document;
    try {
        const rootA = createFakeEl('div');
        const rootB = createFakeEl('div');
        const inputInB = createFakeEl('input');
        inputInB.closest = (sel) => (sel.includes('liveux--file-manager-bundle--browser') ? rootB : null);
        const hostInput = createFakeEl('input');
        const bodyEl = createFakeEl('body');

        const ctrlA = new BrowserController();
        ctrlA.element = rootA;
        ctrlA.hasModalBackdropTarget = true;
        ctrlA.modalBackdropTarget = createFakeEl('div');
        ctrlA.modalBackdropTarget.classList.add('is-open');

        globalThis.document = { body: bodyEl, documentElement: createFakeEl('html'), activeElement: bodyEl, querySelector: () => null };
        assert.equal(ctrlA.isFileManagerActive(), true, 'Open modal keeps inline instance active when activeElement is document.body');

        globalThis.document.activeElement = inputInB;
        assert.equal(ctrlA.isFileManagerActive(), false, 'Inline instance with open modal must yield when focus is inside sibling Browser instance');

        let zoomResetCalls = 0;
        globalThis.document.activeElement = hostInput;
        kbMod.handleKeydown({
            isContextMenuOpen: () => false,
            isModalOpen: () => false,
            isSettingsPopoverOpen: () => false,
            isMobileSidebarOpen: () => false,
            isLightboxOpen: () => true,
            keyboardShortcutsValue: true,
            lightboxZoomReset: () => { zoomResetCalls += 1; },
        }, { key: '0', code: 'Digit0', preventDefault() { throw new Error('Must not preventDefault on INPUT during Lightbox'); } });
        assert.equal(zoomResetCalls, 0, 'Lightbox zoom/nav keys must not intercept typing inside an INPUT');
    } finally {
        globalThis.document = prevDoc;
    }

    // 3. PickerController readonly support (locks UI without requiring disabled on hidden/text inputs)
    const roPicker = new PickerController();
    roPicker.element = createFakeEl('div');
    roPicker.hasInputTarget = true;
    roPicker.inputTarget = createFakeEl('input');
    roPicker.inputTarget.type = 'text';
    roPicker.inputTarget.readOnly = true;
    assert.equal(roPicker.isDisabled(), false, 'Standard compact/input text target with native readonly attribute must remain interactive');
    roPicker.inputTarget.dataset.fmReadonly = '1';
    assert.equal(roPicker.isDisabled(), true, 'data-fm-readonly="1" from form attr.readonly must lock PickerController');

    const hiddenRoPicker = new PickerController();
    hiddenRoPicker.element = createFakeEl('div');
    hiddenRoPicker.hasInputTarget = true;
    hiddenRoPicker.inputTarget = createFakeEl('input');
    hiddenRoPicker.inputTarget.type = 'hidden';
    hiddenRoPicker.inputTarget.setAttribute('readonly', '');
    assert.equal(hiddenRoPicker.isDisabled(), true, 'Hidden input with readonly attribute must lock PickerController while remaining form-submittable');

    // 4. Recursive search: applyClientView filters modified item.meta tags & completeFetchDirectory avoids empty-root flash
    const recTagCtrl = new BrowserController();
    recTagCtrl.hasContentAreaTarget = true;
    recTagCtrl.contentAreaTarget = createFakeEl('div');
    recTagCtrl.trashMode = false;
    recTagCtrl.volumeValue = 'local';
    recTagCtrl.pathValue = '';
    recTagCtrl.recursiveSearch = true;
    recTagCtrl.searchQuery = '#promo';
    recTagCtrl.rawSearchQuery = '#promo';
    recTagCtrl.typeFilterValue = 'all';
    recTagCtrl.sortByValue = 'name';
    recTagCtrl.sortDirValue = 'asc';
    recTagCtrl.perPageValue = 24;
    recTagCtrl.pageValue = 1;
    const taggedItem = { kind: 'file', path: 'sub/banner.png', name: 'banner.png', category: 'image', isImage: true, meta: { tags: ['promo'] } };
    recTagCtrl.recursiveItems = [taggedItem];
    recTagCtrl.dirCache = new Map([['local::', []]]);
    recTagCtrl.dirMeta = new Map();
    recTagCtrl.selectedMap = new Map();
    recTagCtrl.getCapabilities = () => ({ foldersFirst: true });
    recTagCtrl.getIconSet = () => ({ icons: {}, ui: {}, badges: {} });
    recTagCtrl.applyClientView();
    assert.deepEqual(recTagCtrl.renderedPaths, ['sub/banner.png']);
    // Simulate removing #promo tag via File Metadata modal save
    taggedItem.meta = null;
    recTagCtrl._itemSearchCache?.delete?.(taggedItem);
    recTagCtrl._viewFilterCache = null;
    recTagCtrl.applyClientView();
    assert.deepEqual(recTagCtrl.renderedPaths, [], 'Item whose matching tag was removed must immediately filter out of recursive search view');

    const prevFetch = globalThis.fetch;
    try {
        globalThis.fetch = async () => ({
            status: 304,
            ok: false,
            headers: { get: () => null },
        });
        const callOrder = [];
        const flashCtrl = {
            isDisconnected: false,
            trashMode: false,
            navToken: 1,
            dirRequestToken: 1,
            listUrlValue: '/api/list',
            profileValue: 'default',
            volumeValue: 'local',
            pathValue: '',
            localeValue: 'en',
            sortByValue: 'name',
            sortDirValue: 'asc',
            perPageValue: 24,
            typeFilterValue: 'all',
            searchQuery: 'hero',
            rawSearchQuery: 'hero',
            recursiveSearch: true,
            recursiveItems: null,
            searchAbortController: null,
            dirCache: new Map([['local::', []]]),
            dirMeta: new Map([['local::', { serverPaginated: false }]]),
            dirEtags: new Map([['local::', '"etag-1"']]),
            cacheKey: (v, p) => `${v}::${p}`,
            isRecursiveQueryReady: () => true,
            setLoading: () => { },
            updatePerfBadge: () => { },
            persistLastLocation: () => { },
            buildBreadcrumbs: () => [],
            renderBreadcrumbs: () => { },
            applyClientView() { callOrder.push(['applyClientView', Array.isArray(this.recursiveItems)]); },
            async fetchRecursiveSearch() {
                callOrder.push(['fetchRecursiveSearch:start']);
                this.recursiveItems = [{ kind: 'file', path: 'sub/hero.png', name: 'hero.png' }];
                this.applyClientView();
            },
        };
        const fakeFetch304 = Promise.resolve({ status: 304, ok: false, headers: { get: () => null } });
        const ok304 = await navMod.completeFetchDirectory(flashCtrl, fakeFetch304, { signal: {} }, {
            volume: 'local', path: '', silent: false, serverRefresh: false, allowFallback: false,
            includeTree: false, persistLocation: false, requestToken: 1, expectedCacheKey: 'local::',
        });
        assert.equal(ok304, true);
        assert.deepEqual(callOrder, [
            ['fetchRecursiveSearch:start'],
            ['applyClientView', true],
        ], 'completeFetchDirectory must await fetchRecursiveSearch without flashing empty directory first');
    } finally {
        globalThis.fetch = prevFetch;
    }

    // 5. Warm dialog reuse syncs initialVolume, initialTypeFilter, and dataset.explicitVolume
    const warmRoot = createFakeEl('div');
    const warmCtrl = new BrowserController();
    Object.assign(warmCtrl, {
        _dialogOpenToken: 1,
        isDisconnected: false,
        element: warmRoot,
        trashMode: false,
        _pendingTrashEnter: false,
        _trashToggleToken: 0,
        _filterActionToken: 0,
        navToken: 1,
        multipleValue: false,
        modeValue: 'modal',
        localeValue: 'en',
        volumeValue: 'public',
        pathValue: '',
        defaultVolume: 'public',
        initialVolume: 'public',
        initialPath: '',
        initialTypeFilter: 'all',
        explicitVolumeRequested: false,
        rememberLastDirValue: false,
        typeFilterValue: 'all',
        rawSearchQuery: '',
        searchQuery: '',
        treeSearchQuery: '',
        recursiveItems: null,
        selectedMap: new Map(),
        dirCache: new Map([['private::banners', []]]),
        treeCache: new Map([['private', []]]),
        hideContextMenu: () => { },
        closeLightbox: () => { },
        closeModal: () => { },
        closeSettingsPopover: () => { },
        syncFullscreenButton: () => { },
        syncLocaleAttributes: () => { },
        syncSortDirButton: () => { },
        clearSelection: () => { },
        navigateTo: async (p, v) => { warmCtrl.pathValue = p; warmCtrl.volumeValue = v; return true; },
    });
    await navMod.onDialogOpened(warmCtrl, {
        detail: { volume: 'private', explicitVolume: true, path: 'banners', type: 'image' },
    }, 1);
    assert.equal(warmCtrl.initialVolume, 'private');
    assert.equal(warmCtrl.initialTypeFilter, 'image');
    assert.equal(warmRoot.dataset.explicitVolume, '1');
    assert.equal(warmRoot.dataset.requestedVolume, 'private');
    assert.equal(warmRoot.dataset.requestedPath, 'banners');
    assert.equal(warmRoot.dataset.requestedType, 'image');

    // 6. Six WYSIWYG adapter fixes (Summernote destroyed guard, Quill selection delete + new-img alt, Lexical batching + LinkNode, GrapesJS destroyed + empty alt, Trix re-read editor, Editor.js default holder + blur index)
    const prevWin6 = globalThis.window;
    const prevDoc6 = globalThis.document;
    try {
        // 6a. Summernote destroyed during modal open bails out
        let snInstance = { alive: true };
        const snCalls = [];
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => {
                    snInstance = null;
                    return [{ url: '/uploads/a.pdf', name: 'a.pdf', isImage: false }];
                },
            },
        };
        const snDestroyedRes = await summernoteMod.openFileManagerForSummernote({
            data: (k) => (k === 'summernote' ? snInstance : null),
            summernote: (cmd) => snCalls.push(cmd),
        });
        assert.deepEqual(snDestroyedRes, []);
        assert.deepEqual(snCalls, ['saveRange'], 'Destroyed Summernote must not call restoreRange/insert after modal close');

        // 6b. Quill deletes selected range once on valid insert and sets alt on the newly inserted duplicate-URL <img>
        const existingImg = createFakeEl('img');
        existingImg.setAttribute('src', '/uploads/dup.png');
        existingImg.setAttribute('alt', 'First Alt');
        const newImg = createFakeEl('img');
        newImg.setAttribute('src', '/uploads/dup.png');
        const qImgs = [existingImg];
        const qLog = [];
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [{ url: '/uploads/dup.png', name: 'dup.png', isImage: true, meta: { alt: 'Second Alt' } }],
            },
        };
        await quillMod.openFileManagerForQuill({
            root: { isConnected: true, querySelectorAll: () => [...qImgs] },
            getSelection: () => ({ index: 2, length: 5 }),
            getLength: () => 20,
            deleteText: (idx, len, src) => qLog.push(['del', idx, len, src]),
            insertEmbed: (idx, type, val) => { qLog.push(['embed', idx, type, val]); qImgs.push(newImg); },
            insertText: (idx, txt) => qLog.push(['txt', idx, txt]),
            setSelection: () => { },
        });
        assert.deepEqual(qLog[0], ['del', 2, 5, 'user']);
        assert.equal(existingImg.getAttribute('alt'), 'First Alt');
        assert.equal(newImg.getAttribute('alt'), 'Second Alt');

        // 6c. Lexical batches createNode items in one update() & inserts LinkNode+TextNode on collapsed selection
        let lexUpdates = 0;
        let lexInsertedNodes = null;
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [
                    { url: '/uploads/1.png', name: '1.png', isImage: true },
                    { url: '/uploads/2.png', name: '2.png', isImage: true },
                ],
            },
        };
        await lexicalMod.openFileManagerForLexical({
            dispatchCommand: () => false,
            update: (fn) => { lexUpdates += 1; fn(); },
        }, {
            multiple: true,
            createNode: ({ url }) => ({ url }),
            insertNodes: (nodes) => { lexInsertedNodes = nodes; },
        });
        assert.equal(lexUpdates, 1, 'Lexical createNode insertions must batch into a single editor.update() transaction');
        assert.equal(lexInsertedNodes.length, 2);

        class FakeTextNode { constructor(t) { this.text = t; } }
        class FakeLinkNode { constructor(u, a) { this.url = u; this.attrs = a; this.kids = []; } append(n) { this.kids.push(n); } }
        const collapsedInserted = [];
        let fallbackCmdCalls = 0;
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [{ url: '/uploads/guide.pdf', name: 'Guide', isImage: false }],
            },
        };
        const collapsedSel = { isCollapsed: () => true, insertNodes: (nodes) => collapsedInserted.push(...nodes) };
        await lexicalMod.openFileManagerForLexical({
            _nodes: new Map([['link', { klass: FakeLinkNode }], ['text', { klass: FakeTextNode }]]),
            _pendingEditorState: { _selection: collapsedSel },
            getEditorState: () => ({ _selection: collapsedSel }),
            dispatchCommand: () => { fallbackCmdCalls += 1; return true; },
            update: (fn) => fn(),
        }, { insertLinkCommand: { type: 'TOGGLE_LINK_COMMAND' } });
        assert.equal(fallbackCmdCalls, 0);
        assert.equal(collapsedInserted.length, 2);
        assert.equal(collapsedInserted[0].url, '/uploads/guide.pdf');
        assert.equal(collapsedInserted[0].kids[0].text, 'Guide');

        // 6d. GrapesJS bails when em.destroyed and overwrites stale alt when replacing image with empty alt
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [{ url: '/uploads/clean.png', name: '', isImage: true, meta: { alt: '' } }],
            },
        };
        assert.deepEqual(await grapesMod.openFileManagerForGrapesJs({
            em: { destroyed: true },
            getSelected: () => null,
        }), []);
        let updatedAttrs = null;
        await grapesMod.openFileManagerForGrapesJs({
            getSelected: () => ({
                is: (t) => t === 'image',
                set: () => { },
                addAttributes: (a) => { updatedAttrs = a; },
            }),
        });
        assert.deepEqual(updatedAttrs, { alt: '' }, 'Replacing selected GrapesJS image with empty alt must clear stale alt attribute');

        // 6e. Trix re-reads trixElement.editor after await openFromAdapter
        const newTrixInserted = [];
        const trixEl = {
            isConnected: true,
            editor: { insertHTML: () => { throw new Error('Stale pre-await Trix editor must not be used'); } },
        };
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => {
                    trixEl.editor = { insertHTML: (h) => newTrixInserted.push(h) };
                    return [{ url: '/uploads/new.webp', name: 'new.webp', isImage: true }];
                },
            },
        };
        await trixMod.openFileManagerForTrix(trixEl);
        assert.equal(newTrixInserted.length, 1);

        // 6f. Editor.js defaults omitted configuration.holder to 'editorjs' & appends at getBlocksCount() when unfocused
        let defaultHolderEl = { isConnected: true };
        globalThis.document = { getElementById: (id) => (id === 'editorjs' ? defaultHolderEl : null) };
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => {
                    defaultHolderEl = null;
                    return [{ url: '/uploads/a.webp', name: 'a.webp', isImage: true }];
                },
            },
        };
        const ejsUnmounted = await editorJsMod.openFileManagerForEditorJs({
            configuration: {},
            blocks: { insert: () => { throw new Error('Unmounted default #editorjs holder must bail'); } },
        });
        assert.deepEqual(ejsUnmounted, []);

        defaultHolderEl = { isConnected: true };
        const ejsCalls = [];
        globalThis.window = {
            LiveUXFileManager: {
                open: async () => [
                    { url: '/uploads/1.webp', name: '1.webp', isImage: true },
                    { url: '/uploads/2.pdf', name: '2.pdf', isImage: false },
                ],
            },
        };
        await editorJsMod.openFileManagerForEditorJs({
            configuration: {},
            blocks: {
                getCurrentBlockIndex: () => -1,
                getBlocksCount: () => 3,
                insert: (...args) => ejsCalls.push(args),
            },
        }, { multiple: true });
        assert.equal(ejsCalls[0][3], 3, 'Unfocused Editor.js must append first block at index === getBlocksCount()');
        assert.equal(ejsCalls[1][3], 4, 'Unfocused Editor.js must increment explicit insert index per block');
    } finally {
        globalThis.window = prevWin6;
        globalThis.document = prevDoc6;
    }
});

test('124. DropzoneController: validation, direct S3 + fallback upload progress, library 1-click select, hidden input + event sync, XSS escape & disconnect abort', async () => {
    const DropzoneController = await loadStimulusController('controllers/dropzone_controller.js');
    const prevFetch = globalThis.fetch;
    const prevXhr = globalThis.XMLHttpRequest;
    const prevFormData = globalThis.FormData;

    try {
        class FakeFormData {
            constructor() { this._entries = []; }
            append(k, v) { this._entries.push([k, v]); }
        }
        globalThis.FormData = FakeFormData;

        const dz = new DropzoneController();
        const dispatchedEvents = [];
        const inputEvents = [];
        dz.element = {
            ...createFakeEl('div'),
            dispatchEvent: (ev) => { dispatchedEvents.push(ev); return true; },
        };
        dz.hasInputTarget = true;
        dz.inputTarget = {
            value: '',
            disabled: false,
            readOnly: false,
            getAttribute: () => null,
            setAttribute: () => {},
            dispatchEvent: (ev) => { inputEvents.push(ev.type); return true; },
        };
        dz.hasDropAreaTarget = true;
        dz.dropAreaTarget = createFakeEl('div');
        dz.hasFileInputTarget = true;
        dz.fileInputTarget = { disabled: false, value: '' };
        dz.hasSelectedListTarget = true;
        dz.selectedListTarget = createFakeEl('div');
        dz.hasAlertTarget = true;
        dz.alertTarget = createFakeEl('div');
        dz.hasProgressBoxTarget = true;
        dz.progressBoxTarget = createFakeEl('div');
        dz.hasProgressNameTarget = true;
        dz.progressNameTarget = createFakeEl('span');
        dz.hasProgressPctTarget = true;
        dz.progressPctTarget = createFakeEl('span');
        dz.hasProgressBarTarget = true;
        dz.progressBarTarget = createFakeEl('div');
        dz.hasProgressTrackTarget = true;
        dz.progressTrackTarget = createFakeEl('div');
        dz.hasLibraryGridTarget = true;
        dz.libraryGridTarget = createFakeEl('div');
        dz.hasLibraryCountTarget = true;
        dz.libraryCountTarget = createFakeEl('span');

        dz.profileValue = 'uye_baski';
        dz.volumeValue = 'baski';
        dz.pathValue = '';
        dz.nameValue = 'baski_dosya';
        dz.multipleValue = false;
        dz.maxFilesValue = 0;
        dz.showLibraryValue = true;
        dz.returnTypeValue = 'path';
        dz.localeValue = 'tr';
        dz.csrfTokenValue = 'tok123';
        dz.endpointsValue = {
            uploadUrl: '/_fm/upload',
            listUrl: '/_fm/api/list',
            thumbUrl: '/_fm/thumb',
            downloadUrl: '/_fm/download',
            presignUrl: '/_fm/presign',
            presignCompleteUrl: '/_fm/presign/complete',
            presignAbortUrl: '/_fm/presign/abort',
        };
        dz.directUploadValue = {
            enabled: true,
            driver: 'AwsS3',
            minSize: 100,
            maxSize: 10_000_000,
            fallbackToServer: true,
            serverSideImages: false,
        };
        dz.chunkConfigValue = { enabled: false, size: 2_097_152 };
        dz.uploadAllowValue = ['image/png', 'application/pdf'];
        dz.uploadDenyValue = ['text/html'];
        dz.maxSizeValue = 5_000_000;
        dz.maxSizeLabelValue = '5M';
        dz.canUploadValue = true;
        dz.disabledValue = false;
        dz.readonlyValue = false;
        dz.i18nValue = {
            'errors.file_too_large': 'Max %max%',
            'errors.file_type_denied': 'Denied',
            'dropzone_widget.remove': 'Remove',
            'units.b': 'B',
            'units.kb': 'KB',
            'units.mb': 'MB',
            'units.gb': 'GB',
        };

        dz.connect();

        // 1. Pre-flight validation (including Direct S3 > server maxSizeValue allowed when directUpload enabled)
        assert.equal(dz._validateFile({ name: 'bad.html', type: 'text/html', size: 10 }), 'Denied');
        assert.equal(dz._validateFile({ name: 'huge-direct.png', type: 'image/png', size: 9_000_000 }), null, 'Direct S3 eligible file within directUpload.maxSize must pass _validateFile');
        assert.equal(dz._validateFile({ name: 'too-huge.png', type: 'image/png', size: 15_000_000 }), 'Max 9.5 MB');
        assert.equal(dz._validateFile({ name: 'logo.png', type: 'image/png', size: 500 }), null);

        // 1b. openFileDialog() ignores synthetic bubbling click from fileInputTarget (no infinite recursion)
        let fileClickCount = 0;
        dz.fileInputTarget.click = () => { fileClickCount += 1; };
        dz.openFileDialog({ target: dz.fileInputTarget });
        assert.equal(fileClickCount, 0, 'openFileDialog must ignore clicks originating from fileInputTarget');

        // 2. Library load (ApiController::list data.items contract + folder filtering + sortBy=date + XSS escaping + 1-click select)
        let seenListUrl = '';
        globalThis.fetch = async (url) => {
            if (String(url).includes('/_fm/api/list')) {
                seenListUrl = String(url);
                return {
                    ok: true,
                    json: async () => ({
                        items: [
                            { kind: 'folder', path: 'sub', name: 'sub' },
                            { kind: 'file', path: 'logo-1.png', name: '<img src=x onerror=alert(1)>.png', extension: 'png', isImage: true, size: 1536, lastModified: 1700000123 },
                            { kind: 'file', path: '../escape.png', name: 'escape.png', extension: 'png', isImage: true },
                        ],
                    }),
                };
            }
            return { ok: true, json: async () => ({ ok: true }) };
        };

        await dz.loadLibrary();
        assert.match(seenListUrl, /sortBy=date/, 'loadLibrary must request sortBy=date');
        assert.equal(dz._libraryItems.length, 1, 'Folders and traversal paths must be filtered out');
        assert.equal(dz._libraryItems[0].sizeFormatted, '1.5 KB');
        assert.match(dz._libraryItems[0].thumbUrl, /v=1700000123/);
        assert.equal(dz._libraryItems[0].thumbUrl.includes('w=160'), false);
        assert.equal(dz.libraryGridTarget.innerHTML.includes('<img src=x'), false, 'Filename must be HTML-escaped');
        assert.equal(dz.libraryCountTarget.textContent, '1');

        dz.selectFromLibrary({ currentTarget: { dataset: { index: '0' } } });
        assert.equal(dz.inputTarget.value, 'logo-1.png');
        assert.deepEqual(inputEvents.slice(-2), ['input', 'change']);
        assert.equal(dispatchedEvents.at(-1).type, 'liveux-fm:dropzone-select');
        assert.equal(dispatchedEvents.at(-1).detail.source, 'library');
        assert.equal(dispatchedEvents.at(-1).detail.value, 'logo-1.png');

        // 2b. returnType='json' with multiple=true does not double-encode & hydrates cleanly
        dz.returnTypeValue = 'json';
        dz.multipleValue = true;
        dz._selectedItems = [];
        dz._applySelection(dz._libraryItems[0], 'library');
        const parsedJsonVal = JSON.parse(dz.inputTarget.value);
        assert.equal(Array.isArray(parsedJsonVal), true);
        assert.equal(typeof parsedJsonVal[0], 'object', 'returnType=json multiple must store objects, not double-encoded JSON strings');
        assert.equal(parsedJsonVal[0].path, 'logo-1.png');
        dz._selectedItems = [];
        dz._hydrateFromInput();
        assert.equal(dz._selectedItems.length, 1);
        assert.equal(dz._selectedItems[0].path, 'logo-1.png');
        dz.returnTypeValue = 'path';
        dz.multipleValue = false;

        // 3. Direct S3 upload uses X-LiveUX-FM-CSRF, skips host/content-length, and falls back to server upload with 0-100% progress
        const progressUpdates = [];
        const origUpdate = dz._updateProgress.bind(dz);
        dz._updateProgress = (name, pct) => { progressUpdates.push(pct); origUpdate(name, pct); };

        let presignCsrfHeader = null;
        let serverCsrfHeader = null;
        globalThis.fetch = async (url, opts) => {
            if (String(url).includes('/_fm/presign')) {
                presignCsrfHeader = opts?.headers?.['X-LiveUX-FM-CSRF'] || null;
                return { ok: false, status: 422, json: async () => ({ ok: false, code: 'errors.direct_upload_unsupported', error: 'Use server' }) };
            }
            return { ok: true, json: async () => ({ ok: true }) };
        };
        globalThis.XMLHttpRequest = class FakeXhr {
            constructor() { this.upload = {}; this.headers = {}; }
            open(m, u) { this.method = m; this.url = u; }
            setRequestHeader(k, v) { this.headers[k] = v; }
            send() {
                serverCsrfHeader = this.headers['X-LiveUX-FM-CSRF'] || null;
                if (typeof this.upload.onprogress === 'function') {
                    this.upload.onprogress({ lengthComputable: true, loaded: 50, total: 100 });
                }
                this.status = 200;
                this.responseText = JSON.stringify({ ok: true, item: { path: 'uploaded-logo.png', name: 'uploaded-logo.png', extension: 'png', isImage: true, size: 500 } });
                if (typeof this.onload === 'function') this.onload();
            }
            abort() {}
        };

        await dz._handleFiles([{ name: 'uploaded-logo.png', type: 'image/png', size: 500 }]);
        assert.equal(presignCsrfHeader, 'tok123', 'Presign request must send X-LiveUX-FM-CSRF header');
        assert.equal(serverCsrfHeader, 'tok123', 'Server upload must send X-LiveUX-FM-CSRF header');
        assert.equal(dz.inputTarget.value, 'uploaded-logo.png');
        const selectEvents = dispatchedEvents.filter((e) => e?.type === 'liveux-fm:dropzone-select');
        assert.equal(selectEvents.at(-1).detail.source, 'upload');
        const queueEvents = dispatchedEvents.filter((e) => e?.type === 'liveux-fm:dropzone-queue-change');
        assert.equal(queueEvents.at(-1).detail.canSubmit, true);
        assert.equal(progressUpdates.includes(50), true);
        assert.equal(progressUpdates.includes(100), true);

        // 3a. publicUrlPrefixValue resolves public URL consistently for uploaded items
        dz.publicUrlPrefixValue = '/uploads/baski/uyeler/uye-42';
        const extractedPublic = dz._extractUploadedItem({ item: { path: 'sub/logo.png', name: 'logo.png', size: 120 } }, null);
        assert.equal(extractedPublic.url, '/uploads/baski/uyeler/uye-42/sub/logo.png');

        // 3a2. pathValueChanged invalidates _libraryLoaded, _prependToLibrary guards unloaded state, and sibling upload sync updates loaded library
        dz._libraryLoaded = false;
        dz._libraryItems = [];
        dz._prependToLibrary({ path: 'ignored-unloaded.png', name: 'ignored-unloaded.png' });
        assert.equal(dz._libraryItems.length, 0, '_prependToLibrary must not mutate unloaded library');
        dz._libraryLoaded = true;
        dz._handleSiblingUploaded({ detail: { sourceEl: {}, profile: 'uye_baski', volume: 'baski', path: '', item: { path: 'sibling-logo.png', name: 'sibling-logo.png', isImage: true } } });
        assert.equal(dz._libraryItems[0]?.path, 'sibling-logo.png', 'Sibling upload event must prepend to matching loaded library');
        dz.pathValueChanged();
        assert.equal(dz._libraryLoaded, false, 'pathValueChanged must invalidate _libraryLoaded');

        // 3a3. Sweep-104: empty File.type allowed through MIME uploadAllow for server finfo check, & private download URL hydration restores filename/thumb
        assert.equal(dz._validateFile({ name: 'photo.avif', type: '', size: 100 }), null, 'Empty browser File.type must not be hard-blocked by MIME allowlist');
        assert.equal(dz._validateFile({ name: 'photo.png', type: 'image/png; charset=binary', size: 100 }), null, 'Parameterized MIME must match uploadAllow');
        const hydratedPrivate = dz._hydrateScalarValue('/_fm/download?profile=uye_baski&path=folder%2Fhero+photo.jpg&inline=1');
        assert.equal(hydratedPrivate.path, 'folder/hero photo.jpg');
        assert.equal(hydratedPrivate.name, 'hero photo.jpg');
        assert.equal(hydratedPrivate.isImage, true);
        assert.equal(hydratedPrivate.thumbUrl.includes('/_fm/thumb'), true);
        const hydratedEncodedPublic = dz._hydrateScalarValue('/uploads/my%20logo%202.png');
        assert.equal(hydratedEncodedPublic.name, 'my logo 2.png');

        // 3a4. Sweep-105: cross-origin /download?path= must NOT hydrate into local private thumbUrl, and decoded paths must NOT double-decode %25
        const hydratedCrossOrigin = dz._hydrateScalarValue('https://evil.example/download?path=private/secret.png');
        assert.equal(hydratedCrossOrigin.thumbUrl.includes('/_fm/thumb'), false, 'Cross-origin /download must never map to local private /thumb');
        const hydratedPercentPath = dz._hydrateScalarValue('promo/100%25.png');
        assert.equal(hydratedPercentPath.name, '100%25.png', 'Literal %25 in relative path must not be double-decoded');

        // 3b. _putBlobToSignedUrl rejects relative paths & data: URLs
        await assert.rejects(() => dz._putBlobToSignedUrl('/same-origin/upload', {}, {}, null));
        await assert.rejects(() => dz._putBlobToSignedUrl('data:image/png;base64,AAAA', {}, {}, null));

        // 4. disconnect() aborts active XHR and sends keepalive presign abort with X-LiveUX-FM-CSRF
        let xhrAborted = false;
        let abortKeepalive = false;
        let abortCsrfHeader = null;
        dz._activeXhr = { abort: () => { xhrAborted = true; } };
        dz._activePresignToken = 'tok-abort';
        globalThis.fetch = async (url, opts) => {
            if (String(url).includes('/_fm/presign/abort')) {
                abortKeepalive = Boolean(opts?.keepalive);
                abortCsrfHeader = opts?.headers?.['X-LiveUX-FM-CSRF'] || null;
            }
            return { ok: true, json: async () => ({ ok: true }) };
        };
        dz.disconnect();
        assert.equal(xhrAborted, true);
        assert.equal(abortKeepalive, true);
        assert.equal(abortCsrfHeader, 'tok123');
    } finally {
        globalThis.fetch = prevFetch;
        globalThis.XMLHttpRequest = prevXhr;
        globalThis.FormData = prevFormData;
    }
});

test('Production Stability: Dropzone filesOnly/recursive library, single-pass t(), overwrite refresh, drag-while-uploading guard, CSP image error fallback, dark mode CSS & RTL lightbox', async () => {
    const DropzoneController = await loadStimulusController('controllers/dropzone_controller.js');
    const dz = new DropzoneController();
    dz.profileValue = 'uye_baski';
    dz.volumeValue = 'baski';
    dz.pathValue = '';
    dz.multipleValue = true;
    dz.maxFilesValue = 5;
    dz.showLibraryValue = true;
    dz.recursiveLibraryValue = true;
    dz.canUploadValue = true;
    dz.disabledValue = false;
    dz.readonlyValue = false;
    dz.publicUrlPrefixValue = '/uploads/baski';
    dz.endpointsValue = { listUrl: '/_fm/api/list', thumbUrl: '/_fm/thumb', downloadUrl: '/_fm/download' };
    dz.i18nValue = {
        'dropzone_widget.library_loading': 'Loading...',
        'dropzone_widget.library_empty': 'Empty',
        'dropzone_widget.library_error': 'Error',
        'dropzone_widget.remove': 'Remove',
        'errors.file_too_large': '%name% exceeds %max%',
    };
    dz.element = {
        dispatchEvent: () => true,
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    dz.hasLibraryGridTarget = true;
    dz.libraryGridTarget = createFakeEl('div');
    dz.hasLibraryCountTarget = true;
    dz.libraryCountTarget = createFakeEl('span');
    dz.hasSelectedListTarget = true;
    dz.selectedListTarget = createFakeEl('div');
    dz.hasDropAreaTarget = true;
    dz.dropAreaTarget = createFakeEl('div');
    dz.hasProgressBoxTarget = true;
    dz.progressBoxTarget = createFakeEl('div');
    dz.hasInputTarget = false;
    dz.hasAlertTarget = false;
    dz._disconnected = false;
    dz._selectedItems = [];
    dz._libraryItems = [];
    dz._libraryTotal = 0;
    dz._libraryPage = 1;
    dz._libraryTotalPages = 1;
    dz._libraryItemsVersion = 0;
    dz._libraryRenderedVersion = -1;
    dz._librarySeq = 0;
    dz._pendingSiblingItems = [];
    dz._dragDepth = 0;
    dz._uploading = false;

    // 1. Single-pass t() does not corrupt placeholder-like substrings inside replacement values
    assert.equal(
        dz.t('errors.file_too_large', { '%name%': 'promo_%max%.png', '%max%': '10M' }),
        'promo_%max%.png exceeds 10M',
    );

    // 2. loadLibrary sends filesOnly=1, type=file, recursive=1, updates total badge & renders Load more button
    const prevFetch = globalThis.fetch;
    let capturedUrl = '';
    try {
        globalThis.fetch = async (url) => {
            capturedUrl = String(url);
            return {
                ok: true,
                json: async () => ({
                    items: [{ kind: 'file', path: '2026/12/a.png', name: 'a.png', extension: 'png', isImage: true, size: 120 }],
                    total: 60,
                    page: 1,
                    totalPages: 2,
                }),
            };
        };
        await dz.loadLibrary(true, 1);
    } finally {
        globalThis.fetch = prevFetch;
    }
    assert.match(capturedUrl, /filesOnly=1/);
    assert.match(capturedUrl, /type=file/);
    assert.match(capturedUrl, /recursive=1/);
    assert.equal(dz.libraryCountTarget.textContent, '60');
    assert.match(dz.libraryGridTarget.innerHTML, /liveux-fm-dz-lib-more/);

    // 3. Overwriting an already-selected file in multiple mode refreshes its metadata/thumb
    dz._selectedItems = [{ path: 'a.png', name: 'a.png', size: 100, sizeFormatted: '100 B', thumbUrl: '/_fm/thumb?v=1' }];
    dz._applySelection({ path: 'a.png', name: 'a.png', size: 500, sizeFormatted: '500 B', thumbUrl: '/_fm/thumb?v=2' }, 'upload');
    assert.equal(dz._selectedItems.length, 1);
    assert.equal(dz._selectedItems[0].thumbUrl, '/_fm/thumb?v=2');

    // 4. Drag enter/over blocked while uploading & _setProgressVisible toggles is-uploading / aria-busy
    dz._uploading = true;
    dz._setProgressVisible(true);
    assert.equal(dz.dropAreaTarget.classList.contains('is-uploading'), true);
    assert.equal(dz.dropAreaTarget.getAttribute('aria-busy'), 'true');
    const dt = { dropEffect: 'copy' };
    dz.onDragEnter({ preventDefault: () => {} });
    dz.onDragOver({ preventDefault: () => {}, dataTransfer: dt });
    assert.equal(dz.dropAreaTarget.classList.contains('is-dragover'), false);
    assert.equal(dt.dropEffect, 'none');

    // 5. CSS dark mode, Tailwind v3 token isolation, color-scheme & RTL lightbox arrows
    const bundleRoot = path.resolve(__dirname, '../..');
    const dzCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/dropzone.css'), 'utf8');
    assert.doesNotMatch(dzCss, /var\(--background\b/, 'dropzone.css must not read unprefixed --background (breaks Tailwind v3 HSL tokens)');
    assert.match(dzCss, /\[data-bs-theme="dark"\]/);
    assert.match(dzCss, /\[data-theme="dark"\]/);
    assert.match(dzCss, /color-scheme:\s*dark;/);
    assert.doesNotMatch(dzCss, /@media \(prefers-color-scheme: dark\)/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss, /color-scheme:\s*dark;/);
    assert.match(coreCss, /color-scheme:\s*light;/);

    const lightboxSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lightboxSrc, /data-lb-nav="prev"[^>]*>‹<\/button>/);
    assert.match(lightboxSrc, /data-lb-nav="next"[^>]*>›<\/button>/);
    assert.match(coreCss, /\[data-lb-nav\][\s\S]*?transform:\s*scaleX\(-1\);/);

    const dzTwig = fs.readFileSync(path.join(bundleRoot, 'templates/components/Dropzone.html.twig'), 'utf8');
    assert.match(dzTwig, /data-fm-color-scheme/);
    assert.match(dzTwig, /role="tablist" aria-label=/);
    assert.match(dzTwig, /_attrLower matches '\/\^data-model/);
    assert.match(dzTwig, /dropzone_widget\.readonly_notice/);
});

test('Sweep 107 Production Stability: Dropzone refresh=1 cache bypass, in-flight self-upload queue, form.reset() & CSS token isolation', async () => {
    const DropzoneController = await loadStimulusController('controllers/dropzone_controller.js');
    const dz = new DropzoneController();
    const formListeners = new Map();
    const fakeForm = {
        addEventListener: (ev, fn) => formListeners.set(ev, fn),
        removeEventListener: (ev) => formListeners.delete(ev),
    };
    const fakeInput = createFakeEl('input');
    fakeInput.value = 'initial/logo.png';
    fakeInput.form = fakeForm;
    fakeInput.dispatchEvent = () => true;

    dz.profileValue = 'uye_baski';
    dz.volumeValue = 'baski';
    dz.pathValue = '';
    dz.multipleValue = false;
    dz.maxFilesValue = 0;
    dz.showLibraryValue = true;
    dz.recursiveLibraryValue = false;
    dz.canUploadValue = true;
    dz.disabledValue = false;
    dz.readonlyValue = false;
    dz.returnTypeValue = 'path';
    dz.publicUrlPrefixValue = '/uploads/baski';
    dz.endpointsValue = { listUrl: '/_fm/api/list', thumbUrl: '/_fm/thumb', downloadUrl: '/_fm/download' };
    dz.i18nValue = {
        'dropzone_widget.library_loading': 'Loading...',
        'dropzone_widget.library_empty': 'Empty',
        'dropzone_widget.library_error': 'Error',
        'dropzone_widget.remove': 'Remove',
    };
    dz.element = createFakeEl('div');
    dz.hasInputTarget = true;
    dz.inputTarget = fakeInput;
    dz.hasLibraryGridTarget = true;
    dz.libraryGridTarget = createFakeEl('div');
    dz.hasLibraryCountTarget = true;
    dz.libraryCountTarget = createFakeEl('span');
    dz.hasSelectedListTarget = true;
    dz.selectedListTarget = createFakeEl('div');
    dz.hasDropAreaTarget = true;
    dz.dropAreaTarget = createFakeEl('div');
    dz.hasProgressBoxTarget = true;
    dz.progressBoxTarget = createFakeEl('div');
    dz.hasAlertTarget = false;
    dz.connect();

    // 1. form.reset() restores initial input value and selected item state
    dz._applySelection({ path: 'changed/new.png', name: 'new.png', isImage: true }, 'upload');
    assert.equal(fakeInput.value, 'changed/new.png');
    assert.equal(typeof formListeners.get('reset'), 'function');
    formListeners.get('reset')();
    await new Promise((r) => queueMicrotask(r));
    assert.equal(fakeInput.value, 'initial/logo.png');
    assert.equal(dz._selectedItems.length, 1);
    assert.equal(dz._selectedItems[0].path, 'initial/logo.png');

    // 2. refreshLibrary() sends refresh=1 while loadMoreLibrary() omits refresh=1, and in-flight self-upload is preserved
    const prevFetch = globalThis.fetch;
    const urls = [];
    let resolveInitialFetch;
    try {
        globalThis.fetch = (url) => {
            urls.push(String(url));
            if (urls.length === 1) {
                return new Promise((resolve) => {
                    resolveInitialFetch = () => resolve({
                        ok: true,
                        json: async () => ({
                            items: [{ kind: 'file', path: 'old.png', name: 'old.png', extension: 'png', isImage: true, size: 50 }],
                            total: 2,
                            page: 1,
                            totalPages: 2,
                        }),
                    });
                });
            }
            return Promise.resolve({
                ok: true,
                json: async () => ({
                    items: [{ kind: 'file', path: 'page2.png', name: 'page2.png', extension: 'png', isImage: true, size: 60 }],
                    total: 2,
                    page: 2,
                    totalPages: 2,
                }),
            });
        };

        const initialPromise = dz.loadLibrary(true, 1, true);
        // Upload finishes while initial loadLibrary() is still in flight
        dz._prependToLibrary({ path: 'fresh_upload.png', name: 'fresh_upload.png', isImage: true, size: 99 });
        resolveInitialFetch();
        await initialPromise;

        assert.match(urls[0], /refresh=1/, 'refreshLibrary / bypassServerCache must pass refresh=1');
        assert.equal(dz._libraryItems[0].path, 'fresh_upload.png', 'In-flight self-upload must be queued and prepended after initial loadLibrary resolves');

        await dz.loadMoreLibrary();
        assert.doesNotMatch(urls[1], /refresh=1/, 'Pagination append must NOT pass refresh=1');
    } finally {
        globalThis.fetch = prevFetch;
        dz.disconnect();
    }
    assert.equal(formListeners.has('reset'), false, 'disconnect() must detach form reset listener');

    // 3. dropzone.css Sweep 107 specificity, flex-wrap, min-width and non-compounded opacity
    const bundleRoot = path.resolve(__dirname, '../..');
    const dzCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/dropzone.css'), 'utf8');
    assert.match(dzCss, /:where\(\.liveux-fm-dz\)/);
    assert.match(dzCss, /\.liveux-fm-dz:not\(\.is-disabled\)\s+\.liveux-fm-dz-area\.is-locked/);
    assert.match(dzCss, /\.liveux-fm-dz--minimal\s+\.liveux-fm-dz-copy[\s\S]*?flex-wrap:\s*wrap;/);
    assert.match(dzCss, /\.liveux-fm-dz--avatar\s+\.liveux-fm-dz-panel:not\(\.liveux-fm-dz-library\)[\s\S]*?min-width:\s*0;/);
});

test('Deferred Upload (autoUpload: false): local queue, objectURL cleanup, queue-change event, idempotent partial retry, rollbackSessionUploads & form submit interception', async () => {
    const DropzoneController = await loadStimulusController('controllers/dropzone_controller.js');
    const createdBlobs = [];
    const revokedBlobs = [];
    const prevCreateObj = URL.createObjectURL;
    const prevRevokeObj = URL.revokeObjectURL;
    const prevFetch = globalThis.fetch;

    URL.createObjectURL = (f) => {
        const u = `blob:test/${createdBlobs.length + 1}-${f.name}`;
        createdBlobs.push(u);
        return u;
    };
    URL.revokeObjectURL = (u) => {
        revokedBlobs.push(u);
    };

    try {
        const dz = new DropzoneController();
        const formListeners = new Map();
        let requestSubmitCount = 0;
        const fakeForm = {
            hasAttribute: () => false,
            addEventListener: (ev, fn) => formListeners.set(ev, fn),
            removeEventListener: (ev) => formListeners.delete(ev),
            requestSubmit: () => { requestSubmitCount += 1; },
        };
        const fakeInput = createFakeEl('input');
        fakeInput.value = '';
        fakeInput.form = fakeForm;
        fakeInput.dispatchEvent = () => true;

        const queueEvents = [];
        dz.element = createFakeEl('div');
        dz.element.hasAttribute = () => false;
        dz.element.dispatchEvent = (ev) => {
            if (ev?.type === 'liveux-fm:dropzone-queue-change') {
                queueEvents.push(ev.detail);
            }
            return true;
        };
        dz.profileValue = 'uye_dekont';
        dz.volumeValue = 'dekontlar';
        dz.pathValue = '';
        dz.nameValue = 'dekont_dosya';
        dz.multipleValue = true;
        dz.maxFilesValue = 5;
        dz.showLibraryValue = true;
        dz.autoUploadValue = false;
        dz.recursiveLibraryValue = false;
        dz.returnTypeValue = 'path';
        dz.canUploadValue = true;
        dz.disabledValue = false;
        dz.readonlyValue = false;
        dz.maxSizeValue = 5 * 1024 * 1024;
        dz.uploadAllowValue = ['image/png', 'application/pdf'];
        dz.uploadDenyValue = [];
        dz.csrfTokenValue = 'csrf-123';
        dz.endpointsValue = {
            uploadUrl: '/_fm/upload',
            rollbackUrl: '/_fm/upload/rollback',
            listUrl: '/_fm/api/list',
            thumbUrl: '/_fm/thumb',
            downloadUrl: '/_fm/download',
        };
        dz.i18nValue = {
            'dropzone_widget.remove': 'Remove',
            'dropzone_widget.queued': 'Pending upload',
            'dropzone_widget.uploaded_pending_submit': 'Uploaded',
            'dropzone_widget.upload_partial_error': 'Partial failure.',
            'dropzone_widget.uploading_before_submit': 'Uploading before submit...',
            'dropzone_widget.uploading': 'Uploading...',
            'errors.upload_failed': 'Upload failed.',
            'errors.file_too_large': 'Too large %max%',
            'errors.file_type_denied': 'Denied',
        };
        dz.hasInputTarget = true;
        dz.inputTarget = fakeInput;
        dz.hasSelectedListTarget = true;
        dz.selectedListTarget = createFakeEl('div');
        dz.hasDropAreaTarget = true;
        dz.dropAreaTarget = createFakeEl('div');
        dz.hasProgressBoxTarget = true;
        dz.progressBoxTarget = createFakeEl('div');
        dz.hasAlertTarget = true;
        dz.alertTarget = createFakeEl('div');
        dz.hasLibraryGridTarget = false;
        dz.hasLibraryCountTarget = false;
        dz.connect();

        let uploadAttempts = [];
        let fail3Attempts = 0;
        dz._uploadSingleFile = async (file) => {
            uploadAttempts.push(file.name);
            if (file.name === 'fail3.pdf' && ++fail3Attempts === 1) {
                throw new Error('Server rejected #3');
            }
            return {
                path: `uploads/${file.name}`,
                name: file.name,
                extension: file.name.split('.').pop(),
                isImage: file.name.endsWith('.png'),
                url: `/uploads/${file.name}`,
                thumbUrl: '',
                size: file.size,
                sizeFormatted: '1 KB',
                lastModified: 1700000000,
                _rollbackToken: `rb-tok-${file.name}`,
            };
        };

        // 1. Selecting 3 files with autoUpload=false sends 0 bytes, creates blob previews, renders Pending upload & fires queue-change
        const f1 = { name: 'a1.png', size: 1024, type: 'image/png' };
        const f2 = { name: 'b2.png', size: 2048, type: 'image/png' };
        const f3 = { name: 'fail3.pdf', size: 3072, type: 'application/pdf' };
        await dz._handleFiles([f1, f2, f3]);

        assert.equal(uploadAttempts.length, 0, 'autoUpload=false must send 0 bytes on file select');
        assert.equal(dz._queuedFiles.length, 3);
        assert.equal(createdBlobs.length, 2, 'Images must create local blob preview URLs');
        assert.match(dz.selectedListTarget.innerHTML, /Pending upload/);
        assert.match(dz.selectedListTarget.innerHTML, /blob:test\/1-a1\.png/);
        assert.equal(queueEvents[queueEvents.length - 1].pendingCount, 3);
        assert.equal(queueEvents[queueEvents.length - 1].canSubmit, true);

        // 2. Partial failure on uploadPending(): #1 and #2 succeed and stay uploaded; #3 fails and remains queued
        const firstRun = await dz.uploadPending();
        assert.equal(firstRun.ok, false);
        assert.equal(firstRun.uploaded.length, 2);
        assert.equal(firstRun.remaining.length, 1);
        assert.equal(firstRun.remaining[0].name, 'fail3.pdf');
        assert.equal(dz._selectedItems.length, 2);
        assert.equal(revokedBlobs.length, 2, 'Uploaded image blob URLs must be revoked');
        assert.deepEqual(firstRun.rollbackTokens, ['rb-tok-a1.png', 'rb-tok-b2.png']);
        assert.match(dz.selectedListTarget.innerHTML, /Uploaded/);
        assert.match(dz.selectedListTarget.innerHTML, /Server rejected #3/);

        // 3. Idempotent retry via automatic <form> submit interception: ONLY #3 is uploaded (1 & 2 NOT re-uploaded!)
        uploadAttempts = [];
        let prevented = false;
        const submitHandler = formListeners.get('submit');
        assert.equal(typeof submitHandler, 'function');
        await submitHandler({
            defaultPrevented: false,
            preventDefault: () => { prevented = true; },
            stopImmediatePropagation: () => {},
            currentTarget: fakeForm,
        });
        assert.equal(prevented, true);
        assert.deepEqual(uploadAttempts, ['fail3.pdf'], 'Retry must ONLY upload remaining failed file, never re-upload #1/#2');
        assert.equal(dz._queuedFiles.length, 0);
        assert.equal(dz._selectedItems.length, 3);
        assert.equal(requestSubmitCount, 1, 'Successful submit interception must trigger real form.requestSubmit()');
        assert.deepEqual(JSON.parse(fakeInput.value), ['uploads/a1.png', 'uploads/b2.png', 'uploads/fail3.pdf']);

        // 4. rollbackSessionUploads() calls rollbackUrl with CSRF + all 3 tokens and cleans selection + hidden input
        let capturedRbReq = null;
        globalThis.fetch = async (url, opts) => {
            capturedRbReq = { url, opts, body: JSON.parse(opts.body) };
            return {
                ok: true,
                json: async () => ({
                    ok: true,
                    deleted: 3,
                    results: [
                        { ok: true, deleted: true, path: 'uploads/a1.png' },
                        { ok: true, deleted: true, path: 'uploads/b2.png' },
                        { ok: true, deleted: true, path: 'uploads/fail3.pdf' },
                    ],
                }),
            };
        };
        const rbRes = await dz.rollbackSessionUploads();
        assert.equal(rbRes.ok, true);
        assert.equal(rbRes.deleted, 3);
        assert.equal(capturedRbReq.url, '/_fm/upload/rollback');
        assert.equal(capturedRbReq.opts.headers['X-LiveUX-FM-CSRF'], 'csrf-123');
        assert.deepEqual(capturedRbReq.body.rollbackTokens, ['rb-tok-a1.png', 'rb-tok-b2.png', 'rb-tok-fail3.pdf']);
        assert.equal(dz._selectedItems.length, 0);
        assert.equal(dz.getSessionRollbackTokens().length, 0);
        assert.equal(fakeInput.value, '');

        // 5. Removing queued file & disconnect revokes blob URLs without network calls
        await dz._handleFiles([{ name: 'c4.png', size: 512, type: 'image/png' }]);
        assert.equal(dz._queuedFiles.length, 1);
        const qId = dz._queuedFiles[0].id;
        dz.removeSelected({ currentTarget: { dataset: { kind: 'queued', queueId: qId } } });
        assert.equal(dz._queuedFiles.length, 0);
        assert.ok(revokedBlobs.some((u) => u.includes('c4.png')));

        await dz._handleFiles([{ name: 'd5.png', size: 512, type: 'image/png' }]);
        dz.disconnect();
        assert.ok(revokedBlobs.some((u) => u.includes('d5.png')), 'disconnect() must revoke all remaining blob URLs');
        assert.equal(formListeners.has('submit'), false, 'disconnect() must detach form submit listener');

        // 6. Sweep 108 Red-Team: null-safe _extractUploadedItem, 55-token rollback chunking, _handleBeforeCache DOM cleanup & disabled form-submit bypass
        const dz2 = new DropzoneController();
        const form2Listeners = new Map();
        const form2 = {
            hasAttribute: () => false,
            addEventListener: (ev, fn) => form2Listeners.set(ev, fn),
            removeEventListener: (ev) => form2Listeners.delete(ev),
            requestSubmit: () => {},
        };
        const input2 = createFakeEl('input');
        input2.form = form2;
        input2.dispatchEvent = () => true;
        dz2.element = createFakeEl('div');
        dz2.element.hasAttribute = () => false;
        dz2.profileValue = 'uye_dekont';
        dz2.autoUploadValue = false;
        dz2.canUploadValue = true;
        dz2.disabledValue = false;
        dz2.readonlyValue = false;
        dz2.multipleValue = true;
        dz2.endpointsValue = { rollbackUrl: '/_fm/upload/rollback' };
        dz2.i18nValue = { 'dropzone_widget.queued': 'Pending', 'dropzone_widget.remove': 'Remove', 'errors.upload_failed': 'Failed' };
        dz2.hasInputTarget = true;
        dz2.inputTarget = input2;
        dz2.hasSelectedListTarget = true;
        dz2.selectedListTarget = createFakeEl('div');
        dz2.hasDropAreaTarget = true;
        dz2.dropAreaTarget = createFakeEl('div');
        dz2.hasProgressBoxTarget = true;
        dz2.progressBoxTarget = createFakeEl('div');
        dz2.hasAlertTarget = false;
        dz2.hasLibraryGridTarget = false;
        dz2.hasLibraryCountTarget = false;
        dz2.connect();

        // Null-safe _extractUploadedItem when path is empty/unsafe + rollbackToken present
        assert.equal(dz2._extractUploadedItem({ ok: true, path: '', rollbackToken: 'tok-x' }, { name: '' }), null);

        // Disabled Dropzone must NOT intercept form submit
        await dz2._handleFiles([{ name: 'locked.png', size: 256, type: 'image/png' }]);
        dz2.disabledValue = true;
        let lockedPrevented = false;
        await form2Listeners.get('submit')({
            defaultPrevented: false,
            preventDefault: () => { lockedPrevented = true; },
            stopImmediatePropagation: () => {},
            currentTarget: form2,
        });
        assert.equal(lockedPrevented, false, 'Disabled Dropzone must not intercept or deadlock form submit');
        dz2.disabledValue = false;

        // _handleBeforeCache clears blob DOM and _sessionUploadedItems
        dz2._sessionUploadedItems = [{ item: { path: 'x.png' }, rollbackToken: 't1' }];
        dz2._handleBeforeCache();
        assert.equal(dz2._sessionUploadedItems.length, 0);
        assert.doesNotMatch(dz2.selectedListTarget.innerHTML, /blob:/);

        // rollbackSessionUploads chunks 55 tokens into 50 + 5 batches
        dz2._disconnected = false;
        dz2._sessionUploadedItems = Array.from({ length: 55 }, (_, i) => ({
            item: { path: `f${i}.pdf` },
            rollbackToken: `tok-${i}`,
        }));
        const batchSizes = [];
        globalThis.fetch = async (_url, opts) => {
            const body = JSON.parse(opts.body);
            batchSizes.push(body.rollbackTokens.length);
            return {
                ok: true,
                json: async () => ({
                    ok: true,
                    deleted: body.rollbackTokens.length,
                    results: body.rollbackTokens.map((_, idx) => ({ ok: true, deleted: true, path: `f${idx}.pdf` })),
                }),
            };
        };
        const chunkedRb = await dz2.rollbackSessionUploads();
        assert.equal(chunkedRb.ok, true);
        assert.equal(chunkedRb.deleted, 55);
        assert.deepEqual(batchSizes, [50, 5], 'rollbackSessionUploads must chunk >50 tokens into batches of 50');
        assert.equal(dz2._sessionUploadedItems.length, 0);
        dz2.disconnect();
    } finally {
        URL.createObjectURL = prevCreateObj;
        URL.revokeObjectURL = prevRevokeObj;
        globalThis.fetch = prevFetch;
    }
});

test('Sweep 109 Stability & Speed: throttled progress DOM writes, preserved rollback tokens on reset, in-place queued error patch, lightbox zoom single reflow & picker dropzone a11y', async () => {
    const DropzoneController = await loadStimulusController('controllers/dropzone_controller.js');
    const dz = new DropzoneController();
    let pctWrites = 0;
    const fakePct = createFakeEl('span');
    Object.defineProperty(fakePct, 'textContent', {
        get() { return this._tc || ''; },
        set(v) { pctWrites += 1; this._tc = v; },
    });
    const formListeners = new Map();
    const fakeForm = {
        hasAttribute: () => false,
        addEventListener: (ev, fn) => formListeners.set(ev, fn),
        removeEventListener: (ev) => formListeners.delete(ev),
    };
    const fakeInput = createFakeEl('input');
    fakeInput.form = fakeForm;
    fakeInput.dispatchEvent = () => true;

    dz.element = createFakeEl('div');
    dz.hasInputTarget = true;
    dz.inputTarget = fakeInput;
    dz.hasProgressBoxTarget = true;
    dz.progressBoxTarget = createFakeEl('div');
    dz.hasProgressNameTarget = true;
    dz.progressNameTarget = createFakeEl('span');
    dz.hasProgressPctTarget = true;
    dz.progressPctTarget = fakePct;
    dz.hasProgressBarTarget = true;
    dz.progressBarTarget = createFakeEl('div');
    dz.hasProgressTrackTarget = true;
    dz.progressTrackTarget = createFakeEl('div');
    dz.hasSelectedListTarget = true;
    dz.selectedListTarget = createFakeEl('div');
    dz.hasDropAreaTarget = true;
    dz.dropAreaTarget = createFakeEl('div');
    dz.hasAlertTarget = false;
    dz.hasLibraryGridTarget = false;
    dz.hasLibraryCountTarget = false;
    dz.autoUploadValue = false;
    dz.connect();

    // 1. Progress DOM writes are deduplicated for identical filename + integer percentage
    dz._updateProgress('video.mp4', 42);
    dz._updateProgress('video.mp4', 42);
    dz._updateProgress('video.mp4', 42);
    assert.equal(pctWrites, 1, 'Repeated identical progress updates must skip redundant DOM writes');
    dz._setProgressVisible(false);
    dz._updateProgress('video.mp4', 42);
    assert.equal(pctWrites, 2, 'Hiding progress must reset progress memoization key');

    // 2. Form reset preserves _sessionUploadedItems rollback tokens so host can still roll back
    dz._sessionUploadedItems = [{ item: { path: 'a.pdf' }, rollbackToken: 'tok-keep' }];
    formListeners.get('reset')();
    await new Promise((r) => queueMicrotask(r));
    assert.deepEqual(dz.getSessionRollbackTokens(), ['tok-keep']);

    // 3. In-place queued error patch updates matching row without rebuilding innerHTML
    let innerHtmlSets = 0;
    const statusEl = createFakeEl('span');
    const rowEl = createFakeEl('div');
    rowEl.querySelector = (sel) => (sel === '.liveux-fm-dz-sel-status' ? statusEl : null);
    dz.selectedListTarget = {
        querySelector: (sel) => (sel === '[data-queue-id="q-1"]' ? rowEl : null),
        set innerHTML(_v) { innerHtmlSets += 1; },
        get innerHTML() { return ''; },
    };
    dz._patchQueuedError('q-1', 'Too large');
    assert.equal(innerHtmlSets, 0, '_patchQueuedError must patch in place without innerHTML rebuild');
    assert.equal(rowEl.classList.contains('is-error'), true);
    assert.equal(statusEl.textContent, 'Too large');
    dz.disconnect();

    // 4. Single-file picker dropzone variant has role="button" and keyboard action
    const bundleRoot = path.resolve(__dirname, '../..');
    const pickerTwig = fs.readFileSync(path.join(bundleRoot, 'templates/form/picker.html.twig'), 'utf8');
    assert.match(pickerTwig, /class="liveux-fm-picker-dropzone"\s+role="button"\s+tabindex="\{\{ isLocked \? '-1' : '0' \}\}"/);
    assert.match(pickerTwig, /data-action="click->\{\{ ctrl \}\}#open keydown->\{\{ ctrl \}\}#onDropzoneKeydown"/);
});

test('Sweep 110: PDF inline before hash, rollback abort, dialog stale guard, image timeout & dist budget', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    // 1. preview_lightbox_module.js inserts inline=1 before #fragment
    const lightboxSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lightboxSrc, /item\.downloadUrl\.indexOf\('#'\)/);
    assert.match(lightboxSrc, /inline=1\$\{hash\}/);

    // 2. dropzone_controller.js aborts rollback batches on disconnect and turbo:before-cache
    const dropzoneSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dropzoneSrc, /this\._rollbackAbort = rollbackAbort;/);
    assert.match(dropzoneSrc, /signal: rollbackAbort\?\.signal/);
    assert.match(dropzoneSrc, /if \(this\._disconnected \|\| rollbackAbort\?\.signal\?\.aborted\)/);

    // 3. dialog_runtime_module.js checks stale-request guard before remembered-location retry
    const dialogSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/dialog_runtime_module.js'), 'utf8');
    const guardIdx = dialogSrc.indexOf('if (ctrl.isDisconnected || controller.signal.aborted || ctrl.fetchController !== controller)');
    const retryIdx = dialogSrc.indexOf('if (usedRememberedLocation && !res.ok');
    assert.ok(guardIdx > 0 && retryIdx > guardIdx, 'Stale-request guard must precede remembered-location retry');

    // 4. upload_modal_module.js enforces settled guard and 5s timeout in readClientImageDimensions
    const uploadModalSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(uploadModalSrc, /timerId = setTimeout\(\(\) => done\(null\), 5000\);/);
    assert.match(uploadModalSrc, /if \(settled\) \{\s*return;\s*\}/);

    // 5. Dropzone.html.twig escapes dynamic attribute keys and restricts data-model* key characters
    const dzTwig = fs.readFileSync(path.join(bundleRoot, 'templates/components/Dropzone.html.twig'), 'utf8');
    assert.match(dzTwig, /data-model\(\?::\[a-z0-9_\.:\(\)-\]\+\|-\[a-z0-9_\.:-\]\+\)\?\$/);
    assert.doesNotMatch(dzTwig, /\{\{\s*_k\s*\}\}="/);
    assert.match(dzTwig, /\{\{\s*_k\|e\('html_attr'\)\s*\}\}="/);

    // 6. picker_controller.js minified dist stays within 22 KB budget
    const pickerDistStat = fs.statSync(path.join(bundleRoot, 'assets/dist/controllers/picker_controller.js'));
    assert.ok(pickerDistStat.size <= 22000, `picker_controller.js dist exceeded 22000 bytes (${pickerDistStat.size})`);
});

test('Sweep 111: Turbo before-cache aborts zipAbortController, cleans up drags & unrefs zip blob timer', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const browserSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    const cacheStart = browserSrc.indexOf('onTurboBeforeCache()');
    assert.ok(cacheStart > 0, 'onTurboBeforeCache() must exist');
    const cacheSlice = browserSrc.slice(cacheStart, cacheStart + 1800);
    assert.match(cacheSlice, /'zipAbortController'/);
    assert.match(cacheSlice, /this\.runActiveDragCleanup\(\);\s*this\.dragging = null;/);

    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /const revokeTimer = setTimeout\(/);
    assert.match(clipSrc, /revokeTimer\?\.unref === 'function'/);
});

test('Sweep 112: upload_engine guards, inspector video hash, tree volume guard & modal sourceVolume capture', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    // 1. upload_engine_module.js deduplicates DEFAULT_UPLOAD_DENY, uses ctrl.isSafePresignedUploadUrl & guards getEffectiveMaxUploadForVolume
    const uploadEngineSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.equal((uploadEngineSrc.match(/'text\/x-tcl'/g) || []).length, 1, 'Duplicate text/x-tcl must be removed');
    assert.match(uploadEngineSrc, /ctrl\.isSafePresignedUploadUrl\(part\.uploadUrl\)/);
    assert.match(uploadEngineSrc, /typeof ctrl\.getEffectiveMaxUploadForVolume === 'function'\s*\?\s*\(ctrl\.getEffectiveMaxUploadForVolume\(jobVolume, false\)\?\.bytes \?\? 0\)/);

    // 2. inspector_module.js avoids double #fragment when appending #t=0.5
    const inspectorSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/inspector_module.js'), 'utf8');
    assert.match(inspectorSrc, /activeItem\.url\.includes\('#'\) \? safeVideoUrl : `\$\{safeVideoUrl\}#t=0\.5`/);

    // 3. sidebar_async_module.js checks volumeValue drift on non-304 tree responses
    const sidebarSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    const non304Matches = sidebarSrc.match(/!isCurrentTreeCtrl \|\| \(ctrl\.profileValue \|\| ''\) !== requestedProfile \|\| \(!allowOtherVolume && ctrl\.volumeValue !== requestedVol\)/g) || [];
    assert.ok(non304Matches.length >= 2, 'Both 304 and non-304 branches must guard volume drift');

    // 4. secondary_modals_module.js captures sourceVolume at open time in metadata & share modals
    const secModalSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.match(secModalSrc, /callActionJson\('suggestFileMetadata', \{ profile: sourceProfile, locale: sourceLocale, volume: sourceVolume, path: item\.path \}/);
    assert.match(secModalSrc, /callActionJson\('createShareLink', \{ profile: sourceProfile, locale: sourceLocale, volume: sourceVolume, path: item\.path, ttl, inline \}/);
});

test('Sweep 113: badge null guard, image editor strict volume guard, dialog CSS prewarm race & marquee timer cleanup', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    // 1. folder_badges_module.js guards !ctrl before registerFolderBadgeFallbacks & checks extraFolderBadgePaths
    const badgesSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/folder_badges_module.js'), 'utf8');
    const guardPos = badgesSrc.indexOf('if (!ctrl || ctrl.isDisconnected)');
    const regPos = badgesSrc.indexOf('ctrl.registerFolderBadgeFallbacks?.');
    assert.ok(guardPos > 0 && regPos > guardPos, '!ctrl guard must precede registerFolderBadgeFallbacks');
    assert.match(badgesSrc, /key && extraFolderBadgePaths && Object\.prototype\.hasOwnProperty\.call/);

    // 2. image_editor_module.js compares strictly against captured sourceVolume
    const imgEditorSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/image_editor_module.js'), 'utf8');
    assert.match(imgEditorSrc, /this\.volumeValue === sourceVolume/);
    assert.doesNotMatch(imgEditorSrc, /this\.volumeValue === \(sourceVolume \|\| this\.volumeValue\)/);

    // 3. dialog_controller.js does not treat in-flight prewarm CSS as already loaded
    const dialogCtrlSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dialog_controller.js'), 'utf8');
    assert.match(dialogCtrlSrc, /this\._browserCssPrewarmed && !this\._browserCssPromise/);

    // 4. drag_drop_module.js tracks and unrefs marquee reset timer
    const dragSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/drag_drop_module.js'), 'utf8');
    assert.match(dragSrc, /ctrl\._marqueeResetTimer = marqueeTimer;/);
    assert.match(dragSrc, /marqueeTimer\?\.unref === 'function'/);
});

test('Sweep 114: action_runtime URL guard, dropzone endpoint guards & dialog byte budget', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    // 1. action_runtime_module.js validates actionUrl before fetch
    const actSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/action_runtime_module.js'), 'utf8');
    assert.match(actSrc, /!ctrl\.isSafeHttpOrPathUrl\(actionUrl\)/);

    // 3. dropzone_controller.js validates mutating endpoints with isSafeUrl()
    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /if \(!presignUrl \|\| !isSafeUrl\(presignUrl\)\)/);
    assert.match(dzSrc, /if \(!presignCompleteUrl \|\| !isSafeUrl\(presignCompleteUrl\)\)/);
    assert.match(dzSrc, /if \(!url \|\| !isSafeUrl\(url\)\)/);
    assert.match(dzSrc, /if \(!actionUrl \|\| !isSafeUrl\(actionUrl\) \|\| !chunkMeta\?\.uploadId\) return;/);
    assert.match(dzSrc, /if \(!abortUrl \|\| !isSafeUrl\(abortUrl\) \|\| !token\) return;/);

    // 4. dialog_controller.js minified dist byte size strictly < 15000 bytes
    const dialogDistStat = fs.statSync(path.join(bundleRoot, 'assets/dist/controllers/dialog_controller.js'));
    assert.ok(dialogDistStat.size < 15000, `dialog_controller.js dist must be < 15000 bytes (got ${dialogDistStat.size})`);
});

test('Sweep 115: lexical_adapter uses discrete synchronous update for link insertion', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const lexSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations/lexical_adapter.js'), 'utf8');
    assert.match(lexSrc, /insertedViaLinkNodes = true;[\s\S]{0,120}\}, \{ discrete: true \}\);/);
});

test('Sweep 116: css_sanitizer removes redundant data: alternations & file_manager_api deduplicates promotePassiveHost', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const cssSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/css_sanitizer_module.js'), 'utf8');
    assert.doesNotMatch(cssSrc, /data:text\\\/html\|data:image\\\/svg\|/);
    assert.match(cssSrc, /\|data:\/i;/);

    const apiSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/file_manager_api.js'), 'utf8');
    assert.match(apiSrc, /function promotePassiveHost\(el\)/);
});

test('Sweep 117: volume-scoped collapseAllTree, picker path= delimiter, recursiveItems sync & single lightbox load listener', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const sidebarSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sidebarSrc, /export function collapseAllTree\(ctrl\)[\s\S]{0,180}key\.startsWith\(prefix\)/);

    const pickerTwig = fs.readFileSync(path.join(bundleRoot, 'templates/form/picker.html.twig'), 'utf8');
    assert.match(pickerTwig, /'\?path=' in dropzoneNoHash or '&path=' in dropzoneNoHash/);

    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.match(secSrc, /const recCopy = ctrl\.recursiveItems\.find/);

    const lbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.doesNotMatch(lbSrc, /renderedImg\?\.addEventListener\?\.\('load', \(\) => applyLightboxZoom/);
});

test('Sweep 118: navigation_async_module keeps getServerPageMetaDriftTarget internal', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.doesNotMatch(navSrc, /export function getServerPageMetaDriftTarget/);
    assert.match(navSrc, /\bfunction getServerPageMetaDriftTarget\(/);
});

test('Sweep 119: browser_controller protects sessionStorage.length, aborts searchAbortController & clears _marqueeResetTimer', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const browserSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(browserSrc, /_marqueeResetTimer'\.split\(' '\)/);
    assert.match(browserSrc, /clearSessionTrees\(\)[\s\S]{0,360}try \{\s*if \(typeof sessionStorage === 'undefined' \|\| sessionStorage\.length === 0\)/);
    const cacheStart = browserSrc.indexOf('onTurboBeforeCache()');
    const cacheSlice = browserSrc.slice(cacheStart, cacheStart + 600);
    assert.match(cacheSlice, /'searchAbortController'/);
});

test('Sweep 120: all typeof sessionStorage checks are wrapped in try/catch', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const browserSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(browserSrc, /_getSessionStorage\(\) \{\s*try \{\s*return typeof sessionStorage !== 'undefined' \? sessionStorage : null;/);
    const sidebarSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sidebarSrc, /try \{\s*if \(typeof sessionStorage === 'undefined'\) \{\s*return;\s*\}\s*\} catch \(_\)/);
});

test('Sweep 121: dropzone checks presign URL safety before eligibility & action_runtime honors returnError', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /if \(!presignUrl \|\| !presignCompleteUrl \|\| !isSafeUrl\(presignUrl\) \|\| !isSafeUrl\(presignCompleteUrl\)\) return false;/);
    const actSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/action_runtime_module.js'), 'utf8');
    assert.match(actSrc, /return options\.returnError \? \{ ok: false, error: msg \} : null;/);
});

test('Sweep 124: dropzone O(L+S) library selection, sibling Set dedup, shared fetch error/abort cleanup, CSS.escape & share URL guard', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /const selPaths = new Set\(\);/);
    assert.match(dzSrc, /const isItemSelected = \(item\) =>/);
    assert.match(dzSrc, /const prepended = new Map\(\);/);
    assert.match(dzSrc, /throw new Error\('library_http_error'\);/);
    assert.match(dzSrc, /this\._libraryAbort === localAbortCtrl/);
    assert.match(dzSrc, /CSS\.escape\(rawId\)/);

    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.match(secSrc, /const shareUrl = String\(data\.url\);\s*if \(typeof ctrl\.isSafeHttpOrPathUrl === 'function' && !ctrl\.isSafeHttpOrPathUrl\(shareUrl\)\)/);
});

test('Sweep 125: rollbackSessionUploads fallback & finally reconciliation, O(N) _renderSelected & single-pass _prependToLibrary', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /if \(chunkResults\.length === 0 && res\.ok && jsonValid && isObj && data\.ok === true\)/);
    assert.doesNotMatch(dzSrc, /matchedInChunk === 0/);
    assert.match(dzSrc, /finally \{\s*if \(this\._rollbackAbort === rollbackAbort\) \{[\s\S]{0,180}this\._rollingBack = false;\s*\}\s*const skipUiReconcile = this\._disconnected \|\| Boolean\(rollbackAbort\?\.signal\?\.aborted\) \|\| this\._rollbackSeq !== rollbackSeq;/);
    assert.match(dzSrc, /const sessionPaths = new Set\(\);/);
    assert.match(dzSrc, /const next = \[item\];\s*let existed = false;/);
});

test('Sweep 126: dropzone clearSelection lock guard, keydown event forwarding & rollback finally abort guard', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /clearSelection\(\) \{\s*if \(this\._isLocked\(\)\) return;/);
    assert.match(dzSrc, /this\.openFileDialog\(event\);/);
    assert.match(dzSrc, /const skipUiReconcile = this\._disconnected \|\| Boolean\(rollbackAbort\?\.signal\?\.aborted\) \|\| this\._rollbackSeq !== rollbackSeq;/);
});

test('Sweep 127: upload queue priority ordering, all-error no-thrash guard, JPEG SOF segEnd bound & folder context menu isPasting guard', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const upSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(upSrc, /const active = \[\];\s*const errored = \[\];\s*const queued = \[\];/);
    assert.match(upSrc, /if \(j\.error\) \{\s*errored\.push\(j\);\s*\} else if \(j\.status === 'uploading' \|\| j\.paused \|\| j\.retrying\) \{\s*active\.push\(j\);\s*\} else \{\s*queued\.push\(j\);\s*\}/);
    assert.match(upSrc, /const priority = active\.concat\(errored, queued\);/);
    assert.match(upSrc, /if \(state\.rowCache\.size > 0 \|\| \(visibleJobs\.length > 0 && visibleJobs\.every\(\(j\) => Boolean\(j\.error\)\)\)\)/);
    assert.match(upSrc, /if \(isSof && segLen >= 7 && offset \+ 7 <= segEnd\)/);

    const ctxSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/context_menu_module.js'), 'utf8');
    assert.match(ctxSrc, /const validClipboardPaths = \(!ctrl\.isPasting && sameClipboardProfile && Array\.isArray\(ctrl\.clipboard\.paths\)\)/);
});

test('Sweep 128: editor crop drag cleanup, dropzone upload snapshots, cross-volume text preview, inspector disconnect guard, lexical insertNodes, delete precheck isolation, pin sync & pre-drag onEnd', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const edSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/image_editor_module.js'), 'utf8');
    assert.match(edSrc, /let activeCropCleanup = null;/);
    assert.match(edSrc, /if \(activeCropCleanup\) \{\s*const fn = activeCropCleanup;\s*activeCropCleanup = null;\s*fn\(\);/);
    assert.match(edSrc, /if \(this\.activeDragCleanup === cleanupCropDrag\) \{\s*this\.activeDragCleanup = null;\s*\}/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /const uploadProfile = uploadScope\.profile;\s*const uploadVolume = uploadScope\.volume;\s*const uploadPath = uploadScope\.path;/);
    assert.match(dzSrc, /this\._activePresignMeta = presignMeta;/);
    assert.match(dzSrc, /formData\.append\('profile', chunkMeta\.profile\);/);
    assert.match(dzSrc, /profile: typeof chunkMeta\.profile === 'string' \? chunkMeta\.profile : this\.profileValue,/);

    const lbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lbSrc, /const itemVolume = typeof item\.volume === 'string' \? item\.volume : \(ctrl\.volumeValue \|\| ''\);/);
    assert.match(lbSrc, /\(typeof activeLightboxItem\?\.volume === 'string' \? activeLightboxItem\.volume : \(ctrl\.volumeValue \|\| ''\)\) !== itemVolume/);
    assert.match(lbSrc, /if \(ctrl\.isDisconnected \|\| img\.isConnected === false\) \{\s*return;\s*\}/);

    const inspSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/inspector_module.js'), 'utf8');
    assert.match(inspSrc, /const applyMeasuredDims = \(w, h\) => \{\s*if \(ctrl\.isDisconnected\) \{\s*return;\s*\}/);

    const lexSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations/lexical_adapter.js'), 'utf8');
    assert.match(lexSrc, /typeof options\.createNode === 'function' && typeof options\.insertNodes === 'function'/);
    assert.match(lexSrc, /options\.insertNodes\(nodesToInsert\);\s*inserted\.push\(\.\.\.createdFiles\);/);

    const crudSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/crud_modals_module.js'), 'utf8');
    assert.match(crudSrc, /const precheckCtrl = typeof AbortController === 'function' \? new AbortController\(\) : null;/);
    assert.doesNotMatch(crudSrc, /const precheckSignal = ctrl\.createModalActionSignal\?\.\(\);/);

    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /const pinResult = await ctrl\.callActionJson\('togglePin'/);
    assert.match(clipSrc, /typeof pinResult\.pinned === 'boolean' \? pinResult\.pinned : null/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /\(\) => \{\s*if \(document\.body\?\.style\?\.userSelect === 'none' && !this\.activeDragCleanup\) \{\s*document\.body\.style\.userSelect = '';\s*\}\s*\}/);
});

test('Sweep 129: upload_engine job profile/locale/empty-volume snapshots, dropzone caller scope, dropzone.css WCAG/reduced-motion/focus/fallbacks & core.css z-index/:has()/focus-visible', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const ueSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.match(ueSrc, /const jobVolume = typeof targetVolume === 'string' \? targetVolume : \(ctrl\.volumeValue \|\| ''\);/);
    assert.match(ueSrc, /const jobProfile = ctrl\.profileValue \|\| '';\s*const jobLocale = ctrl\.localeValue \|\| '';/);
    assert.match(ueSrc, /volume: typeof job\.volume === 'string' \? job\.volume : \(ctrl\.volumeValue \|\| ''\),/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /_captureUploadScope\(\)/);
    assert.match(dzSrc, /if \(this\._matchesUploadScope\(uploadScope\)\) \{\s*this\._prependToLibrary\(uploaded\);\s*if \(this\._applySelection\(uploaded, 'upload'\) === false\)/);
    assert.match(dzSrc, /return this\._uploadChunked\(file, chunkSize, runId, uploadScope\);/);

    const dzCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/dropzone.css'), 'utf8');
    assert.match(dzCss, /--dz-muted-fg: var\(--liveux-fm-dz-muted-fg, #63636b\);/);
    assert.match(dzCss, /\.liveux-fm-dz-lib-more:focus-visible/);
    assert.match(dzCss, /@media \(prefers-reduced-motion: reduce\)/);
    assert.match(dzCss, /background: rgba\(22, 163, 74, 0\.15\);/);
    assert.match(dzCss, /color: #991b1b;/);
    assert.match(dzCss, /color: #f87171;/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss, /\.liveux-fm-sidebar-resizer \{[\s\S]{0,160}z-index: 5;/);
    assert.match(coreCss, /\.liveux-fm-topbar-right \[data-liveux--file-manager-bundle--browser-target="newFolderBtn"\] \{\s*margin-inline-start: auto;\s*\}/);
    assert.match(coreCss, /\.liveux-fm-page-btn:focus-visible,/);
    assert.match(coreCss, /\.liveux-fm-picker-remove:focus-visible,/);
});

test('Sweep 130: upload_engine jobProfile aborts & direct resume, browser _abortDisconnectedUploadJobs scope, dropzone rollback grouping & profileValueChanged', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const ueSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.match(ueSrc, /abortPresignedMultipartUpload\(ctrl, state\.completionToken, jobVolume, false, '', jobProfile\);/);
    assert.match(ueSrc, /abortPresignedMultipartUpload\(ctrl, presignData\.completionToken, jobVolume, ctrl\.isDisconnected, presignAbortUrl, jobProfile\);/);
    assert.match(ueSrc, /abortPresignedMultipartUpload\(ctrl, job\.directSingle\.completionToken, jobVolume, ctrl\.isDisconnected, presignAbortUrl, jobProfile\);/);
    assert.match(ueSrc, /if \(job\.directMultipart \|\| job\.directSingle\?\.completedPut \|\| \(!job\.directUploadFallback && ctrl\.shouldUseDirectUpload\(job\.file, resolvedJobVolume\)\)\)/);
    assert.match(ueSrc, /const vol = typeof volumeName === 'string' \? volumeName : \(ctrl\.volumeValue \|\| ''\);/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /profile: typeof job\.profile === 'string' \? job\.profile : \(this\.profileValue \|\| ''\),\s*volume: typeof job\.volume === 'string' \? job\.volume : \(this\.volumeValue \|\| ''\),\s*completionToken: directToken,/);
    assert.match(brSrc, /action: 'abortUpload',\s*profile: typeof job\.profile === 'string' \? job\.profile : \(this\.profileValue \|\| ''\),\s*volume: typeof job\.volume === 'string' \? job\.volume : \(this\.volumeValue \|\| ''\),\s*uploadId: job\.id,/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /profileValueChanged\(\) \{\s*if \(!this\._connected \|\| this\._disconnected\) return;\s*this\._resetLibraryOnScopeChange\(\);\s*\}/);
    assert.match(dzSrc, /publicUrlPrefix: this\.publicUrlPrefixValue \|\| '',/);
    assert.match(dzSrc, /const groupsByProfile = new Map\(\);/);
    assert.match(dzSrc, /const matchesVisibleScope = \(entry\) => \{/);
    assert.match(dzSrc, /return this\._extractUploadedItem\(compData, file, uploadScope\);/);
    assert.match(dzSrc, /return this\._extractUploadedItem\(lastData \|\| \{\}, file, uploadScope\);/);
    assert.match(dzSrc, /_buildThumbUrl\(path, version = null, scope = null\)/);
    assert.match(dzSrc, /_buildDownloadUrl\(path, scope = null\)/);
});

test('Sweep 131: callActionJson pre-import snapshot, trash/quota/zip/clearCache/clone/editor/sidebar scope isolation, dropzone selection & record scope guards', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /const scope = \{ profile: this\.profileValue, volume: this\.volumeValue, locale: this\.localeValue \|\| '' \};/);
    assert.match(brSrc, /return mod\.callActionJson\(this, action, \{ \.\.\.scope, \.\.\.extra \}, options\);/);
    assert.match(brSrc, /sourceVolume: this\.volumeValue \|\| '', sourceProfile: this\.profileValue \|\| '', sourcePath: this\.pathValue \|\| ''/);

    const actSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/action_runtime_module.js'), 'utf8');
    assert.match(actSrc, /const stillSameScope = \(String\(ctrl\.localeValue \?\? ''\)\.trim\(\) \|\| 'en'\) === localeKey/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /ctrl\._fullI18nHydrated = false;\s*ctrl\._fullI18nFailedAt = 0;/);

    const trSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/trash_module.js'), 'utf8');
    assert.match(trSrc, /callAction\('emptyTrash', \{ profile: sourceProfile, volume: sourceVolume \}\)/);
    assert.match(trSrc, /if \(prefetched && typeof prefetched\.volume === 'string' && prefetched\.volume !== ctrl\.volumeValue\)/);

    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.match(secSrc, /callActionJson\('quotaDetails', \{ profile: sourceProfile, volume: sourceVolume \}/);
    assert.match(secSrc, /ctrl\.navigateTo\(targetPath, sourceVolume\);/);

    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /export async function extractZipArchive\(ctrl, path, eventOrScope = null\)/);
    assert.match(clipSrc, /callAction\('extractZip', \{ path, profile: sourceProfile, volume: sourceVolume \}\)/);
    assert.match(clipSrc, /callAction\('clearCache', \{ scope, path: sourcePath, profile: sourceProfile, volume: sourceVolume \}\)/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /if \(this\._matchesUploadScope\(uploadScope\)\) \{\s*this\._prependToLibrary\(uploaded\);\s*if \(this\._applySelection\(uploaded, 'upload'\) === false\)/);
    assert.match(dzSrc, /\(entry\.scope\?\.profile \?\? ''\) === nextScope\.profile/);
    assert.match(dzSrc, /if \(entry\.scope && \(entry\.scope\.profile !== this\.profileValue \|\| entry\.scope\.volume !== \(this\.volumeValue \|\| ''\)\)\)/);

    const ueSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.match(ueSrc, /profile: typeof job\.profile === 'string' \? job\.profile : \(ctrl\.profileValue \|\| ''\),/);

    const edSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/image_editor_module.js'), 'utf8');
    assert.match(edSrc, /fd\.append\('profile', sourceProfile\);/);
    assert.match(edSrc, /fd\.append\('locale', sourceLocale\);/);

    const crudSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/crud_modals_module.js'), 'utf8');
    assert.match(crudSrc, /const activeItem = sourceVolume === ctrl\.volumeValue \? ctrl\.getActiveItemsByPathMap\?\.\(\)\.get\(path\) : null;/);

    const sbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sbSrc, /const requestedProfile = ctrl\.profileValue \|\| '';/);

    const upSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(upSrc, /function formatImageConstraintsHint\(ctrl\) \{\s*const c = ctrl\.getImageConstraints\?\.\(\)/);
    assert.match(upSrc, /const c = ic;/);
});

test('Sweep 132: strict empty-string scope guards across upload, dropzone, lightbox, clipboard, context menu, dnd, modals, nav, inspector & browser', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const ueSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.equal((ueSrc.match(/job\.profile \|\| ctrl\.profileValue/g) || []).length, 0);
    assert.match(ueSrc, /if \(ctrl\.isDisconnected \|\| job\.cancelled \|\| job\.paused \|\| job\.runToken !== runToken\)/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.equal((dzSrc.match(/scope\?\.profile \|\| this\.profileValue/g) || []).length, 0);
    assert.match(dzSrc, /const entryProfile = \(entry\.scope && typeof entry\.scope\.profile === 'string'\) \? entry\.scope\.profile : this\.profileValue;/);
    assert.match(dzSrc, /typeof tokenOrMeta\.profile === 'string'/);

    const lbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lbSrc, /\(ctrl\.profileValue \|\| ''\) !== expectedProfile/);

    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /ctrl\.clipboard = \{ mode, profile: sourceProfile, volume: sourceVolume, paths, kinds \};/);
    assert.match(clipSrc, /if \(clipProfile !== targetProfile \|\| ctrl\.clipboard\.volume !== targetVol\)/);

    const ctxSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/context_menu_module.js'), 'utf8');
    assert.match(ctxSrc, /viewVolume: ctrl\.volumeValue,\s*viewProfile: ctrl\.profileValue,\s*viewPath: ctrl\.pathValue,/);
    assert.match(ctxSrc, /elVolume: typeof el\?\.dataset\?\.volume === 'string' \? el\.dataset\.volume : null,/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /const recCacheKey = `\$\{requestedProfile\}\|\$\{requestedVolume \|\| ''\}\|/);
    assert.match(navSrc, /const resolvedVol = typeof data\.volume === 'string' \? data\.volume : requestedVolume;/);

    const edSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/image_editor_module.js'), 'utf8');
    assert.match(edSrc, /if \(\(this\.profileValue \|\| ''\) === sourceProfile\) \{\s*if \(typeof this\.invalidateScope === 'function'\)/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /const hasExplicitTargetVol = typeof targetVolume === 'string';/);
    assert.match(brSrc, /targetVolume: typeof event\.currentTarget\.dataset\.volume === 'string' \? event\.currentTarget\.dataset\.volume : null,/);
    assert.match(brSrc, /uploadId: job\.id,\s*locale: typeof job\.locale === 'string' \? job\.locale : \(this\.localeValue \|\| ''\),/);
});

test('Sweep 133: imageDimsCache profile prefix eviction, inlineDlUrl hash safety, dnd drift & sameViewVol guards, clipboard profile default, rec data.volume, 75vh fallback & query separators', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const edSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/image_editor_module.js'), 'utf8');
    assert.match(edSrc, /const cacheProfile = sourceProfile \?\? this\.profileValue \?\? '';/);
    assert.match(edSrc, /const prefixes = \[`\$\{cacheProfile\}::\$\{cacheVol\}::\$\{path\}::`\];/);
    assert.match(edSrc, /const hashIdx = rawDl\.indexOf\('#'\);/);

    const dndSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/drag_drop_module.js'), 'utf8');
    assert.match(dndSrc, /if \(ctrl\.isDisconnected \|\| \(ctrl\.profileValue \|\| ''\) !== sourceProfile\) \{\s*return;\s*\}/);
    assert.match(dndSrc, /const sameViewVol = sourceVolume === viewVolume;\s*const activeMap = sameViewVol \? ctrl\.getActiveItemsByPathMap\?\.\(\) : null;/);

    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /const clipProfile = typeof ctrl\.clipboard\.profile === 'string' \? ctrl\.clipboard\.profile : \(ctrl\.profileValue \|\| ''\);/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /const resolvedVol = typeof data\.volume === 'string' \? data\.volume : requestedVolume;\s*const resolved = ctrl\.expandCompactItems/);
    assert.match(navSrc, /const listSep = ctrl\.listUrlValue\.includes\('\?'\) \? '&' : '\?';/);
    assert.match(navSrc, /const recSep = ctrl\.listUrlValue\.includes\('\?'\) \? '&' : '\?';/);

    const sbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sbSrc, /const treeSep = treeUrl\.includes\('\?'\) \? '&' : '\?';/);

    const trSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/trash_module.js'), 'utf8');
    assert.match(trSrc, /const trashSep = trashUrl\.includes\('\?'\) \? '&' : '\?';/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /downloadBase\.includes\('\?'\) \? '&' : '\?'/);
    assert.match(brSrc, /thumbBase\.includes\('\?'\) \? '&' : '\?'/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss, /max-height: 75vh;\s*max-height: 75dvh;/);
});

test('Sweep 134: dropzone localAbortCtrl hoist, strict rollback ok:true, _handleBeforeCache form bind, maxFiles return, browser ETag/RAF cleanup, picker RTL & self-drop, action_runtime null JSON, CSS', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /let localAbortCtrl = null;\s*try \{/);
    assert.doesNotMatch(dzSrc, /typeof localAbortCtrl !== 'undefined'/);
    assert.match(dzSrc, /if \(!res\.ok \|\| !jsonValid \|\| !isObj \|\| data\.ok !== true\)/);
    assert.match(dzSrc, /if \(this\._applySelection\(uploaded, 'upload'\) === false\)/);
    assert.match(dzSrc, /if \(this\._uploading\) return;\s*this\._clearAlert\(\);/);
    assert.match(dzSrc, /if \(!Number\.isInteger\(partNum\) \|\| partNum < 1 \|\| start >= file\.size\)/);
    assert.match(dzSrc, /canSubmit: !this\._uploading && totalCount > 0 && \(pendingCount === 0 \|\| \(this\.canUploadValue && !this\._isLocked\(\)\)\),/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /this\.dirEtags\?\.delete\?\.\(resolvedKey\);/);
    assert.match(brSrc, /this\._lastTrashEntries = null;/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /ctrl\._serverPageEtags\?\.delete\?\.\(pageCacheKey\);/);

    const pgSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/picker_gallery_module.js'), 'utf8');
    assert.match(pgSrc, /while \(cur && typeof cur\.getAttribute === 'function'\)/);
    assert.match(pgSrc, /if \(ctrl\._dragFromIndex === toIndex\) \{\s*ctrl\._dragFromIndex = null;/);

    const actSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/action_runtime_module.js'), 'utf8');
    assert.match(actSrc, /const data = rawData && typeof rawData === 'object' && !Array\.isArray\(rawData\) \? rawData : \{\};/);

    const dzCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/dropzone.css'), 'utf8');
    assert.match(dzCss, /overflow-wrap: anywhere;/);
    assert.match(dzCss, /unicode-bidi: plaintext;/);
    assert.match(dzCss, /\.liveux-fm-dz--avatar \.liveux-fm-dz-sel-item\.is-error \{/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss, /max-height: 78vh;\s*max-height: 78dvh;/);
    assert.match(coreCss, /bottom: max\(8px, env\(safe-area-inset-bottom, 0px\)\);/);
});

test('Sweep 135: dropzone maxFiles/form detach/JSON string/compJsonValid/abort flag, browser prefetchMeta/cancelRecursiveSearch/serverPaginated cache, nav locale URL & fallback select, action_runtime array guard', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /if \(!result\.ok \|\| this\._disconnected \|\| !form \|\| form\.isConnected === false\)/);
    assert.match(dzSrc, /if \(Array\.isArray\(parsed\) \|\| typeof parsed === 'string' \|\| \(parsed && typeof parsed === 'object'\)\)/);
    assert.equal((dzSrc.match(/if \(this\._applySelection\(uploaded, 'upload'\) === false\)/g) || []).length, 2);
    assert.match(dzSrc, /const aborted = Boolean\(rollbackAbort\?\.signal\?\.aborted \|\| err\?\.name === 'AbortError'\);/);
    assert.match(dzSrc, /if \(!compRes\.ok \|\| !compJsonValid \|\| !isCompObj \|\| compData\.ok !== true\)/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /this\.cancelSearchTimers\(\);\s*this\.cancelRecursiveSearch\(\);\s*clearTimeout\(this\._treeSearchTimer\);/);
    assert.match(brSrc, /this\._prefetchInFlight\?\.clear\?\.\(\);\s*this\._prefetchMeta\?\.clear\?\.\(\);/);
    assert.match(brSrc, /if \(this\.isServerPaginatedDirectory\?\.\(\)\) \{\s*if \(curKey\) \{\s*this\.dirCache\?\.delete\?\.\(curKey\);/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /parsed\.searchParams\.set\('locale', detail\.locale\.trim\(\)\);/);
    assert.match(navSrc, /ctrl\.volumeSelectTarget\.value = ctrl\.volumeValue;/);
});

test('Sweep 136: dropzone compJsonValid/XHR/initData object guards, DOM clobbering, rollback aborted flag, sibling normalize, upload_engine direct complete JSON, browser wasTrash+search cleanup, opaque URL base, PDF same-origin & hasOwnProperty', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /Element\.prototype\.hasAttribute\.call\(el, 'data-fm-manual-submit'\)/);
    assert.match(dzSrc, /HTMLFormElement\.prototype\.requestSubmit/);
    assert.match(dzSrc, /Object\.prototype\.hasOwnProperty\.call\(this\.i18nValue, key\)/);
    assert.match(dzSrc, /const normalized = this\._normalizeApiItem\(detail\.item, this\.publicUrlPrefixValue \|\| ''\);/);
    assert.match(dzSrc, /if \(wasAborted\) \{\s*out\.aborted = true;\s*\}/);
    assert.match(dzSrc, /if \(!initRes\.ok \|\| !isInitObj \|\| initData\.ok !== true\)/);
    assert.match(dzSrc, /if \(!compRes\.ok \|\| !compJsonValid \|\| !isCompObj \|\| compData\.ok !== true\)/);
    assert.match(dzSrc, /if \(xhr\.status >= 200 && xhr\.status < 300 && isObj && data\.ok !== false\)/);

    const ueSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.equal((ueSrc.match(/if \(completeRes\.ok && jsonValid && isCompObj && completeData\.ok === true\)/g) || []).length, 2);
    assert.match(ueSrc, /if \(!Object\.prototype\.hasOwnProperty\.call\(drivers, vol\) \|\| drivers\[vol\] !== 'AwsS3'\)/);

    const umSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(umSrc, /Object\.prototype\.hasOwnProperty\.call\(directCfg\.volumeDrivers, sourceVolume \|\| ''\)/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /if \(hadActiveSearch && this\.isServerPaginatedDirectory\?\.\(\)\) \{\s*invalidateServerFilteredView\(\);\s*\}/);
    assert.match(brSrc, /this\.cancelPendingImages\?\.\(this\.contentAreaTarget\);/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /window\.location\.origin !== 'null'/);

    const lbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lbSrc, /if \(isSameOriginPdf\)/);
});

test('Sweep 137: null-JSON plain-object guards, _colorPreviewRaf cancel race, Twig "0" path/value checks, numeric JSON string hydration, volumeMaxSizes hasOwnProperty, dialog JSON cache keys & marquee body guard', () => {
    const bundleRoot = path.resolve(__dirname, '../..');
    const plainObjGuardRe = /const data = rawData && typeof rawData === 'object' && !Array\.isArray\(rawData\) \? rawData : \{\};/;

    for (const rel of [
        'assets/js/upload_engine_module.js',
        'assets/js/image_editor_module.js',
        'assets/js/trash_module.js',
        'assets/js/preview_lightbox_module.js',
        'assets/js/sidebar_async_module.js',
    ]) {
        const src = fs.readFileSync(path.join(bundleRoot, rel), 'utf8');
        assert.match(src, plainObjGuardRe, rel);
    }

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.equal((navSrc.match(/const data = rawData && typeof rawData === 'object' && !Array\.isArray\(rawData\) \? rawData : \{\};/g) || []).length, 2);

    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /const errData = rawErrData && typeof rawErrData === 'object' && !Array\.isArray\(rawErrData\) \? rawErrData : \{\};/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /const parsedEntry = JSON\.parse\(entry\);/);
    assert.match(dzSrc, /res\.json\(\)\.then\(\(raw\) => \(raw && typeof raw === 'object' && !Array\.isArray\(raw\) \? raw : \{\}\)\)/);
    assert.match(dzSrc, /const safeData = data && typeof data === 'object' && !Array\.isArray\(data\) \? data : \{\};/);

    const secModalSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.equal((secModalSrc.match(/ctrl\.cancelScheduledRender\?\.\('_colorPreviewRaf'\);/g) || []).length, 6);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /this\.cancelScheduledRender\?\.\('_colorPreviewRaf'\);/);
    assert.match(brSrc, /Object\.prototype\.hasOwnProperty\.call\(directCfg\.volumeMaxSizes, volKey\)/);

    const dlgSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dialog_controller.js'), 'utf8');
    assert.match(dlgSrc, /const path = String\(detail\.path \?\? ''\);/);
    assert.match(dlgSrc, /const shellKey = JSON\.stringify\(\[profile, iconSet, locale, theme\]\);/);
    assert.match(dlgSrc, /const cacheKey = JSON\.stringify\(\[profile, volume, path, mode, multiple \? 1 : 0, iconSet, locale, theme, type\]\);/);

    const ddSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/drag_drop_module.js'), 'utf8');
    assert.equal((ddSrc.match(/if \(document\.body\?\.style\)/g) || []).length, 4);

    const browserTwig = fs.readFileSync(path.join(bundleRoot, 'templates/components/Browser.html.twig'), 'utf8');
    assert.match(browserTwig, /this\.path is not same as\(''\)/);

    const eaTwig = fs.readFileSync(path.join(bundleRoot, 'templates/easyadmin/field.html.twig'), 'utf8');
    assert.match(eaTwig, /eaProfileRaw is not same as\(null\) and eaProfileRaw is not same as\(''\)/);
    assert.match(eaTwig, /item is not same as\(null\) and item is not same as\(''\)/);

    const pickerTwig = fs.readFileSync(path.join(bundleRoot, 'templates/form/picker.html.twig'), 'utf8');
    assert.match(pickerTwig, /set hasValue = value is not same as\(null\) and value is not same as\(''\)/);
});

test('Sweep 138: lightbox RTL single flip, onTurboBeforeCache statusToken/sessionTrees/probe cleanup, share copyBtn detach guard, forced-colors CSS, focus trap tabindex=-1, dropzone library lock/observer/safeData/scalar 0, picker attr.dir & overlay aria-label', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const lbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lbSrc, /data-lb-nav="prev"[^>]*>‹<\/button>/);
    assert.match(lbSrc, /data-lb-nav="next"[^>]*>›<\/button>/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /this\._flushPendingSessionTrees\?\.\(\);\s*this\._cancelSessionTreePersistTimer\?\.\(\);\s*this\._statusBannerToken = \(this\._statusBannerToken \|\| 0\) \+ 1;/);
    assert.match(brSrc, /clearTimeout\(this\._itemSizeSaveTimer\);/);
    assert.match(brSrc, /volume: ds\.volume \|\| this\.volumeValue \|\| ''/);

    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.match(secSrc, /if \(ctrl\.isDisconnected \|\| !copyBtn\.isConnected\) \{/);

    const kbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/keyboard_module.js'), 'utf8');
    assert.match(kbSrc, /el\.getAttribute\?\.\('tabindex'\) === '-1'/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /if \(this\._syncingInput \|\| this\._disconnected \|\| !this\.hasInputTarget\) return;/);
    assert.match(dzSrc, /if \(Array\.isArray\(parsed\) \|\| typeof parsed === 'string' \|\| \(parsed && typeof parsed === 'object'\)\)/);
    assert.match(dzSrc, /const reportedTotal = Number\(safeData\.total\);/);
    assert.match(dzSrc, /this\._libraryRenderedLocked = this\._isLocked\(\) \|\| this\._uploading;/);
    assert.equal((dzSrc.match(/this\._renderLibrary\(\);/g) || []).length >= 5, true);

    const dlgSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dialog_controller.js'), 'utf8');
    assert.match(dlgSrc, /const volume = String\(detail\.volume \?\? ''\);/);

    const apiSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/file_manager_api.js'), 'utf8');
    assert.match(apiSrc, /volume: opts\.volume \?\? null,\s*path: opts\.path \?\? '',/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss, /@media \(forced-colors: active\)/);

    const dzCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/dropzone.css'), 'utf8');
    assert.match(dzCss, /@media \(forced-colors: active\)/);

    const pickerTwig = fs.readFileSync(path.join(bundleRoot, 'templates/form/picker.html.twig'), 'utf8');
    assert.equal((pickerTwig.match(/\(hasValue and attr\.dir is not defined\) \? 'dir="ltr"' : ''/g) || []).length, 2);

    const overlaysTwig = fs.readFileSync(path.join(bundleRoot, 'templates/base/parts/_overlays.html.twig'), 'utf8');
    assert.match(overlaysTwig, /role="dialog" aria-modal="true" aria-label="\{\{ t\['actions\.preview'\] \}\}"/);
});

test('Sweep 139: RTL explicit dir=ltr isolation, 8-theme dark scoping, usage guard ARIA/abort, trash_module cache scope & Array.isArray, move_modal roving tabindex, upload progressbar ARIA, picker gallery a11y/focus/bounds, forced-colors cards, dialog staleness order, bg tree abort isolation, context menu editMeta focus & inspector single probe', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.doesNotMatch(coreCss, /^\[dir="rtl"\] \.liveux-fm-progress-bar/m);
    assert.match(coreCss, /:is\(\[dir="rtl"\]\.liveux-fm-root, \[dir="rtl"\] \.liveux-fm-root:not\(\[dir="ltr"\]\)\) \.liveux-fm-progress-bar/);
    assert.doesNotMatch(coreCss, /^\[data-fm-color-scheme="dark"\] \[data-liveux-theme=/m);
    assert.equal((coreCss.match(/\.liveux-fm-root\[data-fm-color-scheme="dark"\] \[data-liveux-theme=/g) || []).length, 8);
    assert.match(coreCss, /\.liveux-fm-picker-card:focus-visible,/);
    assert.match(coreCss, /:is\(\.liveux-fm-card, \.liveux-fm-folder-tile, \.liveux-fm-list-row\)\.is-selected,/);

    const crudSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/crud_modals_module.js'), 'utf8');
    assert.match(crudSrc, /liveux-fm-usage-alert is-warn" role="alert"/);
    assert.match(crudSrc, /liveux-fm-usage-clean" role="status"/);
    assert.match(crudSrc, /ctrl\._registerModalCloseCleanup\?\.\(precheckCleanupKey, precheckCleanup\);/);

    const trashSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/trash_module.js'), 'utf8');
    assert.match(trashSrc, /renderTrash\(ctrl, Array\.isArray\(data\.entries\) \? data\.entries : \[\]\);/);
    assert.match(trashSrc, /if \(ctrl\.isDisconnected \|\| \(ctrl\.profileValue \|\| ''\) !== sourceProfile\) \{\s*return;\s*\}\s*ctrl\.invalidateClientCaches\(\);/);

    const moveSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/move_modal_module.js'), 'utf8');
    assert.match(moveSrc, /const setTabFocusRow = \(row\) =>/);
    assert.match(moveSrc, /tabindex="\$\{active \? '0' : '-1'\}"/);
    assert.match(moveSrc, /tabindex="\$\{rootActive \? '0' : '-1'\}"/);

    const uploadModalSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(uploadModalSrc, /role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="\$\{pct\}"/);
    assert.match(uploadModalSrc, /entry\.bar\.setAttribute\?\.\('aria-valuenow', String\(pct\)\);/);

    const pgSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/picker_gallery_module.js'), 'utf8');
    assert.match(pgSrc, /fromIndex < 0 \|\| toIndex < 0 \|\| fromIndex >= nodes\.length/);
    assert.equal((pgSrc.match(/aria-label="\$\{ctrl\.escapeAttr\(filename\)\}"/g) || []).length, 3);

    const dlgRtSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/dialog_runtime_module.js'), 'utf8');
    assert.match(dlgRtSrc, /const rawHtml = await res\.text\(\);\s*if \(ctrl\.isDisconnected \|\| controller\.signal\.aborted/);

    const sbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sbSrc, /const isBackgroundOtherVolume = isBgToken \|\| \(allowOtherVolume && requestedVol !== ctrl\.volumeValue\);/);

    const ctxSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/context_menu_module.js'), 'utf8');
    assert.match(ctxSrc, /c\.openFileMetadataModal\(found\);\s*\} else \{\s*c\.restoreRootFocus\?\.\(\);/);

    const inspSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/inspector_module.js'), 'utf8');
    assert.match(inspSrc, /if \(showDimsRow && thumbsEnabled\) \{\s*scheduleImageDimensionProbe\(ctrl, activeItem, dimKey, probeSrc, cachedDimText !== null\);/);
});

test('Sweep 140: crud _registerModalCloseCleanup key+fn, bgTree per-volume abort map & token split, move_modal roving tabindex collapse/expand/click, picker non-nested dropzone buttons & navigation_async debounce/drift/cache guards', () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const crudSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/crud_modals_module.js'), 'utf8');
    assert.match(crudSrc, /ctrl\._registerModalCloseCleanup\?\.\(precheckCleanupKey, precheckCleanup\);/);
    assert.match(crudSrc, /ctrl\._modalCloseCleanups\?\.delete\?\.\(precheckCleanupKey\);/);

    const sbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sbSrc, /ctrl\._bgTreeAbortControllers instanceof Map/);
    assert.match(sbSrc, /const seq = \(ctrl\._bgTreeSeq = \(ctrl\._bgTreeSeq \|\| 0\) \+ 1\);/);
    assert.match(sbSrc, /ctrl\._bgTreeAbortControllers\?\.get\?\.\(requestedVol\) === controller/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /this\._bgTreeLoadTokens instanceof Map/);

    const moveSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/move_modal_module.js'), 'utf8');
    assert.match(moveSrc, /if \(existingTab0\.length > 1\) \{\s*newActive\.setAttribute\?\.\('tabindex', '-1'\);/);
    assert.match(moveSrc, /existingUl\.remove\(\);\s*if \(!treeBox\.querySelector\?\.\('\[role="treeitem"\]\[tabindex="0"\]'\)\) \{\s*row\.setAttribute\?\.\('tabindex', '0'\);/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /!ctrl\.serverSearchTimer && !ctrl\.recursiveTimer/);
    assert.match(navSrc, /\} else if \(wantsTree && ok\) \{/);
    assert.equal((navSrc.match(/&& !ctrl\.recursiveTimer/g) || []).length >= 5, true);
    assert.equal((navSrc.match(/\|\| hasServerPageDrift\(\)\)/g) || []).length, 2);

    const pickerTwig = fs.readFileSync(path.join(bundleRoot, 'templates/form/picker.html.twig'), 'utf8');
    assert.match(pickerTwig, /data-liveux--file-manager-bundle--picker|data-\{\{ ctrl \}\}-target="fileLabel">\{\{ hasValue \? value : emptyPlaceholder \}\}<\/div><\/div><div class="liveux-fm-row-sm liveux-fm-picker-dz-actions">/);
});

test('Sweep 141: bgTree isBgToken forwarding, _abortTreeFetches lifecycle cleanup, nav profile/timer guards, lexical discrete update, ARIA group roles, editor save scope & controls, clipboard profile guard & dz spacing', async () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /mod\.refreshFullTree\(this, force, serverRefresh, allowHidden, requestedVol, loadToken, hasExplicitTargetVol, isBackgroundVol\);/);
    assert.match(brSrc, /_abortTreeFetches\(\) \{/);
    assert.match(brSrc, /this\._bgTreeAbortControllers = new Map\(\);/);
    assert.equal((brSrc.match(/this\._abortTreeFetches\(\);/g) || []).length, 5);

    const sbMod = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/sidebar_async_module.js')).href);
    const prevFetch = globalThis.fetch;
    let fetchCalls = 0;
    try {
        globalThis.fetch = async () => {
            fetchCalls += 1;
            return {
                status: 200,
                ok: true,
                headers: { get: () => null },
                json: async () => ({ ok: true, tree: [] }),
            };
        };
        const fakeCtrl = {
            isDisconnected: false,
            volumeValue: 'local',
            profileValue: 'default',
            localeValue: 'en',
            showTreeValue: true,
            hasSidebarTarget: true,
            treeUrlValue: '/_fm/tree',
            treeCache: new Map(),
            treeEtags: new Map(),
            _treeLoadToken: 99,
            _bgTreeLoadTokens: new Map([['s3', 7]]),
            _bgTreeAbortControllers: new Map(),
            _bgTreeSeq: 0,
            _getApiUrl: () => '/_fm/tree',
            renderSidebarTree: () => { },
            persistSessionTree: () => { },
        };
        await sbMod.refreshFullTree(fakeCtrl, true, false, true, 's3', 7, true, true);
        assert.equal(fetchCalls, 1, 'Background tree fetch must check per-volume _bgTreeLoadTokens rather than _treeLoadToken');
    } finally {
        globalThis.fetch = prevFetch;
    }

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.equal((navSrc.match(/\(ctrl\.profileValue \|\| ''\) === requestedProfile && \(ctrl\.volumeValue \|\| ''\) === requestedVolume/g) || []).length, 2);
    assert.match(navSrc, /if \(driftTargetPage !== null && typeof ctrl\.fetchServerPage === 'function' && !ctrl\.serverSearchTimer && !ctrl\.recursiveTimer\)/);

    const lexSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations/lexical_adapter.js'), 'utf8');
    assert.match(lexSrc, /inserted\.push\(\.\.\.createdFiles\);\s*\}\s*\}, \{ discrete: true \}\);/);

    const pgSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/picker_gallery_module.js'), 'utf8');
    assert.equal((pgSrc.match(/role="group" tabindex="/g) || []).length, 3);
    assert.match(pgSrc, /if \(e\.altKey \|\| e\.ctrlKey \|\| e\.metaKey \|\| e\.isComposing\)/);

    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.match(secSrc, /<div class="liveux-fm-quota-stacked" role="group" aria-label=/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss, /\.liveux-fm-picker-dz-actions \{ justify-content: center; margin-top: 8px; \}/);

    const edSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/image_editor_module.js'), 'utf8');
    assert.match(edSrc, /const saveLoadingScope = `editor:\$\{this\._editorSaveSeq = \(this\._editorSaveSeq \|\| 0\) \+ 1\}`;/);
    assert.match(edSrc, /if \(maxWInput\) \{\s*maxWInput\.disabled = isSaving;/);
    assert.match(edSrc, /if \(maxHInput\) \{\s*maxHInput\.disabled = isSaving;/);

    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /if \(!ctrl\.isDisconnected && \(ctrl\.profileValue \|\| ''\) === sourceProfile\) \{\s*ctrl\.invalidateClientCaches\(\);/);
    assert.match(clipSrc, /typeof ctrl\.formatNumber === 'function' \? ctrl\.formatNumber\(count\) : String\(count\)/);

    const dndSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/drag_drop_module.js'), 'utf8');
    assert.doesNotMatch(dndSrc, /if \(document\.body\?\.style\) \{\s*if \(document\.body\?\.style\)/);
});

test('Sweep 142: multipart signed headers & part validation, CSS linear url-comment scan, invalidateScope tree abort, ETag deletion, dropzone rollback seq & inherited RTL, progress clamp, IME guard, adapter hardening, context menu idx>0 & triple-encoding/ADS guards', async () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const engSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.match(engSrc, /blob,\s*part\.headers \|\| \{\},/);
    assert.match(engSrc, /!Number\.isInteger\(partNum\) \|\| partNum < 1 \|\| !Number\.isFinite\(state\.partSize\) \|\| state\.partSize <= 0 \|\| !Number\.isFinite\(partSize\) \|\| partSize <= 0/);
    assert.match(engSrc, /if \(!presignData\.completionToken\) \{/);
    assert.match(engSrc, /job\.directSingle = null;\s*job\.directMultipart = null;/);

    const cssMod = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/css_sanitizer_module.js')).href);
    assert.equal(cssMod.hasUnsafeCssValue('url(/*x*/#a)'), true);
    assert.equal(cssMod.hasUnsafeCssValue('url('.repeat(5000)), true);

    const urlMod = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/url_guard_module.js')).href);
    assert.equal(urlMod.isSafeUrl('/uploads/%25252e%25252e/secret.txt'), false);
    assert.equal(urlMod.isSafeRelativePath('dir/file.txt:stream'), false);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /const bgCtrl = this\._bgTreeAbortControllers\?\.get\?\.\(targetVol\);/);
    assert.match(brSrc, /fill="currentColor" aria-hidden="true"/);

    const sbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sbSrc, /\} else \{\s*ctrl\.treeEtags\?\.delete\?\.\(requestedVol\);/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.doesNotMatch(dzSrc, /_isSessionUploaded\(/);
    assert.match(dzSrc, /const rollbackSeq = \(this\._rollbackSeq = \(this\._rollbackSeq \|\| 0\) \+ 1\);/);
    assert.match(dzSrc, /if \(this\._rollbackSeq === rollbackSeq\) \{\s*this\._rollingBack = false;/);
    assert.match(dzSrc, /if \(d === 'rtl' \|\| d === 'ltr'\) \{\s*dirVal = d;/);

    const umSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(umSrc, /const pct = Number\.isFinite\(rawPct\) \? Math\.max\(0, Math\.min\(100, rawPct\)\) : 0;/);

    const kbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/keyboard_module.js'), 'utf8');
    assert.match(kbSrc, /event\.isComposing \|\| event\.keyCode === 229/);
    assert.match(kbSrc, /summary:not\(\[hidden\]\)/);

    const ctxSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/context_menu_module.js'), 'utf8');
    assert.match(ctxSrc, /items\.some\(\(row, idx\) => idx > 0 &&/);

    const adGuard = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/integrations/_url_guard.js')).href);
    assert.equal(adGuard.isImageUrl('/dl?path=a.png&path=b.exe'), false);

    const lexSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations/lexical_adapter.js'), 'utf8');
    assert.match(lexSrc, /activeSel\.collapseToEnd\(\);/);
    const tipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations/tiptap_adapter.js'), 'utf8');
    assert.match(tipSrc, /editor\.view\?\.dom\?\.isConnected === false/);
    assert.match(tipSrc, /rel: 'noopener noreferrer'/);
    const sumSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations/summernote_adapter.js'), 'utf8');
    assert.match(sumSrc, /isNewWindow: false, rel: 'noopener noreferrer'/);
    const tinySrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations/tinymce_adapter.js'), 'utf8');
    assert.match(tinySrc, /typeof callback !== 'function'/);

    const crudSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/crud_modals_module.js'), 'utf8');
    assert.match(crudSrc, /preloadedUsage\.policy !== 'block'/);
    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.doesNotMatch(secSrc, /Object\.hasOwn\(/);

    const pickerTwig = fs.readFileSync(path.join(bundleRoot, 'templates/form/picker.html.twig'), 'utf8');
    assert.match(pickerTwig, /button_label is not same as\(null\) and button_label is not same as\(''\)/);
    const dzTwig = fs.readFileSync(path.join(bundleRoot, 'templates/components/Dropzone.html.twig'), 'utf8');
    assert.match(dzTwig, /this\.label is not same as\(null\) and this\.label is not same as\(''\)/);
    const sbTwig = fs.readFileSync(path.join(bundleRoot, 'templates/base/parts/_sidebar.html.twig'), 'utf8');
    assert.match(sbTwig, /role="separator" aria-orientation="vertical" aria-label=/);
});

test('Sweep 143: adapter null-entry guards, dialog_runtime rawtext/ping/is/cite, lexical backward collapse, nav dirRequestToken drift reset, keyboard volumes, color hex validation, move focus restore, invalidateScope tree abort, dropzone driver check & +N aria-labels', async () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    for (const adapter of ['ckeditor5_adapter.js', 'editorjs_adapter.js', 'quill_adapter.js', 'summernote_adapter.js', 'tiptap_adapter.js', 'trix_adapter.js']) {
        const src = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations', adapter), 'utf8');
        assert.match(src, /const rawUrl = file\?\.url \|\| file\?\.path \|\| '';/, `${adapter} must guard null entries`);
    }

    const dlgRtSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/dialog_runtime_module.js'), 'utf8');
    assert.match(dlgRtSrc, /'noscript', 'noembed', 'noframes', 'xmp', 'plaintext', 'portal', 'fencedframe', 'param'/);
    assert.match(dlgRtSrc, /'cite', 'longdesc', 'manifest', 'usemap'/);
    assert.match(dlgRtSrc, /name === 'ping'/);
    assert.match(dlgRtSrc, /name === 'is'/);
    assert.match(dlgRtSrc, /if \(tagLower === 'template' && el\.content\)/);

    const lexSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/integrations/lexical_adapter.js'), 'utf8');
    assert.match(lexSrc, /activeSel\.isBackward\?\.\(\) && typeof activeSel\.focus\.set === 'function'/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.equal((navSrc.match(/requestToken: undefined, dirRequestToken: undefined/g) || []).length, 2);

    const kbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/keyboard_module.js'), 'utf8');
    assert.match(kbSrc, /openMoveModal\(first\.path, first\.name, first\.kind === 'folder', typeof first\.volume === 'string'/);
    assert.match(kbSrc, /openCloneModal\(item\.path, item\.name, typeof item\.volume === 'string'/);
    assert.match(kbSrc, /openFolderColorModal\(item\.path, item\.name, item\.color \|\| '', item\.icon \|\| '', typeof item\.volume === 'string'/);
    assert.match(kbSrc, /openRenameModal\(first\.path, first\.name, typeof first\.volume === 'string'/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /const vol = typeof item\.volume === 'string' \? item\.volume : this\.volumeValue;/);
    assert.match(brSrc, /directToken && presignAbortUrl && this\.isSafeHttpOrPathUrl\(presignAbortUrl\)/);

    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.match(secSrc, /const normalizeHexInput = \(raw\) =>/);
    assert.match(secSrc, /hexInput\.setAttribute\('aria-invalid', 'true'\);/);

    const moveSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/move_modal_module.js'), 'utf8');
    assert.match(moveSrc, /const hadFocusInTree = Boolean/);
    assert.match(moveSrc, /role="note" aria-label=/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /\} else if \(cfg\.driver !== 'AwsS3'\)/);
    assert.match(dzSrc, /this\._rollbackSeq !== rollbackSeq/);
    assert.match(dzSrc, /class="liveux-fm-dz-lib-more" aria-label="/);

    const adGuard = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/integrations/_url_guard.js')).href);
    assert.equal(adGuard.isImageUrl('/dl?path=%ZZ&path=photo.jpg'), false);
    assert.equal(adGuard.isImageUrl('/dl?path=evil.html%23.png'), false);

    const engSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.match(engSrc, /state\.completedParts\.has\(Number\(p\.partNumber\)\)/);
    assert.match(engSrc, /if \(!presignData\.completionToken\) \{/);
    assert.match(engSrc, /Boolean\(ctrl\.isDisconnected\)/);

    const trashSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/trash_module.js'), 'utf8');
    assert.match(trashSrc, /moreBtn\.setAttribute\?\.\('aria-label'/);
    const umSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(umSrc, /role="note" aria-label=/);
    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /contentType\.includes\('text\/html'\)/);
    const eaTwig = fs.readFileSync(path.join(bundleRoot, 'templates/easyadmin/field.html.twig'), 'utf8');
    assert.match(eaTwig, /aria-label="\+\{\{ items\|length - 4 \}\}"/);
});

test('Sweep 144: dropzone fail-closed driver/shortcuts/focus/rollbackSeq/forced-colors, invalidateScope bg token, color modal rAF/aria-invalid, drag_drop profile guard, lightbox resize/inline dedup, picker dir=auto, theme dedup & upload_engine MIME dedup', async () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /if \(Array\.isArray\(cfg\.volumeDrivers\)\) \{\s*return false;\s*\}/);
    assert.match(dzSrc, /\} else if \(cfg\.driver !== 'AwsS3'\) \{/);
    assert.match(dzSrc, /event\.isComposing \|\| event\.keyCode === 229 \|\| event\.altKey \|\| event\.ctrlKey \|\| event\.metaKey/);
    assert.match(dzSrc, /this\._rollbackSeq = \(this\._rollbackSeq \|\| 0\) \+ 1;\s*this\._clearQueuedFiles\(\);/);
    assert.match(dzSrc, /const hadFocusInMore = isAppend/);

    const dzCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/dropzone.css'), 'utf8');
    assert.match(dzCss, /\.liveux-fm-dz-tab\.is-active,\s*\.liveux-fm-dz-lib-card\.is-selected/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /this\._bgTreeLoadTokens\.set\(targetVol, \(this\._bgTreeLoadTokens\.get\(targetVol\) \|\| 0\) \+ 1\);/);

    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.match(secSrc, /let pendingNativeColor = null;/);
    assert.match(secSrc, /const isFocalCoord = \(v\) => \(typeof v === 'number'/);

    const ddSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/drag_drop_module.js'), 'utf8');
    assert.equal((ddSrc.match(/if \(ctrl\.isDisconnected \|\| \(ctrl\.profileValue \|\| ''\) !== sourceProfile\)/g) || []).length >= 4, true);
    assert.match(ddSrc, /cleanName\.includes\('\/'\) \|\| cleanName\.includes\('\\\\'\)/);
    assert.match(ddSrc, /bulkCount\.textContent = typeof ctrl\.formatNumber === 'function'/);

    const lbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lbSrc, /const stageChanged = hasBaseStage && \(/);
    assert.match(lbSrc, /p\.set\('inline', '1'\);/);

    const pgSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/picker_gallery_module.js'), 'utf8');
    assert.match(pgSrc, /cur = cur\.parentElement;/);
    assert.equal((pgSrc.match(/dir="auto"/g) || []).length, 2);

    const trashSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/trash_module.js'), 'utf8');
    assert.match(trashSrc, /ctrl\._treeLoadToken = \(ctrl\._treeLoadToken \|\| 0\) \+ 1;\s*ctrl\._activeTreeVol = null;\s*if \(ctrl\.treeAbortController\)/);

    const dlgRtSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/dialog_runtime_module.js'), 'utf8');
    assert.match(dlgRtSrc, /&& SCHEME_DENY_ATTRS\.has\(localName\)/);

    const inspSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/inspector_module.js'), 'utf8');
    assert.match(inspSrc, /const isFocalCoord = \(v\) => \(typeof v === 'number'/);

    const umSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(umSrc, /const rawAllow = typeof ctrl\._memoJsonValue === 'function'/);

    const engSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.equal((engSrc.match(/'application\/x-perl'/g) || []).length, 1);
    assert.equal((engSrc.match(/'text\/x-perl'/g) || []).length, 1);
    assert.equal((engSrc.match(/'application\/x-ruby'/g) || []).length, 1);
    assert.equal((engSrc.match(/'text\/x-ruby'/g) || []).length, 1);

    const urlMod = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/url_guard_module.js')).href);
    const themeMod = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/theme_css_module.js')).href);
    assert.equal(urlMod.LAZY_BUILTIN_THEMES, themeMod.LAZY_BUILTIN_THEMES);

    const eaTwig = fs.readFileSync(path.join(bundleRoot, 'templates/easyadmin/field.html.twig'), 'utf8');
    assert.match(eaTwig, /role="note" aria-label="\+\{\{ items\|length - 4 \}\}"/);
});

test('Sweep 145: pendingNativeColor clear, dropzone firstNewIdx & tif/tiff, lightbox resize reset, per-volume bgTree tokens, trash error clear, drag_drop truncReason & profile walk, daisyui @supports order, Dropzone twig cleanup & cross-volume editor', async () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const secSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/secondary_modals_module.js'), 'utf8');
    assert.equal((secSrc.match(/pendingNativeColor = null;/g) || []).length >= 7, true);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /'tif', 'tiff'/);
    assert.match(dzSrc, /const priorPaths = isAppend \? new Set\(this\._libraryItems\.map/);
    assert.match(dzSrc, /const firstNewIdx = isAppend/);

    const lbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lbSrc, /if \(stageChanged\) \{\s*img\.style\.width = '';\s*img\.style\.height = '';\s*img\.style\.maxWidth = '';\s*img\.style\.maxHeight = '';\s*img\.style\.transform = '';/);

    const trashSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/trash_module.js'), 'utf8');
    assert.match(trashSrc, /function renderTrashError\(ctrl, message\)/);
    assert.equal((trashSrc.match(/renderTrashError\(ctrl, msg\);/g) || []).length, 3);

    const ddSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/drag_drop_module.js'), 'utf8');
    assert.match(ddSrc, /let scanTruncReason = null;/);
    assert.match(ddSrc, /scanTruncReason === 'depth'/);
    assert.match(ddSrc, /scanTruncReason === 'dirs'/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    const darkFallbackIdx = coreCss.indexOf('--liveux-fm-accent-hover: #b0b8ff;');
    const darkColorMixIdx = coreCss.indexOf('--liveux-fm-accent-hover: color-mix(in srgb, var(--color-primary, #949eff)');
    assert.equal(darkFallbackIdx > 0 && darkColorMixIdx > darkFallbackIdx, true);

    const inspSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/inspector_module.js'), 'utf8');
    assert.match(inspSrc, /curCtrl\.openImageEditorModal\(item\.path, item\.name, item\.url, item\.downloadUrl, itemVol\);/);
    const imgEdSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/image_editor_module.js'), 'utf8');
    assert.match(imgEdSrc, /const targetVol = typeof volume === 'string' && volume !== ''/);

    const urlSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/url_guard_module.js'), 'utf8');
    assert.match(urlSrc, /link\[rel="stylesheet"\]\[href\*="file-manager-bundle\/styles\/browser"\]/);

    const themeSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/theme_css_module.js'), 'utf8');
    assert.doesNotMatch(themeSrc, /clean === 'bootstrap5'/);

    const dzTwig = fs.readFileSync(path.join(bundleRoot, 'templates/components/Dropzone.html.twig'), 'utf8');
    assert.doesNotMatch(dzTwig, /data-fm-theme/);
    assert.match(dzTwig, /this\.name is not same as\(''\)/);
    assert.match(dzTwig, /_maxLabel is not same as\(''\)/);
    assert.match(dzTwig, /role="tablist" aria-label="/);
});

test('Sweep 146: trash error back action, cross-volume editor arg forwarding, unified bg/active tree tokens, upload ext rules & profile scopes, lightbox scrollbar guard, explicit root path, daisyui explicit dark isolation, picker hash order, Dropzone data-model, forced-colors overlays & pinBtn guard', async () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const trashSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/trash_module.js'), 'utf8');
    assert.doesNotMatch(trashSrc, /data-fm-trash-back/);
    assert.match(trashSrc, /function renderTrashError[\s\S]*?data-action="\$\{CTRL\}#toggleTrash"/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /openImageEditorModal\(path, name, url, downloadUrl = null, volume = null\)/);
    assert.match(brSrc, /this\._activeTreeVol = requestedVol;/);
    assert.match(brSrc, /this\._bgTreeLoadTokens\.clear\(\);/);

    const sbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sbSrc, /ctrl\._bgTreeLoadTokens\.delete\(requestedVol\);/);

    const ctxSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/context_menu_module.js'), 'utf8');
    assert.match(ctxSrc, /c\.openImageEditorModal\(path, name, url, downloadUrl, targetVol\);/);
    const kbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/keyboard_module.js'), 'utf8');
    assert.match(kbSrc, /ctrl\.openImageEditorModal\(item\.path, item\.name, item\.url, item\.downloadUrl, typeof item\.volume === 'string'/);

    const engMod = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/upload_engine_module.js')).href);
    assert.equal(engMod.matchesMimePatternList('image/jpeg', ['jpg', 'png'], 'photo.jpg'), true);
    assert.equal(engMod.matchesMimePatternList('text/plain', ['jpg', 'png'], 'notes.txt'), false);
    assert.equal(engMod.matchesMimePatternList('', ['.php'], 'shell.php'), true);

    const engSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.match(engSrc, /const scopeKey = `\$\{prof\}\\0\$\{vol\}`;/);

    const navSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/navigation_async_module.js'), 'utf8');
    assert.match(navSrc, /if \(explicitDetailPath && typeof detail\.path === 'string'\) \{/);

    const lbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/preview_lightbox_module.js'), 'utf8');
    assert.match(lbSrc, /const hasBaseStage = Boolean\(img\.dataset && img\.dataset\.baseStageW && img\.dataset\.baseStageH\);/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    const darkMixBlock = coreCss.slice(coreCss.indexOf('/* Dark explicit') === -1 ? coreCss.indexOf('--liveux-fm-accent-hover: #b0b8ff;') : 0, coreCss.indexOf('.liveux-fm-picker[data-fm-color-scheme="light"][data-liveux-theme="daisyui"]'));
    assert.doesNotMatch(darkMixBlock.slice(darkMixBlock.indexOf('@supports')), /\[data-fm-color-scheme="dark"\]/);
    assert.match(coreCss, /\.liveux-fm-focal-dot \{\s*forced-color-adjust: none;/);
    assert.match(coreCss, /\.liveux-fm-swatches button\[aria-pressed="true"\] \{\s*outline: 2px solid Highlight;/);

    const pickerTwig = fs.readFileSync(path.join(bundleRoot, 'templates/form/picker.html.twig'), 'utf8');
    assert.match(pickerTwig, /dropzoneNoHash = hasValue \? value\|split\('#'\)\|first : ''/);

    const dzTwig = fs.readFileSync(path.join(bundleRoot, 'templates/components/Dropzone.html.twig'), 'utf8');
    assert.match(dzTwig, /_isExactModel \? '' : _attrKey/);
    assert.match(dzTwig, /role="tablist" aria-label="\{\{ _i18n\['dropzone_widget\.tab_upload'\]/);

    const clipSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/clipboard_bulk_module.js'), 'utf8');
    assert.match(clipSrc, /if \(!key \|\| \(ctrl\.togglingPinPaths && ctrl\.togglingPinPaths\.has\(pinKey\)\)\)/);
    assert.match(clipSrc, /pinBtn === activeBtn && \(ctrl\.profileValue \|\| ''\) === sourceProfile/);
});

test('Sweep 147: context_menu targetVol fix, dialog explicitPath & sheet check, editor cached volume guard, bgTree early-return cleanup, upload wildcard & foreign-profile retain, SVG-only modal direct, move_modal error, cutSet profile, keyboard trap/trash, url_guard sheet check, dotfile ext & focal ::after', async () => {
    const bundleRoot = path.resolve(__dirname, '../..');

    const ctxSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/context_menu_module.js'), 'utf8');
    assert.doesNotMatch(ctxSrc, /\bmenuVolume\b/);
    assert.match(ctxSrc, /c\._activeDirFetchKey = null;/);

    const dlgSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dialog_controller.js'), 'utf8');
    assert.match(dlgSrc, /explicitPath: detail\.path !== undefined && detail\.path !== null/);
    assert.match(dlgSrc, /if \(link\.sheet\) \{\s*return true;\s*\}/);

    const brSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/browser_controller.js'), 'utf8');
    assert.match(brSrc, /const matchesTargetVol = \(it\) => Boolean\(it\)/);
    assert.match(brSrc, /this\.clipboard\.profile === \(this\.profileValue \|\| ''\)/);

    const imgEdSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/image_editor_module.js'), 'utf8');
    assert.match(imgEdSrc, /const matchesTargetVol = \(it\) => Boolean\(it\)/);

    const engMod = await import(pathToFileURL(path.join(bundleRoot, 'assets/js/upload_engine_module.js')).href);
    assert.equal(engMod.matchesMimePatternList('', ['*/*'], 'README'), true);
    assert.equal(engMod.matchesMimePatternList('', ['*'], 'foo.'), true);

    const engSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_engine_module.js'), 'utf8');
    assert.match(engSrc, /deferredForeignScopes\.set\(scopeKey, dirs\);/);

    const umSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/upload_modal_module.js'), 'utf8');
    assert.match(umSrc, /const svgOnlyAllow = allowList\.length > 0/);
    assert.match(umSrc, /&& !svgOnlyAllow/);

    const moveSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/move_modal_module.js'), 'utf8');
    assert.match(moveSrc, /if \(!ctrl\.treeCache\.has\(sourceVolume\)/);

    const kbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/keyboard_module.js'), 'utf8');
    assert.match(kbSrc, /\[inert\], \[aria-hidden="true"\], fieldset\[disabled\]/);
    assert.match(kbSrc, /resolveVerticalArrowIndex\(ctrl, cards, paths, idx, arrowKey, activeViewMode\);/);

    const sbSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/sidebar_async_module.js'), 'utf8');
    assert.match(sbSrc, /ctrl\.treeAbortController = null;\s*ctrl\._activeTreeVol = null;/);

    const urlSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/url_guard_module.js'), 'utf8');
    assert.match(urlSrc, /if \(coreLink\?\.sheet\) \{/);

    const trashSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/trash_module.js'), 'utf8');
    assert.match(trashSrc, /ctrl\._activeTreeVol = null;/);

    const dzSrc = fs.readFileSync(path.join(bundleRoot, 'assets/controllers/dropzone_controller.js'), 'utf8');
    assert.match(dzSrc, /return dot >= 0 && dot < clean\.length - 1/);

    const coreCss = fs.readFileSync(path.join(bundleRoot, 'assets/styles/core.css'), 'utf8');
    assert.match(coreCss, /\.liveux-fm-focal-dot::after \{\s*background: HighlightText;\s*\}/);

    const dlgRtSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/dialog_runtime_module.js'), 'utf8');
    assert.doesNotMatch(dlgRtSrc, /name === 'ping' \|\| localName === 'ping'/);

    const actSrc = fs.readFileSync(path.join(bundleRoot, 'assets/js/action_runtime_module.js'), 'utf8');
    assert.match(actSrc, /const localeKey = String\(ctrl\.localeValue \?\? ''\)\.trim\(\) \|\| 'en';/);
});










