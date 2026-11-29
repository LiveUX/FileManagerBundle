/**
 * Lazy-loaded non-classic built-in icon set geometry (windows11, macos, linux, minimal, vscode).
 * Default `classic` and custom server-supplied icon sets never download this module.
 */

export const EXTRA_BUILTIN_FOLDER_BODIES = {
    windows11: '<path d="M5 12.5A3.5 3.5 0 0 1 8.5 9h10.3a3.5 3.5 0 0 1 2.55 1.1l2.15 2.3H39.5A3.5 3.5 0 0 1 43 15.9V36a4 4 0 0 1-4 4H9a4 4 0 0 1-4-4V12.5Z" fill="currentColor"/><path d="M5 12.5A3.5 3.5 0 0 1 8.5 9h10.3a3.5 3.5 0 0 1 2.55 1.1l2.15 2.3H39.5A3.5 3.5 0 0 1 43 15.9V21H5v-8.5Z" fill="#000" fill-opacity="0.14"/><rect x="8.5" y="14.5" width="31" height="6" rx="1.8" fill="#fff" fill-opacity="0.92"/><path d="M4.5 20.5A2.5 2.5 0 0 1 7 18h34a2.5 2.5 0 0 1 2.5 2.5l-1 16A3.5 3.5 0 0 1 39 40H9a3.5 3.5 0 0 1-3.5-3.5l-1-16Z" fill="currentColor"/><path d="M6.5 19.5h35" stroke="#fff" stroke-opacity="0.45" stroke-width="1.4" stroke-linecap="round"/>',
    macos: '<path d="M5 13a4 4 0 0 1 4-4h9.5a3.5 3.5 0 0 1 2.7 1.25l1.9 2.25H39a4 4 0 0 1 4 4v20a4 4 0 0 1-4 4H9a4 4 0 0 1-4-4V13Z" fill="currentColor"/><path d="M5 13a4 4 0 0 1 4-4h9.5a3.5 3.5 0 0 1 2.7 1.25l1.9 2.25H39a4 4 0 0 1 4 4v3H5v-6.5Z" fill="#000" fill-opacity="0.16"/><rect x="5" y="16.5" width="38" height="23.5" rx="4" fill="currentColor"/><path d="M6 19.5h36" stroke="#fff" stroke-opacity="0.4" stroke-width="1.3"/><path d="M6 36.5h36" stroke="#000" stroke-opacity="0.14" stroke-width="1.4"/>',
    linux: '<path d="M6 11a3 3 0 0 1 3-3h11l3.5 4H39a3 3 0 0 1 3 3v22a3 3 0 0 1-3 3H9a3 3 0 0 1-3-3V11Z" fill="currentColor"/><path d="M6 11a3 3 0 0 1 3-3h11l3.5 4H39a3 3 0 0 1 3 3v3H6v-7Z" fill="#000" fill-opacity="0.22"/><rect x="6" y="16" width="36" height="24" rx="3" fill="currentColor"/><rect x="6" y="36.5" width="36" height="3.5" rx="1.5" fill="#000" fill-opacity="0.18"/>',
    minimal: '<path d="M6 13a3.5 3.5 0 0 1 3.5-3.5h9.8a3 3 0 0 1 2.4 1.2l2.1 2.8H38.5A3.5 3.5 0 0 1 42 17v19.5a3.5 3.5 0 0 1-3.5 3.5h-29A3.5 3.5 0 0 1 6 36.5V13Z" fill="currentColor" fill-opacity="0.08" stroke="currentColor" stroke-width="2.4" stroke-linejoin="round"/><path d="M6 18.5h36" stroke="currentColor" stroke-width="2" stroke-opacity="0.45"/>',
    vscode: '<path d="M5 12a2.5 2.5 0 0 1 2.5-2.5H20l3 3.5h17.5A2.5 2.5 0 0 1 43 15.5V37a2.5 2.5 0 0 1-2.5 2.5h-33A2.5 2.5 0 0 1 5 37V12Z" fill="currentColor"/><path d="M5 12a2.5 2.5 0 0 1 2.5-2.5H20l3 3.5h17.5A2.5 2.5 0 0 1 43 15.5V18H5v-6Z" fill="#000" fill-opacity="0.18"/><path d="M27 25l4 4-4 4M22 33l-4-4 4-4" stroke="#fff" stroke-opacity="0.75" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>',
};

