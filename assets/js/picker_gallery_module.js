/**
 * Lazy-loaded Gallery Mode (multiple file picker rendering & drag/keyboard reorder)
 * for LiveUX FileManagerBundle. Loaded on demand ONLY when `multiple === true`
 * so single-file pickers pay zero parse/download cost for gallery & drag-reorder code.
 */

import { resolveBcp47Locale as canonicalBcp47Locale } from './url_guard_module.js';

const sharedNumberFormatters = new Map();

function getNumberFormatter(rawLoc) {
    if (sharedNumberFormatters.has(rawLoc)) {
        return sharedNumberFormatters.get(rawLoc);
    }
    if (sharedNumberFormatters.size >= 32) {
        sharedNumberFormatters.clear();
    }
    let fmt = null;
    try {
        fmt = new Intl.NumberFormat(rawLoc);
    } catch (_) {
        fmt = null;
    }
    sharedNumberFormatters.set(rawLoc, fmt);
    return fmt;
}

export function formatCount(ctrl, num) {
    const n = Number(num) || 0;
    const fallbackLang = ctrl.localeValue
        || ctrl.element?.getAttribute?.('lang')
        || (typeof document !== 'undefined' ? (document.documentElement?.lang || '') : '');
    const rawLoc = canonicalBcp47Locale(fallbackLang);
    if (!rawLoc || typeof Intl === 'undefined' || typeof Intl.NumberFormat !== 'function') {
        return String(n);
    }
    const fmt = getNumberFormatter(rawLoc);
    return fmt ? fmt.format(n) : String(n);
}

function isPickerRtl(ctrl) {
    let cur = ctrl.element;
    while (cur && typeof cur.getAttribute === 'function') {
        const d = String(cur.getAttribute('dir') || cur.dir || '').trim().toLowerCase();
        if (d === 'rtl') {
            return true;
        }
        if (d === 'ltr') {
            return false;
        }
        cur = cur.parentElement;
    }
    const docDir = (typeof document !== 'undefined' ? (document.documentElement?.getAttribute?.('dir') || document.documentElement?.dir || '') : '').trim().toLowerCase();
    return docDir === 'rtl';
}

