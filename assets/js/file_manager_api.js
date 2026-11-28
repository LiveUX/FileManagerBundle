/**
 * Global Promise API for opening LiveUX FileManager in Modal or OffCanvas mode.
 * Works from TinyMCE, CKEditor, FormType pickers, or any custom JS code.
 *
 * Example:
 *   const files = await window.LiveUXFileManager.open({
 *       profile: 'products',
 *       mode: 'offcanvas', // 'modal' | 'offcanvas'
 *       position: 'end',   // 'start' | 'end' | 'top' | 'bottom'
 *       multiple: false,
 *   });
 */
let pendingOpenWaiter = null;

function cancelPendingOpenWaiter() {
    if (!pendingOpenWaiter) {
        return;
    }
    const prev = pendingOpenWaiter;
    pendingOpenWaiter = null;
    prev.cancel();
}

export function openFileManager(options = {}) {
    const opts = options && typeof options === 'object' ? options : {};
    return new Promise((resolve, reject) => {
        // Supersede any queued open() waiter still waiting for DialogHost bootstrap so concurrent opens never collide.
        cancelPendingOpenWaiter();

        const buildEvent = () => new CustomEvent('liveux:file-manager:open', {
            cancelable: true,
            detail: {
                profile: opts.profile || 'default',
                volume: opts.volume || null,
                path: opts.path || '',
                mode: opts.mode || 'modal',
                position: opts.position || 'end',
                mobileMode: opts.mobileMode || '',
                multiple: Boolean(opts.multiple),
                iconSet: opts.iconSet || '',
                locale: opts.locale || '',
                theme: opts.theme || '',
                type: opts.type || '',
                filetype: opts.filetype || '',
                resolve,
                reject,
            },
        });

        const unhandled = window.dispatchEvent(buildEvent());
        if (!unhandled) {
            return;
        }

        // Promote a passive auto-injected DialogHost placeholder on first open() so non-FM host pages
        // load 0 KB of dialog JS/CSS until the user actually opens the file manager.
        let hostEl = null;
        let passiveToPromote = null;
        if (typeof document !== 'undefined' && typeof document.querySelector === 'function') {
            hostEl = document.querySelector('[data-controller~="liveux--file-manager-bundle--dialog"]');
            if (!hostEl) {
                const passiveHost = document.querySelector('[data-liveux-fm-dialog-host]');
                if (passiveHost && typeof passiveHost.setAttribute === 'function') {
                    passiveToPromote = passiveHost;
                    hostEl = passiveHost;
                }
            }
        }

        // If a lazy DialogHost element exists in the DOM but Stimulus hasn't finished importing/connecting it yet,
        // attach the dialog-ready listener BEFORE promoting the controller attribute so synchronous shims never miss it.
        if (hostEl && typeof window.addEventListener === 'function' && typeof window.removeEventListener === 'function') {
            let settled = false;
            const cleanup = () => {
                window.removeEventListener('liveux:file-manager:dialog-ready', onReady);
                clearTimeout(timer);
                if (pendingOpenWaiter === waiter) {
                    pendingOpenWaiter = null;
                }
            };
            const finishDispatch = () => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup();
                if (window.dispatchEvent(buildEvent())) {
                    console.warn('[LiveUX FileManager] No DialogHost controller is mounted on this page.');
                    resolve([]);
                }
            };
            const onReady = () => finishDispatch();
            const timer = setTimeout(finishDispatch, 4000);
            timer?.unref?.();
            const waiter = {
                cancel: () => {
                    if (settled) {
                        return;
                    }
                    settled = true;
                    cleanup();
                    resolve([]);
                },
            };
            pendingOpenWaiter = waiter;
            window.addEventListener('liveux:file-manager:dialog-ready', onReady);
            if (passiveToPromote) {
                const existingCtrl = (passiveToPromote.getAttribute('data-controller') || '').trim();
                const nextCtrl = existingCtrl
                    ? `${existingCtrl} liveux--file-manager-bundle--dialog`
                    : 'liveux--file-manager-bundle--dialog';
                passiveToPromote.setAttribute('data-controller', nextCtrl);
            }
            return;
        }
        if (passiveToPromote) {
            const existingCtrl = (passiveToPromote.getAttribute('data-controller') || '').trim();
            const nextCtrl = existingCtrl
                ? `${existingCtrl} liveux--file-manager-bundle--dialog`
                : 'liveux--file-manager-bundle--dialog';
            passiveToPromote.setAttribute('data-controller', nextCtrl);
        }

        console.warn('[LiveUX FileManager] No DialogHost controller is mounted on this page.');
        resolve([]);
    });
}

export function ensureFileManagerGlobal() {
    if (typeof window !== 'undefined' && (!window.LiveUXFileManager || typeof window.LiveUXFileManager.open !== 'function')) {
        window.LiveUXFileManager = Object.freeze({
            open: openFileManager,
        });
    }
}

if (typeof window !== 'undefined') {
    window.LiveUXFileManager = Object.freeze({
        open: openFileManager,
    });
}
