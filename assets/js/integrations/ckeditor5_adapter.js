/**
 * CKEditor 5 adapter for LiveUX FileManagerBundle.
 *
 * Works with any CKEditor 5 Classic/Balloon/Inline/Decoupled build without extra dependencies.
 *
 * Usage (toolbar button or custom action):
 *   import { openFileManagerForCKEditor5 } from '@liveux/file-manager-bundle/js/integrations/ckeditor5_adapter.js';
 *
 *   document.querySelector('#insert-media-btn').addEventListener('click', () => {
 *       openFileManagerForCKEditor5(editorInstance, {
 *           profile: 'default',
 *           multiple: true,
 *       });
 *   });
 */

import { isSafeUrl, isImageUrl, openFromAdapter } from './_url_guard.js';

export async function openFileManagerForCKEditor5(editor, options = {}) {
    if (!editor || !editor.model) {
        console.error('[LiveUX FileManager] Invalid CKEditor 5 instance.');
        return [];
    }
    const files = await openFromAdapter(options);

    if (editor.state === 'destroyed' || !Array.isArray(files) || files.length === 0) {
        return [];
    }

    const effectiveFiles = options.multiple ? files : files.slice(0, 1);
    const inserted = [];
    const imageUrls = [];
    const linkFiles = [];

    const canInsertImage = Boolean(editor.commands && editor.commands.get('insertImage'));
    effectiveFiles.forEach((file) => {
        const rawUrl = file.url || file.path || '';
        if (!isSafeUrl(rawUrl)) {
            return;
        }
        const url = String(rawUrl).trim();
        inserted.push(file);
        if ((isImageUrl(url) || file.isImage) && canInsertImage) {
            imageUrls.push(url);
        } else {
            linkFiles.push({ url, name: file.name || url });
        }
    });

    if (imageUrls.length > 0 && canInsertImage) {
        editor.execute('insertImage', { source: imageUrls });
    }

    if (linkFiles.length > 0) {
        editor.model.change((writer) => {
            linkFiles.forEach(({ url, name }, idx) => {
                const textNode = writer.createText(name, { linkHref: url });
                editor.model.insertContent(textNode, editor.model.document.selection);
                if (idx < linkFiles.length - 1) {
                    editor.model.insertContent(writer.createText(' '), editor.model.document.selection);
                }
            });
        });
    }

    if (editor.editing?.view) {
        editor.editing.view.focus();
    }

    return inserted;
}
