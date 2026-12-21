/**
 * Lazy-loaded Context Menu (Empty Area + Single/Multi-Select File & Folder Menus) for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/context_menu_module.js')`.
 */
import { UI_ICON_FALLBACK_PATHS } from './ui_icons_module.js';

function applySortOrLimitView(c) {
    if (typeof c._applySortOrPerPageView === 'function') {
        c._applySortOrPerPageView();
        return;
    }
    if (c.navRollbackBase) {
        return;
    }
    if (
        c.recursiveSearch
        && c.isRecursiveQueryReady?.()
        && c.recursiveItems === null
        && !c.searchAbortController
        && !c.recursiveTimer
        && c.listUrlValue
    ) {
        if (c.abortController) {
            try {
                c.abortController.abort();
            } catch (_) { }
            c.abortController = null;
            c._activeDirFetchKey = null;
            c.dirRequestToken = (c.dirRequestToken || 0) + 1;
            if (!c.isDisconnected) {
                c.setLoading?.(false, 'dir');
            }
        }
        c.ensureOverlayCssLoaded?.();
        c.fetchRecursiveSearch?.();
        return;
    }
    if (c.isServerPaginatedDirectory?.()) {
        c.fetchServerPage(1);
        return;
    }
    c.applyClientView();
}

function buildContextNavHtml(ctrl) {
    ctrl.registerUiIconFallbacks?.(UI_ICON_FALLBACK_PATHS);
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    if (caps.showContextNav === false) {
        return '';
    }

    const buttons = [];
    if (caps.showHistoryButtons !== false) {
        const tBack = ctrl.escapeAttr(ctrl.t('actions.back'));
        const tFwd = ctrl.escapeAttr(ctrl.t('actions.forward'));
        buttons.push(`
                <button type="button" class="liveux-fm-ctx-nav-btn" role="menuitem" data-ctx-nav="back" ${ctrl.canGoBack() ? '' : 'disabled'} title="${tBack}" aria-label="${tBack}">
                    <svg width="14" height="14" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18"/></svg>
                </button>
                <button type="button" class="liveux-fm-ctx-nav-btn" role="menuitem" data-ctx-nav="forward" ${ctrl.canGoForward() ? '' : 'disabled'} title="${tFwd}" aria-label="${tFwd}">
                    <svg width="14" height="14" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3"/></svg>
                </button>`);
    }
    if (caps.showUpButton !== false) {
        const tUp = ctrl.escapeAttr(ctrl.t('actions.up'));
        buttons.push(`
                <button type="button" class="liveux-fm-ctx-nav-btn" role="menuitem" data-ctx-nav="up" ${ctrl.canGoUp() ? '' : 'disabled'} title="${tUp}" aria-label="${tUp}">
                    <svg width="14" height="14" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 10.5 12 3m0 0 7.5 7.5M12 3v18"/></svg>
                </button>`);
    }
    if (caps.showRefreshButton !== false) {
        const tRefresh = ctrl.escapeAttr(ctrl.t('actions.refresh'));
        buttons.push(`
                <button type="button" class="liveux-fm-ctx-nav-btn" role="menuitem" data-ctx-nav="refresh" title="${tRefresh}" aria-label="${tRefresh}">
                    <svg width="14" height="14" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99"/></svg>
                </button>`);
    }

    if (buttons.length === 0) {
        return '';
    }

    return `<div class="liveux-fm-ctx-nav">${buttons.join('')}</div>`;
}

const menuDelegationState = new WeakMap();

