{{--
    Copy feedback for the customer link (QA 2026-10-19: never claim "Copied" when it wasn't). One instance lives in
    layouts/crm.blade.php.

    window.crmCopyText(text, input?) → Promise<bool>: the Clipboard API when the page may use it (https/localhost),
    else select `input` (or a hidden textarea) and document.execCommand('copy'). It resolves true only when the
    browser confirmed the copy.

    Livewire actions dispatch `crm-copy` (text: the link) after Send. The result is shown here: "Customer link
    copied", or the link selected in a field with "Press Ctrl+C" and a Copy button (a real click, which the fallback
    needs). A Send from the offer editor copies with crmCopyText itself and hands the result to the next page with
    $store.copyResult.carry(text, copied) (sessionStorage `crm-copy-result`); an unconfirmed copy is always reported
    as not copied.
--}}
<div x-data x-cloak x-show="$store.copyResult.text" x-transition.opacity
     class="fixed inset-x-0 bottom-0 z-[70] flex justify-center p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:bottom-4"
     data-copy-toast>
    <div class="w-full max-w-[480px] rounded-xl border border-line bg-white p-3 shadow-xl" role="status" aria-live="polite">
        <div class="flex items-start gap-2">
            <p class="min-w-0 flex-1 text-[13.5px] font-semibold text-ink"
               x-text="$store.copyResult.copied ? @js(__('crm.offer_ui.link.copied_toast')) : @js(__('crm.offer_ui.link.copy_manual'))"></p>
            <button type="button" x-on:click="$store.copyResult.dismiss()" aria-label="{{ __('crm.offer_ui.link.close') }}"
                    class="-m-1 flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg sm:size-8">
                <x-crm.icon name="close" :size="16" />
            </button>
        </div>
        <template x-if="! $store.copyResult.copied">
            <div class="mt-2 flex gap-2">
                <label for="crm-copy-toast-url" class="sr-only">{{ __('crm.offer_ui.link.url') }}</label>
                <input id="crm-copy-toast-url" type="text" readonly x-bind:value="$store.copyResult.text" data-copy-toast-url
                       x-init="$nextTick(() => $store.confirm.open || $el.select())" x-effect="$store.confirm.open || $nextTick(() => $el.select())" x-on:focus="$el.select()"
                       class="min-h-11 min-w-0 flex-1 rounded-lg border border-line bg-canvas px-2.5 font-mono text-base text-ink outline-none focus:border-primary sm:min-h-9 sm:text-[12px]">
                <button type="button" x-on:click="$store.copyResult.retry($el.previousElementSibling)"
                        class="inline-flex min-h-11 flex-none cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9">
                    <x-crm.icon name="copy" :size="15" /> {{ __('crm.offer_ui.link.copy') }}
                </button>
            </div>
        </template>
    </div>
</div>

<script>
    window.crmCopyText = async (text, input = null) => {
        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(text);

                return true;
            } catch (exception) {
                // Denied or no user activation: fall through to execCommand.
            }
        }

        let field = input;
        if (! field) {
            field = document.createElement('textarea');
            field.value = text;
            field.setAttribute('readonly', '');
            field.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0';
            document.body.appendChild(field);
        }
        field.focus({ preventScroll: true });
        field.select();
        let copied = false;
        try { copied = document.execCommand('copy') === true; } catch (exception) { copied = false; }
        if (! input) { field.remove(); }

        return copied;
    };

    document.addEventListener('alpine:init', () => {
        const storageKey = 'crm-copy-result';
        const remember = (value) => { try { value ? sessionStorage.setItem(storageKey, JSON.stringify(value)) : sessionStorage.removeItem(storageKey); } catch (exception) {} };

        Alpine.store('copyResult', {
            text: '',
            copied: false,
            timer: null,

            show(text, copied) {
                this.text = text;
                this.copied = copied;
                clearTimeout(this.timer);
                // A confirmation fades; the manual-copy field stays until it's closed.
                if (copied) { this.timer = setTimeout(() => this.dismiss(), 4000); }
            },

            dismiss() {
                this.text = '';
                clearTimeout(this.timer);
                remember(null);
            },

            /**
             * A copy made right before leaving the page (Send from the offer editor): the result is shown on the next page.
             */
            carry(text, copied) {
                remember({ text, copied: copied === true });
            },

            async retry(input) {
                this.show(this.text, await window.crmCopyText(this.text, input));
                if (this.copied) { remember(null); }
            },

            init() {
                let pending = null;
                try { pending = JSON.parse(sessionStorage.getItem(storageKey) || 'null'); } catch (exception) {}
                remember(null);
                if (pending && pending.text) { this.show(pending.text, pending.copied === true); }
            },
        });
    });

    window.addEventListener('crm-copy', async (event) => {
        const text = event.detail?.text;
        if (! text) { return; }
        const remember = (copied) => { try { sessionStorage.setItem('crm-copy-result', JSON.stringify({ text, copied })); } catch (exception) {} };

        // Saved before trying, so a redirect that cuts the attempt short reports "not copied" on the next page.
        remember(false);
        const copied = navigator.clipboard && window.isSecureContext
            ? await navigator.clipboard.writeText(text).then(() => true, () => false)
            : false;
        remember(copied);
        Alpine.store('copyResult').show(text, copied);
        // Still on this page: the result is shown here, nothing to carry over.
        setTimeout(() => { try { sessionStorage.removeItem('crm-copy-result'); } catch (exception) {} }, 1500);
    });
</script>
