/**
 * Tiptap (ProseMirror) adapter for LiveUX FileManagerBundle (@tiptap/core + image/link).
 */

import { isSafeUrl, isImageUrl, openFromAdapter } from './_url_guard.js';

function advancePastSelectedNode(chain) {
    if (typeof chain.command !== 'function') {
        return;
    }
    chain.command(({ tr, state }) => {
        const sel = tr.selection;
        if (!sel || sel.empty || typeof sel.to !== 'number') {
            return true;
        }
        const $end = tr.doc.resolve(sel.to);
        const near = sel.constructor?.near;
        if (typeof near !== 'function') {
            return true;
        }
        const nextSel = near($end, 1);
        if (nextSel && nextSel.from >= sel.to) {
            tr.setSelection(nextSel);
            return true;
        }
        const block = $end.parent?.contentMatchAt?.($end.index())?.defaultType?.createAndFill?.()
            || state?.schema?.nodes?.paragraph?.createAndFill?.();
        if (block) {
            tr.insert(sel.to, block);
            tr.setSelection(near(tr.doc.resolve(sel.to + 1), 1));
        }
        return true;
    });
}

export async function insertFromFileManager(editor, options = {}) {
    if (!editor || typeof editor.chain !== 'function') {
        console.error('[LiveUX FileManager] Invalid Tiptap editor instance.');
        return [];
    }
    const files = await openFromAdapter(options);
    if (editor.isDestroyed || editor.view?.dom?.isConnected === false || !Array.isArray(files) || files.length === 0) {
        return [];
    }

    const effectiveFiles = options.multiple ? files : files.slice(0, 1);
    const inserted = [];
    const chain = editor.chain().focus();
    const hasLinkMark = !editor.schema?.marks || Boolean(editor.schema.marks.link);
    const hasImageNode = typeof chain.setImage === 'function' || !editor.schema?.nodes || Boolean(editor.schema.nodes.image);
    const imageNodeName = editor.schema?.nodes?.image?.name || 'image';
    let insertedImageCount = 0;

    effectiveFiles.forEach((file) => {
        const rawUrl = file?.url || file?.path || '';
        if (!isSafeUrl(rawUrl)) {
            return;
        }
        const url = String(rawUrl).trim();
        const name = file.name || url;

        if ((isImageUrl(url) || file.isImage) && hasImageNode && (typeof chain.setImage === 'function' || typeof chain.insertContent === 'function')) {
            if (inserted.length > 0) {
                advancePastSelectedNode(chain);
            }
            const imgAttrs = { src: url, alt: file.meta?.alt || name, title: file.meta?.title || undefined };
            if ((insertedImageCount === 0 && typeof chain.setImage === 'function') || typeof chain.insertContent !== 'function') {
                chain.setImage(imgAttrs);
            } else {
                chain.insertContent({ type: imageNodeName, attrs: imgAttrs });
            }
            insertedImageCount += 1;
            inserted.push(file);
            return;
        }

        if (typeof chain.insertContent === 'function') {
            if (inserted.length > 0) {
                advancePastSelectedNode(chain);
            }
            const textNode = hasLinkMark
                ? { type: 'text', text: name, marks: [{ type: 'link', attrs: { href: url, rel: 'noopener noreferrer' } }] }
                : { type: 'text', text: name };
            chain.insertContent(textNode);
            chain.insertContent(' ');
            inserted.push(file);
        }
    });

    if (inserted.length > 0) {
        chain.run();
    }

    return inserted;
}
