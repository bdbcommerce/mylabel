{{-- Settings → Purchasing (S12 Q8 A): the PO approval threshold, whole sums grouped while typing. --}}
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.team') }} / {{ __('crm.nav.settings') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('purchase_orders.settings.page_title') }}</h1>
    </div>

    <div class="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)]">
        @include('livewire.crm.settings.partials.nav', ['activePage' => 'purchasing'])

        <form wire:submit="save" class="flex max-w-3xl flex-col gap-4" novalidate>
            <p class="sr-only" role="status">{{ $saved }}</p>
            @if ($saved)
                <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true">{{ $saved }}</div>
            @endif

            <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="po-threshold-title" data-po-threshold-card>
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
                    <h2 id="po-threshold-title" class="text-[15px] font-bold">{{ __('purchase_orders.settings.title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('purchase_orders.settings.intro') }}</p>
                </div>
                <div class="px-4 py-4 sm:px-4.5">
                    <label for="po-threshold" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('purchase_orders.settings.label') }}</label>
                    <div class="flex w-full items-center gap-2 sm:w-64">
                        <input id="po-threshold" type="text" inputmode="numeric" wire:model="threshold" maxlength="24" autocomplete="off"
                               x-data x-on:input="
                                   {{-- QA M1: only digits and spaces are grouped; anything else is kept as typed and refused (here and on the server). --}}
                                   const invalid = /[^\d\s ]/.test($el.value);
                                   $dispatch('threshold-invalid', invalid);
                                   if (invalid) { return; }
                                   const caret = $el.value.length - $el.selectionStart;
                                   $el.value = $el.value.replace(/[^\d]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
                                   $el.setSelectionRange($el.value.length - caret, $el.value.length - caret);"
                               aria-describedby="po-threshold-hint{{ $errors->has('threshold') ? ' po-threshold-error' : '' }}" @if ($errors->has('threshold')) aria-invalid="true" @endif
                               class="min-h-11 min-w-0 flex-1 rounded-lg border border-line bg-canvas px-3 text-right text-base tabular-nums outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]" data-threshold-input>
                        <span class="text-sm text-ink-soft">{{ __('crm.documents.currency') }}</span>
                    </div>
                    <p id="po-threshold-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('purchase_orders.settings.hint') }}</p>
                    <p class="mt-1 text-[12.5px] font-semibold text-bad-fg" x-data="{ show: false }" x-show="show" x-cloak x-on:threshold-invalid.window="show = $event.detail" role="alert" data-threshold-client-error>{{ __('purchase_orders.settings.invalid') }}</p>
                    @error('threshold') <p id="po-threshold-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p> @enderror
                    @if (trim($threshold) === '')
                        <p class="mt-2 rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-po-threshold-empty>{{ __('purchase_orders.settings.empty') }}</p>
                    @endif
                    <p class="mt-2 text-[12px] text-ink-soft">{{ __('purchase_orders.settings.applies_later') }}</p>
                </div>
            </section>

            <div>
                <button type="submit" wire:loading.attr="disabled" class="min-h-11 cursor-pointer rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9 sm:text-[13px]" data-action="save">{{ __('crm.settings.save') }}</button>
            </div>
        </form>
    </div>
</div>