export function renderGallery(ctrl, preDisabled = null) {
    if (!ctrl.hasGalleryGridTarget) {
        return;
    }
    ctrl._dragFromIndex = null;
    const grid = ctrl.galleryGridTarget;
    const items = ctrl.readGalleryValues();
    const variant = ctrl.variantValue;
    const disabled = preDisabled !== null ? Boolean(preDisabled) : ctrl.isDisabled();
    const canAddMore = !disabled && (ctrl.maxFilesValue <= 0 || items.length < ctrl.maxFilesValue);

    if (ctrl.hasCountLabelTarget) {
        ctrl.countLabelTarget.textContent = formatCount(ctrl, items.length);
    }
    if (ctrl.hasDropzoneTarget) {
        const dz = ctrl.dropzoneTarget;
        dz.classList.toggle('liveux-fm-hidden', !disabled && !canAddMore);
        dz.setAttribute('aria-disabled', disabled ? 'true' : 'false');
        dz.setAttribute('tabindex', disabled ? '-1' : '0');
    }

    const isRtl = isPickerRtl(ctrl);
    const prevGlyph = isRtl ? '▶' : '◀';
    const nextGlyph = isRtl ? '◀' : '▶';
    const prevLabel = ctrl.escapeAttr(ctrl.movePrevLabelValue || 'Previous');
    const nextLabel = ctrl.escapeAttr(ctrl.moveNextLabelValue || 'Next');
    const buildReorderControls = (idx) => {
        if (disabled || items.length <= 1) {
            return '';
        }
        const prevDis = idx <= 0 ? ' disabled' : '';
        const nextDis = idx >= items.length - 1 ? ' disabled' : '';
        return `<span class="liveux-fm-picker-reorder-bar">
                <button type="button" class="liveux-fm-picker-reorder-btn" data-index="${idx}" data-delta="-1" data-picker-action="move" title="${prevLabel}" aria-label="${prevLabel}"${prevDis}>${prevGlyph}</button>
                <button type="button" class="liveux-fm-picker-reorder-btn" data-index="${idx}" data-delta="1" data-picker-action="move" title="${nextLabel}" aria-label="${nextLabel}"${nextDis}>${nextGlyph}</button>
            </span>`;
    };

    const canDrag = !disabled && items.length > 1;
    const safeRemoveLabel = ctrl.escapeAttr(ctrl.removeLabelValue);
    const safeBtnLabelAttr = ctrl.escapeAttr(ctrl.buttonLabelValue);
    const safeBtnLabelHtml = ctrl.escapeHtml(ctrl.buttonLabelValue);

    if (variant === 'input') {
        const chips = items.map((val, idx) => {
            const filename = ctrl.extractFilename(val);
            const removeBtn = disabled
                ? ''
                : `<button type="button" data-index="${idx}" data-picker-action="remove" title="${safeRemoveLabel}" aria-label="${safeRemoveLabel}">✕</button>`;
            return `<span class="liveux-fm-picker-chip" role="group" tabindex="${disabled ? '-1' : '0'}" draggable="${canDrag ? 'true' : 'false'}" data-reorder-index="${idx}" title="${ctrl.escapeAttr(val)}" aria-label="${ctrl.escapeAttr(filename)}">
                    ${buildReorderControls(idx)}
                    <span class="liveux-fm-truncate" dir="auto">${ctrl.escapeHtml(filename)}</span>
                    ${removeBtn}
                </span>`;
        }).join('');
        const addChip = canAddMore
            ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-primary liveux-fm-btn-xs" data-picker-action="open">+ ${safeBtnLabelHtml}</button>`
            : '';
        grid.innerHTML = chips + addChip;
        bindGalleryReorder(ctrl, canDrag);
        return;
    }

    if (variant === 'avatar') {
        const avatars = items.map((val, idx) => {
            const filename = ctrl.extractFilename(val);
            const imgSrc = (ctrl.previewValue !== false && ctrl.isImageValue(val, filename)) ? ctrl.previewSrc(val) : '';
            const media = imgSrc !== ''
                ? `<img src="${ctrl.escapeAttr(imgSrc)}" alt="${ctrl.escapeAttr(filename)}" loading="lazy" decoding="async" draggable="false">`
                : `<span class="liveux-fm-badge is-neutral liveux-fm-mono">${ctrl.escapeHtml(ctrl.extractExtensionFromName(filename))}</span>`;
            const removeBtn = disabled
                ? ''
                : `<button type="button" class="liveux-fm-picker-remove liveux-fm-picker-remove-round" data-index="${idx}" data-picker-action="remove" title="${safeRemoveLabel}" aria-label="${safeRemoveLabel}">✕</button>`;
            return `<div class="liveux-fm-picker-avatar-chip" role="group" tabindex="${disabled ? '-1' : '0'}" draggable="${canDrag ? 'true' : 'false'}" data-reorder-index="${idx}" title="${ctrl.escapeAttr(filename)}" aria-label="${ctrl.escapeAttr(filename)}">
                    <div class="liveux-fm-picker-avatar">${media}</div>
                    ${buildReorderControls(idx)}
                    ${removeBtn}
                </div>`;
        }).join('');
        const addCircle = canAddMore
            ? `<button type="button" class="liveux-fm-picker-avatar-add" title="${safeBtnLabelAttr}" aria-label="${safeBtnLabelAttr}" data-picker-action="open">+</button>`
            : '';
        grid.innerHTML = avatars + addCircle;
        bindGalleryReorder(ctrl, canDrag);
        return;
    }

    const cards = items.map((val, idx) => {
        const filename = ctrl.extractFilename(val);
        const imgSrc = (ctrl.previewValue !== false && ctrl.isImageValue(val, filename)) ? ctrl.previewSrc(val) : '';
        const media = imgSrc !== ''
            ? `<img src="${ctrl.escapeAttr(imgSrc)}" alt="${ctrl.escapeAttr(filename)}" loading="lazy" decoding="async" draggable="false" class="liveux-fm-picker-preview-img is-cover">`
            : `<span class="liveux-fm-badge is-neutral liveux-fm-mono">${ctrl.escapeHtml(ctrl.extractExtensionFromName(filename))}</span>`;
        const removeBtn = disabled
            ? ''
            : `<button type="button"
                        class="liveux-fm-picker-remove"
                        title="${safeRemoveLabel}"
                        aria-label="${safeRemoveLabel}"
                        data-index="${idx}"
                        data-picker-action="remove">✕</button>`;

        return `<div class="liveux-fm-picker-card" role="group" tabindex="${disabled ? '-1' : '0'}" draggable="${canDrag ? 'true' : 'false'}" data-reorder-index="${idx}" aria-label="${ctrl.escapeAttr(filename)}">
                ${buildReorderControls(idx)}
                ${removeBtn}
                <div class="liveux-fm-stage is-checker">${media}</div>
                <div class="liveux-fm-truncate liveux-fm-picker-card-name" dir="auto" title="${ctrl.escapeAttr(filename)}">${ctrl.escapeHtml(filename)}</div>
            </div>`;
    }).join('');

    const addBtn = (canAddMore && variant !== 'dropzone')
        ? `<button type="button"
                       class="liveux-fm-picker-add"
                       data-picker-action="open">
                   <span class="liveux-fm-picker-add-plus">+</span>
                   <span>${safeBtnLabelHtml}</span>
               </button>`
        : '';

    grid.innerHTML = cards + addBtn;
    bindGalleryReorder(ctrl, canDrag);
}

