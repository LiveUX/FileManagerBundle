/**
 * Lazy-loaded Keyboard Shortcuts, Arrow-Key Grid Navigation, and Focus Trap for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/keyboard_module.js')` (pre-warmed on first pointer interaction).
 */

export function navigateSelectionByArrow(ctrl, arrowKey) {
    if (ctrl.trashMode || !Array.isArray(ctrl.renderedPaths) || ctrl.renderedPaths.length === 0) {
        return;
    }
    const paths = ctrl.renderedPaths;
    const currentPath = ctrl.lastSelectedPath || Array.from(ctrl.selectedMap.keys())[0] || null;
    let idx = currentPath ? paths.indexOf(currentPath) : -1;
    const activeViewMode = ctrl.viewMode || ctrl.viewModeValue || 'grid';
    const effectiveArrow = (ctrl.isRtl() && activeViewMode === 'grid')
        ? (arrowKey === 'ArrowLeft' ? 'ArrowRight' : (arrowKey === 'ArrowRight' ? 'ArrowLeft' : arrowKey))
        : arrowKey;

    const needsCardsList = activeViewMode !== 'list'
        && (
            (idx >= 0 && (effectiveArrow === 'ArrowDown' || effectiveArrow === 'ArrowUp'))
            || !ctrl._cardDomByPath
        );
    const cards = needsCardsList
        ? (
            ctrl._cardDomByPath && ctrl._cardDomByPath.size > 0
                ? Array.from(ctrl._cardDomByPath.values(), (entry) => entry.card)
                : (ctrl.hasContentAreaTarget
                    ? Array.from(ctrl.contentAreaTarget.querySelectorAll('[data-fm-file-card], [data-fm-folder-card]'))
                    : [])
        )
        : [];

    if (effectiveArrow === 'Home') {
        idx = 0;
    } else if (effectiveArrow === 'End') {
        idx = paths.length - 1;
    } else if (idx < 0) {
        idx = (effectiveArrow === 'ArrowLeft' || effectiveArrow === 'ArrowUp') ? paths.length - 1 : 0;
    } else if (effectiveArrow === 'ArrowRight') {
        idx = Math.min(paths.length - 1, idx + 1);
    } else if (effectiveArrow === 'ArrowLeft') {
        idx = Math.max(0, idx - 1);
    } else if (effectiveArrow === 'ArrowDown' || effectiveArrow === 'ArrowUp') {
        idx = resolveVerticalArrowIndex(ctrl, cards, paths, idx, arrowKey, activeViewMode);
    }

    const nextPath = paths[idx];
    const nextItem = ctrl._activeItemsByPath?.get?.(nextPath)
        || ctrl.getActiveItemList().find((item) => item.path === nextPath);
    if (!nextItem) {
        return;
    }
    ctrl.selectedMap.clear();
    const itemVolume = typeof nextItem.volume === 'string' ? nextItem.volume : ctrl.volumeValue;
    if (nextItem.kind === 'folder') {
        ctrl.selectedMap.set(nextPath, { kind: 'folder', path: nextPath, name: nextItem.name, volume: itemVolume });
    } else {
        ctrl.selectedMap.set(nextPath, { kind: 'file', path: nextPath, url: nextItem.url || '', name: nextItem.name, volume: itemVolume });
    }
    ctrl.lastSelectedPath = nextPath;
    ctrl.syncSelectionUi();

    if (typeof document !== 'undefined' && document.activeElement && ctrl.element?.contains?.(document.activeElement)) {
        const activeTag = (document.activeElement.tagName || '').toUpperCase();
        if (/^(BUTTON|A|SUMMARY)$/.test(activeTag)) {
            ctrl.restoreRootFocus?.();
        }
    }

    const targetEl = ctrl._cardDomByPath?.get?.(nextPath)?.card
        || cards.find((el) => el.dataset?.path === nextPath)
        || cards[idx]
        || null;
    targetEl?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
}