function ensureContextMenuDelegation(ctrl, menu, state) {
    let record = menuDelegationState.get(menu);
    if (record) {
        record.ctrl = ctrl;
        record.state = state;
        return;
    }
    const onClick = async (e) => {
        const cur = menuDelegationState.get(menu);
        if (!cur) {
            return;
        }
        const c = cur.ctrl;
        if (!c || c.isDisconnected) {
            return;
        }
        const st = cur.state;
        const target = e.target;

        const navBtn = target?.closest?.('[data-ctx-nav]');
        if (navBtn && menu.contains?.(navBtn)) {
            e.stopPropagation?.();
            if (navBtn.disabled) {
                return;
            }
            c.hideContextMenu(true);
            const nav = navBtn.dataset.ctxNav;
            if (nav === 'back') {
                await c.goBack();
            } else if (nav === 'forward') {
                await c.goForward();
            } else if (nav === 'up') {
                await c.goUp();
            } else if (nav === 'refresh') {
                await c.refreshCurrent();
            }
            return;
        }

        const subTrigger = target?.closest?.('.liveux-fm-ctx-sub > .liveux-fm-ctx-item');
        if (subTrigger && menu.contains?.(subTrigger)) {
            e.stopPropagation?.();
            const parent = subTrigger.parentElement;
            if (parent) {
                const willOpen = !parent.classList.contains('is-open');
                menu.querySelectorAll?.('.liveux-fm-ctx-sub.is-open')?.forEach((node) => {
                    node.classList.remove('is-open');
                    node.querySelector?.(':scope > .liveux-fm-ctx-item')?.setAttribute?.('aria-expanded', 'false');
                });
                parent.classList.toggle('is-open', willOpen);
                subTrigger.setAttribute?.('aria-expanded', willOpen ? 'true' : 'false');
            }
            return;
        }

        const dlLink = target?.closest?.('[data-ctx-download]');
        if (dlLink && menu.contains?.(dlLink)) {
            c.hideContextMenu(true);
            return;
        }

        const sortByBtn = target?.closest?.('[data-ctx-sort-by]');
        if (sortByBtn && menu.contains?.(sortByBtn)) {
            e.stopPropagation?.();
            c.hideContextMenu(true);
            if (c.trashMode) {
                return;
            }
            c._cancelPendingTrashEnter?.();
            c._filterActionToken = (c._filterActionToken || 0) + 1;
            c.sortByValue = sortByBtn.dataset.ctxSortBy;
            if (c.hasSortBySelectTarget) {
                c.sortBySelectTarget.value = c.sortByValue;
            }
            c.pageValue = 1;
            applySortOrLimitView(c);
            return;
        }

        const sortDirBtn = target?.closest?.('[data-ctx-sort-dir]');
        if (sortDirBtn && menu.contains?.(sortDirBtn)) {
            e.stopPropagation?.();
            c.hideContextMenu(true);
            if (c.trashMode) {
                return;
            }
            c._cancelPendingTrashEnter?.();
            c._filterActionToken = (c._filterActionToken || 0) + 1;
            c.sortDirValue = sortDirBtn.dataset.ctxSortDir;
            c.syncSortDirButton();
            c.pageValue = 1;
            applySortOrLimitView(c);
            return;
        }

        const limitBtn = target?.closest?.('[data-ctx-limit]');
        if (limitBtn && menu.contains?.(limitBtn)) {
            e.stopPropagation?.();
            c.hideContextMenu(true);
            if (c.trashMode) {
                return;
            }
            c._cancelPendingTrashEnter?.();
            c._filterActionToken = (c._filterActionToken || 0) + 1;
            c.perPageValue = parseInt(limitBtn.dataset.ctxLimit, 10) || 24;
            if (c.hasPerPageSelectTarget) {
                c.perPageSelectTarget.value = String(c.perPageValue);
            }
            c.pageValue = 1;
            applySortOrLimitView(c);
            return;
        }

        const btn = target?.closest?.('[data-ctx]');
        if (!btn || !menu.contains?.(btn)) {
            return;
        }
        e.stopPropagation?.();
        const action = btn.dataset.ctx;
        const modalActions = new Set([
            'newFolder', 'uploadHere', 'newSubfolder', 'uploadToFolder',
            'move', 'editImage', 'editMeta', 'shareLink',
            'rename', 'clone', 'color', 'delete', 'preview',
        ]);
        c.hideContextMenu(!modalActions.has(action));
        if (st.mode === 'empty') {
            if (c.volumeValue !== st.viewVolume || c.profileValue !== st.viewProfile) {
                return;
            }
            if (action === 'newFolder') {
                c.openNewFolderModal(st.viewPath, st.viewVolume);
            } else if (action === 'uploadHere') {
                c.openUploadModal(st.viewPath, st.viewVolume);
            } else if (action === 'paste') {
                await c.pasteClipboard(st.viewPath, st.viewVolume);
            } else if (action === 'selectAll') {
                c.selectAllVisible();
            } else if (action === 'refresh') {
                await c.refreshCurrent();
            }
            return;
        }
        const {
            viewVolume, viewProfile, elVolume, path, name, url, downloadUrl, color, icon, isFolder,
            isMultiSelected, selectedPaths, selectedCount,
        } = st;
        const explicitElVol = typeof elVolume === 'string' ? elVolume : null;
        const targetVol = !isMultiSelected && explicitElVol !== null ? explicitElVol : viewVolume;
        const sameViewScope = c.volumeValue === viewVolume && c.profileValue === viewProfile;
        if (action === 'open') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            c.navigateTo(path, explicitElVol !== null ? explicitElVol : viewVolume);
        } else if (action === 'pasteIntoFolder') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            await c.pasteClipboard(path, explicitElVol !== null ? explicitElVol : viewVolume);
        } else if (action === 'newSubfolder') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            c.openNewFolderModal(path, targetVol);
        } else if (action === 'uploadToFolder') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            c.openUploadModal(path, explicitElVol !== null ? explicitElVol : viewVolume);
        } else if (action === 'togglePin') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            c.toggleFolderPin(path, targetVol);
        } else if (action === 'cut') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            const targets = isMultiSelected ? selectedPaths : [path];
            c.copyToClipboard('move', targets, targetVol);
        } else if (action === 'copy') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            const targets = isMultiSelected ? selectedPaths : [path];
            c.copyToClipboard('copy', targets, targetVol);
        } else if (action === 'move') {
            if (isMultiSelected) {
                if (!sameViewScope) {
                    return;
                }
                c.bulkMove();
            } else {
                if (c.profileValue !== viewProfile) {
                    return;
                }
                c.openMoveModal(path, name, isFolder, targetVol);
            }
        } else if (action === 'downloadZip') {
            if (!sameViewScope) {
                return;
            }
            await c.downloadZip();
        } else if (action === 'preview') {
            if (!sameViewScope) {
                return;
            }
            c.openPreview(path);
        } else if (action === 'editImage') {
            if (!sameViewScope) {
                return;
            }
            c.openImageEditorModal(path, name, url, downloadUrl, targetVol);
        } else if (action === 'editMeta') {
            if (!sameViewScope) {
                return;
            }
            const found = c.getActiveItemsByPathMap?.().get(path) || c.getActiveItemList().find((i) => i.path === path);
            if (found) {
                c.openFileMetadataModal(found);
            } else {
                c.restoreRootFocus?.();
            }
        } else if (action === 'extractZip') {
            if (!sameViewScope) {
                return;
            }
            c.extractZipArchive(path, { sourceVolume: targetVol, sourceProfile: viewProfile });
        } else if (action === 'copyUrl') {
            if (url && c.isSafeUrl(url) && await c.copyTextToClipboard(url) && !c.isDisconnected) {
                c.showStatus(c.t('actions.copied'), 'success');
            }
        } else if (action === 'shareLink') {
            if (!sameViewScope) {
                return;
            }
            const found = c.getActiveItemsByPathMap?.().get(path) || c.getActiveItemList().find((i) => i.path === path) || { path, name };
            c.openShareLinkModal(found);
        } else if (action === 'rename') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            c.openRenameModal(path, name, targetVol);
        } else if (action === 'clone') {
            if (!sameViewScope) {
                return;
            }
            c.openCloneModal(path, name, targetVol);
        } else if (action === 'color') {
            if (c.profileValue !== viewProfile) {
                return;
            }
            c.openFolderColorModal(path, name, color, icon, targetVol);
        } else if (action === 'delete') {
            if (isMultiSelected) {
                if (!sameViewScope) {
                    return;
                }
                c.openDeleteModal(selectedPaths, `${selectedCount}`, targetVol);
            } else {
                if (c.profileValue !== viewProfile) {
                    return;
                }
                c.openDeleteModal([path], name, targetVol);
            }
        }
    };
    record = { ctrl, state, onClick };
    menuDelegationState.set(menu, record);
    if (typeof menu.addEventListener === 'function') {
        menu.addEventListener('click', onClick);
        ctrl._registerDisconnectCleanup?.('contextMenu:click', () => {
            menu.removeEventListener?.('click', onClick);
            menuDelegationState.delete(menu);
        });
    }
}

