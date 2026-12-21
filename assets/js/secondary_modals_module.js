/**
 * Lazy-loaded Secondary Modals module for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/secondary_modals_module.js')` when the user
 * opens Quota Details, Folder Customization, File Metadata, or Signed Share Link modals,
 * keeping initial browser_controller.js bundle payload lean.
 */

let folderBadgesModulePromise = null;
function modalFieldId(ctrl, base) {
    const token = typeof ctrl?.dragInstanceToken === 'string' && ctrl.dragInstanceToken !== ''
        ? ctrl.dragInstanceToken.replace(/[^a-zA-Z0-9_-]/g, '')
        : '';
    return token ? `${base}-${token}` : base;
}

function loadFolderBadgesModule() {
    if (!folderBadgesModulePromise) {
        folderBadgesModulePromise = import('./folder_badges_module.js').catch((err) => {
            folderBadgesModulePromise = null;
            throw err;
        });
    }
    return folderBadgesModulePromise;
}

const FOLDER_COLORS = [
    { key: 'blue', value: '#2563eb' },
    { key: 'sky', value: '#0284c7' },
    { key: 'cyan', value: '#0891b2' },
    { key: 'teal', value: '#0d9488' },
    { key: 'emerald', value: '#059669' },
    { key: 'green', value: '#16a34a' },
    { key: 'lime', value: '#65a30d' },
    { key: 'amber', value: '#d97706' },
    { key: 'orange', value: '#ea580c' },
    { key: 'red', value: '#dc2626' },
    { key: 'rose', value: '#e11d48' },
    { key: 'pink', value: '#db2777' },
    { key: 'fuchsia', value: '#c026d3' },
    { key: 'purple', value: '#9333ea' },
    { key: 'violet', value: '#7c3aed' },
    { key: 'indigo', value: '#4f46e5' },
    { key: 'slate', value: '#475569' },
    { key: 'charcoal', value: '#1e293b' },
];

export async function openQuotaDetailsModal(ctrl) {
    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    if (caps.showQuota === false || caps.showQuotaDetails === false) {
        return;
    }
    ctrl.closeSettingsPopover();

    ctrl.openModal(ctrl.t('quota.details_title'), `
        <div class="liveux-fm-modal-body">
            <div class="liveux-fm-usage-loading">
                <span class="liveux-fm-spinner liveux-fm-spinner-xs" aria-hidden="true"></span>
                <span>${ctrl.escapeHtml(ctrl.t('preview.loading'))}</span>
            </div>
        </div>
        <div class="liveux-fm-modal-footer">
            <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.close'))}</button>
        </div>
    `);
    if (ctrl.hasModalBodyTarget === false || !ctrl.modalBodyTarget) {
        return;
    }
    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
    const loadingNode = ctrl.modalBodyTarget.querySelector('.liveux-fm-usage-loading');

    const sourceVolume = ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue;
    const signal = ctrl.createModalActionSignal?.();
    const data = await ctrl.callActionJson('quotaDetails', { profile: sourceProfile, volume: sourceVolume }, { silent: true, signal });
    if (
        ctrl.isDisconnected
        || !ctrl.isModalOpen()
        || !loadingNode
        || ctrl.hasModalBodyTarget === false
        || !ctrl.modalBodyTarget?.contains(loadingNode)
        || ctrl.volumeValue !== sourceVolume
        || ctrl.profileValue !== sourceProfile
    ) {
        return;
    }

    if (!data) {
        ctrl.modalBodyTarget.innerHTML = `
            <div class="liveux-fm-modal-body">
                <p class="liveux-fm-muted liveux-fm-text-sm" style="margin: 0;">${ctrl.escapeHtml(ctrl.t('errors.load_dir'))}</p>
            </div>
            <div class="liveux-fm-modal-footer">
                <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.close'))}</button>
            </div>`;
        const closeBtn = ctrl.modalBodyTarget.querySelector('[data-fm-cancel]');
        closeBtn?.addEventListener('click', () => ctrl.closeModal());
        closeBtn?.focus?.({ preventScroll: true });
        return;
    }

    if (data.summary) {
        ctrl.renderQuota(data.summary);
    }

    ctrl.modalBodyTarget.innerHTML = renderQuotaDetailsHtml(ctrl, data);
    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
    ctrl.modalBodyTarget.querySelectorAll('[data-quota-nav]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const targetPath = btn.dataset.quotaNav || '';
            ctrl.closeModal();
            if (ctrl.isMobileSidebarOpen?.()) {
                ctrl.closeMobileSidebar();
            }
            ctrl.navigateTo(targetPath, sourceVolume);
        });
    });
    const firstFocusable = ctrl.modalBodyTarget.querySelector('button:not([disabled]), [tabindex="0"]');
    firstFocusable?.focus?.({ preventScroll: true });
}

