/**
 * "Accept order…" (orders, user 2026-10-21): ask the component for the reservation summary (the editor saves first),
 * open x-crm.confirm-modal with it, and confirm with the stock signature the summary was computed from. When the
 * server finds that stock changed meanwhile, the dialog stays open with the new numbers and an alert, and the next
 * confirm uses the new signature. Errors before the dialog are shown by the component itself.
 */
window.crmAcceptOrder = async (wire, trigger = document.activeElement) => {
    const prepared = await wire.prepareAccept();

    if (! prepared || ! prepared.dialog) {
        return;
    }

    const store = window.Alpine.store('confirm');
    let signature = prepared.dialog.signature;

    store.ask(Object.assign({}, prepared.dialog, {
        trigger,
        action: async () => {
            const result = await wire.acceptOrder(signature);

            if (result && typeof result === 'object' && result.changed) {
                signature = result.dialog.signature;
                store.summary = result.dialog.summary;
                store.warnings = result.dialog.warnings;
                store.warningTitle = result.dialog.warningTitle ?? '';
                store.note = result.dialog.note ?? '';
                store.error = result.message;

                // The confirm button was disabled while busy and lost focus: put it back inside the dialog, on the
                // alert with the new numbers (read out by screen readers), once the dialog has re-rendered.
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    const modal = document.querySelector('[data-confirm-modal]');
                    (modal?.querySelector('[data-confirm-error]') ?? modal?.querySelector('[data-confirm-cancel]'))?.focus();
                }));

                return false;
            }

            return result;
        },
    }));
};

/**
 * "Issue…" on a draft client invoice (S11): the server saves pending draft edits and returns the confirm dialog
 * (client, delivery, lines, total, due date); confirming issues it with the dialog's signature. When the lines,
 * total or due date changed meanwhile, the dialog stays open with the new numbers (same pattern as Accept order).
 */
window.crmIssueInvoice = async (wire, trigger = document.activeElement) => {
    const prepared = await wire.prepareIssue();

    if (! prepared || ! prepared.dialog) {
        return;
    }

    const store = window.Alpine.store('confirm');
    let signature = prepared.dialog.signature;

    store.ask(Object.assign({}, prepared.dialog, {
        trigger,
        action: async () => {
            const result = await wire.issueInvoice(signature);

            if (result && typeof result === 'object' && result.changed) {
                signature = result.dialog.signature;
                store.summary = result.dialog.summary;
                store.note = result.dialog.note ?? '';
                store.error = result.message;

                requestAnimationFrame(() => requestAnimationFrame(() => {
                    const modal = document.querySelector('[data-confirm-modal]');
                    (modal?.querySelector('[data-confirm-error]') ?? modal?.querySelector('[data-confirm-cancel]'))?.focus();
                }));

                return false;
            }

            return result;
        },
    }));
};

/**
 * "Accept anyway…" over the credit block (S11 Part C): the dialog shows the credit table, the overdue invoices and the
 * usual reservation preview, and asks for a reason. The confirm carries the dialog's signature (stock | credit); when
 * either changed under the lock, the dialog stays open with the new numbers.
 */
window.crmAcceptOverCredit = async (wire, trigger = document.activeElement) => {
    const prepared = await wire.prepareOverride();

    if (! prepared || ! prepared.dialog) {
        return;
    }

    const store = window.Alpine.store('confirm');
    let signature = prepared.dialog.signature;

    store.ask(Object.assign({}, prepared.dialog, {
        trigger,
        action: async (input) => {
            const result = await wire.acceptOverCredit(signature, input?.reason ?? '');

            if (result && typeof result === 'object' && result.changed) {
                signature = result.dialog.signature;
                store.summary = result.dialog.summary;
                store.warnings = result.dialog.warnings;
                store.warningTitle = result.dialog.warningTitle ?? '';
                store.note = result.dialog.note ?? '';
                store.error = result.message;

                requestAnimationFrame(() => requestAnimationFrame(() => {
                    const modal = document.querySelector('[data-confirm-modal]');
                    (modal?.querySelector('[data-confirm-error]') ?? modal?.querySelector('[data-confirm-cancel]'))?.focus();
                }));

                return false;
            }

            return result;
        },
    }));
};

/**
 * "Allocate…" on a payment (S11 Part B): the confirm dialog shows each invoice's new paid amount and status; the
 * confirm carries the dialog's signature, and when the payment or an invoice changed meanwhile the dialog stays open
 * with the fresh numbers (same pattern as Issue / Accept).
 */
