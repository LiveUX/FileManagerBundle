/**
 * Lazy-loaded Move & Copy Target Folder Picker Modal for LiveUX FileManagerBundle.
 * Loaded on demand via dynamic `import('../js/move_modal_module.js')`.
 */

export function openMoveModal(ctrl, sourcePathsInput, name, isFolder, targetVolume = null) {
    const paths = Array.isArray(sourcePathsInput) ? sourcePathsInput.filter(Boolean) : [sourcePathsInput].filter(Boolean);
    if (paths.length === 0) {
        return;
    }
    const sourceVolume = typeof targetVolume === 'string' ? targetVolume : ctrl.volumeValue;
    const sourceProfile = ctrl.profileValue || '';
    const sourceLocale = ctrl.localeValue || '';
    const sourceVolumeLabel = (() => {
        if (!sourceVolume || sourceVolume === ctrl.volumeValue) {
            return ctrl.volumeLabelValue || sourceVolume || '';
        }
        const opts = ctrl.hasVolumeSelectTarget ? Array.from(ctrl.volumeSelectTarget?.options || []) : [];
        const matched = opts.find((o) => o?.value === sourceVolume);
        return (matched && typeof matched.textContent === 'string' && matched.textContent.trim() !== '')
            ? matched.textContent.trim()
            : sourceVolume;
    })();
    const buildCandidates = (folders) => {
        if (!isFolder) {
            return folders;
        }
        // O(F * depth) Set lookup instead of O(F * P) nested array scan
        const blocked = new Set(paths);
        return folders.filter((f) => {
            const p = f.path || '';
            if (blocked.has(p)) {
                return false;
            }
            let slash = p.indexOf('/');
            while (slash !== -1) {
                if (blocked.has(p.slice(0, slash))) {
                    return false;
                }
                slash = p.indexOf('/', slash + 1);
            }
            return true;
        });
    };
    const collator = ctrl.getCollator();
    const buildParentMap = (list) => {
        const map = new Map();
        for (const f of list) {
            const p = f.parent || '';
            let arr = map.get(p);
            if (!arr) {
                arr = [];
                map.set(p, arr);
            }
            arr.push(f);
        }
        return map;
    };
    const needsLazyTreeFetch = !ctrl.treeCache.has(sourceVolume) && Boolean(ctrl._getApiUrl?.('treeUrlValue') ?? ctrl.treeUrlValue);
    let candidates = buildCandidates(ctrl.treeCache.get(sourceVolume) || []);
    let defaultByParent = buildParentMap(candidates);

    const caps = ctrl.getCapabilities?.() ?? ctrl.capabilitiesValue ?? {};
    let selectedTarget = '';
    let mode = caps.move ? 'move' : 'copy';
    let pickerSearch = '';
    const pickerExpanded = new Set();
    const topLevelFolders = candidates.filter((f) => !f.parent);
    if (topLevelFolders.length <= 24) {
        topLevelFolders.forEach((f) => pickerExpanded.add(f.path));
    }

    const titleSuffix = paths.length > 1 ? `${ctrl.formatNumber(paths.length)} ${ctrl.t('inspector.selected_count')}` : name;
    const modalVerbKey = caps.move ? 'actions.move' : 'actions.copy_verb';
    ctrl.openModal(`${ctrl.t(modalVerbKey).replace('…', '')} — ${titleSuffix}`, `
        <div class="liveux-fm-modal-body">
            <div class="liveux-fm-search-wrap liveux-fm-w-full" style="margin-bottom: 8px;">
                <svg width="13" height="13" aria-hidden="true" class="liveux-fm-search-icon" style="inset-inline-start: 8px;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z"/></svg>
                <input type="search" class="liveux-fm-input" style="padding-inline-start: 28px; font-size: 0.75rem; height: 28px;" aria-label="${ctrl.escapeAttr(ctrl.t('search.target_folder'))}" placeholder="${ctrl.escapeAttr(ctrl.t('search.target_folder'))}" data-move-search>
            </div>

            <div class="liveux-fm-move-tree liveux-fm-tree" role="tree" aria-label="${ctrl.escapeAttr(ctrl.t('search.target_folder'))}" data-tree-lines="${ctrl.treeLinesValue ? 'true' : 'false'}" data-move-tree-box></div>

            <div class="liveux-fm-path-bar" style="margin-bottom: 0;">
                <span>${ctrl.escapeHtml(ctrl.t('modals.target'))}:</span>
                <code dir="ltr" data-move-target-preview>/ (${ctrl.escapeHtml(sourceVolumeLabel)})</code>
            </div>
        </div>
        <div class="liveux-fm-modal-footer is-between">
            <div class="liveux-fm-segmented" data-move-mode-group>
                ${caps.move ? `<button type="button" class="${mode === 'move' ? 'is-active' : ''}" aria-pressed="${mode === 'move' ? 'true' : 'false'}" data-move-mode="move">${ctrl.escapeHtml(ctrl.t('actions.move_verb'))}</button>` : ''}
                ${caps.copy ? `<button type="button" class="${mode === 'copy' ? 'is-active' : ''}" aria-pressed="${mode === 'copy' ? 'true' : 'false'}" data-move-mode="copy">${ctrl.escapeHtml(ctrl.t('actions.copy_verb'))}</button>` : ''}
            </div>
            <div class="liveux-fm-row">
                <button type="button" class="liveux-fm-btn" data-fm-cancel>${ctrl.escapeHtml(ctrl.t('actions.cancel'))}</button>
                <button type="button" class="liveux-fm-btn liveux-fm-btn-primary" style="padding: 5px 14px;" data-move-submit>${ctrl.escapeHtml(ctrl.t('actions.apply'))}</button>
            </div>
        </div>
    `);
    if (ctrl.hasModalBodyTarget === false || !ctrl.modalBodyTarget) {
        return;
    }

    const treeBox = ctrl.modalBodyTarget.querySelector('[data-move-tree-box]');
    const targetPreview = ctrl.modalBodyTarget.querySelector('[data-move-target-preview]');
    const searchInput = ctrl.modalBodyTarget.querySelector('[data-move-search]');

    let activeRowEl = null;
    let searchRaf = null;
    let searchTimer = null;
    const MAX_MOVE_SEARCH_RESULTS = 150;

    const setTabFocusRow = (row) => {
        if (!row) {
            return;
        }
        treeBox.querySelectorAll?.('[role="treeitem"][tabindex="0"]')?.forEach?.((el) => {
            if (el !== row) {
                el.setAttribute?.('tabindex', '-1');
            }
        });
        row.setAttribute?.('tabindex', '0');
        row.focus?.();
    };

    const selectRowElement = (row) => {
        if (!row) {
            return;
        }
        selectedTarget = row.dataset.mpPick || '';
        if (targetPreview) {
            targetPreview.textContent = selectedTarget
                ? `/${selectedTarget}`
                : `/ (${sourceVolumeLabel})`;
        }
        treeBox.querySelectorAll?.('[role="treeitem"][tabindex="0"]')?.forEach?.((el) => {
            if (el !== row) {
                el.setAttribute?.('tabindex', '-1');
            }
        });
        if (activeRowEl && activeRowEl !== row) {
            activeRowEl.classList.remove('is-active');
            activeRowEl.setAttribute?.('aria-selected', 'false');
        }
        row.classList.add('is-active');
        row.setAttribute?.('aria-selected', 'true');
        row.setAttribute?.('tabindex', '0');
        activeRowEl = row;
    };

    const buildTreeUl = (byParent, parentPath, flatSearch = false) => {
        const list = byParent.get(parentPath) || [];
        if (list.length === 0) {
            return '';
        }
        if (!flatSearch && list.length > 1 && !list._fmSorted) {
            list.sort((a, b) => collator.compare(String(a.name || ''), String(b.name || '')));
            list._fmSorted = true;
        }
        return `<ul class="liveux-fm-tree-children" role="group">${list.map((f) => {
            const hasKids = !flatSearch && (byParent.get(f.path) || []).length > 0;
            const open = pickerExpanded.has(f.path);
            const active = selectedTarget === f.path;
            const chevron = hasKids
                ? `<button type="button" tabindex="-1" class="liveux-fm-tree-chevron" aria-expanded="${open ? 'true' : 'false'}" aria-label="${ctrl.escapeAttr(f.name)}" data-mp-toggle="${ctrl.escapeAttr(f.path)}">${open ? '▾' : '▸'}</button>`
                : '<span style="width:16px;display:inline-block;flex-shrink:0;"></span>';

            return `<li role="none">
                <div class="liveux-fm-tree-row ${active ? 'is-active' : ''}" role="treeitem" tabindex="${active ? '0' : '-1'}" aria-selected="${active ? 'true' : 'false'}"${hasKids ? ` aria-expanded="${open ? 'true' : 'false'}"` : ''} data-mp-pick="${ctrl.escapeAttr(f.path)}">
                    ${chevron}
                    ${ctrl.renderFolderSvg(15, f.color, false, f.icon || null)}
                    <span class="liveux-fm-truncate liveux-fm-grow">${ctrl.escapeHtml(f.name)}</span>
                </div>
                ${hasKids && open ? buildTreeUl(byParent, f.path, false) : ''}
            </li>`;
        }).join('')}</ul>`;
    };

    const renderPickerTree = () => {
        if (!treeBox) {
            return;
        }
        const q = ctrl.foldSearch(pickerSearch.trim());
        let byParent;
        let truncatedExtra = 0;
        if (q) {
            const filtered = candidates.filter((f) => {
                if (typeof f._foldedName !== 'string') {
                    f._foldedName = ctrl.foldSearch(f.name);
                }
                if (typeof f._foldedPath !== 'string') {
                    f._foldedPath = ctrl.foldSearch(f.path);
                }
                return f._foldedName.includes(q) || f._foldedPath.includes(q);
            });
            if (filtered.length > 1) {
                filtered.sort((a, b) => collator.compare(String(a.name || ''), String(b.name || '')));
            }
            if (filtered.length > MAX_MOVE_SEARCH_RESULTS) {
                truncatedExtra = filtered.length - MAX_MOVE_SEARCH_RESULTS;
                byParent = new Map([['', filtered.slice(0, MAX_MOVE_SEARCH_RESULTS)]]);
            } else {
                byParent = new Map([['', filtered]]);
            }
        } else {
            byParent = defaultByParent;
        }

        const rootActive = selectedTarget === '';
        const moreHint = truncatedExtra > 0
            ? `<div class="liveux-fm-muted liveux-fm-text-xs" role="note" aria-label="${ctrl.escapeAttr(`+${ctrl.formatNumber(truncatedExtra)}`)}" style="padding: 4px 8px;">+${ctrl.escapeHtml(ctrl.formatNumber(truncatedExtra))}</div>`
            : '';
        treeBox.innerHTML = `
            <div class="liveux-fm-tree-row ${rootActive ? 'is-active' : ''}" role="treeitem" tabindex="${rootActive ? '0' : '-1'}" aria-selected="${rootActive ? 'true' : 'false'}" data-mp-pick="">
                ${ctrl.renderFolderSvg(15, null, false)}
                <span class="liveux-fm-truncate liveux-fm-grow liveux-fm-strong">${ctrl.escapeHtml(sourceVolumeLabel)} (${ctrl.escapeHtml(ctrl.t('volumes.root_suffix'))})</span>
            </div>
            ${buildTreeUl(byParent, '', Boolean(q))}
            ${moreHint}
        `;
        activeRowEl = treeBox.querySelector?.('.liveux-fm-tree-row.is-active') || null;
        if (!treeBox.querySelector?.('[role="treeitem"][tabindex="0"]')) {
            treeBox.querySelector?.('[role="treeitem"]')?.setAttribute?.('tabindex', '0');
        }
    };

    const toggleMoveTreeBranch = (toggleBtn) => {
        const p = toggleBtn.dataset.mpToggle || '';
        const willOpen = !pickerExpanded.has(p);
        if (willOpen) {
            pickerExpanded.add(p);
        } else {
            pickerExpanded.delete(p);
        }
        // In-place <li> branch toggle preserves focus and avoids rebuilding the full tree
        const row = toggleBtn.closest?.('[data-mp-pick]');
        const li = row?.parentElement;
        if (li && li.tagName === 'LI' && typeof document !== 'undefined' && typeof document.createElement === 'function') {
            toggleBtn.textContent = willOpen ? '▾' : '▸';
            toggleBtn.setAttribute?.('aria-expanded', willOpen ? 'true' : 'false');
            row.setAttribute?.('aria-expanded', willOpen ? 'true' : 'false');
            const existingUl = li.querySelector?.(':scope > ul.liveux-fm-tree-children');
            if (willOpen) {
                if (!existingUl) {
                    const subHtml = buildTreeUl(defaultByParent, p, false);
                    if (subHtml) {
                        const tpl = document.createElement('template');
                        tpl.innerHTML = subHtml;
                        li.appendChild(tpl.content);
                        const newActive = li.querySelector?.('.liveux-fm-tree-row.is-active');
                        if (newActive) {
                            activeRowEl = newActive;
                            const existingTab0 = Array.from(treeBox.querySelectorAll?.('[role="treeitem"][tabindex="0"]') || []);
                            if (existingTab0.length > 1) {
                                newActive.setAttribute?.('tabindex', '-1');
                            }
                        }
                    }
                }
            } else if (existingUl) {
                if (activeRowEl && existingUl.contains?.(activeRowEl)) {
                    activeRowEl = null;
                }
                existingUl.remove();
                if (!treeBox.querySelector?.('[role="treeitem"][tabindex="0"]')) {
                    row.setAttribute?.('tabindex', '0');
                }
            }
            return;
        }
        renderPickerTree();
    };

    treeBox?.addEventListener('click', (e) => {
        const toggleBtn = e.target?.closest?.('[data-mp-toggle]');
        if (toggleBtn && treeBox.contains(toggleBtn)) {
            e.stopPropagation();
            toggleMoveTreeBranch(toggleBtn);
            return;
        }
        const row = e.target?.closest?.('[data-mp-pick]');
        if (row && treeBox.contains(row)) {
            selectRowElement(row);
        }
    });

    treeBox?.addEventListener('keydown', (e) => {
        if (e.isComposing || e.keyCode === 229) {
            return;
        }
        const onToggle = Boolean(e.target?.closest?.('[data-mp-toggle]'));
        const row = e.target?.closest?.('[data-mp-pick]');
        if (!row || !treeBox.contains(row)) {
            return;
        }
        if (e.key === 'Enter' || e.key === ' ') {
            if (onToggle) {
                return;
            }
            e.preventDefault();
            selectRowElement(row);
            return;
        }
        if ((/^Arrow(Up|Down|Left|Right)$/.test(e.key || '') || e.key === 'Home' || e.key === 'End') && !e.altKey && !e.ctrlKey && !e.metaKey) {
            e.preventDefault();
            if (e.key === 'ArrowUp' || e.key === 'ArrowDown' || e.key === 'Home' || e.key === 'End') {
                const rows = Array.from(treeBox.querySelectorAll?.('[role="treeitem"]') || []);
                if (e.key === 'Home') {
                    setTabFocusRow(rows[0]);
                    return;
                }
                if (e.key === 'End') {
                    setTabFocusRow(rows[rows.length - 1]);
                    return;
                }
                const idx = rows.indexOf(row);
                setTabFocusRow(rows[idx + (e.key === 'ArrowDown' ? 1 : -1)]);
                return;
            }
            const isExpandKey = (e.key === 'ArrowRight') !== Boolean(ctrl.isRtl?.());
            const expanded = row.getAttribute?.('aria-expanded');
            const toggleBtn = row.querySelector?.('[data-mp-toggle]');
            if (toggleBtn && ((isExpandKey && expanded === 'false') || (!isExpandKey && expanded === 'true'))) {
                toggleMoveTreeBranch(toggleBtn);
                setTabFocusRow(row);
                return;
            }
            const li = row.closest?.('li');
            if (isExpandKey && expanded === 'true') {
                setTabFocusRow(li?.querySelector?.('ul [role="treeitem"]'));
            } else if (!isExpandKey) {
                const parentItem = li?.parentElement?.closest?.('li')?.querySelector?.('[role="treeitem"]');
                if (parentItem) {
                    setTabFocusRow(parentItem);
                } else if (li) {
                    const rootRow = treeBox.querySelector?.('[data-mp-pick=""]');
                    if (rootRow && rootRow !== row) {
                        setTabFocusRow(rootRow);
                    }
                }
            }
        }
    });

    renderPickerTree();

    if (needsLazyTreeFetch) {
        if (treeBox && typeof document !== 'undefined' && typeof document.createElement === 'function') {
            const loadEl = document.createElement('div');
            loadEl.className = 'liveux-fm-muted liveux-fm-text-xs';
            loadEl.style.padding = '6px 8px';
            loadEl.setAttribute('data-move-tree-loading', '');
            loadEl.textContent = ctrl.t('preview.loading');
            treeBox.appendChild(loadEl);
        }
        ctrl.refreshFullTree(false, false, true, sourceVolume).then(() => {
            if (ctrl.isDisconnected || !ctrl.isModalOpen() || (ctrl.profileValue || '') !== sourceProfile || !treeBox || treeBox.isConnected === false) {
                return;
            }
            candidates = buildCandidates(ctrl.treeCache.get(sourceVolume) || []);
            defaultByParent = buildParentMap(candidates);
            const loadedRoots = candidates.filter((f) => !f.parent);
            if (loadedRoots.length <= 24) {
                loadedRoots.forEach((f) => pickerExpanded.add(f.path));
            }
            const hadFocusInTree = Boolean(typeof document !== 'undefined' && document.activeElement && treeBox.contains?.(document.activeElement));
            const focusedPickPath = hadFocusInTree ? (document.activeElement?.closest?.('[data-mp-pick]')?.dataset?.mpPick ?? null) : null;
            renderPickerTree();
            if (!ctrl.treeCache.has(sourceVolume) && typeof document !== 'undefined' && typeof document.createElement === 'function') {
                const errEl = document.createElement('div');
                errEl.className = 'liveux-fm-muted';
                errEl.setAttribute('role', 'alert');
                errEl.style.padding = '6px 8px';
                errEl.textContent = ctrl.t('errors.network');
                treeBox.appendChild(errEl);
            }
            if (hadFocusInTree) {
                let targetRow = null;
                if (focusedPickPath !== null) {
                    const pickRows = treeBox.querySelectorAll?.('[data-mp-pick]') || [];
                    for (const cand of pickRows) {
                        if (cand?.dataset?.mpPick === focusedPickPath) {
                            targetRow = cand;
                            break;
                        }
                    }
                }
                const fallbackRow = targetRow || treeBox.querySelector?.('[role="treeitem"][tabindex="0"]');
                fallbackRow?.focus?.({ preventScroll: true });
            }
        }).catch(() => {
            treeBox?.querySelector?.('[data-move-tree-loading]')?.remove?.();
        });
    }

    const clearMoveSearchTimers = () => {
        if (searchTimer !== null) {
            clearTimeout(searchTimer);
            searchTimer = null;
        }
        if (searchRaf !== null && typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(searchRaf);
            searchRaf = null;
        }
    };
    if (typeof ctrl._registerModalCloseCleanup === 'function') {
        ctrl._registerModalCloseCleanup('moveModal:timers', clearMoveSearchTimers);
    } else {
        ctrl._registerDisconnectCleanup?.('moveModal:timers', clearMoveSearchTimers);
    }

    const onMoveSearch = (e) => {
        if (e?.isComposing) {
            return;
        }
        if (ctrl.isDisconnected || !treeBox || treeBox.isConnected === false) {
            clearMoveSearchTimers();
            return;
        }
        pickerSearch = e?.target?.value || '';
        const scheduleRender = () => {
            if (ctrl.isDisconnected || !treeBox || treeBox.isConnected === false) {
                clearMoveSearchTimers();
                return;
            }
            if (typeof requestAnimationFrame === 'function') {
                if (searchRaf !== null) {
                    cancelAnimationFrame(searchRaf);
                }
                searchRaf = requestAnimationFrame(() => {
                    searchRaf = null;
                    if (!ctrl.isDisconnected && treeBox && treeBox.isConnected !== false) {
                        renderPickerTree();
                    }
                });
                return;
            }
            renderPickerTree();
        };
        if (searchTimer !== null) {
            clearTimeout(searchTimer);
            searchTimer = null;
        }
        if (candidates.length >= 100 && pickerSearch.trim() !== '') {
            searchTimer = setTimeout(() => {
                searchTimer = null;
                scheduleRender();
            }, 90);
            return;
        }
        scheduleRender();
    };
    searchInput?.addEventListener('input', onMoveSearch);
    searchInput?.addEventListener('compositionend', onMoveSearch);

    ctrl.modalBodyTarget.querySelectorAll('[data-move-mode]').forEach((btn) => {
        btn.addEventListener('click', () => {
            mode = btn.dataset.moveMode;
            ctrl.modalBodyTarget.querySelectorAll('[data-move-mode]').forEach((b) => {
                const active = b.dataset.moveMode === mode;
                b.classList.toggle('is-active', active);
                b.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        });
    });

    ctrl.modalBodyTarget.querySelector('[data-fm-cancel]')?.addEventListener('click', () => {
        clearMoveSearchTimers();
        ctrl.closeModal();
    });
    ctrl.modalBodyTarget.querySelector('[data-move-submit]')?.addEventListener('click', async () => {
        clearMoveSearchTimers();
        if (mode === 'move') {
            const allAlreadyInTarget = paths.every((p) => {
                const parent = p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
                return parent === (selectedTarget || '');
            });
            if (allAlreadyInTarget) {
                ctrl.closeModal();
                return;
            }
        }
        ctrl.closeModal();
        const ok = paths.length > 1
            ? await ctrl.callAction('bulkMove', { profile: sourceProfile, locale: sourceLocale, paths, targetDir: selectedTarget, isCopy: mode === 'copy', volume: sourceVolume })
            : await ctrl.callAction('move', { profile: sourceProfile, locale: sourceLocale, sourcePath: paths[0], targetDir: selectedTarget, isCopy: mode === 'copy', volume: sourceVolume });
        if (ok) {
            if (mode !== 'copy') {
                ctrl.pruneClipboardPaths(paths, sourceVolume, sourceProfile);
            }
            if ((ctrl.profileValue || '') !== sourceProfile) {
                return;
            }
            if (!ctrl.isDisconnected && !ctrl.trashMode && ctrl.volumeValue === sourceVolume) {
                ctrl.clearSelection();
            }
            const capsNow = ctrl.getCapabilities?.() || ctrl.capabilitiesValue || {};
            const needsTree = Boolean(isFolder) || capsNow.showFolderItemCount === true;
            if (!isFolder && typeof ctrl.invalidateScope === 'function') {
                const srcDirs = mode === 'copy'
                    ? []
                    : paths.map((p) => (p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : ''));
                ctrl.invalidateScope(sourceVolume, Array.from(new Set([...srcDirs, selectedTarget || ''])), { tree: needsTree });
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