export function positionAndOpenContextMenu(ctrl, menu, clientX, clientY) {
    ctrl.closeSettingsPopover();
    if (typeof document !== 'undefined' && document.activeElement && document.activeElement !== document.body && !menu.contains?.(document.activeElement)) {
        ctrl._lastFocusedBeforeCtxMenu = document.activeElement;
    }
    menu.hidden = false;
    menu.classList.add('is-open');
    menu.style.left = '0px';
    menu.style.top = '0px';
    const rect = typeof menu.getBoundingClientRect === 'function' ? menu.getBoundingClientRect() : null;
    const menuW = Math.max(200, Math.round(rect?.width || menu.offsetWidth || 215));
    const menuH = Math.max(80, Math.round(rect?.height || menu.offsetHeight || 260));
    const clampedLeft = Math.max(8, Math.min(clientX, window.innerWidth - menuW - 8));
    const top = Math.min(clientY, window.innerHeight - menuH - 8);
    menu.style.left = `${clampedLeft}px`;
    menu.style.top = `${Math.max(8, top)}px`;
    const ctxSize = ctrl.element?.dataset?.ctxSize;
    const submenuClearance = ctxSize === 'comfortable' ? 224 : (ctxSize === 'normal' ? 200 : 180);
    const shouldFlipX = ctrl.isRtl() ? (clampedLeft - submenuClearance < 0) : (clampedLeft + menuW + submenuClearance > window.innerWidth);
    menu.classList.toggle('is-flip-left', shouldFlipX);
    menu.classList.toggle('is-flip-x', shouldFlipX);
    const firstMenuItem = menu.querySelector?.('button:not([disabled]), a[href]');
    firstMenuItem?.focus?.();
}

