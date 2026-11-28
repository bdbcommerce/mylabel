{{--
    New offer, step 1 "Offer header" (user, 2026-10-20): a plain form, no document panel. "Continue to lines" creates
    the numbered draft, replaces this URL in the history with the draft's ?step=header URL (so Back from step 2
    returns to this draft, never to a blank form) and opens step 2.
--}}
@php($fieldTargets = ['companyId' => 'c-client-search', 'contactUserId' => 'c-contact', 'validUntil' => 'c-valid-until', 'language' => 'c-language', 'templateId' => 'c-template', 'priceTypeId' => 'c-price-type', 'notes' => 'c-notes'])
@php($headerErrors = collect(\App\Livewire\Crm\Offers\Create::HEADER_FIELDS)->filter(fn ($field) => $errors->has($field)))
<div class="pb-24 sm:pb-0" data-guard-scope
     x-data="{
         busy: false,
         async go() {
             if (this.busy) { return; }
             this.busy = true;
             const url = await $wire.continueToLines();
             if (! url) { this.busy = false; return; }
             window.crmLeaving = true;
             history.replaceState(null, '', url + '?step=header');
             window.location.assign(url);
         },
     }"
     x-init="
         $nextTick(() => document.getElementById('c-client-search')?.focus());
         {{-- A page restored from the back/forward cache would show this blank step again: load the draft instead. --}}
         window.addEventListener('pageshow', (event) => { if (event.persisted) { window.location.reload(); } });
     ">
    <x-crm.unsaved-guard :dirty="$this->isTouched()"
                         :title="__('crm.offer_editor.discard_new_title')" :body="__('crm.offer_editor.discard_new_body')"
                         :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.offers') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.offers') }}</a>
        <span aria-hidden="true">/</span>
        <span>{{ __('crm.offers.new') }}</span>
    </nav>
    <h1 class="mb-3 text-[22px] font-bold">{{ __('crm.offers.new') }}</h1>

    @include('livewire.crm.offers.partials.stepper', ['step' => 1])

    @if ($tender = $this->tender)
        <div class="mb-4 flex max-w-[1100px] flex-wrap items-center gap-x-3 gap-y-1 rounded-[11px] border border-violet-200 bg-violet-50 px-4 py-3 text-sm text-violet-900" data-tender-banner>
            <span class="font-semibold">{{ __('tenders_ui.offer_page.editor_banner', ['key' => $tender->key()]) }}</span>
            <a href="{{ route('crm.tenders.show', $tender) }}" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('tenders_ui.offer_page.editor_banner_link') }}</a>
        </div>
    @endif

    @error('transition')
        <div class="mb-4 max-w-[1100px] rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror

    @if ($headerErrors->isNotEmpty())
        <div class="mb-4 max-w-[1100px] rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1"
             x-init="$nextTick(() => $el.focus())" data-error-summary wire:key="error-summary-{{ $headerErrors->implode('-') }}">
            <p class="font-semibold">{{ __('crm.offer_editor.error_summary') }}</p>
            <ul class="mt-1 list-disc pl-5">
                @foreach ($headerErrors as $field)
                    <li wire:key="error-summary-{{ $field }}">
                        <a href="#{{ $fieldTargets[$field] }}" class="inline-flex min-h-11 items-center underline sm:min-h-0"
                           x-on:click.prevent="document.getElementById(@js($fieldTargets[$field]))?.focus()">{{ $errors->first($field) }}</a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="max-w-[1100px] rounded-[14px] border border-line bg-white px-4 py-5 sm:px-6" aria-label="{{ __('crm.offer_editor.step_header') }}" data-step="header">
        @include('livewire.crm.offers.partials.header-fields', ['p' => 'c', 'compact' => false])

        {{-- Desktop buttons under the form; on phones the same bar is sticky at the bottom. --}}
        <div class="fixed inset-x-0 bottom-0 z-20 flex gap-2 border-t border-line bg-white/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(15,23,42,.08)] sm:static sm:mt-6 sm:justify-end sm:border-0 sm:bg-transparent sm:p-0 sm:shadow-none" data-step-bar>
            <a href="{{ route('crm.offers') }}" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-10 sm:flex-none sm:text-[13px]">{{ __('crm.offer_editor.cancel') }}</a>
            <button type="button" x-on:click="go()" x-bind:disabled="busy" x-bind:aria-busy="busy ? 'true' : null" data-action="continue"
                    class="inline-flex min-h-11 flex-[2] cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-10 sm:flex-none sm:text-[13px]">
                <span x-text="busy ? @js(__('crm.offer_editor.continuing')) : @js(__('crm.offer_editor.continue'))">{{ __('crm.offer_editor.continue') }}</span>
                <x-crm.icon name="chevron-right" :size="16" />
            </button>
        </div>
    </section>
</div>
