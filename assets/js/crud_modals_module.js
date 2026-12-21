/**
 * Lazy-loaded CRUD, Settings, Shortcuts & About Modals module for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/crud_modals_module.js')`, keeping
 * initial browser_controller.js and SSR HTML payloads lean.
 */
const SETTINGS_UI_ICON_PATHS = {
    sun: '<path d="M12 3v2.25m6.364.386-1.591 1.591M21 12h-2.25m-.386 6.364-1.591-1.591M12 18.75V21m-4.773-4.227-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0Z"/>',
    moon: '<path d="M21.752 15.002A9.72 9.72 0 0 1 18 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 0 0 3 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 0 0 9.002-5.998Z"/>',
    quota: '<path d="M21.8 17.2V17a4.5 4.5 0 0 0-.1-1l-2.3-9.6A3.4 3.4 0 0 0 16.1 3.8H7.9a3.4 3.4 0 0 0-3.3 2.6L2.3 16a4.5 4.5 0 0 0-.1 1v.2m19.6 0a3 3 0 0 1-3 3H5.2a3 3 0 0 1-3-3m19.6 0a3 3 0 0 0-3-3H5.2a3 3 0 0 0-3 3m16.6 0h0m-3 0h0"/>',
};

function modalFieldId(ctrl, base) {
    const token = typeof ctrl?.dragInstanceToken === 'string' && ctrl.dragInstanceToken !== ''
        ? ctrl.dragInstanceToken.replace(/[^a-zA-Z0-9_-]/g, '')
        : '';
    return token ? `${base}-${token}` : base;
}

function bindModalForm(ctrl, onSubmit) {
    const form = ctrl.modalBodyTarget?.querySelector?.('[data-fm-modal-form]');
    ctrl.modalBodyTarget?.querySelector?.('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
    form?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(form);
        ctrl.closeModal();
        await onSubmit(fd);
    });
}

function resolveVolumeLabel(ctrl, volumeName) {
    if (!volumeName || volumeName === ctrl.volumeValue) {
        return ctrl.volumeLabelValue || volumeName || '';
    }
    const opts = ctrl.hasVolumeSelectTarget ? Array.from(ctrl.volumeSelectTarget?.options || []) : [];
    const matched = opts.find((o) => o?.value === volumeName);
    return (matched && typeof matched.textContent === 'string' && matched.textContent.trim() !== '')
        ? matched.textContent.trim()
        : volumeName;
}