export function synthesizeExtraBuiltinFileBody(setName, c, lbl) {
    if (setName === 'windows11') {
        return `<path d="M11 6h17l11 11v24a3 3 0 0 1-3 3H11a3 3 0 0 1-3-3V9a3 3 0 0 1 3-3Z" fill="#fff" stroke="#cbd5e1" stroke-width="1.8"/><path d="M28 6v9a2 2 0 0 0 2 2h9L28 6Z" fill="#e2e8f0"/><rect x="12" y="24" width="24" height="13" rx="3" fill="${c}"/><text x="24" y="33" text-anchor="middle" fill="#fff" font-family="ui-sans-serif,system-ui,sans-serif" font-size="8" font-weight="700">${lbl}</text>`;
    }
    if (setName === 'macos') {
        return `<path d="M12 5h16l11 11v25a3 3 0 0 1-3 3H12a3 3 0 0 1-3-3V8a3 3 0 0 1 3-3Z" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5"/><path d="M28 5v9a2 2 0 0 0 2 2h9" fill="#e2e8f0"/><rect x="12" y="22" width="24" height="2" rx="1" fill="#cbd5e1"/><rect x="12" y="27" width="18" height="2" rx="1" fill="#e2e8f0"/><rect x="11" y="33" width="26" height="9" rx="2.5" fill="${c}"/><text x="24" y="40" text-anchor="middle" fill="#fff" font-family="ui-sans-serif,system-ui,sans-serif" font-size="7.2" font-weight="700">${lbl}</text>`;
    }
    if (setName === 'linux') {
        return `<path d="M11 6h17l11 11v25a2 2 0 0 1-2 2H11a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2Z" fill="${c}"/><path d="M28 6v11h11L28 6Z" fill="#fff" fill-opacity="0.32"/><rect x="13" y="25" width="22" height="11" rx="2" fill="#000" fill-opacity="0.22"/><text x="24" y="33" text-anchor="middle" fill="#fff" font-family="ui-monospace,monospace" font-size="7.8" font-weight="700">${lbl}</text>`;
    }
    if (setName === 'minimal') {
        return `<path d="M12 6h16l10 10v26a2 2 0 0 1-2 2H12a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2Z" stroke="${c}" stroke-width="2.2" stroke-linejoin="round"/><path d="M28 6v10h10" stroke="${c}" stroke-width="2.2" stroke-linejoin="round"/><rect x="13" y="25" width="22" height="11" rx="2.5" stroke="${c}" stroke-width="1.8"/><text x="24" y="33" text-anchor="middle" fill="${c}" font-family="ui-monospace,monospace" font-size="7.5" font-weight="700">${lbl}</text>`;
    }
    if (setName === 'vscode') {
        return `<rect x="8" y="6" width="32" height="36" rx="4" fill="#1e293b"/><rect x="8" y="6" width="32" height="7" rx="3" fill="${c}"/><text x="24" y="30" text-anchor="middle" fill="${c}" font-family="ui-monospace,monospace" font-size="10" font-weight="800">${lbl}</text><rect x="14" y="35" width="20" height="2.2" rx="1" fill="#475569"/>`;
    }
    return '';
}

export function patchPendingBuiltinIcons(ctrl, synthesizeFileSvg) {
    if (!ctrl || ctrl.isDisconnected) {
        return;
    }
    ctrl._folderSvgCache?.clear?.();
    ctrl._fileTypeSvgCache?.clear?.();
    ctrl.element?.querySelectorAll?.('[data-pending-builtin-folder]')?.forEach((slot) => {
        const setName = slot.dataset.pendingBuiltinFolder;
        const px = Math.max(8, Math.min(256, parseInt(slot.dataset.iconPx || '22', 10) || 22));
        const body = setName && Object.prototype.hasOwnProperty.call(EXTRA_BUILTIN_FOLDER_BODIES, setName)
            ? EXTRA_BUILTIN_FOLDER_BODIES[setName]
            : '';
        const oldSvg = slot.firstElementChild;
        if (body && oldSvg && oldSvg.tagName?.toLowerCase() === 'svg') {
            oldSvg.outerHTML = `<svg width="${px}" height="${px}" viewBox="0 0 48 48" fill="none">${body}</svg>`;
        }
        slot.removeAttribute('data-pending-builtin-folder');
        slot.removeAttribute('data-icon-px');
    });
    ctrl.element?.querySelectorAll?.('[data-pending-builtin-file]')?.forEach((slot) => {
        const setName = slot.dataset.pendingBuiltinFile;
        const iconKey = slot.dataset.iconKey || 'file';
        const px = Math.max(8, Math.min(256, parseInt(slot.dataset.iconPx || '46', 10) || 46));
        const svg = synthesizeFileSvg(setName, iconKey, px);
        if (svg) {
            slot.innerHTML = svg;
        }
        slot.removeAttribute('data-pending-builtin-file');
        slot.removeAttribute('data-icon-key');
        slot.removeAttribute('data-icon-px');
    });
}
