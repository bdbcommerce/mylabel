/**
 * Storefront shell behaviour (layouts/shop.blade.php). Alpine comes with Livewire; nothing from the CRM bundle
 * (resources/js/app.js) is loaded here.
 *
 * shopShell: one layer open at a time (the menu drawer or the Katalog mega menu).
 *
 * - Modal layers (the menu drawer; the Katalog below 1024px): lock page scroll, move focus in once the layer is
 *   really visible, keep Tab inside (and pull focus back in if it is outside), close on Esc / backdrop / close
 *   button and return focus to the button that opened them.
 * - Katalog from 1024px (isDesktop): a non-modal disclosure dropping down under the header (--cat-top). Page
 *   scroll stays on; it closes on Esc (focus back to Katalog), an outside click, scrolling the page, or Tab past its
 *   last link (focus continues to the search box). Groups: roving tabindex, ↑/↓/Home/End, → or Enter into the
 *   panel, ← back; hover switches groups after an intent delay, longer while the pointer heads for the panel.
 * - Katalog below 1024px: a two-level drill-down (groups → one group's panel, with Back).
 */
const focusableSelector = 'a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])';
const desktopQuery = '(min-width: 1024px)';

/** Hover intent: switch quickly on a deliberate hover, wait longer while the pointer heads for the panel. */
const hoverDelayMs = 70;
const aimingDelayMs = 320;

/** Pointer positions older than this (ms) don't count towards the aim; an aiming wait is renewed at most this often. */
const trailWindowMs = 120;
const maxAimingWaits = 2;

/** Scrolling the page this far (px) closes the desktop Katalog. */
const scrollCloseDistance = 48;

const isVisible = (element) => element !== null && element !== undefined && element.getClientRects().length > 0;

const pointInTriangle = (p, a, b, c) => {
    const side = (p1, p2, p3) => (p1.x - p3.x) * (p2.y - p3.y) - (p2.x - p3.x) * (p1.y - p3.y);
    const d1 = side(p, a, b);
    const d2 = side(p, b, c);
    const d3 = side(p, c, a);

    return ! ((d1 < 0 || d2 < 0 || d3 < 0) && (d1 > 0 || d2 > 0 || d3 > 0));
};

/**
 * A form modal was opened (S5): a sent form starts over (contact details kept), then the opener's text is filled in
 * when the field is still empty.
 */
window.shopFormOpened = async (wire, field, prefill) => {
    if (wire.sent) {
        await wire.again();
    }

    if (prefill && ! wire[field]) {
        wire[field] = prefill;
    }
};