window.crmAllocatePayment = async (wire, trigger = document.activeElement) => {
    const prepared = await wire.prepareAllocate();

    if (! prepared || ! prepared.dialog) {
        return;
    }

    const store = window.Alpine.store('confirm');
    let signature = prepared.dialog.signature;

    store.ask(Object.assign({}, prepared.dialog, {
        trigger,
        action: async () => {
            const result = await wire.allocate(signature);

            if (result && typeof result === 'object' && result.changed) {
                signature = result.dialog.signature;
                store.summary = result.dialog.summary;
                store.error = result.message;

                requestAnimationFrame(() => requestAnimationFrame(() => {
                    const modal = document.querySelector('[data-confirm-modal]');
                    (modal?.querySelector('[data-confirm-error]') ?? modal?.querySelector('[data-confirm-cancel]'))?.focus();
                }));

                return false;
            }

            return result;
        },
    }));
};

/**
 * "Open file" on a Telegram attachment (user, 2026-10-23): ask the CRM whether Telegram still has the file (JSON),
 * then start the download in place. "Opening…", and the 410 / 413 / 502 answers, show on the attachment itself.
 */
window.crmTelegramFile = (statusUrl, fallbackMessage) => ({
    state: 'idle',
    message: '',

    async open() {
        if (this.state === 'opening') {
            return;
        }

        this.state = 'opening';
        this.message = '';

        try {
            const response = await fetch(statusUrl, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            let data = {};

            try {
                data = await response.json();
            } catch (error) {
                data = {};
            }

            if (response.ok && data.ok && data.url) {
                this.state = 'opened';
                window.location.href = data.url;

                return;
            }

            this.state = 'error';
            this.message = data.reason && data.message ? data.message : fallbackMessage;
        } catch (error) {
            this.state = 'error';
            this.message = fallbackMessage;
        }
    },
});

/**
 * Supplier invoice file viewer (S13 Part C spec §3.3): each page is asked for through the CRM status URL first (the
 * CRM resolves it from the intake group message), then shown from the CRM stream URL: an image (zoom 50–300 %, fit,
 * rotate) or a PDF (iframe). States per page: loading, ready, gone (410), too_big (413), unreachable (502 / network).
 * pages = [{ status, label }]. Keys with focus inside: + / − zoom, 0 fit, PgUp / PgDn page, R rotate.
 */
window.crmInvoiceFile = (pages, fallbackMessage) => ({
    pages,
    index: 0,
    state: 'idle',
    url: null,
    mime: null,
    reason: null,
    message: '',
    zoom: 100,
    rotation: 0,
    announce: '',

    init() {
        if (this.pages.length) {
            this.load();
        }

        /* The pane may start hidden (phones open on the data tab): measure it whenever its size changes, so the
           image box follows the real width (QA F3 retest). */
        this.$nextTick(() => {
            if (this.$refs.pane && window.ResizeObserver) {
                new ResizeObserver(() => { this.paneWidth = this.$refs.pane.clientWidth; }).observe(this.$refs.pane);
            }
        });
    },

    async load() {
        const page = this.pages[this.index];
        this.state = 'loading';
        this.url = null;
        this.reason = null;
        this.message = '';

        try {
            const response = await fetch(page.status, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            let data = {};

            try {
                data = await response.json();
            } catch (error) {
                data = {};
            }

            if (response.ok && data.ok && data.url) {
                this.url = data.url;
                this.mime = data.mime;
                this.state = 'ready';

                return;
            }

            this.reason = data.reason ?? 'unreachable';
            this.message = data.message ?? fallbackMessage;
            this.state = 'error';
        } catch (error) {
            this.reason = 'unreachable';
            this.message = fallbackMessage;
            this.state = 'error';
        }
    },

    go(step) {
        const next = this.index + step;

        if (next < 0 || next >= this.pages.length) {
            return;
        }

        this.index = next;
        this.zoom = 100;
        this.rotation = 0;
        this.announce = this.pages[next].label;
        this.load();
    },

    zoomBy(step) {
        this.zoom = Math.min(300, Math.max(50, this.zoom + step));
    },

    rotate() {
        this.rotation = (this.rotation + 90) % 360;
        this.$refs.pane?.scrollTo(0, 0);
    },

    naturalWidth: 0,
    naturalHeight: 0,
    paneWidth: 0,

    measure(event) {
        this.naturalWidth = event.target.naturalWidth || 1;
        this.naturalHeight = event.target.naturalHeight || 1;
        this.paneWidth = this.$refs.pane?.clientWidth ?? 0;
    },

    sideways() {
        return this.rotation % 180 !== 0;
    },

    /* The visible box: zoom % of the pane wide, as tall as the (rotated) image. */
    boxWidth() {
        return Math.max(1, (this.paneWidth - 16) * this.zoom / 100);
    },

    boxStyle() {
        if (! this.paneWidth) {
            return 'width:100%';
        }

        const ratio = this.naturalHeight && this.naturalWidth ? this.naturalHeight / this.naturalWidth : 1.4;
        const width = this.boxWidth();
        const height = this.sideways() ? width / ratio : width * ratio;

        return `width:${width}px;height:${height}px`;
    },

    /* Before rotation the image is box-sized, or with the sides swapped when sideways; centred and turned. */
    imgStyle() {
        if (! this.paneWidth) {
            return 'position:relative;left:auto;top:auto;width:100%;transform:none';
        }

        const ratio = this.naturalHeight && this.naturalWidth ? this.naturalHeight / this.naturalWidth : 1.4;
        const width = this.boxWidth();
        const imageWidth = this.sideways() ? width / ratio : width;

        return `width:${imageWidth}px;transform:translate(-50%,-50%) rotate(${this.rotation}deg)`;
    },

    keys(event) {
        const map = { '+': () => this.zoomBy(25), '=': () => this.zoomBy(25), '-': () => this.zoomBy(-25), '0': () => { this.zoom = 100; }, PageDown: () => this.go(1), PageUp: () => this.go(-1), r: () => this.rotate(), R: () => this.rotate() };

        if (event.target.closest('input, textarea, select') || ! map[event.key]) {
            return;
        }

        event.preventDefault();
        map[event.key]();
    },
});

/**
 * Rich-text field of CRM → Website posts and pages (S6; x-crm.rich-text). Tiptap is imported on first use, so it is
 * its own chunk and only these pages load it. The HTML goes to Livewire as a deferred $set on every change (no request
 * per keystroke) and is committed on blur, so the server state (and the unsaved guard) catches up; Save always sends
 * the latest. The editor's typing bubbles as an "input" event, which x-crm.unsaved-guard track-input counts.
 */
window.crmRichText = (config) => {
    let editor = null;
    let lastCommitted = config.content || '';

    const html = (instance) => (instance.isEmpty ? '' : instance.getHTML());

    return {
        ready: false,
        empty: true,
        words: 0,
        active: { bold: false, italic: false, bulletList: false, orderedList: false, blockquote: false, link: false },
        style: 'paragraph',
        canUndo: false,
        canRedo: false,
        link: { open: false, href: '', text: '', editing: false, error: '' },
        image: { open: false, alt: '', decorative: false, caption: '', error: '', progress: 0, busy: false },

        async init() {
            const { createRichTextEditor, isAllowedHref } = await import('./rich-text-editor.js');
            this.isAllowedHref = isAllowedHref;

            editor = createRichTextEditor(this.$refs.editor, {
                content: config.content,
                locale: config.locale,
                label: config.label,
                editable: config.editable,
                onUpdate: (instance) => {
                    this.$wire.$set(config.model, html(instance), false);
                },
                onBlur: (instance) => {
                    const current = html(instance);

                    if (current !== lastCommitted) {
                        lastCommitted = current;
                        this.$wire.$set(config.model, current, true);
                    }
                },
                onState: (instance) => this.refresh(instance),
                onLinkShortcut: () => this.openLink(),
                onEscape: () => this.$refs.after?.focus(),
            });

            this.onReplace = (event) => {
                if (event.detail?.model === config.model && editor) {
                    editor.commands.setContent(event.detail.html || '', { emitUpdate: false });
                    lastCommitted = html(editor);
                    this.refresh(editor);
                }
            };
            window.addEventListener('crm-rich-text-replace', this.onReplace);
            this.ready = true;
        },

        destroy() {
            window.removeEventListener('crm-rich-text-replace', this.onReplace);
            editor?.destroy();
            editor = null;
        },

        refresh(instance) {
            for (const name of Object.keys(this.active)) {
                this.active[name] = instance.isActive(name);
            }

            this.style = instance.isActive('heading', { level: 2 }) ? 'h2' : (instance.isActive('heading', { level: 3 }) ? 'h3' : 'paragraph');
            this.canUndo = instance.can().undo();
            this.canRedo = instance.can().redo();
            this.empty = instance.isEmpty;
            const text = instance.getText().trim();
            this.words = text === '' ? 0 : text.split(/\s+/u).length;
        },

        run(command) {
            if (! editor) {
                return;
            }

            const chain = editor.chain().focus();
            const commands = {
                bold: () => chain.toggleBold(),
                italic: () => chain.toggleItalic(),
                bulletList: () => chain.toggleBulletList(),
                orderedList: () => chain.toggleOrderedList(),
                blockquote: () => chain.toggleBlockquote(),
                undo: () => chain.undo(),
                redo: () => chain.redo(),
            };

            commands[command]?.().run();
        },

        setStyle(value) {
            if (! editor) {
                return;
            }

            const chain = editor.chain().focus();
            (value === 'paragraph' ? chain.setParagraph() : chain.setHeading({ level: value === 'h2' ? 2 : 3 })).run();
        },

        /** Roving tabindex: arrow keys (Home/End) move between the toolbar controls. */
        toolbarKey(event) {
            const controls = [...this.$refs.toolbar.querySelectorAll('[data-tb]:not([disabled])')];
            let index = controls.indexOf(event.target);

            if (index === -1) {
                return;
            }

            index = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: controls.length - 1 }[event.key];

            if (index === undefined) {
                return;
            }

            event.preventDefault();
            const next = controls[(index + controls.length) % controls.length];
            controls.forEach((control) => control.setAttribute('tabindex', control === next ? '0' : '-1'));
            next.focus();
        },

        readingMinutes() {
            return Math.max(1, Math.ceil(this.words / 200));
        },

        openLink() {
            if (! editor || ! config.editable) {
                return;
            }

            const href = editor.getAttributes('link').href || '';

            if (href) {
                editor.chain().extendMarkRange('link').run();
            }

            const { from, to } = editor.state.selection;
            this.link = { open: true, href, text: editor.state.doc.textBetween(from, to, ' '), editing: href !== '', error: '' };
        },

        saveLink() {
            const href = this.link.href.trim();

            if (! this.isAllowedHref(href)) {
                this.link.error = config.messages.linkInvalid;

                return;
            }

            const text = this.link.text.trim() || href;
            const { from, to } = editor.state.selection;
            const chain = editor.chain().focus();

            if (from === to || editor.state.doc.textBetween(from, to, ' ') !== text) {
                chain.insertContent({ type: 'text', text, marks: [{ type: 'link', attrs: { href } }] });
            } else {
                chain.setLink({ href });
            }

            chain.run();
            this.link.open = false;
        },

        removeLink() {
            editor.chain().focus().extendMarkRange('link').unsetLink().run();
            this.link.open = false;
        },

        openImage() {
            if (! editor || ! config.editable || ! config.imagesEnabled) {
                return;
            }

            this.image = { open: true, alt: '', decorative: false, caption: '', error: '', progress: 0, busy: false };
            this.$nextTick(() => {
                if (this.$refs.imageFile) {
                    this.$refs.imageFile.value = '';
                }
            });
        },

        insertImage() {
            const file = this.$refs.imageFile?.files?.[0];

            if (! file) {
                this.image.error = config.messages.imageMissing;

                return;
            }

            if (! this.image.decorative && this.image.alt.trim() === '') {
                this.image.error = config.messages.altMissing;

                return;
            }

            this.image.busy = true;
            this.image.error = '';

            this.$wire.$upload('editorImage', file, async () => {
                const src = await this.$wire.storeEditorImage();
                this.image.busy = false;

                if (! src) {
                    this.image.error = config.messages.imageFailed;

                    return;
                }

                editor.chain().focus().insertContent({
                    type: 'figure',
                    attrs: { src, alt: this.image.decorative ? '' : this.image.alt.trim(), caption: this.image.caption.trim() },
                }).run();
                this.image.open = false;
            }, () => {
                this.image.busy = false;
                this.image.error = config.messages.imageFailed;
            }, (event) => {
                this.image.progress = event.detail?.progress ?? 0;
            });
        },
    };
};

/**
 * CRM top-bar search (S9, App\Livewire\Crm\GlobalSearch, spec .claude/crm/top-bar-search.html #spec). ARIA 1.2
 * combobox; focus stays in the input. The term goes to the server 250 ms after typing stops, only from `min`
 * characters (shorter terms show the hint here, nothing is sent). While a newer term is on its way the old results
 * stay greyed and unclickable, and Enter waits for the new ones. ↑/↓ move through every option (wrapping), Enter opens
 * the highlighted one (nothing highlighted: nothing happens; an exact match is highlighted on arrival), Ctrl/⌘+Enter
 * opens it in a new tab, Esc closes the panel then clears the text, Tab closes and moves on. Ctrl/⌘+K and "/" focus
 * the box: "/" is ignored while typing in a field, Ctrl/⌘+K inside contenteditable (Tiptap's link key) and while a
 * modal or the document drawer is open. Below 901px the box is a full-screen sheet with its own history entry, so
 * Back closes it; it closes when the window crosses 901px.
 */
window.crmGlobalSearch = (config) => ({
    query: '',
    open: false,
    sheetOpen: false,
    isDesktop: window.matchMedia('(min-width: 901px)').matches,
    isMac: /Mac|iPhone|iPad/.test(navigator.userAgentData?.platform ?? navigator.platform ?? ''),
    active: -1,
    renderedTerm: '',
    failed: false,
    enterQueued: false,
    announcement: '',
    timer: null,
    slowTimer: null,

    init() {
        window.matchMedia('(min-width: 901px)').addEventListener('change', (event) => {
            this.isDesktop = event.matches;

            if (this.sheetOpen) {
                this.closeSheet();
            }
        });

        // A failed request (500, offline, expired session): "Search is not available" instead of Livewire's error page.
        this.$wire.$interceptRequest(({ onError, onFailure }) => {
            onError(({ preventDefault }) => {
                preventDefault();
                this.fail();
            });
            onFailure(() => this.fail());
        });
    },

    term() {
        return this.query.trim();
    },

    length() {
        return [...this.term()].length;
    },

    state() {
        if (this.length() < config.min) {
            return 'short';
        }

        if (this.failed) {
            return 'error';
        }

        return this.renderedTerm === '' ? 'loading' : 'results';
    },

    isStale() {
        return this.length() >= config.min && ! this.failed && this.renderedTerm !== this.term();
    },

    busy() {
        return this.isStale();
    },

    moreChars() {
        const missing = config.min - this.length();

        return this.length() > 0 && missing > 0 ? (config.moreChars[missing] ?? '') : '';
    },

    options() {
        const listbox = this.$root.querySelector('#crm-search-listbox');

        return listbox && this.state() === 'results' ? [...listbox.querySelectorAll('[role="option"]')] : [];
    },

    hasOptions() {
        return this.options().length > 0;
    },

    activeId() {
        return this.open && this.active >= 0 && ! this.isStale() ? (this.options()[this.active]?.id ?? null) : null;
    },

    onInput() {
        this.query = this.$refs.input.value;
        this.active = -1;
        this.open = true;
        this.failed = false;
        clearTimeout(this.timer);

        if (this.length() < config.min) {
            this.enterQueued = false;
            this.announcement = '';

            return;
        }

        this.timer = setTimeout(() => this.send(), 250);
    },

    send() {
        const term = [...this.term()].slice(0, config.max).join('');

        if (term === this.renderedTerm) {
            return;
        }

        clearTimeout(this.slowTimer);
        this.slowTimer = setTimeout(() => {
            this.announcement = config.searching;
        }, 1000);
        this.$wire.set('term', term);
    },

    retry() {
        this.failed = false;
        this.renderedTerm = '';
        this.$wire.$refresh();
        this.$refs.input.focus();
    },

    fail() {
        clearTimeout(this.slowTimer);
        this.failed = true;
        this.enterQueued = false;
        this.announcement = config.error;
    },

    /**
     * The server rendered results for data-term: highlight the exact match, announce the count, run a queued Enter.
     */
    rendered(element) {
        this.renderedTerm = element.dataset.term ?? '';

        if (this.renderedTerm === '') {
            return;
        }

        clearTimeout(this.slowTimer);
        this.failed = false;

        if (this.isStale()) {
            return;
        }

        this.active = this.options().findIndex((option) => option.hasAttribute('data-exact'));
        this.announcement = element.dataset.announce ?? '';

        if (this.enterQueued) {
            this.enterQueued = false;

            if (this.active >= 0) {
                this.go(this.options()[this.active], false);
            }
        }
    },

    onKeydown(event) {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();

            if (! this.open) {
                this.open = true;

                return;
            }

            const options = this.options();

            if (! options.length || this.isStale()) {
                return;
            }

            const step = event.key === 'ArrowDown' ? 1 : -1;
            this.active = this.active === -1
                ? (step === 1 ? 0 : options.length - 1)
                : (this.active + step + options.length) % options.length;
            options[this.active].scrollIntoView({ block: 'nearest' });

            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();

            if (this.isStale()) {
                this.enterQueued = true;

                return;
            }

            const option = this.active >= 0 ? this.options()[this.active] : null;

            if (option) {
                this.go(option, event.ctrlKey || event.metaKey);
            }

            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();

            if (this.sheetOpen && ! this.isDesktop) {
                this.closeSheet();
            } else if (this.open) {
                this.open = false;
                this.active = -1;
            } else {
                this.clear();
            }

            return;
        }

        if (event.key === 'Tab' && this.isDesktop) {
            this.open = false;
        }
    },

    onFocusOut(event) {
        if (this.isDesktop && ! this.$refs.box.contains(event.relatedTarget)) {
            this.open = false;
        }
    },

    clear() {
        this.$refs.input.value = '';
        this.onInput();
        this.$refs.input.focus();
    },

    go(option, newTab) {
        if (newTab) {
            window.open(option.href, '_blank', 'noopener');

            return;
        }

        this.open = false;

        // From the phone sheet the current entry is the sheet's own (pushed on open): replace it with the result, so
        // one Back returns to the page the search was opened on.
        if (this.sheetOpen && history.state?.crmSearchSheet) {
            window.location.replace(option.href);

            return;
        }

        window.location.assign(option.href);
    },

    /**
     * A plain tap on a result in the phone sheet goes through go() (replaces the sheet's history entry); Ctrl/⌘ and
     * middle clicks, and every click on desktop, stay native links.
     */
    onOptionClick(event) {
        const option = event.target.closest('[role="option"]');

        if (! option || ! this.sheetOpen || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }

        event.preventDefault();
        this.go(option, false);
    },

    openSheet() {
        if (this.sheetOpen) {
            return;
        }

        this.sheetOpen = true;
        this.open = true;

        try {
            history.pushState({ crmSearchSheet: true }, '');
        } catch (error) {
            // No history (sandboxed frame): Close and Esc still work.
        }

        this.$nextTick(() => requestAnimationFrame(() => {
            this.$refs.input.focus();
            this.$refs.input.select();
        }));
    },

    closeSheet() {
        if (! this.sheetOpen) {
            return;
        }

        if (history.state?.crmSearchSheet) {
            history.back();

            return;
        }

        this.onPopState();
    },

    onPopState() {
        if (! this.sheetOpen) {
            return;
        }

        this.sheetOpen = false;
        this.open = false;

        if (! this.isDesktop) {
            this.$nextTick(() => this.$refs.trigger.focus());
        }
    },

    /**
     * Ctrl/⌘+K and "/" from anywhere on the page.
     */
    shortcut(event) {
        const target = event.target instanceof Element ? event.target : null;
        const isK = (event.key === 'k' || event.key === 'K') && (event.ctrlKey || event.metaKey) && ! event.altKey;
        const isSlash = event.key === '/' && ! event.ctrlKey && ! event.metaKey && ! event.altKey;

        if (! isK && ! isSlash) {
            return;
        }

        if (target?.closest('[contenteditable]:not([contenteditable="false"])')) {
            return;
        }

        if (isSlash && target?.closest('input, textarea, select')) {
            return;
        }

        if (isK && target === this.$refs.input) {
            event.preventDefault();
            this.$refs.input.select();

            return;
        }

        if (this.$root.closest('[inert]') || window.Alpine.store('confirm')?.open || this.otherDialogOpen()) {
            return;
        }

        event.preventDefault();

        if (! this.isDesktop) {
            this.openSheet();

            return;
        }

        this.open = true;
        this.$refs.input.focus();
        this.$refs.input.select();
    },

    otherDialogOpen() {
        return [...document.querySelectorAll('[aria-modal="true"]')]
            .some((dialog) => ! this.$root.contains(dialog) && dialog.getClientRects().length > 0);
    },
});
