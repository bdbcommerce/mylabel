{{--
    Leaving a page with unsaved changes (user, 2026-10-20; no browser dialogs). Place it inside the Livewire view
    and pass :dirty from the server; it is re-rendered with the component, so the flag stays current.
    track-input: also count typing inside the closest [data-guard-scope] as a change until the server answers
    (inputs inside [data-guard-ignore], e.g. a search box, don't count). The window event crm-guard-clean resets it.
    A click on any link (breadcrumb, sidebar, Cancel, the offer number) opens x-crm.confirm-modal: "Keep editing"
    (focused) or "Discard changes" (danger), which follows the link. Links with target=_blank, download or
    data-guard-skip pass through. Closing or reloading the tab gets the browser's own beforeunload prompt, the one
    browser dialog that can't be replaced. Anything that leaves on purpose (Send, Delete, Continue) sets
    window.crmLeaving = true first.
--}}
{{--
    sticky (with track-input; pages with deferred wire:model that rarely talk to the server, e.g. a courier on a
    bad signal): any input/change inside the scope latches the page dirty until crm-guard-clean, instead of the
    2.5 s bridge. Changes made from code (steppers, "All / Nothing" buttons using $wire.$set(…, false)) latch it with
    the window event crm-guard-dirty.
--}}
@props(['dirty' => false, 'title', 'body' => '', 'confirm', 'cancel', 'trackInput' => false, 'sticky' => false])

<div hidden data-unsaved-guard data-unsaved="{{ $dirty ? 'true' : 'false' }}"
     x-data="{
         typed: false,
         isDirty() {
             return this.$el.dataset.unsaved === 'true' || this.typed;
         },
         init() {
             window.crmLeaving = false;
             this.onClick = (event) => {
                 if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) { return; }
                 const link = event.target.closest('a[href]');
                 if (! link || link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('data-guard-skip')) { return; }
                 const href = link.getAttribute('href');
                 if (href.startsWith('#') || href.startsWith('javascript:') || ! this.isDirty() || window.crmLeaving) { return; }
                 event.preventDefault();
                 event.stopPropagation();
                 $store.confirm.ask({
                     title: @js($title),
                     body: @js($body),
                     confirm: @js($confirm),
                     cancel: @js($cancel),
                     tone: 'danger',
                     action: () => { window.crmLeaving = true; window.location.href = link.href; },
                 });
             };
             this.onUnload = (event) => {
                 if (! window.crmLeaving && this.isDirty()) { event.preventDefault(); event.returnValue = ''; }
             };
             document.addEventListener('click', this.onClick, true);
             window.addEventListener('beforeunload', this.onUnload);
             @if ($trackInput)
                 {{-- Bridges the time until the server's answer re-renders data-unsaved (every editor field is live). --}}
                 this.root = this.$el.closest('[data-guard-scope]');
                 this.onInput = (event) => {
                     if (event.target.closest('[data-guard-ignore]')) { return; }
                     this.typed = true;
                     @unless ($sticky)
                         clearTimeout(this.typedTimer);
                         this.typedTimer = setTimeout(() => { this.typed = false; }, 2500);
                     @endunless
                 };
                 this.root?.addEventListener('input', this.onInput);
                 @if ($sticky)
                     this.root?.addEventListener('change', this.onInput);
                 @endif
             @endif
         },
         destroy() {
             document.removeEventListener('click', this.onClick, true);
             window.removeEventListener('beforeunload', this.onUnload);
             this.root?.removeEventListener('input', this.onInput);
             this.root?.removeEventListener('change', this.onInput);
         },
     }"
     @if ($sticky) data-guard-sticky x-on:crm-guard-dirty.window="typed = true" @endif
     x-on:crm-guard-clean.window="typed = false"></div>
