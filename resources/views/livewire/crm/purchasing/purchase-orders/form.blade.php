@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
@php($totals = $this->totals)
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
<div data-guard-scope x-on:keydown.window.prevent.ctrl.s="$wire.save()" x-on:keydown.window.prevent.meta.s="$wire.save()">
    <x-crm.unsaved-guard track-input sticky
                         :title="__('purchasing.form.guard_title')" :body="__('purchasing.form.guard_body')"
                         :confirm="__('purchasing.form.guard_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.purchase-orders') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.purchase-orders') }}</a>
        <span aria-hidden="true">/</span> <span class="font-mono">{{ $purchaseOrder->number }}</span>
    </nav>
    <div class="mb-4 flex flex-wrap items-center gap-2">
        <h1 class="font-mono text-[22px] font-bold">{{ $purchaseOrder->number }}</h1>
        @include('livewire.crm.purchasing.purchase-orders.partials.badges', ['purchaseOrder' => $purchaseOrder])
    </div>
    <ol class="mb-4 flex gap-3 text-[13px]" aria-label="{{ __('purchasing.create.steps') }}">
        <li class="text-ink-soft">✓ 1. {{ __('purchasing.create.step_header') }}</li>
        <li class="font-semibold text-primary" aria-current="step">2. {{ __('purchasing.create.step_lines') }}</li>
    </ol>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" aria-live="polite">{{ $notice }}</div>
    @endif
    @if ($errors->any())
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" x-data x-init="$el.focus()" data-error-summary>
            <ul class="list-disc pl-5 [overflow-wrap:anywhere]">@foreach (collect($errors->getMessages())->unique(fn ($messages) => $messages[0]) as $key => $messages)<li><a href="#{{ \App\Livewire\Crm\Purchasing\PurchaseOrders\Form::errorTarget($key) }}" class="underline" data-error-link="{{ $key }}" x-on:click.prevent="{{ \Illuminate\Support\Js::from(\App\Livewire\Crm\Purchasing\PurchaseOrders\Form::errorLine($key)) }} !== null && window.dispatchEvent(new CustomEvent('po-open-line', { detail: {{ \Illuminate\Support\Js::from(\App\Livewire\Crm\Purchasing\PurchaseOrders\Form::errorLine($key)) }} })); setTimeout(() => document.getElementById({{ \Illuminate\Support\Js::from(\App\Livewire\Crm\Purchasing\PurchaseOrders\Form::errorTarget($key)) }})?.focus(), 60)">{{ $messages[0] }}</a></li>@endforeach</ul>
        </div>
    @endif
    @php($returned = $purchaseOrder->statusHistory()->where('event', \App\Enums\DocumentHistoryEvent::Returned->value)->latest('id')->first())
    @if ($returned && $purchaseOrder->submitted_at)
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-returned-comment>
            <b>{{ __('purchasing.form.returned', ['name' => $returned->user?->name ?? '—']) }}</b> {{ $returned->comment }}
        </div>
    @endif

    <div class="grid gap-4 min-[1100px]:grid-cols-[minmax(0,1fr)_320px]">
        <div class="flex min-w-0 flex-col gap-4">
            <section class="@container rounded-[14px] border border-line bg-white px-4 py-4 sm:px-4.5" data-guard-ignore
                     x-data="{ active: -1, options() { return [...$el.querySelectorAll('[role=option]:not([aria-disabled=true])')]; },
                               move(step) { const o = this.options(); if (! o.length) { return; } this.active = (this.active + step + o.length) % o.length; o[this.active].scrollIntoView({ block: 'nearest' }); } }">
                <label for="po-product-search" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('purchasing.form.add_product') }}</label>
                <input id="po-product-search" type="search" autocomplete="off" wire:model.live.debounce.300ms="productSearch"
                       role="combobox" aria-autocomplete="list" aria-controls="po-product-results" aria-expanded="{{ $searchLong ? 'true' : 'false' }}"
                       x-bind:aria-activedescendant="active >= 0 ? 'po-product-' + active : null" aria-describedby="po-product-hint"
                       x-on:input="active = -1" x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                       x-on:keydown.enter.prevent="if (active >= 0) { options()[active]?.click(); }" x-on:keydown.escape.prevent="$wire.set('productSearch', '')"
                       placeholder="{{ __('crm.offer_editor.product_search') }}" class="{{ $inputClass }}">
                <p id="po-product-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('crm.offer_editor.min_chars') }}</p>
                @if ($searchLong)
                    <ul id="po-product-results" role="listbox" aria-label="{{ __('crm.offer_editor.results_label') }}" class="mt-2 max-h-96 divide-y divide-line overflow-y-auto rounded-[9px] border border-line" wire:loading.class="opacity-40" wire:target="productSearch">
                        @forelse ($this->productResults as $result)
                            @php($product = $result['product'])
                            <li id="po-product-{{ $loop->index }}" role="option" aria-selected="false" wire:key="po-product-{{ $product->id }}"
                                @if (! $result['eligible']) aria-disabled="true" @else wire:click="addProduct({{ $product->id }})" @endif
                                x-bind:class="active === {{ $loop->index }} && 'bg-muted-bg'"
                                @class(['flex min-h-11 flex-col gap-1 px-3 py-2 @xl:flex-row @xl:items-center @xl:justify-between', 'cursor-pointer hover:bg-muted-bg' => $result['eligible'], 'cursor-not-allowed opacity-55' => ! $result['eligible']])>
                                <span class="min-w-0"><b class="block break-words">{{ $product->name }}</b><span class="block font-mono text-xs text-ink-soft">{{ $product->sku }} · {{ __('purchasing.form.stock', ['qty' => \App\Services\Documents\OfferDocument::quantity(max(0, $result['stock']))]) }}</span></span>
                                <span class="text-[12.5px]">
                                    @if (! $result['eligible'])
                                        <x-crm.badge tone="muted" data-no-1c>{{ __('purchasing.form.not_in_1c') }}</x-crm.badge>
                                    @elseif ($result['last'])
                                        <span class="text-ink-soft" data-last-price>{{ __('purchasing.form.last_price', ['price' => \App\Services\Documents\OfferDocument::money($result['last']['price']), 'number' => $result['last']['number'], 'date' => \Illuminate\Support\Carbon::parse($result['last']['date'])->translatedFormat('j M')]) }}</span>
                                    @else
                                        <span class="text-ink-soft">{{ __('purchasing.form.no_last_price') }}</span>
                                    @endif
                                </span>
                            </li>
                        @empty
                            <li class="px-3 py-3 text-sm text-ink-soft" role="presentation">{{ __('crm.offers.form.no_products') }}</li>
                        @endforelse
                    </ul>
                @endif
            </section>

            <section class="@container overflow-hidden rounded-[14px] border border-line bg-white" data-po-editor-lines
                     x-data="{ narrow: false, measure() { this.narrow = this.$el.clientWidth < 672; } }"
                     x-init="measure(); new ResizeObserver(() => measure()).observe($el)">
                <h2 class="border-b border-line px-4 py-3.5 text-[15px] font-bold sm:px-4.5">{{ __('crm.documents.lines') }}</h2>
                @if ($lines === [])
                    <p class="px-4 py-8 text-center text-sm text-ink-soft" data-no-lines>{{ __('purchasing.po.no_lines') }}</p>
                @else
                    @php($vatRates = collect(config('crm.purchase_orders.expense_vat_rates', [12, 0])))
                    <ul class="divide-y divide-line">
                        @foreach ($lines as $index => $line)
                            @php($unit = \App\Models\Product::unitLabel($line['unit']))
                            @php($lineErrors = collect(['qty', 'unit_price', 'vat_rate'])->mapWithKeys(fn ($part) => [$part => $errors->first("lines.{$index}.{$part}")])->filter())
                            {{-- One row per line; below @2xl the inputs move into a bottom sheet (orders editor pattern, review 3c). --}}
                            <li wire:key="po-edit-line-{{ $line['product_id'] }}" @class(['px-4 py-3 sm:px-4.5', 'bg-primary-light/50' => $highlight === $index, 'shadow-[inset_3px_0_0_var(--color-red-500)]' => $lineErrors->isNotEmpty()]) data-line="{{ $index + 1 }}"
                                x-data="{ sheet: false, wide: window.matchMedia('(min-width: 901px)').matches }" x-init="$nextTick(() => { sheet = {{ $lineErrors->isNotEmpty() ? 'true' : 'false' }} && narrow })"
                                x-on:po-open-line.window="if ($event.detail === {{ $index }}) { sheet = narrow }">
                                <div class="flex items-center gap-3 @2xl:hidden">
                                    <button type="button" x-on:click="sheet = true" class="min-w-0 flex-1 cursor-pointer text-left" data-line-open>
                                        <b class="block truncate">{{ $index + 1 }}. {{ $line['name'] }}</b>
                                        <span class="block text-[12.5px] text-ink-soft">{{ $line['qty'] ?: '—' }} {{ $unit }} × {{ $line['unit_price'] !== '' ? \App\Services\Documents\OfferDocument::money(preg_replace('/\D+/', '', $line['unit_price'])) : '—' }}</span>
                                        @if ($lineErrors->isNotEmpty())<span class="block text-[12.5px] font-semibold text-bad-fg">{{ $lineErrors->first() }}</span>@endif
                                    </button>
                                    <x-crm.money :amount="$totals['lines'][$index] ?? 0" class="font-semibold" />
                                </div>
                                <div x-bind:class="sheet ? (wide ? 'fixed inset-0 z-[70] flex items-center justify-center bg-ink/45 p-4' : 'fixed inset-0 z-[70] flex items-end bg-ink/45') : 'hidden @2xl:block'" x-on:keydown.escape.stop="sheet = false">
                                    <div x-bind:class="sheet && (wide ? 'relative w-full max-w-[32rem] rounded-2xl bg-white px-5 py-4 shadow-2xl' : 'relative w-full rounded-t-2xl bg-white px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl')" x-bind:role="sheet ? 'dialog' : null" x-bind:aria-modal="sheet ? 'true' : null"
                                         x-trap.noscroll="sheet" class="grid gap-2 @2xl:grid-cols-[minmax(0,1fr)_110px_150px_90px_130px_44px] @2xl:items-start">
                                        <div class="min-w-0">
                                            <b class="block break-words">{{ $index + 1 }}. {{ $line['name'] }}</b>
                                            <span class="font-mono text-xs break-all text-ink-soft">{{ $line['sku'] }}</span>
                                        </div>
                                        <div>
                                            <label for="line-qty-{{ $index }}" class="text-[12px] text-ink-soft @2xl:sr-only">{{ __('purchasing.fields.qty') }} ({{ $unit }})</label>
                                            <input id="line-qty-{{ $index }}" type="number" inputmode="decimal" min="0" step="{{ $qtyStep($line['unit']) }}" wire:model.live.debounce.400ms="lines.{{ $index }}.qty" class="{{ $inputClass }} text-right tabular-nums"
                                                   @if (isset($lineErrors['qty'])) aria-invalid="true" aria-describedby="line-qty-error-{{ $index }}" @endif>
                                            @if (isset($lineErrors['qty']))<p id="line-qty-error-{{ $index }}" class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $lineErrors['qty'] }}</p>@endif
                                        </div>
                                        <div>
                                            <label for="line-price-{{ $index }}" class="text-[12px] text-ink-soft @2xl:sr-only">{{ __('purchasing.form.price_incl_vat') }}</label>
                                            <input id="line-price-{{ $index }}" type="text" inputmode="numeric" wire:model.live.debounce.400ms="lines.{{ $index }}.unit_price" class="{{ $inputClass }} text-right tabular-nums"
                                                   @if (isset($lineErrors['unit_price'])) aria-invalid="true" aria-describedby="line-price-error-{{ $index }}" @elseif ($line['prefilled']) aria-describedby="line-price-prefilled-{{ $index }}" @endif>
                                            @if (isset($lineErrors['unit_price']))<p id="line-price-error-{{ $index }}" class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $lineErrors['unit_price'] }}</p>@elseif ($line['prefilled'])<span id="line-price-prefilled-{{ $index }}" class="text-[11.5px] text-info-fg" data-prefilled>{{ __('purchasing.form.prefilled') }}</span>@endif
                                        </div>
                                        <div>
                                            <label for="line-vat-{{ $index }}" class="text-[12px] text-ink-soft @2xl:sr-only">{{ __('purchasing.fields.vat') }}</label>
                                            <select id="line-vat-{{ $index }}" wire:model.live="lines.{{ $index }}.vat_rate" class="{{ $inputClass }} cursor-pointer" @if (isset($lineErrors['vat_rate'])) aria-invalid="true" aria-describedby="line-vat-error-{{ $index }}" @endif>
                                                @foreach ($vatRates->concat([(float) $line['vat_rate']])->map(fn ($rate) => (float) $rate)->unique()->values() as $rate)
                                                    <option value="{{ rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.') }}">{{ $rate }}%</option>
                                                @endforeach
                                            </select>
                                            @if (isset($lineErrors['vat_rate']))<p id="line-vat-error-{{ $index }}" class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $lineErrors['vat_rate'] }}</p>@endif
                                        </div>
                                        <div class="text-right font-semibold @2xl:pt-2"><x-crm.money :amount="$totals['lines'][$index] ?? 0" data-line-total /></div>
                                        <div class="flex justify-between gap-2 @2xl:block">
                                            <button type="button" wire:click="removeLine({{ $index }})" class="flex size-11 cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg" aria-label="{{ __('purchasing.form.remove', ['name' => $line['name']]) }}">
                                                <x-crm.icon name="trash" :size="16" />
                                            </button>
                                            <button type="button" x-show="sheet" x-on:click="sheet = false" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 font-semibold text-white @2xl:hidden">{{ __('purchasing.gr.done') }}</button>
                                        </div>
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>

        <aside class="flex flex-col gap-3 rounded-[14px] border border-line bg-white px-4 py-4 sm:px-4.5" aria-label="{{ __('crm.documents.panel.details') }}">
            <h2 class="text-[15px] font-bold">{{ __('crm.documents.panel.details') }}</h2>
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm sm:text-[13px]">
                <dt class="text-ink-soft">{{ __('purchasing.fields.supplier') }}</dt><dd class="font-semibold break-words">{{ $purchaseOrder->supplier()?->displayName() }}</dd>
                <dt class="text-ink-soft">{{ __('purchasing.fields.warehouse') }}</dt><dd>{{ $purchaseOrder->warehouse?->code ?? '—' }}</dd>
                <dt class="text-ink-soft">{{ __('purchasing.fields.currency_only') }}</dt><dd>UZS</dd>
            </dl>
            <div><label for="ed-expected" class="mb-1 block text-[12.5px] font-semibold">{{ __('purchasing.fields.expected_at') }}</label><input id="ed-expected" type="date" wire:model="expectedAt" class="{{ $inputClass }}"></div>
            <div><label for="ed-ref" class="mb-1 block text-[12.5px] font-semibold">{{ __('purchasing.fields.supplier_ref') }}</label><input id="ed-ref" type="text" maxlength="64" wire:model="supplierRef" class="{{ $inputClass }}"></div>
            <div><label for="ed-lang" class="mb-1 block text-[12.5px] font-semibold">{{ __('purchasing.fields.language') }}</label>
                <select id="ed-lang" wire:model="language" class="{{ $inputClass }} cursor-pointer">
                    @foreach (config('crm.locales') as $locale)<option value="{{ $locale }}">{{ config("crm.locale_names.{$locale}", strtoupper($locale)) }}</option>@endforeach
                </select>
            </div>
            <div><label for="ed-notes" class="mb-1 block text-[12.5px] font-semibold">{{ __('purchasing.fields.notes') }}</label><textarea id="ed-notes" rows="3" wire:model="notes" class="{{ $inputClass }} py-2"></textarea></div>
            <div class="doc-actions flex flex-col gap-2 border-t border-line pt-3">
                @if ($purchaseOrder->submitted_at === null)
                    <x-crm.panel-action variant="danger" icon="trash" :label="__('purchasing.actions.delete')" data-action="delete" wire-action="deletePurchaseOrder"
                                        :confirm-title="__('purchasing.po.delete_title', ['number' => $purchaseOrder->number])" :confirm-body="__('purchasing.po.delete_body')"
                                        :confirm-label="__('purchasing.actions.delete')" :confirm-busy="__('crm.confirm.working')" x-on:click.capture="window.crmLeaving = true" />
                @else
                    <x-crm.panel-action variant="danger" icon="close" :label="__('purchasing.actions.cancel')" data-action="cancel" wire-action="cancelPurchaseOrder"
                                        :confirm-title="__('purchasing.po.cancel_title', ['number' => $purchaseOrder->number])" :confirm-body="__('purchasing.po.cancel_body')"
                                        :confirm-label="__('purchasing.actions.cancel_po_confirm')" :confirm-busy="__('crm.confirm.working')"
                                        confirm-reason="required" :confirm-reason-label="__('purchasing.fields.reason')" />
                @endif
            </div>
        </aside>
    </div>

    <div class="sticky bottom-0 z-20 -mx-4 mt-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border" data-sticky-bar>
        <span class="mr-auto text-[13px]">{{ __('purchasing.fields.total') }}: <x-crm.money :amount="$totals['total']" class="font-bold" data-editor-total /></span>
        <button type="button" wire:click="save" wire:loading.attr="disabled" class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:text-[13px]" data-action="save">
            <x-crm.icon name="save" :size="15" /> {{ __('purchasing.actions.save') }}
        </button>
        @php($pending = $this->submitNeedsApproval())
        @php($threshold = \App\Services\Documents\PurchaseOrderWorkflow::threshold())
        <button type="button" @disabled($lines === []) title="{{ $lines === [] ? __('purchasing.po.submit_needs_lines') : '' }}" data-action="submit"
                class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark disabled:cursor-not-allowed disabled:opacity-60 sm:text-[13px]"
                x-on:click="$store.confirm.ask({
                    title: {{ $js(__('purchasing.po.submit_title', ['number' => $purchaseOrder->number])) }},
                    body: {{ $js($pending ? __('purchasing.po.submit_body_pending') : __('purchasing.po.submit_outcome_auto')) }},
                    warnings: {{ $js($pending ? [$threshold === null ? __('purchasing.po.submit_outcome_no_threshold') : __('purchasing.po.submit_outcome_pending', ['threshold' => \App\Services\Documents\OfferDocument::money($threshold)])] : []) }},
                    summary: {{ $js([[__('purchasing.fields.total'), \App\Services\Documents\OfferDocument::money($totals['total']).' '.__('crm.documents.currency')]]) }},
                    confirm: {{ $js(__('purchasing.actions.submit')) }},
                    busy: {{ $js(__('crm.confirm.working')) }},
                    tone: 'primary',
                    action: () => { window.crmLeaving = true; return $wire.saveAndSubmit(); },
                })">
            <x-crm.icon name="send" :size="15" /> {{ __('purchasing.actions.submit') }}
        </button>
        @if ($lines === [])<p class="w-full text-right text-[12px] text-ink-soft">{{ __('purchasing.po.submit_needs_lines') }}</p>@endif
    </div>
</div>