export function moveGalleryItem(ctrl, event) {
    if (ctrl.isDisabled()) {
        return;
    }
    event?.preventDefault?.();
    event?.stopPropagation?.();
    const btn = event?.currentTarget;
    const fromIndex = parseInt(btn?.dataset?.index ?? '', 10);
    const delta = parseInt(btn?.dataset?.delta ?? '', 10);
    if (Number.isNaN(fromIndex) || Number.isNaN(delta) || delta === 0) {
        return;
    }
    reorderGalleryItem(ctrl, fromIndex, fromIndex + delta, true);
}

export function reorderGalleryItem(ctrl, fromIndex, toIndex, restoreFocus = false) {
    if (ctrl.isDisabled() || Number.isNaN(fromIndex) || Number.isNaN(toIndex) || fromIndex === toIndex) {
        return;
    }
    const list = ctrl.readGalleryValues();
    if (fromIndex < 0 || fromIndex >= list.length || toIndex < 0 || toIndex >= list.length) {
        return;
    }
    const [moved] = list.splice(fromIndex, 1);
    list.splice(toIndex, 0, moved);
    ctrl.writeGalleryValues(list);

    if (tryMoveGalleryDomInPlace(ctrl, fromIndex, toIndex, list.length)) {
        if (restoreFocus && ctrl.hasGalleryGridTarget) {
            const target = ctrl.galleryGridTarget.querySelector?.(`[data-reorder-index="${toIndex}"]`);
            target?.focus?.({ preventScroll: true });
        }
        return;
    }

    ctrl.syncView();
    if (restoreFocus && ctrl.hasGalleryGridTarget) {
        const target = ctrl.galleryGridTarget.querySelector?.(`[data-reorder-index="${toIndex}"]`);
        target?.focus?.({ preventScroll: true });
    }
}

