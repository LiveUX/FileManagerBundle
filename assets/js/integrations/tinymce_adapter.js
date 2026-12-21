/**
 * TinyMCE 6 / 7 / 8 file_picker_callback adapter for LiveUX FileManagerBundle.
 *
 * Usage:
 *   import { createTinyMceFilePicker } from '@liveux/file-manager-bundle/js/integrations/tinymce_adapter.js';
 *
 *   tinymce.init({
 *       selector: 'textarea.editor',
 *       file_picker_types: 'file image media',
 *       file_picker_callback: createTinyMceFilePicker({
 *           profile: 'default',
 *           mode: 'modal',
 *       }),
 *   });
 */
import { isSafeUrl, openFromAdapter } from './_url_guard.js';

export function createTinyMceFilePicker(options = {}) {
    return async function liveuxTinyMceFilePicker(callback, _value, meta) {
        const files = await openFromAdapter({
            ...options,
            multiple: false,
            filetype: meta?.filetype || 'file',
        });

        if (typeof callback !== 'function' || !Array.isArray(files) || files.length === 0) {
            return;
        }

        const picked = files[0];
        const rawUrl = picked?.url || picked?.path || '';
        if (!isSafeUrl(rawUrl)) {
            return;
        }
        const url = String(rawUrl).trim();

        if (meta?.filetype === 'image') {
            callback(url, { alt: picked.meta?.alt || picked.name || '', title: picked.meta?.title || '' });
        } else if (meta?.filetype === 'media') {
            callback(url, { source2: '', poster: '' });
        } else {
            callback(url, { text: picked.meta?.title || picked.name || url });
        }
    };
}
