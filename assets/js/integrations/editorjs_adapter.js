/**
 * Editor.js (Block JSON Editor) adapter for LiveUX FileManagerBundle.
 *
 * Works with @editorjs/editorjs + @editorjs/simple-image or @editorjs/image.
 *
 * Usage:
 *   import { openFileManagerForEditorJs } from '@liveux/file-manager-bundle/js/integrations/editorjs_adapter.js';
 *
 *   button.addEventListener('click', () => {
 *       openFileManagerForEditorJs(editorJsInstance, {
 *           profile: 'default',
 *           multiple: true,
 *           imageBlockType: 'image', // 'image' (@editorjs/image) | 'simpleImage' (@editorjs/simple-image)
 *       });
 *   });
 */
import { escapeHtml, isImageUrl, isSafeUrl, openFromAdapter } from './_url_guard.js';

export async function openFileManagerForEditorJs(editor, options = {}) {
    if (!editor || !editor.blocks || typeof editor.blocks.insert !== 'function') {
        console.error('[LiveUX FileManager] Invalid Editor.js instance.');
        return [];
    }

    const hadConfiguration = Boolean(editor.configuration);
    const rawHolder = editor.configuration?.holder;
    const holder = (hadConfiguration && (rawHolder === undefined || rawHolder === null || rawHolder === ''))
        ? 'editorjs'
        : rawHolder;
    const hadStringHolder = typeof holder === 'string' && holder !== ''
        && typeof document !== 'undefined' && typeof document.getElementById === 'function'
        && Boolean(document.getElementById(holder));

    const files = await openFromAdapter(options);
    if (!Array.isArray(files) || files.length === 0) {
        return [];
    }
    if (!editor.blocks || typeof editor.blocks.insert !== 'function' || (hadConfiguration && !editor.configuration)) {
        return [];
    }
    const rawCurrentHolder = editor.configuration?.holder;
    const currentHolder = (hadConfiguration && (rawCurrentHolder === undefined || rawCurrentHolder === null || rawCurrentHolder === ''))
        ? holder
        : (rawCurrentHolder ?? holder);
    const holderEl = typeof currentHolder === 'string' && typeof document !== 'undefined' && typeof document.getElementById === 'function'
        ? document.getElementById(currentHolder)
        : (currentHolder && typeof currentHolder === 'object' ? currentHolder : null);
    if ((hadStringHolder && !holderEl) || (holderEl && holderEl.isConnected === false)) {
        return [];
    }

    const effectiveFiles = options.multiple ? files : files.slice(0, 1);
    const imageBlockType = typeof options.imageBlockType === 'string' && options.imageBlockType !== ''
        ? options.imageBlockType
        : 'image';
    const hasBlockCount = typeof editor.blocks.getBlocksCount === 'function';
    const curBlockIdx = typeof editor.blocks.getCurrentBlockIndex === 'function'
        ? editor.blocks.getCurrentBlockIndex()
        : -1;
    let explicitInsertIdx = (hasBlockCount && (typeof curBlockIdx !== 'number' || curBlockIdx < 0))
        ? Math.max(0, Number(editor.blocks.getBlocksCount()) || 0)
        : null;
    const insertBlock = (blockType, payload) => {
        if (explicitInsertIdx !== null) {
            editor.blocks.insert(blockType, payload, {}, explicitInsertIdx, true);
            explicitInsertIdx += 1;
        } else {
            editor.blocks.insert(blockType, payload);
        }
    };
    const inserted = [];

    for (const file of effectiveFiles) {
        const rawUrl = file?.url || file?.path || '';
        if (!isSafeUrl(rawUrl)) {
            continue;
        }
        const url = String(rawUrl).trim();
        const name = String(file.meta?.title || file.name || url);
        const caption = String(file.meta?.caption || file.meta?.alt || '');

        if (isImageUrl(url) || file.isImage) {
            const safeCaption = escapeHtml(caption);
            const payload = imageBlockType === 'simpleImage'
                ? { url, caption: safeCaption, withBorder: false, withBackground: false, stretched: false }
                : { file: { url }, caption: safeCaption, withBorder: false, withBackground: false, stretched: false };
            insertBlock(imageBlockType, payload);
            inserted.push(file);
        } else {
            insertBlock('paragraph', {
                text: `<a href="${escapeHtml(url)}" rel="noopener noreferrer">${escapeHtml(name)}</a>`,
            });
            inserted.push(file);
        }
    }

    return inserted;
}