export function openNewFolderModal(ctrl, parentOverride = null, targetVolume = null) {
    const targetParent = typeof parentOverride === 'string' ? parentOverride : ctrl.pathValue;
    const sourceVolume = typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const sourceVolLabel = resolveVolumeLabel(ctrl, sourceVolume);
    const targetLabel = targetParent
        ? (sourceVolume !== ctrl.volumeValue ? `${sourceVolLabel}: /${targetParent}` : `/${targetParent}`)
        : `/ (${sourceVolLabel})`;
    const newFolderId = modalFieldId(ctrl, 'liveux-fm-new-folder-name');

    ctrl.openModal(ctrl.t('actions.new_folder'), `
        <form data-fm-modal-form>
            <div class="liveux-fm-modal-body">
                <div class="liveux-fm-path-bar">
                    ${ctrl.renderFolderSvg(15, (ctrl.getIconSet?.() || ctrl.iconSetValue || {}).defaultFolderColor || '#2563eb')}
                    <span>${ctrl.escapeHtml(ctrl.t('modals.location'))}:</span>
                    <code dir="ltr" title="${ctrl.escapeAttr(targetLabel)}">${ctrl.escapeHtml(targetLabel)}</code>
                </div>
                <label class="liveux-fm-label" for="${newFolderId}">${ctrl.escapeHtml(ctrl.t('modals.folder_name'))}</label>
                <input type="text" id="${newFolderId}" class="liveux-fm-input" name="name" placeholder="${ctrl.escapeAttr(ctrl.t('ui.new_folder_placeholder'))}" required>
            </div>
            <div class="liveux-fm-modal-footer">
                <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
                <button type="submit" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;">${ctrl.escapeHtml(ctrl.t('actions.create'))}</button>
            </div>
        </form>
    `);
    bindModalForm(ctrl, async (fd) => {
        const name = String(fd.get('name') || '').trim();
        if (name && await ctrl.callAction('createFolder', { profile: sourceProfile, locale: sourceLocale, parentPath: targetParent, name, volume: sourceVolume })) {
            if ((ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            if (typeof ctrl.invalidateScope === 'function') {
                ctrl.invalidateScope(sourceVolume, [targetParent || ''], { tree: true });
            } else {
                ctrl.invalidateClientCaches();
            }
            if (!ctrl.isDisconnected && ctrl.volumeValue === sourceVolume) {
                if (ctrl.trashMode) {
                    await ctrl.refreshFullTree(true);
                } else {
                    await ctrl.refreshDirectoryAndTree({ includeTree: true });
                }
            }
        }
    });
}

export function openRenameModal(ctrl, path, currentName, targetVolume = null) {
    const sourceVolume = typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const activeItem = sourceVolume === ctrl.volumeValue
        ? (ctrl.getActiveItemsByPathMap?.().get(path) || ctrl.selectedMap?.get?.(path) || null)
        : null;
    const isFile = activeItem?.kind === 'file';
    const renameId = modalFieldId(ctrl, 'liveux-fm-rename-input');
    ctrl.openModal(ctrl.t('actions.rename'), `
        <form data-fm-modal-form>
            <div class="liveux-fm-modal-body">
                <label class="liveux-fm-label" for="${renameId}">${ctrl.escapeHtml(ctrl.t('modals.new_name'))}</label>
                <input type="text" id="${renameId}" class="liveux-fm-input" name="newName" value="${ctrl.escapeAttr(currentName)}" required>
            </div>
            <div class="liveux-fm-modal-footer">
                <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
                <button type="submit" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;">${ctrl.escapeHtml(ctrl.t('actions.save'))}</button>
            </div>
        </form>
    `);
    bindModalForm(ctrl, async (fd) => {
        const newName = String(fd.get('newName') || '').trim();
        if (newName && newName !== currentName && await ctrl.callAction('rename', { profile: sourceProfile, locale: sourceLocale, path, newName, volume: sourceVolume })) {
            ctrl.pruneClipboardPaths([path], sourceVolume, sourceProfile);
            if ((ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            const caps = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
            const needsTree = !isFile || caps.showFolderItemCount === true;
            const parentDir = path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '';
            if (isFile && typeof ctrl.invalidateScope === 'function') {
                ctrl.invalidateScope(sourceVolume, [parentDir], { tree: needsTree });
            } else {
                ctrl.invalidateClientCaches();
            }
            if (!ctrl.isDisconnected && !ctrl.trashMode && ctrl.volumeValue === sourceVolume) {
                await ctrl.refreshDirectoryAndTree({ includeTree: needsTree, allowFallback: true, syncActive: true });
            } else if (!ctrl.isDisconnected && ctrl.trashMode && ctrl.volumeValue === sourceVolume && needsTree) {
                await ctrl.refreshFullTree(true);
            }
        }
    });
}

export function openCloneModal(ctrl, path, currentName, targetVolume = null) {
    const sourceVolume = typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const i18n = ctrl.getI18n?.() || ctrl.i18nValue || {};
    const hasCloneTpl = Object.prototype.hasOwnProperty.call(i18n, 'modals.clone_default_name');
    const defaultCloneName = hasCloneTpl
        ? ctrl.t('modals.clone_default_name', { '%name%': currentName })
        : `copy-${currentName}`;
    const cloneId = modalFieldId(ctrl, 'liveux-fm-clone-input');
    ctrl.openModal(ctrl.t('modals.clone_title'), `
        <form data-fm-modal-form>
            <div class="liveux-fm-modal-body">
                <label class="liveux-fm-label" for="${cloneId}">${ctrl.escapeHtml(ctrl.t('modals.clone_name'))}</label>
                <input type="text" id="${cloneId}" class="liveux-fm-input" name="newName" value="${ctrl.escapeAttr(defaultCloneName)}" required>
            </div>
            <div class="liveux-fm-modal-footer">
                <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
                <button type="submit" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;">${ctrl.escapeHtml(ctrl.t('actions.clone'))}</button>
            </div>
        </form>
    `);
    bindModalForm(ctrl, async (fd) => {
        const newName = String(fd.get('newName') || '').trim();
        if (newName && await ctrl.callAction('clone', { profile: sourceProfile, locale: sourceLocale, path, newName, volume: sourceVolume })) {
            if ((ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            const parentDir = path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '';
            const activeItem = sourceVolume === ctrl.volumeValue ? ctrl.getActiveItemsByPathMap?.().get(path) : null;
            const caps = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
            const needsTree = activeItem?.kind !== 'file' || caps.showFolderItemCount === true;
            if (typeof ctrl.invalidateScope === 'function') {
                ctrl.invalidateScope(sourceVolume, [parentDir], { tree: needsTree });
            } else {
                ctrl.invalidateClientCaches();
            }
            if (!ctrl.isDisconnected && ctrl.volumeValue === sourceVolume) {
                if (ctrl.trashMode) {
                    if (needsTree) {
                        await ctrl.refreshFullTree(true);
                    }
                } else {
                    await ctrl.refreshDirectoryAndTree({ includeTree: needsTree });
                }
            }
        }
    });
}

export function renderUsageGuardHtml(ctrl, report, isMulti, isBlocked) {
    const total = Number(report.totalUsages || 0);
    const heading = isBlocked
        ? ctrl.t('modals.usage_block_title', { count: total })
        : ctrl.t('modals.usage_warn_title', { count: total });

    const rows = [];
    const items = Array.isArray(report.items) ? report.items : [];
    for (const entry of items) {
        const refs = Array.isArray(entry.references) ? entry.references : [];
        const itemPath = typeof entry.path === 'string' ? entry.path : '';
        for (const ref of refs) {
            const labelText = typeof ref.label === 'string' ? ref.label : '';
            const typeBadge = typeof ref.type === 'string' && ref.type.trim() !== ''
                ? `<span class="liveux-fm-usage-type">${ctrl.escapeHtml(ref.type)}</span>`
                : '';
            const pathTag = isMulti && itemPath !== ''
                ? `<code class="liveux-fm-usage-path" dir="ltr">${ctrl.escapeHtml(itemPath)}</code>`
                : '';
            const safeEditUrl = typeof ref.editUrl === 'string' && ctrl.isSafeHttpOrPathUrl(ref.editUrl)
                ? ref.editUrl
                : null;
            const linkHtml = safeEditUrl
                ? `<a class="liveux-fm-usage-link" href="${ctrl.escapeAttr(safeEditUrl)}" target="_blank" rel="noopener noreferrer">${ctrl.escapeHtml(ctrl.t('modals.usage_open_record'))} ↗</a>`
                : '';

            rows.push(`<li class="liveux-fm-usage-item">
                <div class="liveux-fm-usage-main">
                    ${typeBadge}
                    <span class="liveux-fm-usage-label">${ctrl.escapeHtml(labelText)}</span>
                    ${pathTag}
                </div>
                ${linkHtml}
            </li>`);
        }
    }

    const hintHtml = isBlocked
        ? `<p class="liveux-fm-usage-hint">${ctrl.escapeHtml(ctrl.t('modals.usage_block_hint'))}</p>`
        : '';
    const truncatedHtml = report.truncated === true
        ? `<div class="liveux-fm-usage-more">${ctrl.escapeHtml(ctrl.t('modals.usage_truncated'))}</div>`
        : '';

    return `<div class="liveux-fm-usage-alert ${isBlocked ? 'is-block' : 'is-warn'}" role="alert">
        <div class="liveux-fm-usage-head">
            <span aria-hidden="true">${isBlocked ? '⛔' : '⚠️'}</span>
            <span>${ctrl.escapeHtml(heading)}</span>
        </div>
        ${hintHtml}
        <ul class="liveux-fm-usage-list">${rows.join('')}</ul>
        ${truncatedHtml}
    </div>`;
}

export function applyUsageGuardReport(ctrl, usageSlot, confirmBtn, report, isMulti) {
    if (!report) {
        usageSlot.innerHTML = `<div class="liveux-fm-usage-alert is-warn" role="alert">
            <div class="liveux-fm-usage-head">${ctrl.escapeHtml(ctrl.t('modals.usage_check_failed'))}</div>
        </div>`;
        if (confirmBtn) {
            confirmBtn.disabled = false;
        }
        return;
    }

    const total = Number(report.totalUsages || 0);
    if (total <= 0) {
        usageSlot.innerHTML = `<div class="liveux-fm-usage-clean" role="status">✓ ${ctrl.escapeHtml(ctrl.t('modals.usage_none'))}</div>`;
        if (confirmBtn) {
            confirmBtn.disabled = false;
        }
        return;
    }

    const isBlocked = report.blocked === true || report.policy === 'block';
    usageSlot.innerHTML = renderUsageGuardHtml(ctrl, report, isMulti, isBlocked);

    if (!confirmBtn) {
        return;
    }

    if (isBlocked) {
        confirmBtn.disabled = true;
        confirmBtn.hidden = true;
        confirmBtn.classList?.add('liveux-fm-hidden');
    } else {
        confirmBtn.disabled = false;
        confirmBtn.hidden = false;
        confirmBtn.classList?.remove('liveux-fm-hidden');
        confirmBtn.textContent = ctrl.t('modals.delete_anyway');
    }
}

export async function openDeleteModal(ctrl, paths, label, targetVolume = null) {
    const sourceVolume = typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const activeMap = sourceVolume === ctrl.volumeValue ? ctrl.getActiveItemsByPathMap?.() : null;
    const involvesFolder = paths.some((p) => {
        const item = sourceVolume === ctrl.volumeValue ? (activeMap?.get?.(p) || ctrl.selectedMap?.get?.(p)) : null;
        return !item || item.kind !== 'file';
    });
    const executeDelete = async () => {
        if (await ctrl.callAction('delete', { profile: sourceProfile, locale: sourceLocale, paths, volume: sourceVolume })) {
            ctrl.pruneClipboardPaths(paths, sourceVolume, sourceProfile);
            if ((ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            if (!ctrl.isDisconnected && !ctrl.trashMode && ctrl.volumeValue === sourceVolume) {
                ctrl.clearSelection();
            }
            const capsNow = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
            const needsTree = involvesFolder || capsNow.showFolderItemCount === true;
            const affectedParents = Array.from(new Set(paths.map((p) => (p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : ''))));
            if (!involvesFolder && typeof ctrl.invalidateScope === 'function') {
                ctrl.invalidateScope(sourceVolume, affectedParents, { tree: needsTree });
            } else {
                ctrl.invalidateClientCaches();
            }
            if (ctrl.isDisconnected) {
                return;
            }
            if (ctrl.trashMode && ctrl.volumeValue === sourceVolume) {
                const tasks = [ctrl.fetchTrash()];
                if (needsTree) {
                    tasks.push(ctrl.refreshFullTree(true));
                }
                await Promise.all(tasks);
            } else if (ctrl.volumeValue === sourceVolume) {
                await ctrl.refreshDirectoryAndTree({ includeTree: needsTree, allowFallback: true, syncActive: true });
            }
        }
    };

    const caps = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
    const usageGuardEnabled = caps.usageGuard === true;

    if (caps.confirmDelete === false && !usageGuardEnabled) {
        await executeDelete();
        return;
    }

    let preloadedUsage = null;
    let usagePreloaded = false;
    if (caps.confirmDelete === false && usageGuardEnabled) {
        const modalToken = ctrl._modalOpenToken;
        const startNav = ctrl.navToken;
        const precheckCtrl = typeof AbortController === 'function' ? new AbortController() : null;
        const precheckCleanupKey = `deleteUsagePrecheck:${Date.now()}:${Math.random().toString(36).slice(2, 8)}`;
        const precheckCleanup = () => {
            try { precheckCtrl?.abort(); } catch (_) { }
        };
        ctrl._registerDisconnectCleanup?.(precheckCleanupKey, precheckCleanup);
        ctrl._registerModalCloseCleanup?.(precheckCleanupKey, precheckCleanup);
        try {
            preloadedUsage = await ctrl.callActionJson('checkUsage', { profile: sourceProfile, locale: sourceLocale, paths, volume: sourceVolume }, { silent: true, signal: precheckCtrl?.signal });
        } finally {
            ctrl._disconnectCleanups?.delete?.(precheckCleanupKey);
            ctrl._modalCloseCleanups?.delete?.(precheckCleanupKey);
        }
        usagePreloaded = true;
        if (ctrl.isDisconnected || ctrl._modalOpenToken !== modalToken || ctrl.navToken !== startNav || precheckCtrl?.signal?.aborted) {
            return;
        }
        if (preloadedUsage && (preloadedUsage.totalUsages || 0) === 0 && !preloadedUsage.blocked && preloadedUsage.policy !== 'block') {
            await executeDelete();
            return;
        }
    }

    const msg = paths.length > 1
        ? ctrl.t('modals.delete_multi', { count: paths.length })
        : ctrl.t('modals.delete_single', { name: label });

    const usagePlaceholderHtml = usageGuardEnabled
        ? `<div class="liveux-fm-usage-slot" data-fm-usage-slot>
               <div class="liveux-fm-usage-loading">
                   <span class="liveux-fm-spinner liveux-fm-spinner-xs" aria-hidden="true"></span>
                   <span>${ctrl.escapeHtml(ctrl.t('modals.usage_checking'))}</span>
               </div>
           </div>`
        : '';

    ctrl.openModal(ctrl.t('modals.delete_title'), `
        <div class="liveux-fm-modal-body">
            <p class="liveux-fm-text-sm" style="margin: 0;">${ctrl.escapeHtml(msg)}</p>
            ${usagePlaceholderHtml}
        </div>
        <div class="liveux-fm-modal-footer">
            <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
            <button type="button" class="liveux-fm-btn liveux-fm-btn-danger" style="padding: 5px 14px;" data-fm-confirm-del${usageGuardEnabled ? ' disabled' : ''}>${ctrl.escapeHtml(ctrl.t('actions.delete'))}</button>
        </div>
    `);
    if (ctrl.hasModalBodyTarget === false || !ctrl.modalBodyTarget) {
        return;
    }

    const confirmBtn = ctrl.modalBodyTarget.querySelector('[data-fm-confirm-del]');
    const cancelBtn = ctrl.modalBodyTarget.querySelector('[data-fm-cancel]');
    const usageSlot = ctrl.modalBodyTarget.querySelector('[data-fm-usage-slot]');

    cancelBtn?.addEventListener('click', () => ctrl.closeModal());
    confirmBtn?.addEventListener('click', async () => {
        if (confirmBtn.disabled) {
            return;
        }
        ctrl.closeModal();
        await executeDelete();
    });

    if (!usageGuardEnabled || !usageSlot) {
        return;
    }

    const usageSignal = usagePreloaded ? undefined : ctrl.createModalActionSignal();
    const report = usagePreloaded ? preloadedUsage : await ctrl.callActionJson('checkUsage', { profile: sourceProfile, locale: sourceLocale, paths, volume: sourceVolume }, { silent: true, signal: usageSignal });
    if (ctrl.isDisconnected || usageSignal?.aborted || ctrl.hasModalBodyTarget === false || !ctrl.modalBodyTarget?.contains(usageSlot)) {
        return;
    }

    applyUsageGuardReport(ctrl, usageSlot, confirmBtn, report, paths.length > 1);
}

function buildShortcutsHtml(ctrl) {
    const caps = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
    const esc = (v) => ctrl.escapeHtml(v);
    const row = (label, kbd) => `<div class="liveux-fm-shortcut-row"><span>${esc(label)}</span><kbd class="liveux-fm-kbd">${esc(kbd)}</kbd></div>`;

    const fileRows = [];
    if (caps.createFolder) { fileRows.push(row(ctrl.t('shortcuts.new_folder'), 'N')); }
    if (caps.upload) { fileRows.push(row(ctrl.t('shortcuts.upload'), 'U')); }
    if (caps.rename) { fileRows.push(row(ctrl.t('shortcuts.rename'), 'F2')); }
    if (caps.move || caps.copy) { fileRows.push(row(ctrl.t('shortcuts.move'), 'M')); }
    if (caps.clone) { fileRows.push(row(ctrl.t('shortcuts.duplicate'), 'D')); }
    if (caps.editMetadata) { fileRows.push(row(ctrl.t('shortcuts.metadata'), 'I')); }
    if (caps.editImage) { fileRows.push(row(ctrl.t('shortcuts.edit_image'), 'E')); }
    if (caps.download) { fileRows.push(row(ctrl.t('shortcuts.copy_url'), 'L')); }
    if (caps.share) { fileRows.push(row(ctrl.t('shortcuts.share_link'), 'S')); }
    if (caps.delete) { fileRows.push(row(ctrl.t('shortcuts.delete'), ctrl.t('ui.key_delete'))); }

    const navRows = [];
    if (caps.showSearch) { navRows.push(row(ctrl.t('shortcuts.search'), '/ · Ctrl+F')); }
    navRows.push(row(ctrl.t('shortcuts.arrows'), '← → ↑ ↓'));
    navRows.push(row(ctrl.t('shortcuts.open_or_select'), ctrl.t('ui.key_enter')));
    navRows.push(row(ctrl.t('shortcuts.preview'), ctrl.t('ui.key_space')));
    navRows.push(row(ctrl.t('shortcuts.up'), ctrl.t('ui.key_backspace')));
    navRows.push(row(`${ctrl.t('shortcuts.back')} / ${ctrl.t('shortcuts.forward')}`, ctrl.isRtl() ? 'Alt+→ / ←' : 'Alt+← / →'));
    if (caps.showRefreshButton) { navRows.push(row(ctrl.t('shortcuts.refresh'), 'R')); }

    const selRows = [row(ctrl.t('actions.select_all'), 'Ctrl + A')];
    if (caps.move || caps.copy) { selRows.push(row(ctrl.t('shortcuts.clipboard'), 'Ctrl+C / X / V')); }
    if (caps.upload) { selRows.push(row(ctrl.t('shortcuts.paste_upload'), 'Ctrl + V')); }
    selRows.push(row(ctrl.t('shortcuts.multi_select'), ctrl.t('ui.key_multi_select')));
    selRows.push(row(ctrl.t('shortcuts.close'), ctrl.t('ui.key_esc')));

    const viewRows = [];
    if (caps.showViewToggle) { viewRows.push(row(ctrl.t('shortcuts.toggle_view'), 'V')); }
    if (caps.showFolderTree) { viewRows.push(row(ctrl.t('shortcuts.toggle_sidebar'), 'B')); }
    if (caps.showFullscreenButton) { viewRows.push(row(ctrl.t('shortcuts.fullscreen'), 'F')); }
    if (caps.trashEnabled) { viewRows.push(row(ctrl.t('shortcuts.toggle_trash'), 'T')); }

    return `<div class="liveux-fm-modal-body liveux-fm-shortcuts-body">
        <div class="liveux-fm-shortcuts-grid">
            <div class="liveux-fm-shortcuts-group">
                <div class="liveux-fm-section-label">${esc(ctrl.t('shortcuts.group_files'))}</div>
                ${fileRows.join('')}
            </div>
            <div class="liveux-fm-stack" style="gap: 12px;">
                <div class="liveux-fm-shortcuts-group">
                    <div class="liveux-fm-section-label">${esc(ctrl.t('shortcuts.group_navigation'))}</div>
                    ${navRows.join('')}
                </div>
                <div class="liveux-fm-shortcuts-group">
                    <div class="liveux-fm-section-label">${esc(ctrl.t('shortcuts.group_selection'))}</div>
                    ${selRows.join('')}
                </div>
                <div class="liveux-fm-shortcuts-group">
                    <div class="liveux-fm-section-label">${esc(ctrl.t('shortcuts.group_view'))}</div>
                    ${viewRows.join('')}
                </div>
            </div>
        </div>
    </div>
    <div class="liveux-fm-modal-footer">
        <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-fm-cancel>${esc(ctrl.t('actions.ok'))}</button>
    </div>`;
}

function buildAboutHtml(ctrl) {
    const esc = (v) => ctrl.escapeHtml(v);
    const version = esc(ctrl.bundleVersionValue || '0.3.10');
    return `<div class="liveux-fm-about-hero">
        <div class="liveux-fm-about-hero-row">
            <span class="liveux-fm-about-logo" role="img" aria-label="LiveUX for Symfony"></span>
            <div class="liveux-fm-about-hero-meta">
                <div class="liveux-fm-row-between" style="gap: 8px;">
                    <div style="font-size: 0.98rem; font-weight: 700; letter-spacing: -0.01em;">LiveUX FileManagerBundle</div>
                    <span class="liveux-fm-badge is-pill liveux-fm-mono" style="background: rgba(255,255,255,0.2); color: #ffffff; font-size: 0.7rem; flex-shrink: 0;">v${version}</span>
                </div>
                <a href="https://github.com/LiveUX/FileManagerBundle" target="_blank" rel="noopener noreferrer" class="liveux-fm-mono liveux-fm-about-repo">github.com/LiveUX/FileManagerBundle ↗</a>
                <p class="liveux-fm-about-tagline">${esc(ctrl.t('modals.about_tagline'))}</p>
            </div>
        </div>
    </div>
    <div class="liveux-fm-modal-body">
        <div class="liveux-fm-about-card">
            <div class="liveux-fm-section-label" style="margin-bottom: 8px;">${esc(ctrl.t('modals.about_developer'))}</div>
            <div class="liveux-fm-row" style="gap: 10px; margin-bottom: 12px;">
                <span class="liveux-fm-about-avatar">SK</span>
                <div>
                    <div style="font-size: 0.85rem; font-weight: 600;">Sait KURT <span class="liveux-fm-muted" style="font-weight: 400;">(DeSwa)</span></div>
                    <div class="liveux-fm-muted" style="font-size: 0.7rem;">${esc(ctrl.t('modals.about_role'))}</div>
                </div>
            </div>
            <div class="liveux-fm-row liveux-fm-row-wrap">
                <a href="https://github.com/xDeSwa" target="_blank" rel="noopener noreferrer" class="liveux-fm-about-social">
                    <svg width="14" height="14" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 0C5.37 0 0 5.37 0 12c0 5.31 3.435 9.795 8.205 11.385.6.105.825-.255.825-.57 0-.285-.015-1.23-.015-2.235-3.015.555-3.795-.735-4.035-1.41-.135-.345-.72-1.41-1.23-1.695-.42-.225-1.02-.78-.015-.795.945-.015 1.62.87 1.845 1.23 1.08 1.815 2.805 1.305 3.495.99.105-.78.42-1.305.765-1.605-2.67-.3-5.46-1.335-5.46-5.925 0-1.305.465-2.385 1.23-3.225-.12-.3-.54-1.53.12-3.18 0 0 1.005-.315 3.3 1.23.96-.27 1.98-.405 3-.405s2.04.135 3 .405c2.295-1.56 3.3-1.23 3.3-1.23.66 1.65.24 2.88.12 3.18.765.84 1.23 1.905 1.23 3.225 0 4.605-2.805 5.625-5.475 5.925.435.375.81 1.095.81 2.22 0 1.605-.015 2.895-.015 3.3 0 .315.225.69.825.57A12.02 12.02 0 0 0 24 12c0-6.63-5.37-12-12-12Z"/></svg>
                    <span>GitHub</span>
                </a>
                <a href="https://www.linkedin.com/in/saitkurt" target="_blank" rel="noopener noreferrer" class="liveux-fm-about-social">
                    <svg width="14" height="14" fill="#0a66c2" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.447 20.452h-3.554v-5.569c0-1.328-.027-3.037-1.852-3.037-1.853 0-2.136 1.445-2.136 2.939v5.667H9.351V9h3.414v1.561h.046c.477-.9 1.637-1.85 3.37-1.85 3.601 0 4.267 2.37 4.267 5.455v6.286ZM5.337 7.433a2.062 2.062 0 0 1-2.063-2.065 2.064 2.064 0 1 1 2.063 2.065Zm1.782 13.019H3.555V9h3.564v11.452ZM22.225 0H1.771C.792 0 0 .774 0 1.729v20.542C0 23.227.792 24 1.771 24h20.451C23.2 24 24 23.227 24 22.271V1.729C24 .774 23.2 0 22.222 0h.003Z"/></svg>
                    <span>LinkedIn</span>
                </a>
                <a href="https://www.facebook.com/saitkurt1453" target="_blank" rel="noopener noreferrer" class="liveux-fm-about-social">
                    <svg width="14" height="14" fill="#1877f2" viewBox="0 0 24 24" aria-hidden="true"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073Z"/></svg>
                    <span>Facebook</span>
                </a>
            </div>
        </div>
    </div>
    <div class="liveux-fm-modal-footer is-between">
        <span class="liveux-fm-muted" style="font-size: 0.7rem;">${esc(ctrl.t('modals.about_license'))}</span>
        <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-fm-cancel>${esc(ctrl.t('actions.ok'))}</button>
    </div>`;
}

export function populateSettingsPopover(ctrl) {
    if (!ctrl.hasSettingsPopoverTarget) {
        return;
    }
    const pop = ctrl.settingsPopoverTarget;
    if (pop.dataset?.fmSettingsBuilt === '1' || (pop.childElementCount || 0) > 0) {
        return;
    }
    ctrl.registerUiIconFallbacks?.(SETTINGS_UI_ICON_PATHS);
    const C = 'liveux--file-manager-bundle--browser';
    const esc = (v) => ctrl.escapeHtml(v);
    const escA = (v) => ctrl.escapeAttr(v);
    const caps = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
    const scheme = ctrl.activeColorScheme || ctrl.colorSchemeValue || 'auto';
    const fStyle = ctrl.activeFolderStyle || ctrl.folderStyleValue || 'tile';
    const itemPx = Math.max(96, Math.min(320, Number(ctrl.activeItemSize || ctrl.itemSizeValue) || 158));
    const sunIcon = ctrl.uiIcon('sun', 12);
    const moonIcon = ctrl.uiIcon('moon', 12);
    const quotaIcon = ctrl.uiIcon('quota', 13);
    const schemeAuto = esc(ctrl.t('settings.color_scheme_auto'));
    const schemeLight = escA(ctrl.t('settings.color_scheme_light'));
    const schemeDark = escA(ctrl.t('settings.color_scheme_dark'));
    const sizeLabel = esc(ctrl.t('settings.item_size'));
    const sizeSection = caps.showSizeSlider !== false
        ? `<div style="margin-bottom:8px;">
            <div class="liveux-fm-row-between" style="margin-bottom:4px;">
                <span class="liveux-fm-section-label">${sizeLabel}</span>
                <span class="liveux-fm-mono liveux-fm-muted" style="font-size:0.68rem;" data-${C}-target="itemSizeLabel">${itemPx}px</span>
            </div>
            <div class="liveux-fm-row-sm">
                <input type="range" class="liveux-fm-range liveux-fm-grow" min="96" max="320" step="4" value="${itemPx}" aria-label="${escA(ctrl.t('settings.item_size'))}" data-${C}-target="itemSizeSlider" data-action="input->${C}#onItemSizeInput">
            </div>
        </div>`
        : '';
    const treeLineToggle = caps.showFolderTree !== false
        ? `<label class="liveux-fm-toggle-row"><span>${esc(ctrl.t('settings.tree_lines'))}</span><input class="liveux-fm-checkbox" type="checkbox" data-action="change->${C}#toggleTreeLines"${ctrl.treeLinesValue !== false ? ' checked' : ''}></label>`
        : '';
    const q = ctrl._lastQuota || ctrl.initialQuotaValue || null;
    const quotaBadge = (caps.showQuota !== false && q && q.enabled)
        ? `${esc(ctrl.formatNumber(Math.min(100, Math.max(0, Number(q.percent) || 0))))}%`
        : esc(ctrl.t('ui.stats'));
    const quotaSection = caps.showQuotaDetails === true
        ? `<div class="liveux-fm-ctx-sep"></div><div style="margin:4px 0;">
            <button type="button" class="liveux-fm-ctx-item is-between" data-action="${C}#openQuotaDetailsModal">
                <span class="liveux-fm-row-sm">${quotaIcon} <span>${esc(ctrl.t('quota.details_title'))}</span></span>
                <span class="liveux-fm-muted liveux-fm-mono" style="font-size:0.65rem;" data-${C}-target="settingsQuotaBadge">${quotaBadge}</span>
            </button>
        </div>`
        : '';
    let cacheSection = '';
    if (caps.clearCache === true) {
        const perfText = (ctrl._lastPerfBadge && typeof ctrl.formatPerfBadgeText === 'function')
            ? ctrl.formatPerfBadgeText(ctrl._lastPerfBadge)
            : (ctrl._lastPerfBadge
                ? `${ctrl.t(ctrl._lastPerfBadge.fromCache ? 'ui.cache_hit' : 'ui.cache_disk')} • ${ctrl._lastPerfBadge.durationMs}ms`
                : (ctrl._lastPerfBadgeText || pop.dataset?.initialPerf || ''));
        const thumbFmt = pop.dataset?.thumbFormat || '';
        const cacheBtns = [];
        if (caps.cacheEnabled !== false) {
            cacheBtns.push(`<button type="button" class="liveux-fm-ctx-item is-between" data-action="${C}#clearCache" data-scope="dir"><span>${esc(ctrl.t('settings.cache_dir'))}</span><span class="liveux-fm-muted liveux-fm-mono" style="font-size:0.65rem;">${esc(ctrl.t('ui.cache_tag'))}</span></button>`);
            cacheBtns.push(`<button type="button" class="liveux-fm-ctx-item is-between" data-action="${C}#clearCache" data-scope="profile"><span>${esc(ctrl.t('settings.cache_profile'))}</span><span class="liveux-fm-muted liveux-fm-mono" style="font-size:0.65rem;">${esc(ctrl.t('filters.all'))}</span></button>`);
        }
        if (ctrl.thumbnailsEnabledValue !== false && thumbFmt) {
            cacheBtns.push(`<button type="button" class="liveux-fm-ctx-item is-between" data-action="${C}#clearCache" data-scope="thumbs"><span>${esc(ctrl.t('settings.cache_thumbs'))}</span><span class="liveux-fm-muted liveux-fm-mono" style="font-size:0.65rem;">${esc(thumbFmt)}</span></button>`);
        }
        if (cacheBtns.length > 0) {
            cacheSection = `<div class="liveux-fm-ctx-sep"></div>
                <div class="liveux-fm-row-between" style="margin:6px 0;">
                    <span class="liveux-fm-section-label">${esc(ctrl.t('settings.cache_title'))}</span>
                    <span class="liveux-fm-mono" style="font-size:0.68rem;color:var(--liveux-fm-success);" data-${C}-target="settingsCachePill">${esc(perfText)}</span>
                </div>
                <div class="liveux-fm-stack" style="gap:2px;margin-bottom:4px;">${cacheBtns.join('')}</div>`;
        }
    }
    const shortcutsSection = ctrl.keyboardShortcutsValue !== false
        ? `<div class="liveux-fm-ctx-sep"></div><div style="margin:4px 0;">
            <button type="button" class="liveux-fm-ctx-item is-between" data-action="${C}#openShortcutsModal">
                <span>${esc(ctrl.t('shortcuts.title'))}</span><kbd class="liveux-fm-kbd">?</kbd>
            </button>
        </div>`
        : '';

    pop.innerHTML = `<div class="liveux-fm-row-between" style="margin-bottom:8px;">
        <span class="liveux-fm-section-label">${esc(ctrl.t('settings.color_scheme'))}</span>
        <div class="liveux-fm-segmented" data-${C}-target="colorSchemeButtons">
            <button type="button" class="${scheme === 'auto' ? 'is-active' : ''}" aria-pressed="${scheme === 'auto' ? 'true' : 'false'}" data-scheme="auto" data-action="${C}#setColorScheme" title="${escA(ctrl.t('settings.color_scheme_auto'))}">${schemeAuto}</button>
            <button type="button" class="${scheme === 'light' ? 'is-active' : ''}" aria-pressed="${scheme === 'light' ? 'true' : 'false'}" data-scheme="light" data-action="${C}#setColorScheme" title="${schemeLight}" aria-label="${schemeLight}">${sunIcon}</button>
            <button type="button" class="${scheme === 'dark' ? 'is-active' : ''}" aria-pressed="${scheme === 'dark' ? 'true' : 'false'}" data-scheme="dark" data-action="${C}#setColorScheme" title="${schemeDark}" aria-label="${schemeDark}">${moonIcon}</button>
        </div>
    </div>
    <div class="liveux-fm-row-between" style="margin-bottom:8px;">
        <span class="liveux-fm-section-label">${esc(ctrl.t('settings.folder_style'))}</span>
        <div class="liveux-fm-segmented" data-${C}-target="folderStyleButtons">
            <button type="button" class="${fStyle === 'tile' ? 'is-active' : ''}" aria-pressed="${fStyle === 'tile' ? 'true' : 'false'}" data-folder-style="tile" data-action="${C}#setFolderStyle">${esc(ctrl.t('settings.folder_style_tile'))}</button>
            <button type="button" class="${fStyle === 'card' ? 'is-active' : ''}" aria-pressed="${fStyle === 'card' ? 'true' : 'false'}" data-folder-style="card" data-action="${C}#setFolderStyle">${esc(ctrl.t('settings.folder_style_card'))}</button>
        </div>
    </div>
    ${sizeSection}
    <div class="liveux-fm-stack" style="gap:4px;margin:4px 0 6px;">
        ${treeLineToggle}
        <label class="liveux-fm-toggle-row"><span>${esc(ctrl.t('settings.thumbnails'))}</span><input class="liveux-fm-checkbox" type="checkbox" data-action="change->${C}#toggleThumbnails"${ctrl.thumbnailsEnabledValue !== false ? ' checked' : ''}></label>
    </div>
    ${quotaSection}
    ${cacheSection}
    ${shortcutsSection}
    <div class="liveux-fm-ctx-sep"></div>
    <div class="liveux-fm-row" style="margin-top:8px;">
        <a href="https://github.com/LiveUX/FileManagerBundle" target="_blank" rel="noopener noreferrer" class="liveux-fm-btn liveux-fm-grow" style="font-size:0.72rem;padding:4px 8px;">${esc(ctrl.t('settings.github'))} ↗</a>
        <button type="button" class="liveux-fm-btn liveux-fm-grow" style="font-size:0.72rem;padding:4px 8px;" data-action="${C}#openAbout">${esc(ctrl.t('settings.about'))}</button>
    </div>`;
    if (pop.dataset) {
        pop.dataset.fmSettingsBuilt = '1';
    }
}

export function openSettingsPopover(ctrl, trigger) {
    if (!ctrl.hasSettingsPopoverTarget) {
        return;
    }
    const pop = ctrl.settingsPopoverTarget;
    if (pop.dataset?.fmSettingsBuilt !== '1' && (pop.childElementCount || 0) === 0) {
        populateSettingsPopover(ctrl);
    }
    pop.classList.add('is-open');
    pop.hidden = false;
    trigger?.setAttribute?.('aria-expanded', 'true');
}

export function openShortcutsModal(ctrl) {
    ctrl.closeSettingsPopover();
    ctrl.openModal(`⌨️ ${ctrl.t('shortcuts.title')}`, buildShortcutsHtml(ctrl));
    ctrl.modalBodyTarget?.querySelector?.('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
}

export function openAbout(ctrl) {
    ctrl.closeSettingsPopover();
    ctrl.openModal(ctrl.t('settings.about'), buildAboutHtml(ctrl));
    ctrl.modalBodyTarget?.querySelector?.('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
}

export function onItemSizeInput(ctrl, val) {
    if (Number.isNaN(val)) {
        return;
    }
    ctrl.activeItemSize = Math.max(96, Math.min(320, val));
    if (typeof requestAnimationFrame === 'function') {
        if (ctrl._itemSizeRaf === null) {
            ctrl._itemSizeRaf = requestAnimationFrame(() => {
                ctrl._itemSizeRaf = null;
                if (!ctrl.isDisconnected) {
                    ctrl.syncItemSizeUi();
                }
            });
        }
    } else {
        ctrl.syncItemSizeUi();
    }
    clearTimeout(ctrl._itemSizeSaveTimer);
    const sizeProfileKey = ctrl.profileValue || 'default';
    ctrl._itemSizeSaveTimer = setTimeout(() => {
        ctrl._itemSizeSaveTimer = null;
        try {
            localStorage.setItem(`liveux_fm_item_size:${sizeProfileKey}`, String(ctrl.activeItemSize));
        } catch (_) { }
    }, 200);
}

export function setFolderStyle(ctrl, style) {
    const next = style === 'card' ? 'card' : 'tile';
    ctrl.activeFolderStyle = next;
    ctrl.syncFolderStyleUi();
    try {
        localStorage.setItem(`liveux_fm_folder_style:${ctrl.profileValue || 'default'}`, next);
    } catch (_) { }
    if (!ctrl.trashMode && !ctrl.navRollbackBase && ctrl.viewModeValue !== 'list') {
        ctrl.applyClientView();
    }
    if (next === 'card' && !ctrl.getI18n?.()?.['empty.folder_label'] && (ctrl.i18nUrlValue || '').trim() !== '' && typeof ctrl.ensureFullI18nLoaded === 'function') {
        ctrl.ensureFullI18nLoaded().then(() => {
            if (!ctrl.isDisconnected && !ctrl.trashMode && !ctrl.navRollbackBase && ctrl.activeFolderStyle === 'card') {
                ctrl.applyClientView();
            }
        }).catch(() => {});
    }
}

export function setColorScheme(ctrl, raw) {
    const next = (raw === 'light' || raw === 'dark') ? raw : 'auto';
    ctrl.activeColorScheme = next;
    ctrl.syncColorSchemeUi();
    try {
        localStorage.setItem(`liveux_fm_color_scheme:${ctrl.profileValue || 'default'}`, next);
    } catch (_) { }
}

export function toggleTreeLines(ctrl, checked) {
    ctrl.treeLinesValue = Boolean(checked);
    if (ctrl.hasTreeTarget) {
        ctrl.treeTarget.setAttribute('data-tree-lines', ctrl.treeLinesValue ? 'true' : 'false');
    }
}

export function toggleThumbnails(ctrl, checked) {
    ctrl.thumbnailsEnabledValue = Boolean(checked);
    if (!ctrl.trashMode && !ctrl.navRollbackBase) {
        ctrl.applyClientView();
    }
    if (
        ctrl.hasInspectorTarget
        && ctrl.inspectorModeValue !== 'hidden'
        && ((ctrl.selectedMap?.size || 0) > 0 || !ctrl.isInspectorHidden?.())
    ) {
        ctrl.renderInspector?.();
    }
}