export function tryMoveGalleryDomInPlace(ctrl, fromIndex, toIndex, totalCount) {
    if (!ctrl.hasGalleryGridTarget || typeof ctrl.galleryGridTarget.querySelectorAll !== 'function' || typeof ctrl.galleryGridTarget.insertBefore !== 'function') {
        return false;
    }
    const grid = ctrl.galleryGridTarget;
    const nodes = Array.from(grid.querySelectorAll('[data-reorder-index]'));
    if (nodes.length !== totalCount || fromIndex < 0 || toIndex < 0 || fromIndex >= nodes.length || toIndex >= nodes.length) {
        return false;
    }
    const movedEl = nodes[fromIndex];
    const refEl = fromIndex < toIndex ? nodes[toIndex].nextSibling : nodes[toIndex];
    ctrl.isRendering = true;
    try {
        if (movedEl.style) {
            movedEl.style.opacity = '';
        }
        grid.insertBefore(movedEl, refEl);
        const [movedNode] = nodes.splice(fromIndex, 1);
        nodes.splice(toIndex, 0, movedNode);
        nodes.forEach((node, idx) => {
            node.dataset.reorderIndex = String(idx);
            node.querySelectorAll?.('[data-index]').forEach((btn) => {
                btn.dataset.index = String(idx);
                if (btn.dataset.delta === '-1') {
                    btn.disabled = idx <= 0;
                } else if (btn.dataset.delta === '1') {
                    btn.disabled = idx >= totalCount - 1;
                }
            });
        });
        const sig = ctrl.computeViewSignature?.();
        if (typeof sig === 'string') {
            ctrl.lastSyncedSignature = sig;
            grid.dataset.fmSynced = sig;
        }
        if (ctrl.mutationObserver && typeof ctrl.mutationObserver.takeRecords === 'function') {
            ctrl.mutationObserver.takeRecords();
        }
    } finally {
        ctrl.isRendering = false;
    }
    return true;
}

export function removeGalleryDomInPlace(ctrl, removedIndex, remainingCount = null) {
    if (!ctrl.hasGalleryGridTarget || typeof ctrl.galleryGridTarget.querySelectorAll !== 'function') {
        return false;
    }
    const grid = ctrl.galleryGridTarget;
    const nodes = Array.from(grid.querySelectorAll('[data-reorder-index]'));
    const expectedNext = remainingCount !== null ? remainingCount : Math.max(0, nodes.length - 1);
    if (expectedNext <= 0 || nodes.length !== expectedNext + 1 || removedIndex < 0 || removedIndex >= nodes.length) {
        return false;
    }
    // If removing an item unlocks the add button after hitting maxFiles, fall back to full syncView to render it.
    if (ctrl.maxFilesValue > 0 && expectedNext === ctrl.maxFilesValue - 1 && ctrl.variantValue !== 'dropzone') {
        return false;
    }
    const targetEl = nodes[removedIndex];
    if (!targetEl || typeof targetEl.remove !== 'function') {
        return false;
    }
    const disabled = ctrl.isDisabled();
    const canDrag = !disabled && expectedNext > 1;
    ctrl.isRendering = true;
    ctrl._dragFromIndex = null;
    try {
        targetEl.remove();
        nodes.splice(removedIndex, 1);
        nodes.forEach((node, idx) => {
            node.dataset.reorderIndex = String(idx);
            if (typeof node.setAttribute === 'function') {
                node.setAttribute('draggable', canDrag ? 'true' : 'false');
            }
            if (!canDrag) {
                node.querySelector?.('.liveux-fm-picker-reorder-bar')?.remove?.();
            }
            node.querySelectorAll?.('[data-index]').forEach((btn) => {
                btn.dataset.index = String(idx);
                if (btn.dataset.delta === '-1') {
                    btn.disabled = idx <= 0;
                } else if (btn.dataset.delta === '1') {
                    btn.disabled = idx >= expectedNext - 1;
                }
            });
        });
        if (ctrl.hasCountLabelTarget) {
            ctrl.countLabelTarget.textContent = formatCount(ctrl, expectedNext);
        }
        if (ctrl.hasDropzoneTarget) {
            const dz = ctrl.dropzoneTarget;
            const canAddMore = !disabled && (ctrl.maxFilesValue <= 0 || expectedNext < ctrl.maxFilesValue);
            dz.classList?.toggle?.('liveux-fm-hidden', !disabled && !canAddMore);
            dz.setAttribute?.('aria-disabled', disabled ? 'true' : 'false');
            dz.setAttribute?.('tabindex', disabled ? '-1' : '0');
        }
        bindGalleryReorder(ctrl, canDrag);
        const sig = ctrl.computeViewSignature?.(disabled);
        if (typeof sig === 'string') {
            ctrl.lastSyncedSignature = sig;
            if (grid.dataset) {
                grid.dataset.fmSynced = sig;
            }
        }
        if (ctrl.mutationObserver && typeof ctrl.mutationObserver.takeRecords === 'function') {
            ctrl.mutationObserver.takeRecords();
        }
    } finally {
        ctrl.isRendering = false;
    }
    return true;
}

