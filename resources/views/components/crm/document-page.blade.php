{{--
    Layout for every document page (offers now, orders and later documents next). The default slot holds the
    line items. A slim bar above them is always visible; everything else lives in the panel on the right:
      title     — the document number (the page h1 in the bar, repeated as the panel heading)
      badges    — status badge(s), in the bar and the panel heading
      total     — the headline total, in the bar
      actions   — the commands, built with x-crm.panel-action (not collapsible)
      sections  — x-crm.panel-section blocks (details, totals, history), each collapsible on its own
    The panel only opens and closes (user decision 2026-10-17). From 1100px it is a sticky ~360px right column
    and closing it gives the lines the full width; the state is remembered per browser (default closed, user 2026-10-18). Below
    1100px it is a drawer over the page from the right (default closed): overlay, Esc and the close button
    close it, focus moves in, is trapped there (x-trap) and goes back to the toggle, the page behind does not
    scroll and is inert: .doc-main here, and the layout's top bar and sidebar via the crm-doc-drawer event.
    open-on-load opens it at every width (a new document: the client is picked there first); open-for-errors
    opens it when the server reports a validation error for a panel field (without saving that as the
    desktop preference).
    Styling of the states lives in resources/css/app.css (.doc-*).
--}}
@props(['openOnLoad' => false, 'openForErrors' => false, 'storageKey' => 'crm-document-panel-open'])

<div x-data="{
         open: false,
         isDesktop: window.matchMedia('(min-width: 1100px)').matches,
         init() {
             try { localStorage.removeItem('crm-document-panel'); } catch (e) {}
             this.open = @js((bool) $openOnLoad) || (this.isDesktop && this.savedState() === 'open');
             window.matchMedia('(min-width: 1100px)').addEventListener('change', (event) => {
                 this.isDesktop = event.matches;
                 this.open = event.matches && this.savedState() === 'open';
             });
         },
         savedState() {
             try { return localStorage.getItem(@js($storageKey)); } catch (e) { return null; }
         },
         remember() {
             if (! this.isDesktop) { return; }
             try { localStorage.setItem(@js($storageKey), this.open ? 'open' : 'closed'); } catch (e) {}
         },
         openPanel(remember = true) {
             this.open = true;
             if (remember) { this.remember(); }
             if (! this.isDesktop) { this.$nextTick(() => this.$refs.panelClose.focus({ preventScroll: true })); }
         },
         closePanel() {
             const hadFocus = ! this.isDesktop || this.$refs.panel.contains(document.activeElement);
             this.open = false;
             this.remember();
             if (hadFocus) { this.$nextTick(() => this.$refs.panelToggle.focus({ preventScroll: true })); }
         },
         togglePanel() {
             this.open ? this.closePanel() : this.openPanel();
         },
     }"
     x-effect="const drawerOpen = open && ! isDesktop; document.documentElement.classList.toggle('doc-drawer-open', drawerOpen); $dispatch('crm-doc-drawer', { open: drawerOpen })"
     x-on:keydown.escape.window="if (open && ! isDesktop && ! $store.confirm.open) { closePanel(); }"
     data-panel-open="{{ $openOnLoad ? 'true' : 'false' }}" x-bind:data-panel-open="open.toString()"
     {{ $attributes->class('doc-page') }}>
    <div class="doc-main flex min-w-0 flex-col gap-4" x-bind:inert="open && ! isDesktop">
        <div class="doc-bar flex flex-wrap items-center gap-x-3 gap-y-2 rounded-[14px] border border-line bg-white py-2 pr-2 pl-4 sm:pl-4.5">
            @isset($subtitle)
                {{-- S15 tender page: the key with its title under it (two lines at most on phones). --}}
                <div class="min-w-0 basis-full sm:basis-auto sm:max-w-[min(32rem,100%)]">
                    <h1 class="min-w-0 text-lg leading-tight font-bold [overflow-wrap:anywhere]">{{ $title }}</h1>
                    <p class="line-clamp-2 text-[13px] text-ink-soft sm:truncate" title="{{ trim(strip_tags((string) $subtitle)) }}" data-doc-subtitle>{{ $subtitle }}</p>
                </div>
            @else
                <h1 class="min-w-0 text-lg leading-tight font-bold break-words">{{ $title }}</h1>
            @endisset
            @isset($badges)
                <div class="flex flex-wrap items-center gap-1.5">{{ $badges }}</div>
            @endisset
            {{-- Bar-only extras (not repeated in the panel heading), e.g. the deadline line and the open tasks chip (S15 D21). --}}
            @isset($barExtra)
                <div class="flex flex-wrap items-center gap-1.5">{{ $barExtra }}</div>
            @endisset
            <div class="ml-auto flex items-center gap-2">
                @isset($total)
                    <div class="text-base font-bold whitespace-nowrap">{{ $total }}</div>
                @endisset
                <button type="button" x-ref="panelToggle" x-on:click="togglePanel()"
                        aria-controls="doc-panel" aria-expanded="{{ $openOnLoad ? 'true' : 'false' }}" x-bind:aria-expanded="open.toString()"
                        class="inline-flex min-h-11 flex-none cursor-pointer items-center gap-2 rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg min-[1100px]:min-h-9 min-[1100px]:text-[13px]">
                    <x-crm.icon name="panel-right-open" :size="18" x-show="! open" :style="$openOnLoad ? 'display: none' : null" />
                    <x-crm.icon name="panel-right-close" :size="18" x-show="open" :style="$openOnLoad ? null : 'display: none'" />
                    <span>{{ __('crm.documents.panel.toggle') }}</span>
                </button>
            </div>
        </div>

        {{ $slot }}
    </div>

    <div class="doc-overlay" x-show="open && ! isDesktop" x-cloak x-on:click="closePanel()"></div>

    <aside id="doc-panel" x-ref="panel" aria-labelledby="doc-panel-title"
           x-bind:role="isDesktop ? null : 'dialog'" x-bind:aria-modal="isDesktop ? null : 'true'"
           x-bind:inert="! open" x-trap.noreturn.noautofocus="open && ! isDesktop"
           class="doc-panel border-line bg-white">
        @if ($openForErrors)
            <span hidden x-init="openPanel(false)"></span>
        @endif

        <div class="flex items-start gap-2 px-4 pt-4 sm:px-4.5">
            <div class="min-w-0 flex-1">
                <h2 id="doc-panel-title" class="text-lg leading-tight font-bold break-words">
                    <span class="sr-only">{{ __('crm.documents.panel.label') }}:</span>
                    {{ $title }}
                </h2>
                @isset($badges)
                    <div class="mt-2 flex flex-wrap items-center gap-1.5">{{ $badges }}</div>
                @endisset
            </div>
            <button type="button" x-ref="panelClose" x-on:click="closePanel()" aria-controls="doc-panel"
                    aria-label="{{ __('crm.documents.panel.close') }}" title="{{ __('crm.documents.panel.close') }}"
                    class="-mt-1 -mr-1 flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg min-[1100px]:size-9">
                <x-crm.icon name="close" :size="20" />
            </button>
        </div>

        @isset($actions)
            <div class="doc-actions mt-4 flex flex-col gap-2 px-4 sm:px-4.5">{{ $actions }}</div>
        @endisset

        <div class="mt-4">{{ $sections ?? '' }}</div>
    </aside>
</div>