document.addEventListener('alpine:init', () => {
    window.Alpine.data('shopShell', () => ({
        layer: null,
        opener: null,
        isDesktop: window.matchMedia(desktopQuery).matches,

        megaActive: 0,
        megaDrilled: false,
        megaHoverIndex: null,
        megaHoverTimer: null,
        megaTrail: [],
        megaHoverAiming: false,
        megaScrollStart: 0,

        init() {
            window.matchMedia(desktopQuery).addEventListener('change', (event) => {
                // The Katalog changes role (modal dialog ↔ disclosure) at the breakpoint: close it rather than morph.
                if (this.layer === 'catalog') {
                    this.close(false);
                }

                this.isDesktop = event.matches;
                this.megaDrilled = false;
            });
        },

        isOpen(name) {
            return this.layer === name;
        },

        isModal() {
            return this.layer !== null && ! (this.layer === 'catalog' && this.isDesktop);
        },

        locksScroll() {
            return this.isModal();
        },

        toggle(name, event) {
            if (this.layer === name) {
                this.close();

                return;
            }

            this.open(name, event?.currentTarget ?? document.activeElement);
        },

        open(name, opener) {
            // From inside the menu drawer, return focus to the header's menu button rather than to a hidden one.
            this.opener = opener?.closest('[data-shop-layer]') ? this.$refs.menuButton : opener;
            this.layer = name;

            if (name === 'catalog') {
                this.megaDrilled = false;
                this.megaHoverIndex = null;
                this.updateCatalogTop();
                this.megaScrollStart = window.scrollY;
            }

            this.focusWhenVisible(() => {
                const layer = this.currentLayer();

                if (name === 'catalog') {
                    return this.megaGroupButton(this.megaActive);
                }

                return layer?.querySelector('[data-autofocus]') ?? this.focusables(layer)[0];
            });
        },

        close(restoreFocus = true) {
            if (this.layer === null) {
                return;
            }

            this.layer = null;
            this.megaCancelHover();

            if (restoreFocus && this.opener && document.contains(this.opener)) {
                this.opener.focus({ preventScroll: true });
            }
        },

        currentLayer() {
            return this.layer ? document.querySelector(`[data-shop-layer="${this.layer}"]`) : null;
        },

        focusables(container) {
            if (! container) {
                return [];
            }

            return Array.from(container.querySelectorAll(focusableSelector))
                .filter((element) => ! element.classList.contains('layer-backdrop')
                    && element.getAttribute('tabindex') !== '-1'
                    && isVisible(element));
        },

        /**
         * Focus the target once it is rendered: x-show may not have removed display:none yet on the next tick (QA D3),
         * so retry for a few frames until the element has a box.
         */
        focusWhenVisible(resolveTarget, frames = 12) {
            const attempt = (remaining) => {
                const target = resolveTarget();

                if (isVisible(target)) {
                    target.focus({ preventScroll: true });

                    return;
                }

                if (remaining > 0) {
                    requestAnimationFrame(() => attempt(remaining - 1));
                }
            };

            this.$nextTick(() => attempt(frames));
        },

        updateCatalogTop() {
            if (! this.$refs.searchRow) {
                return;
            }

            const bottom = this.$refs.searchRow.getBoundingClientRect().bottom;
            document.documentElement.style.setProperty('--cat-top', `${Math.max(0, Math.round(bottom))}px`);
        },

        onKeydown(event) {
            if (this.layer === null) {
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                this.close();

                return;
            }

            if (event.key !== 'Tab') {
                return;
            }

            const layer = this.currentLayer();
            const focusables = this.focusables(layer);

            if (focusables.length === 0) {
                return;
            }

            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            const active = document.activeElement;

            if (! this.isModal()) {
                this.onDesktopCatalogTab(event, layer, first, last, active);

                return;
            }

            // Focus somehow outside the modal layer (a missed initial focus, a click on the page behind): pull it in.
            if (! layer.contains(active)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();

                return;
            }

            if (event.shiftKey && active === first) {
                event.preventDefault();
                last.focus();
            } else if (! event.shiftKey && active === last) {
                event.preventDefault();
                first.focus();
            }
        },

        /**
         * Desktop Katalog Tab order, as if the panel sat right after the Katalog button: Katalog → active group →
         * panel links → (closes) search box; Shift+Tab from the active group goes back to Katalog.
         */
        onDesktopCatalogTab(event, layer, first, last, active) {
            const toggleButton = this.$refs.catalogButton;

            if (active === toggleButton && ! event.shiftKey) {
                event.preventDefault();
                this.megaGroupButton(this.megaActive)?.focus();

                return;
            }

            if (! layer.contains(active)) {
                return;
            }

            if (event.shiftKey && active === first) {
                event.preventDefault();
                toggleButton?.focus();
            } else if (! event.shiftKey && active === last) {
                event.preventDefault();
                this.close(false);
                (document.getElementById('shop-search') ?? toggleButton)?.focus();
            }
        },

        /** Desktop Katalog: focus moving anywhere but the menu or its button closes it (non-modal disclosure). */
        onFocusIn(event) {
            if (this.layer !== 'catalog' || this.isModal()) {
                return;
            }

            const layer = this.currentLayer();

            if (layer?.contains(event.target) || event.target === this.$refs.catalogButton) {
                return;
            }

            this.close(false);
        },

        /**
         * Any [data-shop-open="offer|callback"] opens that form modal (S5); data-shop-prefill pre-fills its text field.
         * The modal's Livewire form hears "shop-form-opened" (window.shopFormOpened).
         */
        openForm(name, opener) {
            this.open(name, opener);
            window.dispatchEvent(new CustomEvent('shop-form-opened', { detail: { name, prefill: opener?.dataset?.shopPrefill ?? '' } }));
        },

        onWindowClick(event) {
            const formOpener = event.target instanceof Element ? event.target.closest('[data-shop-open]') : null;

            if (formOpener && ! formOpener.closest('[data-shop-layer="' + formOpener.dataset.shopOpen + '"]')) {
                event.preventDefault();
                this.openForm(formOpener.dataset.shopOpen, formOpener);

                return;
            }

            if (this.layer !== 'catalog' || this.isModal() || ! (event.target instanceof Element)) {
                return;
            }

            if (this.currentLayer()?.querySelector('.drawer')?.contains(event.target) || event.target.closest('[data-shop-catalog-toggle]')) {
                return;
            }

            this.close(false);
        },

        onWindowScroll() {
            if (this.layer !== 'catalog' || this.isModal()) {
                return;
            }

            if (Math.abs(window.scrollY - this.megaScrollStart) > scrollCloseDistance) {
                const focusInside = this.currentLayer()?.contains(document.activeElement);
                this.close(focusInside);

                return;
            }

            this.updateCatalogTop();
        },

        /* ----- Katalog groups and panels ----- */

        megaGroupButtons() {
            return Array.from(this.currentLayer()?.querySelectorAll('[data-mega-group]') ?? []);
        },

        megaGroupButton(index) {
            return this.currentLayer()?.querySelector(`[data-mega-group="${index}"]`) ?? null;
        },

        megaPanel(index) {
            return this.currentLayer()?.querySelector(`[data-mega-panel="${index}"]`) ?? null;
        },

        megaShow(index) {
            this.megaCancelHover();
            this.megaActive = index;
        },

        /** Click / Enter / Space on a group: desktop shows its panel (keyboard: and moves into it); phones drill in. */
        megaChoose(index, event) {
            this.megaShow(index);

            if (! this.isDesktop) {
                this.megaDrilled = true;
                this.focusWhenVisible(() => this.megaPanel(index)?.querySelector('h3'));

                return;
            }

            // event.detail is 0 for a keyboard-triggered click.
            if (event?.detail === 0) {
                this.megaFocusPanel(index);
            }
        },

        megaBack() {
            const index = this.megaActive;
            this.megaDrilled = false;
            this.focusWhenVisible(() => this.megaGroupButton(index));
        },

        megaFocusGroup(index) {
            if (this.isDesktop) {
                this.megaShow(index);
            }
        },

        megaFocusPanel(index) {
            this.focusWhenVisible(() => this.focusables(this.megaPanel(index))[0]);
        },

        megaGroupKeydown(event, index) {
            const buttons = this.megaGroupButtons();
            const count = buttons.length;
            const moves = { ArrowDown: index + 1, ArrowUp: index - 1, Home: 0, End: count - 1 };

            if (event.key in moves) {
                event.preventDefault();
                buttons[(moves[event.key] + count) % count]?.focus();

                return;
            }

            if (event.key === 'ArrowRight' && this.isDesktop) {
                event.preventDefault();
                this.megaShow(index);
                this.megaFocusPanel(index);
            }
        },

        /** Inside a desktop panel: ↑/↓ step through its links, ← goes back to the group. */
        megaPanelKeydown(event) {
            if (! this.isDesktop) {
                return;
            }

            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                this.megaGroupButton(this.megaActive)?.focus();

                return;
            }

            if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
                return;
            }

            const links = this.focusables(this.megaPanel(this.megaActive));
            const position = links.indexOf(document.activeElement);

            if (position === -1) {
                return;
            }

            event.preventDefault();
            links[Math.min(links.length - 1, Math.max(0, position + (event.key === 'ArrowDown' ? 1 : -1)))]?.focus();
        },

        /** Record a pointer position; only the last trailWindowMs count, so a pause leaves no stale start point. */
        megaRecordPoint(event) {
            this.megaTrail.push({ x: event.clientX, y: event.clientY, at: performance.now() });
            this.megaPruneTrail();
        },

        /**
         * Keep the points of the last trailWindowMs plus the newest older one: after a pause that one is where the
         * pointer rested, the right start for the next movement (older points would point the wrong way).
         */
        megaPruneTrail() {
            const cutoff = performance.now() - trailWindowMs;
            const firstRecent = this.megaTrail.findIndex((point) => point.at >= cutoff);
            const keepFrom = firstRecent === -1 ? this.megaTrail.length - 1 : Math.max(0, firstRecent - 1);
            this.megaTrail = this.megaTrail.slice(keepFrom).slice(-8);
        },

        megaTrackPointer(event) {
            this.megaRecordPoint(event);

            if (this.megaHoverTimer === null) {
                return;
            }

            // Re-check a pending switch on every move: heading for the panel → the long wait; turned away → the short one.
            const aiming = this.megaAimingAtPanel();

            if (aiming !== this.megaHoverAiming) {
                this.megaScheduleHover(this.megaHoverIndex, aiming);
            }
        },

        /**
         * Is the pointer moving towards the open panel? The movement over the last trailWindowMs must go right and end
         * inside the triangle from its start to the panel's left edge (menu-aim).
         */
        megaAimingAtPanel() {
            const panel = this.megaPanel(this.megaActive);
            this.megaPruneTrail();

            if (! isVisible(panel) || this.megaTrail.length < 2) {
                return false;
            }

            const from = this.megaTrail[0];
            const to = this.megaTrail[this.megaTrail.length - 1];
            const rect = panel.getBoundingClientRect();

            return to.x > from.x
                && pointInTriangle(to, from, { x: rect.left, y: rect.top - 40 }, { x: rect.left, y: rect.bottom + 40 });
        },

        megaPointerEnter(index, event) {
            if (! this.isDesktop || event.pointerType === 'touch') {
                return;
            }

            this.megaRecordPoint(event);
            this.megaHoverIndex = index;
            this.megaScheduleHover(index, this.megaAimingAtPanel());
        },

        /**
         * Show group `index` after the hover delay, or the longer aiming delay. When an aiming wait ends the aim is
         * checked again: still heading for the panel → wait again (at most maxAimingWaits times); stopped or turned
         * away → switch.
         */
        megaScheduleHover(index, aiming, waits = 0) {
            clearTimeout(this.megaHoverTimer);
            this.megaHoverAiming = aiming;
            this.megaHoverTimer = setTimeout(() => {
                this.megaHoverTimer = null;

                if (this.megaHoverIndex !== index) {
                    return;
                }

                if (aiming && waits < maxAimingWaits && this.megaAimingAtPanel()) {
                    this.megaScheduleHover(index, true, waits + 1);

                    return;
                }

                this.megaShow(index);
            }, aiming ? aimingDelayMs : hoverDelayMs);
        },

        megaPointerLeave() {
            this.megaHoverIndex = null;
        },

        megaCancelHover() {
            clearTimeout(this.megaHoverTimer);
            this.megaHoverTimer = null;
        },
    }));
});

