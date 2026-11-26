@php($input = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary sm:min-h-10 sm:text-[13px]')
@php($area = 'w-full rounded-lg border border-line bg-white px-3 py-2 text-base outline-none focus:border-primary sm:text-[13px]')
@php($label = 'mb-1 block text-sm font-semibold sm:text-[13px]')
@php($card = 'rounded-[14px] border border-line bg-white p-4 sm:p-5')
@php($err = fn (string $field) => $errors->has($field) ? $errors->first($field) : null)
@php($combobox = '{ active: -1, options() { return [...$el.querySelectorAll(\'[role=option]:not([aria-disabled=true])\')]; }, move(step) { const o = this.options(); if (! o.length) { return; } this.active = (this.active + step + o.length) % o.length; o[this.active].scrollIntoView({ block: \'nearest\' }); }, pick() { const o = this.options(); if (this.active >= 0 && o[this.active]) { o[this.active].click(); this.active = -1; return true; } return false; } }')
<div x-data x-on:crm-focus-errors.window="$nextTick(() => document.getElementById('create-errors')?.focus())" data-guard-scope>
    <x-crm.unsaved-guard :dirty="$fault !== '' || $equipmentId !== null || $manual || $companyId !== null" track-input sticky
                         :title="__('service_ui.guard.title')" :body="__('service_ui.guard.body')"
                         :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.service-tickets') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.service-tickets') }}</a>
        <span aria-hidden="true">/</span>
    </nav>
    <h1 class="mb-4 text-[22px] font-bold">{{ __('service_ui.create.title') }}</h1>

    @if ($lead = $this->lead())
        <div class="mb-4 rounded-[11px] border border-primary/20 bg-primary-light px-4 py-3 text-sm text-primary-dark" data-from-lead>
            {{ __('service_ui.create.from_lead', ['id' => $lead->id, 'date' => $lead->created_at->format('d.m.Y H:i')]) }}
            <a href="{{ route('crm.leads.show', $lead) }}" class="ml-1 font-semibold underline">{{ __('service_ui.create.open_lead') }}</a>
        </div>
    @endif

    @if ($errors->any())
        <div id="create-errors" tabindex="-1" class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg outline-none" role="alert" data-error-summary>
            <p class="font-semibold">{{ __('service_ui.create.errors') }}</p>
            <ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="grid max-w-3xl gap-4">
        {{-- 1 · Type --}}
        <section class="{{ $card }}">
            <h2 id="create-type-title" class="mb-3 text-[15px] font-bold">1 · {{ __('service_ui.create.type') }}</h2>
            <div class="grid gap-2 sm:grid-cols-3" role="radiogroup" aria-labelledby="create-type-title">
                @foreach (['repair', 'on_site', 'pre_sale'] as $option)
                    @continue($option === 'pre_sale' && $lead)
                    <label class="flex min-h-11 cursor-pointer items-start gap-2 rounded-[11px] border border-line px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-primary-light has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary" wire:key="type-{{ $option }}">
                        <input type="radio" name="ticket-type" wire:model.live="type" value="{{ $option }}" class="mt-1 accent-primary" data-type="{{ $option }}">
                        <span><span class="block font-semibold">{{ __('service.types.'.$option) }}</span><span class="block text-[12.5px] text-ink-soft">{{ __('service_ui.create.type_hint.'.$option) }}</span></span>
                    </label>
                @endforeach
            </div>
        </section>

        {{-- 2 · Client --}}
        @if ($type !== 'pre_sale')
            <section class="{{ $card }}">
                <h2 class="mb-3 text-[15px] font-bold">2 · {{ __('service_ui.create.client') }}</h2>
                @if ($this->company)
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-[11px] bg-canvas px-3 py-2.5">
                        <div><p class="font-semibold">{{ $this->company->displayName() }}</p>
                            @if ($companyFromSerial)<p class="text-[12.5px] text-ink-soft">{{ __('service_ui.create.from_serial') }}</p>@endif</div>
                        <button type="button" wire:click="clearCompany" class="inline-flex min-h-11 cursor-pointer items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('service_ui.create.change') }}</button>
                    </div>
                    @if ($this->company->status === \App\Enums\CompanyStatus::Blocked)
                        <p class="mt-2 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-[13px] text-bad-fg" data-blocked>{{ __('service_ui.money.blocked_banner') }}</p>
                    @endif
                    @if ($this->overdue)
                        <p class="mt-2 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-[13px] text-bad-fg" data-overdue>{{ __('service_ui.money.overdue_banner') }}</p>
                    @endif

                    <label for="contact" class="{{ $label }} mt-3">{{ __('service_ui.create.contact') }} *</label>
                    <select id="contact" wire:model.live="contactId" class="{{ $input }}" @if ($err('contact_id')) aria-invalid="true" @endif>
                        <option value="">—</option>
                        @foreach ($this->contacts as $contact)
                            <option value="{{ $contact->id }}" wire:key="contact-{{ $contact->id }}">{{ $contact->name }}@if ($contact->pivot?->position) · {{ $contact->pivot->position }}@endif · {{ $contact->hasTelegram() ? __('service_ui.fields.telegram_yes') : __('service_ui.fields.telegram_no') }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.contact_hint') }}</p>
                    @if ($err('contact_id'))<p class="mt-1 text-[12.5px] text-bad-fg">{{ $err('contact_id') }}</p>@endif
                @else
                    {{-- ARIA 1.2 combobox (the ticket page's line search pattern): ↑/↓ move, Enter picks, Esc clears. --}}
                    <div x-data="{{ $combobox }}" data-guard-ignore>
                        <label for="company-search" class="{{ $label }}">{{ __('service_ui.create.company') }} *</label>
                        <input id="company-search" type="search" wire:model.live.debounce.300ms="companySearch" autocomplete="off" placeholder="{{ __('service_ui.create.company_placeholder') }}" class="{{ $input }}"
                               role="combobox" aria-autocomplete="list" aria-controls="company-results" aria-expanded="{{ $this->companyResults->isNotEmpty() ? 'true' : 'false' }}"
                               x-bind:aria-activedescendant="active >= 0 ? 'company-option-' + active : null" aria-describedby="company-hint company-count"
                               x-on:input="active = -1" x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.enter.prevent="pick()"
                               x-on:keydown.escape.prevent.stop="if (active >= 0) { active = -1 } else { $wire.set('companySearch', '') }"
                               @if ($err('company_id')) aria-invalid="true" @endif>
                        <p id="company-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.company_hint') }}</p>
                        <p id="company-count" class="sr-only" aria-live="polite">@if (\App\Services\Search\SearchTerm::isLongEnough($companySearch)){{ trans_choice('service_ui.create.found', $this->companyResults->count(), ['count' => $this->companyResults->count()]) }}@endif</p>
                        @if ($err('company_id'))<p class="mt-1 text-[12.5px] text-bad-fg">{{ $err('company_id') }}</p>@endif
                        @if ($this->companyResults->isNotEmpty())
                            <ul id="company-results" class="mt-2 divide-y divide-line rounded-[9px] border border-line data-stale:pointer-events-none data-stale:opacity-40" role="listbox" aria-label="{{ __('service_ui.create.company') }}" wire:loading.attr="data-stale" wire:target="companySearch">
                                @foreach ($this->companyResults as $result)
                                    <li id="company-option-{{ $loop->index }}" role="option" aria-selected="false" x-bind:aria-selected="(active === {{ $loop->index }}).toString()" x-bind:class="active === {{ $loop->index }} && 'bg-muted-bg'"
                                        wire:key="company-{{ $result->id }}" wire:click="pickCompany({{ $result->id }})" class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-3 py-2 hover:bg-muted-bg" data-company-option>
                                        <span class="font-semibold">{{ $result->displayName() }}</span><span class="font-mono text-xs text-ink-soft">{{ $result->tax_id }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endif
            </section>
        @endif

        {{-- 3 · Unit --}}
        <section class="{{ $card }}">
            <h2 class="mb-1 text-[15px] font-bold">{{ $type === 'pre_sale' ? 2 : 3 }} · {{ __('service_ui.create.unit') }}</h2>
            <p class="mb-3 text-[12.5px] text-ink-soft">{{ $type === 'on_site' ? __('service_ui.create.unit_optional') : ($type === 'pre_sale' ? __('service_ui.create.unit_stock_only') : __('service_ui.create.unit_hint')) }}</p>

            @if ($this->pickedUnit)
                @php($picked = $this->pickedUnit)
                <div class="rounded-[11px] bg-canvas px-3 py-2.5" data-picked-unit>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="font-semibold">{{ $picked->displayName() }} <span class="font-mono text-ink-soft">{{ $picked->serial_number }}</span></p>
                        <x-crm.badge :tone="$picked->status->tone()">{{ $picked->status->label() }}</x-crm.badge>
                    </div>
                    <p class="mt-1 text-[12.5px] text-ink-soft">
                        @if ($picked->company){{ __('service_ui.create.owner', ['name' => $picked->company->displayName()]) }}@endif
                        @if ($picked->sold_at) · {{ __('service_ui.create.sold', ['date' => $picked->sold_at->format('d.m.Y')]) }}@endif
                        @if ($picked->deliveryItem?->delivery) · {{ $picked->deliveryItem->delivery->number }}@endif
                        @if ($picked->goodsReceiptItem?->goodsReceipt) · {{ $picked->goodsReceiptItem->goodsReceipt->number }}@endif
                    </p>
                    @if ($picked->company_id !== null && $companyId !== null && $picked->company_id !== $companyId)
                        <p class="mt-1 text-[12.5px] text-warn-fg">{{ __('service_ui.create.other_owner') }}</p>
                    @endif
                    @if ($type === 'pre_sale')<p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.pre_sale_hold') }}</p>@endif
                    <button type="button" wire:click="clearUnit" class="mt-1 inline-flex min-h-11 cursor-pointer items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('service_ui.create.change') }}</button>
                </div>
            @elseif ($manual)
                <div class="grid gap-3 sm:grid-cols-2" data-manual-unit>
                    <div class="sm:col-span-2">
                        <label for="unit-product" class="{{ $label }}">{{ __('service_ui.create.product') }}</label>
                        @if ($unit['product_id'])
                            <p class="flex items-center justify-between gap-2 rounded-lg bg-canvas px-3 py-1 text-[13px]">{{ \App\Models\Product::withTrashed()->find($unit['product_id'])?->name }}
                                <button type="button" wire:click="pickUnitProduct(null)" class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary hover:underline sm:min-h-8">{{ __('service_ui.create.change') }}</button></p>
                        @else
                            <input id="unit-product" type="search" wire:model.live.debounce.300ms="unitProductSearch" class="{{ $input }}" placeholder="{{ __('service_ui.create.product_placeholder') }}">
                            @foreach ($this->unitProducts as $product)
                                <button type="button" wire:key="unit-product-{{ $product->id }}" wire:click="pickUnitProduct({{ $product->id }})" class="mt-1 block w-full rounded-lg border border-line px-3 py-2 text-left text-[13px] hover:bg-muted-bg">{{ $product->name }} <span class="font-mono text-ink-soft">{{ $product->sku }}</span></button>
                            @endforeach
                            <label for="unit-model" class="{{ $label }} mt-2">{{ __('service_ui.create.model_text') }}</label>
                            <input id="unit-model" type="text" wire:model="unit.model_text" maxlength="255" class="{{ $input }}">
                        @endif
                    </div>
                    <div>
                        <label for="unit-serial" class="{{ $label }}">{{ __('service_ui.create.serial') }} *</label>
                        <input id="unit-serial" type="text" wire:model="unit.serial" maxlength="64" class="{{ $input }} font-mono" @if ($err('serial_number')) aria-invalid="true" @endif>
                        @if ($err('serial_number'))<p class="mt-1 text-[12.5px] text-bad-fg">{{ $err('serial_number') }}</p>@endif
                    </div>
                    <fieldset>
                        <legend class="{{ $label }}">{{ __('service_ui.create.who_sold') }}</legend>
                        <label class="flex min-h-11 items-center gap-2 text-[13px]"><input type="radio" name="unit-sold-by" wire:model.live="unit.sold_by_us" value="1" class="accent-primary"> {{ __('service_ui.create.sold_by_us') }}</label>
                        <label class="flex min-h-11 items-center gap-2 text-[13px]"><input type="radio" name="unit-sold-by" wire:model.live="unit.sold_by_us" value="0" class="accent-primary"> {{ __('service_ui.create.sold_elsewhere') }}</label>
                    </fieldset>
                    <div>
                        <label for="unit-sold" class="{{ $label }}">{{ __('service_ui.create.sold_at') }}</label>
                        <input id="unit-sold" type="date" wire:model="unit.sold_at" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="unit-warranty" class="{{ $label }}">{{ __('service_ui.create.warranty_until') }}</label>
                        <input id="unit-warranty" type="date" wire:model.live="unit.warranty_until" class="{{ $input }}">
                        <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.warranty_until_hint') }}</p>
                    </div>
                    @if ($unit['warranty_until'] !== '')
                        <div class="sm:col-span-2">
                            <label for="unit-source" class="{{ $label }}">{{ __('service_ui.create.source') }} *</label>
                            <input id="unit-source" type="text" wire:model="unit.warranty_source_note" maxlength="1000" class="{{ $input }}" @if ($err('unit.warranty_source_note')) aria-invalid="true" @endif>
                            @if ($err('unit.warranty_source_note'))<p class="mt-1 text-[12.5px] text-bad-fg">{{ $err('unit.warranty_source_note') }}</p>@endif
                        </div>
                    @endif
                </div>
            @else
                {{-- Combobox as the client picker; Enter with nothing highlighted runs the exact lookup (a scanner sends Enter). --}}
                <div x-data="crmSerialScan" class="relative" data-guard-ignore>
                    <label for="serial-search" class="{{ $label }}">{{ __('service_ui.create.serial') }} {{ $type === 'on_site' ? '' : '*' }}</label>
                    <div class="flex gap-2">
                        <input id="serial-search" x-ref="serial" type="search" wire:model.live.debounce.250ms="serialSearch" autocomplete="off" role="combobox" aria-autocomplete="list" aria-controls="serial-results"
                               aria-expanded="{{ \App\Services\Search\SearchTerm::isLongEnough($serialSearch) ? 'true' : 'false' }}" x-bind:aria-activedescendant="active >= 0 ? 'serial-option-' + active : null"
                               x-on:input="active = -1" x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.enter.prevent="pick() || $wire.findExactUnit()"
                               x-on:keydown.escape.prevent.stop="if (active >= 0) { active = -1 } else { $wire.set('serialSearch', '') }"
                               class="{{ $input }} font-mono" aria-describedby="serial-hint @if ($err('equipment_id')) serial-error @endif" @if ($err('equipment_id')) aria-invalid="true" @endif>
                        <button type="button" x-show="supported" x-cloak x-on:click="open()" class="inline-flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg border border-line hover:bg-muted-bg sm:size-10" aria-label="{{ __('service_ui.create.scan') }}" title="{{ __('service_ui.create.scan') }}" data-scan>
                            <x-crm.icon name="camera" :size="18" />
                        </button>
                    </div>
                    <p id="serial-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.serial_hint') }}</p>
                    @if ($err('equipment_id'))<p id="serial-error" class="mt-1 text-[12.5px] text-bad-fg">{{ $err('equipment_id') }}</p>@endif
                    <p class="sr-only" aria-live="polite">@if (\App\Services\Search\SearchTerm::isLongEnough($serialSearch)){{ trans_choice('service_ui.create.found', $this->serialResults->count(), ['count' => $this->serialResults->count()]) }}@endif</p>

                    @if (mb_strlen(trim($serialSearch)) >= 3)
                        <ul id="serial-results" role="listbox" aria-label="{{ __('service_ui.create.serial') }}" class="mt-2 divide-y divide-line rounded-[9px] border border-line" wire:loading.class="opacity-40 pointer-events-none" wire:target="serialSearch">
                            @php($serialIndex = 0)
                            @foreach ($this->serialResults as $result)
                                @php($onTest = $result->status === \App\Enums\EquipmentStatus::Reserved ? $result->openTicket() : null)
                                <li role="option" aria-selected="false" wire:key="serial-{{ $result->id }}"
                                    @if ($onTest) aria-disabled="true" @else id="serial-option-{{ $serialIndex }}" x-bind:aria-selected="(active === {{ $serialIndex }}).toString()" x-bind:class="active === {{ $serialIndex }} && 'bg-muted-bg'" wire:click="pickUnit({{ $result->id }})" @php($serialIndex++) @endif
                                    @class(['flex min-h-11 flex-wrap items-center justify-between gap-2 px-3 py-2', 'cursor-pointer hover:bg-muted-bg' => ! $onTest, 'opacity-60' => $onTest]) data-serial-option>
                                    <span><span class="font-mono font-semibold">{{ $result->serial_number }}</span> · {{ $result->displayName() }}
                                        <span class="block text-[12px] text-ink-soft">{{ $result->company?->displayName() ?? __('service_ui.list.stock') }}@if ($result->warranty_until) · {{ \App\Services\ServiceTickets\TicketView::warrantyResult(\Illuminate\Support\Carbon::parse($result->warranty_until))[0] }}@endif @if ($onTest) · {{ __('service_ui.create.on_test', ['number' => $onTest->number]) }}@endif</span></span>
                                    <x-crm.badge :tone="$result->status->tone()">{{ $result->status->label() }}</x-crm.badge>
                                </li>
                            @endforeach
                            @foreach ($this->similarSerials as $similar)
                                <li role="option" aria-selected="false" id="serial-option-{{ $serialIndex }}" x-bind:aria-selected="(active === {{ $serialIndex }}).toString()" x-bind:class="active === {{ $serialIndex }} && 'bg-muted-bg'"
                                    wire:key="similar-{{ $similar->id }}" wire:click="pickUnit({{ $similar->id }})" class="flex min-h-11 cursor-pointer flex-wrap items-center gap-1 px-3 py-2 text-[12.5px] hover:bg-muted-bg" data-serial-option>
                                    {{ __('service_ui.create.similar') }} <span class="font-mono font-semibold text-primary underline">{{ $similar->serial_number }}</span> · {{ $similar->displayName() }}
                                </li>
                                @php($serialIndex++)
                            @endforeach
                            @if ($type !== 'pre_sale')
                                <li role="option" aria-selected="false" id="serial-option-{{ $serialIndex }}" x-bind:aria-selected="(active === {{ $serialIndex }}).toString()" x-bind:class="active === {{ $serialIndex }} && 'bg-muted-bg'"
                                    wire:click="useManualUnit" class="flex min-h-11 w-full cursor-pointer items-center px-3 text-left text-[13px] font-semibold text-primary hover:bg-muted-bg" data-action="manual-unit">+ {{ __('service_ui.create.manual') }}</li>
                            @endif
                        </ul>
                    @endif

                    {{-- Esc closes only an open sheet (it used to jump focus to the serial field from anywhere). --}}
                    <div x-show="scanning" x-cloak class="fixed inset-0 z-[80] flex items-end justify-center bg-ink/45 sm:items-center" role="dialog" aria-modal="true" aria-labelledby="scan-title"
                         x-on:keydown.escape.window="if (scanning) { close() }" x-trap.inert.noscroll="scanning">
                        <div class="w-full max-w-md rounded-t-2xl bg-white p-4 sm:rounded-2xl">
                            <div class="flex items-center justify-between"><h3 id="scan-title" class="font-bold">{{ __('service_ui.create.scan_title') }}</h3>
                                <button type="button" x-on:click="close()" class="flex size-11 items-center justify-center" aria-label="{{ __('crm.confirm.close') }}"><x-crm.icon name="close" :size="18" /></button></div>
                            <video x-ref="video" class="mt-2 aspect-video w-full rounded-lg bg-ink" playsinline muted></video>
                            <p class="mt-2 text-[12.5px] text-ink-soft">{{ __('service_ui.create.scan_hint') }}</p>
                            <button type="button" x-on:click="close()" class="mt-2 min-h-11 w-full rounded-[9px] border border-line font-semibold">{{ __('service_ui.create.type_by_hand') }}</button>
                        </div>
                    </div>
                </div>
            @endif
        </section>

        {{-- 4 · Warranty --}}
        @php([$warrantyText, $warrantyTone, $ruleBilling] = $this->warranty)
        <section class="{{ $card }}">
            <h2 class="mb-3 text-[15px] font-bold">{{ $type === 'pre_sale' ? 3 : 4 }} · {{ __('service_ui.create.warranty') }}</h2>
            <div role="status" @class(['rounded-[11px] px-3 py-2.5 text-[13px] font-semibold', 'bg-ok-bg text-ok-fg' => $warrantyTone === 'ok', 'bg-bad-bg text-bad-fg' => $warrantyTone === 'bad', 'bg-warn-bg text-warn-fg' => $warrantyTone === 'warn', 'bg-muted-bg text-muted-fg' => $warrantyTone === 'muted']) data-warranty="{{ $warrantyTone }}">
                {{ $warrantyText }} · {{ __('service_ui.create.billing_is', ['billing' => ($billing !== '' ? \App\Enums\ServiceBilling::from($billing) : $ruleBilling)->label()]) }}
            </div>
            @if ($type !== 'pre_sale')
                @if ($isTechnical)
                    <div class="mt-3 grid gap-3 sm:grid-cols-2" data-override>
                        <div>
                            <label for="billing" class="{{ $label }}">{{ __('service_ui.create.override') }}</label>
                            <select id="billing" wire:model.live="billing" class="{{ $input }}">
                                <option value="">{{ __('service_ui.create.override_rule', ['billing' => $ruleBilling->label()]) }}</option>
                                @foreach ([\App\Enums\ServiceBilling::Warranty, \App\Enums\ServiceBilling::Paid] as $option)
                                    @continue($option === $ruleBilling)
                                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($billing !== '' && $billing !== $ruleBilling->value)
                            <div>
                                <label for="billing-reason" class="{{ $label }}">{{ __('service_ui.billing.reason') }} *</label>
                                <input id="billing-reason" type="text" wire:model="billingReason" maxlength="1000" class="{{ $input }}" @if ($err('reason')) aria-invalid="true" @endif>
                                <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.override_hint') }}</p>
                            </div>
                        @endif
                    </div>
                @else
                    <p class="mt-2 text-[12.5px] text-ink-soft">{{ __('service_ui.create.override_tech') }}</p>
                @endif
            @endif
        </section>

        {{-- 5 · Intake / visit / test --}}
        <section class="{{ $card }}">
            <h2 class="mb-3 text-[15px] font-bold">{{ $type === 'pre_sale' ? 4 : 5 }} · {{ __('service_ui.create.section_'.$type) }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                @if ($type !== 'pre_sale')
                    <div class="sm:col-span-2">
                        <label for="fault" class="{{ $label }}">{{ $type === 'on_site' ? __('service_ui.fields.task') : __('service_ui.create.fault') }} *</label>
                        <textarea id="fault" wire:model="fault" rows="3" maxlength="2000" class="{{ $area }}" @if ($err('reported_fault')) aria-invalid="true" aria-describedby="fault-error" @endif></textarea>
                        @if ($err('reported_fault'))<p id="fault-error" class="mt-1 text-[12.5px] text-bad-fg">{{ $err('reported_fault') }}</p>@endif
                    </div>
                @endif
                @if ($type === 'repair')
                    <div><label for="accessories" class="{{ $label }}">{{ __('service_ui.create.accessories') }}</label><input id="accessories" type="text" wire:model="accessories" maxlength="2000" class="{{ $input }}"><p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.on_receipt') }}</p></div>
                    <div><label for="condition" class="{{ $label }}">{{ __('service_ui.create.condition') }}</label><input id="condition" type="text" wire:model="condition" maxlength="2000" class="{{ $input }}"></div>
                @endif
                @if ($type === 'on_site')
                    <div><label for="visit-date" class="{{ $label }}">{{ __('service_ui.fields.visit_date') }} *</label><input id="visit-date" type="date" wire:model="visitDate" class="{{ $input }}" @if ($err('scheduled_at')) aria-invalid="true" @endif></div>
                    <div><label for="visit-time" class="{{ $label }}">{{ __('service_ui.fields.visit_time') }} *</label><input id="visit-time" type="time" wire:model="visitTime" class="{{ $input }}"><p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.tashkent_time') }}</p></div>
                    <fieldset class="sm:col-span-2">
                        <legend class="{{ $label }}">{{ __('service_ui.fields.site_address') }} *</legend>
                        @foreach ($addresses as $address)
                            <label class="flex min-h-11 items-center gap-2 text-[13px]" wire:key="address-{{ $address->id }}"><input type="radio" name="site-address" wire:model.live="siteAddress" value="{{ $address->id }}" class="accent-primary"> {{ $address->address }}</label>
                        @endforeach
                        <label class="flex min-h-11 items-center gap-2 text-[13px]"><input type="radio" name="site-address" wire:model.live="siteAddress" value="other" class="accent-primary"> {{ __('service_ui.fields.other_address') }}</label>
                        @if (! ctype_digit($siteAddress))
                            <input type="text" wire:model="siteAddressText" maxlength="1000" class="{{ $input }}" aria-label="{{ __('service_ui.fields.other_address') }}" @if ($err('site_address_text')) aria-invalid="true" @endif>
                        @endif
                        <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.create.address_snapshot') }}</p>
                    </fieldset>
                @endif
                @if ($isTechnical)
                    <div>
                        <label for="technician" class="{{ $label }}">{{ __('service_ui.fields.technician') }}</label>
                        <select id="technician" wire:model="technicianId" class="{{ $input }}">
                            <option value="">{{ __('service_ui.assign.later') }}</option>
                            @foreach ($technicians as $technician)<option value="{{ $technician['value'] }}">{{ $technician['label'] }}</option>@endforeach
                        </select>
                    </div>
                @endif
                <div class="sm:col-span-2">
                    <label for="notes" class="{{ $label }}">{{ $type === 'pre_sale' ? __('service_ui.create.what_to_check') : __('service_ui.create.notes') }}</label>
                    <textarea id="notes" wire:model="notes" rows="2" maxlength="2000" class="{{ $area }}"></textarea>
                </div>
            </div>
        </section>
    </div>

    <div class="sticky bottom-0 z-20 -mx-4 mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:max-w-3xl sm:rounded-[14px] sm:border" data-create-bar>
        <span class="text-[13px] text-ink-soft">
            @if ($type === 'pre_sale') {{ __('service_ui.create.no_notice') }}
            @elseif ($contactId === null) {{-- nothing until a contact is picked --}}
            @elseif ($this->contacts->firstWhere('id', $contactId)?->hasTelegram()) {{ $type === 'on_site' ? __('service_ui.create.notice_visit') : __('service_ui.create.notice') }}
            @else {{ __('service_ui.create.no_telegram') }} @endif
        </span>
        <div class="flex gap-2">
            <a href="{{ route('crm.service-tickets') }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-10 sm:text-[13px]">{{ __('crm.confirm.cancel') }}</a>
            {{-- crmLeaving only while the request runs: a refused submit keeps the unsaved guard on (design review). --}}
            <button type="button" wire:loading.attr="disabled" wire:target="create" x-on:click="window.crmLeaving = true; $wire.create().then((opened) => { if (opened !== true) { window.crmLeaving = false; } }, () => { window.crmLeaving = false; })" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-10 sm:text-[13px]" data-action="create">
                {{ $type === 'on_site' ? __('service_ui.create.submit_visit') : __('service_ui.create.submit') }}
            </button>
        </div>
    </div>

@script
<script>
    Alpine.data('crmSerialScan', () => ({
        active: -1,
        options() { return [...this.$root.querySelectorAll('#serial-results [role=option]:not([aria-disabled=true])')]; },
        move(step) { const o = this.options(); if (! o.length) { return; } this.active = (this.active + step + o.length) % o.length; o[this.active].scrollIntoView({ block: 'nearest' }); },
        pick() { const o = this.options(); if (this.active >= 0 && o[this.active]) { o[this.active].click(); this.active = -1; return true; } return false; },
        supported: 'BarcodeDetector' in window && !! navigator.mediaDevices?.getUserMedia,
        scanning: false,
        stream: null,
        async open() {
            this.scanning = true;
            try {
                this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
                this.$refs.video.srcObject = this.stream;
                await this.$refs.video.play();
                const detector = new BarcodeDetector();
                const tick = async () => {
                    if (! this.scanning) { return; }
                    const codes = await detector.detect(this.$refs.video).catch(() => []);
                    if (codes.length) { this.$wire.set('serialSearch', codes[0].rawValue); this.close(); return; }
                    requestAnimationFrame(tick);
                };
                tick();
            } catch (e) { this.close(); }
        },
        close() {
            this.scanning = false;
            this.stream?.getTracks().forEach((track) => track.stop());
            this.stream = null;
            this.$nextTick(() => this.$refs.serial?.focus());
        },
    }));
</script>
@endscript
</div>
