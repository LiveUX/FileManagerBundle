/**
 * Lazy-loaded Preview & Lightbox module for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/preview_lightbox_module.js')` when the user
 * opens an image, PDF, video, audio, or text preview, keeping initial browser_controller.js lean.
 */

const CTRL = 'liveux--file-manager-bundle--browser';

function ensureLightboxChrome(ctrl) {
    if (!ctrl.hasLightboxTarget || !ctrl.lightboxTarget || ctrl.hasLightboxStageTarget) {
        return;
    }
    if (ctrl.lightboxTarget.firstElementChild) {
        return;
    }
    const tPrev = ctrl.escapeAttr(ctrl.t('preview.prev'));
    const tNext = ctrl.escapeAttr(ctrl.t('preview.next'));
    const tZoomOut = ctrl.escapeAttr(ctrl.t('preview.zoom_out'));
    const tZoomReset = ctrl.escapeAttr(ctrl.t('preview.zoom_reset'));
    const tZoomIn = ctrl.escapeAttr(ctrl.t('preview.zoom_in'));
    const tClose = ctrl.escapeAttr(ctrl.t('actions.close'));
    ctrl.lightboxTarget.setAttribute?.('aria-label', ctrl.t('actions.preview'));
    ctrl.lightboxTarget.innerHTML = `<div class="liveux-fm-lightbox-inner" data-action="click->${CTRL}#stopPropagation">
<div class="liveux-fm-lightbox-stage" data-${CTRL}-target="lightboxStage"></div>
<div class="liveux-fm-lightbox-bar">
<div class="liveux-fm-row-sm liveux-fm-minw-0"><span class="liveux-fm-truncate" data-${CTRL}-target="lightboxCaption"></span><span class="liveux-fm-mono liveux-fm-muted liveux-fm-text-xs liveux-fm-shrink-0" data-${CTRL}-target="lightboxCounter"></span></div>
<div class="liveux-fm-row-sm liveux-fm-shrink-0" data-${CTRL}-target="lightboxControls">
<button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-lb-nav="prev" data-action="${CTRL}#lightboxPrev" title="${tPrev}" aria-label="${tPrev}">‹</button>
<button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-lb-nav="next" data-action="${CTRL}#lightboxNext" title="${tNext}" aria-label="${tNext}">›</button>
<button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-lb-zoom="out" data-action="${CTRL}#lightboxZoomOut" title="${tZoomOut}" aria-label="${tZoomOut}">−</button>
<button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-lb-zoom="reset" data-action="${CTRL}#lightboxZoomReset" title="${tZoomReset}" aria-label="${tZoomReset}">100%</button>
<button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-lb-zoom="in" data-action="${CTRL}#lightboxZoomIn" title="${tZoomIn}" aria-label="${tZoomIn}">+</button>
<button type="button" class="liveux-fm-btn liveux-fm-btn-xs" data-action="${CTRL}#closeLightbox" title="${tClose}" aria-label="${tClose}">✕</button>
</div>
</div>
</div>`;
}

function pauseInspectorMedia(ctrl) {
    if (!ctrl.hasInspectorTarget || typeof ctrl.inspectorTarget?.querySelectorAll !== 'function') {
        return;
    }
    ctrl.inspectorTarget.querySelectorAll('video, audio').forEach((media) => {
        try { media.pause?.(); } catch (_) { }
    });
}

function rememberLightboxOpener(ctrl) {
    if (typeof document === 'undefined' || ctrl.isLightboxOpen?.()) {
        return;
    }
    const isVisible = (el) => (typeof ctrl._isFocusTargetVisible === 'function'
        ? ctrl._isFocusTargetVisible(el)
        : Boolean(el && el.isConnected !== false && !el.hidden));
    const ret = ctrl._ctxMenuReturnFocus;
    const ctxRet = ret && (Date.now() - ret.at) < 10000 && isVisible(ret.el) ? ret.el : null;
    ctrl._ctxMenuReturnFocus = null;

    const active = document.activeElement;
    const inCtx = Boolean(active && ctrl.hasContextMenuTarget && ctrl.contextMenuTarget.contains?.(active));
    if (!active || active === document.body || inCtx) {
        if (ctxRet && !ctrl.lightboxTarget.contains?.(ctxRet)) {
            ctrl._lastFocusedBeforeLightbox = ctxRet;
        }
        return;
    }
    if (!ctrl.lightboxTarget.contains?.(active)) {
        ctrl._lastFocusedBeforeLightbox = active;
    }
}