function openPositionedMenu(ctrl, menu, clientX, clientY) {
    if (typeof ctrl.positionAndOpenContextMenu === 'function') {
        ctrl.positionAndOpenContextMenu(menu, clientX, clientY);
        return;
    }
    positionAndOpenContextMenu(ctrl, menu, clientX, clientY);
}

function buildMultiQuickBarHtml(ctrl, { caps, count }) {
    const btns = [];
    if (caps.move) {
        btns.push(`<button type="button" class="liveux-fm-ctx-action-btn" role="menuitem" data-ctx="cut" title="${ctrl.escapeAttr(`${ctrl.t('actions.cut')} (${count})`)}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.cut'))}">${ctrl.uiIcon('cut', 15)}</button>`);
    }
    if (caps.copy) {
        btns.push(`<button type="button" class="liveux-fm-ctx-action-btn" role="menuitem" data-ctx="copy" title="${ctrl.escapeAttr(`${ctrl.t('actions.copy_verb')} (${count})`)}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.copy_verb'))}">${ctrl.uiIcon('copy', 15)}</button>`);
    }
    if (caps.delete) {
        btns.push(`<button type="button" class="liveux-fm-ctx-action-btn is-danger" role="menuitem" data-ctx="delete" title="${ctrl.escapeAttr(`${ctrl.t('actions.delete')} (${count})`)}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.delete'))}">${ctrl.uiIcon('trash', 15)}</button>`);
    }

    return btns.length > 0 ? `<div class="liveux-fm-ctx-actions" role="group">${btns.join('')}</div>` : '';
}