function measureCardGeometry(el, fallbackPath) {
    const rect = typeof el?.getBoundingClientRect === 'function' ? el.getBoundingClientRect() : null;
    if (!rect || (rect.width === 0 && rect.height === 0 && rect.top === 0 && rect.left === 0)) {
        return null;
    }
    return {
        el,
        path: el.dataset?.path ?? fallbackPath,
        rect,
        centerX: (rect.left + rect.right) / 2,
        centerY: (rect.top + rect.bottom) / 2,
    };
}

/**
 * Resolves ArrowUp/ArrowDown in O(columns) layout reads (~8-24 cards max instead of all 500 cards),
 * preserving CSS `content-visibility: auto` on off-screen rows while remaining accurate across
 * mixed folder-tile and file-card grids and uneven final rows.
 */
function resolveVerticalArrowIndex(ctrl, cards, paths, idx, arrowKey, activeViewMode = ctrl.viewModeValue) {
    if (activeViewMode === 'list' || cards.length <= 1) {
        return arrowKey === 'ArrowDown'
            ? Math.min(paths.length - 1, idx + 1)
            : Math.max(0, idx - 1);
    }

    const curCardIdx = (() => {
        if (cards[idx]?.dataset?.path === paths[idx]) {
            return idx;
        }
        const found = cards.findIndex((el) => el.dataset?.path === paths[idx]);
        return found >= 0 ? found : idx;
    })();
    const curEl = cards[curCardIdx];
    const curGeo = measureCardGeometry(curEl, paths[idx]);

    if (curGeo) {
        const rowTol = Math.max(6, (curGeo.rect.height || 24) * 0.35);
        const dir = arrowKey === 'ArrowDown' ? 1 : -1;
        const containerW = ctrl.hasContentAreaTarget && typeof ctrl.contentAreaTarget?.getBoundingClientRect === 'function'
            ? (ctrl.contentAreaTarget.getBoundingClientRect()?.width || 0)
            : 0;
        const estCols = containerW > 0 && curGeo.rect.width > 0
            ? Math.ceil(containerW / Math.max(40, curGeo.rect.width))
            : 12;
        const maxScan = Math.max(48, estCols * 3);
        let scan = curCardIdx + dir;
        let targetRowAnchor = null;
        const targetRowCards = [];
        let inspected = 0;

        while (scan >= 0 && scan < cards.length && inspected < maxScan) {
            const g = measureCardGeometry(cards[scan], paths[scan]);
            inspected += 1;
            if (!g) {
                scan += dir;
                continue;
            }
            const isPastCurrentRow = dir > 0
                ? g.centerY > curGeo.centerY + rowTol
                : g.centerY < curGeo.centerY - rowTol;
            if (!isPastCurrentRow) {
                scan += dir;
                continue;
            }
            if (!targetRowAnchor) {
                targetRowAnchor = g;
                targetRowCards.push(g);
                scan += dir;
                continue;
            }
            const targetRowTol = Math.max(6, (targetRowAnchor.rect.height || 24) * 0.35);
            if (Math.abs(g.centerY - targetRowAnchor.centerY) <= targetRowTol) {
                targetRowCards.push(g);
                scan += dir;
                continue;
            }
            break;
        }

        if (targetRowCards.length > 0) {
            let best = targetRowCards[0];
            let bestDist = Math.abs(best.centerX - curGeo.centerX);
            for (let r = 1; r < targetRowCards.length; r += 1) {
                const dist = Math.abs(targetRowCards[r].centerX - curGeo.centerX);
                if (dist < bestDist) {
                    best = targetRowCards[r];
                    bestDist = dist;
                }
            }
            const nextIdx = paths.indexOf(best.path);
            if (nextIdx >= 0) {
                return nextIdx;
            }
        }
        return idx;
    }

    // Offset fallback (e.g., jsdom / mocked DOM without getBoundingClientRect) — measure first row only
    let step = 1;
    const container = curEl?.parentElement;
    const siblings = container ? Array.from(container.children) : [];
    if (siblings.length > 1 && typeof siblings[0]?.offsetTop === 'number') {
        const firstTop = siblings[0].offsetTop;
        let firstRowCount = 0;
        let foundSecondRow = false;
        for (let i = 0; i < siblings.length && i < 32; i += 1) {
            if (siblings[i].offsetTop === firstTop) {
                firstRowCount += 1;
            } else {
                foundSecondRow = true;
                break;
            }
        }
        if (foundSecondRow && firstRowCount > 1) {
            step = firstRowCount;
        }
    }

    return arrowKey === 'ArrowDown'
        ? Math.min(paths.length - 1, idx + step)
        : Math.max(0, idx - step);
}