/**
 * shopCatalog (livewire/shop/category.blade.php): below 1000px the filter panel is a full-screen modal dialog
 * (opens from the Filters button, focus moves in and stays in, Esc / Close / "Show N products" close it and focus
 * returns to the button; page scroll is locked meanwhile). From 1000px it is a sticky side panel and nothing here
 * applies. "Show more" loads the next 24 through Livewire and moves focus to the first new product.
 */
const filtersDialogQuery = '(max-width: 999px)';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('shopCatalog', () => ({
        filtersOpen: false,

        init() {
            window.matchMedia(filtersDialogQuery).addEventListener('change', (event) => {
                if (! event.matches && this.filtersOpen) {
                    this.closeFilters(false);
                }
            });
        },

        openFilters() {
            if (! window.matchMedia(filtersDialogQuery).matches) {
                return;
            }

            this.filtersOpen = true;
            document.documentElement.style.overflow = 'hidden';
            this.$nextTick(() => this.filterFocusables()[0]?.focus());
        },

        closeFilters(restoreFocus = true) {
            if (! this.filtersOpen) {
                return;
            }

            this.filtersOpen = false;
            document.documentElement.style.overflow = '';

            if (restoreFocus) {
                this.$refs.filtersButton?.focus({ preventScroll: true });
            }
        },

        filterFocusables() {
            return Array.from(this.$refs.filters?.querySelectorAll(focusableSelector) ?? [])
                .filter((element) => isVisible(element) && element.getAttribute('tabindex') !== '-1');
        },

        trapFocus(event) {
            if (! this.filtersOpen) {
                return;
            }

            const focusables = this.filterFocusables();

            if (focusables.length === 0) {
                return;
            }

            const first = focusables[0];
            const last = focusables[focusables.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (! event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },

        showMore(shownCount) {
            // Alpine magics ($root, $nextTick) aren't reliable once Livewire has morphed the list, so everything the
            // callback needs is taken now. The promise settles after the morph; one frame later the new cards are
            // laid out and the first of them gets focus.
            const wire = this.$wire;
            const selector = `[data-card-index="${shownCount}"] [data-card-link]`;

            wire.loadMore().then(() => {
                window.requestAnimationFrame(() => document.querySelector(selector)?.focus());
            });
        },
    }));
});

/**
 * Per-language URLs: the UZ/RU/EN switch and the "other language" bar are plain links to the same page in that
 * language. A click remembers the pick (cookie shop_locale, one year; ShopLocale::savedChoice() reads it) and carries
 * the page's current query string, which Livewire may have changed since the page was rendered (filters, sort).
 */
document.addEventListener('click', (event) => {
    const link = event.target instanceof Element ? event.target.closest('a[data-shop-locale]') : null;

    if (! link) {
        return;
    }

    document.cookie = `shop_locale=${encodeURIComponent(link.dataset.shopLocale)}; path=/; max-age=31536000; SameSite=Lax`;

    const url = new URL(link.href, window.location.href);
    url.search = window.location.search;
    link.href = url.toString();
});

/**
 * Compare list (Storefront Phase 2b): up to data-compare-max products of ONE category, kept in localStorage
 * ("shop-compare", wrapped in try/catch: private modes may refuse storage) and synced between tabs. Each item:
 * { id, name, category, categoryName }. Ticking a product of another category asks first (pending → the dialog in
 * x-shop.compare-layer); a fifth product is refused with a message. The compare page URL carries the ids.
 */
const compareStorageKey = 'shop-compare';

const readCompare = () => {
    try {
        const stored = JSON.parse(window.localStorage.getItem(compareStorageKey) ?? '[]');

        return Array.isArray(stored) ? stored.filter((item) => item && Number.isInteger(item.id)) : [];
    } catch (error) {
        return [];
    }
};

/**
 * forms: { zero, one, few, many, other } with a :count placeholder (lang shop.compare_list.count etc.). The form is
 * the page language's CLDR plural category (Intl.PluralRules: ru 1/21 → one, 2–4/22 → few, 5–20/11 → many; uz/en
 * 1 → one, else other); 0 uses `zero` when there is one.
 */
const pluralRules = {};

const pluralLabel = (forms, count) => {
    const locale = document.documentElement.lang || 'uz';
    let category = 'other';

    try {
        pluralRules[locale] ??= new Intl.PluralRules(locale);
        category = pluralRules[locale].select(count);
    } catch (error) {
        category = count === 1 ? 'one' : 'other';
    }

    const template = (count === 0 ? forms?.zero : null) ?? forms?.[category] ?? forms?.other ?? '';

    return template.replaceAll(':count', String(count));
};