export function buildItemQuickBarHtml(ctrl, { isFolder, caps, isPinned, downloadUrl }) {
    const btns = [];
    if (caps.move) {
        btns.push(`<button type="button" class="liveux-fm-ctx-action-btn" role="menuitem" data-ctx="cut" title="${ctrl.escapeAttr(`${ctrl.t('actions.cut')} (Ctrl+X)`)}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.cut'))}">${ctrl.uiIcon('cut', 15)}</button>`);
    }
    if (caps.copy) {
        btns.push(`<button type="button" class="liveux-fm-ctx-action-btn" role="menuitem" data-ctx="copy" title="${ctrl.escapeAttr(`${ctrl.t('actions.copy_verb')} (Ctrl+C)`)}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.copy_verb'))}">${ctrl.uiIcon('copy', 15)}</button>`);
    }
    if (caps.rename) {
        btns.push(`<button type="button" class="liveux-fm-ctx-action-btn" role="menuitem" data-ctx="rename" title="${ctrl.escapeAttr(`${ctrl.t('actions.rename')} (F2)`)}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.rename'))}">${ctrl.uiIcon('rename', 15)}</button>`);
    }
    if (isFolder && caps.editMetadata) {
        const pinLabel = ctrl.t(isPinned ? 'actions.unpin' : 'actions.pin');
        btns.push(`<button type="button" class="liveux-fm-ctx-action-btn ${isPinned ? 'is-active' : ''}" role="menuitem" data-ctx="togglePin" title="${ctrl.escapeAttr(pinLabel)}" aria-label="${ctrl.escapeAttr(pinLabel)}">${ctrl.uiIcon('star', 15)}</button>`);
    } else if (!isFolder && caps.download && ctrl.isSafeHttpOrPathUrl(downloadUrl)) {
        btns.push(`<a class="liveux-fm-ctx-action-btn" role="menuitem" href="${ctrl.escapeAttr(downloadUrl)}" data-turbo="false" download data-ctx-download title="${ctrl.escapeAttr(ctrl.t('actions.download'))}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.download'))}">${ctrl.uiIcon('download', 15)}</a>`);
    }
    if (caps.delete) {
        const delKey = ctrl.t('ui.key_delete');
        btns.push(`<button type="button" class="liveux-fm-ctx-action-btn is-danger" role="menuitem" data-ctx="delete" title="${ctrl.escapeAttr(`${ctrl.t('actions.delete')} (${delKey})`)}" aria-label="${ctrl.escapeAttr(ctrl.t('actions.delete'))}">${ctrl.uiIcon('trash', 15)}</button>`);
    }

    return btns.length > 0 ? `<div class="liveux-fm-ctx-actions" role="group">${btns.join('')}</div>` : '';
}