function trapFocusInOverlay(event, container) {
    if (!container || typeof container.querySelectorAll !== 'function' || typeof document === 'undefined') {
        return false;
    }
    const selector = 'button:not(:disabled):not([hidden]):not(.liveux-fm-hidden), a[href]:not([hidden]):not(.liveux-fm-hidden), input:not([type="hidden"]):not(:disabled):not([hidden]):not(.liveux-fm-hidden), select:not(:disabled):not([hidden]):not(.liveux-fm-hidden), textarea:not(:disabled):not([hidden]):not(.liveux-fm-hidden), summary:not([hidden]):not(.liveux-fm-hidden), [contenteditable]:not([contenteditable="false"]):not([hidden]):not(.liveux-fm-hidden), video[controls]:not([hidden]):not(.liveux-fm-hidden), audio[controls]:not([hidden]):not(.liveux-fm-hidden), iframe:not([hidden]):not(.liveux-fm-hidden), [tabindex]:not([tabindex="-1"]):not(:disabled):not([hidden]):not(.liveux-fm-hidden)';
    const focusables = Array.from(container.querySelectorAll(selector)).filter((el) => {
        if (el.hidden || el.disabled || el.getAttribute?.('tabindex') === '-1' || el.closest?.('[hidden], .liveux-fm-hidden, [inert], [aria-hidden="true"], fieldset[disabled]')) {
            return false;
        }
        return true;
    });
    if (focusables.length === 0) {
        return false;
    }
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    const active = document.activeElement;
    if (event.shiftKey) {
        if (!container.contains?.(active) || active === first) {
            event.preventDefault();
            last.focus?.({ preventScroll: true });
            return true;
        }
    } else if (!container.contains?.(active) || active === last) {
        event.preventDefault();
        first.focus?.({ preventScroll: true });
        return true;
    }
    return false;
}