document.addEventListener('alpine:init', () => {
    const body = document.body;
    const max = Number.parseInt(body?.dataset.compareMax ?? '4', 10) || 4;
    let strings = {};

    try {
        strings = JSON.parse(document.querySelector('[data-compare-strings]')?.dataset.compareStrings ?? '{}');
    } catch (error) {
        strings = {};
    }

    window.Alpine.store('compare', {
        items: readCompare().slice(0, max),
        pending: null,
        pendingOpener: null,
        message: '',
        announcement: '',
        messageTimer: null,

        save() {
            try {
                window.localStorage.setItem(compareStorageKey, JSON.stringify(this.items));
            } catch (error) {
                // Storage refused: the list still works on this page.
            }
        },

        has(id) {
            return this.items.some((item) => item.id === id);
        },

        url() {
            const base = body?.dataset.compareUrl ?? '/compare';

            return this.items.length ? `${base}?ids=${this.items.map((item) => item.id).join(',')}` : base;
        },

        countLabel() {
            return pluralLabel(strings.count ?? {}, this.items.length);
        },

        say(text, visible = false) {
            this.announcement = text;
            clearTimeout(this.messageTimer);
            this.message = visible ? text : '';

            if (visible) {
                this.messageTimer = setTimeout(() => {
                    this.message = '';
                }, 6000);
            }
        },

        /** Tick: add (asks first for another category; refused when full). Returns whether it is now in the list. */
        add(item, opener = null) {
            if (this.has(item.id)) {
                return true;
            }

            if (this.items.length && this.items[0].category !== item.category) {
                this.pending = item;
                this.pendingOpener = opener;

                return false;
            }

            if (this.items.length >= max) {
                this.say(strings.full ?? '', true);

                return false;
            }

            this.items = [...this.items, item];
            this.save();
            this.say((strings.added ?? '').replace(':name', item.name));

            return true;
        },

        remove(id) {
            const item = this.items.find((entry) => entry.id === id);
            this.items = this.items.filter((entry) => entry.id !== id);
            this.save();

            if (item) {
                this.say((strings.removed ?? '').replace(':name', item.name));
            }
        },

        clear() {
            this.items = [];
            this.save();
            this.say('');
        },

        /** The compare page's list (a shared link) becomes the visitor's list; an empty page leaves it alone. */
        adopt(items) {
            if (Array.isArray(items) && items.length) {
                this.items = items.slice(0, max);
                this.save();
            }
        },

        replaceWith(items) {
            this.items = (items ?? []).slice(0, max);
            this.save();
        },
    });

    window.addEventListener('storage', (event) => {
        if (event.key === compareStorageKey) {
            window.Alpine.store('compare').items = readCompare().slice(0, max);
        }
    });

    // The compare page removed or cleared products (Livewire dispatch).
    window.addEventListener('shop-compare-replace', (event) => {
        window.Alpine.store('compare').replaceWith(event.detail?.items ?? []);
    });

    window.Alpine.data('shopCompareTick', (item) => ({
        item,

        checked() {
            return this.$store.compare.has(this.item.id);
        },

        toggle(event) {
            const box = event.target;

            if (box.checked) {
                box.checked = this.$store.compare.add(this.item, box);
            } else {
                this.$store.compare.remove(this.item.id);
            }
        },
    }));

    window.Alpine.data('shopCompareLayer', () => ({
        init() {
            this.$watch('$store.compare.pending', (pending) => {
                if (pending) {
                    this.$nextTick(() => this.$refs.replaceButton?.focus());
                }
            });
            this.$watch('$store.compare.items', () => this.updateSpacing());
            this.updateSpacing();
        },

        barVisible() {
            return this.$store.compare.items.length > 0 && ! document.querySelector('[data-shop-compare-page]');
        },

        updateSpacing() {
            document.body.classList.toggle('has-cmp-bar', this.barVisible());
            this.$nextTick(() => syncBottomBars());
        },

        replaceText() {
            const store = this.$store.compare;

            return store.pending
                ? (strings.replaceText ?? '').replace(':current', store.items[0]?.categoryName ?? '').replace(':name', store.pending.name)
                : '';
        },

        finish() {
            const opener = this.$store.compare.pendingOpener;
            this.$store.compare.pending = null;
            this.$store.compare.pendingOpener = null;

            if (opener && document.contains(opener)) {
                opener.focus();
            }
        },

        replace() {
            const store = this.$store.compare;
            const item = store.pending;
            store.items = [];
            store.add(item);
            this.finish();
        },

        keep() {
            this.finish();
        },

        trap(event) {
            const focusables = Array.from(this.$refs.dialog.querySelectorAll('.cmp-dialog-box button'));
            const first = focusables[0];
            const last = focusables[focusables.length - 1];

            if (! this.$refs.dialog.contains(document.activeElement)) {
                event.preventDefault();
                first.focus();
            } else if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (! event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },
    }));

    /**
     * Search box with suggestions (x-shop.search-box): ARIA 1.2 combobox + listbox. Asks the suggest endpoint 200 ms
     * after typing stops, from `min` characters; a newer request aborts the older one. ↑/↓ move through the options
     * (the last one is "all results"), Enter opens the highlighted one or submits the form, Esc closes (a second Esc
     * clears), Tab leaves. A polite live region says how many suggestions there are.
     */
    window.Alpine.data('shopSearch', (config) => ({
        items: [],
        active: -1,
        open: false,
        status: '',
        timer: null,
        controller: null,
        lastQuery: '',

        isOpen() {
            return this.open && this.items.length > 0;
        },

        optionId(index) {
            return `${config.listId}-${index}`;
        },

        activeId() {
            return this.isOpen() && this.active >= 0 ? this.optionId(this.active) : null;
        },

        query() {
            return (this.$refs.input?.value ?? '').trim();
        },

        onFocus() {
            if (this.items.length && this.query() === this.lastQuery) {
                this.open = true;
            }
        },

        onFocusOut(event) {
            if (! this.$root.contains(event.relatedTarget)) {
                this.close();
            }
        },

        onInput() {
            clearTimeout(this.timer);
            const query = this.query();

            if ([...query].length < config.min) {
                this.controller?.abort();
                this.items = [];
                this.active = -1;
                this.open = false;
                this.status = '';

                return;
            }

            this.timer = setTimeout(() => this.load(query), 200);
        },

        async load(query) {
            this.controller?.abort();
            this.controller = new AbortController();
            const url = new URL(config.url, window.location.href);
            url.searchParams.set('q', query);

            if (config.models) {
                url.searchParams.set('only', 'models');
            }

            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: this.controller.signal });

                if (! response.ok) {
                    return;
                }

                const data = await response.json();

                if (query !== this.query()) {
                    return;
                }

                const items = data.items ?? [];
                const count = items.length;

                if (data.all_url) {
                    items.push({ type: 'all', label: data.all_label, detail: '', url: data.all_url });
                }

                this.items = items;
                this.lastQuery = query;
                this.active = -1;
                this.open = document.activeElement === this.$refs.input;
                this.status = pluralLabel(config.countLabels ?? {}, count);
            } catch (error) {
                // Aborted by a newer request or offline: keep what is shown.
            }
        },

        onKeydown(event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (! this.items.length) {
                    return;
                }

                event.preventDefault();
                this.open = true;
                const step = event.key === 'ArrowDown' ? 1 : -1;
                this.active = this.active === -1 && step === -1
                    ? this.items.length - 1
                    : (this.active + step + this.items.length) % this.items.length;
                document.getElementById(this.optionId(this.active))?.scrollIntoView({ block: 'nearest' });

                return;
            }

            if (event.key === 'Enter' && this.isOpen() && this.active >= 0) {
                event.preventDefault();
                this.go(this.active);

                return;
            }

            if (event.key === 'Escape') {
                if (this.isOpen()) {
                    event.preventDefault();
                    event.stopPropagation();
                    this.close();
                } else if (this.$refs.input.value !== '') {
                    event.preventDefault();
                    event.stopPropagation();
                    this.$refs.input.value = '';
                    this.items = [];
                    this.status = '';
                }
            }
        },

        onSubmit(event) {
            if (this.query() === '') {
                event.preventDefault();
                this.$refs.input.focus();
            }
        },

        go(index) {
            const item = this.items[index];

            if (! item) {
                return;
            }

            if (item.value) {
                this.$refs.input.value = item.value;
            }

            this.close();
            window.location.assign(item.url);
        },

        close() {
            this.open = false;
            this.active = -1;
        },
    }));
});