export function openPreview(ctrl, itemOrPath) {
    if (!ctrl.hasLightboxTarget) {
        return;
    }
    ensureLightboxChrome(ctrl);
    const activeList = ctrl.currentDisplayedItems.length > 0 ? ctrl.currentDisplayedItems : ctrl.getActiveItemList();
    const targetItem = typeof itemOrPath === 'string'
        ? activeList.find((i) => i.path === itemOrPath) || null
        : itemOrPath;

    if (!targetItem) {
        ctrl.showStatus(ctrl.t('errors.preview_unsupported'), 'warning');
        return;
    }

    // Classify every item at most once and resolve target index in a single pass.
    const previewables = [];
    let foundIdx = -1;
    for (let idx = 0; idx < activeList.length; idx += 1) {
        const entry = activeList[idx];
        if (ctrl.getPreviewKind(entry) !== null) {
            if (foundIdx < 0 && entry.path === targetItem.path) {
                foundIdx = previewables.length;
            }
            previewables.push(entry);
        }
    }
    if (foundIdx < 0 && ctrl.getPreviewKind(targetItem) === null) {
        ctrl.showStatus(ctrl.t('errors.preview_unsupported'), 'warning');
        return;
    }

    rememberLightboxOpener(ctrl);
    ctrl.lightboxItems = foundIdx >= 0 ? previewables : [targetItem];
    ctrl.lightboxIndex = foundIdx >= 0 ? foundIdx : 0;
    ctrl.lightboxZoom = 1;
    pauseInspectorMedia(ctrl);
    ctrl.lightboxTarget.hidden = false;
    ctrl.lightboxTarget.classList.remove('liveux-fm-hidden');
    renderLightboxCurrent(ctrl);
    if (ctrl.hasLightboxControlsTarget) {
        ctrl.lightboxControlsTarget?.querySelector?.('button:not(.liveux-fm-hidden)')?.focus?.();
    }
}

export function openLightbox(ctrl, url, caption) {
    if (!ctrl.hasLightboxTarget || !ctrl.isSafeUrl(url)) {
        return;
    }
    ensureLightboxChrome(ctrl);
    rememberLightboxOpener(ctrl);
    ctrl.lightboxItems = [{ kind: 'file', isImage: true, url, name: caption || '', path: '' }];
    ctrl.lightboxIndex = 0;
    ctrl.lightboxZoom = 1;
    pauseInspectorMedia(ctrl);
    ctrl.lightboxTarget.hidden = false;
    ctrl.lightboxTarget.classList.remove('liveux-fm-hidden');
    renderLightboxCurrent(ctrl);
    if (ctrl.hasLightboxControlsTarget) {
        ctrl.lightboxControlsTarget?.querySelector?.('button:not(.liveux-fm-hidden)')?.focus?.();
    }
}

