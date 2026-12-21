/**
 * Meta Lexical (Extensible Rich-Text Editor) adapter for LiveUX FileManagerBundle.
 *
 * Works with `lexical` 0.15+ / 0.20+ / 0.30+ (vanilla JS, Stimulus, React, or Symfony UX).
 *
 * Usage 1 — With a custom Lexical Command (recommended, e.g. INSERT_IMAGE_COMMAND):
 *   import { openFileManagerForLexical } from '@liveux/file-manager-bundle/js/integrations/lexical_adapter.js';
 *
 *   button.addEventListener('click', () => {
 *       openFileManagerForLexical(lexicalEditor, {
 *           profile: 'default',
 *           multiple: true,
 *           insertImageCommand: INSERT_IMAGE_COMMAND,
 *           insertLinkCommand: TOGGLE_LINK_COMMAND, // optional
 *       });
 *   });
 *
 * Usage 2 — With a custom callback (`onInsert`) for custom DecoratorNode / ImageNode:
 *   openFileManagerForLexical(lexicalEditor, {
 *       profile: 'default',
 *       onInsert: ({ url, alt, title, isImage, editor }) => { ... },
 *   });
 */
import { isImageUrl, isSafeUrl, openFromAdapter } from './_url_guard.js';

export async function openFileManagerForLexical(editor, options = {}) {
    if (!editor || typeof editor.dispatchCommand !== 'function') {
        console.error('[LiveUX FileManager] Invalid Lexical editor instance.');
        return [];
    }

    const hadRootEl = typeof editor.getRootElement === 'function' ? Boolean(editor.getRootElement()) : false;
    const files = await openFromAdapter(options);
    if (!Array.isArray(files) || files.length === 0) {
        return [];
    }
    const rootEl = typeof editor.getRootElement === 'function' ? editor.getRootElement() : null;
    if ((hadRootEl && !rootEl) || (rootEl && rootEl.isConnected === false)) {
        return [];
    }

    const effectiveFiles = options.multiple ? files : files.slice(0, 1);
    const inserted = [];
    const pendingCustomItems = [];
    const flushPendingCustomItems = () => {
        if (pendingCustomItems.length === 0) {
            return;
        }
        const batch = pendingCustomItems.splice(0, pendingCustomItems.length);
        const TextKlass = editor._nodes instanceof Map ? editor._nodes.get('text')?.klass : null;
        editor.update(() => {
            const nodesToInsert = [];
            const createdFiles = [];
            for (const entry of batch) {
                const node = options.createNode(entry.payload);
                if (node) {
                    if (nodesToInsert.length > 0 && !entry.payload.isImage && typeof TextKlass === 'function') {
                        try {
                            nodesToInsert.push(new TextKlass(' '));
                        } catch (_) { }
                    }
                    nodesToInsert.push(node);
                    createdFiles.push(entry.file);
                }
            }
            if (nodesToInsert.length > 0 && typeof options.insertNodes === 'function') {
                options.insertNodes(nodesToInsert);
                inserted.push(...createdFiles);
            }
        }, { discrete: true });
    };

    for (const file of effectiveFiles) {
        const rawUrl = file?.url || file?.path || '';
        if (!isSafeUrl(rawUrl)) {
            continue;
        }
        const url = String(rawUrl).trim();
        const alt = String(file.meta?.alt || file.meta?.title || file.name || '');
        const title = String(file.meta?.title || file.name || url);
        const isImg = isImageUrl(url) || Boolean(file.isImage);

        if (typeof options.onInsert === 'function') {
            flushPendingCustomItems();
            options.onInsert({ file, url, alt, title, isImage: isImg, editor });
            inserted.push(file);
            continue;
        }

        if (isImg && options.insertImageCommand) {
            flushPendingCustomItems();
            editor.dispatchCommand(options.insertImageCommand, {
                src: url,
                altText: alt,
                title,
            });
            inserted.push(file);
            continue;
        }

        if (!isImg && options.insertLinkCommand) {
            flushPendingCustomItems();
            let insertedViaLinkNodes = false;
            if (typeof editor.update === 'function' && editor._nodes instanceof Map) {
                const LinkKlass = editor._nodes.get('link')?.klass;
                const TextKlass = editor._nodes.get('text')?.klass;
                const currentSel = editor.getEditorState?.()?._selection;
                const needsDirectLinkNode = inserted.length > 0
                    || !currentSel
                    || (typeof currentSel.isCollapsed === 'function' ? currentSel.isCollapsed() : true);
                if (needsDirectLinkNode && typeof LinkKlass === 'function' && typeof TextKlass === 'function') {
                    try {
                        editor.update(() => {
                            const activeSel = editor._pendingEditorState?._selection || editor.getEditorState?.()?._selection;
                            if (activeSel && typeof activeSel.insertNodes === 'function') {
                                if (typeof activeSel.isCollapsed === 'function' && !activeSel.isCollapsed()) {
                                    if (typeof activeSel.collapseToEnd === 'function') {
                                        activeSel.collapseToEnd();
                                    } else if (activeSel.focus && activeSel.anchor) {
                                        if (activeSel.isBackward?.() && typeof activeSel.focus.set === 'function') {
                                            activeSel.focus.set(activeSel.anchor.key, activeSel.anchor.offset, activeSel.anchor.type);
                                        } else if (typeof activeSel.anchor.set === 'function') {
                                            activeSel.anchor.set(activeSel.focus.key, activeSel.focus.offset, activeSel.focus.type);
                                        }
                                    }
                                }
                                const linkNode = new LinkKlass(url, { rel: 'noopener noreferrer', title });
                                if (typeof linkNode.append === 'function') {
                                    linkNode.append(new TextKlass(title));
                                    activeSel.insertNodes([linkNode, new TextKlass(' ')]);
                                    insertedViaLinkNodes = true;
                                }
                            }
                        }, { discrete: true });
                    } catch (_) {
                        insertedViaLinkNodes = false;
                    }
                }
            }
            if (!insertedViaLinkNodes) {
                editor.dispatchCommand(options.insertLinkCommand, {
                    url,
                    title,
                    rel: 'noopener noreferrer',
                });
            }
            inserted.push(file);
            continue;
        }

        if (typeof editor.update === 'function' && typeof options.createNode === 'function' && typeof options.insertNodes === 'function') {
            pendingCustomItems.push({
                file,
                payload: { file, url, alt, title, isImage: isImg },
            });
        }
    }
    flushPendingCustomItems();

    return inserted;
}
