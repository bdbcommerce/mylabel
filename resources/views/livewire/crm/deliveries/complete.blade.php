{{--
    Complete a delivery (spec §3.5), phone first: context card → accepted qty per line (stepper; All / Nothing
    accepted) → recipient (carrier: driver or office + tracking; pickup: power of attorney) → reason when anything is
    short (Other needs the text; Damaged shows the 1C write-off hint) → photos (up to 3) and serials → sticky bar with
    the live summary and Complete…, confirmed in x-crm.confirm-modal. Entries stay on any error; a conflict ("already
    completed by X at HH:MM") keeps them too. No money.
--}}
@php($inputClass = 'min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
@php($labelClass = 'mb-1 block text-[13px] font-semibold')
@php($method = $delivery->method)
@php($shipped = collect($lines)->mapWithKeys(fn ($line) => [$line['id'] => $line['qty']])->all())
<div x-data="{
         shipped: @js($shipped),
         num(value) { const n = parseFloat(String(value ?? '').replace(',', '.').replace(/\s/g, '')); return Number.isFinite(n) ? n : 0; },
         get accepted() { return Object.keys(this.shipped).reduce((sum, id) => sum + this.num($wire.accepted[id]), 0); },
         get total() { return Object.values(this.shipped).reduce((sum, qty) => sum + qty, 0); },
         get shortCount() { return Object.entries(this.shipped).filter(([id, qty]) => this.num($wire.accepted[id]) < qty).length; },
         fmt(n) { return String(+n.toFixed(3)).replace('.', ','); },
         touched() { window.dispatchEvent(new CustomEvent('crm-guard-dirty')); },
         step(id, delta) { this.touched(); const next = Math.max(0, Math.min(this.shipped[id], this.num($wire.accepted[id]) + delta)); $wire.$set('accepted.' + id, this.fmt(next), false); },
         all(full) { this.touched(); Object.entries(this.shipped).forEach(([id, qty]) => $wire.$set('accepted.' + id, full ? this.fmt(qty) : '0', false)); },
         ask() {
             const short = this.shortCount > 0;
             $store.confirm.ask({
                 title: @js(__('deliveries.ui.complete.confirm_title', ['number' => $delivery->number])),
                 body: [short ? @js(__('deliveries.ui.complete.confirm_short')) : null, this.accepted === 0 ? @js(__('deliveries.ui.complete.confirm_nothing')) : @js(__('deliveries.ui.complete.confirm_1c')), @js(__('deliveries.ui.complete.confirm_final'))].filter(Boolean).join(' '),
                 summary: [[@js(__('deliveries.ui.complete.result')), short ? @js(\App\Enums\DeliveryStatus::Partial->label()) : @js(\App\Enums\DeliveryStatus::Delivered->label())], [@js(__('deliveries.ui.complete.accepted_of')), this.fmt(this.accepted) + ' / ' + this.fmt(this.total)]],
                 confirm: @js(__('deliveries.ui.complete.confirm')),
                 busy: @js(__('crm.confirm.working')),
                 tone: 'primary',
                 action: async () => { window.crmLeaving = true; const error = await $wire.complete(); if (error) { window.crmLeaving = false; } return error; },
             });
         },
     }" data-guard-scope>
    <x-crm.unsaved-guard :dirty="$this->isTouched()" track-input sticky
                         :title="__('deliveries.ui.guard.title')" :body="__('deliveries.ui.guard.body')"
                         :confirm="__('deliveries.ui.guard.confirm')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.deliveries.show', $delivery) }}" class="inline-flex min-h-11 items-center font-mono hover:underline sm:min-h-0">← {{ $delivery->number }}</a>
    </nav>
    <h1 class="mb-4 text-[22px] font-bold">{{ __('deliveries.ui.complete.title') }}</h1>

    @if ($conflict)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-conflict>
            <p class="font-semibold">{{ $conflict }}</p>
            <a href="{{ route('crm.deliveries.show', $delivery) }}" class="mt-1 inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('deliveries.ui.complete.open_delivery') }}</a>
        </div>
    @endif
    @if ($formErrors !== [])
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" x-init="$el.focus()" data-error-summary>
            <ul class="list-disc pl-5">@foreach ($formErrors as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <div wire:offline class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="status">{{ __('deliveries.ui.complete.offline') }}</div>

    <div class="mb-4 rounded-[14px] border border-line bg-white px-4 py-3 text-sm sm:px-4.5" data-context>
        <p class="font-semibold">{{ $delivery->company?->displayName() }}</p>
        <p class="text-ink-soft">{{ $method->label() }}@if ($delivery->carrier_name) · {{ $delivery->carrier_name }}@endif @if ($delivery->address_text) · {{ $delivery->address_text }}@endif</p>
    </div>

    <form x-on:submit.prevent="ask()" novalidate class="flex flex-col gap-4 pb-24">
        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('deliveries.ui.complete.accepted_title') }}</h2>
                <div class="flex flex-wrap gap-2">
                    <button type="button" x-on:click="all(true)" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-9" data-action="all-accepted">{{ __('deliveries.ui.complete.all_accepted') }}</button>
                    <button type="button" x-on:click="all(false)" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-9" data-action="nothing-accepted">{{ __('deliveries.ui.complete.nothing_accepted') }}</button>
                </div>
            </div>
            <ul class="divide-y divide-line">
                @foreach ($lines as $line)
                    <li class="px-4 py-3 sm:px-4.5" wire:key="complete-line-{{ $line['id'] }}" data-complete-line>
                        <div class="font-semibold break-words">{{ $line['name'] }}</div>
                        <div class="font-mono text-xs text-ink-soft">{{ $line['sku'] }}</div>
                        <div class="mt-2 flex flex-wrap items-center gap-3">
                            <label for="accepted-{{ $line['id'] }}" class="text-[13px] text-ink-soft">{{ __('deliveries.ui.complete.accepted_label', ['unit' => $line['unit']]) }} · {{ __('deliveries.ui.columns.shipped') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['qty']) }}</label>
                            <div class="flex items-center gap-1.5">
                                <button type="button" x-on:click="step({{ $line['id'] }}, -1)" class="flex size-12 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg" aria-label="{{ __('deliveries.ui.complete.decrease', ['name' => $line['name']]) }}"><x-crm.icon name="minus" :size="18" /></button>
                                <input id="accepted-{{ $line['id'] }}" type="text" inputmode="{{ $line['whole'] ? 'numeric' : 'decimal' }}" wire:model="accepted.{{ $line['id'] }}" x-on:keydown.enter.prevent
                                       class="min-h-12 w-24 rounded-[9px] border bg-white px-3 text-center text-base outline-none focus:border-primary"
                                       x-bind:class="num($wire.accepted[{{ $line['id'] }}]) < shipped[{{ $line['id'] }}] ? 'border-amber-400 text-warn-fg' : 'border-line'">
                                <button type="button" x-on:click="step({{ $line['id'] }}, 1)" class="flex size-12 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg" aria-label="{{ __('deliveries.ui.complete.increase', ['name' => $line['name']]) }}"><x-crm.icon name="plus" :size="18" /></button>
                            </div>
                            <span class="text-[13px] font-semibold text-warn-fg" x-show="num($wire.accepted[{{ $line['id'] }}]) < shipped[{{ $line['id'] }}]" x-text="fmt(shipped[{{ $line['id'] }}] - num($wire.accepted[{{ $line['id'] }}])) + ' ' + @js($line['unit']) + ' ' + @js(__('deliveries.ui.complete.short'))"></span>
                        </div>
                        @if ($line['serialized'])
                            <details class="mt-2" data-serials-block>
                                <summary class="inline-flex min-h-11 cursor-pointer items-center text-[13px] font-semibold text-primary sm:min-h-0">{{ __('deliveries.ui.complete.serials') }}</summary>
                                <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                    @for ($k = 0; $k < min(20, (int) floor($line['qty'])); $k++)
                                        <input type="text" wire:model="serials.{{ $line['id'] }}.{{ $k }}" aria-label="{{ __('deliveries.ui.complete.serial_n', ['n' => $k + 1, 'name' => $line['name']]) }}" maxlength="64" class="{{ $inputClass }} font-mono" x-on:keydown.enter.prevent>
                                    @endfor
                                </div>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>

        <section class="rounded-[14px] border border-line bg-white p-4 sm:p-4.5">
            <h2 class="mb-3 text-[15px] font-bold">{{ $method === \App\Enums\DeliveryMethod::TransportCompany ? __('deliveries.ui.complete.handover_carrier') : __('deliveries.ui.complete.who') }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="recipient" class="{{ $labelClass }}">{{ $method === \App\Enums\DeliveryMethod::TransportCompany ? __('deliveries.ui.fields.carrier_recipient') : __('deliveries.ui.fields.recipient') }} <span class="text-bad-fg">*</span></label>
                    <input id="recipient" type="text" wire:model="recipientName" autocomplete="name" class="{{ $inputClass }}" x-on:keydown.enter.prevent>
                </div>
                @if ($method === \App\Enums\DeliveryMethod::Pickup)
                    <div>
                        <label for="poa" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.power_of_attorney') }}</label>
                        <input id="poa" type="text" wire:model="powerOfAttorneyNo" class="{{ $inputClass }}" x-on:keydown.enter.prevent>
                    </div>
                @endif
                @if ($method === \App\Enums\DeliveryMethod::TransportCompany)
                    <div>
                        <label for="carrier" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.carrier_name') }}</label>
                        <input id="carrier" type="text" wire:model="carrierName" class="{{ $inputClass }}" x-on:keydown.enter.prevent>
                    </div>
                    <div>
                        <label for="tracking" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.tracking') }} <span class="text-bad-fg">*</span></label>
                        <input id="tracking" type="text" wire:model="trackingNo" class="{{ $inputClass }}" x-on:keydown.enter.prevent>
                    </div>
                @endif
            </div>
        </section>

        <section x-show="shortCount > 0" x-cloak class="rounded-[14px] border border-amber-200 bg-white p-4 sm:p-4.5" data-reason-block x-data="{ reason: $wire.reasonCode }">
            <fieldset>
                <legend class="text-[15px] font-bold">{{ __('deliveries.ui.complete.reason_title') }} <span class="text-bad-fg">*</span></legend>
                <p class="mb-2 text-[12.5px] text-ink-soft">{{ __('deliveries.ui.complete.reason_hint') }}</p>
                <div class="grid gap-1.5 sm:grid-cols-2">
                    @foreach ($reasons as $reasonOption)
                        <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] border border-line px-3" wire:key="reason-{{ $reasonOption->value }}">
                            <input type="radio" name="reason" value="{{ $reasonOption->value }}" wire:model="reasonCode" x-on:change="reason = $event.target.value" class="size-4">
                            <span>{{ $reasonOption->label() }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <p x-show="reason === 'damaged'" x-cloak class="mt-2 rounded-[9px] border border-amber-200 bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-damaged-hint>{{ __('deliveries.warnings.damaged_hint') }}</p>
            <label for="reason-text" class="{{ $labelClass }} mt-3">{{ __('deliveries.ui.complete.reason_text') }}</label>
            <textarea id="reason-text" wire:model="reasonText" rows="2" class="{{ $inputClass }} py-2"></textarea>
            <p class="mt-0.5 text-[12px] text-ink-soft">{{ __('deliveries.ui.complete.reason_text_hint') }}</p>
            <p class="sr-only" aria-live="polite" x-text="shortCount > 0 ? @js(__('deliveries.ui.complete.reason_needed')) : ''"></p>
        </section>

        <section class="rounded-[14px] border border-line bg-white p-4 sm:p-4.5" data-photos-block>
            <h2 class="text-[15px] font-bold">{{ __('deliveries.ui.photos.title') }}</h2>
            <p class="mb-2 text-[12.5px] text-ink-soft">{{ __('deliveries.ui.photos.hint') }}</p>
            @if ($photos !== [])
                <ul class="mb-2 flex flex-wrap gap-2">
                    @foreach ($photos as $index => $photo)
                        <li class="flex items-center gap-1 rounded-[9px] border border-line px-2 py-1 text-[13px]" wire:key="new-photo-{{ $index }}">
                            <span class="max-w-40 truncate">{{ $photo->getClientOriginalName() }}</span>
                            <button type="button" wire:click="removePhoto({{ $index }})" class="flex size-9 cursor-pointer items-center justify-center rounded-lg hover:bg-muted-bg" aria-label="{{ __('deliveries.ui.photos.remove', ['name' => $photo->getClientOriginalName()]) }}"><x-crm.icon name="close" :size="14" /></button>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if (count($photos) < (int) config('crm.delivery_photos.max'))
                <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] border border-dashed border-line px-4 text-[14px] font-semibold text-primary hover:bg-muted-bg">
                    <x-crm.icon name="camera" :size="20" /> {{ __('deliveries.ui.photos.pick') }}
                    <input type="file" multiple accept="image/jpeg,image/png,image/webp" wire:model="photos" class="sr-only">
                </label>
            @endif
            <p wire:loading wire:target="photos" class="mt-1 text-[12.5px] text-ink-soft">{{ __('deliveries.ui.photos.uploading') }}</p>
            @error('photos.*')<p class="mt-1 text-[12.5px] text-bad-fg" role="alert">{{ $message }}</p>@enderror
        </section>

        <div class="sticky bottom-0 z-20 -mx-4 flex items-center justify-between gap-3 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border" data-complete-summary>
            <span class="text-[13px] font-semibold" aria-live="polite"
                  x-text="fmt(accepted) + ' / ' + fmt(total) + ' · ' + (shortCount > 0 ? @js(\App\Enums\DeliveryStatus::Partial->label()) : @js(\App\Enums\DeliveryStatus::Delivered->label()))"></span>
            <button type="submit" @disabled($conflict !== null) class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:text-[13px]" data-action="complete">
                <x-crm.icon name="check" :size="15" /> {{ __('deliveries.ui.complete.submit') }}
            </button>
        </div>
    </form>
</div>
