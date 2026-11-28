/**
 * Tiptap (ProseMirror) editor adapter for LiveUX FileManagerBundle.
 *
 * Works with @tiptap/core + @tiptap/extension-image / @tiptap/extension-link.
 *
 * Usage:
 *   import { insertFromFileManager } from '@liveux/file-manager-bundle/js/integrations/tiptap_adapter.js';
 *
 *   toolbarButton.addEventListener('click', () => {
 *       insertFromFileManager(tiptapEditor, {
 *           profile: 'blog_images',
 *           multiple: true,
 *       });
 *   });
 */

import { isSafeUrl, isImageUrl, openFromAdapter } from './_url_guard.js';

export async function insertFromFileManager(editor, options = {}) {
    if (!editor || typeof editor.chain !== 'function') {
        console.error('[LiveUX FileManager] Invalid Tiptap editor instance.');
        return [];
    }
    const files = await openFromAdapter(options);

    if (editor.isDestroyed || !Array.isArray(files) || files.length === 0) {
        return [];
    }

    const effectiveFiles = options.multiple ? files : files.slice(0, 1);
    const inserted = [];
    const chain = editor.chain().focus();
    const hasLinkMark = !editor.schema?.marks || Boolean(editor.schema.marks.link);

    effectiveFiles.forEach((file) => {
        const rawUrl = file.url || file.path || '';
        if (!isSafeUrl(rawUrl)) {
            return;
        }
        const url = String(rawUrl).trim();
        const name = file.name || url;

        if ((isImageUrl(url) || file.isImage) && typeof chain.setImage === 'function') {
            chain.setImage({ src: url, alt: file.meta?.alt || name, title: file.meta?.title || undefined });
            inserted.push(file);
            return;
        }

        if (typeof chain.insertContent === 'function') {
            if (hasLinkMark) {
                chain.insertContent({
                    type: 'text',
                    text: name,
                    marks: [{ type: 'link', attrs: { href: url } }],
                });
            } else {
                chain.insertContent({
                    type: 'text',
                    text: name,
                });
            }
            chain.insertContent(' ');
            inserted.push(file);
        }
    });

    if (inserted.length > 0) {
        chain.run();
    }

    return inserted;
}
