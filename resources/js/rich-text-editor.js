/**
 * Tiptap editor for CRM → Website posts and pages (S6). Loaded only on those pages (dynamic import from app.js; never
 * part of the shop bundle). The schema is the server allowlist: paragraphs, h2/h3, bold, italic, bulleted/numbered
 * lists, quote, links and pictures as <figure><img><figcaption>. Everything else pasted in is dropped by the schema
 * (and the server sanitizes again on save).
 */
import { Editor, Extension, Node, mergeAttributes } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';

/**
 * Only shop paths (/…), http(s)://, mailto: and tel: (same rule as App\Services\Website\RichText::isAllowedHref()).
 */
export const isAllowedHref = (href) => /^(\/(?!\/)|https?:\/\/[^\s/]|mailto:|tel:)/i.test((href || '').trim());

/**
 * <h1> → <h2> and <h4>–<h6> → <h3> (same mapping as App\Services\Website\RichText on the server).
 */
export const normalizeHeadings = (html) => (html || '')
    .replace(/<(\/?)h1(\s[^>]*)?>/gi, '<$1h2>')
    .replace(/<(\/?)h[4-6](\s[^>]*)?>/gi, '<$1h3>');

/**
 * A picture with its description and optional caption: <figure><img src alt><figcaption>…</figcaption></figure>.
 * An atom node: its texts are edited in the image dialog, not inline.
 */
const Figure = Node.create({
    name: 'figure',
    group: 'block',
    atom: true,
    draggable: true,

    addAttributes() {
        return {
            src: { default: null },
            alt: { default: '' },
            caption: { default: '' },
        };
    },

    parseHTML() {
        return [
            {
                tag: 'figure',
                getAttrs: (element) => {
                    const image = element.querySelector('img');

                    return image ? {
                        src: image.getAttribute('src'),
                        alt: image.getAttribute('alt') || '',
                        caption: element.querySelector('figcaption')?.textContent || '',
                    } : false;
                },
            },
            {
                tag: 'img[src]',
                getAttrs: (element) => ({ src: element.getAttribute('src'), alt: element.getAttribute('alt') || '', caption: '' }),
            },
        ];
    },

    renderHTML({ node }) {
        const image = ['img', mergeAttributes({ src: node.attrs.src, alt: node.attrs.alt || '' })];

        return node.attrs.caption ? ['figure', image, ['figcaption', node.attrs.caption]] : ['figure', image];
    },
});

/**
 * Ctrl/⌘+K opens the link dialog; Esc leaves the editor (the next Tab moves on instead of indenting a list).
 */
const Shortcuts = (callbacks) => Extension.create({
    name: 'crmShortcuts',

    addKeyboardShortcuts() {
        return {
            'Mod-k': () => {
                callbacks.onLinkShortcut?.();

                return true;
            },
            Escape: () => {
                callbacks.onEscape?.();

                return true;
            },
        };
    },
});

/**
 * @param {HTMLElement} element
 * @param {{ content: string, locale: string, label: string, editable: boolean, onUpdate: Function, onBlur: Function,
 *           onState: Function, onLinkShortcut: Function, onEscape: Function }} options
 */
export function createRichTextEditor(element, options) {
    return new Editor({
        element,
        editable: options.editable,
        content: options.content || '',
        extensions: [
            StarterKit.configure({
                code: false,
                codeBlock: false,
                strike: false,
                underline: false,
                horizontalRule: false,
                heading: { levels: [2, 3] },
                link: {
                    openOnClick: false,
                    autolink: true,
                    defaultProtocol: 'https',
                    protocols: ['mailto', 'tel'],
                    HTMLAttributes: { target: null, rel: null, class: null },
                    isAllowedUri: (url) => isAllowedHref(url),
                },
            }),
            Figure,
            Shortcuts(options),
        ],
        editorProps: {
            // Pasted headings outside the allowed levels keep being headings (the server maps them the same way):
            // <h1> (the page title's level) → <h2>, <h4>–<h6> → <h3>.
            transformPastedHTML: (html) => normalizeHeadings(html),
            attributes: {
                role: 'textbox',
                'aria-multiline': 'true',
                'aria-label': options.label,
                lang: options.locale,
                class: 'crm-prose min-h-48 px-3.5 py-3 outline-none',
            },
        },
        onUpdate: ({ editor }) => options.onUpdate?.(editor),
        onBlur: ({ editor }) => options.onBlur?.(editor),
        onSelectionUpdate: ({ editor }) => options.onState?.(editor),
        onTransaction: ({ editor }) => options.onState?.(editor),
        onCreate: ({ editor }) => options.onState?.(editor),
    });
}