/**
 * Quote List (S4). The list itself lives in the server session (App\Services\Shop\QuoteList); the browser only keeps
 * what the page shows: the line count and the product ids (seeded from <body data-quote>), for the header counter,
 * the phone Quote List bar and the "In your list" states.
 *
 * - add() / addSaas() send a Livewire event to App\Livewire\Shop\QuoteHub (one request at a time: `busy`); the hub
 *   answers with the window event shop-quote-updated { ok, count, ids, message }, which the Quote List page also
 *   sends after a change. A message shows in the toast (8 s, kept while hovered or focused; "Open list" when ok) and
 *   is read out by the polite live region.
 * - shopBuyQty: the product page's quantity (1–9,999), shared by the buy box and the phone price bar.
 * - shopConfirm: a small confirm dialog (Quote List "Clear"): focus goes to Cancel, Tab stays inside, Esc / backdrop /
 *   Cancel close it and focus returns to the button that opened it. Never the browser's confirm().
 */
const quoteMaxQty = 9999;
const quoteToastMs = 8000;
const quoteBusyTimeoutMs = 10000;

const clampQuoteQty = (value) => {
    const number = Number.parseInt(String(value ?? '').replace(/\D/g, ''), 10);

    return Number.isFinite(number) ? Math.min(quoteMaxQty, Math.max(1, number)) : 1;
};

document.addEventListener('alpine:init', () => {
    const body = document.body;
    let seed = {};
    let strings = {};

    try {
        seed = JSON.parse(body?.dataset.quote ?? '{}');
        strings = JSON.parse(body?.dataset.quoteStrings ?? '{}');
    } catch (error) {
        seed = seed ?? {};
    }

    window.Alpine.store('quote', {
        count: Number(seed.count) || 0,
        ids: Array.isArray(seed.ids) ? seed.ids.map(Number) : [],
        busy: false,
        busyTimer: null,
        toast: '',
        ok: true,
        announcement: '',
        toastTimer: null,
        held: false,

        has(id) {
            return this.ids.includes(Number(id));
        },

        countLabel() {
            return pluralLabel(strings.count ?? {}, this.count);
        },

        itemsLabel() {
            return pluralLabel(strings.items ?? {}, this.count);
        },

        barVisible() {
            return this.count > 0 && ! body?.hasAttribute('data-quote-bar-off');
        },

        add(productId, qty = 1) {
            this.send('shop-quote-add', { productId: Number(productId), qty: clampQuoteQty(qty) });
        },

        addSaas(productId, values, months) {
            this.send('shop-quote-add-saas', { productId: Number(productId), values, months: Number(months) });
        },

        send(event, params) {
            if (this.busy || ! window.Livewire) {
                return;
            }

            this.busy = true;
            clearTimeout(this.busyTimer);
            this.busyTimer = setTimeout(() => {
                this.busy = false;
            }, quoteBusyTimeoutMs);
            window.Livewire.dispatch(event, params);
        },

        updated(detail) {
            this.busy = false;
            clearTimeout(this.busyTimer);

            if (Number.isInteger(detail?.count)) {
                this.count = detail.count;
            }

            if (Array.isArray(detail?.ids)) {
                this.ids = detail.ids.map(Number);
            }

            if (detail?.message) {
                this.show(detail.message, detail.ok !== false);
            }
        },

        show(message, ok) {
            this.ok = ok;
            this.toast = message;
            // Cleared first, so the same text twice is read out twice.
            this.announcement = '';
            setTimeout(() => {
                this.announcement = message;
            }, 50);
            this.armToast();
        },

        armToast() {
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(() => {
                if (! this.held) {
                    this.toast = '';
                }
            }, quoteToastMs);
        },

        holdToast() {
            this.held = true;
            clearTimeout(this.toastTimer);
        },

        releaseToast() {
            this.held = false;

            if (this.toast) {
                this.armToast();
            }
        },

        hideToast() {
            this.held = false;
            this.toast = '';
            clearTimeout(this.toastTimer);
        },
    });

    window.addEventListener('shop-quote-updated', (event) => {
        window.Alpine.store('quote').updated(event.detail ?? {});
    });

    window.Alpine.data('shopBuyQty', () => ({
        qty: 1,

        setQty(value) {
            this.qty = clampQuoteQty(value);
        },
    }));

    window.Alpine.data('shopConfirm', () => ({
        shown: false,
        opener: null,

        open(event) {
            this.opener = event?.currentTarget ?? document.activeElement;
            this.shown = true;
            this.$nextTick(() => this.$refs.cancel?.focus());
        },

        close(restoreFocus = true) {
            this.shown = false;

            if (restoreFocus && this.opener && document.contains(this.opener)) {
                this.opener.focus();
            }
        },

        trap(event) {
            const dialog = event.currentTarget;
            const focusables = Array.from(dialog.querySelectorAll('.cmp-dialog-box button'));
            const first = focusables[0];
            const last = focusables[focusables.length - 1];

            if (! dialog.contains(document.activeElement)) {
                event.preventDefault();
                first?.focus();
            } else if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last?.focus();
            } else if (! event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first?.focus();
            }
        },
    }));
});

/**
 * Bottom bars (S2): the Compare bar and, on product pages below 901px, the sticky price bar (x-shop.compare-layer,
 * livewire/shop/product). The price bar sits at the very bottom and the Compare bar right above it; the page gets
 * bottom padding equal to both, so neither covers content. Re-measured whenever either bar changes size (shown,
 * hidden, wrapped, crossing 901px) through a ResizeObserver.
 */
const syncBottomBars = () => {
    const root = document.documentElement;
    const pdpBar = document.querySelector('[data-shop-pdp-bar]');
    const quoteBar = document.querySelector('[data-shop-quote-bar]');
    const compareBar = document.querySelector('[data-shop-compare-bar]');
    const pdpHeight = isVisible(pdpBar) ? pdpBar.offsetHeight : 0;
    const quoteHeight = isVisible(quoteBar) ? quoteBar.offsetHeight : 0;
    const compareHeight = isVisible(compareBar) ? compareBar.offsetHeight : 0;

    // Bottom to top: the product price bar or the Quote List bar (never both: the Quote List bar is off on product
    // pages), then the Compare bar.
    root.style.setProperty('--shop-pdp-bar-h', `${pdpHeight + quoteHeight}px`);
    root.style.setProperty('--shop-bars-h', `${pdpHeight + quoteHeight + compareHeight}px`);
    root.toggleAttribute('data-pdp-bar', pdpHeight + quoteHeight > 0);
};

document.addEventListener('alpine:initialized', () => {
    syncBottomBars();

    if (typeof window.ResizeObserver === 'function') {
        const observer = new window.ResizeObserver(() => syncBottomBars());
        document.querySelectorAll('[data-shop-pdp-bar], [data-shop-quote-bar], [data-shop-compare-bar]').forEach((bar) => observer.observe(bar));
    }

    window.addEventListener('resize', syncBottomBars, { passive: true });
});

/**
 * Header tooltips (S4b, x-shop.header .has-tip): CSS shows them on hover and keyboard focus. Esc hides the tooltip of
 * the focused / hovered icon button (WCAG 1.4.13 "dismissible") until the pointer leaves or focus moves on.
 */
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }

    document.querySelectorAll('.has-tip:hover, .has-tip:focus-visible').forEach((element) => element.setAttribute('data-tip-off', ''));
});

const clearTipOff = (event) => {
    const element = event.target instanceof Element ? event.target.closest('.has-tip[data-tip-off]') : null;

    if (element && ! element.contains(event.relatedTarget)) {
        element.removeAttribute('data-tip-off');
    }
};

