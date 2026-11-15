{{--
    A row's ⋮ menu (design system "row menu", S8 spec §11): a labelled button (aria-haspopup=menu) that opens a small
    menu of actions. ↑/↓ move between items, Home/End jump, Esc or a click outside closes it and focus goes back to the
    button; choosing an item closes it. Put buttons in the slot with role="menuitem" (x-crm.row-menu-item builds them).
--}}
@props(['label'])

<div x-data="{
         open: false,
         items() { return [...$refs.menu.querySelectorAll('[role=menuitem]:not([disabled])')]; },
         show() { this.open = true; this.$nextTick(() => this.items()[0]?.focus()); },
         close(refocus = true) { this.open = false; if (refocus) { this.$nextTick(() => this.$refs.button.focus()); } },
         move(step) {
             const items = this.items();
             if (! items.length) { return; }
             const index = items.indexOf(document.activeElement);
             items[(index + step + items.length) % items.length].focus();
         },
     }"
     x-on:keydown.escape.stop="if (open) { close(); }" x-on:click.outside="if (open) { close(false); }"
     {{ $attributes->class('relative') }}>
    <button type="button" x-ref="button" x-on:click="open ? close() : show()" aria-haspopup="menu" x-bind:aria-expanded="open.toString()" aria-expanded="false"
            aria-label="{{ $label }}" title="{{ $label }}"
            class="inline-flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white text-ink-soft hover:bg-muted-bg sm:size-8">
        <x-crm.icon name="more" :size="16" />
    </button>
    <div x-ref="menu" role="menu" aria-label="{{ $label }}" x-show="open" x-cloak x-transition.opacity.duration.100ms
         x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
         x-on:keydown.home.prevent="items()[0]?.focus()" x-on:keydown.end.prevent="items().at(-1)?.focus()"
         {{-- Focus goes back to ⋮ before the item's own handler runs, so a confirm it opens returns focus there on Cancel (S8 QA L9). --}}
         x-on:click.capture="if ($event.target.closest('[role=menuitem]')) { $refs.button.focus(); }"
         x-on:click="if ($event.target.closest('[role=menuitem]')) { close(false); }"
         class="absolute right-0 z-30 mt-1 min-w-56 overflow-hidden rounded-[11px] border border-line bg-white py-1 shadow-lg">
        {{ $slot }}
    </div>
</div>