export function renderQuotaDetailsHtml(ctrl, data) {
    const summary = data.summary || {};
    const counts = data.counts || {};
    const categories = Array.isArray(data.categories) ? data.categories : [];
    const topFolders = Array.isArray(data.topFolders) ? data.topFolders : [];
    const largestFiles = Array.isArray(data.largestFiles) ? data.largestFiles : [];
    const enabled = Boolean(summary.enabled);
    const pct = Math.min(100, Math.max(0, Number(summary.percent) || 0));
    const fmtBytesOr = (bytes, fallback = '0 B') => (typeof bytes === 'number' ? ctrl.formatBytes(bytes) : (fallback || '0 B'));
    const usedSummaryFmt = fmtBytesOr(summary.usedBytes, summary.usedFormatted);
    const remSummaryFmt = fmtBytesOr(summary.remainingBytes, summary.remainingFormatted);
    const maxSummaryFmt = typeof summary.maxBytes === 'number' && summary.maxBytes > 0
        ? ctrl.formatBytes(summary.maxBytes)
        : (summary.maxFormatted || '');
    const trashBytesFmt = fmtBytesOr(counts.trashBytes, counts.trashFormatted);

    const catColors = {
        image: '#2563eb',
        video: '#9333ea',
        doc: '#0d9488',
        archive: '#d97706',
        other: '#64748b',
        trash: '#dc2626',
    };
    const catLabels = {
        image: ctrl.t('quota.cat_image'),
        video: ctrl.t('quota.cat_video'),
        doc: ctrl.t('quota.cat_doc'),
        archive: ctrl.t('quota.cat_archive'),
        other: ctrl.t('quota.cat_other'),
    };

    const segments = [];
    for (const cat of categories) {
        const p = Math.max(0, Math.min(100, Number(cat.percent) || 0));
        if (p > 0) {
            const color = (Object.prototype.hasOwnProperty.call(catColors, cat.key) ? catColors[cat.key] : '#64748b');
            const lbl = (Object.prototype.hasOwnProperty.call(catLabels, cat.key) ? catLabels[cat.key] : cat.key);
            const catFmt = fmtBytesOr(cat.bytes, cat.formatted);
            segments.push(`<span class="liveux-fm-quota-seg" style="width:${p}%;background:${color};" title="${ctrl.escapeAttr(`${lbl}: ${catFmt} (${p}%)`)}"></span>`);
        }
    }
    const trashPct = Math.max(0, Math.min(100, Number(counts.trashPercent) || 0));
    if (trashPct > 0) {
        segments.push(`<span class="liveux-fm-quota-seg" style="width:${trashPct}%;background:${catColors.trash};" title="${ctrl.escapeAttr(`${ctrl.t('quota.trash_usage')}: ${trashBytesFmt}`)}"></span>`);
    }

    const legendHtml = categories.map((cat) => {
        const color = (Object.prototype.hasOwnProperty.call(catColors, cat.key) ? catColors[cat.key] : '#64748b');
        const lbl = (Object.prototype.hasOwnProperty.call(catLabels, cat.key) ? catLabels[cat.key] : cat.key);
        const catFmt = fmtBytesOr(cat.bytes, cat.formatted);
        return `<div class="liveux-fm-quota-cat">
            <span class="liveux-fm-quota-dot" style="background:${color};"></span>
            <span class="liveux-fm-truncate">${ctrl.escapeHtml(lbl)}</span>
            <span class="liveux-fm-mono liveux-fm-muted">${ctrl.escapeHtml(catFmt)}</span>
            <span class="liveux-fm-quota-cnt" dir="ltr">(${ctrl.escapeHtml(ctrl.formatNumber(Number(cat.count) || 0))})</span>
        </div>`;
    }).join('');

    const trashRow = (Number(counts.trashBytes) || 0) > 0
        ? `<div class="liveux-fm-quota-cat">
            <span class="liveux-fm-quota-dot" style="background:${catColors.trash};"></span>
            <span class="liveux-fm-truncate">${ctrl.escapeHtml(ctrl.t('quota.trash_usage'))}</span>
            <span class="liveux-fm-mono liveux-fm-muted">${ctrl.escapeHtml(trashBytesFmt)}</span>
            <span class="liveux-fm-quota-cnt" dir="ltr">(${ctrl.escapeHtml(ctrl.formatNumber(Number(counts.trashFiles) || 0))})</span>
        </div>`
        : '';

    const foldersHtml = topFolders.length > 0
        ? topFolders.map((f) => {
            const label = f.path ? `/${f.path}` : ctrl.t('quota.root_folder');
            const dirAttr = f.path ? ' dir="ltr"' : '';
            const fFmt = fmtBytesOr(f.bytes, f.formatted);
            return `<button type="button" class="liveux-fm-quota-row" data-quota-nav="${ctrl.escapeAttr(f.path || '')}">
                <span class="liveux-fm-truncate liveux-fm-strong"${dirAttr}>${ctrl.escapeHtml(label)}</span>
                <span class="liveux-fm-row-sm liveux-fm-shrink-0">
                    <span class="liveux-fm-muted liveux-fm-text-xs" dir="ltr">${ctrl.escapeHtml(ctrl.formatNumber(Number(f.fileCount) || 0))}</span>
                    <span class="liveux-fm-mono">${ctrl.escapeHtml(fFmt)}</span>
                </span>
            </button>`;
        }).join('')
        : `<div class="liveux-fm-muted liveux-fm-text-xs">${ctrl.escapeHtml(ctrl.t('quota.empty_storage'))}</div>`;

    const filesHtml = largestFiles.length > 0
        ? largestFiles.map((f) => `<button type="button" class="liveux-fm-quota-row" data-quota-nav="${ctrl.escapeAttr(f.folder || '')}" title="${ctrl.escapeAttr(f.path || '')}">
                <span class="liveux-fm-truncate">${ctrl.escapeHtml(f.name || '')}</span>
                <span class="liveux-fm-mono liveux-fm-shrink-0">${ctrl.escapeHtml(fmtBytesOr(f.bytes, f.formatted))}</span>
            </button>`).join('')
        : `<div class="liveux-fm-muted liveux-fm-text-xs">${ctrl.escapeHtml(ctrl.t('quota.empty_storage'))}</div>`;

    const limitDisplay = enabled ? `${remSummaryFmt} / ${maxSummaryFmt}` : ctrl.t('quota.unlimited');
    const cappedHtml = data.capped === true
        ? `<div class="liveux-fm-muted liveux-fm-text-xs" style="margin-top:8px;">${ctrl.escapeHtml(ctrl.t('quota.capped_notice'))}</div>`
        : '';

    return `
        <div class="liveux-fm-modal-body liveux-fm-quota-modal-body">
            <div class="liveux-fm-quota-stats">
                <div class="liveux-fm-quota-stat">
                    <span class="liveux-fm-muted liveux-fm-text-xs">${ctrl.escapeHtml(ctrl.t('quota.used'))}</span>
                    <strong class="liveux-fm-mono" dir="ltr">${ctrl.escapeHtml(usedSummaryFmt)}${enabled ? ` (${ctrl.escapeHtml(ctrl.formatNumber(pct))}%)` : ''}</strong>
                </div>
                <div class="liveux-fm-quota-stat">
                    <span class="liveux-fm-muted liveux-fm-text-xs">${ctrl.escapeHtml(ctrl.t('quota.remaining'))}</span>
                    <strong class="liveux-fm-mono" dir="ltr">${ctrl.escapeHtml(limitDisplay)}</strong>
                </div>
                <div class="liveux-fm-quota-stat">
                    <span class="liveux-fm-muted liveux-fm-text-xs">${ctrl.escapeHtml(ctrl.t('quota.files_folders'))}</span>
                    <strong class="liveux-fm-mono" dir="ltr">${ctrl.escapeHtml(ctrl.formatNumber(Number(counts.files) || 0))} / ${ctrl.escapeHtml(ctrl.formatNumber(Number(counts.folders) || 0))}</strong>
                </div>
            </div>

            <div class="liveux-fm-quota-stacked" role="group" aria-label="${ctrl.escapeAttr(ctrl.t('quota.by_type'))}">${segments.join('')}</div>
            <div class="liveux-fm-quota-legend">${legendHtml}${trashRow}</div>

            <div class="liveux-fm-quota-cols">
                <div class="liveux-fm-quota-col">
                    <div class="liveux-fm-section-label" style="margin-bottom:6px;">${ctrl.escapeHtml(ctrl.t('quota.top_folders'))}</div>
                    <div class="liveux-fm-quota-list">${foldersHtml}</div>
                </div>
                <div class="liveux-fm-quota-col">
                    <div class="liveux-fm-section-label" style="margin-bottom:6px;">${ctrl.escapeHtml(ctrl.t('quota.largest_files'))}</div>
                    <div class="liveux-fm-quota-list">${filesHtml}</div>
                </div>
            </div>
            ${cappedHtml}
        </div>
        <div class="liveux-fm-modal-footer">
            <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.close'))}</button>
        </div>
    `;
}

