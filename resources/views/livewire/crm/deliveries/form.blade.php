{{--
    New delivery / edit pending (spec §3.4). Lines first (ordered · accepted · on the way · open · available · this
    delivery), then the method cards and the method's fields, planned date, courier instructions, internal note and
    the fixed warehouse. Error summary (role=alert, takes focus). Blocked client / nothing open: read-only with the
    reason. No money.
--}}
@php($inputClass = 'min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
@php($labelClass = 'mb-1 block text-[13px] font-semibold')
<div data-guard-scope>
    <x-crm.unsaved-guard :dirty="$this->isTouched()" track-input sticky
                         :title="__('deliveries.ui.guard.title')" :body="__('deliveries.ui.guard.body')"
                         :confirm="__('deliveries.ui.guard.confirm')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.orders') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.orders') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.orders.show', $order) }}" class="inline-flex min-h-11 items-center font-mono hover:underline sm:min-h-0">{{ $order->number }}</a>
    </nav>
    <h1 class="mb-4 text-[22px] font-bold">{{ $delivery ? __('deliveries.ui.form.edit_title', ['number' => $delivery->number]) : __('deliveries.ui.form.new_title') }}</h1>

    @if ($readOnly)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-refusal>
            <p class="font-semibold">{{ $this->refusal }}</p>
            @if ($pendingOfOrder->isNotEmpty())
                <p class="mt-1">{{ __('deliveries.ui.form.pending_can_complete') }}
                    @foreach ($pendingOfOrder as $pending)<a href="{{ route('crm.deliveries.show', $pending) }}" class="font-mono font-semibold underline">{{ $pending->number }}</a>@if (! $loop->last), @endif @endforeach
                </p>
            @endif
            <a href="{{ route('crm.orders.show', $order) }}" class="mt-2 inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('deliveries.ui.form.back_to_order') }}</a>
        </div>
    @endif

    @if ($formErrors !== [])
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" x-data x-init="$el.focus()" data-error-summary>
            <ul class="list-disc pl-5">@foreach ($formErrors as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="mb-4 rounded-[14px] border border-line bg-white px-4 py-3 text-sm sm:px-4.5">
        <p class="font-semibold">{{ $order->company?->displayName() }}</p>
        <p class="text-ink-soft">{{ $order->number }}@if ($order->salesContract) · {{ __('order_document.contract_line', ['number' => $order->salesContract->number, 'date' => $order->salesContract->contract_date->format('d.m.Y')]) }}@endif</p>
    </div>

    {{-- A successful save redirects: leaving on purpose, so the guard stays quiet; an error re-arms it. --}}
    <form novalidate x-data="{ async save() { window.crmLeaving = true; await $wire.save(); if ($wire.formErrors.length) { window.crmLeaving = false; } } }"
          x-on:submit.prevent="save()" x-on:keydown.ctrl.s.prevent="save()" x-on:keydown.meta.s.prevent="save()" class="flex flex-col gap-4 pb-24">
        <section class="@container overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="border-b border-line px-4 py-3 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('crm.documents.lines') }}</h2>
                <p class="text-[12.5px] text-ink-soft">{{ __('deliveries.ui.form.lines_hint') }}</p>
            </div>
            <ul class="divide-y divide-line">
                @foreach ($this->lines as $line)
                    @php($qty = (float) str_replace(',', '.', $qty[$line['id']] ?? '0'))
                    <li class="flex flex-wrap items-center gap-3 px-4 py-3 sm:px-4.5" wire:key="form-line-{{ $line['id'] }}" data-form-line="{{ $line['line_no'] }}">
                        <div class="min-w-0 flex-1 basis-60">
                            <div class="font-semibold break-words">{{ $line['name'] }}</div>
                            <div class="font-mono text-xs text-ink-soft">{{ $line['sku'] }}@if ($line['serialized']) · {{ __('deliveries.ui.form.serialized') }}@endif</div>
                            <div class="mt-1 flex flex-wrap gap-x-3 text-xs text-ink-soft">
                                <span>{{ __('deliveries.ui.columns.ordered') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['ordered']) }} {{ $line['unit'] }}</span>
                                <span>{{ __('deliveries.ui.columns.accepted') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['accepted']) }}</span>
                                <span>{{ __('deliveries.ui.columns.on_the_way') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['pending']) }}</span>
                                <span class="font-semibold text-ink">{{ __('deliveries.ui.columns.open') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['open']) }}</span>
                                <span>{{ __('deliveries.ui.columns.available') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['available']) }}</span>
                            </div>
                        </div>
                        @if ($line['open'] <= 0)
                            <span class="text-[13px] text-ink-soft">{{ $line['accepted'] >= $line['ordered'] ? __('deliveries.ui.form.line_done') : __('deliveries.ui.form.all_on_the_way') }}</span>
                        @else
                            <div class="w-36">
                                <label for="qty-{{ $line['id'] }}" class="sr-only">{{ __('deliveries.ui.columns.this_delivery') }}: {{ $line['name'] }}</label>
                                <input id="qty-{{ $line['id'] }}" type="text" inputmode="{{ $line['whole'] ? 'numeric' : 'decimal' }}" wire:model="qty.{{ $line['id'] }}" @disabled($readOnly)
                                       x-on:keydown.enter.prevent class="{{ $inputClass }} text-right" placeholder="0">
                                <p class="mt-0.5 text-right text-[11.5px] text-ink-soft">{{ __('deliveries.ui.form.max', ['qty' => \App\Services\Documents\OfferDocument::quantity($line['open']), 'unit' => $line['unit']]) }}</p>
                                @if ($qty > $line['available'])
                                    <p class="mt-0.5 text-right text-[11.5px] text-warn-fg" data-over-stock>{{ __('deliveries.ui.form.in_stock', ['qty' => \App\Services\Documents\OfferDocument::quantity($line['available']), 'unit' => $line['unit']]) }}</p>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($this->hasServices)
                <p class="border-t border-line px-4 py-2.5 text-[12.5px] text-ink-soft sm:px-4.5" data-services-note>{{ __('deliveries.ui.form.services_note') }}</p>
            @endif
        </section>

        <section class="rounded-[14px] border border-line bg-white p-4 sm:p-4.5">
            <fieldset @disabled($readOnly)>
                <legend class="mb-2 text-[15px] font-bold">{{ __('deliveries.ui.fields.method') }} <span class="text-bad-fg">*</span></legend>
                <div class="grid gap-2 sm:grid-cols-3">
                    @foreach ($methods as $methodOption)
                        <label wire:key="method-{{ $methodOption->value }}" @class(['flex min-h-11 cursor-pointer gap-2 rounded-[11px] border px-3 py-2.5', 'border-primary bg-primary-light' => $method === $methodOption->value, 'border-line' => $method !== $methodOption->value])>
                            <input type="radio" name="method" value="{{ $methodOption->value }}" wire:model.live="method" class="mt-1 size-4">
                            <span><span class="block font-semibold">{{ $methodOption->label() }}</span><span class="block text-[12.5px] text-ink-soft">{{ __("deliveries.ui.form.method_hints.{$methodOption->value}") }}</span></span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            @if ($method === 'pickup')
                <p class="mt-3 rounded-[9px] bg-canvas px-3 py-2 text-[13px] text-ink-soft" data-pickup-note>{{ __('deliveries.ui.form.pickup_note') }}</p>
            @else
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label for="address-choice" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.address') }} <span class="text-bad-fg">*</span></label>
                        <select id="address-choice" wire:model.live="addressChoice" class="{{ $inputClass }}" @disabled($readOnly)>
                            @foreach ($this->addresses as $address)
                                <option value="{{ $address->id }}" wire:key="addr-{{ $address->id }}">{{ $address->address }}@if ($address->id === $order->delivery_address_id) · {{ __('deliveries.ui.form.order_address') }}@elseif ($address->is_default) · {{ __('deliveries.ui.form.default_address') }}@endif</option>
                            @endforeach
                            <option value="{{ \App\Livewire\Crm\Deliveries\Form::OTHER_ADDRESS }}">{{ __('deliveries.ui.form.other_address') }}</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="address-text" class="{{ $labelClass }}">{{ __('deliveries.ui.form.address_text') }}</label>
                        <textarea id="address-text" wire:model="addressText" rows="2" class="{{ $inputClass }} py-2" @disabled($readOnly)></textarea>
                        <p class="mt-0.5 text-[12px] text-ink-soft">{{ __('deliveries.ui.form.address_hint') }}</p>
                    </div>
                    <div>
                        <label for="contact-name" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.contact_name') }}</label>
                        <input id="contact-name" type="text" wire:model="contactName" class="{{ $inputClass }}" @disabled($readOnly)>
                    </div>
                    <div>
                        <label for="contact-phone" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.contact_phone') }} <span class="text-bad-fg">*</span></label>
                        <input id="contact-phone" type="tel" inputmode="tel" wire:model="contactPhone" placeholder="+998" class="{{ $inputClass }}" @disabled($readOnly)>
                    </div>
                    @if ($method === 'transport_company')
                        <div>
                            <label for="carrier-name" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.carrier_name') }}</label>
                            <input id="carrier-name" type="text" wire:model="carrierName" class="{{ $inputClass }}" @disabled($readOnly)>
                        </div>
                        <div>
                            <label for="tracking-no" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.tracking') }}</label>
                            <input id="tracking-no" type="text" wire:model="trackingNo" class="{{ $inputClass }}" @disabled($readOnly)>
                            <p class="mt-0.5 text-[12px] text-ink-soft">{{ __('deliveries.ui.form.tracking_hint') }}</p>
                        </div>
                    @endif
                    <div>
                        <label for="courier" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.courier') }}</label>
                        <select id="courier" wire:model="courierId" class="{{ $inputClass }}" @disabled($readOnly)>
                            <option value="">{{ __('deliveries.ui.assign.later') }}</option>
                            @foreach ($this->couriers as $courierOption)
                                <option value="{{ $courierOption->id }}" wire:key="courier-{{ $courierOption->id }}">{{ $courierOption->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            @endif

            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="planned-date" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.planned') }}</label>
                    <input id="planned-date" type="date" wire:model="plannedDate" class="{{ $inputClass }}" @disabled($readOnly)>
                </div>
                <div class="sm:col-span-2">
                    <label for="instructions" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.instructions') }}</label>
                    <textarea id="instructions" wire:model="instructions" rows="2" class="{{ $inputClass }} py-2" @disabled($readOnly)></textarea>
                    <p class="mt-0.5 text-[12px] text-ink-soft">{{ __('deliveries.ui.instructions_hint') }}</p>
                </div>
                <div class="sm:col-span-2">
                    <label for="notes" class="{{ $labelClass }}">{{ __('deliveries.ui.fields.notes') }}</label>
                    <textarea id="notes" wire:model="notes" rows="2" class="{{ $inputClass }} py-2" @disabled($readOnly)></textarea>
                    <p class="mt-0.5 text-[12px] text-ink-soft">{{ __('deliveries.ui.notes_hint') }}</p>
                </div>
            </div>
            <p class="mt-3 text-[12.5px] text-ink-soft" data-warehouse>{{ __('deliveries.ui.form.warehouse_fixed', ['warehouse' => \App\Models\Warehouse::find($delivery?->warehouse_id ?? app(\App\Services\Pricing\StockAvailability::class)->defaultWarehouseId())?->code ?? '—']) }}</p>
        </section>

        <div class="sticky bottom-0 z-20 -mx-4 flex items-center justify-end gap-2 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border">
            <a href="{{ $delivery ? route('crm.deliveries.show', $delivery) : route('crm.orders.show', $order) }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('crm.confirm.cancel') }}</a>
            @unless ($readOnly)
                <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]" wire:loading.attr="disabled" data-action="save">
                    {{ $delivery ? __('deliveries.ui.form.save') : __('deliveries.ui.form.create') }}
                </button>
            @endunless
        </div>
    </form>
</div>