document.addEventListener('focusout', clearTipOff);
document.addEventListener('mouseout', clearTipOff);


/**
 * Custom-label widget (x-shop.label-widget): roll width, label height, labels across, core, material. Each label's
 * width = (roll - 2 x side margin - (N - 1) x gap) / N (config shop.label_geometry, as App\Models\LabelSpec); the
 * preview draws the liner (always yellow) with N columns x 2-3 rows of white labels to scale. "Find this size in
 * stock" checks the fields (errors: linked summary that takes focus, aria-invalid + aria-describedby on the field),
 * then opens /find/labels with ONE label's width, the height, core and material.
 */
document.addEventListener('alpine:init', () => {
    const parseNumber = (value) => {
        const text = String(value ?? '').trim().replace(',', '.');

        return text === '' || ! /^\d+(\.\d+)?$/.test(text) ? Number.NaN : Number.parseFloat(text);
    };

    const escapeHtml = (text) => String(text).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[character]);

    window.Alpine.data('shopLabelWidget', (config) => ({
        roll: config.values.roll,
        height: config.values.height,
        columns: config.values.columns,
        core: config.values.core,
        material: config.values.material,
        errors: { ...(config.errors ?? {}) },
        submitted: false,

        /**
         * The /custom page (variant "form", S5): every field is copied to the page's Livewire properties, which the
         * server checks on sending; its messages come back in config.errors.
         */
        init() {
            if (! config.wire) {
                return;
            }

            const fields = { roll: 'roll_width', height: 'label_height', columns: 'columns', core: 'core', material: 'material' };

            Object.entries(fields).forEach(([key, property]) => {
                this.$wire[property] = this[key];
                this.$watch(key, (value) => { this.$wire[property] = value; });
            });
        },

        /** "Order a custom print": the /custom page with the size entered here (S5). */
        customHref() {
            const params = new URLSearchParams();
            const values = { roll: this.roll, h: this.height, cols: this.columns, core: this.core, mat: this.material };

            Object.entries(values).forEach(([key, value]) => {
                if (String(value ?? '').trim() !== '') {
                    params.set(key, String(value).trim());
                }
            });

            const query = params.toString();

            return query === '' ? config.customUrl : `${config.customUrl}?${query}`;
        },

        mm(value) {
            return String(Math.round(value * 10) / 10).replace('.', config.decimal);
        },

        columnCount() {
            const columns = Number.parseInt(this.columns, 10) || 1;

            return Math.min(config.geometry.maxColumns, Math.max(config.geometry.minColumns, columns));
        },

        rollWidth() {
            return parseNumber(this.roll);
        },

        labelHeight() {
            return parseNumber(this.height);
        },

        /** One label's width (mm, 1 decimal), or NaN without a roll width. */
        labelWidth() {
            const roll = this.rollWidth();
            const geometry = config.geometry;
            const columns = this.columnCount();

            if (! (roll > 0)) {
                return Number.NaN;
            }

            return Math.round(((roll - 2 * geometry.side - (columns - 1) * geometry.gap) / columns) * 10) / 10;
        },

        isNarrow() {
            const width = this.labelWidth();

            return ! Number.isNaN(width) && width < config.geometry.minWidth;
        },

        outText() {
            const width = this.labelWidth();

            if (Number.isNaN(width)) {
                return config.strings.outEmpty;
            }

            const template = this.isNarrow() ? config.strings.outNarrow : (this.columnCount() > 1 ? config.strings.outMany : config.strings.outOne);

            return template.replace(':width', this.mm(width)).replace(':columns', String(this.columnCount()));
        },

        /** The finder's w (one label's width, "." decimals), or '' when it can't be worked out. */
        findWidth() {
            const width = this.labelWidth();

            return Number.isNaN(width) || this.isNarrow() ? '' : String(width);
        },

        svg() {
            const roll = this.rollWidth();
            const height = this.labelHeight();
            const width = this.labelWidth();
            const geometry = config.geometry;
            const columns = this.columnCount();
            const limits = config.limits;

            if (Number.isNaN(width) || this.isNarrow() || ! (height > 0) || roll > limits.rollMax * 2 || height > limits.heightMax) {
                return '';
            }

            const rows = height >= roll ? 2 : 3;
            const linerHeight = rows * (height + geometry.rowGap);
            const fontSize = Math.max(roll, linerHeight * 0.9) * 0.055;
            const stroke = fontSize * 0.09;
            const padLeft = fontSize * 2.8;
            const padTop = fontSize * 4.4;
            const viewWidth = padLeft + roll + fontSize * 0.8;
            const viewHeight = padTop + linerHeight + fontSize * 0.6;
            const x0 = padLeft;
            const y0 = padTop;
            const radius = Math.min(2, width / 6, height / 6);
            const tick = (x, y) => `<line x1="${x}" y1="${y - fontSize * 0.35}" x2="${x}" y2="${y + fontSize * 0.35}"/>`;
            let labels = '';

            for (let row = 0; row < rows; row++) {
                for (let column = 0; column < columns; column++) {
                    labels += `<rect x="${x0 + geometry.side + column * (width + geometry.gap)}" y="${y0 + geometry.rowGap / 2 + row * (height + geometry.rowGap)}" width="${width}" height="${height}" rx="${radius}" fill="#FFFFFF" stroke="#8C887F" stroke-width="${stroke * 0.8}"/>`;
                }
            }

            const labelX = x0 + geometry.side;
            const labelY = y0 + geometry.rowGap / 2;
            const heightX = padLeft - fontSize * 0.9;
            const unit = config.strings.unit;
            const summary = config.strings.previewLabel
                .replace(':roll', this.mm(roll)).replace(':columns', String(columns))
                .replace(':width', this.mm(width)).replace(':height', this.mm(height));

            return `<svg viewBox="0 0 ${viewWidth.toFixed(2)} ${viewHeight.toFixed(2)}" role="img" aria-label="${escapeHtml(summary)}" xmlns="http://www.w3.org/2000/svg">`
                + `<rect x="${x0}" y="${y0}" width="${roll}" height="${linerHeight}" fill="#FFD84A" stroke="#A88A00" stroke-width="${stroke}"/>`
                + labels
                + `<g stroke="currentColor" stroke-width="${stroke}" fill="none">`
                + `<line x1="${x0}" y1="${fontSize * 1.6}" x2="${x0 + roll}" y2="${fontSize * 1.6}"/>${tick(x0, fontSize * 1.6)}${tick(x0 + roll, fontSize * 1.6)}`
                + `<line x1="${labelX}" y1="${fontSize * 3.5}" x2="${labelX + width}" y2="${fontSize * 3.5}"/>${tick(labelX, fontSize * 3.5)}${tick(labelX + width, fontSize * 3.5)}`
                + `<line x1="${heightX}" y1="${labelY}" x2="${heightX}" y2="${labelY + height}"/>`
                + `<line x1="${heightX - fontSize * 0.35}" y1="${labelY}" x2="${heightX + fontSize * 0.35}" y2="${labelY}"/>`
                + `<line x1="${heightX - fontSize * 0.35}" y1="${labelY + height}" x2="${heightX + fontSize * 0.35}" y2="${labelY + height}"/>`
                + '</g>'
                + `<g fill="currentColor" font-size="${fontSize}" text-anchor="middle" aria-hidden="true">`
                + `<text x="${x0 + roll / 2}" y="${fontSize * 1.15}">${escapeHtml(config.strings.roll.replace(':roll', this.mm(roll)))}</text>`
                + `<text x="${labelX + width / 2}" y="${fontSize * 3.05}">${escapeHtml(`${this.mm(width)} ${unit}`)}</text>`
                + `<text transform="translate(${heightX - fontSize * 0.55} ${labelY + height / 2}) rotate(-90)">${escapeHtml(`${this.mm(height)} ${unit}`)}</text>`
                + '</g></svg>';
        },

        validate() {
            const errors = {};
            const roll = this.rollWidth();
            const height = this.labelHeight();
            const limits = config.limits;

            if (Number.isNaN(roll) || roll < limits.rollMin || roll > limits.rollMax) {
                errors.roll = config.strings.errorRoll;
            } else if (this.isNarrow()) {
                errors.columns = config.strings.errorNarrow.replace(':width', this.mm(this.labelWidth()));
            }

            if (Number.isNaN(height) || height < limits.heightMin || height > limits.heightMax) {
                errors.height = config.strings.errorHeight;
            }

            this.errors = errors;

            return Object.keys(errors).length === 0;
        },

        /** After a refused submit, errors follow the fields as they are corrected. */
        recheck() {
            if (this.submitted) {
                this.validate();
            }
        },

        hasErrors() {
            return Object.keys(this.errors).length > 0;
        },

        errorKeys() {
            return ['roll', 'height', 'columns'].filter((key) => this.errors[key]);
        },

        describedBy(key, withOutput = true) {
            const ids = withOutput ? [`${config.id}-out`] : [];

            if (this.errors[key]) {
                ids.push(`${config.id}-${key}-error`);
            }

            return ids.length ? ids.join(' ') : null;
        },

        focusField(key) {
            document.getElementById(`${config.id}-${key}`)?.focus();
        },

        find() {
            this.submitted = true;

            if (! this.validate()) {
                this.$nextTick(() => this.$refs.summary?.focus());

                return;
            }

            const params = new URLSearchParams({ w: this.findWidth(), h: String(this.labelHeight()) });

            if (this.core !== '') {
                params.set('core', this.core);
            }

            if (this.material !== '') {
                params.set('mat', this.material);
            }

            window.location.assign(`${config.findUrl}?${params.toString()}`);
        },
    }));
});