export function detachGalleryReorder(ctrl) {
    const el = ctrl._reorderGridEl;
    const handlers = ctrl._reorderHandlers;
    if (el && handlers && typeof el.removeEventListener === 'function') {
        el.removeEventListener('click', handlers.click);
        el.removeEventListener('keydown', handlers.keydown);
        if (ctrl._reorderDragBound) {
            el.removeEventListener('dragstart', handlers.dragstart);
            el.removeEventListener('dragover', handlers.dragover);
            el.removeEventListener('dragleave', handlers.dragleave);
            el.removeEventListener('drop', handlers.drop);
            el.removeEventListener('dragend', handlers.dragend);
        }
    }
    ctrl._reorderGridEl = null;
    ctrl._reorderHandlers = null;
    ctrl._reorderDragBound = false;
    ctrl._dragFromIndex = null;
}

export function bindGalleryReorder(ctrl, enableDrag = true) {
    if (!ctrl.hasGalleryGridTarget) {
        return;
    }
    const grid = ctrl.galleryGridTarget;
    if (ctrl._reorderGridEl === grid) {
        if (enableDrag && !ctrl._reorderDragBound && ctrl._reorderHandlers && typeof grid.addEventListener === 'function') {
            grid.addEventListener('dragstart', ctrl._reorderHandlers.dragstart);
            grid.addEventListener('dragover', ctrl._reorderHandlers.dragover);
            grid.addEventListener('dragleave', ctrl._reorderHandlers.dragleave);
            grid.addEventListener('drop', ctrl._reorderHandlers.drop);
            grid.addEventListener('dragend', ctrl._reorderHandlers.dragend);
            ctrl._reorderDragBound = true;
        } else if (!enableDrag && ctrl._reorderDragBound && ctrl._reorderHandlers && typeof grid.removeEventListener === 'function') {
            grid.removeEventListener('dragstart', ctrl._reorderHandlers.dragstart);
            grid.removeEventListener('dragover', ctrl._reorderHandlers.dragover);
            grid.removeEventListener('dragleave', ctrl._reorderHandlers.dragleave);
            grid.removeEventListener('drop', ctrl._reorderHandlers.drop);
            grid.removeEventListener('dragend', ctrl._reorderHandlers.dragend);
            ctrl._reorderDragBound = false;
            ctrl._dragFromIndex = null;
        }
        return;
    }
    detachGalleryReorder(ctrl);
    if (typeof grid.addEventListener !== 'function') {
        return;
    }
    ctrl._dragFromIndex = null;
    const resolveNode = (target) => {
        const node = target?.closest?.('[data-reorder-index]');
        return (node && grid.contains(node)) ? node : null;
    };
    const handlers = {
        click: (e) => {
            const btn = e.target?.closest?.('[data-picker-action]');
            if (!btn || !grid.contains(btn)) {
                return;
            }
            const action = btn.dataset.pickerAction;
            const delegated = {
                currentTarget: btn,
                target: e.target,
                preventDefault: () => e.preventDefault?.(),
                stopPropagation: () => e.stopPropagation?.(),
            };
            if (action === 'move') {
                moveGalleryItem(ctrl, delegated);
            } else if (action === 'remove') {
                ctrl.removeGalleryItem(delegated);
            } else if (action === 'open') {
                ctrl.open();
            }
        },
        keydown: (e) => {
            if (ctrl.isDisabled()) {
                return;
            }
            const node = resolveNode(e.target);
            if (!node || e.target !== node) {
                return;
            }
            const curIdx = parseInt(node.dataset.reorderIndex, 10);
            if (Number.isNaN(curIdx)) {
                return;
            }
            if (e.altKey || e.ctrlKey || e.metaKey || e.isComposing) {
                return;
            }
            const rtl = isPickerRtl(ctrl);
            let delta = 0;
            if (e.key === 'ArrowLeft') {
                delta = rtl ? 1 : -1;
            } else if (e.key === 'ArrowRight') {
                delta = rtl ? -1 : 1;
            }
            if (delta !== 0) {
                e.preventDefault();
                reorderGalleryItem(ctrl, curIdx, curIdx + delta, true);
            }
        },
        dragstart: (e) => {
            if (ctrl.isDisabled()) {
                return;
            }
            const node = resolveNode(e.target);
            if (!node) {
                return;
            }
            ctrl._dragFromIndex = parseInt(node.dataset.reorderIndex, 10);
            node.style.opacity = '0.45';
            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', String(ctrl._dragFromIndex));
            }
        },
        dragover: (e) => {
            if (ctrl._dragFromIndex === null || ctrl.isDisabled()) {
                return;
            }
            const node = resolveNode(e.target);
            if (!node) {
                return;
            }
            e.preventDefault();
            if (e.dataTransfer) {
                e.dataTransfer.dropEffect = 'move';
            }
            node.classList.add('is-drag-over');
        },
        dragleave: (e) => {
            const node = resolveNode(e.target);
            if (!node || (e.relatedTarget && node.contains(e.relatedTarget))) {
                return;
            }
            node.classList.remove('is-drag-over');
        },
        drop: (e) => {
            if (ctrl.isDisabled()) {
                return;
            }
            const node = resolveNode(e.target);
            if (!node) {
                return;
            }
            e.preventDefault();
            node.classList.remove('is-drag-over');
            const toIndex = parseInt(node.dataset.reorderIndex, 10);
            if (ctrl._dragFromIndex === null || Number.isNaN(ctrl._dragFromIndex) || Number.isNaN(toIndex)) {
                return;
            }
            if (ctrl._dragFromIndex === toIndex) {
                ctrl._dragFromIndex = null;
                if (node.style) {
                    node.style.opacity = '';
                }
                return;
            }
            const from = ctrl._dragFromIndex;
            ctrl._dragFromIndex = null;
            grid.querySelectorAll?.('[data-reorder-index]')?.forEach((el) => {
                if (el.style) {
                    el.style.opacity = '';
                }
            });
            reorderGalleryItem(ctrl, from, toIndex);
        },
        dragend: (e) => {
            ctrl._dragFromIndex = null;
            const node = resolveNode(e.target);
            if (node) {
                node.style.opacity = '';
            }
            grid.querySelectorAll('.is-drag-over').forEach((el) => el.classList.remove('is-drag-over'));
        },
    };
    grid.addEventListener('click', handlers.click);
    grid.addEventListener('keydown', handlers.keydown);
    if (enableDrag) {
        grid.addEventListener('dragstart', handlers.dragstart);
        grid.addEventListener('dragover', handlers.dragover);
        grid.addEventListener('dragleave', handlers.dragleave);
        grid.addEventListener('drop', handlers.drop);
        grid.addEventListener('dragend', handlers.dragend);
        ctrl._reorderDragBound = true;
    }
    ctrl._reorderGridEl = grid;
    ctrl._reorderHandlers = handlers;
}