export function showEmptyAreaContextMenu(ctrl, clientX, clientY) {
    if (!ctrl.hasContextMenuTarget) {
        return;
    }
    ctrl.registerUiIconFallbacks?.(UI_ICON_FALLBACK_PATHS);
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    const items = [];
    const navHtml = buildContextNavHtml(ctrl);
    if (navHtml) {
        items.push(navHtml);
    }
    if (caps.createFolder) {
        items.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="newFolder">${ctrl.ctxIcon('newFolder')}<span>${ctrl.escapeHtml(ctrl.t('actions.new_folder'))}</span></button>`);
    }
    if (caps.upload) {
        items.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="uploadHere">${ctrl.ctxIcon('upload')}<span>${ctrl.escapeHtml(ctrl.t('actions.upload_here'))}</span></button>`);
    }
    const currentDir = ctrl.pathValue || '';
    const sameClipboardProfile = Boolean(ctrl.clipboard && (typeof ctrl.clipboard.profile !== 'string' || ctrl.clipboard.profile === (ctrl.profileValue || '')));
    const sameClipboardVol = Boolean(sameClipboardProfile && ctrl.clipboard.volume === ctrl.volumeValue);
    const validPastePaths = (!ctrl.isPasting && sameClipboardProfile && Array.isArray(ctrl.clipboard.paths))
        ? ctrl.clipboard.paths.filter((p) => {
            if (!p) {
                return false;
            }
            if (sameClipboardVol && (p === currentDir || currentDir.startsWith(`${p}/`))) {
                return false;
            }
            if (ctrl.clipboard.mode === 'move' && sameClipboardVol) {
                const parent = p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
                if (parent === currentDir) {
                    return false;
                }
            }
            return true;
        })
        : [];
    const canPaste = Boolean(
        ctrl.clipboard
        && validPastePaths.length > 0
        && ((ctrl.clipboard.mode === 'copy' && caps.copy) || (ctrl.clipboard.mode === 'move' && caps.move)),
    );
    if (canPaste) {
        items.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="paste">${ctrl.ctxIcon('paste')}<span>${ctrl.escapeHtml(ctrl.t('actions.paste'))} (${validPastePaths.length})</span></button>`);
    }
    if (ctrl.renderedPaths.length > 0 && !ctrl.isSinglePickerMode?.()) {
        items.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="selectAll">${ctrl.ctxIcon('selectAll')}<span>${ctrl.escapeHtml(ctrl.t('actions.select_all'))}</span></button>`);
    }
    if (caps.showContextNav === false && caps.showRefreshButton !== false) {
        items.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="refresh">${ctrl.ctxIcon('refresh')}<span>${ctrl.escapeHtml(ctrl.t('actions.refresh'))}</span></button>`);
    }

    const showSortSub = caps.showSort !== false;
    const showLimitSub = caps.showPerPageSelector !== false && caps.showPagination !== false;
    if ((showSortSub || showLimitSub) && items.length > 0) {
        items.push('<div class="liveux-fm-ctx-sep" role="separator"></div>');
    }

    if (showSortSub) {
        const sortFields = [
            ['name', ctrl.t('sort.field_name')],
            ['size', ctrl.t('sort.field_size')],
            ['date', ctrl.t('sort.field_date')],
            ['type', ctrl.t('sort.field_type')],
        ];
        const sortSubItems = sortFields.map(([val, label]) => (
            `<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx-sort-by="${val}"><span class="liveux-fm-ctx-check">${ctrl.sortByValue === val ? '✓' : ''}</span><span>${ctrl.escapeHtml(label)}</span></button>`
        )).join('')
            + '<div class="liveux-fm-ctx-sep" role="separator"></div>'
            + `<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx-sort-dir="asc"><span class="liveux-fm-ctx-check">${ctrl.sortDirValue === 'asc' ? '✓' : ''}</span><span>${ctrl.escapeHtml(ctrl.t('sort.asc'))}</span></button>`
            + `<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx-sort-dir="desc"><span class="liveux-fm-ctx-check">${ctrl.sortDirValue === 'desc' ? '✓' : ''}</span><span>${ctrl.escapeHtml(ctrl.t('sort.desc'))}</span></button>`;

        items.push(`<div class="liveux-fm-ctx-sub" role="none">
                <button type="button" class="liveux-fm-ctx-item" role="menuitem" aria-haspopup="menu" aria-expanded="false"><span class="liveux-fm-row-sm">${ctrl.ctxIcon('sort')}<span>${ctrl.escapeHtml(ctrl.t('sort.title'))}</span></span><span aria-hidden="true">▸</span></button>
                <div class="liveux-fm-ctx-submenu" role="menu">${sortSubItems}</div>
            </div>`);
    }

    if (showLimitSub) {
        const rawOpts = ctrl.getPerPageOptions?.() ?? (Array.isArray(ctrl.perPageOptionsValue) ? ctrl.perPageOptionsValue : []);
        const sanitizedOpts = rawOpts
            .map((n) => parseInt(n, 10))
            .filter((n) => !Number.isNaN(n) && n >= 1 && n <= 500);
        const perPageOpts = sanitizedOpts.length > 0 ? sanitizedOpts : [24, 48, 96];
        const limitSubItems = perPageOpts.map((n) => (
            `<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx-limit="${n}"><span class="liveux-fm-ctx-check">${ctrl.perPageValue === n ? '✓' : ''}</span><span>${n}</span></button>`
        )).join('');

        items.push(`<div class="liveux-fm-ctx-sub" role="none">
                <button type="button" class="liveux-fm-ctx-item" role="menuitem" aria-haspopup="menu" aria-expanded="false"><span class="liveux-fm-row-sm">${ctrl.ctxIcon('limit')}<span>${ctrl.escapeHtml(ctrl.t('sort.limit'))}</span></span><span aria-hidden="true">▸</span></button>
                <div class="liveux-fm-ctx-submenu" role="menu">${limitSubItems}</div>
            </div>`);
    }

    if (items.length === 0) {
        return;
    }
    const menu = ctrl.contextMenuTarget;
    menu.innerHTML = items.join('');
    openPositionedMenu(ctrl, menu, clientX, clientY);
    ensureContextMenuDelegation(ctrl, menu, {
        mode: 'empty',
        viewVolume: ctrl.volumeValue,
        viewProfile: ctrl.profileValue,
        viewPath: ctrl.pathValue,
    });
}

export function showContextMenuForElement(ctrl, el, clientX, clientY) {
    if (!ctrl.hasContextMenuTarget) {
        return;
    }
    ctrl.registerUiIconFallbacks?.(UI_ICON_FALLBACK_PATHS);
    ctrl.closeSettingsPopover();

    const kind = el.dataset.ctxKind;
    const isFolder = kind === 'folder';
    const path = el.dataset.path || '';
    const name = el.dataset.name || '';
    const url = el.dataset.url || '';
    const downloadUrl = el.dataset.downloadUrl || '';
    const color = el.dataset.color || '';
    const icon = el.dataset.icon || '';
    const isPinned = el.dataset.pinned === '1';
    const isImage = el.dataset.isImage === '1';
    const extension = el.dataset.extension || '';
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    const previewable = !isFolder && ctrl.getPreviewKind({ kind: 'file', isImage, extension, url, path, name }) !== null;

    const isInContent = !ctrl.hasContentAreaTarget || ctrl.contentAreaTarget.contains(el);
    const isMultiSelected = isInContent && ctrl.selectedMap.size > 1 && ctrl.selectedMap.has(path);
    const selectedPaths = isMultiSelected ? Array.from(ctrl.selectedMap.keys()) : [path];
    const selectedCount = selectedPaths.length;

    const moveActionLabel = caps.move ? ctrl.t('actions.move') : ctrl.t('actions.copy_verb');
    const items = [];
    if (isMultiSelected) {
        const multiLabel = `${selectedCount} ${ctrl.t('inspector.selected_count')}`;
        items.push(`<div class="liveux-fm-ctx-header" title="${ctrl.escapeAttr(multiLabel)}">${ctrl.escapeHtml(multiLabel)}</div>`);
        const multiQuickBarHtml = buildMultiQuickBarHtml(ctrl, { caps, count: selectedCount });
        if (multiQuickBarHtml) {
            items.push(multiQuickBarHtml);
        }

        const bulkRows = [];
        if (caps.move || caps.copy) {
            bulkRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="move">${ctrl.ctxIcon('move')}<span>${ctrl.escapeHtml(moveActionLabel)} (${selectedCount})</span></button>`);
        }
        if (caps.downloadZip && (ctrl._getApiUrl?.('zipUrlValue') ?? ctrl.zipUrlValue)) {
            bulkRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="downloadZip">${ctrl.ctxIcon('archive')}<span>${ctrl.escapeHtml(ctrl.t('actions.download_zip'))} (${selectedCount})</span></button>`);
        }
        if (bulkRows.length > 0) {
            items.push(...bulkRows);
        }
    } else {
        items.push(`<div class="liveux-fm-ctx-header" title="${ctrl.escapeAttr(name)}">${ctrl.escapeHtml(name)}</div>`);
        const quickBarHtml = buildItemQuickBarHtml(ctrl, { isFolder, caps, isPinned, downloadUrl });
        if (quickBarHtml) {
            items.push(quickBarHtml);
        }

        const pushSection = (sectionRows) => {
            if (sectionRows.length === 0) {
                return;
            }
            const last = items[items.length - 1] || '';
            if (items.length > 0 && !last.includes('liveux-fm-ctx-header') && !last.includes('liveux-fm-ctx-actions') && !last.includes('liveux-fm-ctx-sep')) {
                items.push('<div class="liveux-fm-ctx-sep" role="separator"></div>');
            }
            items.push(...sectionRows);
        };

        if (isFolder) {
            const primaryRows = [
                `<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="open">${ctrl.ctxIcon('open')}<span>${ctrl.escapeHtml(ctrl.t('actions.open'))}</span></button>`,
            ];
            const folderVol = typeof el?.dataset?.volume === 'string' ? el.dataset.volume : ctrl.volumeValue;
            const sameClipboardProfile = Boolean(ctrl.clipboard && (typeof ctrl.clipboard.profile !== 'string' || ctrl.clipboard.profile === (ctrl.profileValue || '')));
            const sameClipboardVol = Boolean(sameClipboardProfile && ctrl.clipboard.volume === folderVol);
            const validClipboardPaths = (!ctrl.isPasting && sameClipboardProfile && Array.isArray(ctrl.clipboard.paths))
                ? ctrl.clipboard.paths.filter((p) => {
                    if (!p) {
                        return false;
                    }
                    if (sameClipboardVol && (p === path || path.startsWith(`${p}/`))) {
                        return false;
                    }
                    if (ctrl.clipboard.mode === 'move' && sameClipboardVol) {
                        const parent = p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
                        if (parent === path) {
                            return false;
                        }
                    }
                    return true;
                })
                : [];
            const canPasteIntoFolder = Boolean(
                ctrl.clipboard
                && validClipboardPaths.length > 0
                && ((ctrl.clipboard.mode === 'copy' && caps.copy) || (ctrl.clipboard.mode === 'move' && caps.move)),
            );
            if (canPasteIntoFolder) {
                primaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="pasteIntoFolder">${ctrl.ctxIcon('paste')}<span>${ctrl.escapeHtml(ctrl.t('actions.paste_into_folder'))} (${validClipboardPaths.length})</span></button>`);
            }
            if (caps.upload) {
                primaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="uploadToFolder">${ctrl.ctxIcon('upload')}<span>${ctrl.escapeHtml(ctrl.t('actions.upload_to_folder'))}</span></button>`);
            }
            if (caps.createFolder) {
                primaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="newSubfolder">${ctrl.ctxIcon('newFolder')}<span>${ctrl.escapeHtml(ctrl.t('actions.new_subfolder'))}</span></button>`);
            }
            pushSection(primaryRows);

            const secondaryRows = [];
            if (caps.move || caps.copy) {
                secondaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="move">${ctrl.ctxIcon('move')}<span>${ctrl.escapeHtml(moveActionLabel)}</span></button>`);
            }
            if (caps.editMetadata) {
                secondaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="color">${ctrl.ctxIcon('color')}<span>${ctrl.escapeHtml(ctrl.t('actions.customize'))}</span></button>`);
            }
            pushSection(secondaryRows);
        } else {
            const primaryRows = [];
            if (previewable) {
                primaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="preview">${ctrl.ctxIcon('preview')}<span>${ctrl.escapeHtml(ctrl.t('actions.preview'))}</span></button>`);
            }
            if (isImage && ctrl.isEditableRasterExtension(extension) && caps.editImage && (ctrl._getApiUrl?.('imageEditUrlValue') ?? ctrl.imageEditUrlValue)) {
                primaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="editImage">${ctrl.ctxIcon('editImage')}<span>${ctrl.escapeHtml(ctrl.t('actions.edit_image'))}</span></button>`);
            }
            if (caps.editMetadata) {
                const metaLabel = ctrl.t(isImage ? 'actions.edit_image_metadata' : 'actions.edit_metadata');
                primaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="editMeta">${ctrl.ctxIcon('tag')}<span>${ctrl.escapeHtml(metaLabel)}</span></button>`);
            }
            if (caps.extractZip && extension.toLowerCase() === 'zip') {
                primaryRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="extractZip">${ctrl.ctxIcon('archive')}<span>${ctrl.escapeHtml(ctrl.t('actions.extract_zip'))}</span></button>`);
            }
            pushSection(primaryRows);

            const shareRows = [];
            if (caps.download !== false && url && ctrl.isSafeUrl(url)) {
                shareRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="copyUrl">${ctrl.ctxIcon('link')}<span>${ctrl.escapeHtml(ctrl.t('actions.copy_url'))}</span></button>`);
            }
            if (caps.share) {
                shareRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="shareLink">${ctrl.ctxIcon('share')}<span>${ctrl.escapeHtml(ctrl.t('actions.share_link'))}</span></button>`);
            }
            pushSection(shareRows);

            const locationRows = [];
            if (caps.move || caps.copy) {
                locationRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="move">${ctrl.ctxIcon('move')}<span>${ctrl.escapeHtml(moveActionLabel)}</span></button>`);
            }
            if (caps.clone) {
                locationRows.push(`<button type="button" class="liveux-fm-ctx-item" role="menuitem" data-ctx="clone">${ctrl.ctxIcon('duplicate')}<span>${ctrl.escapeHtml(ctrl.t('actions.clone'))}</span></button>`);
            }
            pushSection(locationRows);
        }
    }

    if (!items.some((row, idx) => idx > 0 && (row.includes('data-ctx=') || row.includes('data-ctx-download')))) {
        return;
    }
    const menu = ctrl.contextMenuTarget;
    menu.innerHTML = items.join('');
    openPositionedMenu(ctrl, menu, clientX, clientY);
    ensureContextMenuDelegation(ctrl, menu, {
        mode: 'item',
        viewVolume: ctrl.volumeValue,
        viewProfile: ctrl.profileValue,
        viewPath: ctrl.pathValue,
        elVolume: typeof el?.dataset?.volume === 'string' ? el.dataset.volume : null,
        path,
        name,
        url,
        downloadUrl,
        color,
        icon,
        isFolder,
        isMultiSelected,
        selectedPaths,
        selectedCount,
    });
}