export async function openFolderColorModal(ctrl, path, name, currentColor, currentIcon = '', targetVolume = null) {
    const sourceVolume = typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const modalToken = ctrl._modalOpenToken;
    const startNav = ctrl.navToken;
    let badgePaths = {};
    let renderBadgeSvg = () => '';
    try {
        const mod = await loadFolderBadgesModule();
        if (ctrl.isDisconnected || ctrl._modalOpenToken !== modalToken || ctrl.navToken !== startNav || (ctrl.profileValue || '') !== sourceProfile) {
            return;
        }
        badgePaths = mod?.BUILTIN_FOLDER_BADGE_PATHS || {};
        renderBadgeSvg = mod?.renderBuiltinFolderBadgeSvg || (() => '');
    } catch (_) {
        if (ctrl.isDisconnected || ctrl._modalOpenToken !== modalToken || ctrl.navToken !== startNav || (ctrl.profileValue || '') !== sourceProfile) {
            return;
        }
    }
    ctrl.registerFolderBadgeFallbacks?.(badgePaths);
    let pickedColor = ctrl.sanitizeHexColor(currentColor);
    let pickedIcon = typeof currentIcon === 'string' && /^[a-zA-Z0-9_-]{1,32}$/.test(currentIcon.trim())
        ? currentIcon.trim()
        : '';
    const iconSet = ctrl.getIconSet?.() ?? ctrl.iconSetValue ?? {};
    const defaultFolderColor = ctrl.sanitizeHexColor(iconSet.defaultFolderColor) || '#2563eb';
    const previewColor = pickedColor || defaultFolderColor;
    const customBadges = iconSet.badges && typeof iconSet.badges === 'object'
        ? iconSet.badges
        : {};
    const badgeKeys = Array.from(new Set([...Object.keys(badgePaths), ...Object.keys(customBadges)]));

    const swatches = FOLDER_COLORS.map((c) => {
        const isActive = pickedColor.toLowerCase() === c.value.toLowerCase();
        const colorLabel = ctrl.t(`colors.${c.key}`);
        const ariaLabel = ctrl.escapeAttr(`${colorLabel} (${c.value})`);
        return `<button type="button"
            title="${ariaLabel}"
            aria-label="${ariaLabel}"
            aria-pressed="${isActive ? 'true' : 'false'}"
            data-pick-color="${c.value}"
            style="width:28px;height:28px;border-radius:999px;background:${c.value};border:2px solid ${isActive ? '#0f172a' : 'transparent'};box-shadow:${isActive ? '0 0 0 2px #ffffff inset' : '0 1px 2px rgba(0,0,0,0.12)'};cursor:pointer;display:inline-flex;align-items:center;justify-content:center;color:#ffffff;font-size:0.72rem;">
            ${isActive ? '✓' : ''}
        </button>`;
    }).join('');

    const iconGridHtml = badgeKeys.length > 0
        ? `<div class="liveux-fm-folder-icon-section">
            <div class="liveux-fm-muted liveux-fm-text-sm" style="margin-bottom: 6px;">${ctrl.escapeHtml(ctrl.t('modals.folder_icon_label'))}</div>
            <div class="liveux-fm-icon-picker-grid" data-folder-icon-grid>
                <button type="button" class="liveux-fm-icon-pick-btn ${pickedIcon === '' ? 'is-active' : ''}" data-pick-icon="" title="${ctrl.escapeAttr(ctrl.t('modals.folder_icon_none'))}" aria-label="${ctrl.escapeAttr(ctrl.t('modals.folder_icon_none'))}" aria-pressed="${pickedIcon === '' ? 'true' : 'false'}">—</button>
                ${badgeKeys.map((k) => {
            const customRaw = Object.prototype.hasOwnProperty.call(customBadges, k) ? customBadges[k] : '';
            const svg = customRaw ? ctrl.sanitizeInlineSvg(customRaw, 15) : renderBadgeSvg(k, 15);
            if (!svg) {
                return '';
            }
            const safeKey = ctrl.escapeAttr(k);
            return `<button type="button" class="liveux-fm-icon-pick-btn ${pickedIcon === k ? 'is-active' : ''}" data-pick-icon="${safeKey}" title="${safeKey}" aria-label="${safeKey}" aria-pressed="${pickedIcon === k ? 'true' : 'false'}">${svg}</button>`;
        }).join('')}
            </div>
        </div>`
        : '';

    const colorHexId = modalFieldId(ctrl, 'liveux-fm-folder-color-hex');
    const colorNativeId = modalFieldId(ctrl, 'liveux-fm-folder-color-native');

    ctrl.openModal(ctrl.t('actions.customize'), `
        <div class="liveux-fm-modal-body">
            <div class="liveux-fm-color-preview">
                <div data-color-preview-svg>${ctrl.renderFolderSvg(36, previewColor, false, pickedIcon || null)}</div>
                <div class="liveux-fm-minw-0">
                    <div class="liveux-fm-strong liveux-fm-truncate liveux-fm-text-sm">${ctrl.escapeHtml(name)}</div>
                    <div class="liveux-fm-muted liveux-fm-mono" dir="ltr" style="font-size:0.7rem;" data-color-preview-hex>${ctrl.escapeHtml(pickedColor || ctrl.t('modals.color_default_label'))}</div>
                </div>
            </div>

            <div class="liveux-fm-muted liveux-fm-text-sm" style="margin-bottom: 8px;">${ctrl.escapeHtml(ctrl.t('modals.color_palette'))}</div>
            <div class="liveux-fm-swatches" data-color-swatches>${swatches}</div>

            <div class="liveux-fm-row liveux-fm-row-wrap" style="padding-top: 10px; border-top: 1px solid var(--liveux-fm-border);">
                <label class="liveux-fm-muted liveux-fm-text-sm" for="${colorHexId}">${ctrl.escapeHtml(ctrl.t('modals.color_custom'))}:</label>
                <input type="color" id="${colorNativeId}" class="liveux-fm-color-input" aria-label="${ctrl.escapeAttr(ctrl.t('modals.color_custom'))}" value="${ctrl.escapeAttr(previewColor)}" data-color-native>
                <input type="text" id="${colorHexId}" dir="ltr" class="liveux-fm-input liveux-fm-mono" value="${ctrl.escapeAttr(pickedColor)}" placeholder="#2563eb" maxlength="7" data-color-hex style="width:92px;height:28px;font-size:0.74rem;">
                <button type="button" class="liveux-fm-btn-link" style="margin-inline-start: auto; color: var(--liveux-fm-text-muted);" data-color-reset>${ctrl.escapeHtml(ctrl.t('actions.reset_default'))}</button>
            </div>

            ${iconGridHtml}
        </div>
        <div class="liveux-fm-modal-footer">
            <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
            <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-color-save>${ctrl.escapeHtml(ctrl.t('actions.save'))}</button>
        </div>
    `);
    if (ctrl.hasModalBodyTarget === false || !ctrl.modalBodyTarget) {
        return;
    }

    const previewSvg = ctrl.modalBodyTarget.querySelector('[data-color-preview-svg]');
    const previewHex = ctrl.modalBodyTarget.querySelector('[data-color-preview-hex]');
    const nativeInput = ctrl.modalBodyTarget.querySelector('[data-color-native]');
    const hexInput = ctrl.modalBodyTarget.querySelector('[data-color-hex]');
    const swatchBtns = Array.from(ctrl.modalBodyTarget.querySelectorAll('[data-pick-color]'));
    const iconBtns = Array.from(ctrl.modalBodyTarget.querySelectorAll('[data-pick-icon]'));
    const swatchByColor = new Map();
    let activeColorBtn = null;
    for (const b of swatchBtns) {
        const key = (b.dataset.pickColor || '').toLowerCase();
        if (key) {
            swatchByColor.set(key, b);
            if (pickedColor && key === pickedColor.toLowerCase()) {
                activeColorBtn = b;
            }
        }
    }
    const iconByKey = new Map();
    let activeIconBtn = null;
    for (const b of iconBtns) {
        const key = b.dataset.pickIcon || '';
        iconByKey.set(key, b);
        if (key === pickedIcon) {
            activeIconBtn = b;
        }
    }

    const syncPreview = (val, nextIcon = pickedIcon) => {
        pickedColor = val;
        pickedIcon = nextIcon;
        const effective = val || defaultFolderColor;
        if (previewSvg) {
            previewSvg.innerHTML = ctrl.renderFolderSvg(36, effective, false, pickedIcon || null);
        }
        if (previewHex) {
            const iconSuffix = pickedIcon ? ` • ${pickedIcon}` : '';
            previewHex.textContent = `${val || ctrl.t('modals.color_default_label')}${iconSuffix}`;
        }
        if (nativeInput && /^#[0-9a-f]{6}$/i.test(effective)) {
            nativeInput.value = effective;
        }
        if (hexInput && document.activeElement !== hexInput) {
            hexInput.value = val;
        }
        const nextColorBtn = val ? (swatchByColor.get(val.toLowerCase()) || null) : null;
        if (activeColorBtn && activeColorBtn !== nextColorBtn) {
            activeColorBtn.style.borderColor = 'transparent';
            activeColorBtn.style.boxShadow = '0 1px 2px rgba(0,0,0,0.12)';
            activeColorBtn.textContent = '';
            activeColorBtn.setAttribute('aria-pressed', 'false');
        }
        if (nextColorBtn) {
            nextColorBtn.style.borderColor = '#0f172a';
            nextColorBtn.style.boxShadow = '0 0 0 2px #ffffff inset';
            nextColorBtn.textContent = '✓';
            nextColorBtn.setAttribute('aria-pressed', 'true');
        }
        activeColorBtn = nextColorBtn;
        const nextIconBtn = iconByKey.get(pickedIcon) || null;
        if (activeIconBtn && activeIconBtn !== nextIconBtn) {
            activeIconBtn.classList.remove('is-active');
            activeIconBtn.setAttribute('aria-pressed', 'false');
        }
        if (nextIconBtn) {
            nextIconBtn.classList.add('is-active');
            nextIconBtn.setAttribute('aria-pressed', 'true');
        }
        activeIconBtn = nextIconBtn;
    };

    swatchBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            ctrl.cancelScheduledRender?.('_colorPreviewRaf');
            pendingNativeColor = null;
            hexInput?.removeAttribute('aria-invalid');
            syncPreview(btn.dataset.pickColor || '', pickedIcon);
        });
    });
    iconBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            ctrl.cancelScheduledRender?.('_colorPreviewRaf');
            if (pendingNativeColor !== null) {
                pickedColor = pendingNativeColor;
                pendingNativeColor = null;
            }
            if (hexInput?.getAttribute?.('aria-invalid') === 'true') {
                const preservedHex = hexInput.value;
                syncPreview(pickedColor, btn.dataset.pickIcon || '');
                hexInput.value = preservedHex;
                hexInput.setAttribute('aria-invalid', 'true');
            } else {
                syncPreview(pickedColor, btn.dataset.pickIcon || '');
            }
        });
    });
    let pendingNativeColor = null;
    nativeInput?.addEventListener('input', (e) => {
        const nextVal = e.target.value;
        pendingNativeColor = nextVal;
        hexInput?.removeAttribute('aria-invalid');
        if (typeof ctrl.scheduleCoalescedRender === 'function') {
            ctrl.scheduleCoalescedRender('_colorPreviewRaf', () => {
                pendingNativeColor = null;
                if (!previewSvg || previewSvg.isConnected !== false) {
                    syncPreview(nextVal, pickedIcon);
                }
            });
        } else {
            pendingNativeColor = null;
            syncPreview(nextVal, pickedIcon);
        }
    });
    const normalizeHexInput = (raw) => {
        const v = String(raw || '').trim();
        if (v === '') {
            return '';
        }
        if (/^#[0-9a-f]{6}$/i.test(v)) {
            return v.toLowerCase();
        }
        const shortMatch = v.match(/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i);
        if (shortMatch) {
            return `#${shortMatch[1]}${shortMatch[1]}${shortMatch[2]}${shortMatch[2]}${shortMatch[3]}${shortMatch[3]}`.toLowerCase();
        }
        return null;
    };
    hexInput?.addEventListener('input', (e) => {
        const normalized = normalizeHexInput(e.target.value);
        if (normalized !== null) {
            hexInput.removeAttribute('aria-invalid');
            ctrl.cancelScheduledRender?.('_colorPreviewRaf');
            pendingNativeColor = null;
            syncPreview(normalized, pickedIcon);
        } else {
            ctrl.cancelScheduledRender?.('_colorPreviewRaf');
            pendingNativeColor = null;
            hexInput.setAttribute('aria-invalid', 'true');
        }
    });
    ctrl.modalBodyTarget.querySelector('[data-color-reset]')?.addEventListener('click', () => {
        ctrl.cancelScheduledRender?.('_colorPreviewRaf');
        pendingNativeColor = null;
        hexInput?.removeAttribute('aria-invalid');
        syncPreview('', '');
    });
    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
    ctrl.modalBodyTarget.querySelector('[data-color-save]')?.addEventListener('click', async () => {
        ctrl.cancelScheduledRender?.('_colorPreviewRaf');
        if (pendingNativeColor !== null) {
            const flushedColor = pendingNativeColor;
            pendingNativeColor = null;
            syncPreview(flushedColor, pickedIcon);
        }
        if (hexInput) {
            const normalized = normalizeHexInput(hexInput.value);
            if (normalized === null) {
                hexInput.setAttribute('aria-invalid', 'true');
                hexInput.focus?.({ preventScroll: true });
                return;
            }
            hexInput.removeAttribute('aria-invalid');
            pickedColor = normalized;
        }
        ctrl.closeModal();
        const nextColor = pickedColor || null;
        const nextIcon = pickedIcon || null;
        if (await ctrl.callAction('saveMetadata', { profile: sourceProfile, locale: sourceLocale, path, volume: sourceVolume, color: nextColor, icon: nextIcon })) {
            if ((ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            const parentDir = path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '';
            const dirItems = ctrl.dirCache?.get?.(ctrl.cacheKey(sourceVolume, parentDir));
            if (Array.isArray(dirItems)) {
                const match = dirItems.find((it) => it.kind === 'folder' && it.path === path);
                if (match) {
                    match.color = nextColor;
                    match.icon = nextIcon;
                }
            }
            if (Array.isArray(ctrl.recursiveItems) && sourceVolume === ctrl.volumeValue) {
                const recMatch = ctrl.recursiveItems.find((it) => it.kind === 'folder' && it.path === path);
                if (recMatch) {
                    recMatch.color = nextColor;
                    recMatch.icon = nextIcon;
                }
            }
            const treeItems = ctrl.treeCache?.get?.(sourceVolume);
            if (Array.isArray(treeItems)) {
                const tMatch = treeItems.find((f) => f.path === path);
                if (tMatch) {
                    tMatch.color = nextColor;
                    tMatch.icon = nextIcon;
                }
            }
            if (typeof ctrl.invalidateScope === 'function') {
                ctrl.invalidateScope(sourceVolume, [parentDir], { tree: true, keepDirCache: true, keepTreeCache: true });
                ctrl._viewFilterCache = null;
                if (Array.isArray(treeItems)) {
                    ctrl.persistSessionTree?.(sourceVolume, treeItems, '');
                }
                if (!ctrl.isDisconnected && sourceVolume === ctrl.volumeValue) {
                    const safeColor = ctrl.sanitizeHexColor ? ctrl.sanitizeHexColor(nextColor) : (nextColor || '');
                    const replaceFolderIcon = (container, size) => {
                        const wrap = container?.querySelector?.('.liveux-fm-folder-icon-wrap');
                        if (
                            !wrap
                            || typeof ctrl.renderFolderSvg !== 'function'
                            || typeof document === 'undefined'
                            || typeof document.createElement !== 'function'
                            || typeof wrap.replaceWith !== 'function'
                        ) {
                            return false;
                        }
                        const tpl = document.createElement('template');
                        tpl.innerHTML = ctrl.renderFolderSvg(size, safeColor || null, false, nextIcon || null);
                        wrap.replaceWith(tpl.content);
                        return true;
                    };
                    let treePatched = false;
                    if (ctrl.hasTreeTarget && typeof ctrl.findTreeNodeRow === 'function') {
                        const treeRow = ctrl.findTreeNodeRow(ctrl.treeTarget, sourceVolume, path);
                        if (treeRow) {
                            if (treeRow.dataset) {
                                treeRow.dataset.color = safeColor;
                                treeRow.dataset.icon = nextIcon || '';
                            }
                            treePatched = replaceFolderIcon(treeRow, 15);
                        } else {
                            treePatched = true;
                        }
                        if (ctrl.hasPinnedFoldersTarget) {
                            const pinnedRow = ctrl.findTreeNodeRow(ctrl.pinnedFoldersTarget, sourceVolume, path);
                            if (pinnedRow) {
                                if (pinnedRow.dataset) {
                                    pinnedRow.dataset.color = safeColor;
                                    pinnedRow.dataset.icon = nextIcon || '';
                                }
                                if (!replaceFolderIcon(pinnedRow, 14)) {
                                    treePatched = false;
                                }
                            }
                        }
                    }
                    if (!treePatched) {
                        ctrl.renderSidebarTree(false);
                    }
                    if (!ctrl.trashMode) {
                        const card = ctrl._cardDomByPath?.get?.(path)?.card || null;
                        let contentPatched = false;
                        if (card) {
                            if (card.dataset) {
                                card.dataset.color = safeColor;
                                card.dataset.icon = nextIcon || '';
                            }
                            if (card.classList?.contains?.('liveux-fm-folder-tile') && card.style) {
                                card.style.borderInlineStart = safeColor ? `3px solid ${safeColor}` : '';
                            }
                            const iconSize = card.classList?.contains?.('liveux-fm-folder-card') ? 56 : 22;
                            contentPatched = replaceFolderIcon(card, iconSize);
                        } else if (!ctrl.recursiveItems && parentDir !== (ctrl.pathValue || '')) {
                            contentPatched = true;
                        }
                        if (contentPatched || ctrl.navRollbackBase) {
                            ctrl.renderInspector?.();
                        } else {
                            ctrl.applyClientView();
                        }
                    }
                }
            } else {
                ctrl.invalidateClientCaches();
                if (!ctrl.isDisconnected && !ctrl.trashMode && !ctrl.navRollbackBase && ctrl.volumeValue === sourceVolume) {
                    await ctrl.refreshDirectoryAndTree();
                } else if (!ctrl.isDisconnected && ctrl.trashMode && ctrl.volumeValue === sourceVolume) {
                    await ctrl.refreshFullTree?.(true);
                }
            }
        }
    });
}

export function openFileMetadataModal(ctrl, item) {
    const meta = item.meta || {};
    const isFocalCoord = (v) => (typeof v === 'number' || (typeof v === 'string' && /^[+-]?(?:\d+\.?\d*|\.\d+)$/.test(v.trim()))) && Number.isFinite(Number(v));
    let focal = meta.focalPoint && isFocalCoord(meta.focalPoint.x) && isFocalCoord(meta.focalPoint.y)
        ? { x: ctrl.clampUnit(meta.focalPoint.x), y: ctrl.clampUnit(meta.focalPoint.y) }
        : null;
    const tagsStr = Array.isArray(meta.tags) ? meta.tags.join(', ') : '';
    const rawPreview = ctrl.resolveInlineImageUrl(item);
    const showFocal = Boolean(item.isImage && rawPreview !== '');
    const previewSrc = ctrl.escapeAttr(rawPreview);

    const focalSectionHtml = showFocal
        ? `<div style="margin-bottom: 10px;">
            <div class="liveux-fm-row-between" style="margin-bottom: 4px;">
                <span class="liveux-fm-label" style="margin: 0;">${ctrl.escapeHtml(ctrl.t('modals.focal_point'))}</span>
                <div class="liveux-fm-row-sm">
                    <span class="liveux-fm-mono liveux-fm-muted liveux-fm-text-xs" dir="ltr" data-focal-readout>${focal ? `${ctrl.escapeHtml(ctrl.formatNumber(Math.round(focal.x * 100)))}% × ${ctrl.escapeHtml(ctrl.formatNumber(Math.round(focal.y * 100)))}%` : `${ctrl.escapeHtml(ctrl.formatNumber(50))}% × ${ctrl.escapeHtml(ctrl.formatNumber(50))}%`}</span>
                    <button type="button" class="liveux-fm-btn-link" data-focal-reset>${ctrl.escapeHtml(ctrl.t('modals.focal_point_reset'))}</button>
                </div>
            </div>
            <div style="text-align: center;">
                <div class="liveux-fm-focal-stage" data-focal-stage>
                    <img src="${previewSrc}" alt="${ctrl.escapeAttr(item.name)}" decoding="async">
                    <div class="liveux-fm-focal-dot" data-focal-dot style="left: ${focal ? focal.x * 100 : 50}%; top: ${focal ? focal.y * 100 : 50}%;"></div>
                </div>
            </div>
            <div class="liveux-fm-muted liveux-fm-text-xs" style="margin-top: 4px; text-align: center;">${ctrl.escapeHtml(ctrl.t('modals.focal_point_hint'))}</div>
        </div>`
        : '';

    const canAiEnrich = Boolean((ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue)?.aiEnrich);
    const aiBtnHtml = canAiEnrich
        ? `<button type="button" class="liveux-fm-btn liveux-fm-btn-outline-primary" data-ai-suggest>✨ ${ctrl.escapeHtml(ctrl.t('actions.ai_suggest'))}</button>`
        : '<span></span>';

    const metaAltId = modalFieldId(ctrl, 'liveux-fm-meta-alt');
    const metaTitleId = modalFieldId(ctrl, 'liveux-fm-meta-title');
    const metaCaptionId = modalFieldId(ctrl, 'liveux-fm-meta-caption');
    const metaTagsId = modalFieldId(ctrl, 'liveux-fm-meta-tags');

    ctrl.openModal(`${ctrl.t('modals.file_meta_title')} — ${item.name}`, `
        <form data-fm-file-meta-form>
            <div class="liveux-fm-modal-body">
                ${focalSectionHtml}
                <div style="margin-bottom: 8px;">
                    <label class="liveux-fm-label" for="${metaAltId}">${ctrl.escapeHtml(ctrl.t('modals.meta_alt'))}</label>
                    <input type="text" id="${metaAltId}" class="liveux-fm-input" name="alt" maxlength="255" value="${ctrl.escapeAttr(meta.alt || '')}" placeholder="${ctrl.escapeAttr(ctrl.t('modals.meta_alt_placeholder'))}">
                </div>
                <div style="margin-bottom: 8px;">
                    <label class="liveux-fm-label" for="${metaTitleId}">${ctrl.escapeHtml(ctrl.t('modals.meta_title'))}</label>
                    <input type="text" id="${metaTitleId}" class="liveux-fm-input" name="title" maxlength="255" value="${ctrl.escapeAttr(meta.title || '')}">
                </div>
                <div style="margin-bottom: 8px;">
                    <label class="liveux-fm-label" for="${metaCaptionId}">${ctrl.escapeHtml(ctrl.t('modals.meta_caption'))}</label>
                    <textarea id="${metaCaptionId}" class="liveux-fm-textarea" name="caption" maxlength="1000">${ctrl.escapeHtml(meta.caption || '')}</textarea>
                </div>
                <div>
                    <label class="liveux-fm-label" for="${metaTagsId}">${ctrl.escapeHtml(ctrl.t('modals.meta_tags'))}</label>
                    <input type="text" id="${metaTagsId}" class="liveux-fm-input" name="tags" value="${ctrl.escapeAttr(tagsStr)}" placeholder="${ctrl.escapeAttr(ctrl.t('modals.meta_tags_placeholder'))}">
                </div>
            </div>
            <div class="liveux-fm-modal-footer is-between">
                ${aiBtnHtml}
                <div class="liveux-fm-row-sm">
                    <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
                    <button type="submit" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;">${ctrl.escapeHtml(ctrl.t('actions.save'))}</button>
                </div>
            </div>
        </form>
    `);
    if (ctrl.hasModalBodyTarget === false || !ctrl.modalBodyTarget) {
        return;
    }

    const stage = ctrl.modalBodyTarget.querySelector('[data-focal-stage]');
    const dot = ctrl.modalBodyTarget.querySelector('[data-focal-dot]');
    const readout = ctrl.modalBodyTarget.querySelector('[data-focal-readout]');

    const syncFocalUi = () => {
        const fx = focal ? focal.x : 0.5;
        const fy = focal ? focal.y : 0.5;
        if (dot) {
            dot.style.left = `${fx * 100}%`;
            dot.style.top = `${fy * 100}%`;
        }
        if (readout) {
            readout.textContent = `${ctrl.formatNumber(Math.round(fx * 100))}% × ${ctrl.formatNumber(Math.round(fy * 100))}%`;
        }
    };

    stage?.addEventListener('click', (e) => {
        const rect = stage.getBoundingClientRect();
        const nx = Math.min(1, Math.max(0, (e.clientX - rect.left) / Math.max(1, rect.width)));
        const ny = Math.min(1, Math.max(0, (e.clientY - rect.top) / Math.max(1, rect.height)));
        focal = { x: Math.round(nx * 10000) / 10000, y: Math.round(ny * 10000) / 10000 };
        syncFocalUi();
    });

    ctrl.modalBodyTarget.querySelector('[data-focal-reset]')?.addEventListener('click', () => {
        focal = null;
        syncFocalUi();
    });

    const form = ctrl.modalBodyTarget.querySelector('[data-fm-file-meta-form]');
    const sourceVolume = typeof item.volume === 'string' ? item.volume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const aiBtn = ctrl.modalBodyTarget.querySelector('[data-ai-suggest]');
    aiBtn?.addEventListener('click', async () => {
        if (aiBtn.disabled) {
            return;
        }
        const originalText = aiBtn.textContent;
        aiBtn.disabled = true;
        aiBtn.textContent = `⏳ ${ctrl.t('actions.ai_generating')}`;
        try {
            const signal = ctrl.createModalActionSignal?.();
            const data = await ctrl.callActionJson('suggestFileMetadata', { profile: sourceProfile, locale: sourceLocale, volume: sourceVolume, path: item.path }, { signal });
            if (ctrl.isDisconnected || signal?.aborted) {
                return;
            }
            const sug = data?.suggestion;
            if (sug && form) {
                const altEl = form.querySelector('[name="alt"]');
                const titleEl = form.querySelector('[name="title"]');
                const captionEl = form.querySelector('[name="caption"]');
                const tagsEl = form.querySelector('[name="tags"]');
                if (altEl && typeof sug.alt === 'string' && sug.alt !== '') {
                    altEl.value = sug.alt;
                }
                if (titleEl && typeof sug.title === 'string' && sug.title !== '') {
                    titleEl.value = sug.title;
                }
                if (captionEl && typeof sug.caption === 'string' && sug.caption !== '') {
                    captionEl.value = sug.caption;
                }
                if (tagsEl && Array.isArray(sug.tags) && sug.tags.length > 0) {
                    tagsEl.value = sug.tags.join(', ');
                }
            }
        } finally {
            if (aiBtn.isConnected) {
                aiBtn.disabled = false;
                aiBtn.textContent = originalText;
            }
        }
    });

    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());
    form?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(form);
        const tagsRaw = String(fd.get('tags') || '');
        const tags = tagsRaw.split(/[,，、،]+/).map((s) => s.trim()).filter(Boolean);
        ctrl.closeModal();

        const nextAlt = String(fd.get('alt') || '').trim() || null;
        const nextTitle = String(fd.get('title') || '').trim() || null;
        const nextCaption = String(fd.get('caption') || '').trim() || null;
        const ok = await ctrl.callAction('saveFileMetadata', {
            profile: sourceProfile,
            locale: sourceLocale,
            volume: sourceVolume,
            path: item.path,
            alt: nextAlt,
            title: nextTitle,
            caption: nextCaption,
            tags,
            focalPoint: focal,
        });
        if (ok) {
            if ((ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            // Patch cached file metadata in-place on item.meta so Inspector, modals, and search reflect changes without blowing caches
            const nextMeta = (item.meta && typeof item.meta === 'object') ? { ...item.meta } : {};
            if (nextAlt !== null) { nextMeta.alt = nextAlt; } else { delete nextMeta.alt; }
            if (nextTitle !== null) { nextMeta.title = nextTitle; } else { delete nextMeta.title; }
            if (nextCaption !== null) { nextMeta.caption = nextCaption; } else { delete nextMeta.caption; }
            if (tags.length > 0) { nextMeta.tags = tags; } else { delete nextMeta.tags; }
            if (focal) { nextMeta.focalPoint = focal; } else { delete nextMeta.focalPoint; }
            item.meta = Object.keys(nextMeta).length > 0 ? nextMeta : null;
            ctrl._itemSearchCache?.delete?.(item);
            const parentDir = item.path.includes('/') ? item.path.slice(0, item.path.lastIndexOf('/')) : '';
            // Sync matching cached copy in dirCache too (e.g. when editing from recursiveSearch results).
            const cachedDirItems = ctrl.dirCache?.get?.(ctrl.cacheKey(sourceVolume, parentDir));
            if (Array.isArray(cachedDirItems)) {
                const cachedCopy = cachedDirItems.find((entry) => entry && entry !== item && entry.path === item.path);
                if (cachedCopy) {
                    cachedCopy.meta = item.meta ? { ...item.meta } : null;
                    ctrl._itemSearchCache?.delete?.(cachedCopy);
                }
            }
            if (Array.isArray(ctrl.recursiveItems) && sourceVolume === ctrl.volumeValue) {
                const recCopy = ctrl.recursiveItems.find((entry) => entry && entry !== item && entry.path === item.path);
                if (recCopy) {
                    recCopy.meta = item.meta ? { ...item.meta } : null;
                    ctrl._itemSearchCache?.delete?.(recCopy);
                }
            }
            if (typeof ctrl.invalidateScope === 'function') {
                ctrl.invalidateScope(sourceVolume, [parentDir], { tree: false, keepDirCache: true });
                ctrl._viewFilterCache = null;
                if (!ctrl.isDisconnected && !ctrl.trashMode && !ctrl.navRollbackBase && ctrl.volumeValue === sourceVolume) {
                    if (ctrl.searchQuery) {
                        ctrl.applyClientView();
                    } else {
                        ctrl.renderInspector?.();
                    }
                }
            } else if (!ctrl.isDisconnected) {
                ctrl.invalidateClientCaches();
                if (!ctrl.trashMode && ctrl.volumeValue === sourceVolume) {
                    await ctrl.refreshDirectoryAndTree();
                }
            }
        }
    });
}