export function handleKeydown(ctrl, event, prePrevented = false) {
    if ((!prePrevented && event.defaultPrevented) || event.isComposing || event.keyCode === 229) {
        return;
    }
    if (event.key === 'Tab') {
        if (ctrl.isModalOpen() && ctrl.hasModalBackdropTarget) {
            const modalContainer = ctrl.modalBackdropTarget.querySelector?.('.liveux-fm-modal-card') || ctrl.modalBackdropTarget;
            trapFocusInOverlay(event, modalContainer);
            return;
        }
        if (ctrl.isLightboxOpen() && ctrl.hasLightboxTarget) {
            trapFocusInOverlay(event, ctrl.lightboxTarget);
            return;
        }
        if (ctrl.isContextMenuOpen()) {
            ctrl.hideContextMenu(true);
            return;
        }
    }
    if (event.key === 'Escape') {
        const hadCtxMenu = ctrl.isContextMenuOpen();
        const hadSettings = ctrl.isSettingsPopoverOpen();
        const hadModal = ctrl.isModalOpen();
        const hadLightbox = ctrl.isLightboxOpen();
        const hadMobileSidebar = ctrl.isMobileSidebarOpen();
        if (hadCtxMenu || hadSettings || hadModal || hadLightbox || hadMobileSidebar) {
            event.preventDefault();
            if (hadCtxMenu) {
                ctrl.hideContextMenu(true);
            } else if (hadSettings) {
                ctrl.closeSettingsPopover(true);
            } else if (hadModal) {
                ctrl.closeModal();
            } else if (hadLightbox) {
                ctrl.closeLightbox();
            } else if (hadMobileSidebar) {
                ctrl.closeMobileSidebar();
            }
            return;
        }
        if (!ctrl.keyboardShortcutsValue) {
            return;
        }
        if (ctrl.selectedMap.size > 0) {
            event.preventDefault();
            ctrl.clearSelection();
            return;
        }
        if (ctrl.clipboard && ctrl.clipboard.paths.length > 0) {
            event.preventDefault();
            ctrl.clearClipboard();
            return;
        }
        if (ctrl.isFullscreen && !ctrl.element.closest('dialog')) {
            event.preventDefault();
            ctrl.toggleFullscreen();
        }
        return;
    }

    if (ctrl.isContextMenuOpen() && ctrl.hasContextMenuTarget) {
        const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
        if ((event.key === ' ' || event.key === 'Spacebar') && activeEl?.tagName?.toUpperCase?.() === 'A' && activeEl.getAttribute?.('role') === 'menuitem') {
            event.preventDefault();
            activeEl.click?.();
            return;
        }
        if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
            const subWrap = activeEl?.closest?.('.liveux-fm-ctx-sub');
            const subTrigger = subWrap?.querySelector?.(':scope > .liveux-fm-ctx-item, :scope > button[aria-haspopup="menu"]');
            if (subWrap && subTrigger && activeEl === subTrigger) {
                event.preventDefault();
                ctrl.contextMenuTarget.querySelectorAll('.liveux-fm-ctx-sub.is-open').forEach((other) => {
                    if (other !== subWrap) {
                        other.classList.remove('is-open');
                        other.querySelector(':scope > [aria-expanded]')?.setAttribute('aria-expanded', 'false');
                    }
                });
                subWrap.classList.add('is-open');
                subTrigger.setAttribute('aria-expanded', 'true');
                const firstSubItem = subWrap.querySelector('.liveux-fm-ctx-submenu button:not([disabled]), .liveux-fm-ctx-submenu a[href]');
                firstSubItem?.focus?.();
                return;
            }
        }
        const isRtl = Boolean(ctrl.isRtl?.());
        const openSubKey = isRtl ? 'ArrowLeft' : 'ArrowRight';
        const closeSubKey = isRtl ? 'ArrowRight' : 'ArrowLeft';
        if (event.key === openSubKey || event.key === closeSubKey) {
            const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
            if (event.key === openSubKey) {
                const subWrap = activeEl?.closest?.('.liveux-fm-ctx-sub');
                const trigger = subWrap?.querySelector?.(':scope > .liveux-fm-ctx-item, :scope > button[aria-haspopup="menu"]');
                if (subWrap && trigger && activeEl === trigger) {
                    event.preventDefault();
                    ctrl.contextMenuTarget.querySelectorAll('.liveux-fm-ctx-sub.is-open').forEach((other) => {
                        if (other !== subWrap) {
                            other.classList.remove('is-open');
                            other.querySelector(':scope > [aria-expanded]')?.setAttribute('aria-expanded', 'false');
                        }
                    });
                    subWrap.classList.add('is-open');
                    trigger.setAttribute('aria-expanded', 'true');
                    const firstSubItem = subWrap.querySelector('.liveux-fm-ctx-submenu button:not([disabled]), .liveux-fm-ctx-submenu a[href]');
                    firstSubItem?.focus?.();
                    return;
                }
            } else {
                const subMenu = activeEl?.closest?.('.liveux-fm-ctx-submenu');
                const subWrap = subMenu?.parentElement;
                if (subWrap?.classList?.contains('liveux-fm-ctx-sub')) {
                    event.preventDefault();
                    subWrap.classList.remove('is-open');
                    const trigger = subWrap.querySelector(':scope > .liveux-fm-ctx-item, :scope > button[aria-haspopup="menu"]');
                    trigger?.setAttribute?.('aria-expanded', 'false');
                    trigger?.focus?.();
                    return;
                }
            }
        }
        const activeSubmenu = document.activeElement?.closest?.('.liveux-fm-ctx-submenu');
        const inOpenSubmenu = Boolean(activeSubmenu && activeSubmenu.parentElement?.classList?.contains('is-open'));
        const menuItems = inOpenSubmenu
            ? Array.from(activeSubmenu.querySelectorAll('button:not([disabled]), a[href]'))
            : Array.from(ctrl.contextMenuTarget.querySelectorAll('button:not([disabled]), a[href]'))
                .filter((el) => {
                    const sub = el.closest?.('.liveux-fm-ctx-submenu');
                    return !sub || Boolean(sub.parentElement?.classList?.contains('is-open'));
                });
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            if (menuItems.length > 0) {
                const curIdx = menuItems.indexOf(document.activeElement);
                let nextIdx = 0;
                if (event.key === 'Home') {
                    nextIdx = 0;
                } else if (event.key === 'End') {
                    nextIdx = menuItems.length - 1;
                } else if (event.key === 'ArrowDown') {
                    nextIdx = curIdx >= 0 ? (curIdx + 1) % menuItems.length : 0;
                } else {
                    nextIdx = curIdx >= 0 ? (curIdx - 1 + menuItems.length) % menuItems.length : menuItems.length - 1;
                }
                menuItems[nextIdx]?.focus?.();
            }
            return;
        }
        // Never let background file-grid shortcuts (Delete, Enter, arrows, letters) fire while context menu is open.
        return;
    }

    if (!ctrl.keyboardShortcutsValue) {
        return;
    }

    if (ctrl.isLightboxOpen()) {
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
        const activeTag = activeEl?.tagName ? activeEl.tagName.toUpperCase() : '';
        if (/^(INPUT|TEXTAREA|SELECT)$/.test(activeTag) || Boolean(activeEl?.isContentEditable)) {
            return;
        }
        const onMedia = activeTag === 'VIDEO' || activeTag === 'AUDIO';
        const canNav = !onMedia && (!Array.isArray(ctrl.lightboxItems) || ctrl.lightboxItems.length > 1);
        const canZoom = !onMedia && (!ctrl.hasLightboxStageTarget || Boolean(ctrl.lightboxStageTarget?.querySelector?.('.liveux-fm-lightbox-img')));
        if (canNav && event.key === 'ArrowLeft') {
            event.preventDefault();
            if (ctrl.isRtl()) {
                ctrl.lightboxNext();
            } else {
                ctrl.lightboxPrev();
            }
        } else if (canNav && event.key === 'ArrowRight') {
            event.preventDefault();
            if (ctrl.isRtl()) {
                ctrl.lightboxPrev();
            } else {
                ctrl.lightboxNext();
            }
        } else if (canZoom && (event.key === '+' || event.key === '=' || event.code === 'Equal' || event.code === 'NumpadAdd')) {
            event.preventDefault();
            ctrl.lightboxZoomIn();
        } else if (canZoom && (event.key === '-' || event.code === 'Minus' || event.code === 'NumpadSubtract')) {
            event.preventDefault();
            ctrl.lightboxZoomOut();
        } else if (canZoom && (event.key === '0' || event.code === 'Digit0' || event.code === 'Numpad0')) {
            event.preventDefault();
            ctrl.lightboxZoomReset();
        }
        return;
    }

    if (ctrl.isModalOpen() || ctrl.isSettingsPopoverOpen?.() || ctrl.isMobileSidebarOpen?.()) {
        return;
    }

    if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
        // Let native buttons/links/summary/treeitems/menuitems handle Enter/Space themselves.
        if (event.target?.closest?.('button, a, summary, [role="button"], [role="treeitem"], [role="menuitem"]')) {
            return;
        }
    }

    const activeEl = document.activeElement;
    const tag = (activeEl?.tagName || '').toUpperCase();
    const isEditable = ['INPUT', 'TEXTAREA', 'SELECT'].includes(tag) || Boolean(activeEl?.isContentEditable);
    if (event.getModifierState?.('AltGraph') || (event.ctrlKey && event.altKey)) {
        return;
    }
    const mod = event.ctrlKey || event.metaKey;
    const rawKey = String(event.key || '');
    const codeMatch = /^Key([A-Z])$/.exec(String(event.code || ''));
    const keyLower = (rawKey === 'ı' || rawKey === 'İ')
        ? 'i'
        : (/^[a-z]$/i.test(rawKey)
            ? rawKey.toLowerCase()
            : (codeMatch ? codeMatch[1].toLowerCase() : rawKey.toLowerCase()));
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};

    if (mod && !event.shiftKey && keyLower === 'f') {
        if (caps.showSearch !== false && ctrl.hasSearchInputTarget) {
            event.preventDefault();
            ctrl.searchInputTarget.focus();
            ctrl.searchInputTarget.select?.();
        }
        return;
    }
    if (isEditable) {
        return;
    }
    if (mod && !event.shiftKey && keyLower === 'a' && !ctrl.trashMode) {
        event.preventDefault();
        ctrl.selectAllVisible();
        return;
    }
    if (mod && !event.shiftKey && keyLower === 'c' && caps.copy && !ctrl.trashMode && ctrl.selectedMap.size > 0 && !String(window.getSelection?.() || '')) {
        event.preventDefault();
        ctrl.copyToClipboard('copy');
        return;
    }
    if (mod && !event.shiftKey && keyLower === 'x' && caps.move && !ctrl.trashMode && ctrl.selectedMap.size > 0 && !String(window.getSelection?.() || '')) {
        event.preventDefault();
        ctrl.copyToClipboard('move');
        return;
    }

    if (event.altKey && event.key === 'ArrowLeft') {
        event.preventDefault();
        if (ctrl.isRtl()) {
            ctrl.goForward();
        } else {
            ctrl.goBack();
        }
        return;
    }
    if (event.altKey && event.key === 'ArrowRight') {
        event.preventDefault();
        if (ctrl.isRtl()) {
            ctrl.goBack();
        } else {
            ctrl.goForward();
        }
        return;
    }
    if (event.altKey && event.key === 'ArrowUp') {
        event.preventDefault();
        ctrl.goUp();
        return;
    }
    if (mod || event.altKey) {
        return;
    }

    if (event.key === '?' || event.key === '؟') {
        event.preventDefault();
        ctrl.openShortcutsModal();
    } else if (event.key === '/' && caps.showSearch !== false && ctrl.hasSearchInputTarget) {
        event.preventDefault();
        ctrl.searchInputTarget.focus();
        ctrl.searchInputTarget.select?.();
    } else if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
        // Tree rows own their own arrow navigation (WAI-ARIA tree pattern); never move grid selection from there.
        if (event.target?.closest?.('[role="tree"]')) {
            return;
        }
        event.preventDefault();
        navigateSelectionByArrow(ctrl, event.key);
    } else if (keyLower === 'n' && caps.createFolder && !ctrl.trashMode) {
        event.preventDefault();
        ctrl.openNewFolderModal(ctrl.pathValue);
    } else if (keyLower === 'u' && caps.upload && !ctrl.trashMode) {
        event.preventDefault();
        ctrl.openUploadModal(ctrl.pathValue);
    } else if (keyLower === 'r' && caps.showRefreshButton !== false) {
        event.preventDefault();
        ctrl.refreshCurrent();
    } else if (keyLower === 'v' && caps.showViewToggle !== false && !ctrl.trashMode) {
        event.preventDefault();
        // Delegate so aria-pressed/is-active stay in sync with the toolbar buttons.
        ctrl.setViewMode({ currentTarget: { dataset: { view: ctrl.viewModeValue === 'list' ? 'grid' : 'list' } } });
    } else if (keyLower === 'b' && caps.showFolderTree !== false) {
        event.preventDefault();
        ctrl.toggleSidebar();
    } else if (keyLower === 't' && caps.trashEnabled) {
        event.preventDefault();
        ctrl.toggleTrash();
    } else if (keyLower === 'f' && caps.showFullscreenButton !== false) {
        event.preventDefault();
        ctrl.toggleFullscreen();
    } else if (keyLower === 'm' && ctrl.selectedMap.size > 0 && (caps.move || caps.copy) && !ctrl.trashMode) {
        event.preventDefault();
        if (ctrl.selectedMap.size === 1) {
            const first = Array.from(ctrl.selectedMap.values())[0];
            if (first?.path) {
                ctrl.openMoveModal(first.path, first.name, first.kind === 'folder', typeof first.volume === 'string' ? first.volume : ctrl.volumeValue);
            }
        } else {
            ctrl.bulkMove();
        }
    } else if (keyLower === 'd' && ctrl.selectedMap.size === 1 && caps.clone && !ctrl.trashMode) {
        const item = ctrl.getSingleSelectedItem();
        if (item && item.kind !== 'folder') {
            event.preventDefault();
            ctrl.openCloneModal(item.path, item.name, typeof item.volume === 'string' ? item.volume : ctrl.volumeValue);
        }
    } else if (keyLower === 'i' && ctrl.selectedMap.size === 1 && caps.editMetadata && !ctrl.trashMode) {
        const item = ctrl.getSingleSelectedItem();
        if (item && item.kind === 'folder') {
            event.preventDefault();
            ctrl.openFolderColorModal(item.path, item.name, item.color || '', item.icon || '', typeof item.volume === 'string' ? item.volume : ctrl.volumeValue);
        } else if (item) {
            event.preventDefault();
            ctrl.openFileMetadataModal(item);
        }
    } else if (keyLower === 'e' && ctrl.selectedMap.size === 1 && caps.editImage && (ctrl._getApiUrl?.('imageEditUrlValue') ?? ctrl.imageEditUrlValue) && !ctrl.trashMode) {
        const item = ctrl.getSingleSelectedItem();
        if (item && item.kind !== 'folder' && item.isImage && ctrl.isEditableRasterExtension(item.extension)) {
            event.preventDefault();
            ctrl.openImageEditorModal(item.path, item.name, item.url, item.downloadUrl, typeof item.volume === 'string' ? item.volume : ctrl.volumeValue);
        }
    } else if (keyLower === 'l' && ctrl.selectedMap.size === 1 && caps.download !== false && !ctrl.trashMode) {
        const item = ctrl.getSingleSelectedItem();
        if (item && item.kind !== 'folder' && item.url && ctrl.isSafeUrl(item.url)) {
            event.preventDefault();
            ctrl.copyTextToClipboard(item.url).then((copied) => {
                if (copied && !ctrl.isDisconnected) {
                    ctrl.showStatus(ctrl.t('actions.copied'), 'success');
                }
            }).catch(() => {});
        }
    } else if (keyLower === 's' && ctrl.selectedMap.size === 1 && caps.share && !ctrl.trashMode) {
        const item = ctrl.getSingleSelectedItem();
        if (item && item.kind !== 'folder') {
            event.preventDefault();
            ctrl.openShareLinkModal(item);
        }
    } else if (event.key === 'Backspace' && ctrl.canGoUp()) {
        event.preventDefault();
        ctrl.goUp();
    } else if (event.key === 'F2' && ctrl.selectedMap.size === 1 && caps.rename && !ctrl.trashMode) {
        const first = Array.from(ctrl.selectedMap.values())[0];
        if (first?.path) {
            event.preventDefault();
            ctrl.openRenameModal(first.path, first.name, typeof first.volume === 'string' ? first.volume : ctrl.volumeValue);
        }
    } else if (event.key === 'Enter' && ctrl.selectedMap.size > 0 && !ctrl.trashMode) {
        if (ctrl.selectedMap.size === 1) {
            const first = Array.from(ctrl.selectedMap.values())[0];
            if (first?.kind === 'folder') {
                event.preventDefault();
                ctrl.navigateTo(first.path, typeof first.volume === 'string' ? first.volume : ctrl.volumeValue);
                return;
            }
            if (!ctrl.element.closest('dialog') && first?.path) {
                event.preventDefault();
                ctrl.openPreview(first.path);
                return;
            }
        }
        if (ctrl.element.closest('dialog')) {
            event.preventDefault();
            ctrl.confirmSelection();
        }
    } else if (event.key === 'Delete' && ctrl.selectedMap.size > 0 && caps.delete && !ctrl.trashMode) {
        event.preventDefault();
        ctrl.bulkDelete();
    } else if ((event.key === ' ' || event.key === 'Spacebar') && ctrl.selectedMap.size === 1 && !ctrl.trashMode) {
        const first = Array.from(ctrl.selectedMap.values())[0];
        if (first?.path && first.kind !== 'folder') {
            event.preventDefault();
            ctrl.openPreview(first.path);
        }
    }
}