export async function renderLightboxCurrent(ctrl) {
    ctrl.cancelLightboxTextFetch();
    const item = ctrl.lightboxItems[ctrl.lightboxIndex];
    if (!item) {
        return;
    }
    const kind = ctrl.getPreviewKind(item) || 'image';
    const total = ctrl.lightboxItems.length;

    if (ctrl.hasLightboxCaptionTarget) {
        ctrl.lightboxCaptionTarget.textContent = item.name || '';
    }
    if (ctrl.hasLightboxCounterTarget) {
        ctrl.lightboxCounterTarget.dir = 'ltr';
        ctrl.lightboxCounterTarget.textContent = total > 1
            ? `${ctrl.formatNumber(ctrl.lightboxIndex + 1)} / ${ctrl.formatNumber(total)}`
            : '';
    }
    if (ctrl.hasLightboxControlsTarget) {
        ctrl.lightboxControlsTarget.querySelectorAll('[data-lb-nav]').forEach((btn) => {
            btn.classList.toggle('liveux-fm-hidden', total <= 1);
        });
        ctrl.lightboxControlsTarget.querySelectorAll('[data-lb-zoom]').forEach((btn) => {
            btn.classList.toggle('liveux-fm-hidden', kind !== 'image');
        });
        const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
        if (
            !activeEl
            || activeEl === document.body
            || (typeof activeEl.classList?.contains === 'function' && activeEl.classList.contains('liveux-fm-hidden'))
        ) {
            const visibleBtn = ctrl.lightboxControlsTarget.querySelector('button:not(.liveux-fm-hidden):not([disabled])');
            visibleBtn?.focus?.({ preventScroll: true });
        }
    }

    if (!ctrl.hasLightboxStageTarget) {
        return;
    }

    ctrl.releaseMediaElements(ctrl.lightboxStageTarget);
    ctrl.cancelPendingImages?.(ctrl.lightboxStageTarget);
    if (ctrl._lightboxNextPreloadImg) {
        try { ctrl._lightboxNextPreloadImg.removeAttribute?.('src'); } catch (_) { }
        ctrl._lightboxNextPreloadImg = null;
    }

    const rawImgUrl = ctrl.resolveInlineImageUrl(item);
    const safeUrl = rawImgUrl ? ctrl.escapeAttr(rawImgUrl) : '';
    const safeName = ctrl.escapeHtml(item.name || '');
    const safeNameAttr = ctrl.escapeAttr(item.name || '');

    if (kind === 'image') {
        if (!safeUrl) {
            ctrl.lightboxStageTarget.innerHTML = `<div class="liveux-fm-lightbox-code">${ctrl.escapeHtml(ctrl.t('errors.preview_unsupported'))}</div>`;
            return;
        }
        ctrl.lightboxStageTarget.innerHTML = `<img src="${safeUrl}" alt="${safeNameAttr}" decoding="async" fetchpriority="high" class="liveux-fm-lightbox-img" style="transform: scale(${ctrl.lightboxZoom}); transition: transform 0.15s ease;">`;
        // Speculatively warm the next image slide at low priority when data-saver is off
        if (
            total > 1
            && typeof Image !== 'undefined'
            && !ctrl.isConstrainedNetwork?.()
        ) {
            const nextItem = ctrl.lightboxItems[(ctrl.lightboxIndex + 1) % total];
            if (nextItem && ctrl.getPreviewKind(nextItem) === 'image') {
                const nextUrl = ctrl.resolveInlineImageUrl(nextItem);
                if (nextUrl && nextUrl !== rawImgUrl) {
                    const preImg = new Image();
                    preImg.decoding = 'async';
                    try { preImg.fetchPriority = 'low'; } catch (_) { }
                    preImg.src = nextUrl;
                    ctrl._lightboxNextPreloadImg = preImg;
                }
            }
        }
        return;
    }

    if (kind === 'pdf') {
        // Require hardened DownloadController with inline=1 so finfo MIME verification,
        // nosniff, and strict PDF CSP protect against polyglot HTML/PDF files on public disks.
        // Never fall back to raw item.url in an unsandboxed <iframe>.
        const pdfRawUrl = (item.downloadUrl && ctrl.isSafeHttpOrPathUrl(item.downloadUrl))
            ? `${item.downloadUrl}${item.downloadUrl.includes('?') ? '&' : '?'}inline=1`
            : '';
        if (!pdfRawUrl) {
            ctrl.lightboxStageTarget.innerHTML = `<div class="liveux-fm-lightbox-code">${ctrl.escapeHtml(ctrl.t('errors.preview_unsupported'))}</div>`;
            return;
        }
        ctrl.lightboxStageTarget.innerHTML = `<iframe src="${ctrl.escapeAttr(pdfRawUrl)}" class="liveux-fm-lightbox-pdf" title="${safeNameAttr}" referrerpolicy="no-referrer"></iframe>`;
        return;
    }

    if (kind === 'video') {
        const videoRawUrl = ctrl.isSafeHttpOrPathUrl(item.url) ? item.url : '';
        if (!videoRawUrl) {
            ctrl.lightboxStageTarget.innerHTML = `<div class="liveux-fm-lightbox-code">${ctrl.escapeHtml(ctrl.t('errors.preview_unsupported'))}</div>`;
            return;
        }
        ctrl.lightboxStageTarget.innerHTML = `<video src="${ctrl.escapeAttr(videoRawUrl)}" class="liveux-fm-lightbox-video" controls autoplay playsinline></video>`;
        return;
    }

    if (kind === 'audio') {
        const audioRawUrl = ctrl.isSafeHttpOrPathUrl(item.url) ? item.url : '';
        if (!audioRawUrl) {
            ctrl.lightboxStageTarget.innerHTML = `<div class="liveux-fm-lightbox-code">${ctrl.escapeHtml(ctrl.t('errors.preview_unsupported'))}</div>`;
            return;
        }
        ctrl.lightboxStageTarget.innerHTML = `
            <div class="liveux-fm-lightbox-audio">
                <div class="liveux-fm-strong" style="margin-bottom: 10px;">🎵 ${safeName}</div>
                <audio src="${ctrl.escapeAttr(audioRawUrl)}" controls autoplay style="width: 100%;"></audio>
            </div>`;
        return;
    }

    if (kind === 'text') {
        ctrl.lightboxStageTarget.innerHTML = `<div class="liveux-fm-lightbox-code" style="text-align:center;">${ctrl.escapeHtml(ctrl.t('preview.loading'))}</div>`;
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        ctrl.lightboxAbortController = controller;
        const params = new URLSearchParams({
            profile: ctrl.profileValue,
            volume: ctrl.volumeValue || '',
            path: item.path || '',
            locale: ctrl.localeValue || '',
        });
        try {
            const previewTextUrl = ctrl._getApiUrl?.('previewTextUrlValue') ?? ctrl.previewTextUrlValue;
            if (!previewTextUrl) {
                ctrl.lightboxStageTarget.innerHTML = `<div class="liveux-fm-lightbox-code">${ctrl.escapeHtml(ctrl.t('errors.preview_unsupported'))}</div>`;
                return;
            }
            const res = await fetch(`${previewTextUrl}${previewTextUrl.includes('?') ? '&' : '?'}${params.toString()}`, {
                signal: controller?.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            const data = await res.json().catch(() => ({}));
            if (
                ctrl.isDisconnected
                || !ctrl.hasLightboxStageTarget
                || controller?.signal?.aborted
                || ctrl.lightboxAbortController !== controller
                || !ctrl.isLightboxOpen()
                || ctrl.lightboxItems[ctrl.lightboxIndex]?.path !== item.path
            ) {
                return;
            }
            if (!res.ok || !data.ok) {
                ctrl.lightboxStageTarget.innerHTML = `<div class="liveux-fm-lightbox-code">${ctrl.escapeHtml(data.error || ctrl.t('errors.preview_unsupported'))}</div>`;
                return;
            }
            const pre = document.createElement('pre');
            pre.className = 'liveux-fm-lightbox-code';
            pre.dir = 'ltr';
            pre.textContent = String(data.content || '');
            ctrl.lightboxStageTarget.innerHTML = '';
            ctrl.lightboxStageTarget.appendChild(pre);
            if (data.truncated) {
                const note = document.createElement('div');
                note.className = 'liveux-fm-muted liveux-fm-text-xs';
                note.style.marginTop = '6px';
                note.textContent = ctrl.t('preview.truncated');
                ctrl.lightboxStageTarget.appendChild(note);
            }
        } catch (err) {
            if (err?.name === 'AbortError' || controller?.signal?.aborted || ctrl.lightboxAbortController !== controller) {
                return;
            }
            if (ctrl.isLightboxOpen() && !ctrl.isDisconnected && ctrl.hasLightboxStageTarget) {
                ctrl.lightboxStageTarget.innerHTML = `<div class="liveux-fm-lightbox-code">${ctrl.escapeHtml(ctrl.t('errors.network'))}</div>`;
            }
        } finally {
            if (ctrl.lightboxAbortController === controller) {
                ctrl.lightboxAbortController = null;
            }
        }
    }
}

export function lightboxPrev(ctrl) {
    if (ctrl.lightboxItems.length <= 1) {
        return;
    }
    ctrl.lightboxIndex = (ctrl.lightboxIndex - 1 + ctrl.lightboxItems.length) % ctrl.lightboxItems.length;
    ctrl.lightboxZoom = 1;
    renderLightboxCurrent(ctrl);
}

export function lightboxNext(ctrl) {
    if (ctrl.lightboxItems.length <= 1) {
        return;
    }
    ctrl.lightboxIndex = (ctrl.lightboxIndex + 1) % ctrl.lightboxItems.length;
    ctrl.lightboxZoom = 1;
    renderLightboxCurrent(ctrl);
}

export function lightboxZoomIn(ctrl) {
    ctrl.lightboxZoom = Math.min(3, Math.round((ctrl.lightboxZoom + 0.25) * 100) / 100);
    applyLightboxZoom(ctrl);
}

export function lightboxZoomOut(ctrl) {
    ctrl.lightboxZoom = Math.max(0.5, Math.round((ctrl.lightboxZoom - 0.25) * 100) / 100);
    applyLightboxZoom(ctrl);
}

export function lightboxZoomReset(ctrl) {
    ctrl.lightboxZoom = 1;
    applyLightboxZoom(ctrl);
}

export function applyLightboxZoom(ctrl) {
    const img = ctrl.hasLightboxStageTarget ? ctrl.lightboxStageTarget.querySelector('.liveux-fm-lightbox-img') : null;
    if (img) {
        img.style.transform = `scale(${ctrl.lightboxZoom})`;
    }
}