export function openShareLinkModal(ctrl, item) {
    if (!item || !item.path) {
        return;
    }
    const pathLabel = `/${item.path}`;
    const shareTtlId = modalFieldId(ctrl, 'liveux-fm-share-ttl');

    ctrl.openModal(`${ctrl.t('modals.share_title')} — ${item.name}`, `
        <div class="liveux-fm-modal-body">
            <div class="liveux-fm-path-bar">
                <span>🔐</span>
                <code dir="ltr" title="${ctrl.escapeAttr(pathLabel)}">${ctrl.escapeHtml(pathLabel)}</code>
            </div>
            <div style="margin-bottom: 10px;">
                <label class="liveux-fm-label" for="${shareTtlId}">${ctrl.escapeHtml(ctrl.t('modals.share_duration'))}</label>
                <select id="${shareTtlId}" class="liveux-fm-select liveux-fm-w-full" data-share-ttl>
                    <option value="900">${ctrl.escapeHtml(ctrl.t('modals.share_ttl_15m'))}</option>
                    <option value="3600">${ctrl.escapeHtml(ctrl.t('modals.share_ttl_1h'))}</option>
                    <option value="86400" selected>${ctrl.escapeHtml(ctrl.t('modals.share_ttl_24h'))}</option>
                    <option value="604800">${ctrl.escapeHtml(ctrl.t('modals.share_ttl_7d'))}</option>
                    <option value="2592000">${ctrl.escapeHtml(ctrl.t('modals.share_ttl_30d'))}</option>
                </select>
            </div>
            <label class="liveux-fm-row-sm liveux-fm-text-sm" style="margin-bottom: 12px; cursor: pointer;">
                <input type="checkbox" class="liveux-fm-checkbox" checked data-share-inline>
                <span>${ctrl.escapeHtml(ctrl.t('modals.share_inline'))}</span>
            </label>

            <div class="liveux-fm-hidden" data-share-result style="padding-top: 10px; border-top: 1px solid var(--liveux-fm-border);">
                <div class="liveux-fm-row-sm" style="margin-bottom: 6px;">
                    <input type="text" dir="ltr" class="liveux-fm-input liveux-fm-mono liveux-fm-grow" readonly aria-label="${ctrl.escapeAttr(ctrl.t('modals.share_title'))}" data-share-url-input>
                    <button type="button" class="liveux-fm-btn liveux-fm-btn-primary liveux-fm-shrink-0" data-share-copy>${ctrl.escapeHtml(ctrl.t('modals.share_copy'))}</button>
                </div>
                <div class="liveux-fm-muted liveux-fm-text-xs liveux-fm-mono" data-share-expiry></div>
            </div>
            <div class="liveux-fm-muted liveux-fm-text-xs" style="margin-top: 8px;">${ctrl.escapeHtml(ctrl.t('modals.share_hint'))}</div>
        </div>
        <div class="liveux-fm-modal-footer">
            <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.close'))}</button>
            <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-share-generate>${ctrl.escapeHtml(ctrl.t('modals.share_generate'))}</button>
        </div>
    `);
    if (ctrl.hasModalBodyTarget === false || !ctrl.modalBodyTarget) {
        return;
    }

    const sourceVolume = typeof item.volume === 'string' ? item.volume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const ttlSelect = ctrl.modalBodyTarget.querySelector('[data-share-ttl]');
    const inlineCb = ctrl.modalBodyTarget.querySelector('[data-share-inline]');
    const genBtn = ctrl.modalBodyTarget.querySelector('[data-share-generate]');
    const resultBox = ctrl.modalBodyTarget.querySelector('[data-share-result]');
    const urlInput = ctrl.modalBodyTarget.querySelector('[data-share-url-input]');
    const copyBtn = ctrl.modalBodyTarget.querySelector('[data-share-copy]');
    const expiryEl = ctrl.modalBodyTarget.querySelector('[data-share-expiry]');

    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => ctrl.closeModal());

    const generate = async () => {
        if (!genBtn) {
            return;
        }
        genBtn.disabled = true;
        try {
            const ttl = parseInt(ttlSelect?.value || '86400', 10) || 86400;
            const inline = Boolean(inlineCb?.checked);
            const signal = ctrl.createModalActionSignal?.();
            const data = await ctrl.callActionJson('createShareLink', { profile: sourceProfile, locale: sourceLocale, volume: sourceVolume, path: item.path, ttl, inline }, { signal });
            if (ctrl.isDisconnected || signal?.aborted || !data || !data.ok || !data.url) {
                return;
            }
            const shareUrl = String(data.url);
            if (typeof ctrl.isSafeHttpOrPathUrl === 'function' && !ctrl.isSafeHttpOrPathUrl(shareUrl)) {
                ctrl.showStatus?.(ctrl.t('errors.action_failed'), 'danger');
                return;
            }
            if (urlInput) {
                urlInput.value = shareUrl;
            }
            if (expiryEl && data.expiresAt) {
                const formatted = ctrl.formatDateTime(data.expiresAt, 'medium', 'short');
                expiryEl.textContent = `${ctrl.t('modals.share_expires_at')}: ${formatted}`;
            }
            resultBox?.classList.remove('liveux-fm-hidden');
            urlInput?.focus();
            urlInput?.select();
        } finally {
            if (genBtn.isConnected) {
                genBtn.disabled = false;
            }
        }
    };

    genBtn?.addEventListener('click', () => {
        generate();
    });

    let copyResetTimer = null;
    ctrl._registerModalCloseCleanup?.('shareModal:copyTimer', () => {
        if (copyResetTimer) {
            clearTimeout(copyResetTimer);
            copyResetTimer = null;
        }
    });

    copyBtn?.addEventListener('click', async () => {
        const val = urlInput?.value || '';
        if (!val) {
            return;
        }
        const copied = await ctrl.copyTextToClipboard(val);
        if (ctrl.isDisconnected || !copyBtn.isConnected) {
            return;
        }
        if (!copied) {
            ctrl.showStatus(ctrl.t('errors.action_failed'), 'danger');
            return;
        }
        copyBtn.textContent = `✓ ${ctrl.t('actions.copied')}`;
        if (copyResetTimer) {
            clearTimeout(copyResetTimer);
        }
        copyResetTimer = setTimeout(() => {
            copyResetTimer = null;
            if (!ctrl.isDisconnected && copyBtn.isConnected) {
                copyBtn.textContent = ctrl.t('modals.share_copy');
            }
        }, 1600);
    });
}
