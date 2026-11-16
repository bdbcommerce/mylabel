{{--
    Settings → Contracts (user, 2026-10-21): the number format with token buttons, validation and a live preview, and
    one counter per year (current and next year editable). A sticky save bar appears only when something changed.
--}}
@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
<div x-data="{
         async save(trigger = null) {
             {{-- Save is disabled while the request runs: remember it now so Esc / Cancel returns focus to it. --}}
             trigger = trigger ?? document.activeElement;
             const result = await $wire.save();
             if (result && result.confirm) {
                 $store.confirm.ask({
                     title: result.title,
                     body: result.body,
                     confirm: @js(__('orders.settings.skip_confirm')),
                     busy: @js(__('crm.settings.saving')),
                     tone: 'primary',
                     trigger,
                     action: () => $wire.save(true),
                 });
             }
         },
         insert(token) {
             const input = $refs.format;
             const start = input.selectionStart ?? input.value.length;
             const end = input.selectionEnd ?? input.value.length;
             input.value = input.value.slice(0, start) + token + input.value.slice(end);
             input.dispatchEvent(new Event('input', { bubbles: true }));
             input.focus();
             input.setSelectionRange(start + token.length, start + token.length);
         },
     }"
     x-init="window.addEventListener('beforeunload', (event) => { if ($el.querySelector('[data-save-bar]')?.dataset.dirty === 'true') { event.preventDefault(); event.returnValue = ''; } })">
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.team') }} / {{ __('crm.nav.settings') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('orders.settings.title') }}</h1>
    </div>

    <div class="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)]">
        @include('livewire.crm.settings.partials.nav')

        <form x-on:submit.prevent="save($event.submitter)" class="flex max-w-3xl flex-col gap-4 pb-24" novalidate>
            <p class="sr-only" role="status">{{ $saved }}</p>
            @if ($saved)
                <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true">{{ $saved }}</div>
            @endif
            @error('counters')
                <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
            @enderror

            <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="format-title" data-format-card>
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
                    <h2 id="format-title" class="text-[15px] font-bold">{{ __('orders.settings.format_title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('orders.settings.format_intro') }}</p>
                </div>
                <div class="flex flex-col gap-3 px-4 py-4 sm:px-4.5">
                    <div>
                        <label for="contract-format" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('orders.settings.format_label') }}</label>
                        <input id="contract-format" x-ref="format" type="text" wire:model.live.debounce.300ms="format" maxlength="40" autocomplete="off"
                               aria-describedby="contract-format-hint{{ $this->formatErrors !== [] ? ' contract-format-error' : '' }}" @if ($this->formatErrors !== []) aria-invalid="true" @endif
                               class="{{ $inputClass }} font-mono">
                        <div class="mt-2 flex flex-wrap gap-1.5" role="group" aria-label="{{ __('orders.settings.tokens_label') }}">
                            @foreach (\App\Services\Documents\ContractNumberFormat::TOKENS as $token)
                                <button type="button" x-on:click="insert(@js($token))" wire:key="token-{{ $token }}"
                                        class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-[13px] hover:bg-muted-bg sm:min-h-8 sm:text-[12.5px]">
                                    <code class="font-mono font-semibold">{{ $token }}</code>
                                    <span class="text-ink-soft">{{ __('orders.settings.tokens.'.trim($token, '{}')) }}</span>
                                </button>
                            @endforeach
                        </div>
                        <p id="contract-format-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('orders.settings.format_hint', ['max' => \App\Services\Documents\ContractNumberFormat::MAX_LENGTH]) }}</p>
                        @if ($this->formatErrors !== [])
                            <ul id="contract-format-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert" data-format-errors>
                                @foreach ($this->formatErrors as $formatError)
                                    <li>{{ $formatError }}</li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($formatWarning)
                            <p class="mt-1 rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-format-warning>{{ $formatWarning }}</p>
                        @endif
                    </div>

                    @if ($previewNext)
                        <dl class="grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-1 rounded-[11px] bg-canvas px-3.5 py-3 text-sm sm:text-[13px]" data-format-preview aria-live="polite">
                            <dt class="text-ink-soft">{{ __('orders.settings.preview_next') }}</dt>
                            <dd class="font-mono font-bold" data-preview-next>{{ $previewNext }}</dd>
                            <dt class="text-ink-soft">{{ __('orders.settings.preview_first', ['year' => $year + 1]) }}</dt>
                            <dd class="font-mono">{{ $previewFirstNextYear }}</dd>
                            <dt class="text-ink-soft">{{ __('orders.settings.preview_printed') }}</dt>
                            <dd>{{ $previewPrinted }}</dd>
                        </dl>
                    @endif
                    <p class="text-[12.5px] text-ink-soft">{{ __('orders.settings.format_applies') }}</p>
                </div>
            </section>

            <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="counters-title" data-counters-card>
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
                    <h2 id="counters-title" class="text-[15px] font-bold">{{ __('orders.settings.counters_title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('orders.settings.counters_intro') }}</p>
                </div>
                <ul class="divide-y divide-line">
                    @foreach ($this->counters as $row)
                        <li wire:key="counter-{{ $row['year'] }}" class="grid gap-3 px-4 py-3.5 sm:grid-cols-[80px_160px_minmax(0,1fr)] sm:items-start sm:px-4.5" data-counter="{{ $row['year'] }}">
                            <div class="text-[15px] font-bold">{{ $row['year'] }}</div>
                            <div>
                                @if ($row['editable'])
                                    <label for="counter-next-{{ $row['year'] }}" class="mb-1 block text-[12.5px] font-semibold">{{ __('orders.settings.next_number') }}</label>
                                    <input id="counter-next-{{ $row['year'] }}" type="text" inputmode="numeric" wire:model.live.debounce.300ms="next.{{ $row['year'] }}" class="{{ $inputClass }} max-w-36 tabular-nums"
                                           @if ($errors->has('next.'.$row['year'])) aria-invalid="true" aria-describedby="counter-error-{{ $row['year'] }}" @endif>
                                    @error('next.'.$row['year']) <p id="counter-error-{{ $row['year'] }}" class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p> @enderror
                                @else
                                    <div class="text-[12.5px] text-ink-soft">{{ __('orders.settings.next_number') }}</div>
                                    <div class="font-semibold tabular-nums">{{ $row['next'] }}</div>
                                @endif
                            </div>
                            <div class="text-sm sm:text-[13px]">
                                <div>{{ trans_choice('orders.settings.issued', $row['issued'], ['count' => $row['issued']]) }}</div>
                                @if ($row['last'])
                                    <div class="mt-0.5 text-ink-soft">{{ __('orders.settings.last_issued', [
                                        'number' => $row['last']->number,
                                        'date' => $row['last']->contract_date->format('d.m.Y'),
                                        'client' => $row['last']->company?->displayName() ?? '—',
                                        'order' => $row['last']->orders->first()?->number ?? '—',
                                    ]) }}</div>
                                @elseif ($row['year'] > $year)
                                    <div class="mt-0.5 text-ink-soft">{{ __('orders.settings.starts', ['year' => $row['year'], 'number' => $row['next']]) }}</div>
                                @endif
                                @unless ($row['editable'])
                                    <x-crm.badge tone="muted" class="mt-1">{{ __('orders.settings.read_only') }}</x-crm.badge>
                                @endunless
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="po-threshold-title" data-po-threshold-card>
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
                    <h2 id="po-threshold-title" class="text-[15px] font-bold">{{ __('purchase_orders.settings.title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('purchase_orders.settings.intro') }}</p>
                </div>
                <div class="px-4 py-4 sm:px-4.5">
                    <label for="po-threshold" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('purchase_orders.settings.label') }}</label>
                    <input id="po-threshold" type="text" inputmode="numeric" wire:model.live.debounce.300ms="threshold" maxlength="24" autocomplete="off"
                           aria-describedby="po-threshold-hint{{ $errors->has('threshold') ? ' po-threshold-error' : '' }}" @if ($errors->has('threshold')) aria-invalid="true" @endif
                           class="{{ $inputClass }} max-w-60 tabular-nums">
                    <p id="po-threshold-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('purchase_orders.settings.hint') }}</p>
                    @error('threshold') <p id="po-threshold-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p> @enderror
                    @if (trim($threshold) === '')
                        <p class="mt-1 rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-po-threshold-empty>{{ __('purchase_orders.settings.empty') }}</p>
                    @endif
                </div>
            </section>

            <div @class(['fixed inset-x-0 bottom-0 z-20 border-t border-line bg-white/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(15,23,42,.08)]', 'hidden' => ! $dirty])
                 data-save-bar data-dirty="{{ $dirty ? 'true' : 'false' }}">
                <div class="mx-auto flex max-w-3xl flex-wrap items-center justify-end gap-2">
                    <span class="mr-auto text-sm font-semibold text-warn-fg">{{ __('crm.settings.unsaved') }}</span>
                    <button type="button" wire:click="discard" class="min-h-11 cursor-pointer rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('crm.settings.discard') }}</button>
                    <button type="submit" wire:loading.attr="disabled" @disabled($this->formatErrors !== []) data-action="save"
                            class="min-h-11 cursor-pointer rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9 sm:text-[13px]">
                        <span wire:loading.remove wire:target="save">{{ __('crm.settings.save') }}</span>
                        <span wire:loading wire:target="save">{{ __('crm.settings.saving') }}</span>
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