/**
 * SaaS calculator (S3; livewire/shop/partials/saas-calculator, x-shop.saas-banner). config = SaasCalculator::shopPayload()
 * pieces (resources, periods, presets, vatRate, the default quote's values and months) plus SaasShowcase::strings().
 * The price follows the server exactly (SaasCalculator::price(), DocumentTotals::line()):
 *   before  = Σ(range price × value) + price of each toggle that is on + the chosen option's price
 *   monthly = floor((before × (100 − discount) + 50) / 100)      (whole sum, half up)
 *   total   = monthly × months;   VAT = total × rate / (100 + rate), half up
 * The configuration text mirrors SaasQuote::configurationText(). Unit and period plural forms are picked like
 * Laravel's MessageSelector (ru one|few|many, en one|other, uz one form). Price changes reach the polite live region
 * after a pause (not on every slider tick) and the phone price bar through the window event shop-saas-quote.
 * compact (home banner): presets and period only; calculateUrl() opens the product page with ?preset=&months=,
 * which the product page's calculator (readUrl) starts from.
 */
document.addEventListener('alpine:init', () => {
    const announceDelayMs = 900;

    const pluralIndex = (locale, number) => {
        if (locale === 'ru') {
            const mod10 = number % 10;
            const mod100 = number % 100;

            if (mod10 === 1 && mod100 !== 11) {
                return 0;
            }

            return mod10 >= 2 && mod10 <= 4 && (mod100 < 10 || mod100 >= 20) ? 1 : 2;
        }

        return locale === 'en' ? (number === 1 ? 0 : 1) : 0;
    };

    const stripCondition = (form) => form.replace(/^[{[]([^\]}]*)[\]}]/, '').trim();

    const choose = (forms, number, locale) => {
        const list = (forms ?? []).map(stripCondition);

        return list[pluralIndex(locale, number)] ?? list[0] ?? '';
    };

    const group = (number) => String(Math.trunc(number)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');

    const fill = (template, pairs) => Object.keys(pairs)
        .sort((a, b) => b.length - a.length)
        .reduce((text, key) => text.replaceAll(`:${key}`, String(pairs[key])), template ?? '');

    window.Alpine.data('shopSaasCalc', (config) => ({
        values: { ...config.values },
        months: config.months,
        notes: {},
        announced: '',
        announceTimer: null,

        init() {
            if (config.readUrl) {
                this.readUrl();
            }

            this.$watch('liveText()', (text) => {
                window.clearTimeout(this.announceTimer);
                this.announceTimer = window.setTimeout(() => {
                    this.announced = text;
                }, announceDelayMs);
                this.publish();
            });

            // The phone price bar comes later in the page: tell it once everything is initialised.
            window.setTimeout(() => this.publish(), 0);
        },

        resource(key) {
            return config.resources.find((item) => item.key === key);
        },

        period() {
            return config.periods.find((item) => item.months === Number(this.months)) ?? config.periods[0];
        },

        /** A range value on the resource's step, within its limits (as the server allows). */
        snap(resource, value) {
            const stepped = resource.min + Math.floor((value - resource.min) / resource.step + 0.5) * resource.step;

            return Math.min(resource.max, Math.max(resource.min, stepped));
        },

        normalise(key, value) {
            const resource = this.resource(key);

            if (! resource) {
                return undefined;
            }

            if (resource.type === 'range') {
                const number = typeof value === 'number' ? value : Number.parseInt(String(value), 10);

                return Number.isFinite(number) ? this.snap(resource, number) : undefined;
            }

            if (resource.type === 'toggle') {
                return value === true || value === 1 || value === '1' || value === 'true';
            }

            return resource.options.some((option) => option.code === value) ? value : undefined;
        },

        readUrl() {
            const params = new URLSearchParams(window.location.search);
            const preset = config.presets.find((item) => item.key === params.get('preset'));
            const months = Number.parseInt(params.get('months') ?? '', 10);

            if (preset) {
                this.applyPreset(preset.key);
            }

            if (config.periods.some((item) => item.months === months)) {
                this.months = months;
            }
        },

        get quote() {
            let before = 0;

            config.resources.forEach((resource) => {
                before += this.lineAmount(resource.key);
            });

            const period = this.period();
            const discount = period.discount;
            const monthly = Math.floor((before * (100 - discount) + 50) / 100);
            const total = monthly * period.months;
            const rate = Math.round(config.vatRate * 100);
            const vat = Math.floor((2 * total * rate + (10000 + rate)) / (2 * (10000 + rate)));

            return { before, discount, months: period.months, monthly, total, vat };
        },

        lineAmount(key) {
            const resource = this.resource(key);
            const value = this.values[key];

            if (resource.type === 'range') {
                return resource.price * value;
            }

            if (resource.type === 'toggle') {
                return value ? resource.price : 0;
            }

            return resource.options.find((option) => option.code === value)?.price ?? 0;
        },

        money(amount) {
            return fill(config.strings.money, { amount: group(amount) });
        },

        unitFor(key, number = null) {
            const resource = this.resource(key);

            return choose(resource.unit.forms, number ?? this.values[key], config.locale);
        },

        valueText(key) {
            return `${group(this.values[key])} ${this.unitFor(key)}`;
        },

        pct(key) {
            const resource = this.resource(key);
            const span = Math.max(1, resource.max - resource.min);

            return Math.round(((this.values[key] - resource.min) / span) * 10000) / 100;
        },

        optionLabel(key) {
            const resource = this.resource(key);

            return resource.options.find((option) => option.code === this.values[key])?.label ?? '';
        },

        lineLabel(key) {
            const resource = this.resource(key);

            if (resource.type === 'range') {
                return fill(config.strings.lineRange, { label: resource.label, value: this.valueText(key) });
            }

            if (resource.type === 'toggle') {
                return resource.label;
            }

            return fill(config.strings.lineOption, { label: resource.label, option: this.optionLabel(key) });
        },

        periodPlain() {
            const months = this.period().months;

            return fill(choose(config.strings.period, months, config.locale), { count: months });
        },

        periodText() {
            const discount = this.period().discount;

            return discount > 0 ? fill(config.strings.periodDiscount, { period: this.periodPlain(), discount }) : this.periodPlain();
        },

        /** SaasQuote::configurationText(): "2 vCPU · 4 GB RAM · 80 GB SSD · Linux · 1 oy". */
        configText() {
            const parts = [];

            config.resources.forEach((resource) => {
                const value = this.values[resource.key];

                if (resource.type === 'range') {
                    const number = group(value);
                    const unit = this.unitFor(resource.key);

                    parts.push(resource.unit.summary === 'label' ? `${number} ${resource.label}`
                        : resource.unit.summary === 'unit' ? `${number} ${unit}` : `${number} ${unit} ${resource.label}`);
                } else if (resource.type === 'select') {
                    parts.push(this.optionLabel(resource.key));
                } else if (value) {
                    parts.push(resource.label);
                }
            });

            parts.push(this.periodText());

            return parts.join(' · ');
        },

        discountLabel() {
            return `${config.strings.discount}: ${this.periodText()}`;
        },

        totalLabel() {
            return fill(config.strings.total, { period: this.periodPlain() });
        },

        liveText() {
            const quote = this.quote;

            return fill(config.strings.live, { monthly: this.money(quote.monthly), period: this.periodPlain(), total: this.money(quote.total) });
        },

        publish() {
            const quote = this.quote;

            window.dispatchEvent(new CustomEvent('shop-saas-quote', {
                detail: {
                    id: config.id,
                    monthly: quote.monthly,
                    months: quote.months,
                    total: quote.total,
                    bar: this.money(quote.monthly) + config.strings.perMonth,
                    barNote: quote.months > 1 ? fill(config.strings.barPeriod, { period: this.periodText() }) : config.strings.estimate,
                },
            }));
        },

        /** "Add to quote" (S4): the chosen values + period become one Quote List line (QuoteHub::addSaas()). */
        addToQuote() {
            if (! config.productId) {
                return;
            }

            window.Alpine.store('quote').addSaas(config.productId, { ...this.values }, this.period().months);
        },

        setValue(key, raw) {
            const value = this.normalise(key, raw);

            if (value !== undefined) {
                this.values[key] = value;
                this.notes[key] = '';
            }
        },

        stepBy(key, direction) {
            const resource = this.resource(key);

            this.setValue(key, this.values[key] + direction * resource.step);
        },

        /** While typing: take the number as soon as it is a valid value; anything else waits for change / Enter. */
        typed(key, input) {
            const resource = this.resource(key);
            const text = input.value.replace(/[\s ]/g, '');

            if (! /^\d{1,9}$/.test(text)) {
                return;
            }

            const number = Number.parseInt(text, 10);

            if (number >= resource.min && number <= resource.max && (number - resource.min) % resource.step === 0) {
                this.values[key] = number;
                this.notes[key] = '';
            }
        },

        /** On change / Enter: round to the step and the limits, and say so when the typed number was changed. */
        commit(key, input) {
            const resource = this.resource(key);
            const text = input.value.replace(/[\s ]/g, '');
            const limits = { min: group(resource.min), max: group(resource.max), step: group(resource.step) };

            if (! /^\d{1,9}$/.test(text)) {
                input.value = String(this.values[key]);
                this.notes[key] = fill(config.strings.notNumber, limits);

                return;
            }

            const number = Number.parseInt(text, 10);
            const snapped = this.snap(resource, number);

            this.values[key] = snapped;
            input.value = String(snapped);
            this.notes[key] = snapped === number ? '' : fill(config.strings.rounded, { ...limits, value: group(snapped) });
        },

        presetValues(key) {
            return config.presets.find((item) => item.key === key)?.values ?? null;
        },

        isPreset(key) {
            const values = this.presetValues(key);

            return values !== null && Object.keys(values).every((name) => this.normalise(name, values[name]) === this.values[name]);
        },

        applyPreset(key) {
            const values = this.presetValues(key);

            if (values === null) {
                return;
            }

            Object.keys(values).forEach((name) => {
                const value = this.normalise(name, values[name]);

                if (value !== undefined) {
                    this.values[name] = value;
                    this.notes[name] = '';
                }
            });
        },

        /** Home banner "Calculate": the product page, starting from the chosen preset and period. */
        calculateUrl() {
            const params = new URLSearchParams();
            const preset = config.presets.find((item) => this.isPreset(item.key));

            if (preset) {
                params.set('preset', preset.key);
            }

            if (this.period().months !== 1) {
                params.set('months', String(this.period().months));
            }

            const query = params.toString();

            return query === '' ? config.productUrl : `${config.productUrl}?${query}`;
        },
    }));
});

/**
 * Home hero slider (S6 pass 2; slides from CRM -> Website -> Banners). Previous / next and dot buttons; autoplay every
 * 7 s that pauses on hover and while focus is inside, never with prefers-reduced-motion, and a visible Pause / Play
 * button. Hidden slides are inert; a polite live region names the slide only after a manual change.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('shopHeroSlider', (count) => ({
        current: 0,
        count,
        playing: count > 1 && ! window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        hover: false,
        focus: false,
        announcement: '',

        init() {
            this.timer = setInterval(() => {
                if (this.playing && ! this.hover && ! this.focus && ! document.hidden) {
                    this.current = (this.current + 1) % this.count;
                }
            }, 7000);
        },

        destroy() {
            clearInterval(this.timer);
        },

        go(index, announce = true) {
            this.current = (index + this.count) % this.count;

            if (announce) {
                this.announcement = this.$root.dataset.slideOf.replace(':current', this.current + 1).replace(':count', this.count);
            }
        },

        toggle() {
            this.playing = ! this.playing;
        },
    }));
});
